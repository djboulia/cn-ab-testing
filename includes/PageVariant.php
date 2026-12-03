<?php

namespace CNAB;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Page-level A/B tests (redirect to a different page).
 *
 * The redirect happens in the browser, not in PHP, so pages stay cacheable:
 * the cached HTML is the same for every visitor and cnab-frontend.js decides
 * whether to redirect. This class only works out which page test (if any)
 * applies to the current request; Frontend passes it to the script as
 * `cnabConfig.pageTest`.
 *
 * Returning visitors are decided instantly from their stored assignments.
 * On a first visit the page is hidden until the assignment arrives (or the
 * timeout passes, in which case the control page is shown).
 *
 * The test is configured per page via the "A/B Page Test" meta box
 * (see Admin/PageMeta.php).
 */
class PageVariant
{
	/**
	 * The page test for the current request, or null.
	 *
	 * @return array{experiment: string, variant: string, url: string}|null
	 */
	public static function current(): ?array
	{
		if (! is_singular() || is_preview()) {
			return null;
		}
		// Never redirect inside the Elementor editor preview.
		if (isset($_GET['elementor-preview'])) { // phpcs:ignore WordPress.Security.NonceVerification
			return null;
		}

		$data = get_post_meta(get_the_ID(), Admin\PageMeta::META_KEY, true);
		if (! is_array($data) || empty($data['flag_key']) || empty($data['variant_url'])) {
			return null;
		}

		return [
			'experiment' => (string) $data['flag_key'],
			'variant'    => (string) ($data['variant_key'] ?? 'test') ?: 'test',
			'url'        => (string) $data['variant_url'],
		];
	}
}
