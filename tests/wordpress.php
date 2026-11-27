<?php
// Run against a disposable local WordPress database with this plugin activated.
use Alok\LinkFinder\Article;
use Alok\LinkFinder\Crawler;
use Alok\LinkFinder\Crawl_Rules;
use Alok\LinkFinder\Public_Web;
use Alok\LinkFinder\Rank;
use Alok\LinkFinder\Store;
use Alok\LinkFinder\Worker;

if (PHP_SAPI !== 'cli' || empty($argv[1])) {
	fwrite(STDERR, "Usage: php tests/wordpress.php path/to/wp-load.php\n"); exit(1);
}
require $argv[1];
if (wp_get_environment_type() !== 'local' || !class_exists(Store::class)) {
	fwrite(STDERR, "Use a local WordPress instance with the finder installed.\n"); exit(1);
}

function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$domain = 'https://fixture-' . bin2hex(random_bytes(4)) . '.example.com';
$blog = $domain . '/blog/';
$target = $domain . '/course/';
$catalog = $domain . '/courses/';
$anchor = 'agentic ai course';
$robots = Crawl_Rules::parse("User-agent: *\nDisallow: /blog/private\nAllow: /blog/private/open$\nDisallow: /*?draft=*\nSitemap: $domain/sitemap.xml");
check(!Crawl_Rules::allows($robots['rules'], $blog . 'private'), 'Robots denied article');
check(Crawl_Rules::allows($robots['rules'], $blog . 'private/open'), 'Robots more specific allowance');
check(!Crawl_Rules::allows($robots['rules'], $blog . 'public/?draft=1'), 'Robots query condition');
check(!Public_Web::url('http://127.0.0.1/test') && !Public_Web::url('https://user:pass@example.com/blog/'), 'URL validation');
check(!Crawler::is_article_url($blog, $domain . '/blogging/copy/'), 'Scope boundary');
check(!Crawler::is_article_url($blog, $blog . 'page/2/'), 'Pagination excluded from articles');
check(Article::sitemap('') === array('', array()), 'Empty sitemap is recoverable');
check(Article::sitemap('<!DOCTYPE x><urlset/>') === array('', array()), 'DTD rejected');
list($type, $urls) = Article::sitemap("<?xml version='1.0'?><urlset xmlns='http://www.sitemaps.org/schemas/sitemap/0.9'><url><loc>{$blog}one/</loc></url></urlset>");
check($type === 'urlset' && $urls === array($blog . 'one/'), 'Sitemap parser');

$copy = '<p>An <strong>agentic AI course</strong> can help developers practice multi-agent workflows and learn LangGraph.</p>';
$article = static function ($slug, $first, $existing = '') use ($blog) {
	$markup = '<html><body><nav><a href="/course/">Ignore menu</a></nav><main><article><h1>Learning agentic AI</h1><h2>Training options</h2>' . $first . '<p>Build several projects to become familiar with modern development workflows.</p>' . $existing . '</article></main></body></html>';
	return Article::extract(Article::html($markup), $blog . $slug . '/', $blog);
};
$page_markup = '<html><head><meta property="og:type" content="article"></head><body class="page page-id-13"><main><article><p>Link building services for your business managed by an expert.</p><p>Work with a specialist to build a strategy and measure results.</p></article></main></body></html>';
check(Article::extract(Article::html($page_markup), $domain . '/expertise/', $domain . '/') === null, 'WordPress marketing pages are excluded from blog results');
$criteria = Rank::criteria($anchor, 'LangGraph and multi-agent workflows', $target, $target);
$ready = $article('ready', $copy, '<a href="/courses/?utm_source=ref">Browse courses</a>');
$linked = $article('linked', $copy, '<a href="/course/?utm_source=ref#details">Program details</a>');
$needs_edit = $article('edit', '<p>Developers can learn agentic AI using LangGraph and practice building multi-agent workflows through projects.</p>');
$already_anchored = $article('anchor-linked', '<p>An <a href="/courses/">agentic AI course</a> can help developers practice building multi-agent workflows.</p>');
check(Rank::article($ready, $criteria)['kind'] === 'anchor_present', 'Catalog link does not count as target link');
check(Rank::article($linked, $criteria)['kind'] === 'already_linked', 'Target link matched ignoring tracking and fragment');
check(Rank::article($needs_edit, $criteria)['kind'] === 'needs_edit', 'Related passage needs editing');
check(Rank::article($already_anchored, $criteria)['kind'] === 'needs_edit', 'Anchor inside another link is not available');
check(in_array(Public_Web::identity($catalog), $ready['links'], true), 'Relative catalog link extracted');

$store = new Store($GLOBALS['wpdb']);
$worker = new Worker($store, new Crawler(new Public_Web()));
$run = $store->create_run($blog, $target, $anchor, str_repeat('a', 64));
check(!is_wp_error($run), 'Report created in WordPress database');
$scope = $store->active_scope();
check($scope && $scope->url === $blog, 'Fixture is first in the queue');
$candidates = array();
for ($i = 0; $i <= 3000; ++$i) {
	$url = $blog . 'post-' . $i . '/';
	$candidates[Public_Web::identity($url)] = $url;
}
check($store->add_documents($scope->id, $candidates), 'Scan is capped at 3000 posts');
$post = $store->pending_document($scope->id);
$store->save_document($post->id, 'scanned', $ready);
$job = $store->active_runs()[0];
$worker->rank($job, array('criteria' => $criteria));
$data = $store->report($run['id']);
check($data['coverage']['discovered'] === 3000 && $data['coverage']['scanned'] === 1 && count($data['opportunities']) === 1 && $data['status'] === 'active', 'Early result appears before fixture completes');

for ($i = 1; $i < 3000; ++$i) {
	$post = $store->pending_document($scope->id);
	if ($i === 1) {
		$store->save_document($post->id, 'scanned', $linked);
	} elseif ($i === 2) {
		$store->save_document($post->id, 'scanned', $needs_edit);
	} elseif ($i === 3) {
		$store->save_document($post->id, 'unavailable', null);
	} elseif ($i === 4) {
		$store->save_document($post->id, 'skipped', null);
	} else {
		$document = $ready;
		$document['url'] = $post->url;
		$store->save_document($post->id, 'scanned', $document);
	}
}
$store->save_scope($scope->id, array('limited' => true), true);
for ($i = 0; $i < 42; ++$i) {
	$jobs = $store->active_runs();
	if (!$jobs) {
		break;
	}
	$worker->rank($jobs[0], json_decode($jobs[0]->state, true));
}
$data = $store->report($run['id']);
check($data['status'] === 'done' && $data['coverage'] === array('discovered' => 3000, 'scanned' => 2998, 'skipped' => 1, 'unavailable' => 1), 'Complete fixture reports partial coverage correctly');
check($data['linked_total'] === 1 && $data['matching'] === 2997 && count($data['opportunities']) === 50, 'Results are ranked and already-linked articles are separate');
$other = $store->create_run($blog, $catalog, $anchor, str_repeat('b', 64));
$other_data = $store->report($other['id']);
check($other_data['reused'] && $other_data['coverage']['scanned'] === 2998, 'Second target reuses recent scan');
check((int) $store->scope($scope->id)->expires - time() >= 7 * DAY_IN_SECONDS - 60, 'Seven-day expiry');
$db = $GLOBALS['wpdb'];
$db->delete($db->prefix . 'alok_ilf_runs', array('scope_id' => $scope->id));
$db->delete($db->prefix . 'alok_ilf_documents', array('scope_id' => $scope->id));
$db->delete($db->prefix . 'alok_ilf_scopes', array('id' => $scope->id));
echo "WordPress fixture passed: 3,000 URLs, partial results, exact links, ranking, and cache reuse.\n";
