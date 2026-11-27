<?php
namespace Alok\LinkFinder;

add_action('admin_init', static function () {
	register_setting('alok_ilf', 'alok_ilf_public', array(
		'type' => 'boolean',
		'default' => false,
		'sanitize_callback' => static function ($value) {
			return (bool) $value;
		},
	));
});

add_action('admin_menu', static function () {
	add_options_page('Internal Link Opportunity Finder', 'Internal Link Finder', 'manage_options', 'alok-link-finder', static function () {
		if (!current_user_can('manage_options')) {
			return;
		}
		?>
		<div class="wrap">
			<h1>Internal Link Opportunity Finder</h1>
			<p>Administrators can preview the finder before opening it to visitors.</p>
			<form method="post" action="options.php">
				<?php settings_fields('alok_ilf'); ?>
				<input type="hidden" name="alok_ilf_public" value="0">
				<label>
					<input type="checkbox" name="alok_ilf_public" value="1" <?php checked(get_option('alok_ilf_public', false)); ?>>
					Allow visitors to run scans
				</label>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	});
});
