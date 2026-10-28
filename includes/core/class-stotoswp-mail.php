<?php
/**
 * Shared plumbing for the emails this plugin sends on the store's behalf
 * (Winback coupons, review requests): sender, transport with the test-mode
 * rewrite, the HTML shell and the opt-out list with its signed unsubscribe link. Option names keep the historical
 * `stotoswp_winback_` prefix so existing installs and links stay valid.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Mail {

	const OPTOUT_OPTION = 'stotoswp_winback_optout';
	const SECRET_OPTION = 'stotoswp_winback_secret';
	const GROUP         = 'stotos-wp';
	const STOTOS_URL    = 'https://stotos.com/?utm_source=stotos_wp&utm_medium=email&utm_campaign=';

	/* ---------- legacy schedule cleanup ---------- */

	/** Drop a recurring action that versions before 1.0.1 scheduled. */
	public static function unschedule( $hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, array(), self::GROUP );
		}
	}

	/* ---------- opt-out and unsubscribe (one list for every Stotos email) ---------- */

	public static function optout_list() {
		$list = get_option( self::OPTOUT_OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( array_map( 'strval', $list ) ) ) : array();
	}

	public static function is_opted_out( $email ) {
		return in_array( strtolower( trim( (string) $email ) ), self::optout_list(), true );
	}

	/**
	 * @param string $email    Customer email.
	 * @param bool   $excluded True to stop emailing them.
	 * @return bool New state.
	 */
	public static function set_optout( $email, $excluded ) {
		$email = strtolower( sanitize_email( (string) $email ) );
		if ( '' === $email ) {
			return false;
		}
		$list = self::optout_list();
		$list = array_values( array_diff( $list, array( $email ) ) );
		if ( $excluded ) {
			$list[] = $email;
		}
		update_option( self::OPTOUT_OPTION, $list, false );
		return (bool) $excluded;
	}

	private static function secret() {
		$secret = get_option( self::SECRET_OPTION, '' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = wp_generate_password( 48, true, true );
			update_option( self::SECRET_OPTION, $secret, false );
		}
		return $secret;
	}

	public static function unsubscribe_token( $email ) {
		return hash_hmac( 'sha256', strtolower( trim( (string) $email ) ), self::secret() );
	}

	/**
	 * Signed one-click unsubscribe link.
	 *
	 * @param string $email Recipient.
	 * @param string $route REST route under Stotoswp_Rest::NS; the shared one by default.
	 */
	public static function unsubscribe_url( $email, $route = 'unsubscribe' ) {
		return add_query_arg(
			array(
				'e' => rawurlencode( strtolower( trim( (string) $email ) ) ),
				't' => self::unsubscribe_token( $email ),
			),
			rest_url( Stotoswp_Rest::NS . '/' . ltrim( (string) $route, '/' ) )
		);
	}

	/* ---------- sender and transport ---------- */

	/** Store name as plain text (entities decoded). */
	public static function store_name() {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * From name and address, taken from WooCommerce's email settings.
	 *
	 * @return array{name:string,address:string,valid:bool}
	 */
	public static function sender() {
		$address = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );
		if ( ! is_email( $address ) ) {
			$address = sanitize_email( (string) get_option( 'admin_email', '' ) );
		}
		$name = wp_specialchars_decode( (string) get_option( 'woocommerce_email_from_name', '' ), ENT_QUOTES );
		if ( '' === trim( $name ) ) {
			$name = self::store_name();
		}
		return array(
			'name'    => $name,
			'address' => $address,
			'valid'   => (bool) is_email( $address ),
		);
	}

	/**
	 * wp_mail with HTML headers and the store's sender; captures the transport error.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public static function send_email( $to, $subject, $html ) {
		$sender  = self::sender();
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', str_replace( array( "\r", "\n", '<', '>' ), '', $sender['name'] ), $sender['address'] ),
		);
		$test = stotoswp_test_mail();
		if ( $test ) {
			// Test mode: the customer never sees it; the tester gets it with the original recipient in the subject.
			$subject   = '[Stotos test → ' . $to . '] ' . $subject;
			$headers[] = 'X-Stotos-Original-To: ' . $to;
			$to        = $test;
		}
		$error   = '';
		$capture = function ( $wp_error ) use ( &$error ) {
			$error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $capture );
		$ok = (bool) wp_mail( $to, $subject, $html, $headers );
		remove_action( 'wp_mail_failed', $capture );
		if ( ! $ok && '' === $error ) {
			$error = __( 'wp_mail() returned false. Check your site’s email configuration.', 'stotos' );
		}
		return array(
			'ok'    => $ok,
			'error' => $error,
		);
	}

	/* ---------- HTML shell ---------- */

	/**
	 * The common email document: heading, intro, the feature's own block, the
	 * "why you get this" line, Unsubscribe and the Stotos footer.
	 *
	 * @param array $a {
	 *   @type string $heading  Escaped HTML.
	 *   @type string $message  Escaped HTML (nl2br'ed).
	 *   @type string $body     Trusted HTML block of the feature (coupon box, product list).
	 *   @type string $reason   Escaped HTML: why the recipient gets this.
	 *   @type string $email    Recipient, for the unsubscribe link.
	 *   @type string $campaign utm_campaign for the footer link.
	 *   @type string $unsubscribe_route Optional REST route for the link.
	 * }
	 * @return string Full HTML document.
	 */
	public static function render( array $a ) {
		$store = self::store_name();
		$route = isset( $a['unsubscribe_route'] ) ? (string) $a['unsubscribe_route'] : 'unsubscribe';
		return '<!DOCTYPE html>' . "\n"
			. '<html><body style="font-family: -apple-system, sans-serif; max-width: 560px; margin: 0 auto; padding: 24px; color: #1a1a1a;">' . "\n"
			. '<h1 style="font-size: 22px; margin: 0 0 16px;">' . $a['heading'] . '</h1>' . "\n"
			. '<p>' . $a['message'] . '</p>' . "\n"
			. $a['body']
			. '<p style="font-size: 13px; color: #888; margin-top: 32px;">' . $a['reason'] . '</p>' . "\n"
			. '<p style="font-size: 12px; color: #999;">' . sprintf(
				/* translators: 1: store name, 2: unsubscribe link html */
				esc_html__( "Don't want emails from %1\$s? %2\$s", 'stotos' ),
				esc_html( $store ),
				'<a href="' . esc_url( self::unsubscribe_url( $a['email'], $route ) ) . '" style="color: #999;">' . esc_html__( 'Unsubscribe', 'stotos' ) . '</a>'
			) . '</p>' . "\n"
			. self::footer( (string) $a['campaign'] )
			. '</body></html>';
	}

	/**
	 * The "Sent via Stotos" line, or nothing when switched off under Settings.
	 *
	 * @param string $campaign utm_campaign for the link.
	 * @return string HTML.
	 */
	public static function footer( $campaign ) {
		$s = get_option( 'stotoswp_settings', array() );
		if ( ! is_array( $s ) || empty( $s['branding'] ) ) { // opt-in only
			return '';
		}
		return '<div style="font-size:12px;color:#b0b0b0;text-align:center;margin-top:32px;padding-top:16px;border-top:1px solid #eee;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;">'
			. 'Sent with <span style="color:#aa66ff;">&#9829;</span> via <a href="' . esc_url( self::STOTOS_URL . rawurlencode( $campaign ) ) . '" style="color:#aa66ff;text-decoration:none;font-weight:600;">Stotos</a></div>' . "\n";
	}
}
