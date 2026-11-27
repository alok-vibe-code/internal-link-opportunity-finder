<?php
namespace Alok\LinkFinder;

final class Public_Web {
	const AGENT = 'AlokLinkFinder';
	private $last_request = 0.0;

	public static function url($value) {
		if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', trim($value))) {
			return '';
		}
		$parts = parse_url(trim($value));
		if (!$parts || isset($parts['user']) || isset($parts['pass']) || !isset($parts['scheme'], $parts['host'])) {
			return '';
		}
		$scheme = strtolower($parts['scheme']);
		$host = strtolower(rtrim($parts['host'], '.'));
		if (!in_array($scheme, array('http', 'https'), true) ||
			!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D', $host) ||
			(isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80))) {
			return '';
		}
		$segments = array();
		foreach (explode('/', $parts['path'] ?? '/') as $segment) {
			$decoded = rawurldecode($segment);
			if (preg_match('/[\/\\\\\x00-\x1f\x7f]/', $decoded)) {
				return '';
			}
			if ($decoded === '..') {
				array_pop($segments);
			} elseif ($decoded !== '.' && $segment !== '') {
				$segments[] = $segment;
			}
		}
		$path = '/' . implode('/', $segments);
		if ($path !== '/' && substr($parts['path'], -1) === '/') {
			$path .= '/';
		}
		return $scheme . '://' . $host . $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
	}

	public static function resolve($base, $reference) {
		$reference = trim($reference);
		if ($reference === '' || $reference[0] === '#') {
			return '';
		}
		if (preg_match('/^[a-z][a-z\d+.-]*:/i', $reference)) {
			return self::url($reference);
		}
		$origin = self::origin($base);
		$path = parse_url($base, PHP_URL_PATH) ?: '/';
		if (strncmp($reference, '//', 2) === 0) {
			return self::url(parse_url($base, PHP_URL_SCHEME) . ':' . $reference);
		}
		if ($reference[0] === '/') {
			return self::url($origin . $reference);
		}
		if ($reference[0] === '?') {
			return self::url($origin . $path . $reference);
		}
		return self::url($origin . substr($path, 0, strrpos($path, '/') + 1) . $reference);
	}

	public static function origin($url) {
		return parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
	}

	public static function host_key($url) {
		return preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
	}

	public static function identity($url) {
		$url = self::url($url);
		if (!$url) {
			return '';
		}
		$query = array_filter(explode('&', (string) parse_url($url, PHP_URL_QUERY)), static function ($pair) {
			return $pair !== '' && !preg_match('/^(?:utm_[a-z_]+|gclid|fbclid|msclkid)=/i', $pair);
		});
		sort($query, SORT_STRING);
		return self::host_key($url) . rtrim(parse_url($url, PHP_URL_PATH), '/') . ($query ? '?' . implode('&', $query) : '');
	}

	public static function scope($url) {
		$url = self::url($url);
		if (!$url || parse_url($url, PHP_URL_QUERY) !== null) {
			return '';
		}
		$path = rtrim(parse_url($url, PHP_URL_PATH), '/');
		return self::origin($url) . $path . '/';
	}

	public static function contains($scope, $url) {
		$prefix = rtrim(parse_url($scope, PHP_URL_PATH), '/');
		$path = rtrim(parse_url($url, PHP_URL_PATH), '/');
		return self::host_key($scope) === self::host_key($url) &&
			($path === $prefix || str_starts_with($path, $prefix . '/'));
	}

	public function get($url, $limit, $before_request) {
		for ($redirect = 0; $redirect <= 4; ++$redirect) {
			$url = self::url($url);
			if (!$url || !$before_request($url)) {
				return array('status' => 0, 'reason' => 'blocked', 'url' => $url, 'body' => '', 'headers' => array());
			}
			$result = $this->request($url, $limit);
			if (!in_array($result['status'], array(301, 302, 303, 307, 308), true)) {
				return $result;
			}
			$url = self::resolve($url, $result['headers']['location'] ?? '');
		}
		return array('status' => 0, 'reason' => 'redirect', 'url' => $url, 'body' => '', 'headers' => array());
	}

	private function request($url, $limit) {
		$result = array('status' => 0, 'reason' => 'unreachable', 'url' => $url, 'body' => '', 'headers' => array());
		$host = parse_url($url, PHP_URL_HOST);
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (!$records) {
			return $result;
		}
		$addresses = array();
		foreach ($records as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if ($ip === null) {
				continue;
			}
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) ||
				preg_match('/^(?:64:ff9b:|2002:|2001:0:|::ffff:)/i', $ip)) {
				$result['reason'] = 'blocked';
				return $result;
			}
			$addresses[] = $ip;
		}
		if (!$addresses) {
			return $result;
		}

		$wait = 1000000 - (int) ((microtime(true) - $this->last_request) * 1000000);
		if ($wait > 0) {
			usleep($wait);
		}
		$this->last_request = microtime(true);
		$port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;
		$pinned = array_map(static function ($ip) {
			return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
		}, array_unique($addresses));
		$curl = curl_init($url);
		curl_setopt_array($curl, array(
			CURLOPT_RESOLVE => array($host . ':' . $port . ':' . implode(',', $pinned)),
			CURLOPT_PROXY => '',
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_TIMEOUT => 5,
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_ENCODING => '',
			CURLOPT_USERAGENT => self::AGENT . '/0.1.1 (+https://alokblog.com/tools/internal-link-opportunity-finder/)',
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_HEADERFUNCTION => static function ($handle, $line) use (&$result) {
				$pieces = explode(':', $line, 2);
				if (count($pieces) === 2 && strlen($line) < 4096) {
					$result['headers'][strtolower($pieces[0])] = trim($pieces[1]);
				}
				return strlen($line);
			},
			CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$result, $limit) {
				if (strlen($result['body']) + strlen($chunk) > $limit) {
					$result['reason'] = 'too_large';
					return 0;
				}
				$result['body'] .= $chunk;
				return strlen($chunk);
			},
		));
		if (curl_exec($curl) === true) {
			$result['status'] = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
			$result['reason'] = '';
		} else {
			$result['body'] = '';
		}
		curl_close($curl);
		return $result;
	}
}

final class Crawl_Rules {
	public static function parse($content) {
		$sitemaps = $groups = $agents = $rules = array();
		foreach (preg_split('/\R/', $content) as $line) {
			$line = trim(explode('#', $line, 2)[0]);
			if (!preg_match('/^([a-z-]+)\s*:\s*(.*?)\s*$/i', $line, $parts)) {
				continue;
			}
			$name = strtolower($parts[1]);
			if ($name === 'sitemap') {
				$sitemaps[] = $parts[2];
			} elseif ($name === 'user-agent') {
				if ($rules) {
					$groups[] = array($agents, $rules);
					$agents = $rules = array();
				}
				$agents[] = strtolower($parts[2]);
			} elseif ($agents && in_array($name, array('allow', 'disallow'), true) && strlen($parts[2]) <= 400) {
				$rules[] = array($name, $parts[2]);
			}
		}
		$groups[] = array($agents, $rules);
		$general = $specific = array();
		$matched = false;
		foreach ($groups as $group) {
			if (in_array(strtolower(Public_Web::AGENT), $group[0], true)) {
				$matched = true;
				$specific = array_merge($specific, $group[1]);
			} elseif (in_array('*', $group[0], true)) {
				$general = array_merge($general, $group[1]);
			}
		}
		return array('rules' => $matched ? $specific : $general, 'sitemaps' => array_slice($sitemaps, 0, 30));
	}

	public static function allows($rules, $url) {
		$path = parse_url($url, PHP_URL_PATH) ?: '/';
		$query = parse_url($url, PHP_URL_QUERY);
		if ($query !== null) {
			$path .= '?' . $query;
		}
		$path = self::normalize_escapes($path);
		$allowed = true;
		$length = -1;
		foreach ($rules as list($type, $pattern)) {
			if ($pattern === '' || $pattern[0] !== '/') {
				continue;
			}
			$pattern = self::normalize_escapes($pattern);
			$end = str_ends_with($pattern, '$');
			$value = $end ? substr($pattern, 0, -1) : $pattern;
			$regex = str_replace('\*', '.*', preg_quote($value, '~'));
			$weight = strlen(str_replace('*', '', $value));
			if (($weight > $length || ($weight === $length && $type === 'allow')) &&
				preg_match('~^' . $regex . ($end ? '$' : '') . '~D', $path)) {
				$length = $weight;
				$allowed = $type === 'allow';
			}
		}
		return $allowed;
	}

	private static function normalize_escapes($value) {
		return preg_replace_callback('/%[0-9a-f]{2}|[\x80-\xff]/i', static function ($match) {
			$byte = strlen($match[0]) === 3 ? rawurldecode($match[0]) : $match[0];
			return preg_match('/^[A-Za-z0-9._~-]$/D', $byte) ? $byte : rawurlencode($byte);
		}, $value);
	}

	public static function fetch(Public_Web $web, $url) {
		$origin = Public_Web::origin($url);
		$response = $web->get($origin . '/robots.txt', 512000, static function ($next) use ($origin) {
			return Public_Web::host_key($next) === Public_Web::host_key($origin);
		});
		if ($response['status'] === 200) {
			return self::parse($response['body']);
		}
		if (in_array($response['status'], array(404, 410), true)) {
			return self::parse('');
		}
		return array('rules' => array(array('disallow', '/')), 'sitemaps' => array());
	}
}
