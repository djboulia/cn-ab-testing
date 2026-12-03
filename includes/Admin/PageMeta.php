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
		$variant_key = $data['variant_key'] ?? 'test';
		$variant_url = $data['variant_url'] ?? '';
		?>
		<p>
			<label for="cnab_flag_key"><strong><?php esc_html_e( 'Experiment Key', 'cn-ab-testing' ); ?></strong></label><br>
			<input type="text" id="cnab_flag_key" name="cnab_page_test[flag_key]"
				value="<?php echo esc_attr( $flag_key ); ?>" class="widefat"
				placeholder="my-page-test">
		</p>
		<p>
			<label for="cnab_variant_key"><strong><?php esc_html_e( 'Variant Key', 'cn-ab-testing' ); ?></strong></label><br>
			<input type="text" id="cnab_variant_key" name="cnab_page_test[variant_key]"
				value="<?php echo esc_attr( $variant_key ); ?>" class="widefat"
				placeholder="test">
			<em style="font-size:11px;"><?php esc_html_e( 'Assigned variant that triggers the redirect (e.g. "test").', 'cn-ab-testing' ); ?></em>
		</p>
		<p>
			<label for="cnab_variant_url"><strong><?php esc_html_e( 'Variant Page URL', 'cn-ab-testing' ); ?></strong></label><br>
			<input type="url" id="cnab_variant_url" name="cnab_page_test[variant_url]"
				value="<?php echo esc_url( $variant_url ); ?>" class="widefat"
				placeholder="https://example.com/page-b">
			<em style="font-size:11px;"><?php esc_html_e( 'Visitors in the variant group are redirected here.', 'cn-ab-testing' ); ?></em>
		</p>
		<?php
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
			'variant_key' => sanitize_key( $raw['variant_key'] ?? 'test' ),
			'variant_url' => esc_url_raw( $raw['variant_url'] ?? '' ),
		];

		update_post_meta( $post_id, self::META_KEY, $data );
	}
}
