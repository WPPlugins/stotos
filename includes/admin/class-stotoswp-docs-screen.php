<?php
/**
 * Documentation screen: what each part of Stotos does and how it behaves,
 * in plain words. Static text, no data access, available without WooCommerce.
 *
 * @package StotosWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Docs_Screen {

	const SLUG = 'stotos-docs';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 35 );
	}

	public function register_menu() {
		add_submenu_page(
			Stotoswp_Dashboard::SLUG,
			__( 'Documentation', 'stotos' ),
			__( 'Documentation', 'stotos' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public static function url( $anchor = '' ) {
		return admin_url( 'admin.php?page=' . self::SLUG ) . ( $anchor ? '#' . $anchor : '' );
	}

	/**
	 * Sections: id → [title, blocks]. A block is a paragraph (string), a list
	 * (array of strings) or a sub-heading ['h', text]. Reference style: what
	 * each screen, field and status means, and what happens on each action.
	 *
	 * @return array<string, array{title:string, blocks:array}>
	 */
	private static function sections() {
		return array(
			'screens'  => array(
				'title'  => __( 'Screens', 'stotos' ),
				'blocks' => array(
					__( 'Stotos works with the customers and orders already in WooCommerce. It adds these screens under the Stotos menu.', 'stotos' ),
					array(
						__( 'Dashboard: key figures for a chosen period, the results of Winback and Review Requests, and the customer list in a compact form.', 'stotos' ),
						__( 'Customer Loyalty: the full customer list with segment, loyalty score and order history. Click a row to open the customer card.', 'stotos' ),
						__( 'Winback: coupon defaults, email template and the history of the coupons you sent.', 'stotos' ),
						__( 'Review Requests: email template and the history of the review requests you sent.', 'stotos' ),
						__( 'Settings: the thresholds for the segments and the email footer.', 'stotos' ),
					),
					__( 'Everything runs on your own site. Emails are sent from your store through WordPress mail, with the sender set under WooCommerce → Settings → Emails. Nothing is sent to an outside service.', 'stotos' ),
				),
			),
			'loyalty'  => array(
				'title'  => __( 'Customer Loyalty', 'stotos' ),
				'blocks' => array(
					array( 'h', __( 'Segments', 'stotos' ) ),
					__( 'A customer is placed in a segment by the number of days since their last order. The two limits, "at risk after" and "churned after", are set under Settings.', 'stotos' ),
					array(
						__( 'Loyal: last order is more recent than the "at risk" limit.', 'stotos' ),
						__( 'At risk: last order is between the two limits.', 'stotos' ),
						__( 'Churned: last order is older than the "churned" limit.', 'stotos' ),
						__( 'Prospect: a customer account without any order.', 'stotos' ),
					),
					array( 'h', __( 'Thresholds', 'stotos' ) ),
					__( '"Set manually" uses the two numbers you enter (60 and 90 days by default). "Automatic" derives the limits from how often repeat buyers in this store come back; with fewer than five repeat buyers it uses 60 and 90. The current automatic values are shown under Settings.', 'stotos' ),
					array( 'h', __( 'Loyalty score', 'stotos' ) ),
					__( 'A number from 0 to 100 per customer. It rises with recent orders, with the number of orders and with the amount spent. Customers without orders have no score.', 'stotos' ),
					array( 'h', __( 'Columns', 'stotos' ) ),
					array(
						__( 'Customer: name and email.', 'stotos' ),
						__( 'Status: the segment.', 'stotos' ),
						__( 'Loyalty: the loyalty score with a bar.', 'stotos' ),
						__( 'Last order: date of the most recent order.', 'stotos' ),
						__( 'Orders: number of orders.', 'stotos' ),
						__( 'Total LTV: the total the customer has spent in this store.', 'stotos' ),
					),
					array( 'h', __( 'Customer card', 'stotos' ) ),
					__( 'Opens when you click a row. It shows the figures above, the last orders with links to the order screen, the winback coupons this customer received and the review requests sent to them. Buttons: "Send coupon" (creates and emails one coupon now), "Send review request" (for a completed order), and the Exclude switch. An excluded customer gets no winback coupons and no review requests until you include them again.', 'stotos' ),
					array( 'h', __( 'Period and Refresh', 'stotos' ) ),
					__( 'The period buttons on the Dashboard change the figures in the top row (orders, revenue, average order value, repeat rate, average lifetime value). The customer list and the segments do not depend on the period. Customer data is read from WooCommerce and kept for six hours; "Refresh" reads it again.', 'stotos' ),
				),
			),
			'winback'  => array(
				'title'  => __( 'Winback', 'stotos' ),
				'blocks' => array(
					array( 'h', __( 'Sending a coupon', 'stotos' ) ),
					__( 'On the customer card in Customer Loyalty, "Send coupon" opens a form with the discount, minimum and validity prefilled from the settings. You can change them for this coupon. Customers without an email address, who are excluded or unsubscribed, or who received a coupon within the cooldown are skipped.', 'stotos' ),
					array( 'h', __( 'Settings', 'stotos' ) ),
					array(
						__( 'Discount: percentage off, 1 to 100.', 'stotos' ),
						__( 'Minimum order: the cart total needed to apply the coupon. 0 means no minimum.', 'stotos' ),
						__( 'Coupon valid for: days until the coupon expires, counted from the day it is sent.', 'stotos' ),
						__( 'One coupon per customer every: the cooldown in days. A customer who received a coupon within this period cannot get another one yet.', 'stotos' ),
					),
					array( 'h', __( 'The coupon', 'stotos' ) ),
					__( 'A WooCommerce coupon with the code WINBACK<discount>-<customer>-<time>. It can be used once, only with the customer\'s email address, requires the minimum order and has the expiry date. It appears under Marketing → Coupons. If the email cannot be sent, the coupon is deleted.', 'stotos' ),
					array( 'h', __( 'The email', 'stotos' ) ),
					__( 'Sent with the sender name and address from WooCommerce → Settings → Emails. You edit the subject, the heading and the intro text; below them the plugin places the coupon code, the discount and minimum, the expiry date and an unsubscribe link. Placeholders you can use: {name}, {store}, {discount}, {code}, {expiry}, {min}. "Preview email" renders the current template with sample data. Clearing a field and saving restores the default text.', 'stotos' ),
					array( 'h', __( 'Issued coupons', 'stotos' ) ),
					__( 'One row per coupon: customer, code with discount and minimum, issue date, expiry date, status, source and the Winback emails switch for that customer. Source is Manual for coupons sent from the plugin and Automatic for coupons imported from earlier versions. The filters above the table show All, Sent, Redeemed or Failed.', 'stotos' ),
					array(
						__( 'Sent: the email left the site.', 'stotos' ),
						__( 'Redeemed: the coupon was applied to an order that is paid. The order number and total are shown.', 'stotos' ),
						__( 'Failed: the email could not be sent. The reason from the mail system is shown.', 'stotos' ),
					),
					array( 'h', __( 'The figures', 'stotos' ) ),
					array(
						__( 'Coupons issued: coupons with status Sent or Redeemed.', 'stotos' ),
						__( 'Redeemed: coupons applied to paid orders.', 'stotos' ),
						__( 'Redemption rate: redeemed divided by issued.', 'stotos' ),
						__( 'Revenue recovered: the sum of the paid orders that used a winback coupon. "Awaiting" below it: orders that used a coupon and are not paid yet (for example on hold). They move up once paid.', 'stotos' ),
						__( 'Lapsed customers who can receive a coupon now: at risk or churned customers with an email, not excluded and outside the cooldown.', 'stotos' ),
					),
					array( 'h', __( 'Unsubscribe', 'stotos' ) ),
					__( 'Every email has an unsubscribe link. A customer who uses it is excluded from winback coupons and review requests. You see this as "Excluded" in the tables and can include them again from the customer card.', 'stotos' ),
				),
			),
			'reviews'  => array(
				'title'  => __( 'Review Requests', 'stotos' ),
				'blocks' => array(
					array( 'h', __( 'Asking for a review', 'stotos' ) ),
					__( 'On the customer card in Customer Loyalty, "Ask for a review" sends one email about their latest completed order, with a button per product, up to three products. Products the customer has already reviewed are left out. Each order gets at most one request, and each customer at most one per cooldown period.', 'stotos' ),
					array(
						__( 'Guest orders are skipped when WooCommerce accepts product reviews only from logged-in customers.', 'stotos' ),
						__( 'The feature needs product reviews to be enabled under WooCommerce → Settings → Products.', 'stotos' ),
					),
					array( 'h', __( 'Settings', 'stotos' ) ),
					array(
						__( 'One request per customer every: the cooldown in days.', 'stotos' ),
					),
					array( 'h', __( 'The email', 'stotos' ) ),
					__( 'Sent with the sender from WooCommerce → Settings → Emails. You edit the subject, heading and intro; the plugin adds the product list with a "Write a review" button per product and the unsubscribe link. Placeholders: {name}, {store}. The button opens the product page at the review form.', 'stotos' ),
					array( 'h', __( 'Sent requests', 'stotos' ) ),
					__( 'One row per request: customer, order number, products, date sent, status, source and the Stotos emails switch for that customer.', 'stotos' ),
					array(
						__( 'Waiting: the email left the site and no review has arrived yet.', 'stotos' ),
						__( 'Reviewed: a review by that customer for one of the products in the request arrived. The rating and a link to the review are shown. Reviews are matched by the customer\'s email and the product.', 'stotos' ),
						__( 'Failed: the email could not be sent. The reason from the mail system is shown.', 'stotos' ),
					),
					array( 'h', __( 'The figures', 'stotos' ) ),
					array(
						__( 'Requests sent: requests with status Waiting or Reviewed.', 'stotos' ),
						__( 'Reviews received: requests with status Reviewed.', 'stotos' ),
						__( 'Review rate: received divided by sent.', 'stotos' ),
						__( 'Average rating: the average stars of the reviews that came from requests.', 'stotos' ),
					),
				),
			),
			'settings' => array(
				'title'  => __( 'Settings', 'stotos' ),
				'blocks' => array(
					array( 'h', __( 'Customer Loyalty', 'stotos' ) ),
					__( 'The two segment limits, manual or automatic. See the Customer Loyalty section above. Saving changes the segments on the next load of the Dashboard.', 'stotos' ),
					array( 'h', __( 'Emails', 'stotos' ) ),
					__( 'Winback coupons and review requests carry only your store name and the unsubscribe link. If you want, switch on a small "Sent via Stotos" line under Settings; it is off by default.', 'stotos' ),
					array( 'h', __( 'Data', 'stotos' ) ),
					__( 'The plugin reads customers and orders from WooCommerce and stores its own history (coupons sent, review requests sent) in two tables on your site. It does not send any data to Stotos or any other service.', 'stotos' ),
				),
			),
			'pro'      => array(
				'title'  => __( 'Stotos Pro', 'stotos' ),
				'blocks' => array(
					__( 'Everything described above works in this plugin, free and without an account. Stotos Pro is a separate add-on from stotos.com for stores that want the emails to go out on their own.', 'stotos' ),
					array(
						__( 'Daily winback coupons for the segments you choose, with a daily limit.', 'stotos' ),
						__( 'Daily review requests a set number of days after an order is completed.', 'stotos' ),
						__( 'All emails still go out through your site’s own email, with the same templates, cooldowns and opt-outs.', 'stotos' ),
					),
					__( 'Stotos Pro needs this plugin installed and active. Its controls appear on the Winback and Review Requests screens.', 'stotos' ),
				),
			),
			'faq'      => array(
				'title'  => __( 'Common questions', 'stotos' ),
				'blocks' => array(
					array( 'h', __( 'Winback says no lapsed customers can receive a coupon', 'stotos' ) ),
					__( 'Every at risk or churned customer is either without an email, excluded or unsubscribed, or received a coupon within the cooldown. Shorten the cooldown or change the thresholds under Settings.', 'stotos' ),
					array( 'h', __( 'The Send coupon button is disabled', 'stotos' ) ),
					__( 'Hover it to see why: the customer is in the cooldown, excluded, or has no email address. The card shows their coupons with dates and the Exclude switch.', 'stotos' ),
					array( 'h', __( 'Rows show Failed', 'stotos' ) ),
					__( 'The mail system of the site refused the email; the reason is in the row. Check WooCommerce → Settings → Emails and whether other WooCommerce emails arrive. An SMTP plugin usually makes delivery reliable.', 'stotos' ),
					array( 'h', __( 'A coupon was used but the row still says Sent', 'stotos' ) ),
					__( 'The order is not paid yet. The row changes to Redeemed when the order becomes Processing or Completed. Until then the amount is listed under "Awaiting".', 'stotos' ),
					array( 'h', __( 'Can the layout of the emails be changed?', 'stotos' ) ),
					__( 'Only the subject, heading and intro. The coupon block, the review buttons and the unsubscribe link are fixed.', 'stotos' ),
					array( 'h', __( 'What is removed when the plugin is deleted?', 'stotos' ) ),
					__( 'The plugin\'s tables (coupon and request history) and its settings. Coupons and reviews stay in WooCommerce.', 'stotos' ),
				),
			),
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$sections = self::sections();
		?>
		<div class="wrap stwp-wrap stwp-docs">
			<hr class="wp-header-end" />
			<div class="stwp-header">
				<div>
					<h1 class="stwp-title"><?php esc_html_e( 'Documentation', 'stotos' ); ?></h1>
					<p class="stwp-subtitle"><?php esc_html_e( 'How Stotos works, in plain words.', 'stotos' ); ?></p>
				</div>
				<div class="stwp-header-actions">
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Dashboard::url() ); ?>">
						<span class="dashicons dashicons-arrow-left-alt"></span>
						<?php esc_html_e( 'Back to Stotos Dashboard', 'stotos' ); ?>
					</a>
				</div>
			</div>

			<div class="stwp-docs-layout">
				<nav class="stwp-docs-nav" aria-label="<?php esc_attr_e( 'Documentation sections', 'stotos' ); ?>">
					<?php foreach ( $sections as $id => $section ) : ?>
						<a class="stwp-docs-link" href="#stwp-doc-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $section['title'] ); ?></a>
					<?php endforeach; ?>
				</nav>
				<div class="stwp-docs-body">
					<?php foreach ( $sections as $id => $section ) : ?>
						<section class="stwp-card stwp-docs-section" id="stwp-doc-<?php echo esc_attr( $id ); ?>">
							<h2 class="stwp-card-title"><?php echo esc_html( $section['title'] ); ?></h2>
							<?php foreach ( $section['blocks'] as $block ) : ?>
								<?php if ( is_array( $block ) && isset( $block[0] ) && 'h' === $block[0] ) : ?>
									<h3 class="stwp-docs-h3"><?php echo esc_html( $block[1] ); ?></h3>
								<?php elseif ( is_array( $block ) ) : ?>
									<ul class="stwp-docs-list">
										<?php foreach ( $block as $item ) : ?>
											<li><?php echo esc_html( $item ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php else : ?>
									<p><?php echo esc_html( $block ); ?></p>
								<?php endif; ?>
							<?php endforeach; ?>
						</section>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
