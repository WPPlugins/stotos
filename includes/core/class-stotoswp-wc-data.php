<?php
/**
 * WooCommerce data access for the Customer Loyalty dashboard.
 *
 * Primary source: the wc-analytics REST reports, called in-process via
 * rest_do_request() (no HTTP, no credentials — same numbers as WC Analytics).
 * Fallback: direct lookup-table queries when analytics is unavailable.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_WC_Data {

	const CACHE_PREFIX = 'stotoswp_dash_';

	// One date style everywhere in the plugin (admin screens and customer emails): 22.10.2026, 07:00.
	const DATE_FORMAT     = 'd.m.Y';
	const DATETIME_FORMAT = 'd.m.Y, H:i';
	const CACHE_TTL    = 6 * HOUR_IN_SECONDS;

	/** Period keys accepted by the dashboard (trailing windows and calendar periods). */
	const PERIODS = array( '1d', '7d', '30d', '90d', '1y', 'this_month', 'last_month', 'this_year' );

	/**
	 * Human labels for the period keys, in the admin language.
	 *
	 * @return array<string,string>
	 */
	public static function period_labels() {
		return array(
			'1d'         => __( 'Last 24 hours', 'stotos' ),
			'7d'         => __( 'Last 7 days', 'stotos' ),
			'30d'        => __( 'Last 30 days', 'stotos' ),
			'90d'        => __( 'Last 90 days', 'stotos' ),
			'1y'         => __( 'Last 12 months', 'stotos' ),
			'this_month' => __( 'This month', 'stotos' ),
			'last_month' => __( 'Last month', 'stotos' ),
			'this_year'  => __( 'This year', 'stotos' ),
		);
	}

	/**
	 * Normalise a period from a request: accepts the keys above and the legacy
	 * day counts (7/30/90/365); anything else becomes 30d.
	 *
	 * @param mixed $period Raw value.
	 * @return string
	 */
	public static function normalize_period( $period ) {
		$period = is_scalar( $period ) ? (string) $period : '';
		$legacy = array( '7' => '7d', '30' => '30d', '90' => '90d', '365' => '1y' );
		if ( isset( $legacy[ $period ] ) ) {
			$period = $legacy[ $period ];
		}
		return in_array( $period, self::PERIODS, true ) ? $period : '30d';
	}

	/**
	 * UTC timestamps for a period and its comparison period.
	 * Trailing windows compare with the window right before. Calendar periods
	 * use the site timezone; month/year-to-date compare with the same number
	 * of elapsed seconds at the start of the previous month/year.
	 *
	 * @param string   $period Normalised period key.
	 * @param int|null $now    Unix time, defaults to now.
	 * @return array{after:int,before:int,prev_after:int,prev_before:int,days:int}
	 */
	public static function period_range( $period, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$lens = array( '1d' => 1, '7d' => 7, '30d' => 30, '90d' => 90, '1y' => 365 );

		$tz    = wp_timezone();
		$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );

		// Rolling presets count calendar days in the site's timezone, today included:
		// 30D = from the start of the day 29 days ago to now. The previous period is
		// the same number of days ending the day before. Same as the Stotos app.
		if ( isset( $lens[ $period ] ) ) {
			$days  = $lens[ $period ];
			$start = $local->setTime( 0, 0, 0 )->modify( '-' . ( $days - 1 ) . ' days' );
			$after = $start->getTimestamp();
			return array(
				'after'       => $after,
				'before'      => $now,
				'prev_after'  => $start->modify( '-' . $days . ' days' )->getTimestamp(),
				'prev_before' => $after - 1,
				'days'        => $days,
			);
		}

		if ( 'last_month' === $period ) {
			$start = $local->modify( 'first day of last month' )->setTime( 0, 0, 0 );
			$end   = $local->modify( 'first day of this month' )->setTime( 0, 0, 0 );
			$prev  = $start->modify( 'first day of last month' )->setTime( 0, 0, 0 );
			return array(
				'after'       => $start->getTimestamp(),
				'before'      => $end->getTimestamp() - 1,
				'prev_after'  => $prev->getTimestamp(),
				'prev_before' => $start->getTimestamp() - 1,
				'days'        => max( 1, (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / DAY_IN_SECONDS ) ),
			);
		}

		// this_month / this_year: start of the period to now.
		if ( 'this_year' === $period ) {
			$start = $local->setDate( (int) $local->format( 'Y' ), 1, 1 )->setTime( 0, 0, 0 );
			$prev  = $start->modify( '-1 year' );
		} else {
			$start = $local->modify( 'first day of this month' )->setTime( 0, 0, 0 );
			$prev  = $start->modify( 'first day of last month' )->setTime( 0, 0, 0 );
		}
		$after   = $start->getTimestamp();
		$elapsed = max( 1, $now - $after );
		return array(
			'after'       => $after,
			'before'      => $now,
			'prev_after'  => $prev->getTimestamp(),
			'prev_before' => min( $prev->getTimestamp() + $elapsed, $after - 1 ),
			'days'        => max( 1, (int) ceil( $elapsed / DAY_IN_SECONDS ) ),
		);
	}

	/** Hard cap on analytics pages (100 rows each). Filterable. */
	const MAX_PAGES = 50;

	/**
	 * Dashboard payload for a period (see PERIODS), cached in a transient.
	 *
	 * @param string $period  Period key; legacy day counts are accepted.
	 * @param bool   $force   Skip and refresh the cache.
	 * @param bool   $persist Store the result in the transient. Background jobs
	 *                        pass false so a user-less computation never
	 *                        replaces what the admin sees.
	 * @return array|WP_Error
	 */
	public static function get_dashboard( $period, $force = false, $persist = true ) {
		$period = self::normalize_period( $period );
		$key    = self::CACHE_PREFIX . $period;

		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['version'] ) && STOTOSWP_VERSION === $cached['version'] ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$now         = time();
		$range       = self::period_range( $period, $now );
		$before      = gmdate( 'Y-m-d\TH:i:s', $range['before'] );
		$after       = gmdate( 'Y-m-d\TH:i:s', $range['after'] );
		$prev_before = gmdate( 'Y-m-d\TH:i:s', $range['prev_before'] );
		$prev_after  = gmdate( 'Y-m-d\TH:i:s', $range['prev_after'] );

		$customers = self::fetch_customers();
		if ( is_wp_error( $customers ) ) {
			return $customers;
		}
		$customers = self::attach_last_order_ids( $customers );

		$totals = self::fetch_orders_totals( $after, $before );
		if ( is_wp_error( $totals ) ) {
			return $totals;
		}
		$prev_totals = self::fetch_orders_totals( $prev_after, $prev_before );
		if ( is_wp_error( $prev_totals ) ) {
			$prev_totals = null; // previous period is a nice-to-have, not fatal.
		}

		$payload = Stotoswp_Health::build_payload(
			$customers,
			$totals,
			$prev_totals,
			$after,
			$before,
			$prev_after,
			$prev_before
		);

		$payload['period']       = $period;
		$payload['days']         = $range['days'];
		$payload['currency']     = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$payload['generated_at'] = gmdate( 'c', $now );
		$payload['version']      = STOTOSWP_VERSION;
		$payload['cached']       = false;

		if ( $persist ) {
			set_transient( $key, $payload, self::CACHE_TTL );
		}

		return $payload;
	}

	/** Delete all cached dashboard payloads. */
	public static function flush_cache() {
		foreach ( self::PERIODS as $period ) {
			delete_transient( self::CACHE_PREFIX . $period );
		}
	}

	/**
	 * All customers from the analytics customers report, paginated.
	 *
	 * @return array[]|WP_Error
	 */
	private static function fetch_customers() {
		$max_pages = (int) apply_filters( 'stotoswp_max_customer_pages', self::MAX_PAGES );
		$all       = array();
		$page      = 1;

		// Background jobs have no user, so the REST report would answer 401.
		// The report's own query class reads the same datastore without a
		// permission check and returns the same rows.
		if ( ! current_user_can( 'view_woocommerce_reports' ) && class_exists( '\Automattic\WooCommerce\Admin\API\Reports\Customers\Query' ) ) {
			return self::fetch_customers_query( $max_pages );
		}

		do {
			$request = new WP_REST_Request( 'GET', '/wc-analytics/reports/customers' );
			$request->set_query_params(
				array(
					'per_page' => 100,
					'page'     => $page,
					'orderby'  => 'date_last_active',
					'order'    => 'desc',
				)
			);
			$response = rest_do_request( $request );

			if ( $response->is_error() ) {
				if ( 1 === $page ) {
					return self::fetch_customers_fallback();
				}
				break; // keep what we have instead of failing the whole load.
			}

			$rows = $response->get_data();
			if ( ! is_array( $rows ) || 0 === count( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$all[] = (array) $row;
			}

			$headers     = $response->get_headers();
			$total_pages = isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : $page;
			++$page;
		} while ( $page <= $total_pages && $page <= $max_pages );

		return $all;
	}

	/**
	 * Customers via the analytics report query class (no REST, no user).
	 *
	 * @param int $max_pages Page cap.
	 * @return array[]|WP_Error
	 */
	private static function fetch_customers_query( $max_pages ) {
		$all  = array();
		$page = 1;
		do {
			try {
				$query  = new \Automattic\WooCommerce\Admin\API\Reports\Customers\Query(
					array(
						'per_page'     => 100,
						'page'         => $page,
						'orderby'      => 'date_last_active',
						'order'        => 'desc',
						// The datastore defaults these to "last week"; REST leaves them empty.
						'order_after'  => null,
						'order_before' => null,
					)
				);
				$result = $query->get_data();
			} catch ( Exception $e ) {
				$result = null;
			}
			if ( is_wp_error( $result ) || ! is_object( $result ) || empty( $result->data ) || ! is_array( $result->data ) ) {
				if ( 1 === $page ) {
					return self::fetch_customers_fallback();
				}
				break;
			}
			foreach ( $result->data as $row ) {
				$all[] = (array) $row;
			}
			$total_pages = isset( $result->pages ) ? (int) $result->pages : $page;
			++$page;
		} while ( $page <= $total_pages && $page <= $max_pages );
		return $all;
	}

	/**
	 * Resolve a wc_customer_lookup id to the WP user id and billing email.
	 * Customers in the dashboard are keyed by this lookup id, not by user id,
	 * and guests have no user at all.
	 *
	 * @param int $customer_id wc_customer_lookup.customer_id.
	 * @return array{user_id:int,email:string}|null
	 */
	public static function customer_identity( $customer_id ) {
		global $wpdb;
		if ( $customer_id <= 0 ) {
			return null;
		}
		$lookup = $wpdb->prefix . 'wc_customer_lookup';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; value prepared; one tiny lookup per drawer open.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT user_id, email FROM {$lookup} WHERE customer_id = %d", $customer_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		return array(
			'user_id' => (int) $row['user_id'],
			'email'   => sanitize_email( (string) $row['email'] ),
		);
	}

	/**
	 * Add `last_order_id` (the customer's most recent order, for the admin
	 * link in the customer drawer) and `date_first_order` (for the purchase
	 * rhythm behind the automatic thresholds) to each raw customer row.
	 *
	 * One query over wc_order_stats, honouring the statuses WC Analytics
	 * excludes from reports. Missing data degrades to 0 / '' — the UI then
	 * shows the date without a link and the thresholds fall back to recency.
	 *
	 * @param array[] $customers Raw customer rows (each has `id`).
	 * @return array[]
	 */
	private static function attach_last_order_ids( $customers ) {
		global $wpdb;

		$stats    = $wpdb->prefix . 'wc_order_stats';
		$excluded = get_option( 'woocommerce_excluded_report_order_statuses', array( 'pending', 'failed', 'cancelled' ) );
		$excluded = array_merge( array( 'auto-draft', 'trash', 'checkout-draft' ), is_array( $excluded ) ? $excluded : array() );
		$excluded = array_values(
			array_unique(
				array_map(
					function ( $s ) {
						$s = sanitize_key( (string) $s );
						return 0 === strpos( $s, 'wc-' ) ? $s : 'wc-' . $s;
					},
					$excluded
				)
			)
		);
		$placeholders = implode( ',', array_fill( 0, count( $excluded ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values prepared; result cached upstream in the dashboard transient.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT os.customer_id, MAX(os.order_id) AS order_id, lo.first_date
				 FROM {$stats} os
				 INNER JOIN (
				     SELECT customer_id, MAX(date_created) AS last_date, MIN(date_created) AS first_date
				     FROM {$stats}
				     WHERE parent_id = 0 AND customer_id IS NOT NULL AND status NOT IN ($placeholders)
				     GROUP BY customer_id
				 ) lo ON lo.customer_id = os.customer_id AND lo.last_date = os.date_created
				 WHERE os.parent_id = 0 AND os.status NOT IN ($placeholders)
				 GROUP BY os.customer_id, lo.first_date",
				array_merge( $excluded, $excluded )
			),
			ARRAY_A
		);

		$map   = array();
		$first = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (string) $row['customer_id'] ]   = (int) $row['order_id'];
				$first[ (string) $row['customer_id'] ] = isset( $row['first_date'] ) ? (string) $row['first_date'] : '';
			}
		}

		foreach ( $customers as &$row ) {
			$row = (array) $row;
			$id  = isset( $row['id'] ) ? (string) $row['id'] : '';
			$row['last_order_id']    = isset( $map[ $id ] ) ? $map[ $id ] : 0;
			$row['date_first_order'] = isset( $first[ $id ] ) ? $first[ $id ] : '';
		}
		unset( $row );

		return $customers;
	}

	/**
	 * Orders stats totals for a period.
	 *
	 * @param string $after  ISO datetime.
	 * @param string $before ISO datetime.
	 * @return array|WP_Error {orders_count, net_revenue}
	 */
	private static function fetch_orders_totals( $after, $before ) {
		$request = new WP_REST_Request( 'GET', '/wc-analytics/reports/orders/stats' );
		$request->set_query_params(
			array(
				'after'    => $after,
				'before'   => $before,
				'interval' => 'year', // totals only; keep intervals tiny.
				'per_page' => 1,
			)
		);
		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return self::fetch_orders_totals_fallback( $after, $before );
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['totals'] ) ) {
			return self::fetch_orders_totals_fallback( $after, $before );
		}

		return (array) $data['totals'];
	}

	// ─── Fallbacks: direct lookup tables (analytics REST unavailable) ─────────

	/**
	 * Customers aggregated from wc_customer_lookup + wc_order_stats.
	 *
	 * @return array[]|WP_Error
	 */
	private static function fetch_customers_fallback() {
		global $wpdb;

		$lookup = $wpdb->prefix . 'wc_customer_lookup';
		$stats  = $wpdb->prefix . 'wc_order_stats';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- analytics REST is unavailable; result is cached in a transient upstream.
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup ) );
		if ( ! $table_exists ) {
			return new WP_Error(
				'stotoswp_no_data',
				__( 'WooCommerce analytics data is not available on this site.', 'stotos' )
			);
		}

		$statuses     = array( 'wc-completed', 'wc-processing', 'wc-on-hold' );
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are built from $wpdb->prefix; values go through prepare(); cached upstream.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cl.customer_id AS id,
				        TRIM(CONCAT(COALESCE(cl.first_name,''),' ',COALESCE(cl.last_name,''))) AS name,
				        cl.username, cl.email, cl.date_registered,
				        COUNT(os.order_id) AS orders_count,
				        COALESCE(SUM(os.net_total),0) AS total_spend,
				        MAX(os.date_created) AS date_last_order
				 FROM {$lookup} cl
				 LEFT JOIN {$stats} os
				   ON os.customer_id = cl.customer_id
				  AND os.parent_id = 0
				  AND os.status IN ($placeholders)
				 GROUP BY cl.customer_id",
				$statuses
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Orders totals aggregated from wc_order_stats.
	 *
	 * @param string $after  ISO datetime.
	 * @param string $before ISO datetime.
	 * @return array|WP_Error
	 */
	private static function fetch_orders_totals_fallback( $after, $before ) {
		global $wpdb;

		$stats        = $wpdb->prefix . 'wc_order_stats';
		$statuses     = array( 'wc-completed', 'wc-processing', 'wc-on-hold' );
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = array_merge( $statuses, array( str_replace( 'T', ' ', $after ), str_replace( 'T', ' ', $before ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values prepared; cached upstream.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS orders_count, COALESCE(SUM(net_total),0) AS net_revenue
				 FROM {$stats}
				 WHERE parent_id = 0 AND status IN ($placeholders)
				   AND date_created >= %s AND date_created <= %s",
				$args
			),
			ARRAY_A
		);

		if ( null === $row ) {
			return new WP_Error(
				'stotoswp_no_data',
				__( 'WooCommerce order data is not available on this site.', 'stotos' )
			);
		}

		return array(
			'orders_count' => (int) $row['orders_count'],
			'net_revenue'  => (float) $row['net_revenue'],
		);
	}
}
