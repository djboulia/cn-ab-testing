<?php

namespace PHAB\Admin;

use PHAB\Experiments;
use PHAB\RestApi;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * WP Admin settings page.
 * Located at Settings → A/B Testing.
 */
class Settings
{

	const SLUG = 'phab-settings';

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
		add_action('admin_menu',    [$this, 'add_menu']);
		add_action('admin_init',    [$this, 'register_settings']);
		add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
	}

	// -------------------------------------------------------------------------
	// Menu
	// -------------------------------------------------------------------------

	public function add_menu()
	{
		add_options_page(
			__('A/B Testing Settings', 'posthog-ab'),
			__('A/B Testing', 'posthog-ab'),
			'manage_options',
			self::SLUG,
			[$this, 'render_page']
		);
	}

	// -------------------------------------------------------------------------
	// Settings API
	// -------------------------------------------------------------------------

	public function register_settings()
	{
		register_setting('phab_settings_group', PHAB_OPTION_KEY, [
			'sanitize_callback' => [$this, 'sanitize'],
		]);

		// ── Experiments ───────────────────────────────────────────────────────
		add_settings_section(
			'phab_experiments',
			__('Experiments', 'posthog-ab'),
			[$this, 'render_experiments_section'],
			self::SLUG
		);

		// ── General ───────────────────────────────────────────────────────────
		add_settings_section(
			'phab_general',
			__('General', 'posthog-ab'),
			function () {
				echo '<p>' . esc_html(sprintf(
					/* translators: %s: REST endpoint URL */
					__('Assignments endpoint: %s', 'posthog-ab'),
					RestApi::url()
				)) . '</p>';
			},
			self::SLUG
		);

		add_settings_field('heap_enabled',  __('Send exposures to Heap', 'posthog-ab'), [$this, 'field_heap_enabled'],  self::SLUG, 'phab_general');
		add_settings_field('cache_ttl',     __('Recheck interval', 'posthog-ab'),       [$this, 'field_cache_ttl'],     self::SLUG, 'phab_general');
		add_settings_field('cookie_domain', __('Visitor cookie domain', 'posthog-ab'),  [$this, 'field_cookie_domain'], self::SLUG, 'phab_general');
	}

	public function sanitize($input)
	{
		$input  = is_array($input) ? $input : [];
		$output = [];

		// General.
		$output['heap_enabled']  = ! empty($input['heap_enabled']);
		$output['cache_ttl']     = max(0, (int) ($input['cache_ttl'] ?? RestApi::DEFAULT_TTL));
		$output['cookie_domain'] = preg_replace('/[^a-z0-9.\-]/', '', strtolower((string) ($input['cookie_domain'] ?? '')));

		// Experiments.
		$experiments = [];
		$seen        = [];
		foreach ((array) ($input['experiments'] ?? []) as $row) {
			if (! is_array($row)) {
				continue;
			}
			$key = sanitize_key($row['key'] ?? '');
			if ('' === $key) {
				continue; // blank row
			}
			if (isset($seen[$key])) {
				add_settings_error(PHAB_OPTION_KEY, 'phab_dup_' . $key, sprintf(
					/* translators: %s: experiment key */
					__('Experiment "%s" is listed more than once; only the first row was kept.', 'posthog-ab'),
					$key
				), 'warning');
				continue;
			}
			$seen[$key] = true;

			$variants = $this->sanitize_variants($row['variants'] ?? [], $key);
			$status   = ('active' === ($row['status'] ?? '')) ? Experiments::STATUS_ACTIVE : Experiments::STATUS_PAUSED;
			$total    = array_sum(array_column($variants, 'weight'));

			if (! $variants || $total <= 0) {
				$variants = Experiments::parse_variants('control:50, test:50');
				$status   = Experiments::STATUS_PAUSED;
				add_settings_error(PHAB_OPTION_KEY, 'phab_variants_' . $key, sprintf(
					/* translators: %s: experiment key */
					__('Experiment "%s" had no variants with a share above 0%%. It was reset to control 50%% / test 50%% and paused.', 'posthog-ab'),
					$key
				), 'warning');
			} elseif (abs($total - 100) > 0.5) {
				add_settings_error(PHAB_OPTION_KEY, 'phab_total_' . $key, sprintf(
					/* translators: 1: experiment key, 2: total percentage */
					__('The variant shares for "%1$s" add up to %2$s%% instead of 100%%. They are applied in proportion (e.g. 30%% and 30%% split visitors 50/50).', 'posthog-ab'),
					$key,
					round($total, 2)
				), 'warning');
			}
			if ($variants && ! in_array('control', array_column($variants, 'key'), true)) {
				add_settings_error(PHAB_OPTION_KEY, 'phab_control_' . $key, sprintf(
					/* translators: %s: experiment key */
					__('Experiment "%s" has no "control" variant. Widgets and page tests show their first (control) slot only to visitors assigned "control".', 'posthog-ab'),
					$key
				), 'warning');
			}

			$experiments[] = [
				'key'         => $key,
				'description' => sanitize_text_field($row['description'] ?? ''),
				'status'      => $status,
				'traffic'     => max(0, min(100, (float) ($row['traffic'] ?? 100))),
				'variants'    => $variants,
				'goal'        => sanitize_text_field($row['goal'] ?? ''),
				'started_at'  => $this->sanitize_start_date($row['started_at'] ?? '', $status),
				'report_url'  => esc_url_raw(trim((string) ($row['report_url'] ?? '')), ['http', 'https']),
			];
		}
		$output['experiments'] = $experiments;

		return $output;
	}

	/**
	 * Y-m-d start date. Filled in with today when an experiment is active
	 * and has no start date yet (i.e. the first time it is activated).
	 */
	private function sanitize_start_date($value, string $status): string
	{
		$value = trim((string) $value);
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			return $value;
		}
		return Experiments::STATUS_ACTIVE === $status ? current_time('Y-m-d') : '';
	}

	/**
	 * Variants from the form (rows of key + weight), or the older
	 * "control:50, test:50" text format.
	 */
	private function sanitize_variants($raw, string $experiment_key): array
	{
		if (is_string($raw)) {
			return Experiments::parse_variants($raw);
		}
		$variants = [];
		$seen     = [];
		foreach ((array) $raw as $row) {
			if (! is_array($row)) {
				continue;
			}
			$key = sanitize_key($row['key'] ?? '');
			if ('' === $key) {
				continue;
			}
			if (isset($seen[$key])) {
				add_settings_error(PHAB_OPTION_KEY, 'phab_dupvar_' . $experiment_key . '_' . $key, sprintf(
					/* translators: 1: variant name, 2: experiment key */
					__('Variant "%1$s" appears more than once in "%2$s"; only the first was kept.', 'posthog-ab'),
					$key,
					$experiment_key
				), 'warning');
				continue;
			}
			$seen[$key]  = true;
			$variants[] = [
				'key'    => $key,
				'weight' => max(0.0, min(100.0, (float) ($row['weight'] ?? 0))),
			];
		}
		return $variants;
	}

	// -------------------------------------------------------------------------
	// Field renderers
	// -------------------------------------------------------------------------

	private function settings(): array
	{
		$settings = get_option(PHAB_OPTION_KEY, []);
		return is_array($settings) ? $settings : [];
	}

	public function field_heap_enabled()
	{
		$settings = $this->settings();
		$checked  = ! isset($settings['heap_enabled']) || $settings['heap_enabled'];
		printf(
			'<label><input type="checkbox" name="%s[heap_enabled]" value="1" %s> %s</label>',
			esc_attr(PHAB_OPTION_KEY),
			checked($checked, true, false),
			esc_html__('Set exp_<key> user/event properties and send an "Experiment Viewed" event when a visitor sees a test.', 'posthog-ab')
		);
		echo '<p class="description">' . esc_html__('Heap must already be installed on the site. A "phab:exposure" DOM event is always dispatched, for other analytics tools.', 'posthog-ab') . '</p>';
	}

	public function field_cache_ttl()
	{
		$settings = $this->settings();
		$value    = isset($settings['cache_ttl']) ? (int) $settings['cache_ttl'] : RestApi::DEFAULT_TTL;
		printf(
			'<input type="number" min="0" step="1" name="%s[cache_ttl]" value="%d" class="small-text"> %s',
			esc_attr(PHAB_OPTION_KEY),
			$value,
			esc_html__('seconds', 'posthog-ab')
		);
		echo '<p class="description">' . esc_html__('How long browsers reuse a visitor\'s stored assignments before checking again. Pausing a test takes effect within this time. 0 = check on every page view.', 'posthog-ab') . '</p>';
	}

	public function field_cookie_domain()
	{
		$settings = $this->settings();
		$value    = $settings['cookie_domain'] ?? '';
		printf(
			'<input type="text" name="%s[cookie_domain]" value="%s" class="regular-text" placeholder=".example.org">',
			esc_attr(PHAB_OPTION_KEY),
			esc_attr($value)
		);
		echo '<p class="description">' . esc_html__('Leave blank for this site only. Set a parent domain (e.g. .example.org) to share the visitor ID, and so the assigned variants, with apps on subdomains.', 'posthog-ab') . '</p>';
	}

	/**
	 * Load the experiment editor's script and styles on this page only.
	 */
	public function enqueue_assets($hook)
	{
		if ('settings_page_' . self::SLUG !== $hook) {
			return;
		}
		wp_enqueue_style('phab-admin-settings', PHAB_URL . 'assets/css/admin-settings.css', [], PHAB_VERSION);
		wp_enqueue_script('phab-admin-settings', PHAB_URL . 'assets/js/admin-settings.js', [], PHAB_VERSION, true);
	}

	public function render_experiments_section()
	{
		$settings    = $this->settings();
		$experiments = is_array($settings['experiments'] ?? null) ? array_values($settings['experiments']) : [];
		$usage       = $this->experiment_usage();

		echo '<p class="phab-intro">' . esc_html__('Widgets and page tests refer to an experiment by its key. Each visitor is assigned a variant on the server and keeps it on every visit.', 'posthog-ab') . '</p>';
		echo '<ul class="phab-help">';
		echo '<li>' . esc_html__('Visitors in experiment: visitors left out see the control and are not counted. Raising it later only adds visitors; nobody already included changes variant.', 'posthog-ab') . '</li>';
		echo '<li>' . esc_html__('Variants: the first is always the control (the page as it is today). Other names must match the widget\'s second variant name, or the page test\'s Variant Key.', 'posthog-ab') . '</li>';
		echo '<li>' . esc_html__('Don\'t change shares or remove variants while a test is running; that moves visitors between variants.', 'posthog-ab') . '</li>';
		echo '</ul>';
		?>
		<div class="phab-experiments" data-next-index="<?php echo esc_attr((string) max(1, count($experiments))); ?>">
			<?php
			if ($experiments) {
				foreach ($experiments as $i => $exp) {
					$this->render_experiment_card((string) $i, $exp, $usage[$exp['key']] ?? null);
				}
			} else {
				$this->render_experiment_card('0', null, null);
			}
			?>
		</div>
		<p>
			<button type="button" class="button phab-add-experiment">+ <?php esc_html_e('Add experiment', 'posthog-ab'); ?></button>
		</p>
		<template id="phab-experiment-template">
			<?php $this->render_experiment_card('__I__', null, null); ?>
		</template>
		<template id="phab-variant-template">
			<?php $this->render_variant_row('__I__', '__J__', '', 0, false); ?>
		</template>
		<?php
		if (has_filter('phab_experiments')) {
			echo '<p><em>' . esc_html__('Note: code on this site uses the phab_experiments filter, so the experiments actually served may differ from what is shown here.', 'posthog-ab') . '</em></p>';
		}
	}

	/**
	 * One experiment's editor. $exp is null for a new, unsaved experiment.
	 */
	private function render_experiment_card(string $i, ?array $exp, ?array $usage): void
	{
		$prefix   = PHAB_OPTION_KEY . '[experiments][' . $i . ']';
		$is_new   = null === $exp;
		$key      = $exp['key'] ?? '';
		$desc     = $exp['description'] ?? '';
		$status   = $exp['status'] ?? Experiments::STATUS_PAUSED;
		$traffic  = $exp ? (float) $exp['traffic'] : 100.0;
		$goal       = (string) ($exp['goal'] ?? '');
		$started    = (string) ($exp['started_at'] ?? '');
		$report_url = (string) ($exp['report_url'] ?? '');
		$variants = $exp ? self::as_percentages($exp['variants']) : [
			['key' => 'control', 'weight' => 50.0],
			['key' => 'test', 'weight' => 50.0],
		];
		?>
		<div class="phab-exp<?php echo $is_new ? ' phab-exp-new' : ''; ?>" data-index="<?php echo esc_attr($i); ?>" data-next-variant="<?php echo esc_attr((string) count($variants)); ?>">
			<div class="phab-exp-header">
				<?php if ($is_new) : ?>
					<label class="phab-field phab-field-key">
						<span><?php esc_html_e('Experiment key', 'posthog-ab'); ?></span>
						<input type="text" name="<?php echo esc_attr($prefix . '[key]'); ?>" value="" placeholder="donate_cta" pattern="[a-z0-9_\-]+" title="<?php esc_attr_e('Lowercase letters, numbers, _ and -', 'posthog-ab'); ?>">
					</label>
				<?php else : ?>
					<div class="phab-field phab-field-key">
						<span><?php esc_html_e('Experiment key', 'posthog-ab'); ?></span>
						<code class="phab-key"><?php echo esc_html($key); ?></code>
						<input type="hidden" name="<?php echo esc_attr($prefix . '[key]'); ?>" value="<?php echo esc_attr($key); ?>">
						<span class="phab-usage"><?php echo esc_html($this->usage_label($usage)); ?></span>
					</div>
				<?php endif; ?>
				<label class="phab-field phab-field-status">
					<span><?php esc_html_e('Status', 'posthog-ab'); ?></span>
					<select name="<?php echo esc_attr($prefix . '[status]'); ?>">
						<option value="active" <?php selected($status, Experiments::STATUS_ACTIVE); ?>><?php esc_html_e('Active', 'posthog-ab'); ?></option>
						<option value="paused" <?php selected($status, Experiments::STATUS_PAUSED); ?>><?php esc_html_e('Paused', 'posthog-ab'); ?></option>
					</select>
				</label>
				<button type="button" class="button-link phab-remove-experiment"><?php esc_html_e('Remove', 'posthog-ab'); ?></button>
			</div>

			<label class="phab-field phab-field-desc">
				<span><?php esc_html_e('Description', 'posthog-ab'); ?></span>
				<input type="text" name="<?php echo esc_attr($prefix . '[description]'); ?>" value="<?php echo esc_attr($desc); ?>" placeholder="<?php esc_attr_e('What is being tested, and the goal', 'posthog-ab'); ?>">
			</label>

			<div class="phab-field phab-field-traffic">
				<label for="<?php echo esc_attr('phab-traffic-' . $i); ?>"><?php esc_html_e('Visitors in experiment', 'posthog-ab'); ?></label>
				<span class="phab-percent">
					<input type="number" id="<?php echo esc_attr('phab-traffic-' . $i); ?>" min="0" max="100" step="any" name="<?php echo esc_attr($prefix . '[traffic]'); ?>" value="<?php echo esc_attr(self::number($traffic)); ?>">%
				</span>
			</div>

			<div class="phab-field phab-field-variants">
				<span><?php esc_html_e('Variants', 'posthog-ab'); ?></span>
				<table class="phab-variants">
					<thead>
						<tr>
							<th><?php esc_html_e('Name', 'posthog-ab'); ?></th>
							<th><?php esc_html_e('Share of visitors', 'posthog-ab'); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e('Remove', 'posthog-ab'); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ($variants as $j => $variant) {
							$this->render_variant_row($i, (string) $j, $variant['key'], (float) $variant['weight'], 0 === $j && 'control' === $variant['key']);
						}
						?>
					</tbody>
					<tfoot>
						<tr>
							<td>
								<button type="button" class="button button-small phab-add-variant">+ <?php esc_html_e('Add variant', 'posthog-ab'); ?></button>
								<button type="button" class="button button-small phab-split-evenly"><?php esc_html_e('Split evenly', 'posthog-ab'); ?></button>
							</td>
							<td class="phab-total" aria-live="polite"></td>
							<td></td>
						</tr>
					</tfoot>
				</table>
			</div>

			<div class="phab-field phab-field-results">
				<span><?php esc_html_e('Measuring results', 'posthog-ab'); ?></span>
				<div class="phab-results-grid">
					<label>
						<span><?php esc_html_e('Goal (Heap event name)', 'posthog-ab'); ?></span>
						<input type="text" name="<?php echo esc_attr($prefix . '[goal]'); ?>" value="<?php echo esc_attr($goal); ?>" placeholder="<?php esc_attr_e('Goal: Donation completed', 'posthog-ab'); ?>">
					</label>
					<label>
						<span><?php esc_html_e('Started on', 'posthog-ab'); ?></span>
						<input type="date" name="<?php echo esc_attr($prefix . '[started_at]'); ?>" value="<?php echo esc_attr($started); ?>">
					</label>
					<label class="phab-results-url">
						<span><?php esc_html_e('Heap report link', 'posthog-ab'); ?></span>
						<input type="url" name="<?php echo esc_attr($prefix . '[report_url]'); ?>" value="<?php echo esc_attr($report_url); ?>" placeholder="https://heapanalytics.com/app/...">
					</label>
				</div>
				<p class="description">
					<?php
					if ($started && Experiments::STATUS_ACTIVE === $status) {
						$days = self::days_since($started);
						echo esc_html(sprintf(
							/* translators: %d: number of days */
							_n('Running for %d day.', 'Running for %d days.', $days, 'posthog-ab'),
							$days
						)) . ' ';
					}
					esc_html_e('The start date is filled in when the experiment is first set to Active. Change it if you restart the test.', 'posthog-ab');
					?>
				</p>
				<?php if ($report_url) : ?>
					<p><a class="button button-primary" href="<?php echo esc_url($report_url); ?>" target="_blank" rel="noopener"><?php esc_html_e('View results in Heap', 'posthog-ab'); ?> &rarr;</a></p>
				<?php endif; ?>
				<?php if (! $is_new) : ?>
					<?php $this->render_results_guide($exp); ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Step-by-step Heap instructions, filled in with this experiment's values.
	 */
	private function render_results_guide(array $exp): void
	{
		$key        = $exp['key'];
		$goal       = trim((string) ($exp['goal'] ?? ''));
		$started    = (string) ($exp['started_at'] ?? '');
		$report_url = (string) ($exp['report_url'] ?? '');
		$shares     = implode(', ', array_map(function ($v) {
			return $v['key'] . ' ' . self::number((float) $v['weight']) . '%';
		}, self::as_percentages($exp['variants'])));
		$date_fmt   = get_option('date_format') ?: 'Y-m-d';
		$start_text = $started ? date_i18n($date_fmt, strtotime($started)) : __('the day the experiment was set to Active', 'posthog-ab');
		$min_end    = $started ? date_i18n($date_fmt, strtotime($started . ' +14 days')) : '';
		$traffic    = (float) $exp['traffic'];
		?>
		<details class="phab-guide"<?php echo $report_url ? '' : ' open'; ?>>
			<summary><?php esc_html_e('How to check results in Heap', 'posthog-ab'); ?></summary>
			<ol>
				<li>
					<?php esc_html_e('In Heap, create a new Funnel chart (or start from Heap\'s chart template "How does my experiment affect conversion rate?").', 'posthog-ab'); ?>
				</li>
				<li>
					<?php esc_html_e('First step: the event', 'posthog-ab'); ?> <code>Experiment Viewed</code>,
					<?php esc_html_e('filtered where', 'posthog-ab'); ?> <code>experiment</code> <?php esc_html_e('equals', 'posthog-ab'); ?> <code><?php echo esc_html($key); ?></code>.
				</li>
				<li>
					<?php esc_html_e('Second step: the goal event', 'posthog-ab'); ?>
					<?php if ('' !== $goal) : ?>
						<code><?php echo esc_html($goal); ?></code>.
					<?php else : ?>
						<em><?php esc_html_e('(not set yet; fill in "Goal" above, e.g. the donation confirmation page view)', 'posthog-ab'); ?></em>.
					<?php endif; ?>
				</li>
				<li>
					<?php esc_html_e('Group by the property', 'posthog-ab'); ?> <code>variant</code>.
				</li>
				<li>
					<?php
					echo esc_html(sprintf(
						/* translators: %s: start date */
						__('Date range: from %s to today. Count unique users, and exclude internal or staff traffic if your Heap account has a filter for it.', 'posthog-ab'),
						$start_text
					));
					?>
				</li>
				<li>
					<?php
					echo esc_html(sprintf(
						/* translators: %s: e.g. "control 50%, test 50%" */
						__('Check the split first: the number of users in each variant should be close to %s. If it is far off, something is wrong with the setup; ask for help before reading the results.', 'posthog-ab'),
						$shares
					));
					if ($traffic < 100) {
						echo ' ' . esc_html(sprintf(
							/* translators: %s: percentage */
							__('(Only %s%% of visitors are in this experiment, so totals will be lower than the page\'s traffic.)', 'posthog-ab'),
							self::number($traffic)
						));
					}
					?>
				</li>
				<li>
					<?php esc_html_e('Compare the conversion rate of each variant with control.', 'posthog-ab'); ?>
					<?php
					if ($min_end) {
						echo esc_html(sprintf(
							/* translators: %s: date */
							__('As a rule of thumb, don\'t pick a winner before %s (two full weeks), and only when the difference has held steady for several days. Small differences on small numbers are usually noise.', 'posthog-ab'),
							$min_end
						));
					} else {
						esc_html_e('As a rule of thumb, run for at least two full weeks, and only pick a winner when the difference has held steady for several days. Small differences on small numbers are usually noise.', 'posthog-ab');
					}
					?>
				</li>
				<li>
					<?php esc_html_e('Save the chart, add it to your team\'s experiments dashboard, and paste its link into "Heap report link" above so everyone can open it with one click.', 'posthog-ab'); ?>
				</li>
			</ol>
		</details>
		<?php
	}

	/** Whole days from a Y-m-d date to today (site timezone). */
	private static function days_since(string $date): int
	{
		$start = strtotime($date . ' 00:00:00');
		$today = strtotime(current_time('Y-m-d') . ' 00:00:00');
		return max(0, (int) floor(($today - $start) / DAY_IN_SECONDS));
	}

	private function render_variant_row(string $i, string $j, string $key, float $weight, bool $locked): void
	{
		$prefix = PHAB_OPTION_KEY . '[experiments][' . $i . '][variants][' . $j . ']';
		?>
		<tr class="phab-variant">
			<td>
				<?php if ($locked) : ?>
					<input type="text" name="<?php echo esc_attr($prefix . '[key]'); ?>" value="control" readonly class="phab-variant-key phab-locked" aria-label="<?php esc_attr_e('Variant name', 'posthog-ab'); ?>">
				<?php else : ?>
					<input type="text" name="<?php echo esc_attr($prefix . '[key]'); ?>" value="<?php echo esc_attr($key); ?>" class="phab-variant-key" placeholder="test" pattern="[a-z0-9_\-]+" title="<?php esc_attr_e('Lowercase letters, numbers, _ and -', 'posthog-ab'); ?>" aria-label="<?php esc_attr_e('Variant name', 'posthog-ab'); ?>">
				<?php endif; ?>
			</td>
			<td>
				<span class="phab-percent">
					<input type="number" min="0" max="100" step="any" name="<?php echo esc_attr($prefix . '[weight]'); ?>" value="<?php echo esc_attr(self::number($weight)); ?>" class="phab-variant-weight" aria-label="<?php esc_attr_e('Share of visitors (%)', 'posthog-ab'); ?>">%
				</span>
			</td>
			<td>
				<?php if (! $locked) : ?>
					<button type="button" class="button-link phab-remove-variant" aria-label="<?php esc_attr_e('Remove variant', 'posthog-ab'); ?>">&times;</button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Show stored weights as percentages adding up to 100.
	 */
	private static function as_percentages(array $variants): array
	{
		$total = array_sum(array_map(function ($v) {
			return max(0, (float) $v['weight']);
		}, $variants));
		if ($total <= 0) {
			return $variants;
		}
		return array_map(function ($v) use ($total) {
			return ['key' => $v['key'], 'weight' => round(max(0, (float) $v['weight']) / $total * 100, 2)];
		}, $variants);
	}

	/** "50" rather than "50.0"; keeps decimals when present. */
	private static function number(float $n): string
	{
		return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
	}

	/**
	 * Widget and page-test counts per experiment key.
	 *
	 * @return array<string, array{widgets: int, pages: int}>
	 */
	private function experiment_usage(): array
	{
		$usage = [];
		foreach ($this->get_ab_widget_instances() as $row) {
			$k = (string) $row['flag_key'];
			$usage[$k]['widgets'] = ($usage[$k]['widgets'] ?? 0) + 1;
		}
		foreach ($this->get_page_variants() as $row) {
			$k = (string) $row['flag_key'];
			$usage[$k]['pages'] = ($usage[$k]['pages'] ?? 0) + 1;
		}
		return $usage;
	}

	private function usage_label(?array $usage): string
	{
		$widgets = (int) ($usage['widgets'] ?? 0);
		$pages   = (int) ($usage['pages'] ?? 0);
		if (! $widgets && ! $pages) {
			return __('Not used by any widget or page yet', 'posthog-ab');
		}
		$parts = [];
		if ($widgets) {
			/* translators: %d: number of widgets */
			$parts[] = sprintf(_n('%d widget', '%d widgets', $widgets, 'posthog-ab'), $widgets);
		}
		if ($pages) {
			/* translators: %d: number of page tests */
			$parts[] = sprintf(_n('%d page test', '%d page tests', $pages, 'posthog-ab'), $pages);
		}
		/* translators: %s: e.g. "2 widgets, 1 page test" */
		return sprintf(__('Used by %s', 'posthog-ab'), implode(', ', $parts));
	}

	/**
	 * Status label for an experiment key used by a widget or page test.
	 */
	private function experiment_status_label(string $key): string
	{
		static $all = null;
		if (null === $all) {
			$all = Experiments::all();
		}
		if (! isset($all[$key])) {
			return __('Not configured', 'posthog-ab');
		}
		return Experiments::STATUS_ACTIVE === $all[$key]['status']
			? __('Active', 'posthog-ab')
			: __('Paused', 'posthog-ab');
	}


	// -------------------------------------------------------------------------
	// Page variant index
	// -------------------------------------------------------------------------

	/**
	 * Returns all pages/posts that have an active page-level A/B test configured.
	 * Queries by the presence of a non-empty flag_key in the meta.
	 */
	private function get_page_variants(): array
	{
		global $wpdb;

		// We store the meta as a serialised array; the quickest way to find
		// rows with a non-empty flag_key is a LIKE on the serialised value.
		$results = $wpdb->get_results($wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, p.post_status, pm.meta_value
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE pm.meta_key = %s
			   AND pm.meta_value LIKE %s
			   AND p.post_status != 'trash'
			 ORDER BY p.post_title ASC",
			\PHAB\Admin\PageMeta::META_KEY,
			'%' . $wpdb->esc_like('flag_key') . '%'
		));

		$rows = [];
		foreach ($results as $row) {
			$data = maybe_unserialize($row->meta_value);
			if (empty($data['flag_key'])) {
				continue;  // skip rows where flag_key is actually empty
			}
			$rows[] = [
				'id'          => (int) $row->ID,
				'title'       => $row->post_title ?: __('(no title)', 'posthog-ab'),
				'post_type'   => $row->post_type,
				'post_status' => $row->post_status,
				'flag_key'    => $data['flag_key'],
				'variant_key' => $data['variant_key'] ?? 'test',
				'variant_url' => $data['variant_url'] ?? '',
			];
		}
		return $rows;
	}

	// -------------------------------------------------------------------------
	// Widget A/B index
	// -------------------------------------------------------------------------

	/**
	 * Recursively walks an Elementor elements tree and collects every
	 * phab-container widget's settings along with the post it lives in.
	 */
	private function collect_ab_widgets(array $elements, int $post_id, string $post_title, string $post_type, string $post_status, array &$out): void
	{
		foreach ($elements as $el) {
			if (($el['widgetType'] ?? '') === 'phab-container') {
				$s = $el['settings'] ?? [];
				if (! empty($s['flag_key'])) {
					$out[] = [
						'id'             => $post_id,
						'title'          => $post_title,
						'post_type'      => $post_type,
						'post_status'    => $post_status,
						'flag_key'       => $s['flag_key'],
						// The widget uses its second variant's name as the variant key.
						'variant_key'    => sanitize_key($s['items'][1]['item_title'] ?? 'test'),
					];
				}
			}
			// Recurse into child elements (sections → columns → widgets, or containers).
			if (! empty($el['elements'])) {
				$this->collect_ab_widgets($el['elements'], $post_id, $post_title, $post_type, $post_status, $out);
			}
		}
	}

	/**
	 * Returns every phab-container widget instance found across all published content.
	 */
	private function get_ab_widget_instances(): array
	{
		global $wpdb;

		$results = $wpdb->get_results($wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, p.post_status, pm.meta_value
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_elementor_data'
			   AND pm.meta_value LIKE %s
			   AND p.post_status = 'publish'
			 ORDER BY p.post_title ASC",
			'%' . $wpdb->esc_like('phab-container') . '%'
		));

		$rows = [];
		foreach ($results as $row) {
			$data = json_decode($row->meta_value, true);
			if (! is_array($data)) {
				continue;
			}
			$this->collect_ab_widgets(
				$data,
				(int) $row->ID,
				$row->post_title ?: __('(no title)', 'posthog-ab'),
				$row->post_type,
				$row->post_status,
				$rows
			);
		}
		return $rows;
	}

	private function render_ab_widgets_table(): void
	{
		$rows = $this->get_ab_widget_instances();
?>
		<h2><?php esc_html_e('Active Widget A/B Tests', 'posthog-ab'); ?></h2>
		<p><?php esc_html_e('Every A/B widget instance found across all Elementor-built pages and posts.', 'posthog-ab'); ?></p>
		<?php if (empty($rows)) : ?>
			<p><em><?php esc_html_e('No A/B widgets found. Add the widget to any Elementor page to get started.', 'posthog-ab'); ?></em></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px;">
				<thead>
					<tr>
						<th><?php esc_html_e('Page / Post', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Type', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Status', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Experiment Key', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Experiment Status', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Variant Key', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Actions', 'posthog-ab'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($rows as $row) :
						$edit_url     = get_edit_post_link($row['id']) . '&action=elementor';
						$view_url     = get_permalink($row['id']);
					?>
						<tr>
							<td>
								<strong>
									<a href="<?php echo esc_url($edit_url); ?>">
										<?php echo esc_html($row['title']); ?>
									</a>
								</strong>
							</td>
							<td><?php echo esc_html($row['post_type']); ?></td>
							<td><?php echo esc_html(ucfirst($row['post_status'])); ?></td>
							<td><code><?php echo esc_html($row['flag_key']); ?></code></td>
							<td><?php echo esc_html($this->experiment_status_label((string) $row['flag_key'])); ?></td>
							<td><code><?php echo esc_html($row['variant_key']); ?></code></td>
							<td>
								<a href="<?php echo esc_url($edit_url); ?>" class="button button-small">
									<?php esc_html_e('Edit', 'posthog-ab'); ?>
								</a>
								<?php if ('publish' === $row['post_status'] && $view_url) : ?>
									<a href="<?php echo esc_url($view_url); ?>" class="button button-small" target="_blank" rel="noopener">
										<?php esc_html_e('View', 'posthog-ab'); ?>
									</a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif;
	}

	private function render_page_variants_table(): void
	{
		$rows = $this->get_page_variants();
		?>
		<h2><?php esc_html_e('Active Page Variant Tests', 'posthog-ab'); ?></h2>
		<p><?php esc_html_e('All pages and posts with a page-level A/B test configured.', 'posthog-ab'); ?></p>
		<?php if (empty($rows)) : ?>
			<p><em><?php esc_html_e('No page variant tests configured yet. Edit any page or post and fill in the "A/B Page Test" sidebar box to add one.', 'posthog-ab'); ?></em></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px;">
				<thead>
					<tr>
						<th><?php esc_html_e('Page / Post', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Type', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Status', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Experiment Key', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Experiment Status', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Variant Key', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Variant URL', 'posthog-ab'); ?></th>
						<th><?php esc_html_e('Actions', 'posthog-ab'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($rows as $row) :
						$edit_url    = get_edit_post_link($row['id']);
						$view_url    = get_permalink($row['id']);
						$status_label = ucfirst($row['post_status']);
					?>
						<tr>
							<td>
								<strong>
									<a href="<?php echo esc_url($edit_url); ?>">
										<?php echo esc_html($row['title']); ?>
									</a>
								</strong>
							</td>
							<td><?php echo esc_html($row['post_type']); ?></td>
							<td><?php echo esc_html($status_label); ?></td>
							<td><code><?php echo esc_html($row['flag_key']); ?></code></td>
							<td><?php echo esc_html($this->experiment_status_label((string) $row['flag_key'])); ?></td>
							<td><code><?php echo esc_html($row['variant_key']); ?></code></td>
							<td>
								<?php if ($row['variant_url']) : ?>
									<a href="<?php echo esc_url($row['variant_url']); ?>" target="_blank" rel="noopener">
										<?php echo esc_html($row['variant_url']); ?>
									</a>
								<?php else : ?>
									<em style="color:#999;"><?php esc_html_e('Not set', 'posthog-ab'); ?></em>
								<?php endif; ?>
							</td>
							<td>
								<a href="<?php echo esc_url($edit_url); ?>" class="button button-small">
									<?php esc_html_e('Edit', 'posthog-ab'); ?>
								</a>
								<?php if ('publish' === $row['post_status'] && $view_url) : ?>
									<a href="<?php echo esc_url($view_url); ?>" class="button button-small" target="_blank" rel="noopener">
										<?php esc_html_e('View', 'posthog-ab'); ?>
									</a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif;
	}

	// -------------------------------------------------------------------------
	// Page render
	// -------------------------------------------------------------------------

	public function render_page()
	{
		if (! current_user_can('manage_options')) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e('A/B Testing Settings', 'posthog-ab'); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields('phab_settings_group');
				do_settings_sections(self::SLUG);
				submit_button();
				?>
			</form>

			<hr>
			<?php $this->render_ab_widgets_table(); ?>

			<hr>
			<?php $this->render_page_variants_table(); ?>
		</div>
<?php
	}
}
