<?php
/**
 * Uninstall: remove everything the plugin stored, unconditionally.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options, including those left by earlier versions (key, AI Insights, nightly runs).
delete_option( 'stotoswp_license_key' );
delete_option( 'stotoswp_license' );
delete_option( 'stotoswp_bound_url' );
delete_option( 'stotoswp_ai_insights' ); // legacy (AI Insights, removed in 0.10.0)
delete_option( 'stotoswp_ai_history' );
delete_option( 'stotoswp_settings' );
delete_option( 'stotoswp_winback' );
delete_option( 'stotoswp_winback_optout' );
delete_option( 'stotoswp_winback_db_version' );
delete_option( 'stotoswp_winback_last_run' );
delete_option( 'stotoswp_winback_secret' );
delete_option( 'stotoswp_feedback' );
delete_option( 'stotoswp_feedback_db_version' );
delete_option( 'stotoswp_feedback_last_run' );
delete_option( 'stotoswp_mail_cursor' );
delete_transient( 'stotoswp_mail_sync' );

// Transients (dashboard cache keyed by period, see Stotoswp_WC_Data::PERIODS).
foreach ( array( '1d', '7d', '30d', '90d', '1y', 'this_month', 'last_month', 'this_year' ) as $stotoswp_period ) {
	delete_transient( 'stotoswp_dash_' . $stotoswp_period );
}
delete_transient( 'stotoswp_activation_redirect' );
delete_transient( 'stotoswp_checkout_confirmed' );
delete_transient( 'stotoswp_last_error' );
delete_transient( 'stotoswp_winback_lock' );
delete_transient( 'stotoswp_winback_backfill' );
delete_transient( 'stotoswp_feedback_lock' );
delete_transient( 'stotoswp_feedback_backfill' );

// Crons (daily license heartbeat, scheduled only while connected).
wp_clear_scheduled_hook( 'stotoswp_heartbeat' );

// Winback: our coupon table and the tags on coupons. The coupons themselves
// stay: they belong to the store, real orders reference them, and they
// expire on their own.
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}stotoswp_winback_coupons" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
delete_post_meta_by_key( '_stotoswp_winback' );
delete_post_meta_by_key( '_stotoswp_customer_id' );
delete_post_meta_by_key( '_stotoswp_row_id' );
// Review requests: the log table only; the reviews themselves stay with the store.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}stotoswp_feedback_requests" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
foreach ( array( 'stotoswp_winback_run', 'stotoswp_feedback_run' ) as $stotoswp_hook ) {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $stotoswp_hook, array(), 'stotos-wp' ); // Stotoswp_Mail::GROUP
	} else {
		$stotoswp_as_table = $wpdb->prefix . 'actionscheduler_actions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $stotoswp_as_table ) ) === $stotoswp_as_table ) {
			$wpdb->delete( $stotoswp_as_table, array( 'hook' => $stotoswp_hook ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
	}
}
