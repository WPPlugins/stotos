<?php
/**
 * Admin screens: Dashboard (overview) and Customer Loyalty.
 *
 * Both are assembled from the same server-rendered components (header,
 * KPIs, loyalty card, winback and review widgets, drawer) and driven by the
 * single assets/js/dashboard.js, which renders whatever components are present.
 * Data comes from the same-origin REST endpoint.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Dashboard {

	const SLUG          = 'stotos';
	const SLUG_HEALTH   = 'stotos-health';

	/** Rows shown by the compact Customer Loyalty card on the Dashboard. */
	const COMPACT_ROWS = 5;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Panda silhouette for the admin menu. WP recolors every fill to the current
	 * admin scheme, so the icon is a single-colour outline: ears, eye patches, nose.
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" fill-rule="evenodd" d="M2.5 11.3a7.5 7.5 0 1 0 15 0a7.5 7.5 0 1 0-15 0Zm1.3 0a6.2 6.2 0 1 0 12.4 0a6.2 6.2 0 1 0-12.4 0Z"/><circle fill="#a7aaad" cx="4.2" cy="4.8" r="2.6"/><circle fill="#a7aaad" cx="15.8" cy="4.8" r="2.6"/><ellipse fill="#a7aaad" cx="7.5" cy="10.8" rx="1.8" ry="2.3" transform="rotate(-25 7.5 10.8)"/><ellipse fill="#a7aaad" cx="12.5" cy="10.8" rx="1.8" ry="2.3" transform="rotate(25 12.5 10.8)"/><ellipse fill="#a7aaad" cx="10" cy="14.6" rx="1.3" ry="0.9"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	public function register_menu() {
		add_menu_page(
			__( 'Stotos', 'stotos' ),
			__( 'Stotos', 'stotos' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			self::menu_icon(),
			56
		);
		add_submenu_page(
			self::SLUG,
			__( 'Dashboard', 'stotos' ),
			__( 'Dashboard', 'stotos' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
		add_submenu_page(
			self::SLUG,
			__( 'Customer Loyalty', 'stotos' ),
			__( 'Customer Loyalty', 'stotos' ),
			'manage_options',
			self::SLUG_HEALTH,
			array( $this, 'render_health' )
		);
	}

	/** @return string Admin URL of one of our screens. */
	public static function url( $slug = self::SLUG ) {
		return admin_url( 'admin.php?page=' . $slug );
	}

	/**
	 * Enqueue assets only on our screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'stotoswp-admin',
			STOTOSWP_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			STOTOSWP_VERSION
		);
		wp_enqueue_script(
			'stotoswp-dashboard',
			STOTOSWP_PLUGIN_URL . 'assets/js/dashboard.js',
			array(),
			STOTOSWP_VERSION,
			true
		);

		$currency        = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$currency_symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol( $currency ) : '€';
		// Money is rendered the way the store itself shows it (WooCommerce → General → Currency options),
		// not via the browser locale — otherwise a UK browser prints "US$25.92" for a USD store.
		$money = array(
			'symbol'   => html_entity_decode( $currency_symbol, ENT_QUOTES, 'UTF-8' ),
			'position' => get_option( 'woocommerce_currency_pos', 'left' ),
			'decimal'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
			'thousand' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
			'decimals' => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
		);

		// Order edit screen depends on storage: HPOS (wc-orders) vs. legacy posts.
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$order_edit_url = $hpos
			? admin_url( 'admin.php?page=wc-orders&action=edit&id=' )
			: admin_url( 'post.php?action=edit&post=' );

		wp_add_inline_script(
			'stotoswp-dashboard',
			'window.STWPDash = ' . wp_json_encode(
				array(
					'restUrl'        => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/health' ) ),
					'nonce'          => wp_create_nonce( 'wp_rest' ),
					'currency'       => $currency,
					'currencySymbol' => $money['symbol'],
					'money'          => $money,
					'period'         => '30d',
					'wcActive'       => stotoswp_wc_active(),
					'compactRows'    => self::COMPACT_ROWS,
					'orderEditUrl'   => esc_url_raw( $order_edit_url ),
					'ordersUrl'      => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/customer-orders' ) ),
					'winback'        => array(
						'codePrefix'  => stotoswp_test_mail() ? 'TEST-' : '',
						'defaults'    => array(
							'discount'  => (int) Stotoswp_Winback::get()['discount_percent'],
							'minAmount' => (float) Stotoswp_Winback::get()['min_amount'],
							'validDays' => (int) Stotoswp_Winback::get()['valid_days'],
						),
						'currency'    => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '',
						'screenUrl'   => esc_url_raw( Stotoswp_Winback_Screen::url() ),
						'mailPreviewUrl' => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/winback/email-preview' ) ),
						'sendUrl'     => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/winback/send' ) ),
						'couponsUrl'  => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/winback/coupons' ) ),
						'customerUrl' => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/winback/customer' ) ),
						'optoutUrl'   => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/winback/optout' ) ),
					),
					'reviews'        => array(
						'reviewsEnabled' => Stotoswp_Feedback::reviews_enabled(),
						'screenUrl'      => esc_url_raw( Stotoswp_Feedback_Screen::url() ),
						'mailPreviewUrl' => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/reviews/email-preview' ) ),
						'sendUrl'        => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/reviews/send' ) ),
						'logUrl'         => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/reviews/log' ) ),
						'customerUrl'    => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/reviews/customer' ) ),
						'optoutUrl'      => esc_url_raw( rest_url( Stotoswp_Rest::NS . '/reviews/optout' ) ),
					),
					'i18n'           => array(
						'healthy'        => __( 'Loyal', 'stotos' ),
						'at_risk'        => __( 'At Risk', 'stotos' ),
						'churned'        => __( 'Churned', 'stotos' ),
						'prospect'       => __( 'Prospect', 'stotos' ),
						'customers'      => __( 'customers analyzed', 'stotos' ),
						'noResults'      => __( 'No customers match your filters.', 'stotos' ),
						'noData'         => __( 'No customer data yet. Once your store has orders, they will show up here.', 'stotos' ),
						'loadError'      => __( 'Could not load data. Please try again.', 'stotos' ),
						'totalCustomers' => __( 'Active Customers', 'stotos' ),
						'orders'         => __( 'Orders', 'stotos' ),
						'revenue'        => __( 'Revenue', 'stotos' ),
						'aov'            => __( 'Avg Order Value', 'stotos' ),
						'repeatRate'     => __( 'Repeat Rate', 'stotos' ),
						'avgLtv'         => __( 'Avg LTV', 'stotos' ),
						'vsPrev'         => __( 'vs previous period', 'stotos' ),
						'lastOrder'      => __( 'Last Order', 'stotos' ),
						'ordersCol'      => __( 'Orders', 'stotos' ),
						'ltv'            => __( 'Total LTV', 'stotos' ),
						'customer'       => __( 'Customer', 'stotos' ),
						'status'         => __( 'Status', 'stotos' ),
						'score'          => __( 'Loyalty', 'stotos' ),
						'prev'           => __( 'Previous', 'stotos' ),
						'next'           => __( 'Next', 'stotos' ),
						/* translators: %1$s: current page, %2$s: total pages */
						'pageOf'         => __( 'Page %1$s of %2$s', 'stotos' ),
						'perPage'        => __( 'Rows per page', 'stotos' ),
						'recency'        => __( 'Last order', 'stotos' ),
						'frequency'      => __( 'Orders', 'stotos' ),
						'monetary'       => __( 'Total spent', 'stotos' ),
						'daysAgo'        => __( 'days ago', 'stotos' ),
						'ordersWord'     => __( 'orders', 'stotos' ),
						'healthScore'    => __( 'Loyalty score', 'stotos' ),
						'registered'     => __( 'Registered', 'stotos' ),
						/* translators: %s: order number */
						'orderNo'        => __( '#%s', 'stotos' ),
						'openOrder'      => __( 'Open order in a new tab', 'stotos' ),
						'recentOrders'   => __( 'Recent orders', 'stotos' ),
						'allOrders'      => __( 'All orders', 'stotos' ),
						'noOrders'       => __( 'No orders yet.', 'stotos' ),
						'ordersError'    => __( 'Could not load orders.', 'stotos' ),
						'never'          => __( 'Never', 'stotos' ),
						'refreshed'      => __( 'Data refreshed', 'stotos' ),
						'statsNote'      => __( 'Customer stats come from your WooCommerce data and stay on your site.', 'stotos' ),
						/* translators: %1$s: at-risk days, %2$s: churned days */
						'thresholdsLine' => __( 'At risk after %1$s days, churned after %2$s days.', 'stotos' ),
						'wbClose'        => __( 'Close', 'stotos' ),
						/* translators: %s: number of recipients */
						'wbRecipients'   => __( '%s recipients', 'stotos' ),
						/* translators: %s: coupon code pattern */
						'wbEachCode'     => __( 'Each customer gets their own code: %s', 'stotos' ),
						/* translators: %s: number of customers */
						'wbSendTo'       => __( 'Send to %s customers', 'stotos' ),
						/* translators: %1$s: emails sent so far, %2$s: total emails */
						'wbProgress'     => __( 'Sending %1$s of %2$s…', 'stotos' ),
						/* translators: %1$s: sent, %2$s: skipped, %3$s: failed */
						'wbBatchDone'    => __( '%1$s sent, %2$s skipped, %3$s failed.', 'stotos' ),
						// Tooltips (short, plain-language definitions). %1$s = at-risk days, %2$s = churned days.
						/* translators: %1$s: at-risk days, %2$s: churned days */
						'tipStatus'      => __( 'Days since the last order. Loyal: under %1$s days. At risk: %1$s to %2$s days. Churned: over %2$s days. Prospect: no orders yet.', 'stotos' ),
						/* translators: %1$s: at-risk days */
						'tipHealthy'     => __( 'Last order less than %1$s days ago.', 'stotos' ),
						/* translators: %1$s: at-risk days, %2$s: churned days */
						'tipAtRisk'      => __( 'No orders for %1$s to %2$s days. A good moment to reach out.', 'stotos' ),
						/* translators: %2$s: churned days */
						'tipChurned'     => __( 'No orders for more than %2$s days.', 'stotos' ),
						'tipProspect'    => __( 'Has an account but no orders yet.', 'stotos' ),
						'tipScore'       => __( 'Score from 0 to 100. Higher means the customer bought recently, orders often and spends well.', 'stotos' ),
						'tipLtv'         => __( 'Lifetime value: total spent in your store.', 'stotos' ),
						'tipRecency'     => __( 'Days since the last order.', 'stotos' ),
						'tipFrequency'   => __( 'Total number of orders.', 'stotos' ),
						'tipMonetary'    => __( 'Total spent in your store.', 'stotos' ),
						'tipAov'         => __( 'Average order value: typical spend per order.', 'stotos' ),
						'tipKpiCustomers' => __( 'Customers who placed an order in the selected period.', 'stotos' ),
						'tipKpiOrders'   => __( 'Orders placed in the selected period.', 'stotos' ),
						'tipKpiRevenue'  => __( 'Net revenue in the selected period.', 'stotos' ),
						/* translators: %s: amount */
						'wbAwaiting'     => __( 'Awaiting +%s', 'stotos' ),
						'tipKpiAov'      => __( 'Average order value in the period.', 'stotos' ),
						'tipKpiRepeat'   => __( 'How many of your active customers came back to order again.', 'stotos' ),
						'tipKpiAvgLtv'   => __( 'Average lifetime spend per active customer.', 'stotos' ),
						// Winback.
						'wbTitle'        => __( 'Winback', 'stotos' ),
						'wbSend'         => __( 'Send winback coupon', 'stotos' ),
						'wbModalTitle'   => __( 'Send coupon', 'stotos' ),
						'wbCode'         => __( 'Coupon code', 'stotos' ),
						'wbGenerate'     => __( 'Generate', 'stotos' ),
						'wbType'         => __( 'Discount type', 'stotos' ),
						'wbPercent'      => __( 'Percentage', 'stotos' ),
						'wbFixed'        => __( 'Fixed amount', 'stotos' ),
						'wbAmountPct'    => __( 'Discount', 'stotos' ),
						'wbAmountFixed'  => __( 'Discount amount', 'stotos' ),
						'wbMinOrder'     => __( 'Minimum order', 'stotos' ),
						'wbExpiry'       => __( 'Expiry date', 'stotos' ),
						'wbExpiryHint'   => __( 'No expiry', 'stotos' ),
						'wbUsage'        => __( 'Usage limit', 'stotos' ),
						'wbUsageHint'    => __( 'Unlimited', 'stotos' ),
						'wbIndividual'   => __( 'Individual use only (cannot be combined with other coupons)', 'stotos' ),
						'wbFreeShip'     => __( 'Grant free shipping', 'stotos' ),
						'wbCancel'       => __( 'Cancel', 'stotos' ),
						'mailFreeManual' => __( 'Sent from your store’s own email.', 'stotos' ),
						'wbSendBtn'      => __( 'Send coupon', 'stotos' ),
						'wbNoExpiry'     => __( 'No expiry', 'stotos' ),
						/* translators: %s: coupon expiry date */
						'wbExpiresOn'    => __( 'Expires %s', 'stotos' ),
						'wbErrCode'      => __( 'Enter a coupon code: letters, digits, dashes or underscores.', 'stotos' ),
						'wbErrPercent'   => __( 'Enter a discount between 1 and 100 percent.', 'stotos' ),
						'wbErrFixed'     => __( 'Enter a discount amount above zero.', 'stotos' ),
						'wbErrMin'       => __( 'The minimum order cannot be negative.', 'stotos' ),
						'wbErrUsage'     => __( 'The usage limit must be a whole number, or empty for unlimited.', 'stotos' ),
						'wbErrExpiry'    => __( 'The expiry date must be today or later.', 'stotos' ),
						'wbSending'      => __( 'Sending…', 'stotos' ),
						/* translators: %s: coupon code */
						'wbSentNotice'   => __( 'Coupon %s sent.', 'stotos' ),
						'wbExclude'      => __( 'Exclude from winback emails', 'stotos' ),
						'wbExcluded'     => __( 'Excluded from winback emails', 'stotos' ),
						'wbCount'        => __( 'Winback coupons', 'stotos' ),
						/* translators: %s: date */
						'wbLastSent'     => __( 'last one %s', 'stotos' ),
						/* translators: %s: date */
						'wbCooldown'     => __( 'Next coupon possible from %s', 'stotos' ),
						'wbNoEmail'      => __( 'No email address, nothing to send.', 'stotos' ),
						'wbStateSent'    => __( 'Sent', 'stotos' ),
						'wbStateRedeemed' => __( 'Redeemed', 'stotos' ),
						'wbStateExpired' => __( 'Expired', 'stotos' ),
						'wbStateFailed'  => __( 'Failed', 'stotos' ),
						'wbStateDeleted' => __( 'Coupon deleted', 'stotos' ),
						'wbSourceAuto'   => __( 'Automatic', 'stotos' ),
						'wbSourceManual' => __( 'Manual', 'stotos' ),
						'wbOrder'        => __( 'Order', 'stotos' ),
						'wbExcludeShort' => __( 'Exclude', 'stotos' ),
						'wbIncludeShort' => __( 'Include', 'stotos' ),
						'wbReceiving'    => __( 'Receiving', 'stotos' ),
						'wbExcludedPill' => __( 'Excluded', 'stotos' ),
						/* translators: %s: customer name */
						'wbExcludeTitle' => __( 'Exclude %s?', 'stotos' ),
						'wbExcludeText'  => __( 'No more winback coupons until you include them again.', 'stotos' ),
						/* translators: %s: customer name */
						'wbIncludeTitle' => __( 'Include %s?', 'stotos' ),
						'wbIncludeText'  => __( 'Winback coupons again. The cooldown since the last one still applies.', 'stotos' ),
						'confirmYes'     => __( 'Yes', 'stotos' ),
						'confirmNo'      => __( 'No', 'stotos' ),
						'wbEmpty'        => __( 'No coupons issued yet. Use Preview to see who would get one.', 'stotos' ),
						'wbLoadError'    => __( 'Could not load coupons.', 'stotos' ),
						'rrSend'         => __( 'Ask for a review', 'stotos' ),
						'rrModalTitle'   => __( 'Ask for a review', 'stotos' ),
						'rrSendBtn'      => __( 'Send request', 'stotos' ),
						'rrSending'      => __( 'Sending…', 'stotos' ),
						/* translators: %s: customer */
						'rrSentNotice'   => __( 'Review request sent to %s.', 'stotos' ),
						'rrCount'        => __( 'Review requests', 'stotos' ),
						/* translators: %s: date */
						'rrLastSent'     => __( 'last one %s', 'stotos' ),
						/* translators: %1$s: order number, %2$s: completion date */
						'rrOrderLine'    => __( 'Order #%1$s, completed %2$s', 'stotos' ),
						'rrProducts'     => __( 'They will be asked to review:', 'stotos' ),
						/* translators: %s: date */
						'rrCooldown'     => __( 'Next request possible from %s', 'stotos' ),
						'rrNoEmail'      => __( 'No email address, nothing to send.', 'stotos' ),
						'rrNoOrder'      => __( 'No completed order to review yet.', 'stotos' ),
						'rrAlreadySent'  => __( 'Their latest order was already asked about.', 'stotos' ),
						'rrNoProducts'   => __( 'Nothing left to review in their latest order.', 'stotos' ),
						'rrGuestBlocked' => __( 'Guest order: WooCommerce only accepts reviews from logged-in customers.', 'stotos' ),
						'rrReviewsOff'   => __( 'Product reviews are disabled in WooCommerce.', 'stotos' ),
						'rrExcluded'     => __( 'Excluded from Stotos emails', 'stotos' ),
						'rrStateSent'    => __( 'Waiting', 'stotos' ),
						'rrStateReviewed' => __( 'Reviewed', 'stotos' ),
						'rrStateFailed'  => __( 'Failed', 'stotos' ),
						'rrViewReview'   => __( 'View review', 'stotos' ),
						/* translators: %s: coupon code */
						'rrReward'       => __( 'Coupon sent: %s', 'stotos' ),
						'rrEmpty'        => __( 'No review requests sent yet.', 'stotos' ),
						'rrLoadError'    => __( 'Could not load review requests.', 'stotos' ),
						'rrExcludeText'  => __( 'No more winback coupons or review requests until you include them again.', 'stotos' ),
						'rrIncludeText'  => __( 'Emails again. The cooldown since the last one still applies.', 'stotos' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/* ---------- screens ---------- */

	/** Dashboard: KPIs, email widgets, compact Customer Loyalty. */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( self::wc_required_screen( __( 'Stotos Dashboard', 'stotos' ) ) ) {
			return;
		}
		$this->open( 'dashboard' );
		$this->header( __( 'Stotos Dashboard', 'stotos' ), __( 'Customer loyalty, churn risk and retention KPIs for your store.', 'stotos' ), true );
		$this->kpis();
		$this->winback_card();
		$this->reviews_card();
		$this->health_card( true );
		$this->close( true );
	}

	/** Customer Loyalty: the full segment table. */
	public function render_health() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( self::wc_required_screen( __( 'Customer Loyalty', 'stotos' ) ) ) {
			return;
		}
		$this->open( 'health' );
		$this->header( __( 'Customer Loyalty', 'stotos' ), __( 'All customers with their segment and loyalty score.', 'stotos' ), true );
		$this->kpis();
		$this->health_card( false );
		$this->close( true );
	}

	/* ---------- components ---------- */

	/**
	 * Without WooCommerce there is nothing to analyze: every Stotos screen shows
	 * only this card with the one thing to do. Returns true when it was shown.
	 *
	 * @param string $title Screen title.
	 */
	public static function wc_required_screen( $title ) {
		if ( stotoswp_wc_active() ) {
			return false;
		}
		// Installed but inactive? Any plugin whose main file is woocommerce.php, whatever the folder name.
		$installed = false;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( 'woocommerce.php' === basename( $file ) ) {
				$installed = true;
				break;
			}
		}
		$url       = $installed
			? admin_url( 'plugins.php?s=woocommerce&plugin_status=all' )
			: admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' );
		?>
		<div class="wrap stwp-wrap">
			<hr class="wp-header-end" />
			<div class="stwp-header">
				<div>
					<h1 class="stwp-title"><?php echo esc_html( $title ); ?></h1>
				</div>
			</div>
			<div class="stwp-card stwp-card-accent stwp-wc-required">
				<span class="stwp-wc-required-icon"><span class="dashicons dashicons-cart"></span></span>
				<div class="stwp-wc-required-text">
					<h2 class="stwp-card-title"><?php echo $installed ? esc_html__( 'Activate WooCommerce to use Stotos', 'stotos' ) : esc_html__( 'Install WooCommerce to use Stotos', 'stotos' ); ?></h2>
					<p class="stwp-muted"><?php esc_html_e( 'Stotos reads customers and orders from WooCommerce. Activate it to see loyalty, segments and KPIs.', 'stotos' ); ?></p>
					<a class="stwp-btn stwp-btn-primary" href="<?php echo esc_url( $url ); ?>">
						<?php echo $installed ? esc_html__( 'Go to Plugins', 'stotos' ) : esc_html__( 'Install WooCommerce', 'stotos' ); ?>
						<span class="dashicons dashicons-arrow-right-alt2"></span>
					</a>
				</div>
			</div>
		</div>
		<?php
		return true;
	}

	private function open( $view ) {
		echo '<div class="wrap stwp-wrap" data-stwp-view="' . esc_attr( $view ) . '">
			<hr class="wp-header-end" />';
	}

	/**
	 * Close the wrap; optionally append the customer drawer (needed wherever
	 * the health table is rendered).
	 *
	 * @param bool $with_drawer Whether the screen shows customer rows.
	 */
	private function close( $with_drawer ) {
		echo '<p class="stwp-footnote" id="stwp-footnote"></p></div>';
		if ( ! $with_drawer ) {
			return;
		}
		?>
		<div class="stwp-drawer-overlay" id="stwp-drawer-overlay" hidden></div>
		<aside class="stwp-drawer" id="stwp-drawer" aria-hidden="true" aria-label="<?php esc_attr_e( 'Customer details', 'stotos' ); ?>">
			<div class="stwp-drawer-inner" id="stwp-drawer-inner"></div>
		</aside>
		<?php
	}

	/**
	 * Screen header: title, period switcher, refresh.
	 *
	 * @param string $title     Screen title.
	 * @param string $subtitle  Subtitle.
	 * @param bool   $period    Show the period switcher + refresh.
	 */
	private function header( $title, $subtitle, $period, $docs_anchor = '' ) {
		?>
		<div class="stwp-header">
			<div>
				<h1 class="stwp-title"><?php echo esc_html( $title ); ?></h1>
				<p class="stwp-subtitle"><?php echo esc_html( $subtitle ); ?></p>
			</div>
			<div class="stwp-header-actions">
				<?php
				/** Fires at the start of the screen header's action area (Stotos Pro shows its token pill here). */
				do_action( 'stotoswp_header_actions' );
				?>
				<?php if ( $period ) : ?>
					<div class="stwp-range" role="group" aria-label="<?php esc_attr_e( 'Period', 'stotos' ); ?>">
						<button type="button" class="stwp-range-btn" data-period="1d">1D</button>
						<button type="button" class="stwp-range-btn" data-period="7d">7D</button>
						<button type="button" class="stwp-range-btn is-active" data-period="30d">30D</button>
						<button type="button" class="stwp-range-btn" data-period="90d">90D</button>
						<button type="button" class="stwp-range-btn" data-period="1y">1Y</button>
						<button type="button" class="stwp-range-btn" data-period="this_month"><?php esc_html_e( 'This month', 'stotos' ); ?></button>
						<button type="button" class="stwp-range-btn" data-period="last_month"><?php esc_html_e( 'Last month', 'stotos' ); ?></button>
						<button type="button" class="stwp-range-btn" data-period="this_year"><?php esc_html_e( 'This year', 'stotos' ); ?></button>
					</div>
					<button type="button" class="stwp-btn stwp-btn-secondary" id="stwp-refresh">
						<span class="dashicons dashicons-update"></span>
						<?php esc_html_e( 'Refresh', 'stotos' ); ?>
					</button>
				<?php endif; ?>
				<?php if ( $docs_anchor ) : ?>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Docs_Screen::url( $docs_anchor ) ); ?>">
						<span class="dashicons dashicons-book"></span>
						<?php esc_html_e( 'Documentation', 'stotos' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function kpis() {
		echo '<div class="stwp-kpis" id="stwp-kpis"></div>';
	}

	/**
	 * Customer Loyalty card. Compact mode (Dashboard) shows the top rows
	 * without search/pager and links to the full screen.
	 *
	 * @param bool $compact Compact variant.
	 */
	private function health_card( $compact ) {
		?>
		<div class="stwp-card stwp-card-accent stwp-health<?php echo $compact ? ' is-compact' : ''; ?>">
			<div class="stwp-card-head">
				<div class="stwp-card-head-left">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Customer Loyalty', 'stotos' ); ?></h2>
					<span class="stwp-card-meta" id="stwp-analyzed"></span>
				</div>
				<?php if ( $compact ) : ?>
					<a class="stwp-btn stwp-btn-secondary stwp-btn-sm" href="<?php echo esc_url( self::url( self::SLUG_HEALTH ) ); ?>">
						<?php esc_html_e( 'View all customers', 'stotos' ); ?>
						<span class="dashicons dashicons-arrow-right-alt2"></span>
					</a>
				<?php else : ?>
					<input
						type="search"
						id="stwp-search"
						class="stwp-input stwp-search"
						placeholder="<?php esc_attr_e( 'Search name or email…', 'stotos' ); ?>"
					/>
				<?php endif; ?>
			</div>

			<div class="stwp-statusbar" id="stwp-statusbar" aria-hidden="true"></div>
			<div class="stwp-chips" id="stwp-chips"></div>

			<div class="stwp-table-wrap">
				<table class="stwp-table" id="stwp-table">
					<thead id="stwp-thead"></thead>
					<tbody id="stwp-tbody"></tbody>
				</table>
			</div>

			<?php if ( ! $compact ) : ?>
				<div class="stwp-pager" id="stwp-pager"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Auto Winback Coupons widget (Dashboard): status, the four report tiles, run lines. */
	private function winback_card() {
		if ( ! class_exists( 'Stotoswp_Winback' ) ) {
			return;
		}
		$wc      = stotoswp_wc_active();
		$stats   = $wc ? Stotoswp_Winback::stats() : array( 'issued' => 0, 'redeemed' => 0, 'revenue' => 0, 'pending_text' => '', 'currency' => '', 'rate' => 0 );
		?>
		<div class="stwp-card stwp-card-accent stwp-wb-widget">
			<div class="stwp-card-head">
				<div class="stwp-card-head-left">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Winback Coupons', 'stotos' ); ?></h2>
				</div>
				<div class="stwp-ai-actions">
					<a class="stwp-btn stwp-btn-secondary stwp-btn-sm" href="<?php echo esc_url( Stotoswp_Winback_Screen::url() ); ?>">
						<?php esc_html_e( 'Open Winback', 'stotos' ); ?>
						<span class="dashicons dashicons-arrow-right-alt2"></span>
					</a>
				</div>
			</div>
			<div class="stwp-wb-widget-body">
				<div class="stwp-tiles stwp-tiles-3 stwp-balance-tiles stwp-tiles-4">
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Coupons issued', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['issued'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Redeemed', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['redeemed'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Redemption rate', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['rate'], 1 ) ); ?>%</div>
					</div>
					<div class="stwp-tile stwp-tile-main">
						<div class="stwp-tile-label"><?php esc_html_e( 'Revenue recovered', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum<?php echo (float) $stats['revenue'] > 0 ? ' is-positive' : ''; ?>"><?php echo $wc ? wp_kses_post( wc_price( $stats['revenue'], array( 'currency' => $stats['currency'] ) ) ) : '0'; ?></div>
						<div class="stwp-tile-sub stwp-tnum" id="stwp-dash-wb-pending"<?php echo empty( $stats['pending_text'] ) ? ' hidden' : ''; ?>>
							<?php
							/* translators: %s: amount */
							printf( esc_html__( 'Awaiting +%s', 'stotos' ), esc_html( isset( $stats['pending_text'] ) ? $stats['pending_text'] : '' ) );
							?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/** Dashboard widget: review requests status and the four tiles. */
	private function reviews_card() {
		if ( ! class_exists( 'Stotoswp_Feedback' ) ) {
			return;
		}
		$wc    = stotoswp_wc_active();
		$stats = $wc ? Stotoswp_Feedback::stats() : array( 'sent' => 0, 'reviewed' => 0, 'rate' => 0, 'avg_rating' => 0 );
		?>
		<div class="stwp-card stwp-card-accent stwp-wb-widget stwp-rr-widget">
			<div class="stwp-card-head">
				<div class="stwp-card-head-left">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Review Requests', 'stotos' ); ?></h2>
				</div>
				<div class="stwp-ai-actions">
					<a class="stwp-btn stwp-btn-secondary stwp-btn-sm" href="<?php echo esc_url( Stotoswp_Feedback_Screen::url() ); ?>">
						<?php esc_html_e( 'Open Review Requests', 'stotos' ); ?>
						<span class="dashicons dashicons-arrow-right-alt2"></span>
					</a>
				</div>
			</div>
			<div class="stwp-wb-widget-body">
				<div class="stwp-tiles stwp-tiles-3 stwp-balance-tiles stwp-tiles-4">
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Requests sent', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['sent'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Reviews received', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['reviewed'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Review rate', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo esc_html( number_format_i18n( $stats['rate'], 1 ) ); ?>%</div>
					</div>
					<div class="stwp-tile stwp-tile-main">
						<div class="stwp-tile-label"><?php esc_html_e( 'Average rating', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum"><?php echo $stats['avg_rating'] > 0 ? '★ ' . esc_html( number_format_i18n( $stats['avg_rating'], 1 ) ) : '–'; ?></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
