<?php
/**
 * Admin notices of the Stotos screens: the test-mode banner and the one-off
 * messages after a form was saved, shown as toasts by dashboard.js.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Admin {

	public function __construct() {
		add_action( 'admin_notices', array( $this, 'notices' ) );
	}

	public function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice after a nonce-checked redirect.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, Stotoswp_Dashboard::SLUG ) ) {
			return;
		}
		$test = stotoswp_test_mail();
		if ( $test ) {
			printf(
				'<div class="stwp-test-banner"><p><strong>%s</strong> %s</p></div>', // not .notice: WP would move it inside the page header
				esc_html__( 'Stotos test mode.', 'stotos' ),
				/* translators: %s: email address */
				esc_html( sprintf( __( 'Every winback and review-request email goes to %s instead of the customer and coupons get the TEST- prefix. Set STOTOSWP_TEST_MAIL to an empty string in the plugin’s main file to go live.', 'stotos' ), $test ) )
			);
		}
		if ( ! isset( $_GET['stotoswp_msg'] ) ) {
			return;
		}
		$msg = sanitize_key( wp_unslash( $_GET['stotoswp_msg'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$map = array(
			'branding_saved'   => array( 'notice-success', __( 'Saved. The next emails follow the new setting.', 'stotos' ) ),
			'settings_saved'   => array( 'notice-success', __( 'Settings saved. Customer Loyalty updates on the next load.', 'stotos' ) ),
			'settings_invalid' => array( 'notice-error', __( 'Please check the values: thresholds must be between 7 and 730 days, and “churned” must be larger than “at risk”.', 'stotos' ) ),
			'winback_saved'    => array( 'notice-success', __( 'Winback settings saved.', 'stotos' ) ),
			'winback_email_saved' => array( 'notice-success', __( 'Email template saved.', 'stotos' ) ),
			'winback_invalid'  => array( 'notice-error', __( 'Please check the values: discount 1 to 100%, minimum order 0 to 100,000, validity 1 to 365 days, cooldown 7 to 365 days.', 'stotos' ) ),
			'winback_bad_from' => array( 'notice-error', __( 'No valid sender address. Set one under WooCommerce → Settings → Emails before sending coupons.', 'stotos' ) ),
			'feedback_saved'   => array( 'notice-success', __( 'Review request settings saved.', 'stotos' ) ),
			'feedback_email_saved' => array( 'notice-success', __( 'Email template saved.', 'stotos' ) ),
			'feedback_invalid' => array( 'notice-error', __( 'Please check the values: the cooldown must be 7 to 365 days.', 'stotos' ) ),
			'feedback_bad_from' => array( 'notice-error', __( 'No valid sender address. Set one under WooCommerce → Settings → Emails before sending review requests.', 'stotos' ) ),
		);
		if ( 'winback_imported' === $msg ) {
			$r = get_transient( Stotoswp_Winback_Import::RESULT_KEY );
			delete_transient( Stotoswp_Winback_Import::RESULT_KEY );
			$r = is_array( $r ) ? $r : array( 'imported' => 0, 'redeemed' => 0, 'skipped' => 0, 'failed' => 0 );
			$text = sprintf(
				/* translators: 1: imported coupons, 2: redeemed among them */
				__( 'Imported %1$s coupons, %2$s of them redeemed.', 'stotos' ),
				number_format_i18n( (int) $r['imported'] ),
				number_format_i18n( (int) $r['redeemed'] )
			);
			if ( ! empty( $r['failed'] ) ) {
				/* translators: %s: number of coupons */
				$text .= ' ' . sprintf( __( '%s marked as not delivered.', 'stotos' ), number_format_i18n( (int) $r['failed'] ) );
			}
			$map['winback_imported'] = array( (int) $r['imported'] > 0 || ! empty( $r['failed'] ) ? 'notice-success' : 'notice-warning', $text );
		}
		if ( 'error' === $msg ) {
			$text = get_transient( 'stotoswp_last_error' );
			delete_transient( 'stotoswp_last_error' );
			$map['error'] = array( 'notice-error', $text ? $text : __( 'Something went wrong. Please try again.', 'stotos' ) );
		}
		if ( isset( $map[ $msg ] ) ) {
			$types = array(
				'notice-success' => 'success',
				'notice-error'   => 'error',
				'notice-warning' => 'warning',
			);
			self::flash( isset( $types[ $map[ $msg ][0] ] ) ? $types[ $map[ $msg ][0] ] : 'info', $map[ $msg ][1] );
		}
	}

	/**
	 * A one-off message shown as a floating toast by dashboard.js (not a WP
	 * .notice, which would push the page down).
	 *
	 * @param string $type success|error|warning|info.
	 * @param string $text Message.
	 */
	public static function flash( $type, $text ) {
		printf( '<div class="stwp-flash" data-type="%1$s" hidden>%2$s</div>', esc_attr( $type ), esc_html( $text ) );
	}

}
