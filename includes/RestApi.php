<?php

namespace PHAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * REST endpoint that returns a visitor's experiment assignments.
 *
 *     GET /wp-json/phab/v1/assignments?vid=<uuid>
 *
 *     200 {
 *       "vid": "3f2a9c1e-...",
 *       "experiments": { "donate_cta": "test", "hero_test": null },
 *       "ttl": 300
 *     }
 *
 * - Every active experiment is listed. A null value means the visitor is
 *   outside that experiment's traffic allocation: show the default content
 *   and do not record an exposure.
 * - Experiments that are paused or don't exist are not listed.
 * - `vid` is any UUID the client keeps for the visitor (web: cookie;
 *   mobile: generated on install). When missing or invalid, a new one is
 *   generated and returned so the client can store it.
 * - `ttl` is how many seconds the client may reuse the answer before it
 *   checks again.
 *
 * Responses are per-visitor and must never be cached by a CDN or proxy.
 */
class RestApi
{
	const REST_NAMESPACE = 'phab/v1';
	const ROUTE     = '/assignments';

	const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

	const DEFAULT_TTL = 300;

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
		add_action('rest_api_init', [$this, 'register_routes']);
	}

	public static function url(): string
	{
		return rest_url(self::REST_NAMESPACE . self::ROUTE);
	}

	public function register_routes()
	{
		register_rest_route(self::REST_NAMESPACE, self::ROUTE, [
			'methods'             => 'GET',
			'callback'            => [$this, 'get_assignments'],
			'permission_callback' => '__return_true',
			'args'                => [
				'vid' => [
					'type'     => 'string',
					'required' => false,
				],
			],
		]);
	}

	/**
	 * Lowercased UUID, or null when the value isn't a UUID.
	 */
	public static function clean_visitor_id($value): ?string
	{
		if (! is_string($value)) {
			return null;
		}
		$value = strtolower(trim($value));
		return preg_match(self::UUID_PATTERN, $value) ? $value : null;
	}

	/**
	 * Assignments for every active experiment.
	 *
	 * @return array<string, string|null>
	 */
	public static function assignments_for(string $visitor_id): array
	{
		$out = [];
		foreach (Experiments::active() as $key => $experiment) {
			$out[$key] = Bucketing::assign($experiment, $visitor_id);
		}

		/**
		 * Filter a visitor's assignments before they are returned, e.g. to
		 * force a variant for QA or exclude internal traffic (set to null).
		 *
		 * @param array  $assignments Experiment key => variant key or null.
		 * @param string $visitor_id  The visitor's UUID.
		 */
		return (array) apply_filters('phab_assignments', $out, $visitor_id);
	}

	public static function ttl(): int
	{
		$settings = get_option(PHAB_OPTION_KEY, []);
		$ttl      = isset($settings['cache_ttl']) ? (int) $settings['cache_ttl'] : self::DEFAULT_TTL;
		return max(0, $ttl);
	}

	public function get_assignments(\WP_REST_Request $request)
	{
		$visitor_id = self::clean_visitor_id($request->get_param('vid'));
		if (! $visitor_id) {
			$visitor_id = strtolower(wp_generate_uuid4());
		}

		$assignments = self::assignments_for($visitor_id);

		$response = new \WP_REST_Response([
			'vid'         => $visitor_id,
			// Force a JSON object even when empty, so clients always get {}.
			'experiments' => (object) $assignments,
			'ttl'         => self::ttl(),
		]);
		$response->header('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}
}
