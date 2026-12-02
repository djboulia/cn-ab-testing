<?php

namespace PHAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Loads the frontend client (assets/js/phab-frontend.js) and passes it its
 * configuration as `window.phabConfig`.
 *
 * The script goes in <head> so a page-level test can redirect before the
 * page is painted.
 */
class Frontend
{
	const COOKIE_NAME = 'phab_vid';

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
			'phab-frontend',
			PHAB_URL . 'assets/js/phab-frontend.js',
			[],
			PHAB_VERSION,
			false // <head>, so page tests can redirect before paint
		);

		wp_add_inline_script(
			'phab-frontend',
			'window.phabConfig = ' . wp_json_encode($this->config()) . ';',
			'before'
		);
	}

	/**
	 * Configuration for phab-frontend.js.
	 */
	public function config(): array
	{
		$settings = get_option(PHAB_OPTION_KEY, []);

		$config = [
			'endpoint'     => RestApi::url(),
			'cookieName'   => self::COOKIE_NAME,
			'cookieDomain' => (string) ($settings['cookie_domain'] ?? ''),
			'timeoutMs'    => self::DEFAULT_TIMEOUT_MS,
			'heap'         => ! isset($settings['heap_enabled']) || (bool) $settings['heap_enabled'],
			'pageTest'     => PageVariant::current(),
		];

		/**
		 * Filter the configuration passed to phab-frontend.js.
		 *
		 * @param array $config
		 */
		return (array) apply_filters('phab_frontend_config', $config);
	}
}
