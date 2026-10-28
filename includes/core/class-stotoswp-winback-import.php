<?php
/**
 * Import winback coupons that were created in WooCommerce before this plugin
 * (by the Stotos app) into the plugin's own coupon history, so the Winback
 * screen shows the full history and the cooldown respects earlier coupons.
 *
 * A coupon qualifies when its code starts with WINBACK and it has no
 * `_stotoswp_winback` meta yet. Imported rows carry source "auto", status
 * "sent", zero tokens, and the coupon's own dates; redemptions are attached
 * from the order items afterwards.
 *
 * @package StotosWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Winback_Import {

	const PREFIX     = 'winback';
	const RESULT_KEY = 'stotoswp_winback_import_result';
	const FAILED_FILE = 'import/winback-failed.json'; // optional, shipped only in a migration build

	/**
	 * Coupon post ids created outside the plugin, oldest first.
	 *
	 * @param int $limit 0 = all.
	 * @return int[]
	 */
	public static function candidates( $limit = 0 ) {
		global $wpdb;
		$sql = "SELECT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_stotoswp_winback'
			WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish'
			  AND LOWER(p.post_title) LIKE %s AND m.meta_id IS NULL
			ORDER BY p.post_date_gmt ASC";
		$args = array( $wpdb->esc_like( self::PREFIX ) . '%' );
		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d';
			$args[] = (int) $limit;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
	}

	/** @return int Coupons to import plus imported rows still to be marked as not delivered. */
	public static function count() {
		return count( self::candidates() ) + self::pending_failed();
	}

	/**
	 * Codes of coupons whose email the Stotos app never delivered, from the
	 * bundled file (uppercase). Empty when the file is absent.
	 *
	 * @return array{codes:string[], reason:string}
	 */
	public static function failed_list() {
		$path = STOTOSWP_PLUGIN_DIR . self::FAILED_FILE;
		if ( ! is_readable( $path ) ) {
			return array( 'codes' => array(), 'reason' => '' );
		}
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled plugin file.
		if ( ! is_array( $data ) || empty( $data['failed'] ) || ! is_array( $data['failed'] ) ) {
			return array( 'codes' => array(), 'reason' => '' );
		}
		$codes = array();
		foreach ( $data['failed'] as $code ) {
			$code = strtoupper( sanitize_text_field( (string) $code ) );
			if ( '' !== $code ) {
				$codes[ $code ] = true;
			}
		}
		return array(
			'codes'  => array_keys( $codes ),
			'reason' => ! empty( $data['reason'] ) ? sanitize_text_field( (string) $data['reason'] ) : __( 'Not delivered', 'stotos' ),
		);
	}

	/**
	 * Imported rows (tokens 0) that are still "sent" but are on the failed list
	 * and were never redeemed.
	 *
	 * @return int
	 */
	public static function pending_failed() {
		global $wpdb;
		$list = self::failed_list();
		if ( ! $list['codes'] ) {
			return 0;
		}
		$table = Stotoswp_Winback::table();
		$total = 0;
		foreach ( array_chunk( $list['codes'], 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$total       += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE email_status = 'sent' AND tokens = 0 AND order_id = 0 AND UPPER(coupon_code) IN ({$placeholders})", $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		return $total;
	}

	/**
	 * Mark imported rows from the failed list as not delivered. Redeemed rows stay as they are.
	 *
	 * @return int Rows updated.
	 */
	public static function apply_failed() {
		global $wpdb;
		$list = self::failed_list();
		if ( ! $list['codes'] ) {
			return 0;
		}
		$table = Stotoswp_Winback::table();
		$done  = 0;
		foreach ( array_chunk( $list['codes'], 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$done        += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET email_status = 'failed', error_message = %s WHERE email_status = 'sent' AND tokens = 0 AND order_id = 0 AND UPPER(coupon_code) IN ({$placeholders})", array_merge( array( $list['reason'] ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		return $done;
	}

	/**
	 * Import every candidate coupon. Safe to repeat: imported coupons get the
	 * plugin meta and drop out of the candidate list.
	 *
	 * @return array{imported:int, redeemed:int, skipped:int}
	 */
	public static function run() {
		global $wpdb;
		Stotoswp_Winback::maybe_install();
		$table    = Stotoswp_Winback::table();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$now      = gmdate( 'Y-m-d H:i:s' );
		$result   = array(
			'imported' => 0,
			'redeemed' => 0,
			'skipped'  => 0,
			'failed'   => 0,
		);
		$codes    = array();
		$row_ids  = array();

		foreach ( self::candidates() as $post_id ) {
			$coupon = new WC_Coupon( $post_id );
			if ( ! $coupon->get_id() ) {
				++$result['skipped'];
				continue;
			}
			$code   = strtoupper( (string) $coupon->get_code() );
			$emails = (array) $coupon->get_email_restrictions();
			$email  = isset( $emails[0] ) ? strtolower( sanitize_email( (string) $emails[0] ) ) : '';
			$who    = self::identity( $email );
			$post   = get_post( $post_id );
			$issued = $post && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : get_gmt_from_date( $post ? $post->post_date : $now );
			$exp    = $coupon->get_date_expires();
			$type   = (string) $coupon->get_discount_type();
			$amount = (float) $coupon->get_amount();

			$row = array(
				'customer_id'      => $who['customer_id'],
				'user_id'          => $who['user_id'],
				'email'            => $email,
				'name'             => mb_substr( $who['name'], 0, 200 ),
				'coupon_id'        => (int) $post_id,
				'coupon_code'      => $code,
				'discount_percent' => 'percent' === $type ? (int) round( $amount ) : 0,
				'discount_type'    => 'percent' === $type ? 'percent' : 'fixed_cart',
				'discount_amount'  => $amount,
				'min_amount'       => (float) $coupon->get_minimum_amount(),
				'currency'         => $currency,
				'source'           => 'auto',
				'email_status'     => 'sent',
				'error_message'    => '',
				'issued_at'        => $issued,
				'expires_at'       => $exp ? gmdate( 'Y-m-d H:i:s', $exp->getTimestamp() ) : null,
				'tokens'           => 0,
				'created_at'       => $now,
			);
			if ( false === $wpdb->insert( $table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				++$result['skipped'];
				continue;
			}
			$row_id = (int) $wpdb->insert_id;
			update_post_meta( $post_id, '_stotoswp_winback', 1 );
			update_post_meta( $post_id, '_stotoswp_customer_id', $who['customer_id'] );
			update_post_meta( $post_id, '_stotoswp_row_id', $row_id );
			$codes[]   = strtolower( $code );
			$row_ids[] = $row_id;
			++$result['imported'];
		}

		if ( $codes ) {
			foreach ( array_chunk( $codes, 200 ) as $chunk ) {
				Stotoswp_Winback::backfill_codes( $chunk );
			}
			$placeholders       = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );
			$result['redeemed'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE redeemed_at IS NOT NULL AND id IN ({$placeholders})", $row_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		$result['failed'] = self::apply_failed();
		Stotoswp_WC_Data::flush_cache();
		return $result;
	}

	/**
	 * Resolve a customer by email: WooCommerce customer lookup first, then the WP user.
	 *
	 * @param string $email Lowercase email.
	 * @return array{customer_id:int, user_id:int, name:string}
	 */
	private static function identity( $email ) {
		global $wpdb;
		$out = array(
			'customer_id' => 0,
			'user_id'     => 0,
			'name'        => '',
		);
		if ( '' === $email ) {
			return $out;
		}
		$lookup = $wpdb->prefix . 'wc_customer_lookup';
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT customer_id, user_id, first_name, last_name, username FROM {$lookup} WHERE email = %s ORDER BY customer_id ASC LIMIT 1", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( $row ) {
			$out['customer_id'] = (int) $row['customer_id'];
			$out['user_id']     = (int) $row['user_id'];
			$out['name']        = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
			if ( '' === $out['name'] ) {
				$out['name'] = (string) $row['username'];
			}
		}
		if ( 0 === $out['user_id'] ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$out['user_id'] = (int) $user->ID;
				if ( '' === $out['name'] ) {
					$out['name'] = (string) $user->display_name;
				}
			}
		}
		return $out;
	}
}
