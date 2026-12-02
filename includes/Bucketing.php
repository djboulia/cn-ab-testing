<?php

namespace PHAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Deterministic visitor bucketing for experiments.
 *
 * This class has no WordPress dependencies so it can be unit tested on its
 * own (see tests/run-tests.php) and ported to other platforms.
 *
 * The hash is the same scheme PostHog uses for its feature flags:
 *
 *     sha1("{experiment_key}.{visitor_id}{salt}"), first 15 hex digits,
 *     divided by 0xFFFFFFFFFFFFFFF  →  a float in [0, 1]
 *
 * Two independent hashes are used per experiment:
 *
 *   1. Traffic   — hash(key, id)            < traffic% → visitor is in the experiment
 *   2. Variant   — hash(key, id, "variant") → which variant, by weighted ranges
 *
 * Because the hashes are independent, raising an experiment's traffic % only
 * adds new visitors; nobody already in the experiment changes variant.
 *
 * DO NOT change the hash, separator or salts for running experiments: every
 * visitor would be re-bucketed. tests/fixtures/vectors.json pins the expected
 * output so accidental changes fail the tests.
 */
final class Bucketing
{
	/** 15 hex digits of 'F'. */
	const SCALE = 0xFFFFFFFFFFFFFFF;

	const VARIANT_SALT = 'variant';

	/**
	 * Hash a key + bucketing value to a float in [0, 1].
	 */
	public static function hash(string $key, string $bucketing_value, string $salt = ''): float
	{
		$hex = substr(sha1($key . '.' . $bucketing_value . $salt), 0, 15);
		return hexdec($hex) / self::SCALE;
	}

	/**
	 * Is this visitor part of the experiment's traffic allocation?
	 *
	 * @param array $experiment Normalized experiment (see Experiments::normalize()).
	 */
	public static function in_traffic(array $experiment, string $visitor_id): bool
	{
		$traffic = (float) ($experiment['traffic'] ?? 100);
		if ($traffic >= 100) {
			return true;
		}
		if ($traffic <= 0) {
			return false;
		}
		return self::hash($experiment['key'], $visitor_id) < $traffic / 100;
	}

	/**
	 * Pick a variant using the weighted ranges, ignoring traffic allocation.
	 *
	 * @return string|null Null only when the experiment has no usable variants.
	 */
	public static function pick_variant(array $experiment, string $visitor_id): ?string
	{
		$variants = $experiment['variants'] ?? [];
		$total    = 0.0;
		foreach ($variants as $variant) {
			$total += max(0.0, (float) $variant['weight']);
		}
		if ($total <= 0) {
			return null;
		}

		$h          = self::hash($experiment['key'], $visitor_id, self::VARIANT_SALT);
		$cumulative = 0.0;
		$last       = null;
		foreach ($variants as $variant) {
			$weight = max(0.0, (float) $variant['weight']);
			if ($weight <= 0) {
				continue;
			}
			$last        = $variant['key'];
			$cumulative += $weight / $total;
			if ($h < $cumulative) {
				return $variant['key'];
			}
		}
		// Floating-point rounding can leave h == 1.0 just past the last range.
		return $last;
	}

	/**
	 * Full assignment: null when the visitor is outside the traffic allocation.
	 */
	public static function assign(array $experiment, string $visitor_id): ?string
	{
		if (! self::in_traffic($experiment, $visitor_id)) {
			return null;
		}
		return self::pick_variant($experiment, $visitor_id);
	}
}
