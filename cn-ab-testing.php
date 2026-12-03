<?php

/**
 * Plugin Name: CN A/B Testing for Elementor
 * Plugin URI:  https://github.com/djboulia/cn-ab-testing
 * Description: Run A/B tests on Elementor widgets, sections, and pages, with server-side bucketing and Heap exposure tracking.
 * Version:     2.0.0
 * Author:      djboulia@gmail.com
 * License:     MIT
 * Text Domain: cn-ab-testing
 */

if (! defined('ABSPATH')) {
	exit;
}

define('CNAB_VERSION',     '2.0.0');
define('CNAB_FILE',        __FILE__);
define('CNAB_DIR',         plugin_dir_path(__FILE__));
define('CNAB_URL',         plugin_dir_url(__FILE__));
define('CNAB_OPTION_KEY',  'cnab_settings');

// Autoloader
spl_autoload_register(function ($class) {
	$prefix = 'CNAB\\';
	if (strpos($class, $prefix) !== 0) {
		return;
	}
	$relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
	$file = CNAB_DIR . 'includes/' . $relative . '.php';
	if (file_exists($file)) {
		require $file;
	}
});

/**
 * Main plugin bootstrap — runs after all plugins are loaded.
 */
function cnab_init()
{
	// Elementor must be active.
	if (! did_action('elementor/loaded')) {
		add_action('admin_notices', function () {
			echo '<div class="notice notice-error"><p>' .
				esc_html__('A/B Testing for Elementor requires the Elementor plugin to be active.', 'cn-ab-testing') .
				'</p></div>';
		});
		return;
	}

	// Boot subsystems.
	\CNAB\Frontend::instance();
	\CNAB\Admin\Settings::instance();
	\CNAB\Admin\PageMeta::instance();

	// Register Elementor widget category + widgets.
	add_action('elementor/elements/categories_registered', 'cnab_register_category');
	add_action('elementor/widgets/register',               'cnab_register_widgets');

	// Enqueue widget assets on the frontend.
	add_action('wp_enqueue_scripts', 'cnab_enqueue_widget_assets');

	// Also enqueue inside the Elementor editor preview iframe.
	add_action('elementor/preview/enqueue_styles',  'cnab_enqueue_widget_assets');
}
add_action('plugins_loaded', 'cnab_init');

// The assignments endpoint doesn't depend on Elementor (external and mobile
// apps use it too), so it is registered even when Elementor is inactive.
add_action('plugins_loaded', function () {
	\CNAB\RestApi::instance();
});

function cnab_register_category($elements_manager)
{
	$elements_manager->add_category('cnab', [
		'title' => __('A/B Testing', 'cn-ab-testing'),
		'icon'  => 'fa fa-flask',
	]);
}

function cnab_register_widgets($widgets_manager)
{
	require_once CNAB_DIR . 'widgets/cnab-container.php';
	$widgets_manager->register(new \CNAB_Container_Widget());
}

add_action('elementor/editor/before_enqueue_scripts', function () {
	wp_enqueue_script(
		'cnab-container',
		CNAB_URL . 'assets/js/editor/index.js',
		['elementor-editor'], // depends on Elementor editor JS
		'1.0',
		true
	);
});

function cnab_enqueue_widget_assets()
{
	wp_register_style(
		'cnab-accordion',
		CNAB_URL . 'assets/css/cnab-accordion.css',
		[],
		CNAB_VERSION
	);

	wp_register_script(
		'cnab-accordion',
		CNAB_URL . 'assets/js/cnab-accordion.js',
		[],
		CNAB_VERSION,
		true // footer
	);

	wp_register_style(
		'cnab-container',
		CNAB_URL . 'assets/css/cnab-container.css',
		[],
		CNAB_VERSION
	);

	wp_register_script(
		'cnab-container-frontend',
		CNAB_URL . 'assets/js/frontend/handlers/cnab-container.js',
		[],
		CNAB_VERSION,
		true // footer
	);

	// Assets are enqueued on demand via get_style_depends() / get_script_depends()
	// on the widget class — no need to enqueue globally here.
}
