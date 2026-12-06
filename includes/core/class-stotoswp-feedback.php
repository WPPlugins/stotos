<?php
/**
 * Review Requests: after an order is completed, the admin can email the
 * customer from this store and ask for a review of what they bought. Each
 * product in the email links to its own WooCommerce review form; reviews that
 * follow are matched back to the request. One email per order, sent through
 * the site's own mail.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Feedback {

	const OPTION         = 'stotoswp_feedback';
	const LAST_RUN       = 'stotoswp_feedback_last_run';
	const DB_VERSION_OPT = 'stotoswp_feedback_db_version';
	const DB_VERSION     = '3'; // 3: drop the nightly action of 1.1.x (automation moved to Stotos Pro)
	const HOOK           = 'stotoswp_feedback_run';
	const LOCK           = 'stotoswp_feedback_lock';
	const BACKFILL_LOCK  = 'stotoswp_feedback_backfill';
	const MAX_PRODUCTS   = 3;
	const MAX_FAILED     = 3;
	const BACKFILL_DAYS  = 90;

	public function __construct() {
		add_action( 'comment_post', array( __CLASS__, 'on_comment_post' ), 20, 3 ); // after WC stored the rating (priority 1)
	}

	/* ---------- settings ---------- */

	public static function defaults() {
		return array(
			'cooldown_days' => 30,
			'subject'       => '',
			'heading'       => '',
			'message'       => '',
		);
	}

	public static function default_subject() {
		return __( 'How was your order from {store}?', 'stotos' );
	}

	public static function default_heading() {
		return __( 'Thanks for your order, {name}!', 'stotos' );
	}

	public static function default_message() {
		return __( "We'd love to hear what you think. A short review helps other shoppers choose and takes only a minute.", 'stotos' );
	}

	/** Settings with defaults filled in. */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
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
			'cooldown_days' => (int) $clamp( isset( $raw['cooldown_days'] ) ? $raw['cooldown_days'] : null, 7, 365, $d['cooldown_days'] ),
			'subject'       => mb_substr( sanitize_text_field( isset( $raw['subject'] ) ? (string) $raw['subject'] : '' ), 0, 200 ),
			'heading'       => mb_substr( sanitize_text_field( isset( $raw['heading'] ) ? (string) $raw['heading'] : '' ), 0, 200 ),
			'message'       => mb_substr( sanitize_textarea_field( isset( $raw['message'] ) ? (string) $raw['message'] : '' ), 0, 2000 ),
		);
	}

	/** True when WooCommerce accepts product reviews. */
	public static function reviews_enabled() {
		return 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' );
	}

	/**
	 * True when guests cannot leave a review at all: WooCommerce accepts
	 * reviews only from logged-in verified owners, or WordPress requires an
	 * account to comment.
	 */
	public static function guests_blocked() {
		return 'yes' === get_option( 'woocommerce_review_rating_verification_required', 'no' )
			|| (bool) get_option( 'comment_registration', 0 );
	}

	public static function ratings_enabled() {
		return self::reviews_enabled() && 'yes' === get_option( 'woocommerce_enable_review_rating', 'yes' );
	}

	/* ---------- table ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'stotoswp_feedback_requests';
	}

	/** Create or upgrade the requests table (dbDelta). Safe to call repeatedly. */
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
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  product_ids varchar(100) NOT NULL DEFAULT '',
  source varchar(10) NOT NULL DEFAULT 'auto',
  email_status varchar(10) NOT NULL DEFAULT 'sent',
  error_message varchar(255) NOT NULL DEFAULT '',
  tokens smallint(5) unsigned NOT NULL DEFAULT 0,
  ledger_entry bigint(20) unsigned NOT NULL DEFAULT 0,
  channel varchar(10) NOT NULL DEFAULT 'wp_mail',
  message_ref varchar(40) NOT NULL DEFAULT '',
  delivery_status varchar(12) NOT NULL DEFAULT '',
  delivery_at datetime NULL DEFAULT NULL,
  sent_at datetime NOT NULL,
  review_comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  review_product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  review_rating tinyint(3) unsigned NOT NULL DEFAULT 0,
  reviewed_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY customer_id (customer_id),
  KEY email (email(100)),
  KEY sent_at (sent_at),
  KEY review_comment_id (review_comment_id),
  KEY order_sent (order_id, email_status),
  KEY message_ref (message_ref)
) {$charset};";
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	public static function maybe_install() {
		if ( get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION ) {
			self::install();
			self::unschedule(); // nightly runs of earlier versions are gone: drop their scheduled action
		}
	}

	/** Remove the nightly action left by versions before 1.0.1. */
	public static function unschedule() {
		Stotoswp_Mail::unschedule( self::HOOK );
		delete_transient( self::LOCK );
	}

	/* ---------- candidates ---------- */

	/**
	 * One order → candidate, or the reason it is skipped.
	 *
	 * @param WC_Order $order Completed order.
	 * @param array    $s     Settings.
	 * @param array    $ctx   cooldown, failed, optout maps (empty for a manual request).
	 * @return array|string
	 */
	public static function candidate_from_order( WC_Order $order, array $s, array $ctx ) {
		if ( 'completed' !== $order->get_status() ) {
			return 'not_completed';
		}
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( ! is_email( $email ) ) {
			return 'no_email';
		}
		$user_id = (int) $order->get_customer_id();
		if ( 0 === $user_id && self::guests_blocked() ) {
			return 'guest_blocked';
		}
		if ( in_array( $email, $ctx['optout'], true ) ) {
			return 'optout';
		}
		$customer_id = self::resolve_customer_id( $order );
		$keys        = array( 'e:' . $email );
		if ( $customer_id ) {
			$keys[] = 'c:' . $customer_id;
		}
		foreach ( $keys as $k ) {
			if ( isset( $ctx['cooldown'][ $k ] ) ) {
				return 'cooldown';
			}
			if ( isset( $ctx['failed'][ $k ] ) && $ctx['failed'][ $k ] >= self::MAX_FAILED ) {
				return 'failed_blocked';
			}
		}
		$products = self::eligible_products( $order, $email, $user_id );
		if ( 0 === count( $products ) ) {
			return 'no_products';
		}
		$completed = $order->get_date_completed();
		return array(
			'order_id'     => (int) $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'completed_at' => $completed ? $completed->date( 'c' ) : '',
			'customer_id'  => $customer_id,
			'user_id'      => $user_id,
			'email'        => $email,
			'name'         => trim( (string) $order->get_billing_first_name() ),
			'products'     => $products,
		);
	}

	/**
	 * Reviewable products of an order, biggest line first, at most MAX_PRODUCTS:
	 * published, visible, reviews open, not yet reviewed by this customer.
	 *
	 * @return array[] {id, name, url, image, total}
	 */
	public static function eligible_products( WC_Order $order, $email, $user_id ) {
		$totals = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$pid = (int) $item->get_product_id(); // parent product; reviews live there
			if ( $pid <= 0 ) {
				continue;
			}
			$totals[ $pid ] = ( isset( $totals[ $pid ] ) ? $totals[ $pid ] : 0 ) + (float) $item->get_total();
		}
		if ( 0 === count( $totals ) ) {
			return array();
		}
		arsort( $totals );
		$reviewed = self::already_reviewed( array_keys( $totals ), $email, (int) $user_id );
		$out      = array();
		foreach ( $totals as $pid => $total ) {
			if ( in_array( $pid, $reviewed, true ) ) {
				continue;
			}
			$p = wc_get_product( $pid );
			if ( ! $p instanceof WC_Product || 'publish' !== $p->get_status() || 'hidden' === $p->get_catalog_visibility() ) {
				continue;
			}
			if ( ! comments_open( $pid ) ) {
				continue;
			}
			$image = $p->get_image_id() ? wp_get_attachment_image_url( (int) $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
			$out[] = array(
				'id'    => $pid,
				'name'  => $p->get_name(),
				'url'   => $p->get_permalink() . '#reviews',
				'image' => $image ? $image : ( function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'woocommerce_thumbnail' ) : '' ),
				'total' => (float) $total,
			);
			if ( count( $out ) >= self::MAX_PRODUCTS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Product ids among $product_ids this customer already reviewed (approved or pending).
	 *
	 * @return int[]
	 */
	public static function already_reviewed( array $product_ids, $email, $user_id = 0 ) {
		global $wpdb;
		$product_ids = array_values( array_filter( array_map( 'intval', $product_ids ) ) );
		if ( 0 === count( $product_ids ) ) {
			return array();
		}
		$ph     = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		$params = $product_ids;
		$who    = 'LOWER(comment_author_email) = %s';
		$params[] = strtolower( trim( (string) $email ) );
		if ( (int) $user_id > 0 ) {
			$who     .= ' OR user_id = %d';
			$params[] = (int) $user_id;
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT comment_post_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ph}) AND comment_type IN ('review','comment','') AND comment_approved IN ('0','1') AND ({$who})", $params ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * wc_customer_lookup id for an order, the way WC Analytics resolves it:
	 * order stats first, then the lookup by user, then by email. 0 if unknown.
	 */
	public static function resolve_customer_id( WC_Order $order ) {
		global $wpdb;
		$stats  = $wpdb->prefix . 'wc_order_stats';
		$lookup = $wpdb->prefix . 'wc_customer_lookup';
		$id     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$stats} WHERE order_id = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $id > 0 ) {
			return $id;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id > 0 ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$lookup} WHERE user_id = %d LIMIT 1", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $id > 0 ) {
				return $id;
			}
		}
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( '' === $email ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$lookup} WHERE email = %s ORDER BY user_id IS NOT NULL DESC LIMIT 1", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The order a manual request for this customer would be about: the given
	 * one, or their latest completed order with something left to review.
	 *
	 * @param int $customer_id wc_customer_lookup id.
	 * @param int $order_id    Optional specific order.
	 * @return array|WP_Error Candidate array (see candidate_from_order).
	 */
	public static function latest_order_for_customer( $customer_id, $order_id = 0 ) {
		global $wpdb;
		$identity = Stotoswp_WC_Data::customer_identity( (int) $customer_id );
		if ( ! $identity ) {
			return new WP_Error( 'stotoswp_unknown_customer', __( 'Customer not found.', 'stotos' ), array( 'status' => 404 ) );
		}
		$args = array(
			'type'    => 'shop_order',
			'status'  => 'completed',
			'orderby' => 'date',
			'order'   => 'DESC',
			'limit'   => 5,
			'return'  => 'ids',
		);
		if ( $identity['user_id'] > 0 ) {
			$args['customer_id'] = $identity['user_id'];
		} elseif ( '' !== $identity['email'] ) {
			$args['billing_email'] = $identity['email'];
		} else {
			return new WP_Error( 'stotoswp_feedback_no_email', __( 'This customer has no email address.', 'stotos' ), array( 'status' => 409 ) );
		}
		$ids = $order_id > 0 ? array( (int) $order_id ) : array_map( 'intval', (array) wc_get_orders( $args ) );
		$s   = self::get();
		$ctx = array( 'cooldown' => array(), 'failed' => array(), 'optout' => array() ); // manual: cooldown/opt-out are explained separately
		$table  = self::table();
		$reason = 'no_order';
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			if ( $order_id > 0 ) {
				$mine = ( $identity['user_id'] > 0 && (int) $order->get_customer_id() === (int) $identity['user_id'] )
					|| ( '' !== $identity['email'] && strtolower( (string) $order->get_billing_email() ) === strtolower( $identity['email'] ) );
				if ( ! $mine ) {
					return new WP_Error( 'stotoswp_feedback_no_order', __( 'This order does not belong to the customer.', 'stotos' ), array( 'status' => 409 ) );
				}
			}
			$sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND email_status = 'sent'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $sent > 0 ) {
				$reason = 'already_sent';
				continue;
			}
			$cand = self::candidate_from_order( $order, $s, $ctx );
			if ( is_array( $cand ) ) {
				return $cand;
			}
			$reason = $cand;
		}
		return self::reason_error( $reason );
	}

	/* ---------- send ---------- */

	/**
	 * Ask one customer for a review, by hand from the admin, through the site's
	 * own mail.
	 *
	 * @param string $source        Kept for compatibility; always 'manual'.
	 * @param int    $only_customer wc_customer_lookup id.
	 * @param int    $order_id      Optional order; the latest completed one otherwise.
	 * @return array|WP_Error The stored row.
	 */
	public static function run( $source = 'manual', $only_customer = 0, $order_id = 0 ) {
		unset( $source );
		$only_customer = (int) $only_customer;
		self::maybe_install();

		if ( ! stotoswp_wc_active() || ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'stotoswp_no_woocommerce', __( 'WooCommerce is not active.', 'stotos' ), array( 'status' => 409 ) );
		}
		if ( $only_customer <= 0 ) {
			return new WP_Error( 'stotoswp_bad_request', __( 'Choose a customer.', 'stotos' ), array( 'status' => 400 ) );
		}
		if ( get_transient( self::LOCK . '_' . $only_customer ) ) {
			return new WP_Error( 'stotoswp_feedback_busy', __( 'A review request for this customer is being sent. Try again in a minute.', 'stotos' ), array( 'status' => 409 ) );
		}
		set_transient( self::LOCK . '_' . $only_customer, time(), MINUTE_IN_SECONDS );

		try {
			$s      = self::get();
			$sender = Stotoswp_Mail::sender();
			if ( ! $sender['valid'] ) {
				return new WP_Error( 'stotoswp_feedback_bad_from', __( 'No valid sender address. Set one under WooCommerce → Settings → Emails.', 'stotos' ), array( 'status' => 409 ) );
			}
			self::backfill_reviews();
			if ( ! self::reviews_enabled() ) {
				return self::reason_error( 'reviews_off' );
			}
			$state = self::customer_state( $only_customer );
			if ( '' === $state['email'] ) {
				return self::reason_error( 'no_email' );
			}
			if ( $state['excluded'] ) {
				return self::reason_error( 'optout' );
			}
			if ( $state['in_cooldown'] ) {
				return new WP_Error(
					'stotoswp_feedback_cooldown',
					sprintf(
						/* translators: 1: date, 2: days */
						__( 'They already received a review request on %1$s. The cooldown is %2$d days.', 'stotos' ),
						wp_date( Stotoswp_WC_Data::DATE_FORMAT, strtotime( $state['last']['sent_at'] ) ),
						(int) $s['cooldown_days']
					),
					array( 'status' => 409, 'sent_at' => $state['last']['sent_at'] )
				);
			}
			$cand = self::latest_order_for_customer( $only_customer, (int) $order_id );
			if ( is_wp_error( $cand ) ) {
				return $cand;
			}
			$row = self::send( $cand, $s, 'manual' );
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

	/** A skip reason as the 409 the drawer shows. */
	private static function reason_error( $reason ) {
		$texts = array(
			'no_email'       => __( 'This customer has no email address.', 'stotos' ),
			'optout'         => __( 'This customer is excluded from Stotos emails.', 'stotos' ),
			'no_order'       => __( 'This customer has no completed order yet.', 'stotos' ),
			'already_sent'   => __( 'A review request for their latest order was already sent.', 'stotos' ),
			'no_products'    => __( 'Nothing left to review: the products are not reviewable or were already reviewed.', 'stotos' ),
			'guest_blocked'  => __( 'Guest orders are skipped: WooCommerce only accepts reviews from logged-in customers.', 'stotos' ),
			'reviews_off'    => __( 'Product reviews are disabled in WooCommerce.', 'stotos' ),
			'not_completed'  => __( 'This order is not completed.', 'stotos' ),
			'cooldown'       => __( 'This customer received a review request recently.', 'stotos' ),
			'failed_blocked' => __( 'Emails to this customer kept failing.', 'stotos' ),
		);
		$reason = isset( $texts[ $reason ] ) ? $reason : 'no_order';
		return new WP_Error( 'stotoswp_feedback_' . $reason, $texts[ $reason ], array( 'status' => 409 ) );
	}

	/* ---------- send ---------- */

	/**
	 * Send the email and store the row; a failed row is kept for the log.
	 *
	 * @param array  $cand   From candidate_from_order().
	 * @param array  $s      Settings.
	 * @param string $source auto | manual.
	 * @return array|WP_Error Stored row, or the reservation error.
	 */
	public static function send( array $cand, array $s, $source ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array(
			'customer_id'  => (int) $cand['customer_id'],
			'user_id'      => (int) $cand['user_id'],
			'email'        => (string) $cand['email'],
			'name'         => mb_substr( (string) $cand['name'], 0, 200 ),
			'order_id'     => (int) $cand['order_id'],
			'product_ids'  => implode( ',', array_map( 'intval', wp_list_pluck( $cand['products'], 'id' ) ) ),
			'source'       => $source,
			'email_status' => 'failed',
			'tokens'       => 0,
			'ledger_entry' => 0,
			'sent_at'      => $now,
			'created_at'   => $now,
		);

		$mail           = self::build_email( $row, $cand['products'], $s );
		$sent           = Stotoswp_Mail::send_email( $row['email'], $mail['subject'], $mail['html'] );
		$row['channel'] = 'wp_mail';
		if ( $sent['ok'] ) {
			$row['email_status'] = 'sent';
		} else {
			$row['tokens']        = 0;
			$row['error_message'] = mb_substr( $sent['error'], 0, 255 );
		}
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row['id'] = (int) $wpdb->insert_id;
		return self::format_row( $row );
	}

	/* ---------- email ---------- */

	/**
	 * Subject and HTML of one request.
	 *
	 * @param array   $row      name, email.
	 * @param array[] $products From eligible_products().
	 * @param array   $s        Settings.
	 * @return array{subject:string,html:string}
	 */
	public static function build_email( array $row, array $products, array $s ) {
		$switched = switch_to_locale( get_locale() );
		try {
			$store = Stotoswp_Mail::store_name();
			$name  = trim( (string) $row['name'] );
			$name  = '' !== $name ? $name : __( 'there', 'stotos' );

			$text_values = array(
				'{name}'  => $name,
				'{store}' => $store,
			);
			$html_values = array_map( 'esc_html', $text_values );

			$subject_tpl = '' !== trim( (string) $s['subject'] ) ? (string) $s['subject'] : self::default_subject();
			$heading_tpl = '' !== trim( (string) $s['heading'] ) ? (string) $s['heading'] : self::default_heading();
			$message_tpl = '' !== trim( (string) $s['message'] ) ? (string) $s['message'] : self::default_message();
			$heading     = strtr( esc_html( $heading_tpl ), $html_values );
			$subject     = wp_specialchars_decode( strtr( $subject_tpl, $text_values ), ENT_QUOTES );
			$message     = strtr( nl2br( esc_html( $message_tpl ) ), $html_values );

			$button = function ( $url, $block ) {
				return '<a href="' . esc_url( $url ) . '" style="display: inline-block; background: #aa66ff; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px; padding: ' . ( $block ? '14px 28px' : '10px 18px' ) . '; border-radius: 10px;">'
					. esc_html__( 'Write a review', 'stotos' ) . '</a>';
			};
			$body = '';
			if ( 1 === count( $products ) ) {
				$p    = $products[0];
				$body = '<div style="text-align: center; margin: 28px 0;">' . "\n"
					. ( $p['image'] ? '<img src="' . esc_url( $p['image'] ) . '" alt="" width="120" height="120" style="width: 120px; height: 120px; object-fit: cover; border-radius: 12px; display: block; margin: 0 auto 12px;">' . "\n" : '' )
					. '<div style="font-size: 16px; font-weight: 600; margin: 0 0 16px;">' . esc_html( $p['name'] ) . '</div>' . "\n"
					. $button( $p['url'], true ) . "\n"
					. '</div>' . "\n";
			} else {
				$body = '<table role="presentation" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; margin: 24px 0;">' . "\n";
				foreach ( $products as $p ) {
					$body .= '<tr>'
						. '<td style="padding: 12px 0; border-top: 1px solid #eee; width: 72px; vertical-align: middle;">'
						. ( $p['image'] ? '<img src="' . esc_url( $p['image'] ) . '" alt="" width="64" height="64" style="width: 64px; height: 64px; object-fit: cover; border-radius: 10px; display: block;">' : '' )
						. '</td>'
						. '<td style="padding: 12px 12px; border-top: 1px solid #eee; vertical-align: middle; font-size: 15px; font-weight: 600;">' . esc_html( $p['name'] ) . '</td>'
						. '<td style="padding: 12px 0; border-top: 1px solid #eee; vertical-align: middle; text-align: right; white-space: nowrap;">' . $button( $p['url'], false ) . '</td>'
						. '</tr>' . "\n";
				}
				$body .= '</table>' . "\n";
			}

			/**
			 * One short plain-text line under the products, for add-ons.
			 *
			 * @param string  $note     Text, empty for none.
			 * @param array   $row      name, email (and the stored row when sending).
			 * @param array[] $products Products listed in the email.
			 */
			$note = apply_filters( 'stotoswp_feedback_email_note', '', $row, $products );
			if ( is_string( $note ) && '' !== trim( $note ) ) {
				$body .= '<p style="font-size: 14px; color: #555;">' . esc_html( mb_substr( trim( $note ), 0, 300 ) ) . '</p>' . "\n";
			}

			$html = Stotoswp_Mail::render(
				array(
					'heading'  => $heading,
					'message'  => $message,
					'body'     => $body,
					/* translators: %s: store name */
					'reason'   => sprintf( esc_html__( "You're receiving this because you recently ordered from %s.", 'stotos' ), esc_html( $store ) ),
					'email'    => (string) $row['email'],
					'campaign' => 'reviews',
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
	 * Rendered sample with the given (possibly unsaved) texts and two products
	 * of this store (or stand-ins when the catalog is empty).
	 *
	 * @return array{subject:string,html:string}
	 */
	public static function sample_email( $subject, $message, $heading = '' ) {
		$s            = self::get();
		$s['subject'] = (string) $subject;
		$s['heading'] = (string) $heading;
		$s['message'] = (string) $message;
		$user         = wp_get_current_user();
		$row          = array(
			'name'  => $user && $user->exists() ? $user->display_name : '',
			'email' => $user && $user->exists() ? $user->user_email : 'customer@example.com',
		);
		$products = array();
		if ( function_exists( 'wc_get_products' ) ) {
			foreach ( (array) wc_get_products( array( 'status' => 'publish', 'limit' => 2, 'orderby' => 'date', 'order' => 'DESC' ) ) as $p ) {
				if ( ! $p instanceof WC_Product ) {
					continue;
				}
				$image      = $p->get_image_id() ? wp_get_attachment_image_url( (int) $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
				$products[] = array(
					'id'    => $p->get_id(),
					'name'  => $p->get_name(),
					'url'   => $p->get_permalink() . '#reviews',
					'image' => $image ? $image : ( function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'woocommerce_thumbnail' ) : '' ),
					'total' => 0,
				);
			}
		}
		if ( 0 === count( $products ) ) {
			$products = array(
				array( 'id' => 0, 'name' => __( 'Sample product', 'stotos' ), 'url' => home_url( '/' ), 'image' => '', 'total' => 0 ),
				array( 'id' => 0, 'name' => __( 'Another product', 'stotos' ), 'url' => home_url( '/' ), 'image' => '', 'total' => 0 ),
			);
		}
		return self::build_email( $row, $products, $s );
	}

	/* ---------- reviews ---------- */

	/**
	 * comment_post: a new product review by someone we asked.
	 *
	 * @param int        $comment_id  Comment id.
	 * @param int|string $approved    1, 0 or 'spam'.
	 * @param array      $commentdata Comment data.
	 */
	public static function on_comment_post( $comment_id, $approved, $commentdata ) {
		if ( 'spam' === $approved || ! is_array( $commentdata ) ) {
			return;
		}
		$post_id = isset( $commentdata['comment_post_ID'] ) ? (int) $commentdata['comment_post_ID'] : 0;
		if ( $post_id <= 0 || 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$type = isset( $commentdata['comment_type'] ) ? (string) $commentdata['comment_type'] : '';
		if ( ! in_array( $type, array( 'review', 'comment', '' ), true ) ) {
			return;
		}
		self::match_review(
			array(
				'comment_ID'      => (int) $comment_id,
				'comment_post_ID' => $post_id,
				'email'           => strtolower( trim( isset( $commentdata['comment_author_email'] ) ? (string) $commentdata['comment_author_email'] : '' ) ),
				'user_id'         => isset( $commentdata['user_id'] ) ? (int) $commentdata['user_id'] : 0,
				'date_gmt'        => gmdate( 'Y-m-d H:i:s' ),
				'rating'          => (int) get_comment_meta( (int) $comment_id, 'rating', true ),
			)
		);
	}

	/**
	 * Attach a review to the most recent open request for that product and person.
	 *
	 * @param array $c comment_ID, comment_post_ID, email, user_id, date_gmt, rating.
	 * @return bool Whether a row was updated.
	 */
	public static function match_review( array $c ) {
		global $wpdb;
		$email   = isset( $c['email'] ) ? strtolower( trim( (string) $c['email'] ) ) : '';
		$user_id = isset( $c['user_id'] ) ? (int) $c['user_id'] : 0;
		if ( '' === $email && 0 === $user_id ) {
			return false;
		}
		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE email_status = 'sent' AND review_comment_id = 0 AND FIND_IN_SET(%d, product_ids) > 0 AND (email = %s OR (user_id > 0 AND user_id = %d)) AND sent_at <= %s ORDER BY sent_at DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $c['comment_post_ID'],
				$email,
				$user_id,
				(string) $c['date_gmt']
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return false;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$table,
			array(
				'review_comment_id' => (int) $c['comment_ID'],
				'review_product_id' => (int) $c['comment_post_ID'],
				'review_rating'     => max( 0, min( 5, (int) $c['rating'] ) ),
				'reviewed_at'       => (string) $c['date_gmt'],
			),
			array( 'id' => (int) $row['id'] )
		);
		return true;
	}

	/**
	 * Catch reviews the hook missed (written while the plugin was off, or
	 * through the REST API): one comments query for all open requests of the
	 * last BACKFILL_DAYS days. Throttled to once per 10 minutes.
	 */
	public static function backfill_reviews( $force = false ) {
		global $wpdb;
		if ( ! $force && get_transient( self::BACKFILL_LOCK ) ) {
			return 0;
		}
		set_transient( self::BACKFILL_LOCK, time(), 10 * MINUTE_IN_SECONDS );
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - self::BACKFILL_DAYS * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, email, user_id, product_ids, sent_at FROM {$table} WHERE email_status = 'sent' AND review_comment_id = 0 AND sent_at >= %s ORDER BY sent_at DESC LIMIT 200", $since ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( 0 === count( (array) $rows ) ) {
			return 0;
		}
		$product_ids = array();
		$min_sent    = null;
		foreach ( $rows as $r ) {
			foreach ( explode( ',', (string) $r['product_ids'] ) as $pid ) {
				if ( (int) $pid > 0 ) {
					$product_ids[ (int) $pid ] = true;
				}
			}
			if ( null === $min_sent || $r['sent_at'] < $min_sent ) {
				$min_sent = $r['sent_at'];
			}
		}
		$product_ids = array_keys( $product_ids );
		if ( 0 === count( $product_ids ) ) {
			return 0;
		}
		$ph       = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		$comments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.comment_ID, c.comment_post_ID, LOWER(c.comment_author_email) AS email, c.user_id, c.comment_date_gmt, m.meta_value AS rating FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' WHERE c.comment_post_ID IN ({$ph}) AND c.comment_approved IN ('0','1') AND c.comment_type IN ('review','comment','') AND c.comment_date_gmt >= %s ORDER BY c.comment_date_gmt ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $product_ids, array( (string) $min_sent ) )
			),
			ARRAY_A
		);
		$matched = 0;
		foreach ( $rows as $r ) {
			$pids = array_map( 'intval', explode( ',', (string) $r['product_ids'] ) );
			foreach ( (array) $comments as $cm ) {
				if ( ! in_array( (int) $cm['comment_post_ID'], $pids, true ) || $cm['comment_date_gmt'] < $r['sent_at'] ) {
					continue;
				}
				$same = ( '' !== $r['email'] && (string) $cm['email'] === (string) $r['email'] )
					|| ( (int) $r['user_id'] > 0 && (int) $cm['user_id'] === (int) $r['user_id'] );
				if ( ! $same ) {
					continue;
				}
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$table,
					array(
						'review_comment_id' => (int) $cm['comment_ID'],
						'review_product_id' => (int) $cm['comment_post_ID'],
						'review_rating'     => max( 0, min( 5, (int) $cm['rating'] ) ),
						'reviewed_at'       => (string) $cm['comment_date_gmt'],
					),
					array( 'id' => (int) $r['id'] )
				);
				++$matched;
				break;
			}
		}
		return $matched;
	}

	/* ---------- reporting ---------- */

	public static function stats() {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( "SELECT SUM(email_status = 'sent') AS sent, SUM(review_comment_id > 0) AS reviewed, AVG(NULLIF(review_rating, 0)) AS avg_rating FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$sent     = $row ? (int) $row['sent'] : 0;
		$reviewed = $row ? (int) $row['reviewed'] : 0;
		return array(
			'sent'            => $sent,
			'reviewed'        => $reviewed,
			'rate'            => $sent > 0 ? round( $reviewed / $sent * 100, 1 ) : 0.0,
			'avg_rating'      => $row && null !== $row['avg_rating'] ? round( (float) $row['avg_rating'], 1 ) : 0.0,
			'ratings_enabled' => self::ratings_enabled(),
		);
	}

	/**
	 * Requests for the admin table.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $status   all | sent | reviewed | failed.
	 * @return array{rows:array[],total:int,pages:int}
	 */
	public static function list_rows( $page = 1, $per_page = 50, $status = 'all' ) {
		global $wpdb;
		$table = self::table();
		$where = '1=1';
		if ( 'sent' === $status ) {
			$where = "email_status = 'sent' AND review_comment_id = 0";
		} elseif ( 'reviewed' === $status ) {
			$where = 'review_comment_id > 0';
		} elseif ( 'failed' === $status ) {
			$where = "email_status = 'failed'";
		}
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$pages  = max( 1, (int) ceil( $total / max( 1, $per_page ) ) );
		$page   = max( 1, min( $page, $pages ) );
		$offset = ( $page - 1 ) * $per_page;
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY sent_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$optout = Stotoswp_Mail::optout_list();
		$out    = array();
		foreach ( (array) $rows as $r ) {
			$out[] = self::format_row( $r, $optout );
		}
		return array(
			'rows'  => $out,
			'total' => $total,
			'pages' => $pages,
		);
	}

	/** Row as the JS sees it: plain values, ISO dates, product names resolved. */
	public static function format_row( array $r, $optout = null ) {
		$optout    = null === $optout ? Stotoswp_Mail::optout_list() : $optout;
		$order_id  = isset( $r['order_id'] ) ? (int) $r['order_id'] : 0;
		$order_url = '';
		if ( $order_id > 0 ) {
			$hpos      = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			$order_url = $hpos
				? admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order_id )
				: admin_url( 'post.php?post=' . $order_id . '&action=edit' );
		}
		$products = array();
		foreach ( array_filter( array_map( 'intval', explode( ',', isset( $r['product_ids'] ) ? (string) $r['product_ids'] : '' ) ) ) as $pid ) {
			$p          = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			$products[] = array(
				'id'   => $pid,
				'name' => $p instanceof WC_Product ? $p->get_name() : __( '(deleted)', 'stotos' ),
				'url'  => $p instanceof WC_Product ? esc_url_raw( (string) get_edit_post_link( $pid, 'raw' ) ) : '',
			);
		}
		$review_id = isset( $r['review_comment_id'] ) ? (int) $r['review_comment_id'] : 0;
		$state     = 'failed' === $r['email_status'] ? 'failed' : ( $review_id > 0 ? 'reviewed' : 'sent' );
		return array(
			'id'            => (int) $r['id'],
			'customer_id'   => (int) $r['customer_id'],
			'name'          => (string) $r['name'],
			'email'         => (string) $r['email'],
			'order_id'      => $order_id,
			'order_url'     => $order_url ? esc_url_raw( $order_url ) : '',
			'products'      => $products,
			'source'        => (string) $r['source'],
			'email_status'  => (string) $r['email_status'],
			'error_message' => isset( $r['error_message'] ) ? (string) $r['error_message'] : '',
			'state'         => $state,
			'tokens'        => (int) $r['tokens'],
			'sent_at'       => gmdate( 'c', strtotime( $r['sent_at'] . ' UTC' ) ),
			'review_id'     => $review_id,
			'review_url'    => $review_id > 0 ? esc_url_raw( admin_url( 'comment.php?action=editcomment&c=' . $review_id ) ) : '',
			'review_rating' => isset( $r['review_rating'] ) ? (int) $r['review_rating'] : 0,
			'reviewed_at'   => ! empty( $r['reviewed_at'] ) ? gmdate( 'c', strtotime( $r['reviewed_at'] . ' UTC' ) ) : null,
			'excluded'      => in_array( strtolower( (string) $r['email'] ), $optout, true ),
			'channel'       => isset( $r['channel'] ) && 'stotos' === $r['channel'] ? 'stotos' : 'wp_mail',
			'delivery_status' => isset( $r['delivery_status'] ) ? (string) $r['delivery_status'] : '',
			'reward'        => self::row_reward( $r ),
		);
	}

	/**
	 * A coupon an add-on sent for this row's review, shown in the list.
	 *
	 * @param array $r Stored row.
	 * @return array{code:string}|null
	 */
	private static function row_reward( array $r ) {
		if ( empty( $r['review_comment_id'] ) ) {
			return null;
		}
		/**
		 * @param array|null $reward array( 'code' => 'COUPON' ) or null.
		 * @param array      $r      Stored row.
		 */
		$reward = apply_filters( 'stotoswp_feedback_row_reward', null, $r );
		if ( ! is_array( $reward ) || empty( $reward['code'] ) || ! is_string( $reward['code'] ) ) {
			return null;
		}
		return array( 'code' => mb_substr( sanitize_text_field( $reward['code'] ), 0, 60 ) );
	}

	/**
	 * What the drawer needs for one customer: history, cooldown, and the order
	 * a manual request would be about (or why there is none).
	 *
	 * @param int $customer_id wc_customer_lookup id.
	 */
	public static function customer_state( $customer_id ) {
		global $wpdb;
		$identity = Stotoswp_WC_Data::customer_identity( (int) $customer_id );
		$email    = $identity ? strtolower( (string) $identity['email'] ) : '';
		$table    = self::table();
		$last     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE email_status = 'sent' AND (customer_id = %d OR (email <> '' AND email = %s)) ORDER BY sent_at DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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
			$until_ts = strtotime( $last['sent_at'] . ' UTC' ) + (int) $s['cooldown_days'] * DAY_IN_SECONDS;
			$cooldown = $until_ts > time();
			$until    = gmdate( 'c', $until_ts );
		}
		$excluded = '' !== $email && Stotoswp_Mail::is_opted_out( $email );
		$order    = null;
		$blocked  = null;
		if ( ! self::reviews_enabled() ) {
			$blocked = 'reviews_off';
		} elseif ( '' === $email ) {
			$blocked = 'no_email';
		} elseif ( $excluded ) {
			$blocked = 'optout';
		} elseif ( $cooldown ) {
			$blocked = 'cooldown';
		} elseif ( stotoswp_wc_active() ) {
			$cand = self::latest_order_for_customer( (int) $customer_id );
			if ( is_wp_error( $cand ) ) {
				$blocked = str_replace( 'stotoswp_feedback_', '', $cand->get_error_code() );
			} else {
				$order = array(
					'id'           => $cand['order_id'],
					'number'       => $cand['order_number'],
					'completed_at' => $cand['completed_at'],
					'products'     => array_map(
						function ( $p ) {
							return array( 'id' => $p['id'], 'name' => $p['name'], 'image' => $p['image'] );
						},
						$cand['products']
					),
				);
			}
		}
		return array(
			'email'          => $email,
			'excluded'       => $excluded,
			'sent_count'     => $sent_count,
			'last'           => $last ? self::format_row( $last ) : null,
			'in_cooldown'    => $cooldown,
			'cooldown_until' => $cooldown ? $until : null,
			'order'          => $order,
			'blocked_reason' => $blocked,
		);
	}
}
