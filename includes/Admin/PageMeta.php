<?php
namespace CNAB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a meta box to Pages and Posts that lets editors configure
 * a page-level A/B test redirect.
 *
 * When the visitor's assigned variant matches the configured variant key, the visitor
 * is transparently redirected to the Variant Page URL.
 */
class PageMeta {

	const META_KEY = '_cnab_page_test';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'save_post',      [ $this, 'save_meta' ] );
	}

	// -------------------------------------------------------------------------
	// Meta box registration
	// -------------------------------------------------------------------------

	public function add_meta_box() {
		add_meta_box(
			'cnab_page_test',
			__( 'A/B Page Test', 'cn-ab-testing' ),
			[ $this, 'render_meta_box' ],
			[ 'page', 'post' ],
			'side',
			'default'
		);
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'cnab_page_test_nonce', 'cnab_page_test_nonce' );
		$data        = get_post_meta( $post->ID, self::META_KEY, true ) ?: [];
		$flag_key    = $data['flag_key']    ?? '';
		$variant_key = $data['variant_key'] ?? '';
		$variant_url = $data['variant_url'] ?? '';

		// Experiment key => [status, variants other than control].
		$experiments = [];
		foreach ( \CNAB\Experiments::all() as $key => $exp ) {
			$experiments[ $key ] = [
				'label'    => $this->experiment_label( $exp ),
				'paused'   => \CNAB\Experiments::STATUS_ACTIVE !== $exp['status'],
				'variants' => array_values( array_diff( array_column( $exp['variants'], 'key' ), [ 'control' ] ) ),
			];
		}
		$current  = $experiments[ $flag_key ] ?? null;
		$variants = $current ? $current['variants'] : [];
		if ( '' === $variant_key && $variants ) {
			$variant_key = $variants[0];
		}
		?>
		<p>
			<label for="cnab_flag_key"><strong><?php esc_html_e( 'Experiment', 'cn-ab-testing' ); ?></strong></label><br>
			<select id="cnab_flag_key" name="cnab_page_test[flag_key]" class="widefat">
				<option value=""><?php esc_html_e( '— No page test —', 'cn-ab-testing' ); ?></option>
				<?php foreach ( $experiments as $key => $exp ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $flag_key, $key ); ?>><?php echo esc_html( $exp['label'] ); ?></option>
				<?php endforeach; ?>
				<?php if ( '' !== $flag_key && ! $current ) : ?>
					<option value="<?php echo esc_attr( $flag_key ); ?>" selected>
						<?php
						/* translators: %s: experiment key */
						echo esc_html( sprintf( __( '%s (not set up)', 'cn-ab-testing' ), $flag_key ) );
						?>
					</option>
				<?php endif; ?>
			</select>
			<em class="cnab-page-test-status" style="font-size:11px;display:block;color:#b32d2e;"></em>
			<em style="font-size:11px;display:block;">
				<?php
				printf(
					/* translators: %s: link to the settings page */
					esc_html__( 'Experiments are set up in %s.', 'cn-ab-testing' ),
					'<a href="' . esc_url( admin_url( 'options-general.php?page=cnab-settings' ) ) . '" target="_blank">' . esc_html__( 'Settings → A/B Testing', 'cn-ab-testing' ) . '</a>'
				);
				?>
			</em>
		</p>
		<p>
			<label for="cnab_variant_key"><strong><?php esc_html_e( 'Redirect visitors in variant', 'cn-ab-testing' ); ?></strong></label><br>
			<select id="cnab_variant_key" name="cnab_page_test[variant_key]" class="widefat">
				<?php foreach ( $variants as $variant ) : ?>
					<option value="<?php echo esc_attr( $variant ); ?>" <?php selected( $variant_key, $variant ); ?>><?php echo esc_html( $variant ); ?></option>
				<?php endforeach; ?>
				<?php if ( '' !== $variant_key && ! in_array( $variant_key, $variants, true ) ) : ?>
					<option value="<?php echo esc_attr( $variant_key ); ?>" selected>
						<?php
						/* translators: %s: variant key */
						echo esc_html( sprintf( __( '%s (not in this experiment)', 'cn-ab-testing' ), $variant_key ) );
						?>
					</option>
				<?php endif; ?>
			</select>
			<em style="font-size:11px;"><?php esc_html_e( 'Visitors assigned "control" stay on this page.', 'cn-ab-testing' ); ?></em>
		</p>
		<p>
			<label for="cnab_variant_url"><strong><?php esc_html_e( 'Variant Page URL', 'cn-ab-testing' ); ?></strong></label><br>
			<input type="url" id="cnab_variant_url" name="cnab_page_test[variant_url]"
				value="<?php echo esc_url( $variant_url ); ?>" class="widefat"
				placeholder="https://example.com/page-b">
			<em style="font-size:11px;"><?php esc_html_e( 'Visitors in the variant above are redirected here.', 'cn-ab-testing' ); ?></em>
		</p>
		<script>
		( function () {
			var experiments = <?php echo wp_json_encode( (object) $experiments ); ?>;
			var expSelect = document.getElementById( 'cnab_flag_key' );
			var varSelect = document.getElementById( 'cnab_variant_key' );
			var status = document.querySelector( '.cnab-page-test-status' );
			if ( ! expSelect || ! varSelect ) return;

			function statusText() {
				var exp = experiments[ expSelect.value ];
				if ( ! expSelect.value ) return '';
				if ( ! exp ) return <?php echo wp_json_encode( __( 'This experiment isn\'t set up, so every visitor stays on this page.', 'cn-ab-testing' ) ); ?>;
				if ( exp.paused ) return <?php echo wp_json_encode( __( 'This experiment is paused, so every visitor stays on this page.', 'cn-ab-testing' ) ); ?>;
				if ( ! exp.variants.length ) return <?php echo wp_json_encode( __( 'This experiment has no variant besides control.', 'cn-ab-testing' ) ); ?>;
				return '';
			}

			// When the experiment changes, list its variants (other than control).
			expSelect.addEventListener( 'change', function () {
				var exp = experiments[ expSelect.value ];
				varSelect.innerHTML = '';
				( exp ? exp.variants : [] ).forEach( function ( v ) {
					var o = document.createElement( 'option' );
					o.value = v;
					o.textContent = v;
					varSelect.appendChild( o );
				} );
				varSelect.disabled = ! expSelect.value;
				status.textContent = statusText();
			} );

			// Initial state keeps the server-rendered options, which include a
			// saved value that is no longer valid so it isn't silently changed.
			varSelect.disabled = ! expSelect.value;
			status.textContent = statusText();
		} )();
		</script>
		<?php
	}

	/**
	 * "donate_cta [control, test] — CTA (paused)".
	 */
	private function experiment_label( array $exp ): string {
		$label = $exp['key'] . ' [' . implode( ', ', array_column( $exp['variants'], 'key' ) ) . ']';
		if ( '' !== $exp['description'] ) {
			$label .= ' — ' . $exp['description'];
		}
		if ( \CNAB\Experiments::STATUS_ACTIVE !== $exp['status'] ) {
			$label .= ' ' . __( '(paused)', 'cn-ab-testing' );
		}
		return $label;
	}

	// -------------------------------------------------------------------------
	// Save
	// -------------------------------------------------------------------------

	public function save_meta( $post_id ) {
		if ( ! isset( $_POST['cnab_page_test_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cnab_page_test_nonce'] ) ), 'cnab_page_test_nonce' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$raw = isset( $_POST['cnab_page_test'] ) ? (array) $_POST['cnab_page_test'] : [];

		$data = [
			'flag_key'    => sanitize_key( $raw['flag_key']    ?? '' ),
			'variant_key' => sanitize_key( $raw['variant_key'] ?? '' ),
			'variant_url' => esc_url_raw( $raw['variant_url'] ?? '' ),
		];

		update_post_meta( $post_id, self::META_KEY, $data );
	}
}
