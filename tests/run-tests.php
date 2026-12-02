<?php

/**
 * Standalone tests for the bucketing and experiment-config logic.
 * No WordPress or PHPUnit needed:
 *
 *     php tests/run-tests.php
 */

define('ABSPATH', __DIR__ . '/');

require __DIR__ . '/../includes/Bucketing.php';
require __DIR__ . '/../includes/Experiments.php';

use PHAB\Bucketing;
use PHAB\Experiments;

$failures = 0;
$passes   = 0;

function check(bool $condition, string $message): void
{
	global $failures, $passes;
	if ($condition) {
		$passes++;
	} else {
		$failures++;
		fwrite(STDERR, "FAIL: $message\n");
	}
}

function uuid_for(int $i): string
{
	$h = md5('phab-test-' . $i);
	return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-a' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
}

// ── 1. Fixed vectors (computed by tests/generate-vectors.py) ─────────────────

$vectors = json_decode(file_get_contents(__DIR__ . '/fixtures/vectors.json'), true);
check(is_array($vectors), 'vectors.json loads');

foreach ($vectors['hash_cases'] as $case) {
	$got = Bucketing::hash($case['key'], $case['value'], $case['salt']);
	check(abs($got - $case['hash']) < 1e-12, "hash({$case['key']}, {$case['value']}, '{$case['salt']}') = {$case['hash']}, got $got");
}

foreach ($vectors['experiments'] as $set) {
	$experiment = Experiments::normalize($set['experiment'] + ['status' => 'active']);
	$mismatches = 0;
	foreach ($set['assignments'] as $vid => $expected) {
		if (Bucketing::assign($experiment, $vid) !== $expected) {
			$mismatches++;
		}
	}
	check(0 === $mismatches, "{$experiment['key']}: all " . count($set['assignments']) . " vector assignments match ($mismatches mismatches)");
}

// ── 2. Determinism and distribution ──────────────────────────────────────────

$exp = Experiments::normalize([
	'key'      => 'dist_test',
	'traffic'  => 100,
	'variants' => [['key' => 'control', 'weight' => 50], ['key' => 'test', 'weight' => 50]],
]);
check(Bucketing::assign($exp, uuid_for(1)) === Bucketing::assign($exp, uuid_for(1)), 'same visitor, same variant');

$n      = 50000;
$counts = ['control' => 0, 'test' => 0];
for ($i = 0; $i < $n; $i++) {
	$counts[Bucketing::assign($exp, uuid_for($i))]++;
}
$share = $counts['test'] / $n;
check(abs($share - 0.5) < 0.01, "50/50 split within 1% (test share $share)");

$exp3 = Experiments::normalize([
	'key'      => 'three_way',
	'variants' => [['key' => 'control', 'weight' => 50], ['key' => 'b', 'weight' => 30], ['key' => 'c', 'weight' => 20]],
]);
$counts = ['control' => 0, 'b' => 0, 'c' => 0];
for ($i = 0; $i < $n; $i++) {
	$counts[Bucketing::assign($exp3, uuid_for($i))]++;
}
check(abs($counts['b'] / $n - 0.3) < 0.01 && abs($counts['c'] / $n - 0.2) < 0.01, '50/30/20 split within 1% (' . json_encode($counts) . ')');

// ── 3. Traffic ramp: raising traffic only adds visitors ─────────────────────

$ramp_10  = $exp;
$ramp_50  = $exp;
$ramp_10['traffic'] = 10;
$ramp_50['traffic'] = 50;
$in_10 = 0;
$in_50 = 0;
$moved = 0;
$lost  = 0;
for ($i = 0; $i < 20000; $i++) {
	$vid = uuid_for($i);
	$a   = Bucketing::assign($ramp_10, $vid);
	$b   = Bucketing::assign($ramp_50, $vid);
	if (null !== $a) {
		$in_10++;
		if (null === $b) {
			$lost++;
		} elseif ($a !== $b) {
			$moved++;
		}
	}
	if (null !== $b) {
		$in_50++;
	}
}
check(0 === $lost, "ramp 10%→50%: nobody dropped out ($lost)");
check(0 === $moved, "ramp 10%→50%: nobody changed variant ($moved)");
check(abs($in_10 / 20000 - 0.10) < 0.01, "10% traffic ≈ 10% (" . ($in_10 / 20000) . ')');
check(abs($in_50 / 20000 - 0.50) < 0.015, "50% traffic ≈ 50% (" . ($in_50 / 20000) . ')');

$zero = $exp;
$zero['traffic'] = 0;
check(null === Bucketing::assign($zero, uuid_for(3)), '0% traffic assigns nobody');

// Different experiments bucket independently.
$other         = $exp;
$other['key']  = 'other_test';
$same          = 0;
for ($i = 0; $i < 10000; $i++) {
	if (Bucketing::assign($exp, uuid_for($i)) === Bucketing::assign($other, uuid_for($i))) {
		$same++;
	}
}
check(abs($same / 10000 - 0.5) < 0.02, 'two 50/50 experiments are independent (' . ($same / 10000) . ' agree)');

// ── 4. Config parsing and normalization ─────────────────────────────────────

check(
	Experiments::parse_variants('control:50, test:50') === [['key' => 'control', 'weight' => 50.0], ['key' => 'test', 'weight' => 50.0]],
	'parse "control:50, test:50"'
);
check(
	Experiments::parse_variants("Control, Test") === [['key' => 'control', 'weight' => 1.0], ['key' => 'test', 'weight' => 1.0]],
	'parse unweighted, lowercases keys'
);
check(Experiments::parse_variants(' , :5,  ') === [], 'parse ignores empty parts');
check(Experiments::format_variants(Experiments::parse_variants('control:50, test:33.5')) === 'control:50, test:33.5', 'format round-trips');

check(null === Experiments::normalize(['key' => '']), 'normalize rejects empty key');

$n1 = Experiments::normalize(['key' => 'Bad Key!', 'traffic' => 250, 'status' => 'weird', 'variants' => [['key' => 'control', 'weight' => 1]]]);
check('badkey' === $n1['key'], 'normalize cleans key like sanitize_key');
check(100.0 === $n1['traffic'], 'normalize clamps traffic to 100');
check('paused' === $n1['status'], 'unknown status becomes paused');

$n2 = Experiments::normalize(['key' => 'x', 'status' => 'active', 'variants' => [['key' => 'control', 'weight' => 0]]]);
check('paused' === $n2['status'], 'all-zero weights forces paused');

$n3 = Experiments::normalize(['key' => 'x', 'status' => 'active', 'variants' => [
	['key' => 'control', 'weight' => 1], ['key' => 'control', 'weight' => 5], ['key' => 'neg', 'weight' => -1],
]]);
check(1 === count($n3['variants']), 'duplicate and negative-weight variants dropped');

check(null === Bucketing::pick_variant(['key' => 'x', 'variants' => []], uuid_for(1)), 'no variants → null');

// ─────────────────────────────────────────────────────────────────────────────

echo "$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
