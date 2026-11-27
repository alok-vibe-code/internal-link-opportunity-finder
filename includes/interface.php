<?php
namespace Alok\LinkFinder;

add_shortcode(SHORTCODE, static function () {
	if (!can_scan()) {
		return '<p>The Internal Link Opportunity Finder is currently unavailable.</p>';
	}
	$nonce = get_option('alok_ilf_public', false) ? '' : wp_create_nonce('wp_rest');
	wp_enqueue_style('alok-link-finder', plugins_url('assets/finder.css', ROOT_FILE), array(), VERSION);
	wp_enqueue_script('alok-link-finder', plugins_url('assets/finder.js', ROOT_FILE), array(), VERSION, true);
	ob_start();
	?>
	<section class="alok-ilf" data-ilf data-nonce="<?php echo esc_attr($nonce); ?>" data-endpoint="<?php echo esc_url(rest_url(ROUTE . '/runs')); ?>" data-analyzer="<?php echo esc_url(home_url('/tools/backlink-intelligence/')); ?>">
		<p>Find blog posts where a link to your page would help the reader. Review the suggested paragraph before editing the article.</p>
		<form class="ilf-form">
			<label>Blog URL<input name="blog" type="url" maxlength="2048" placeholder="https://example.com/blog/" required></label>
			<label>Page to link to<input name="target" type="url" maxlength="2048" placeholder="https://example.com/your-page/" required></label>
			<label>Preferred anchor text<input name="anchor" type="text" maxlength="160" placeholder="agentic ai course" required></label>
			<button type="submit">Find opportunities</button>
		</form>
		<p class="ilf-feedback" data-feedback role="status" aria-live="polite"></p>
		<section data-report hidden aria-label="Scan results">
			<h2>Link opportunities</h2>
			<p data-coverage></p>
			<p data-notes class="ilf-notes"></p>
			<div data-opportunities></div>
			<details data-linked hidden><summary data-linked-summary></summary><ul data-linked-list></ul></details>
		</section>
	</section>
	<?php
	return ob_get_clean();
});

add_action('wp_enqueue_scripts', static function () {
	$page = get_queried_object();
	if ($page instanceof \WP_Post && (has_shortcode($page->post_content, 'alok_backlink_intelligence') ||
		(is_page() && get_page_uri($page) === 'tools/backlink-intelligence'))) {
		wp_enqueue_script('alok-link-finder-handoff', plugins_url('assets/analyzer-handoff.js', ROOT_FILE), array(), VERSION, true);
	}
});
