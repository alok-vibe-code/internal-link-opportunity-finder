<?php
/**
 * Plugin Name: Internal Link Opportunity Finder for AlokBlog
 * Description: Find public blog articles that could link to a selected destination.
 * Version: 0.1.2
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Author: Alok Kumar
 * License: GPL-2.0-or-later
 * Text Domain: internal-link-opportunity-finder
 */

namespace Alok\LinkFinder;

if (!defined('ABSPATH')) {
	exit;
}

foreach (array('public-web', 'article', 'rank', 'crawler', 'store', 'worker') as $file) {
	require_once __DIR__ . '/includes/class-' . $file . '.php';
}

const VERSION = '0.1.2';
const ROOT_FILE = __FILE__;
const CRON_HOOK = 'alok_ilf_tick';
const FIRST_TICK = 'alok_ilf_first_tick';
const SHORTCODE = 'alok_internal_link_opportunity_finder';
const ROUTE = 'alok-link-finder/v1';

function store() {
	return new Store($GLOBALS['wpdb']);
}

function runtime_ready() {
	return PHP_VERSION_ID >= 80200 && class_exists('\DOMDocument') && function_exists('curl_init') &&
		function_exists('mb_strtolower') && function_exists('dns_get_record') && function_exists('gzencode');
}

add_filter('cron_schedules', static function ($schedules) {
	$schedules['alok_ilf_minute'] = array('interval' => MINUTE_IN_SECONDS, 'display' => 'Every minute (Link Finder)');
	return $schedules;
});

register_activation_hook(__FILE__, static function () {
	if (!runtime_ready()) {
		wp_die('Internal Link Opportunity Finder requires PHP 8.2 or newer with cURL, DOM, mbstring, DNS and zlib enabled.', 'Plugin requirements', array('back_link' => true));
	}
	store()->install();
	if (!wp_next_scheduled(CRON_HOOK)) {
		wp_schedule_event(time() + MINUTE_IN_SECONDS, 'alok_ilf_minute', CRON_HOOK);
	}
});

register_deactivation_hook(__FILE__, static function () {
	wp_clear_scheduled_hook(CRON_HOOK);
	wp_clear_scheduled_hook(FIRST_TICK);
});

function tick() {
	if (runtime_ready()) {
		(new Worker(store(), new Crawler(new Public_Web())))->tick();
	}
}
add_action(CRON_HOOK, __NAMESPACE__ . '\tick');
add_action(FIRST_TICK, __NAMESPACE__ . '\tick');

add_action('rest_api_init', static function () {
	register_rest_route(ROUTE, '/runs', array(
		'methods' => 'POST',
		'callback' => __NAMESPACE__ . '\create_report',
		'permission_callback' => __NAMESPACE__ . '\can_scan',
	));
	register_rest_route(ROUTE, '/runs/(?P<key>[a-f0-9]{48})', array(
		'methods' => 'GET',
		'callback' => __NAMESPACE__ . '\read_report',
		'permission_callback' => __NAMESPACE__ . '\can_scan',
	));
});

add_filter('rest_pre_dispatch', static function ($result, $server, $request) {
	if (str_starts_with($request->get_route(), '/' . ROUTE . '/runs')) {
		do_action('litespeed_control_set_nocache', 'Internal Link Finder report');
	}
	return $result;
}, 10, 3);

function can_scan() {
	return get_option('alok_ilf_public', false) || current_user_can('manage_options');
}
function create_report($request) {
	if (!runtime_ready()) {
		return new \WP_Error('finder_unavailable', 'The finder is temporarily unavailable.', array('status' => 503));
	}
	$blog = Public_Web::scope($request->get_param('blog'));
	$target = Public_Web::url($request->get_param('target'));
	$raw_anchor = $request->get_param('anchor');
	$anchor = is_string($raw_anchor) && strlen($raw_anchor) <= 640 ? Article::text($raw_anchor, 161) : '';
	if (!$blog || !$target || mb_strlen($anchor) > 160 || !preg_match('/[\p{L}\p{N}]/u', $anchor)) {
		return new \WP_Error('finder_input', 'Enter public HTTP or HTTPS URLs and an anchor of 160 characters or fewer. Use the blog section URL without filters.', array('status' => 400));
	}
	$store = store();
	if (!$store->lock('admit')) {
		return new \WP_Error('finder_busy', 'The finder is busy. Please try again in a moment.', array('status' => 429));
	}
	try {
		$visitor = hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', wp_salt('nonce'));
		$result = $store->create_run($blog, $target, $anchor, $visitor);
	} finally {
		$store->unlock('admit');
	}
	if (is_wp_error($result)) {
		return $result;
	}
	if (!wp_next_scheduled(FIRST_TICK)) {
		wp_schedule_single_event(time(), FIRST_TICK);
	}
	if (!wp_next_scheduled(CRON_HOOK)) {
		wp_schedule_event(time() + MINUTE_IN_SECONDS, 'alok_ilf_minute', CRON_HOOK);
	}
	return no_cache(new \WP_REST_Response($result, 202));
}

function read_report($request) {
	$report = store()->report($request['key']);
	if (!$report) {
		return no_cache(new \WP_REST_Response(array('message' => 'This scan has expired. Start another search to see current results.'), 404));
	}
	return no_cache(new \WP_REST_Response($report));
}

function no_cache($response) {
	$response->header('Cache-Control', 'private, no-store');
	$response->header('X-Robots-Tag', 'noindex');
	return $response;
}

require_once __DIR__ . '/includes/interface.php';

require_once __DIR__ . '/includes/settings.php';
