<?php
/**
 * Customer Loyalty math: RFM mapping, dynamic thresholds, loyalty scoring, KPIs.
 *
 * Port of the Stotos SaaS retention logic (backend-supa/src/services/retention.ts)
 * so the numbers match the hosted dashboard 1:1 for the same store data.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Health {

	const STATUS_HEALTHY  = 'healthy';
	const STATUS_AT_RISK  = 'at-risk';
	const STATUS_CHURNED  = 'churned';
	const STATUS_PROSPECT = 'prospect';

	/**
	 * Thresholds from the shop's typical purchase interval.
	 * Per repeat buyer: days between first and last order divided by the
	 * number of repeat orders (falls back to recency / repeat orders when the
	 * first order date is unknown). Median of those, clamped to 14–180 days.
	 * At-risk = median × 1.5, churned = × 2.5. Falls back to 60/90 days when
	 * fewer than 5 repeat buyers exist.
	 *
	 * @param array[] $customers     Mapped customers.
	 * @param bool    $ignore_manual True to skip the Settings override (preview of the auto values).
	 * @return array{at_risk:int, churned:int}
	 */
	public static function compute_dynamic_thresholds( $customers, $ignore_manual = false ) {
		// Store owner override (Settings → Customer Loyalty).
		$manual = ! $ignore_manual && class_exists( 'Stotoswp_Settings' ) ? Stotoswp_Settings::manual_thresholds() : null;
		if ( $manual ) {
			return $manual;
		}

		$intervals = array();
		foreach ( $customers as $c ) {
			if ( $c['orders_count'] < 2 || $c['recency'] >= 365 ) {
				continue;
			}
			$repeats = max( $c['orders_count'] - 1, 1 );
			if ( isset( $c['order_span'] ) && null !== $c['order_span'] ) {
				if ( $c['order_span'] < 1 ) {
					continue; // several orders on one day say nothing about the rhythm
				}
				$intervals[] = $c['order_span'] / $repeats;
			} else {
				$intervals[] = $c['recency'] / $repeats;
			}
		}

		if ( count( $intervals ) < 5 ) {
			return array(
				'at_risk' => 60,
				'churned' => 90,
			);
		}

		sort( $intervals );
		$n   = count( $intervals );
		$mid = (int) floor( $n / 2 );
		$median = ( 0 === $n % 2 )
			? ( $intervals[ $mid - 1 ] + $intervals[ $mid ] ) / 2
			: $intervals[ $mid ];

		$avg_interval = max( 14, min( 180, $median ) );

		return array(
			'at_risk' => (int) round( $avg_interval * 1.5 ),
			'churned' => (int) round( $avg_interval * 2.5 ),
		);
	}

	/**
	 * Map one raw analytics customer row.
	 *
	 * @param array $raw        Row from wc-analytics reports/customers.
	 * @param array $thresholds {at_risk, churned} in days.
	 * @return array
	 */
	private static function map_customer( $raw, $thresholds ) {
		$ltv          = (float) ( isset( $raw['total_spend'] ) ? $raw['total_spend'] : 0 );
		$orders_count = (int) ( isset( $raw['orders_count'] ) ? $raw['orders_count'] : 0 );
		$aov          = $orders_count > 0 ? $ltv / $orders_count : 0;

		$last_order = isset( $raw['date_last_order'] ) && $raw['date_last_order'] ? (string) $raw['date_last_order'] : '';
		$recency    = 0;
		$last_ts    = false;
		if ( '' !== $last_order ) {
			$last_ts = strtotime( $last_order );
			if ( false !== $last_ts ) {
				$recency = (int) floor( ( time() - $last_ts ) / DAY_IN_SECONDS );
			}
		}
		// Days between the first and the last order; null when unknown.
		$first_order = isset( $raw['date_first_order'] ) && $raw['date_first_order'] ? (string) $raw['date_first_order'] : '';
		$order_span  = null;
		if ( '' !== $first_order && false !== $last_ts ) {
			$first_ts = strtotime( $first_order );
			if ( false !== $first_ts ) {
				$order_span = max( 0, (int) floor( ( $last_ts - $first_ts ) / DAY_IN_SECONDS ) );
			}
		}

		if ( 0 === $orders_count ) {
			$status = self::STATUS_PROSPECT;
		} elseif ( $recency > $thresholds['churned'] ) {
			$status = self::STATUS_CHURNED;
		} elseif ( $recency >= $thresholds['at_risk'] ) {
			$status = self::STATUS_AT_RISK;
		} else {
			$status = self::STATUS_HEALTHY;
		}

		$name = '';
		if ( ! empty( $raw['name'] ) && is_string( $raw['name'] ) ) {
			$name = trim( $raw['name'] );
		}
		if ( '' === $name && ! empty( $raw['username'] ) ) {
			$name = (string) $raw['username'];
		}
		if ( '' === $name ) {
			$name = __( 'Unknown', 'stotos' );
		}

		return array(
			'id'               => (string) ( isset( $raw['id'] ) ? $raw['id'] : '' ),
			'name'             => $name,
			'email'            => (string) ( isset( $raw['email'] ) ? $raw['email'] : '' ),
			'ltv'              => $ltv,
			'orders_count'     => $orders_count,
			'avg_order_value'  => $aov,
			'last_order_date'  => $last_order,
			'last_order_id'    => (int) ( isset( $raw['last_order_id'] ) ? $raw['last_order_id'] : 0 ),
			'registered_date'  => (string) ( isset( $raw['date_registered'] ) ? $raw['date_registered'] : '' ),
			'status'           => $status,
			'recency'          => $recency,
			'order_span'       => $order_span,
		);
	}

	/**
	 * Two-pass mapping: first pass with default thresholds estimates the
	 * shop's purchase cadence, second pass applies the dynamic thresholds.
	 *
	 * @param array[] $raw_customers Raw analytics rows (deduplicated).
	 * @return array{customers: array[], thresholds: array}
	 */
	public static function map_customers( $raw_customers ) {
		$defaults   = array(
			'at_risk' => 60,
			'churned' => 90,
		);
		$first_pass = array();
		foreach ( $raw_customers as $raw ) {
			$first_pass[] = self::map_customer( (array) $raw, $defaults );
		}
		$thresholds = self::compute_dynamic_thresholds( $first_pass );
		// What the automatic mode would pick, so Settings can preview it even in manual mode.
		$auto = self::compute_dynamic_thresholds( $first_pass, true );

		$customers = array();
		foreach ( $raw_customers as $raw ) {
			$customers[] = self::map_customer( (array) $raw, $thresholds );
		}

		return array(
			'customers'       => $customers,
			'thresholds'      => $thresholds,
			'thresholds_auto' => $auto,
		);
	}

	/**
	 * RFM health score, max 100:
	 *   Recency:   40 / 25 / 10 / 0 pts  (<30 / 30–60 / 60–90 / >90 days)
	 *   Frequency: up to 30 pts, log2 scale
	 *   Monetary:  up to 30 pts, relative to shop average LTV
	 * Prospects (0 orders) score 0 — there is nothing to score yet.
	 *
	 * @param array[] $customers Mapped customers (passed by reference semantics via return).
	 * @return array[] Customers with health_score added.
	 */
	public static function compute_health_scores( $customers ) {
		$buyers = array_filter(
			$customers,
			function ( $c ) {
				return $c['orders_count'] > 0;
			}
		);
		$n       = count( $buyers );
		$avg_ltv = 0;
		if ( $n > 0 ) {
			$sum = 0;
			foreach ( $buyers as $c ) {
				$sum += $c['ltv'];
			}
			$avg_ltv = $sum / $n;
		}

		$out = array();
		foreach ( $customers as $c ) {
			if ( 0 === $c['orders_count'] ) {
				$c['health_score'] = 0;
				$out[]             = $c;
				continue;
			}

			$recency_score = 40;
			if ( $c['recency'] > 90 ) {
				$recency_score = 0;
			} elseif ( $c['recency'] > 60 ) {
				$recency_score = 10;
			} elseif ( $c['recency'] > 30 ) {
				$recency_score = 25;
			}

			$frequency_score = min( log( $c['orders_count'] + 1, 2 ) * 8, 30 );
			$monetary_score  = min( ( $c['ltv'] / ( $avg_ltv > 0 ? $avg_ltv : 1 ) ) * 15, 30 );

			$c['health_score'] = (int) round( $recency_score + $frequency_score + $monetary_score );
			$out[]             = $c;
		}

		return $out;
	}

	/**
	 * KPIs for a period. Order KPIs come from the orders stats totals;
	 * customer KPIs from customers whose last order falls inside the period.
	 *
	 * @param array[]     $customers Mapped customers.
	 * @param array       $totals    wc-analytics orders/stats totals.
	 * @param string|null $after     ISO datetime or null.
	 * @param string|null $before    ISO datetime or null.
	 * @return array
	 */
	public static function compute_kpis( $customers, $totals, $after = null, $before = null ) {
		$kpi_customers = $customers;
		if ( $after && $before ) {
			$after_ts  = strtotime( $after );
			$before_ts = strtotime( $before );
			$kpi_customers = array_values(
				array_filter(
					$customers,
					function ( $c ) use ( $after_ts, $before_ts ) {
						if ( '' === $c['last_order_date'] ) {
							return false;
						}
						$ts = strtotime( $c['last_order_date'] );
						return false !== $ts && $ts >= $after_ts && $ts <= $before_ts;
					}
				)
			);
		}

		$total_orders  = (int) ( isset( $totals['orders_count'] ) ? $totals['orders_count'] : 0 );
		$total_revenue = (float) ( isset( $totals['net_revenue'] ) ? $totals['net_revenue'] : 0 );
		$aov           = $total_orders > 0 ? $total_revenue / $total_orders : 0;

		$total_customers = count( $kpi_customers );
		$ltv_sum         = 0;
		$repeat          = 0;
		foreach ( $kpi_customers as $c ) {
			$ltv_sum += $c['ltv'];
			if ( $c['orders_count'] > 1 ) {
				++$repeat;
			}
		}
		$avg_ltv     = $total_customers > 0 ? $ltv_sum / $total_customers : 0;
		$repeat_rate = $total_customers > 0 ? ( $repeat / $total_customers ) * 100 : 0;

		return array(
			'total_customers' => $total_customers,
			'orders_count'    => $total_orders,
			'total_revenue'   => $total_revenue,
			'aov'             => $aov,
			'repeat_rate'     => $repeat_rate,
			'avg_ltv'         => $avg_ltv,
		);
	}

	/**
	 * Full dashboard payload from raw inputs.
	 *
	 * @param array[]     $raw_customers Raw analytics customer rows.
	 * @param array       $totals        Current-period orders stats totals.
	 * @param array|null  $prev_totals   Previous-period totals, or null.
	 * @param string|null $after         Current period start (ISO).
	 * @param string|null $before        Current period end (ISO).
	 * @param string|null $prev_after    Previous period start (ISO).
	 * @param string|null $prev_before   Previous period end (ISO).
	 * @return array
	 */
	public static function build_payload( $raw_customers, $totals, $prev_totals, $after, $before, $prev_after, $prev_before ) {
		// Deduplicate by customer id.
		$seen   = array();
		$unique = array();
		foreach ( $raw_customers as $raw ) {
			$raw = (array) $raw;
			$id  = isset( $raw['id'] ) ? (string) $raw['id'] : '';
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$unique[]    = $raw;
		}

		$mapped     = self::map_customers( $unique );
		$customers  = $mapped['customers'];
		$thresholds = $mapped['thresholds'];
		$auto       = $mapped['thresholds_auto'];

		// Status distribution across ALL customers — prospects included
		// (the hosted dashboard filtered ltv>0 first, which zeroed prospects).
		$status_counts = array(
			'healthy'  => 0,
			'at_risk'  => 0,
			'churned'  => 0,
			'prospect' => 0,
		);
		foreach ( $customers as $c ) {
			$key = str_replace( '-', '_', $c['status'] );
			if ( isset( $status_counts[ $key ] ) ) {
				++$status_counts[ $key ];
			}
		}

		$kpis          = self::compute_kpis( $customers, $totals, $after, $before );
		$kpis_previous = null;
		if ( null !== $prev_totals ) {
			$kpis_previous = self::compute_kpis( $customers, $prev_totals, $prev_after, $prev_before );
		}

		$health = self::compute_health_scores( $customers );
		usort(
			$health,
			function ( $a, $b ) {
				if ( $a['ltv'] === $b['ltv'] ) {
					return 0;
				}
				return ( $a['ltv'] < $b['ltv'] ) ? 1 : -1;
			}
		);

		return array(
			'kpis'            => $kpis,
			'kpis_previous'   => $kpis_previous,
			'customer_status' => $status_counts,
			'customer_health' => $health,
			'thresholds'      => $thresholds,
			'thresholds_auto' => $auto,
		);
	}
}
