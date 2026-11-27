<?php
namespace Alok\LinkFinder;

use DOMDocument;
use DOMXPath;

final class Article {
	public static function html($content) {
		if ($content === '' || !preg_match('/<(?:html|head|body|main|article|div|p)\b/i', $content)) {
			return null;
		}
		$doc = new DOMDocument();
		if (!@$doc->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
			return null;
		}
		$xpath = new DOMXPath($doc);
		foreach ($xpath->query('//script|//style|//noscript|//template|//nav|//footer|//aside|//form|//*[@hidden or @aria-hidden="true"]') as $node) {
			$node->parentNode->removeChild($node);
		}
		return $xpath;
	}

	public static function text($value, $limit = 1200) {
		return mb_substr(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 0, $limit);
	}

	public static function sitemap($content) {
		if (trim($content) === '' || preg_match('/<!DOCTYPE/i', $content)) {
			return array('', array());
		}
		$doc = new DOMDocument();
		if (!@$doc->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
			return array('', array());
		}
		$type = $doc->documentElement->localName;
		if (!in_array($type, array('sitemapindex', 'urlset'), true)) {
			return array('', array());
		}
		$xpath = new DOMXPath($doc);
		$entries = array();
		foreach ($xpath->query("/*/*[local-name()='url' or local-name()='sitemap']/*[local-name()='loc']") as $loc) {
			$entries[] = trim($loc->textContent);
		}
		return array($type, $entries);
	}

	public static function listing(DOMXPath $xpath, $url) {
		$links = array();
		foreach ($xpath->query('//main//a[@href]|//body//a[@href]|//link[@rel="next" and @href]') as $node) {
			$href = Public_Web::resolve($url, $node->getAttribute('href'));
			if ($href) {
				$links[$href] = $href;
			}
		}
		return array_values($links);
	}

	public static function topic(DOMXPath $xpath) {
		$headings = array();
		foreach ($xpath->query('//title|//h1|//main//h2|//article//h2') as $heading) {
			$text = self::text($heading->textContent, 200);
			if ($text !== '') {
				$headings[$text] = $text;
			}
			if (count($headings) >= 8) {
				break;
			}
		}
		return implode(' ', $headings);
	}

	public static function extract(DOMXPath $xpath, $url, $scope) {
		$body = $xpath->query('//body')->item(0);
		$classes = $body ? preg_split('/\s+/', $body->getAttribute('class')) : array();
		// A WordPress page can use an article layout and advertise og:type=article.
		if (in_array('page', $classes, true) && preg_grep('/^page-id-\d+$/D', $classes) &&
			!in_array('single-post', $classes, true)) {
			return null;
		}
		$root = null;
		foreach (array(
			'//*[@itemprop="articleBody"]|//*[contains(concat(" ",normalize-space(@class)," ")," entry-content ")]|//*[contains(concat(" ",normalize-space(@class)," ")," post-content ")]|//*[contains(concat(" ",normalize-space(@class)," ")," td-post-content ")]',
			'//article',
			'//main',
			'//body',
		) as $selector) {
			$size = 0;
			foreach ($xpath->query($selector) as $candidate) {
				$length = strlen($candidate->textContent);
				if ($length > $size && $xpath->query('.//p', $candidate)->length >= 2) {
					$root = $candidate;
					$size = $length;
				}
			}
			if ($root) {
				break;
			}
		}
		if (!$root) {
			return null;
		}
		$explicit = $xpath->query('//article|//*[@itemprop="articleBody"]|//meta[@property="og:type" and @content="article"]')->length > 0;
		if (!$explicit && $scope === Public_Web::origin($scope) . '/') {
			return null;
		}
		$title = $xpath->query('//main//h1|//article//h1|//body//h1')->item(0) ?? $xpath->query('//title')->item(0);
		$sections = $links = array();
		$section = '';
		foreach ($xpath->query('.//a[@href]', $root) as $link) {
			$url_key = Public_Web::identity(Public_Web::resolve($url, $link->getAttribute('href')));
			if ($url_key) {
				$links[$url_key] = true;
			}
			if (count($links) >= 1000) {
				break;
			}
		}
		foreach ($xpath->query('.//h2|.//h3|.//h4|.//p', $root) as $node) {
			if ($node->tagName !== 'p') {
				$section = self::text($node->textContent, 180);
				continue;
			}
			$paragraph = self::text($node->textContent);
			if (mb_strlen($paragraph) < 40) {
				continue;
			}
			$clone = $node->cloneNode(true);
			foreach (iterator_to_array($clone->getElementsByTagName('a')) as $linked) {
				$linked->parentNode->replaceChild($linked->ownerDocument->createTextNode(' ⟦linked⟧ '), $linked);
			}
			$unlinked = self::text($clone->textContent);
			$sections[] = array('section' => $section, 'text' => $paragraph, 'unlinked' => $unlinked === $paragraph ? null : $unlinked);
			if (count($sections) === 100) {
				break;
			}
		}
		if (!$sections) {
			return null;
		}
		return array(
			'url' => $url,
			'title' => $title ? self::text($title->textContent, 200) : $url,
			'paragraphs' => $sections,
			'links' => array_keys($links),
		);
	}
}
