<?php

namespace CNAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Loads the frontend client (assets/js/cnab-frontend.js) and passes it its
 * configuration as `window.cnabConfig`.
 *
 * The script goes in <head> so a page-level test can redirect before the
 * page is painted.
 */
class Frontend
{
	const COOKIE_NAME = 'cnab_vid';

	const DEFAULT_TIMEOUT_MS = 2500;

	private static $instance = null;

	public static function instance()
	{
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct()
	{
		add_action('wp_enqueue_scripts', [$this, 'enqueue']);
	}

	public function enqueue()
	{
		wp_enqueue_script(
			'cnab-frontend',
			CNAB_URL . 'assets/js/cnab-frontend.js',
			[],
			CNAB_VERSION,
			false // <head>, so page tests can redirect before paint
		);

		wp_add_inline_script(
			'cnab-frontend',
			'window.cnabConfig = ' . wp_json_encode($this->config()) . ';',
			'before'
		);
	}

	/**
	 * Configuration for cnab-frontend.js.
	 */
	public function config(): array
	{
		$settings = get_option(CNAB_OPTION_KEY, []);

		$config = [
			'endpoint'     => RestApi::url(),
			'cookieName'   => self::COOKIE_NAME,
			'timeoutMs'    => self::DEFAULT_TIMEOUT_MS,
			'heap'         => ! isset($settings['heap_enabled']) || (bool) $settings['heap_enabled'],
			'pageTest'     => PageVariant::current(),
		];

		/**
		 * Filter the configuration passed to cnab-frontend.js.
		 *
		 * Optional extra key: 'cookieDomain' (e.g. '.example.org') shares the
		 * visitor ID cookie with subdomains. Not needed when every site is
		 * served from one hostname.
		 *
		 * @param array $config
		 */
		return (array) apply_filters('cnab_frontend_config', $config);
	}
}
