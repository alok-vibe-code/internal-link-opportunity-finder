<?php
namespace Alok\LinkFinder;

final class Rank {
	private const COMMON = array(
		'about', 'and', 'are', 'best', 'can', 'com', 'for', 'from', 'have', 'how', 'into', 'more', 'of', 'our',
		'that', 'the', 'their', 'this', 'through', 'use', 'using', 'with', 'what', 'when', 'which', 'where', 'will', 'your',
	);

	private static function tokens($text) {
		preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $matches);
		$terms = array_filter($matches[0], static function ($term) {
			return mb_strlen($term) >= 2 && !in_array($term, self::COMMON, true) && !ctype_digit($term);
		});
		return array_values(array_unique($terms));
	}

	public static function criteria($anchor, $topic, $target, $resolved) {
		$terms = self::tokens($anchor);
		$subject = array_values(array_diff($terms, array('course', 'courses', 'program', 'programs', 'training', 'certificate', 'certification')));
		return array(
			'anchor' => $anchor,
			'terms' => $terms,
			'subject' => $subject ?: $terms,
			'topic' => array_slice(array_values(array_diff(self::tokens($topic), $terms)), 0, 45),
			'targets' => array_values(array_unique(array_filter(array(Public_Web::identity($target), Public_Web::identity($resolved))))),
		);
	}

	public static function article($article, $criteria) {
		if (in_array(Public_Web::identity($article['url']), $criteria['targets'], true)) {
			return null;
		}
		$base = array('url' => $article['url'], 'title' => $article['title']);
		if (array_intersect($criteria['targets'], $article['links'])) {
			return $base + array('kind' => 'already_linked');
		}
		$phrase = preg_quote($criteria['anchor'], '~');
		$pattern = '~(?<![\p{L}\p{N}])' . $phrase . '(?![\p{L}\p{N}])~iu';
		$title_terms = self::tokens($article['title']);
		$best = null;
		foreach ($article['paragraphs'] as $paragraph) {
			$terms = self::tokens($paragraph['text']);
			$subject = count(array_intersect($criteria['subject'], $terms));
			$anchor = count(array_intersect($criteria['terms'], $terms));
			$topic = count(array_intersect($criteria['topic'], $terms));
			$heading = count(array_intersect($criteria['subject'], self::tokens($paragraph['section'])));
			$exact = preg_match($pattern, $paragraph['unlinked'] ?? $paragraph['text']) === 1;
			$threshold = max(1, min(2, count($criteria['subject'])));
			if (!$exact && ($subject < $threshold || ($topic < 1 && $heading < 1 && $anchor < $threshold + 1))) {
				continue;
			}
			$score = ($exact ? 20 : 0) + 3 * $subject + $anchor + min(6, $topic) + $heading +
				min(2, count(array_intersect($criteria['subject'], $title_terms)));
			if (!$best || $score > $best['score']) {
				$best = $base + array(
					'kind' => $exact ? 'anchor_present' : 'needs_edit',
					'section' => $paragraph['section'],
					'paragraph' => $paragraph['text'],
					'score' => $score,
					'reason' => $exact
						? 'The preferred anchor appears in the paragraph outside an existing link.'
						: 'The paragraph uses terms related to your anchor and the destination topic. Review the wording before adding a link.',
				);
			}
		}
		return $best;
	}
}
