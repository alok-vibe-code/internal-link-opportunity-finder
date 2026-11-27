<?php
namespace Alok\LinkFinder;

final class Crawler {
	private $web;

	public function __construct(Public_Web $web) {
		$this->web = $web;
	}

	public function discover($scope, &$state) {
		if (!isset($state['visited'])) {
			$rules = $this->rules($scope, $state);
			$state['maps'] = array_values(array_unique(array_filter(array_map(static function ($url) use ($scope) {
				return Public_Web::resolve($scope, $url);
			}, array_merge($rules['sitemaps'], array('sitemap_index.xml', 'wp-sitemap.xml', 'sitemap.xml', '/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml'))))));
			$state['listings'] = array($scope);
			$state['visited'] = array();
		}

		$is_map = !empty($state['maps']) && (!$state['listings'] || count($state['visited']) % 3 !== 0);
		$key = $is_map ? 'maps' : 'listings';
		$url = array_shift($state[$key]);
		if (!$url) {
			return array();
		}

		$state['visited'][] = Public_Web::identity($url);
		$allowed = function ($next) use ($scope, &$state, $is_map) {
			return Public_Web::host_key($scope) === Public_Web::host_key($next) &&
				($is_map || Public_Web::contains($scope, $next)) &&
				Crawl_Rules::allows($this->rules($next, $state)['rules'], $next);
		};
		$reply = $this->web->get($url, $is_map ? 6 * 1024 * 1024 : 2 * 1024 * 1024, $allowed);
		if ($reply['status'] !== 200) {
			if (!$is_map || $reply['reason'] === 'too_large') {
				$state['discovery_incomplete'] = true;
			}
			if (in_array($reply['status'], array(429, 503), true)) {
				$state['retry_at'] = time() + self::retry_delay($reply['headers']['retry-after'] ?? '');
				if (($state['retry_count'][$url] ?? 0) < 2) {
					$state['retry_count'][$url] = ($state['retry_count'][$url] ?? 0) + 1;
					array_unshift($state[$key], $url);
				}
			}
			return array();
		}
		if ($is_map) {
			$xml = $reply['body'];
			if (substr($xml, 0, 2) === "\x1f\x8b") {
				$xml = @gzdecode($xml, 6 * 1024 * 1024) ?: '';
			}
			list($type, $urls) = Article::sitemap($xml);
			if ($type === 'sitemapindex') {
				$maps = array_filter($urls, static function ($candidate) use ($scope) {
					return Public_Web::host_key($scope) === Public_Web::host_key($candidate) &&
						!preg_match('~(?:category|post_tag|author|attachment|product|portfolio|video)[-_.]~i', (string) parse_url($candidate, PHP_URL_PATH));
				});
				usort($maps, static function ($a, $b) {
					return preg_match('~(?:post|blog)~i', $b) <=> preg_match('~(?:post|blog)~i', $a);
				});
				$this->add_frontier($state, 'maps', array_slice($maps, 0, 48));
				return array();
			}
		} else {
			$html = Article::html($reply['body']);
			$urls = $html ? Article::listing($html, $reply['url']) : array();
			$this->add_frontier($state, 'listings', array_filter($urls, static function ($candidate) use ($scope) {
				$path = rtrim(parse_url($candidate, PHP_URL_PATH), '/');
				$prefix = rtrim(parse_url($scope, PHP_URL_PATH), '/');
				return Public_Web::contains($scope, $candidate) &&
					(preg_match('~^' . preg_quote($prefix, '~') . '/page/\d+$~D', $path) ||
						($path === $prefix && preg_match('/^(?:page|paged)=\d+$/D', (string) parse_url($candidate, PHP_URL_QUERY))));
			}));
		}
		$articles = array();
		foreach ($urls as $candidate) {
			$candidate = Public_Web::url($candidate);
			if ($candidate && self::is_article_url($scope, $candidate)) {
				$articles[Public_Web::identity($candidate)] = $candidate;
			}
		}
		return $articles;
	}

	private function add_frontier(&$state, $key, $urls) {
		$known = array_flip(array_merge($state['visited'], array_map(array(Public_Web::class, 'identity'), $state[$key])));
		foreach ($urls as $url) {
			$url = Public_Web::url($url);
			$id = Public_Web::identity($url);
			if (!$id || isset($known[$id]) || count($state['visited']) + count($state['maps']) + count($state['listings']) >= 60) {
				continue;
			}
			$state[$key][] = $url;
			$known[$id] = true;
		}
	}

	public static function is_article_url($scope, $url) {
		if (!Public_Web::contains($scope, $url) || Public_Web::identity($scope) === Public_Web::identity($url)) {
			return false;
		}
		$path = parse_url($url, PHP_URL_PATH);
		$offset = strlen(rtrim(parse_url($scope, PHP_URL_PATH), '/'));
		$subpath = strtolower(substr($path, $offset));
		if (preg_match('~/(?:category|tag|tags|author|page|feed|wp-content|wp-json|wp-admin|search|login)(?:/|$)|\.(?:xml|json|pdf|zip|gz|jpe?g|png|svg|webp|css|js)$~i', rtrim($subpath, '/'))) {
			return false;
		}
		$query = (string) parse_url($url, PHP_URL_QUERY);
		return $query === '' || preg_match('/^(?:(?:utm_[a-z_]+|gclid|fbclid|msclkid)=[^&]*&?)+$/iD', $query);
	}

	public function article($scope, $url, &$state) {
		$reply = $this->web->get($url, 2 * 1024 * 1024, function ($next) use ($scope, &$state) {
			return self::is_article_url($scope, $next) &&
				Crawl_Rules::allows($this->rules($next, $state)['rules'], $next);
		});
		if ($reply['status'] !== 200) {
			$status = $reply['reason'] === 'blocked' ? 'skipped' : 'unavailable';
			if (in_array($reply['status'], array(429, 503), true)) {
				$state['retry_at'] = time() + self::retry_delay($reply['headers']['retry-after'] ?? '');
			}
			return array($status, null);
		}
		$xpath = Article::html($reply['body']);
		$article = $xpath ? Article::extract($xpath, $reply['url'], $scope) : null;
		return $article ? array('scanned', $article) : array('skipped', null);
	}

	public function target($target, $scope, &$state) {
		$reply = $this->web->get($target, 2 * 1024 * 1024, function ($next) use (&$state, $scope) {
			$rules = Public_Web::host_key($next) === Public_Web::host_key($scope) ?
				$this->rules($next, $state) : Crawl_Rules::fetch($this->web, $next);
			return Crawl_Rules::allows($rules['rules'], $next);
		});
		$xpath = $reply['status'] === 200 ? Article::html($reply['body']) : null;
		return array($xpath ? Article::topic($xpath) : '', $reply['status'] === 200 ? $reply['url'] : '');
	}

	private function rules($url, &$state) {
		$key = Public_Web::origin($url);
		if (!isset($state['robots'][$key])) {
			$state['robots'][$key] = Crawl_Rules::fetch($this->web, $url);
		}
		return $state['robots'][$key];
	}

	private static function retry_delay($header) {
		$seconds = ctype_digit($header) ? (int) $header : (strtotime($header) ?: time()) - time();
		return min(3600, max(120, $seconds));
	}
}
