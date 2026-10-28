<?php
/**
 * Admin screen: Stotos → Review Requests (settings, stats, email, log).
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Feedback_Screen {

	const SLUG = 'stotos-reviews';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 16 );
		add_action( 'admin_post_stotoswp_save_feedback', array( $this, 'handle_save' ) );
		add_action( 'admin_init', array( $this, 'sync' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/** WooCommerce → Settings → Products, where reviews are switched on. */
	public static function wc_reviews_settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=products' );
	}

	public function register_menu() {
		add_submenu_page(
			Stotoswp_Dashboard::SLUG,
			__( 'Review Requests', 'stotos' ),
			__( 'Review Requests', 'stotos' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** On our screens: make sure the table exists. */
	public function sync() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, Stotoswp_Dashboard::SLUG ) ) {
			return;
		}
		Stotoswp_Feedback::maybe_install();
	}

	/* ---------- save ---------- */

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'stotos' ) );
		}
		check_admin_referer( 'stotoswp_save_feedback' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$part    = isset( $_POST['stotoswp_rr_part'] ) ? sanitize_key( wp_unslash( $_POST['stotoswp_rr_part'] ) ) : 'settings';
		$current = Stotoswp_Feedback::get();
		if ( 'email' === $part ) {
			$current['subject'] = isset( $_POST['stotoswp_rr_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['stotoswp_rr_subject'] ) ) : '';
			$current['heading'] = isset( $_POST['stotoswp_rr_heading'] ) ? sanitize_text_field( wp_unslash( $_POST['stotoswp_rr_heading'] ) ) : '';
			$current['message'] = isset( $_POST['stotoswp_rr_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['stotoswp_rr_message'] ) ) : '';
			// Text identical to the default is stored empty so translations keep applying.
			foreach ( array( 'subject' => 'default_subject', 'heading' => 'default_heading', 'message' => 'default_message' ) as $key => $fn ) {
				if ( trim( $current[ $key ] ) === trim( call_user_func( array( 'Stotoswp_Feedback', $fn ) ) ) ) {
					$current[ $key ] = '';
				}
			}
			update_option( Stotoswp_Feedback::OPTION, Stotoswp_Feedback::sanitize_settings( $current ), false );
			$this->redirect( 'feedback_email_saved' );
		}
		$raw = array_merge(
			$current,
			array(
				'cooldown_days' => isset( $_POST['stotoswp_rr_cooldown'] ) ? absint( wp_unslash( $_POST['stotoswp_rr_cooldown'] ) ) : 0,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! is_numeric( $raw['cooldown_days'] ) || $raw['cooldown_days'] < 7 || $raw['cooldown_days'] > 365 ) {
			$this->redirect( 'feedback_invalid' );
		}

		update_option( Stotoswp_Feedback::OPTION, Stotoswp_Feedback::sanitize_settings( $raw ), false );
		$this->redirect( 'feedback_saved' );
	}

	private function redirect( $msg ) {
		wp_safe_redirect( add_query_arg( 'stotoswp_msg', $msg, self::url() ) );
		exit;
	}

	/* ---------- screen ---------- */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Stotoswp_Dashboard::wc_required_screen( __( 'Review Requests', 'stotos' ) ) ) {
			return;
		}
		$s         = Stotoswp_Feedback::get();
		$wc        = stotoswp_wc_active();
		$reviews   = Stotoswp_Feedback::reviews_enabled();
		$guests    = Stotoswp_Feedback::guests_blocked();
		$stats     = $wc ? Stotoswp_Feedback::stats() : array( 'sent' => 0, 'reviewed' => 0, 'rate' => 0, 'avg_rating' => 0, 'ratings_enabled' => true );
		$sender    = Stotoswp_Mail::sender();
		if ( $wc && $reviews ) {
			Stotoswp_Feedback::backfill_reviews();
		}
				?>
		<div class="wrap stwp-wrap stwp-settings stwp-winback stwp-reviews" data-stwp-view="reviews">
			<hr class="wp-header-end" />
			<div class="stwp-header">
				<div>
					<h1 class="stwp-title"><?php esc_html_e( 'Review Requests', 'stotos' ); ?></h1>
					<p class="stwp-subtitle"><?php esc_html_e( 'A friendly email after a completed order, asking for a product review.', 'stotos' ); ?></p>
				</div>
				<div class="stwp-header-actions">
					<?php do_action( 'stotoswp_header_actions' ); // Stotos Pro: token pill ?>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Docs_Screen::url( 'stwp-doc-reviews' ) ); ?>">
						<span class="dashicons dashicons-book"></span>
						<?php esc_html_e( 'Documentation', 'stotos' ); ?>
					</a>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Dashboard::url() ); ?>">
						<span class="dashicons dashicons-arrow-left-alt"></span>
						<?php esc_html_e( 'Back to Stotos Dashboard', 'stotos' ); ?>
					</a>
				</div>
			</div>

			<?php if ( ! $reviews ) : ?>
				<div class="stwp-card stwp-card-accent stwp-wc-required stwp-rr-blocked">
					<span class="stwp-wc-required-icon"><span class="dashicons dashicons-star-filled"></span></span>
					<div class="stwp-wc-required-text">
						<h2 class="stwp-card-title"><?php esc_html_e( 'Product reviews are disabled in WooCommerce', 'stotos' ); ?></h2>
						<p class="stwp-muted"><?php esc_html_e( 'Enable product reviews under WooCommerce → Settings → Products to send review requests.', 'stotos' ); ?></p>
						<a class="stwp-btn stwp-btn-primary" href="<?php echo esc_url( self::wc_reviews_settings_url() ); ?>">
							<?php esc_html_e( 'Open WooCommerce settings', 'stotos' ); ?>
							<span class="dashicons dashicons-arrow-right-alt2"></span>
						</a>
					</div>
				</div>
			<?php endif; ?>

			<div class="stwp-card stwp-card-accent stwp-settings-card">
				<div class="stwp-card-head">
					<div class="stwp-card-head-left">
						<h2 class="stwp-card-title"><?php esc_html_e( 'Review Requests', 'stotos' ); ?></h2>
					</div>
				</div>

				<p class="stwp-muted">
					<?php esc_html_e( 'Open a customer in Customer Loyalty and click “Ask for a review”. The email lists the products of their latest completed order (up to three), each with a button to the product’s review form, and is sent from your store’s own email. Products they already reviewed are left out.', 'stotos' ); ?>
				</p>

				<div class="stwp-tiles stwp-tiles-3 stwp-balance-tiles stwp-tiles-4">
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Requests sent', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-rr-stat-sent"><?php echo esc_html( number_format_i18n( $stats['sent'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Reviews received', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-rr-stat-reviewed"><?php echo esc_html( number_format_i18n( $stats['reviewed'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Review rate', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-rr-stat-rate"><?php echo esc_html( number_format_i18n( $stats['rate'], 1 ) ); ?>%</div>
					</div>
					<div class="stwp-tile stwp-tile-main">
						<div class="stwp-tile-label"><?php esc_html_e( 'Average rating', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-rr-stat-rating"><?php echo $stats['avg_rating'] > 0 ? '★ ' . esc_html( number_format_i18n( $stats['avg_rating'], 1 ) ) : '–'; ?></div>
					</div>
				</div>

				<?php if ( $guests && $reviews ) : ?>
					<p class="stwp-wb-warn">
						<?php
						printf(
							/* translators: %s: link to the WooCommerce setting */
							esc_html__( 'Guest orders are skipped: WooCommerce only accepts reviews from logged-in customers (%s).', 'stotos' ),
							'<a href="' . esc_url( self::wc_reviews_settings_url() ) . '">' . esc_html__( 'review settings', 'stotos' ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<?php Stotoswp_Winback_Screen::automation_slot( 'feedback' ); ?>

			<div class="stwp-wb-columns">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'stotoswp_save_feedback' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_feedback" />
				<input type="hidden" name="stotoswp_rr_part" value="settings" />
				<div class="stwp-card stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Settings', 'stotos' ); ?></h2>
					<p class="stwp-muted"><?php esc_html_e( 'So customers are not asked too often: after a review request, the “Ask for a review” button on that customer’s card stays off for this many days. A customer is never asked twice about the same order.', 'stotos' ); ?></p>

					<div class="stwp-wb-numbers">
						<div class="stwp-field">
							<label class="stwp-field-label" for="stotoswp_rr_cooldown"><?php esc_html_e( 'One request per customer every', 'stotos' ); ?></label>
							<span class="stwp-input-group">
								<input type="number" id="stotoswp_rr_cooldown" name="stotoswp_rr_cooldown" class="stwp-input" min="7" max="365" value="<?php echo (int) $s['cooldown_days']; ?>" />
								<span class="stwp-input-unit"><?php esc_html_e( 'days', 'stotos' ); ?></span>
							</span>
						</div>
						<div class="stwp-field stwp-wb-save-cell">
							<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Save settings', 'stotos' ); ?></button>
						</div>
					</div>
				</div>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'stotoswp_save_feedback' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_feedback" />
				<input type="hidden" name="stotoswp_rr_part" value="email" />
				<div class="stwp-card stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Email', 'stotos' ); ?></h2>
					<?php if ( ! $sender['valid'] ) : ?>
						<p class="stwp-wb-error"><?php esc_html_e( 'No valid sender address. Set one under WooCommerce → Settings → Emails before sending review requests.', 'stotos' ); ?></p>
					<?php else : ?>
						<p class="stwp-muted">
							<?php
							/* translators: 1: store name, 2: store address */
							printf( esc_html__( 'Sent from %1$s <%2$s>. Your subject and intro go above the product list.', 'stotos' ), esc_html( $sender['name'] ), esc_html( $sender['address'] ) );
							?>
						</p>
					<?php endif; ?>

					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_rr_subject"><?php esc_html_e( 'Email subject', 'stotos' ); ?></label>
						<input type="text" id="stotoswp_rr_subject" name="stotoswp_rr_subject" class="stwp-input stwp-input-wide" maxlength="200" value="<?php echo esc_attr( '' !== $s['subject'] ? $s['subject'] : Stotoswp_Feedback::default_subject() ); ?>" />
					</div>
					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_rr_heading"><?php esc_html_e( 'Email heading', 'stotos' ); ?></label>
						<input type="text" id="stotoswp_rr_heading" name="stotoswp_rr_heading" class="stwp-input stwp-input-wide" maxlength="200" value="<?php echo esc_attr( '' !== $s['heading'] ? $s['heading'] : Stotoswp_Feedback::default_heading() ); ?>" />
					</div>
					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_rr_message"><?php esc_html_e( 'Email intro', 'stotos' ); ?></label>
						<textarea id="stotoswp_rr_message" name="stotoswp_rr_message" class="stwp-input stwp-input-wide stwp-textarea" rows="3" maxlength="2000" ><?php echo esc_textarea( '' !== $s['message'] ? $s['message'] : Stotoswp_Feedback::default_message() ); ?></textarea>
						<p class="stwp-muted stwp-wb-placeholders">
							<?php esc_html_e( 'Placeholders:', 'stotos' ); ?>
							<?php foreach ( array( '{name}', '{store}' ) as $ph ) : ?>
								<code><?php echo esc_html( $ph ); ?></code>
							<?php endforeach; ?>
							<?php esc_html_e( 'Clear a field and save to get the default text back.', 'stotos' ); ?>
						</p>
					</div>

					<div class="stwp-wb-mail-actions">
						<button type="button" class="stwp-btn stwp-btn-secondary stwp-btn-sm" id="stwp-rr-preview-btn" <?php disabled( ! $wc ); ?>>
							<span class="dashicons dashicons-visibility"></span><span><?php esc_html_e( 'Preview email', 'stotos' ); ?></span>
						</button>
						<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Save email template', 'stotos' ); ?></button>
					</div>
				</div>
			</form>
			</div>

			<div class="stwp-modal-overlay" id="stwp-rr-mail-preview" hidden>
				<div class="stwp-modal" role="dialog" aria-modal="true" aria-labelledby="stwp-rr-mail-title">
					<div class="stwp-modal-head">
						<div>
							<h2 class="stwp-modal-title" id="stwp-rr-mail-title"><?php esc_html_e( 'Email preview', 'stotos' ); ?></h2>
							<p class="stwp-wb-mail-subject"><span class="stwp-muted"><?php esc_html_e( 'Subject:', 'stotos' ); ?></span> <strong id="stwp-rr-mail-subject"></strong></p>
						</div>
						<button type="button" class="stwp-drawer-close" id="stwp-rr-mail-close" aria-label="<?php esc_attr_e( 'Close', 'stotos' ); ?>">×</button>
					</div>
					<div class="stwp-modal-body" id="stwp-rr-mail-body"></div>
				</div>
			</div>

			<div class="stwp-card stwp-settings-card stwp-wb-coupons stwp-rr-log" id="stwp-rr-log">
				<div class="stwp-card-head">
					<div class="stwp-card-head-left">
						<h2 class="stwp-card-title"><?php esc_html_e( 'Sent requests', 'stotos' ); ?></h2>
					</div>
					<div class="stwp-chips" id="stwp-rr-filter">
						<button type="button" class="stwp-chip is-active" data-status="all"><?php esc_html_e( 'All', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip" data-status="sent"><?php esc_html_e( 'Waiting', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip" data-status="reviewed"><?php esc_html_e( 'Reviewed', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip" data-status="failed"><?php esc_html_e( 'Failed', 'stotos' ); ?></button>
					</div>
				</div>
				<div class="stwp-table-wrap">
					<table class="stwp-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Order', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Products', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Sent', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Review', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Source', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Stotos emails', 'stotos' ); ?></th>
							</tr>
						</thead>
						<tbody id="stwp-rr-tbody"></tbody>
					</table>
				</div>
				<div class="stwp-pager" id="stwp-rr-pager"></div>
			</div>

			<p class="stwp-footnote"><?php esc_html_e( 'Reviews are matched by customer email and product. Deleting the plugin keeps the reviews in WooCommerce.', 'stotos' ); ?></p>
		</div>
		<?php
	}
}
