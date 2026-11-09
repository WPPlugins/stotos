<?php
/**
 * Winback Coupons: find lapsed customers, give each a personal
 * WooCommerce coupon and email it from this site. Everything is local:
 * no network calls, no key required.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Winback {

	const OPTION         = 'stotoswp_winback';
	const OPTOUT_OPTION  = Stotoswp_Mail::OPTOUT_OPTION;
	const LAST_RUN       = 'stotoswp_winback_last_run';
	const SECRET_OPTION  = Stotoswp_Mail::SECRET_OPTION;
	const DB_VERSION_OPT = 'stotoswp_winback_db_version';
	const DB_VERSION     = '5'; // 5: drop the nightly action of 1.1.x (automation moved to Stotos Pro)
	const HOOK           = 'stotoswp_winback_run';
	const GROUP          = Stotoswp_Mail::GROUP;
	const LOCK           = 'stotoswp_winback_lock';
	const BACKFILL_LOCK  = 'stotoswp_winback_backfill';
	const MAX_FAILED     = 3;
	const STOTOS_URL     = Stotoswp_Mail::STOTOS_URL . 'winback';

	public function __construct() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status_changed' ), 20, 4 );
	}

	/* ---------- settings ---------- */

	public static function defaults() {
		return array(
			'segments'         => array( 'at_risk', 'churned' ),
			'cooldown_days'    => 60,
			'discount_percent' => 15,
			'min_amount'       => 30,
			'valid_days'       => 30,
			'subject'          => '',
			'heading'          => '',
			'message'          => '',
		);
	}

	public static function default_heading() {
		return __( "We've missed you, {name}!", 'stotos' );
	}

	public static function default_subject() {
		return __( '{discount}% off your next order at {store}', 'stotos' );
	}

	public static function default_message() {
		return __( "It's been a while since your last visit at {store}. To welcome you back, here's {discount}% off your next order. Enter your email at checkout, then apply the code.", 'stotos' );
	}

	/** Settings with defaults filled in. */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		$s      = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		$s['segments'] = array_values( array_intersect( (array) $s['segments'], array( 'at_risk', 'churned' ) ) );
		return $s;
	}

	/**
	 * Clamp raw settings into their allowed ranges.
	 *
	 * @param array $raw Unsanitised values keyed like defaults().
	 * @return array
	 */
	public static function sanitize_settings( array $raw ) {
		$d     = self::defaults();
		$clamp = function ( $v, $min, $max, $dflt ) {
			$v = is_numeric( $v ) ? (float) $v : $dflt;
			return max( $min, min( $max, $v ) );
		};
		return array(
			'segments'         => array_values( array_intersect( (array) ( isset( $raw['segments'] ) ? $raw['segments'] : array() ), array( 'at_risk', 'churned' ) ) ),
			'cooldown_days'    => (int) $clamp( isset( $raw['cooldown_days'] ) ? $raw['cooldown_days'] : null, 7, 365, $d['cooldown_days'] ),
			'discount_percent' => (int) $clamp( isset( $raw['discount_percent'] ) ? $raw['discount_percent'] : null, 1, 100, $d['discount_percent'] ),
			'min_amount'       => (float) $clamp( isset( $raw['min_amount'] ) ? wc_format_decimal( $raw['min_amount'] ) : null, 0, 100000, $d['min_amount'] ),
			'valid_days'       => (int) $clamp( isset( $raw['valid_days'] ) ? $raw['valid_days'] : null, 1, 365, $d['valid_days'] ),
			'subject'          => mb_substr( sanitize_text_field( isset( $raw['subject'] ) ? (string) $raw['subject'] : '' ), 0, 200 ),
			'heading'          => mb_substr( sanitize_text_field( isset( $raw['heading'] ) ? (string) $raw['heading'] : '' ), 0, 200 ),
			'message'          => mb_substr( sanitize_textarea_field( isset( $raw['message'] ) ? (string) $raw['message'] : '' ), 0, 2000 ),
		);
	}

	/* ---------- table ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'stotoswp_winback_coupons';
	}

	/** Create or upgrade the coupons table (dbDelta). Safe to call repeatedly. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(200) NOT NULL DEFAULT '',
  name varchar(200) NOT NULL DEFAULT '',
  coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
  coupon_code varchar(100) NOT NULL DEFAULT '',
  discount_percent smallint(5) unsigned NOT NULL DEFAULT 0,
  discount_type varchar(12) NOT NULL DEFAULT 'percent',
  discount_amount decimal(12,2) NOT NULL DEFAULT 0,
  min_amount decimal(12,2) NOT NULL DEFAULT 0,
  currency varchar(8) NOT NULL DEFAULT '',
  source varchar(10) NOT NULL DEFAULT 'auto',
  email_status varchar(10) NOT NULL DEFAULT 'sent',
  error_message varchar(255) NOT NULL DEFAULT '',
  issued_at datetime NOT NULL,
  expires_at datetime NULL DEFAULT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_total decimal(12,2) NOT NULL DEFAULT 0,
  order_status varchar(20) NOT NULL DEFAULT '',
  tokens smallint(5) unsigned NOT NULL DEFAULT 0,
  ledger_entry bigint(20) unsigned NOT NULL DEFAULT 0,
  channel varchar(10) NOT NULL DEFAULT 'wp_mail',
  message_ref varchar(40) NOT NULL DEFAULT '',
  delivery_status varchar(12) NOT NULL DEFAULT '',
  delivery_at datetime NULL DEFAULT NULL,
  redeemed_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY customer_id (customer_id),
  KEY email (email(100)),
  KEY coupon_code (coupon_code),
  KEY issued_at (issued_at),
  KEY order_id (order_id),
  KEY message_ref (message_ref)
) {$charset};";
		dbDelta( $sql );
		// dbDelta never relaxes NOT NULL: v1 installs need expires_at nullable (coupons without expiry).
		$col = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'expires_at' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $col && isset( $col['Null'] ) && 'NO' === $col['Null'] ) {
			$wpdb->query( "ALTER TABLE {$table} MODIFY expires_at datetime NULL DEFAULT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	public static function maybe_install() {
		if ( get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION ) {
			self::install();
			self::unschedule(); // nightly runs of earlier versions are gone: drop their scheduled action
		}
	}

	/* ---------- opt-out, unsubscribe (shared with the other Stotos emails: see Stotoswp_Mail) ---------- */

	/** Remove the nightly action left by versions before 1.0.1. */
	public static function unschedule() {
		Stotoswp_Mail::unschedule( self::HOOK );
		delete_transient( self::LOCK );
	}

	public static function optout_list() {
		return Stotoswp_Mail::optout_list();
	}

	public static function is_opted_out( $email ) {
		return Stotoswp_Mail::is_opted_out( $email );
	}

	/**
	 * @param string $email    Customer email.
	 * @param bool   $excluded True to stop emailing them.
	 * @return bool New state.
	 */
	public static function set_optout( $email, $excluded ) {
		return Stotoswp_Mail::set_optout( $email, $excluded );
	}

	public static function unsubscribe_token( $email ) {
		return Stotoswp_Mail::unsubscribe_token( $email );
	}

	public static function unsubscribe_url( $email ) {
		return Stotoswp_Mail::unsubscribe_url( $email );
	}

	/* ---------- sender ---------- */

	/**
	 * From name and address, taken from WooCommerce's email settings.
	 *
	 * @return array{name:string,address:string,valid:bool}
	 */
	public static function sender() {
		return Stotoswp_Mail::sender();
	}

	/* ---------- candidates ---------- */

	/**
	 * Lapsed customers who may receive a coupon now.
	 *
	 * @param array $s             Settings.
	 * @param int   $only_customer Restrict to one wc_customer_lookup id (manual send).
	 * @return array{eligible:array[],candidates:int,skipped:array,generated_at:string}|WP_Error
	 */
	public static function candidates( array $s, $only_customer = 0 ) {
		global $wpdb;

		$dashboard = Stotoswp_WC_Data::get_dashboard( '30d', false, is_user_logged_in() );
		if ( is_wp_error( $dashboard ) ) {
			return $dashboard;
		}
		$rows    = isset( $dashboard['customer_health'] ) && is_array( $dashboard['customer_health'] ) ? $dashboard['customer_health'] : array();
		$skipped = array(
			'optout'         => 0,
			'cooldown'       => 0,
			'no_email'       => 0,
			'failed_blocked' => 0,
		);
		$optout  = self::optout_list();
		$since   = gmdate( 'Y-m-d H:i:s', time() - (int) $s['cooldown_days'] * DAY_IN_SECONDS );
		$table   = self::table();

		// One pass over recent rows: who is in cooldown, who failed too often.
		$recent = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT customer_id, email, email_status, COUNT(*) AS n FROM {$table} WHERE issued_at >= %s GROUP BY customer_id, email, email_status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			),
			ARRAY_A
		);
		$in_cooldown = array();
		$failed      = array();
		foreach ( (array) $recent as $r ) {
			$keys = array( 'c:' . (int) $r['customer_id'], 'e:' . strtolower( (string) $r['email'] ) );
			foreach ( $keys as $k ) {
				if ( 'sent' === $r['email_status'] ) {
					$in_cooldown[ $k ] = true;
				} else {
					$failed[ $k ] = ( isset( $failed[ $k ] ) ? $failed[ $k ] : 0 ) + (int) $r['n'];
				}
			}
		}

		$eligible   = array();
		$candidates = 0;
		foreach ( $rows as $c ) {
			$id = isset( $c['id'] ) ? (int) $c['id'] : 0;
			if ( $only_customer && $id !== (int) $only_customer ) {
				continue;
			}
			$status = str_replace( '-', '_', (string) ( isset( $c['status'] ) ? $c['status'] : '' ) );
			if ( ! $only_customer && ! in_array( $status, $s['segments'], true ) ) {
				continue;
			}
			if ( (int) ( isset( $c['orders_count'] ) ? $c['orders_count'] : 0 ) < 1 ) {
				continue;
			}
			++$candidates;
			$email = strtolower( trim( (string) ( isset( $c['email'] ) ? $c['email'] : '' ) ) );
			if ( ! is_email( $email ) ) {
				++$skipped['no_email'];
				continue;
			}
			if ( in_array( $email, $optout, true ) ) {
				++$skipped['optout'];
				continue;
			}
			if ( isset( $in_cooldown[ 'c:' . $id ] ) || isset( $in_cooldown[ 'e:' . $email ] ) ) {
				++$skipped['cooldown'];
				continue;
			}
			$fails = max( isset( $failed[ 'c:' . $id ] ) ? $failed[ 'c:' . $id ] : 0, isset( $failed[ 'e:' . $email ] ) ? $failed[ 'e:' . $email ] : 0 );
			if ( $fails >= self::MAX_FAILED ) {
				++$skipped['failed_blocked'];
				continue;
			}
			$c['email']  = $email;
			$c['status'] = $status;
			$eligible[]  = $c;
		}

		usort(
			$eligible,
			function ( $a, $b ) {
				return (int) $a['recency'] - (int) $b['recency']; // most recently lapsed first
			}
		);

		return array(
			'eligible'     => $eligible,
			'candidates'   => $candidates,
			'skipped'      => $skipped,
			'generated_at' => isset( $dashboard['generated_at'] ) ? (string) $dashboard['generated_at'] : '',
		);
	}

	/** Lapsed customers who could receive a coupon now (for the Winback screen). */
	public static function eligible_count() {
		$c = self::candidates( self::get() );
		return is_wp_error( $c ) ? 0 : count( $c['eligible'] );
	}

	/* ---------- send ---------- */

	/**
	 * Send a winback coupon to one customer, by hand from the admin. The coupon
	 * is created in WooCommerce and emailed through the site's own mail.
	 *
	 * @param string $source        Kept for compatibility; always 'manual'.
	 * @param int    $only_customer wc_customer_lookup id.
	 * @param array  $overrides     Coupon fields from the send form.
	 * @return array|WP_Error The issued row.
	 */
	public static function run( $source = 'manual', $only_customer = 0, array $overrides = array() ) {
		unset( $source );
		$only_customer = (int) $only_customer;
		self::maybe_install();

		if ( ! stotoswp_wc_active() || ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error( 'stotoswp_no_woocommerce', __( 'WooCommerce is not active.', 'stotos' ), array( 'status' => 409 ) );
		}
		if ( $only_customer <= 0 ) {
			return new WP_Error( 'stotoswp_bad_request', __( 'Choose a customer.', 'stotos' ), array( 'status' => 400 ) );
		}
		if ( get_transient( self::LOCK . '_' . $only_customer ) ) {
			return new WP_Error( 'stotoswp_winback_busy', __( 'A coupon for this customer is being sent. Try again in a minute.', 'stotos' ), array( 'status' => 409 ) );
		}
		set_transient( self::LOCK . '_' . $only_customer, time(), MINUTE_IN_SECONDS );

		try {
			$s      = self::get();
			$sender = self::sender();
			if ( ! $sender['valid'] ) {
				return new WP_Error( 'stotoswp_winback_bad_from', __( 'No valid sender address. Set one under WooCommerce → Settings → Emails.', 'stotos' ), array( 'status' => 409 ) );
			}
			self::backfill_redemptions();
			$c = self::candidates( $s, $only_customer );
			if ( is_wp_error( $c ) ) {
				return $c;
			}
			if ( 0 === count( $c['eligible'] ) ) {
				return self::explain_ineligible( $only_customer, $s );
			}
			$row = self::issue( $c['eligible'][0], $s, 'manual', $overrides );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			if ( 'sent' !== $row['email_status'] ) {
				return new WP_Error( 'stotoswp_mail_failed', $row['error_message'] ? $row['error_message'] : __( 'The email could not be sent.', 'stotos' ), array( 'status' => 500 ) );
			}
			return $row;
		} finally {
			delete_transient( self::LOCK . '_' . $only_customer );
		}
	}

	/** Why a manual send for one customer produced nothing. */
	private static function explain_ineligible( $customer_id, array $s ) {
		$state = self::customer_state( $customer_id );
		if ( ! $state['email'] ) {
			return new WP_Error( 'stotoswp_winback_no_email', __( 'This customer has no email address.', 'stotos' ), array( 'status' => 409 ) );
		}
		if ( $state['excluded'] ) {
			return new WP_Error( 'stotoswp_winback_optout', __( 'This customer is excluded from winback emails.', 'stotos' ), array( 'status' => 409 ) );
		}
		if ( $state['in_cooldown'] ) {
			return new WP_Error(
				'stotoswp_winback_cooldown',
				sprintf(
					/* translators: 1: coupon code, 2: date */
					__( 'They already received %1$s on %2$s. The cooldown is %3$d days.', 'stotos' ),
					$state['last']['coupon_code'],
					wp_date( Stotoswp_WC_Data::DATE_FORMAT, strtotime( $state['last']['issued_at'] ) ),
					(int) $s['cooldown_days']
				),
				array( 'status' => 409, 'issued_at' => $state['last']['issued_at'], 'coupon_code' => $state['last']['coupon_code'] )
			);
		}
		return new WP_Error( 'stotoswp_winback_ineligible', __( 'This customer has no orders yet, so there is nothing to win back.', 'stotos' ), array( 'status' => 409 ) );
	}

	/**
	 * Create the coupon, email it, record the row. On a mail failure the coupon
	 * is deleted again so the store never collects orphan coupons.
	 *
	 * @param array  $c      Dashboard customer row (id, name, email, ...).
	 * @param array  $s      Settings.
	 * @param string $source 'auto' | 'manual'.
	 * @return array The stored row.
	 */
	public static function issue( array $c, array $s, $source, array $overrides = array() ) {
		global $wpdb;

		$identity = Stotoswp_WC_Data::customer_identity( (int) $c['id'] );
		$email    = strtolower( (string) $c['email'] );
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$opts     = self::coupon_options( $s, $overrides, (int) $c['id'] );
		if ( is_wp_error( $opts ) ) {
			return $opts;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array(
			'customer_id'      => (int) $c['id'],
			'user_id'          => $identity ? (int) $identity['user_id'] : 0,
			'email'            => $email,
			'name'             => mb_substr( (string) $c['name'], 0, 200 ),
			'coupon_id'        => 0,
			'coupon_code'      => '',
			'discount_percent' => 'percent' === $opts['discount_type'] ? (int) round( $opts['amount'] ) : 0,
			'discount_type'    => $opts['discount_type'],
			'discount_amount'  => (float) $opts['amount'],
			'min_amount'       => (float) $opts['min_amount'],
			'currency'         => $currency,
			'source'           => $source,
			'email_status'     => 'failed',
			'error_message'    => '',
			'issued_at'        => $now,
			'expires_at'       => $opts['expires_ts'] ? gmdate( 'Y-m-d H:i:s', $opts['expires_ts'] ) : null,
			'created_at'       => $now,
		);

		$code = $opts['code'];

		$coupon_id = self::create_coupon( $opts, $email, (int) $c['id'] );
		if ( is_wp_error( $coupon_id ) ) {
			$row['coupon_code']   = $code;
			$row['error_message'] = mb_substr( $coupon_id->get_error_message(), 0, 255 );
			$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$row['id'] = (int) $wpdb->insert_id;
			return $row;
		}
		$row['coupon_id']   = (int) $coupon_id;
		$row['coupon_code'] = $code;

		$mail           = self::build_email( $row, $s );
		$sent           = self::send_email( $email, $mail['subject'], $mail['html'] );
		$row['channel'] = 'wp_mail';
		if ( $sent['ok'] ) {
			$row['email_status'] = 'sent';
		} else {
			wp_delete_post( (int) $coupon_id, true ); // no orphan coupons
			$row['tokens']        = 0;
			$row['coupon_id']     = 0;
			$row['error_message'] = mb_substr( $sent['error'], 0, 255 );
		}
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row['id'] = (int) $wpdb->insert_id;
		if ( $row['coupon_id'] ) {
			update_post_meta( $row['coupon_id'], '_stotoswp_row_id', $row['id'] );
		}
		return $row;
	}

	/**
	 * Coupon parameters for one issue: the settings, optionally overridden by
	 * the manual-send form. Validated and normalised.
	 *
	 * @param array $s           Settings.
	 * @param array $overrides   code, discount_type, amount, min_amount, expires (Y-m-d or ''), usage_limit, individual_use, free_shipping.
	 * @param int   $customer_id For the generated code.
	 * @return array|WP_Error
	 */
	public static function coupon_options( array $s, array $overrides, $customer_id ) {
		$type   = isset( $overrides['discount_type'] ) && 'fixed_cart' === $overrides['discount_type'] ? 'fixed_cart' : 'percent';
		$amount = isset( $overrides['amount'] ) && is_numeric( $overrides['amount'] ) ? (float) $overrides['amount'] : (float) $s['discount_percent'];
		if ( 'percent' === $type && ( $amount < 1 || $amount > 100 ) ) {
			return new WP_Error( 'stotoswp_bad_amount', __( 'The discount must be between 1 and 100 percent.', 'stotos' ), array( 'status' => 400 ) );
		}
		if ( 'fixed_cart' === $type && $amount <= 0 ) {
			return new WP_Error( 'stotoswp_bad_amount', __( 'The discount amount must be above zero.', 'stotos' ), array( 'status' => 400 ) );
		}
		$min = isset( $overrides['min_amount'] ) && is_numeric( $overrides['min_amount'] ) ? max( 0, (float) $overrides['min_amount'] ) : (float) $s['min_amount'];

		$expires_ts = self::expiry_timestamp( (int) $s['valid_days'] );
		if ( array_key_exists( 'expires', $overrides ) ) {
			$date = trim( (string) $overrides['expires'] );
			if ( '' === $date ) {
				$expires_ts = 0; // never expires
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$end = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone() );
				if ( ! $end || $end->getTimestamp() < time() ) {
					return new WP_Error( 'stotoswp_bad_expiry', __( 'The expiry date must be today or later.', 'stotos' ), array( 'status' => 400 ) );
				}
				$expires_ts = $end->getTimestamp();
			} else {
				return new WP_Error( 'stotoswp_bad_expiry', __( 'The expiry date is not valid.', 'stotos' ), array( 'status' => 400 ) );
			}
		}

		$code = isset( $overrides['code'] ) ? wc_format_coupon_code( (string) $overrides['code'] ) : '';
		if ( array_key_exists( 'code', $overrides ) && '' === $code ) {
			return new WP_Error( 'stotoswp_bad_code', __( 'Enter a coupon code.', 'stotos' ), array( 'status' => 400 ) );
		}
		if ( '' !== $code ) {
			$code = strtoupper( $code );
			if ( stotoswp_test_mail() && 0 !== strpos( $code, 'TEST-' ) ) {
				$code = 'TEST-' . $code; // easy to find and delete after the test
			}
			if ( wc_get_coupon_id_by_code( $code ) ) {
				return new WP_Error( 'stotoswp_code_exists', __( 'A coupon with this code already exists. Choose another code.', 'stotos' ), array( 'status' => 409 ) );
			}
		} else {
			$code = self::generate_code( 'percent' === $type ? (int) round( $amount ) : 0, $customer_id );
		}

		$usage = array_key_exists( 'usage_limit', $overrides ) ? max( 0, (int) $overrides['usage_limit'] ) : 1;
		return array(
			'code'           => $code,
			'discount_type'  => $type,
			'amount'         => $amount,
			'min_amount'     => $min,
			'expires_ts'     => (int) $expires_ts,
			'usage_limit'    => $usage,
			'individual_use' => array_key_exists( 'individual_use', $overrides ) ? (bool) $overrides['individual_use'] : true,
			'free_shipping'  => ! empty( $overrides['free_shipping'] ),
		);
	}

	/** End of the last valid day, site time, as a UTC timestamp. */
	public static function expiry_timestamp( $valid_days ) {
		$end = ( new DateTimeImmutable( 'today', wp_timezone() ) )
			->modify( '+' . max( 1, (int) $valid_days ) . ' days' )
			->setTime( 23, 59, 59 );
		return $end->getTimestamp();
	}

	/** WINBACK15-42-SXYZ12, with a numeric suffix when the code already exists. */
	public static function generate_code( $percent, $customer_id ) {
		$base = ( stotoswp_test_mail() ? 'TEST-' : '' ) . 'WINBACK' . ( (int) $percent > 0 ? (int) $percent : '' ) . '-' . (int) $customer_id . '-' . strtoupper( base_convert( (string) time(), 10, 36 ) );
		$code = $base;
		$n    = 2;
		while ( function_exists( 'wc_get_coupon_id_by_code' ) && wc_get_coupon_id_by_code( $code ) ) {
			$code = $base . '-' . $n;
			++$n;
		}
		return $code;
	}

	/**
	 * @return int|WP_Error Coupon post id.
	 */
	private static function create_coupon( array $opts, $email, $customer_id ) {
		try {
			$coupon = new WC_Coupon();
			$coupon->set_code( $opts['code'] );
			/* translators: %s: customer email */
			$coupon->set_description( sprintf( __( 'Stotos winback coupon for %s', 'stotos' ), $email ) );
			$coupon->set_discount_type( $opts['discount_type'] );
			$coupon->set_amount( (float) $opts['amount'] );
			$coupon->set_individual_use( (bool) $opts['individual_use'] );
			$coupon->set_usage_limit( (int) $opts['usage_limit'] );
			$coupon->set_usage_limit_per_user( (int) $opts['usage_limit'] > 0 ? 1 : 0 );
			if ( $opts['expires_ts'] ) {
				$coupon->set_date_expires( (int) $opts['expires_ts'] );
			}
			$coupon->set_email_restrictions( array( $email ) );
			if ( (float) $opts['min_amount'] > 0 ) {
				$coupon->set_minimum_amount( (float) $opts['min_amount'] );
			}
			$coupon->set_free_shipping( (bool) $opts['free_shipping'] );
			$id = $coupon->save();
		} catch ( Exception $e ) {
			return new WP_Error( 'stotoswp_coupon_failed', $e->getMessage() );
		}
		if ( ! $id ) {
			return new WP_Error( 'stotoswp_coupon_failed', __( 'The coupon could not be created.', 'stotos' ) );
		}
		update_post_meta( $id, '_stotoswp_winback', 1 );
		update_post_meta( $id, '_stotoswp_customer_id', (int) $customer_id );
		return (int) $id;
	}

	/* ---------- email ---------- */

	/**
	 * Subject and HTML for one row, in the store language.
	 *
	 * @param array $row  Stored row (name, email, coupon_code, discount_percent, min_amount, currency, expires_at).
	 * @param array $s    Settings.
		 * @return array{subject:string,html:string}
	 */
	public static function build_email( array $row, array $s ) {
		$switched = switch_to_locale( get_locale() );
		try {
			$store      = Stotoswp_Mail::store_name();
			$name       = trim( (string) $row['name'] );
			$name       = '' !== $name ? $name : __( 'there', 'stotos' );
			$expiry_ts  = ! empty( $row['expires_at'] ) ? strtotime( (string) $row['expires_at'] . ' UTC' ) : 0;
			$expiry     = $expiry_ts ? wp_date( Stotoswp_WC_Data::DATE_FORMAT, $expiry_ts ) : '';
			$fixed      = isset( $row['discount_type'] ) && 'fixed_cart' === $row['discount_type'];
			$min        = (float) $row['min_amount'];
			$currency   = (string) $row['currency'];
			$min_html   = $min > 0 ? wp_kses_post( wc_price( $min, array( 'currency' => $currency ) ) ) : '';
			$min_text   = $min > 0 ? html_entity_decode( wp_strip_all_tags( wc_price( $min, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' ) : '';
			$code       = (string) $row['coupon_code'];
			$discount   = $fixed
				? html_entity_decode( wp_strip_all_tags( wc_price( (float) $row['discount_amount'], array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' )
				: (string) (int) $row['discount_percent'];

			$text_values = array(
				'{name}'     => $name,
				'{store}'    => $store,
				'{discount}' => (string) $discount,
				'{code}'     => $code,
				'{expiry}'   => $expiry,
				'{min}'      => $min_text,
			);
			$html_values = array_map( 'esc_html', $text_values );
			$html_values['{min}'] = $min_html ? $min_html : esc_html( $min_text );

			$subject_tpl = '' !== trim( (string) $s['subject'] ) ? (string) $s['subject'] : self::default_subject();
			$heading_tpl = '' !== trim( (string) ( isset( $s['heading'] ) ? $s['heading'] : '' ) ) ? (string) $s['heading'] : self::default_heading();
			$message_tpl = '' !== trim( (string) $s['message'] ) ? (string) $s['message'] : self::default_message();
			if ( $fixed ) {
				// Templates say "{discount}%"; a fixed amount already carries its currency.
				$subject_tpl = str_replace( '{discount}%', '{discount}', $subject_tpl );
				$heading_tpl = str_replace( '{discount}%', '{discount}', $heading_tpl );
				$message_tpl = str_replace( '{discount}%', '{discount}', $message_tpl );
			}
			$heading     = strtr( esc_html( $heading_tpl ), $html_values );
			$subject     = wp_specialchars_decode( strtr( $subject_tpl, $text_values ), ENT_QUOTES );
			$message = strtr( nl2br( esc_html( $message_tpl ) ), $html_values );

			$terms = '';
			if ( $min > 0 ) {
				/* translators: %s: minimum order amount */
				$terms .= sprintf( esc_html__( 'Minimum order: %s.', 'stotos' ), $html_values['{min}'] ) . ' ';
			}
			if ( '' !== $expiry ) {
				/* translators: %s: expiry date */
				$terms .= sprintf( esc_html__( 'Valid until %s.', 'stotos' ), '<strong>' . esc_html( $expiry ) . '</strong>' );
			}

			$body = '<div style="background: #f6f3ff; border: 1px dashed #aa66ff; border-radius: 12px; padding: 20px; margin: 24px 0; text-align: center;">' . "\n"
				. '<div style="font-size: 13px; color: #555; margin-bottom: 8px;">' . esc_html__( 'YOUR PERSONAL COUPON CODE', 'stotos' ) . '</div>' . "\n"
				. '<div style="font-size: 22px; font-weight: 700; letter-spacing: 1px; color: #6a2cdb;">' . esc_html( $code ) . '</div>' . "\n"
				. '</div>' . "\n"
				. '<p style="font-size: 14px; color: #555;">' . $terms . '</p>' . "\n";
			$html = Stotoswp_Mail::render(
				array(
					'heading'  => $heading,
					'message'  => $message,
					'body'     => $body,
					/* translators: %s: store name */
					'reason'   => sprintf( esc_html__( "You're receiving this because you previously shopped at %s.", 'stotos' ), esc_html( $store ) ),
					'email'    => (string) $row['email'],
					'campaign' => 'winback',
				)
			);
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
		return array(
			'subject' => $subject,
			'html'    => $html,
		);
	}

	/**
	 * wp_mail with HTML headers and the store's sender; captures the transport error.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public static function send_email( $to, $subject, $html ) {
		return Stotoswp_Mail::send_email( $to, $subject, $html );
	}

	/**
	 * Rendered sample of the email with the given (possibly unsaved) texts.
	 *
	 * @param string $subject Subject template, '' for the default.
	 * @param string $message Intro template, '' for the default.
	 * @param string $heading Heading template, '' for the default.
	 * @return array{subject:string,html:string}
	 */
	public static function sample_email( $subject, $message, $heading = '' ) {
		$s            = self::get();
		$s['subject'] = (string) $subject;
		$s['heading'] = (string) $heading;
		$s['message'] = (string) $message;
		$user         = wp_get_current_user();
		$row          = array(
			'name'             => $user && $user->exists() ? $user->display_name : '',
			'email'            => $user && $user->exists() ? $user->user_email : 'customer@example.com',
			'coupon_code'      => 'WINBACK' . (int) $s['discount_percent'] . '-42-SAMPLE',
			'discount_percent' => (int) $s['discount_percent'],
			'discount_type'    => 'percent',
			'discount_amount'  => (float) $s['discount_percent'],
			'min_amount'       => (float) $s['min_amount'],
			'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR',
			'expires_at'       => gmdate( 'Y-m-d H:i:s', self::expiry_timestamp( (int) $s['valid_days'] ) ),
		);
		return self::build_email( $row, $s );
	}

	/* ---------- redemptions ---------- */

	/**
	 * Record the order when one of our coupons is used.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status (no wc- prefix).
	 * @param WC_Order $order    Order.
	 */
	public static function on_order_status_changed( $order_id, $from, $to, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$codes = array_filter( array_map( 'strtolower', (array) $order->get_coupon_codes() ) );
		if ( 0 === count( $codes ) ) {
			return;
		}
		self::attach_order( $codes, $order, (string) $to );
	}

	/**
	 * Link an order to our rows by coupon code.
	 *
	 * @param string[] $codes  Lowercased coupon codes.
	 * @param WC_Order $order  Order.
	 * @param string   $status Status without prefix.
	 */
	private static function attach_order( array $codes, WC_Order $order, $status ) {
		global $wpdb;
		if ( 0 === count( $codes ) ) {
			return;
		}
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$order_id     = (int) $order->get_id();
		$ids          = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE LOWER(coupon_code) IN ({$placeholders}) AND (order_id = 0 OR order_id = %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array_values( $codes ), array( $order_id ) )
			)
		);
		if ( 0 === count( $ids ) ) {
			return;
		}
		$paid    = in_array( $status, wc_get_is_paid_statuses(), true );
		// Redeemed = the order was paid; orders paid later (bank transfer) count from the payment.
		$paid_on = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$when    = $paid_on ? gmdate( 'Y-m-d H:i:s', $paid_on->getTimestamp() ) : gmdate( 'Y-m-d H:i:s' );
		foreach ( $ids as $id ) {
			$data = array(
				'order_id'     => $order_id,
				'order_total'  => (float) $order->get_total(),
				'order_status' => mb_substr( $status, 0, 20 ),
			);
			if ( $paid ) {
				$current = $wpdb->get_var( $wpdb->prepare( "SELECT redeemed_at FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! $current ) {
					$data['redeemed_at'] = $when;
				}
			}
			$wpdb->update( $table, $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
	}

	/**
	 * Find orders for our coupons that the status hook missed (plugin inactive,
	 * imported orders). Reads woocommerce_order_items, which is written at
	 * checkout under both HPOS and legacy storage. Throttled to every 10 min.
	 *
	 * @param bool $force Ignore the throttle.
	 */
	public static function backfill_redemptions( $force = false ) {
		global $wpdb;
		if ( ! $force && get_transient( self::BACKFILL_LOCK ) ) {
			return;
		}
		set_transient( self::BACKFILL_LOCK, 1, 10 * MINUTE_IN_SECONDS );
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$table = self::table();
		$codes = $wpdb->get_col( "SELECT coupon_code FROM {$table} WHERE email_status = 'sent' AND order_id = 0 ORDER BY issued_at DESC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		self::backfill_codes( (array) $codes );
	}

	/**
	 * Attach orders that used the given coupon codes (lowercase or not).
	 *
	 * @param string[] $codes Coupon codes, up to a few hundred per call.
	 */
	public static function backfill_codes( array $codes ) {
		global $wpdb;
		$codes = array_values( array_unique( array_filter( array_map( 'strtolower', $codes ) ) ) );
		if ( 0 === count( $codes ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$items        = $wpdb->prefix . 'woocommerce_order_items';
		$placeholders = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$matches      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, order_item_name FROM {$items} WHERE order_item_type = 'coupon' AND LOWER(order_item_name) IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$codes
			),
			ARRAY_A
		);
		foreach ( (array) $matches as $m ) {
			$order = wc_get_order( (int) $m['order_id'] );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			self::attach_order( array( strtolower( (string) $m['order_item_name'] ) ), $order, $order->get_status() );
		}
	}

	/* ---------- reporting ---------- */

	/**
	 * @return array{issued:int,redeemed:int,revenue:float,revenue_text:string,pending:float,pending_count:int,pending_text:string,currency:string,rate:float}
	 */
	public static function stats() {
		global $wpdb;
		$table    = self::table();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$paid     = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		$ph       = implode( ',', array_fill( 0, count( $paid ), '%s' ) );
		$issued   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE email_status = 'sent'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row      = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS n, COALESCE(SUM(order_total),0) AS revenue FROM {$table} WHERE redeemed_at IS NOT NULL AND order_status IN ({$ph}) AND currency = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $paid, array( $currency ) )
			),
			ARRAY_A
		);
		$redeemed = $row ? (int) $row['n'] : 0;
		$revenue  = $row ? (float) $row['revenue'] : 0.0;
		// Coupon used, order not paid yet (pending, on-hold…): money that may still arrive.
		$dead     = array( 'cancelled', 'refunded', 'failed', 'trash', 'draft', 'checkout-draft' );
		$dph      = implode( ',', array_fill( 0, count( $dead ), '%s' ) );
		$pend     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS n, COALESCE(SUM(order_total),0) AS revenue FROM {$table} WHERE order_id > 0 AND redeemed_at IS NULL AND order_status NOT IN ({$ph}) AND order_status NOT IN ({$dph}) AND currency = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $paid, $dead, array( $currency ) )
			),
			ARRAY_A
		);
		$pending  = $pend ? (float) $pend['revenue'] : 0.0;
		$fmt      = function ( $amount ) use ( $currency ) {
			return function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' ) : '';
		};
		return array(
			'issued'       => $issued,
			'redeemed'     => $redeemed,
			'revenue'      => $revenue,
			// Same formatting as the server-rendered tile, so a JS refresh does not change the look.
			'revenue_text'  => $fmt( $revenue ),
			'pending'       => $pending,
			'pending_count' => $pend ? (int) $pend['n'] : 0,
			'pending_text'  => $pending > 0 ? $fmt( $pending ) : '',
			'currency'      => $currency,
			'rate'         => $issued > 0 ? round( $redeemed / $issued * 100, 1 ) : 0.0,
		);
	}

	/**
	 * Issued coupons for the admin table.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $status   all | sent | failed | redeemed.
	 * @return array{rows:array[],total:int,pages:int}
	 */
	public static function list_rows( $page = 1, $per_page = 50, $status = 'all' ) {
		global $wpdb;
		$table = self::table();
		$where = '1=1';
		if ( 'sent' === $status ) {
			$where = "email_status = 'sent' AND redeemed_at IS NULL";
		} elseif ( 'failed' === $status ) {
			$where = "email_status = 'failed'";
		} elseif ( 'redeemed' === $status ) {
			$where = 'redeemed_at IS NOT NULL';
		}
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$pages  = max( 1, (int) ceil( $total / max( 1, $per_page ) ) );
		$page   = max( 1, min( $page, $pages ) );
		$offset = ( $page - 1 ) * $per_page;
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY issued_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$optout = self::optout_list();
		$now    = time();
		$out    = array();
		foreach ( (array) $rows as $r ) {
			$out[] = self::format_row( $r, $optout, $now );
		}
		return array(
			'rows'  => $out,
			'total' => $total,
			'pages' => $pages,
		);
	}

	/** Row as the JS sees it: plain values, ISO dates, derived state. */
	public static function format_row( array $r, $optout = null, $now = null ) {
		$optout     = null === $optout ? self::optout_list() : $optout;
		$now        = null === $now ? time() : $now;
		$expires_ts = ! empty( $r['expires_at'] ) ? strtotime( $r['expires_at'] . ' UTC' ) : 0;
		$deleted    = (int) $r['coupon_id'] > 0 && 'sent' === $r['email_status'] && ! get_post_status( (int) $r['coupon_id'] );
		$state      = 'failed' === $r['email_status'] ? 'failed' : ( $r['redeemed_at'] ? 'redeemed' : ( $deleted ? 'deleted' : ( $expires_ts && $expires_ts < $now ? 'expired' : 'sent' ) ) );
		$order_url  = '';
		if ( (int) $r['order_id'] > 0 ) {
			$hpos      = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			$order_url = $hpos
				? admin_url( 'admin.php?page=wc-orders&action=edit&id=' . (int) $r['order_id'] )
				: admin_url( 'post.php?post=' . (int) $r['order_id'] . '&action=edit' );
		}
		return array(
			'id'               => (int) $r['id'],
			'customer_id'      => (int) $r['customer_id'],
			'name'             => (string) $r['name'],
			'email'            => (string) $r['email'],
			'coupon_code'      => (string) $r['coupon_code'],
			'discount_percent' => (int) $r['discount_percent'],
			'discount_type'    => isset( $r['discount_type'] ) && 'fixed_cart' === $r['discount_type'] ? 'fixed_cart' : 'percent',
			'discount_amount'  => isset( $r['discount_amount'] ) ? (float) $r['discount_amount'] : (float) $r['discount_percent'],
			'min_amount'       => (float) $r['min_amount'],
			'currency'         => (string) $r['currency'],
			'source'           => (string) $r['source'],
			'email_status'     => (string) $r['email_status'],
			'error_message'    => (string) $r['error_message'],
			'state'            => $state,
			'issued_at'        => gmdate( 'c', strtotime( $r['issued_at'] . ' UTC' ) ),
			'expires_at'       => $expires_ts ? gmdate( 'c', $expires_ts ) : null,
			'order_id'         => (int) $r['order_id'],
			'order_total'      => (float) $r['order_total'],
			'order_status'     => (string) $r['order_status'],
			'order_url'        => $order_url ? esc_url_raw( $order_url ) : '',
			'redeemed_at'      => $r['redeemed_at'] ? gmdate( 'c', strtotime( $r['redeemed_at'] . ' UTC' ) ) : null,
			'excluded'         => in_array( strtolower( (string) $r['email'] ), $optout, true ),
			'channel'          => isset( $r['channel'] ) && 'stotos' === $r['channel'] ? 'stotos' : 'wp_mail',
			'delivery_status'  => isset( $r['delivery_status'] ) ? (string) $r['delivery_status'] : '',
		);
	}

	/**
	 * What the drawer needs for one customer.
	 *
	 * @param int $customer_id wc_customer_lookup id.
	 * @return array{email:string,excluded:bool,last:array|null,in_cooldown:bool,cooldown_until:string|null}
	 */
	public static function customer_state( $customer_id ) {
		global $wpdb;
		$identity = Stotoswp_WC_Data::customer_identity( (int) $customer_id );
		$email    = $identity ? strtolower( (string) $identity['email'] ) : '';
		$table    = self::table();
		$last     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE email_status = 'sent' AND (customer_id = %d OR (email <> '' AND email = %s)) ORDER BY issued_at DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $customer_id,
				$email
			),
			ARRAY_A
		);
		$sent_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE email_status = 'sent' AND (customer_id = %d OR (email <> '' AND email = %s))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $customer_id,
				$email
			)
		);
		$s        = self::get();
		$until    = null;
		$cooldown = false;
		if ( $last ) {
			$until_ts = strtotime( $last['issued_at'] . ' UTC' ) + (int) $s['cooldown_days'] * DAY_IN_SECONDS;
			$cooldown = $until_ts > time();
			$until    = gmdate( 'c', $until_ts );
		}
		return array(
			'email'          => $email,
			'excluded'       => '' !== $email && self::is_opted_out( $email ),
			'sent_count'     => $sent_count,
			'last'           => $last ? self::format_row( $last ) : null,
			'in_cooldown'    => $cooldown,
			'cooldown_until' => $cooldown ? $until : null,
		);
	}
}
