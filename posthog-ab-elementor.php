<?php

/**
 * Plugin Name: A/B Testing for Elementor
 * Plugin URI:  https://github.com/djboulia/posthog-ab-elementor
 * Description: Run A/B tests on Elementor widgets, sections, and pages, with server-side bucketing and Heap exposure tracking.
 * Version:     2.0.0
 * Author:      djboulia@gmail.com
 * License:     MIT
 * Text Domain: posthog-ab
 */

if (! defined('ABSPATH')) {
	exit;
}

define('PHAB_VERSION',     '2.0.0');
define('PHAB_FILE',        __FILE__);
define('PHAB_DIR',         plugin_dir_path(__FILE__));
define('PHAB_URL',         plugin_dir_url(__FILE__));
define('PHAB_OPTION_KEY',  'phab_settings');

// Autoloader
spl_autoload_register(function ($class) {
	$prefix = 'PHAB\\';
	if (strpos($class, $prefix) !== 0) {
		return;
	}
	$relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
	$file = PHAB_DIR . 'includes/' . $relative . '.php';
	if (file_exists($file)) {
		require $file;
	}
});

/**
 * Main plugin bootstrap — runs after all plugins are loaded.
 */
function phab_init()
{
	// Elementor must be active.
	if (! did_action('elementor/loaded')) {
		add_action('admin_notices', function () {
			echo '<div class="notice notice-error"><p>' .
				esc_html__('A/B Testing for Elementor requires the Elementor plugin to be active.', 'posthog-ab') .
				'</p></div>';
		});
		return;
	}

	// Boot subsystems.
	\PHAB\Frontend::instance();
	\PHAB\Admin\Settings::instance();
	\PHAB\Admin\PageMeta::instance();

	// Register Elementor widget category + widgets.
	add_action('elementor/elements/categories_registered', 'phab_register_category');
	add_action('elementor/widgets/register',               'phab_register_widgets');

	// Enqueue widget assets on the frontend.
	add_action('wp_enqueue_scripts', 'phab_enqueue_widget_assets');

	// Also enqueue inside the Elementor editor preview iframe.
	add_action('elementor/preview/enqueue_styles',  'phab_enqueue_widget_assets');
}
add_action('plugins_loaded', 'phab_init');

// The assignments endpoint doesn't depend on Elementor (external and mobile
// apps use it too), so it is registered even when Elementor is inactive.
add_action('plugins_loaded', function () {
	\PHAB\RestApi::instance();
});

function phab_register_category($elements_manager)
{
	$elements_manager->add_category('posthog-ab', [
		'title' => __('A/B Testing', 'posthog-ab'),
		'icon'  => 'fa fa-flask',
	]);
}

function phab_register_widgets($widgets_manager)
{
	require_once PHAB_DIR . 'widgets/phab-container.php';
	$widgets_manager->register(new \PHAB_Container_Widget());
}

add_action('elementor/editor/before_enqueue_scripts', function () {
	wp_enqueue_script(
		'phab-container',
		PHAB_URL . 'assets/js/editor/index.js',
		['elementor-editor'], // depends on Elementor editor JS
		'1.0',
		true
	);
});

function phab_enqueue_widget_assets()
{
	wp_register_style(
		'phab-accordion',
		PHAB_URL . 'assets/css/phab-accordion.css',
		[],
		PHAB_VERSION
	);

	wp_register_script(
		'phab-accordion',
		PHAB_URL . 'assets/js/phab-accordion.js',
		[],
		PHAB_VERSION,
		true // footer
	);

	wp_register_style(
		'phab-container',
		PHAB_URL . 'assets/css/phab-container.css',
		[],
		PHAB_VERSION
	);

	wp_register_script(
		'phab-container-frontend',
		PHAB_URL . 'assets/js/frontend/handlers/phab-container.js',
		[],
		PHAB_VERSION,
		true // footer
	);

	// Assets are enqueued on demand via get_style_depends() / get_script_depends()
	// on the widget class — no need to enqueue globally here.
}
