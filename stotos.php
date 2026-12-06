<?php
/**
 * Plugin Name: Stotos - Customer Loyalty Hub for WooCommerce
 * Plugin URI: https://stotos.com
 * Description: See who keeps buying, who is slipping away, and bring them back. Customer loyalty for WooCommerce, right in wp-admin.
 * Version: 1.2.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: DoubleCoded
 * Author URI: https://doublecoded.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: stotos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'STOTOSWP_VERSION', '1.2.2' );
define( 'STOTOSWP_PRO_URL', 'https://stotos.com/pro/' );
define( 'STOTOSWP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'STOTOSWP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/*
 * ┌──────────────────────────────────────────────────────────────────────────┐
 * │ TEST MODE SWITCH. Empty string = live. An address = test mode:           │
 * │ every winback and review-request email goes to that address instead of  │
 * │ the customer, coupons get the TEST- prefix and every Stotos screen shows │
 * │ a yellow banner. SET TO '' BEFORE ANY RELEASE OR HANDOVER.               │
 * └──────────────────────────────────────────────────────────────────────────┘
 */
if ( ! defined( 'STOTOSWP_TEST_MAIL' ) ) {
	define( 'STOTOSWP_TEST_MAIL', '' );
}

/**
 * The test-mode redirect address, or '' when the plugin runs live.
 * wp-config.php may define STOTOSWP_TEST_MAIL first; it then wins over the switch above.
 */
function stotoswp_test_mail() {
	$mail = sanitize_email( (string) STOTOSWP_TEST_MAIL );
	return is_email( $mail ) ? $mail : '';
}

require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-health.php';
require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-wc-data.php';
require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-mail.php';
require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-winback.php';
require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-winback-import.php';
require STOTOSWP_PLUGIN_DIR . 'includes/core/class-stotoswp-feedback.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-dashboard.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-admin.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-settings.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-rest.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-winback-screen.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-feedback-screen.php';
require STOTOSWP_PLUGIN_DIR . 'includes/admin/class-stotoswp-docs-screen.php';

register_activation_hook(
	__FILE__,
	function () {
		// No network calls: the plugin never contacts an outside service.
		set_transient( 'stotoswp_activation_redirect', 1, 30 );
		Stotoswp_Winback::install();
		Stotoswp_Feedback::install();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		Stotoswp_WC_Data::flush_cache();
		wp_clear_scheduled_hook( 'stotoswp_heartbeat' ); // left by versions before 1.0.1
		Stotoswp_Winback::unschedule();
		Stotoswp_Feedback::unschedule();
	}
);

/** After activation, land the user on the dashboard once. */
add_action(
	'admin_init',
	function () {
		if ( ! get_transient( 'stotoswp_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'stotoswp_activation_redirect' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only, on the post-activation redirect.
		if ( isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Stotoswp_Dashboard::SLUG ) );
		exit;
	}
);

/** WooCommerce is required for any data; show a notice instead of fataling. */
function stotoswp_wc_active() {
	return class_exists( 'WooCommerce' );
}

add_action(
	'admin_notices',
	function () {
		if ( stotoswp_wc_active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return; // Stotos screens show their own card instead
		}
		echo '<div class="notice notice-warning"><p>';
		esc_html_e( 'Stotos needs WooCommerce to analyze your customers. Please install and activate WooCommerce.', 'stotos' );
		echo '</p></div>';
	}
);

add_action(
	'plugins_loaded',
	function () {
		new Stotoswp_Dashboard();
		new Stotoswp_Admin();
		new Stotoswp_Settings();
		new Stotoswp_Rest();
		new Stotoswp_Winback();
		new Stotoswp_Winback_Screen();
		new Stotoswp_Feedback();
		new Stotoswp_Feedback_Screen();
		new Stotoswp_Docs_Screen();
		// Upgrades from 1.1.x: the table versions moved on, so their nightly actions are dropped once.
		add_action(
			'init',
			function () {
				if ( is_admin() ) {
					Stotoswp_Winback::maybe_install();
					Stotoswp_Feedback::maybe_install();
				}
			},
			20
		);
		/**
		 * Fires when Stotos is loaded. Add-ons such as Stotos Pro hook in here.
		 *
		 * @param string $version Plugin version.
		 */
		do_action( 'stotoswp_loaded', STOTOSWP_VERSION );
	}
);
