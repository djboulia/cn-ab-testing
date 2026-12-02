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

	/** Blank rows shown under the existing experiments for adding new ones. */
	const BLANK_ROWS = 3;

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

			$variants = Experiments::parse_variants((string) ($row['variants'] ?? ''));
			$status   = ('active' === ($row['status'] ?? '')) ? Experiments::STATUS_ACTIVE : Experiments::STATUS_PAUSED;

			if (! $variants || array_sum(array_column($variants, 'weight')) <= 0) {
				$variants = Experiments::parse_variants('control:50, test:50');
				$status   = Experiments::STATUS_PAUSED;
				add_settings_error(PHAB_OPTION_KEY, 'phab_variants_' . $key, sprintf(
					/* translators: %s: experiment key */
					__('Experiment "%s" had no valid variants. It was reset to "control:50, test:50" and paused.', 'posthog-ab'),
					$key
				), 'warning');
			} elseif (! in_array('control', array_column($variants, 'key'), true)) {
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
			];
		}
		$output['experiments'] = $experiments;

		return $output;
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

	public function render_experiments_section()
	{
		$settings    = $this->settings();
		$experiments = is_array($settings['experiments'] ?? null) ? $settings['experiments'] : [];
		$name        = PHAB_OPTION_KEY . '[experiments]';

		echo '<p>' . esc_html__('Each experiment key is used by A/B widgets and page tests. Visitors are bucketed on the server, so the same visitor always gets the same variant.', 'posthog-ab') . '</p>';
		echo '<ul style="list-style:disc;margin-left:2em;">';
		echo '<li>' . esc_html__('Traffic % — share of visitors included in the experiment. Raising it only adds visitors; nobody already included changes variant.', 'posthog-ab') . '</li>';
		echo '<li>' . esc_html__('Variants — key:weight pairs, e.g. "control:50, test:50". Keep "control" as the first variant. Don\'t change weights while a test is running.', 'posthog-ab') . '</li>';
		echo '<li>' . esc_html__('To remove an experiment, clear its key and save.', 'posthog-ab') . '</li>';
		echo '</ul>';
		?>
		<table class="widefat striped" style="max-width:1100px;">
			<thead>
				<tr>
					<th><?php esc_html_e('Experiment Key', 'posthog-ab'); ?></th>
					<th><?php esc_html_e('Description', 'posthog-ab'); ?></th>
					<th><?php esc_html_e('Status', 'posthog-ab'); ?></th>
					<th><?php esc_html_e('Traffic %', 'posthog-ab'); ?></th>
					<th><?php esc_html_e('Variants', 'posthog-ab'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				$rows = array_merge(array_values($experiments), array_fill(0, self::BLANK_ROWS, null));
				foreach ($rows as $i => $exp) :
					$prefix   = $name . '[' . $i . ']';
					$key      = $exp['key'] ?? '';
					$desc     = $exp['description'] ?? '';
					$status   = $exp['status'] ?? Experiments::STATUS_PAUSED;
					$traffic  = $exp ? (float) $exp['traffic'] : 100;
					$variants = $exp ? Experiments::format_variants($exp['variants']) : 'control:50, test:50';
				?>
					<tr>
						<td><input type="text" name="<?php echo esc_attr($prefix . '[key]'); ?>" value="<?php echo esc_attr($key); ?>" placeholder="<?php echo $exp ? '' : esc_attr__('new_experiment', 'posthog-ab'); ?>" class="regular-text" style="width:100%;"></td>
						<td><input type="text" name="<?php echo esc_attr($prefix . '[description]'); ?>" value="<?php echo esc_attr($desc); ?>" style="width:100%;"></td>
						<td>
							<select name="<?php echo esc_attr($prefix . '[status]'); ?>">
								<option value="active" <?php selected($status, Experiments::STATUS_ACTIVE); ?>><?php esc_html_e('Active', 'posthog-ab'); ?></option>
								<option value="paused" <?php selected($status, Experiments::STATUS_PAUSED); ?>><?php esc_html_e('Paused', 'posthog-ab'); ?></option>
							</select>
						</td>
						<td><input type="number" min="0" max="100" step="any" name="<?php echo esc_attr($prefix . '[traffic]'); ?>" value="<?php echo esc_attr((string) $traffic); ?>" class="small-text"></td>
						<td><input type="text" name="<?php echo esc_attr($prefix . '[variants]'); ?>" value="<?php echo esc_attr($variants); ?>" style="width:100%;"></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if (has_filter('phab_experiments')) {
			echo '<p><em>' . esc_html__('Note: code on this site uses the phab_experiments filter, so the experiments actually served may differ from this table.', 'posthog-ab') . '</em></p>';
		}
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
