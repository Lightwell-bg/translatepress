<?php
/**
 * Easy Digital Downloads checkout requests that answer the buyer.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Recognises the few non-GET requests whose reply is read by a shop visitor.
 *
 * FrontendRequest deliberately leaves AJAX and POST in the site language. The
 * EDD checkout is the exception: its errors, discount messages and form parts
 * come back from admin-ajax.php or from a plain form POST, and the buyer must
 * be able to read them. The list is closed on purpose: any other AJAX or POST
 * request keeps the site language.
 */
final class StorefrontRequest {

	/**
	 * Prefixes of EDD AJAX actions (`edds_` is the bundled Stripe gateway).
	 *
	 * Admin-side EDD actions share the prefix, but they are called from wp-admin,
	 * whose address has no language, so the referer check excludes them.
	 */
	private const AJAX_PREFIXES = array( 'edd_', 'edds_' );

	/**
	 * EDD AJAX actions without the prefix.
	 */
	private const AJAX_ACTIONS = array( 'checkout_login', 'checkout_register' );

	/**
	 * Values of `edd_action` in storefront forms posted to the page itself.
	 */
	private const POST_ACTIONS = array( 'purchase', 'gateway_select', 'user_login', 'user_register' );

	/**
	 * Is this an EDD AJAX call. Says nothing about the language.
	 */
	public static function isAjax(): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the reply language; EDD verifies its own nonces.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		if ( in_array( $action, self::AJAX_ACTIONS, true ) ) {
			return true;
		}

		foreach ( self::AJAX_PREFIXES as $prefix ) {
			if ( str_starts_with( $action, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is this an EDD storefront form posted to a public page.
	 *
	 * On a validation error EDD either redirects back or renders the checkout in
	 * the same response, so such a page is translated as a whole.
	 */
	public static function isFormPost(): bool {
		if ( FrontendRequest::isServiceRequest() ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'POST' !== $method ) {
			return false;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- only selects the reply language; EDD verifies its own nonces.
		$underscore = isset( $_POST['edd_action'] ) && is_string( $_POST['edd_action'] ) ? sanitize_key( wp_unslash( $_POST['edd_action'] ) ) : '';
		$hyphen     = isset( $_POST['edd-action'] ) && is_string( $_POST['edd-action'] ) ? sanitize_key( wp_unslash( $_POST['edd-action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return in_array( $underscore, self::POST_ACTIONS, true ) || in_array( $hyphen, self::POST_ACTIONS, true );
	}

	/**
	 * Address of the page that sent the AJAX call, or an empty string.
	 */
	public static function referer(): string {
		return isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) ) : '';
	}
}
