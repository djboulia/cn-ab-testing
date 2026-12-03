<?php

namespace CNAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Experiment configuration.
 *
 * Experiments are defined on Settings → A/B Testing and stored in the plugin
 * option. Other code (e.g. the CN feature-flag plugin) can add, replace or
 * remove experiments with the `cnab_experiments` filter:
 *
 *     add_filter('cnab_experiments', function (array $experiments) {
 *         $experiments['donate_cta'] = [
 *             'key'      => 'donate_cta',
 *             'status'   => 'active',          // 'active' | 'paused'
 *             'traffic'  => 100,               // % of visitors in the experiment
 *             'variants' => [
 *                 ['key' => 'control', 'weight' => 50],
 *                 ['key' => 'test',    'weight' => 50],
 *             ],
 *             // Optional, shown to people analyzing results:
 *             'goal'       => 'Goal: Donation completed',
 *             'started_at' => '2026-12-01',
 *             'report_url' => 'https://heapanalytics.com/app/...',
 *         ];
 *         return $experiments;
 *     });
 *
 * Every entry is normalized before use, so filtered entries get the same
 * validation as ones entered in the admin.
 */
class Experiments
{
	const STATUS_ACTIVE = 'active';
	const STATUS_PAUSED = 'paused';

	/**
	 * All configured experiments (active and paused), keyed by experiment key.
	 *
	 * @return array<string, array>
	 */
	public static function all(): array
	{
		$settings = get_option(CNAB_OPTION_KEY, []);
		$stored   = is_array($settings['experiments'] ?? null) ? $settings['experiments'] : [];

		$keyed = [];
		foreach ($stored as $raw) {
			if (is_array($raw) && ! empty($raw['key'])) {
				$keyed[(string) $raw['key']] = $raw;
			}
		}

		/**
		 * Filter the experiment definitions.
		 *
		 * @param array $experiments Raw experiment arrays keyed by experiment key.
		 */
		$keyed = apply_filters('cnab_experiments', $keyed);

		$out = [];
		foreach ((array) $keyed as $raw) {
			$experiment = is_array($raw) ? self::normalize($raw) : null;
			if ($experiment) {
				$out[$experiment['key']] = $experiment;
			}
		}
		return $out;
	}

	/**
	 * Only experiments that are currently running.
	 *
	 * @return array<string, array>
	 */
	public static function active(): array
	{
		return array_filter(self::all(), function ($experiment) {
			return self::STATUS_ACTIVE === $experiment['status'];
		});
	}

	/**
	 * Validate and normalize one experiment definition.
	 *
	 * Keys follow WordPress sanitize_key() rules: lowercase a-z, 0-9, _ and -.
	 * That is also what the Elementor widget and page meta box store.
	 *
	 * @return array|null Null when the definition is unusable.
	 */
	public static function normalize(array $raw): ?array
	{
		$key = self::clean_key((string) ($raw['key'] ?? ''));
		if ('' === $key) {
			return null;
		}

		$variants = [];
		$seen     = [];
		foreach ((array) ($raw['variants'] ?? []) as $variant) {
			if (! is_array($variant)) {
				continue;
			}
			$variant_key = self::clean_key((string) ($variant['key'] ?? ''));
			$weight      = (float) ($variant['weight'] ?? 0);
			if ('' === $variant_key || isset($seen[$variant_key]) || $weight < 0) {
				continue;
			}
			$seen[$variant_key] = true;
			$variants[]         = ['key' => $variant_key, 'weight' => $weight];
		}

		$total = array_sum(array_column($variants, 'weight'));

		$status = (string) ($raw['status'] ?? self::STATUS_ACTIVE);
		if (! in_array($status, [self::STATUS_ACTIVE, self::STATUS_PAUSED], true)) {
			$status = self::STATUS_PAUSED;
		}
		// An experiment without usable variants can never assign anyone.
		if (count($variants) < 1 || $total <= 0) {
			$status = self::STATUS_PAUSED;
		}

		$traffic = (float) ($raw['traffic'] ?? 100);
		$traffic = max(0.0, min(100.0, $traffic));

		return [
			'key'         => $key,
			'description' => (string) ($raw['description'] ?? ''),
			'status'      => $status,
			'traffic'     => $traffic,
			'variants'    => $variants,
			// For people analyzing results; not used for bucketing.
			'goal'        => (string) ($raw['goal'] ?? ''),
			'started_at'  => (string) ($raw['started_at'] ?? ''),
			'report_url'  => (string) ($raw['report_url'] ?? ''),
		];
	}

	/**
	 * Parse the admin's "control:50, test:50" variant syntax.
	 *
	 * A variant without a weight gets weight 1, so "control, test" is 50/50.
	 *
	 * @return array<int, array{key: string, weight: float}>
	 */
	public static function parse_variants(string $text): array
	{
		$variants = [];
		foreach (preg_split('/[,\n]+/', $text) as $part) {
			$part = trim($part);
			if ('' === $part) {
				continue;
			}
			$pieces = array_map('trim', explode(':', $part, 2));
			$key    = self::clean_key($pieces[0]);
			if ('' === $key) {
				continue;
			}
			$weight = isset($pieces[1]) && '' !== $pieces[1] && is_numeric($pieces[1]) ? (float) $pieces[1] : 1.0;
			$variants[] = ['key' => $key, 'weight' => $weight];
		}
		return $variants;
	}

	/**
	 * Inverse of parse_variants(), for showing the value in the admin form.
	 */
	public static function format_variants(array $variants): string
	{
		$parts = [];
		foreach ($variants as $variant) {
			$weight  = (float) $variant['weight'];
			$parts[] = $variant['key'] . ':' . (floor($weight) == $weight ? (string) (int) $weight : (string) $weight);
		}
		return implode(', ', $parts);
	}

	/**
	 * Same rules as WordPress sanitize_key(), without depending on WordPress.
	 */
	public static function clean_key(string $key): string
	{
		return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
	}
}
