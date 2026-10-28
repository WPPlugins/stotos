<?php
/**
 * Admin screen: Stotos → Winback (settings, stats, preview, issued coupons).
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Winback_Screen {

	const SLUG = 'stotos-winback';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 15 );
		add_action( 'admin_post_stotoswp_save_winback', array( $this, 'handle_save' ) );
		add_action( 'admin_post_stotoswp_import_winback', array( $this, 'handle_import' ) );
		add_action( 'admin_init', array( $this, 'sync' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public function register_menu() {
		add_submenu_page(
			Stotoswp_Dashboard::SLUG,
			__( 'Winback', 'stotos' ),
			__( 'Winback', 'stotos' ),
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
		Stotoswp_Winback::maybe_install();
	}

	/* ---------- save ---------- */

	/** Import coupons created before the plugin (Stotos app) into the history. */
	public function handle_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'stotos' ) );
		}
		check_admin_referer( 'stotoswp_import_winback' );
		$result = Stotoswp_Winback_Import::run();
		set_transient( Stotoswp_Winback_Import::RESULT_KEY, $result, 60 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'stotoswp_msg' => 'winback_imported' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'stotos' ) );
		}
		check_admin_referer( 'stotoswp_save_winback' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$part    = isset( $_POST['stotoswp_wb_part'] ) ? sanitize_key( wp_unslash( $_POST['stotoswp_wb_part'] ) ) : 'settings';
		$current = Stotoswp_Winback::get();
		if ( 'email' === $part ) {
			$current['subject'] = isset( $_POST['stotoswp_wb_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['stotoswp_wb_subject'] ) ) : '';
			$current['heading'] = isset( $_POST['stotoswp_wb_heading'] ) ? sanitize_text_field( wp_unslash( $_POST['stotoswp_wb_heading'] ) ) : '';
			$current['message'] = isset( $_POST['stotoswp_wb_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['stotoswp_wb_message'] ) ) : '';
			// Text identical to the default is stored empty so translations keep applying.
			foreach ( array( 'subject' => 'default_subject', 'heading' => 'default_heading', 'message' => 'default_message' ) as $key => $fn ) {
				if ( trim( $current[ $key ] ) === trim( call_user_func( array( 'Stotoswp_Winback', $fn ) ) ) ) {
					$current[ $key ] = '';
				}
			}
			update_option( Stotoswp_Winback::OPTION, Stotoswp_Winback::sanitize_settings( $current ), false );
			$this->redirect( 'winback_email_saved' );
		}
		$raw = array_merge(
			$current,
			array(
				'cooldown_days'    => isset( $_POST['stotoswp_wb_cooldown'] ) ? absint( wp_unslash( $_POST['stotoswp_wb_cooldown'] ) ) : 0,
				'discount_percent' => isset( $_POST['stotoswp_wb_discount'] ) ? absint( wp_unslash( $_POST['stotoswp_wb_discount'] ) ) : 0,
				'min_amount'       => isset( $_POST['stotoswp_wb_min'] ) ? sanitize_text_field( wp_unslash( $_POST['stotoswp_wb_min'] ) ) : '',
				'valid_days'       => isset( $_POST['stotoswp_wb_valid'] ) ? absint( wp_unslash( $_POST['stotoswp_wb_valid'] ) ) : 0,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$in = function ( $v, $min, $max ) {
			return is_numeric( $v ) && $v >= $min && $v <= $max;
		};
		if ( ! $in( $raw['cooldown_days'], 7, 365 ) || ! $in( $raw['discount_percent'], 1, 100 ) || ! $in( $raw['valid_days'], 1, 365 ) || ! $in( wc_format_decimal( $raw['min_amount'] ), 0, 100000 ) ) {
			$this->redirect( 'winback_invalid' );
		}

		update_option( Stotoswp_Winback::OPTION, Stotoswp_Winback::sanitize_settings( $raw ), false );
		$this->redirect( 'winback_saved' );
	}

	private function redirect( $msg ) {
		wp_safe_redirect( add_query_arg( 'stotoswp_msg', $msg, self::url() ) );
		exit;
	}

	/* ---------- screen ---------- */

	/**
	 * Place for the nightly automation under a feature's main card. Stotos Pro
	 * (a separate plugin) renders its controls through the action; without it
	 * one card says where the automation lives. No automation code is here.
	 *
	 * @param string $feature 'winback' | 'feedback'.
	 */
	public static function automation_slot( $feature ) {
		$hook = 'stotoswp_' . $feature . '_automation';
		if ( has_action( $hook ) ) {
			do_action( $hook );
			return;
		}
		?>
		<div class="stwp-card stwp-settings-card stwp-pro-card stwp-pro-teaser">
			<div class="stwp-pro-teaser-body">
				<div class="stwp-card-head-left">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Send automatically every day', 'stotos' ); ?></h2>
					<span class="stwp-ai-badge"><?php esc_html_e( 'Stotos Pro', 'stotos' ); ?></span>
				</div>
				<p class="stwp-muted">
					<?php
					if ( 'feedback' === $feature ) {
						esc_html_e( 'Stotos Pro, a separate add-on, asks every customer for a review a set number of days after their order is completed, with a daily limit, through your site’s own email.', 'stotos' );
					} else {
						esc_html_e( 'Stotos Pro, a separate add-on, sends winback coupons every day to the segments you choose, with a daily limit, through your site’s own email.', 'stotos' );
					}
					?>
				</p>
			</div>
			<a class="stwp-btn stwp-pro-teaser-btn" href="<?php echo esc_url( STOTOSWP_PRO_URL ); ?>" target="_blank" rel="noopener">
				<span class="dashicons dashicons-download"></span>
				<?php esc_html_e( 'Get Stotos Pro', 'stotos' ); ?>
			</a>
		</div>
		<?php
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Stotoswp_Dashboard::wc_required_screen( __( 'Winback', 'stotos' ) ) ) {
			return;
		}
		$s        = Stotoswp_Winback::get();
		$wc       = stotoswp_wc_active();
		$stats    = $wc ? Stotoswp_Winback::stats() : array( 'issued' => 0, 'redeemed' => 0, 'revenue' => 0, 'pending_text' => '', 'currency' => '', 'rate' => 0 );
		$sender   = Stotoswp_Winback::sender();
		$symbol   = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';
		$eligible = 0;
		if ( $wc ) {
			Stotoswp_Winback::backfill_redemptions();
			$eligible = Stotoswp_Winback::eligible_count();
		}
				?>
		<div class="wrap stwp-wrap stwp-settings stwp-winback" data-stwp-view="winback">
			<hr class="wp-header-end" />
			<div class="stwp-header">
				<div>
					<h1 class="stwp-title"><?php esc_html_e( 'Winback', 'stotos' ); ?></h1>
					<p class="stwp-subtitle"><?php esc_html_e( 'Single-use coupons that bring lapsed customers back, sent from your store.', 'stotos' ); ?></p>
				</div>
				<div class="stwp-header-actions">
					<?php do_action( 'stotoswp_header_actions' ); // Stotos Pro: token pill ?>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Docs_Screen::url( 'stwp-doc-winback' ) ); ?>">
						<span class="dashicons dashicons-book"></span>
						<?php esc_html_e( 'Documentation', 'stotos' ); ?>
					</a>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Dashboard::url() ); ?>">
						<span class="dashicons dashicons-arrow-left-alt"></span>
						<?php esc_html_e( 'Back to Stotos Dashboard', 'stotos' ); ?>
					</a>
				</div>
			</div>

			<div class="stwp-card stwp-card-accent stwp-settings-card">
				<div class="stwp-card-head">
					<div class="stwp-card-head-left">
						<h2 class="stwp-card-title"><?php esc_html_e( 'Winback Coupons', 'stotos' ); ?></h2>
					</div>
				</div>

				<p class="stwp-muted">
					<?php esc_html_e( 'Open a customer in Customer Loyalty and click “Send coupon”. The customer gets a personal single-use coupon locked to their email address, sent from your store’s own email.', 'stotos' ); ?>
				</p>

				<div class="stwp-tiles stwp-tiles-3 stwp-balance-tiles stwp-tiles-4">
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Coupons issued', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-wb-stat-issued"><?php echo esc_html( number_format_i18n( $stats['issued'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Redeemed', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-wb-stat-redeemed"><?php echo esc_html( number_format_i18n( $stats['redeemed'] ) ); ?></div>
					</div>
					<div class="stwp-tile">
						<div class="stwp-tile-label"><?php esc_html_e( 'Redemption rate', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum" id="stwp-wb-stat-rate"><?php echo esc_html( number_format_i18n( $stats['rate'], 1 ) ); ?>%</div>
					</div>
					<div class="stwp-tile stwp-tile-main">
						<div class="stwp-tile-label"><?php esc_html_e( 'Revenue recovered', 'stotos' ); ?></div>
						<div class="stwp-tile-value stwp-tnum<?php echo (float) $stats['revenue'] > 0 ? ' is-positive' : ''; ?>" id="stwp-wb-stat-revenue"><?php echo $wc ? wp_kses_post( wc_price( $stats['revenue'], array( 'currency' => $stats['currency'] ) ) ) : '0'; ?></div>
						<div class="stwp-tile-sub stwp-tnum" id="stwp-wb-stat-pending"<?php echo empty( $stats['pending_text'] ) ? ' hidden' : ''; ?>>
							<?php
							/* translators: %s: amount */
							printf( esc_html__( 'Awaiting +%s', 'stotos' ), esc_html( isset( $stats['pending_text'] ) ? $stats['pending_text'] : '' ) );
							?>
						</div>
					</div>
				</div>

				<p class="stwp-muted stwp-wb-runline">
					<?php
					if ( $eligible > 0 ) {
						/* translators: %s: number of customers */
						printf( esc_html__( 'Lapsed customers who can receive a coupon now: %s.', 'stotos' ), esc_html( number_format_i18n( $eligible ) ) );
						echo ' <a href="' . esc_url( Stotoswp_Dashboard::url( Stotoswp_Dashboard::SLUG_HEALTH ) ) . '">' . esc_html__( 'Open Customer Loyalty', 'stotos' ) . '</a>';
					} else {
						esc_html_e( 'No lapsed customers can receive a coupon right now.', 'stotos' );
					}
					?>
				</p>
			</div>

			<?php self::automation_slot( 'winback' ); ?>

			<div class="stwp-wb-columns">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'stotoswp_save_winback' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_winback" />
				<input type="hidden" name="stotoswp_wb_part" value="settings" />
				<div class="stwp-card stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Settings', 'stotos' ); ?></h2>
					<p class="stwp-muted"><?php esc_html_e( 'Defaults for the coupons you send. You can change them for each coupon before sending. After a coupon, the “Send coupon” button on that customer’s card stays off for the cooldown. Coupons appear under Marketing → Coupons.', 'stotos' ); ?></p>

					<div class="stwp-wb-numbers">
						<div class="stwp-field">
							<label class="stwp-field-label" for="stotoswp_wb_discount"><?php esc_html_e( 'Discount', 'stotos' ); ?></label>
							<span class="stwp-input-group">
								<input type="number" id="stotoswp_wb_discount" name="stotoswp_wb_discount" class="stwp-input" min="1" max="100" value="<?php echo (int) $s['discount_percent']; ?>" />
								<span class="stwp-input-unit">%</span>
							</span>
						</div>
						<div class="stwp-field">
							<label class="stwp-field-label" for="stotoswp_wb_min"><?php esc_html_e( 'Minimum order', 'stotos' ); ?></label>
							<span class="stwp-input-group">
								<input type="text" inputmode="decimal" id="stotoswp_wb_min" name="stotoswp_wb_min" class="stwp-input" value="<?php echo esc_attr( wc_format_localized_price( $s['min_amount'] ) ); ?>" />
								<span class="stwp-input-unit"><?php echo esc_html( $symbol ); ?></span>
							</span>
						</div>
						<div class="stwp-field">
							<label class="stwp-field-label" for="stotoswp_wb_valid"><?php esc_html_e( 'Coupon valid for', 'stotos' ); ?></label>
							<span class="stwp-input-group">
								<input type="number" id="stotoswp_wb_valid" name="stotoswp_wb_valid" class="stwp-input" min="1" max="365" value="<?php echo (int) $s['valid_days']; ?>" />
								<span class="stwp-input-unit"><?php esc_html_e( 'days', 'stotos' ); ?></span>
							</span>
						</div>
						<div class="stwp-field">
							<label class="stwp-field-label" for="stotoswp_wb_cooldown"><?php esc_html_e( 'One coupon per customer every', 'stotos' ); ?></label>
							<span class="stwp-input-group">
								<input type="number" id="stotoswp_wb_cooldown" name="stotoswp_wb_cooldown" class="stwp-input" min="7" max="365" value="<?php echo (int) $s['cooldown_days']; ?>" />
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
				<?php wp_nonce_field( 'stotoswp_save_winback' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_winback" />
				<input type="hidden" name="stotoswp_wb_part" value="email" />
				<div class="stwp-card stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Email', 'stotos' ); ?></h2>
					<?php if ( ! $sender['valid'] ) : ?>
						<p class="stwp-wb-error"><?php esc_html_e( 'No valid sender address. Set one under WooCommerce → Settings → Emails before sending coupons.', 'stotos' ); ?></p>
					<?php else : ?>
						<p class="stwp-muted">
							<?php
							/* translators: 1: store name, 2: store address */
							printf( esc_html__( 'Sent from %1$s <%2$s>. Your subject and intro go above the coupon box.', 'stotos' ), esc_html( $sender['name'] ), esc_html( $sender['address'] ) );
							?>
						</p>
					<?php endif; ?>

					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_wb_subject"><?php esc_html_e( 'Email subject', 'stotos' ); ?></label>
						<input type="text" id="stotoswp_wb_subject" name="stotoswp_wb_subject" class="stwp-input stwp-input-wide" maxlength="200" value="<?php echo esc_attr( '' !== $s['subject'] ? $s['subject'] : Stotoswp_Winback::default_subject() ); ?>" />
					</div>
					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_wb_heading"><?php esc_html_e( 'Email heading', 'stotos' ); ?></label>
						<input type="text" id="stotoswp_wb_heading" name="stotoswp_wb_heading" class="stwp-input stwp-input-wide" maxlength="200" value="<?php echo esc_attr( '' !== $s['heading'] ? $s['heading'] : Stotoswp_Winback::default_heading() ); ?>" />
					</div>
					<div class="stwp-field">
						<label class="stwp-field-label" for="stotoswp_wb_message"><?php esc_html_e( 'Email intro', 'stotos' ); ?></label>
						<textarea id="stotoswp_wb_message" name="stotoswp_wb_message" class="stwp-input stwp-input-wide stwp-textarea" rows="3" maxlength="2000" ><?php echo esc_textarea( '' !== $s['message'] ? $s['message'] : Stotoswp_Winback::default_message() ); ?></textarea>
						<p class="stwp-muted stwp-wb-placeholders">
							<?php esc_html_e( 'Placeholders:', 'stotos' ); ?>
							<?php foreach ( array( '{name}', '{store}', '{discount}', '{code}', '{expiry}', '{min}' ) as $ph ) : ?>
								<code><?php echo esc_html( $ph ); ?></code>
							<?php endforeach; ?>
							<?php esc_html_e( 'Clear a field and save to get the default text back.', 'stotos' ); ?>
						</p>
					</div>

					<div class="stwp-wb-mail-actions">
						<button type="button" class="stwp-btn stwp-btn-secondary stwp-btn-sm" id="stwp-wb-preview-btn" <?php disabled( ! $wc ); ?>>
							<span class="dashicons dashicons-visibility"></span><span><?php esc_html_e( 'Preview email', 'stotos' ); ?></span>
						</button>
						<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Save email template', 'stotos' ); ?></button>
					</div>
				</div>
			</form>
			</div>

			<div class="stwp-modal-overlay" id="stwp-wb-mail-preview" hidden>
				<div class="stwp-modal" role="dialog" aria-modal="true" aria-labelledby="stwp-wb-mail-title">
					<div class="stwp-modal-head">
						<div>
							<h2 class="stwp-modal-title" id="stwp-wb-mail-title"><?php esc_html_e( 'Email preview', 'stotos' ); ?></h2>
							<p class="stwp-wb-mail-subject"><span class="stwp-muted"><?php esc_html_e( 'Subject:', 'stotos' ); ?></span> <strong id="stwp-wb-mail-subject"></strong></p>
						</div>
						<button type="button" class="stwp-drawer-close" id="stwp-wb-mail-close" aria-label="<?php esc_attr_e( 'Close', 'stotos' ); ?>">×</button>
					</div>
					<div class="stwp-modal-body" id="stwp-wb-mail-body"></div>
				</div>
			</div>

			<div class="stwp-card stwp-settings-card stwp-wb-coupons" id="stwp-wb-coupons">
				<div class="stwp-card-head">
					<div class="stwp-card-head-left">
						<h2 class="stwp-card-title"><?php esc_html_e( 'Issued coupons', 'stotos' ); ?></h2>
					</div>
					<div class="stwp-chips" id="stwp-wb-filter">
						<button type="button" class="stwp-chip" data-status="all"><?php esc_html_e( 'All', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip" data-status="sent"><?php esc_html_e( 'Sent', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip is-active" data-status="redeemed"><?php esc_html_e( 'Redeemed', 'stotos' ); ?></button>
						<button type="button" class="stwp-chip" data-status="failed"><?php esc_html_e( 'Failed', 'stotos' ); ?></button>
					</div>
				</div>
				<?php
				$import_new    = count( Stotoswp_Winback_Import::candidates() );
				$import_failed = Stotoswp_Winback_Import::pending_failed();
				$importable    = $import_new + $import_failed;
				?>
				<?php if ( $importable > 0 ) : ?>
					<div class="stwp-wb-import">
						<details class="stwp-confirm stwp-confirm-neutral">
							<summary class="stwp-btn stwp-btn-secondary stwp-btn-sm"><?php esc_html_e( 'Import earlier coupons…', 'stotos' ); ?></summary>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="stwp-confirm-body">
								<?php wp_nonce_field( 'stotoswp_import_winback' ); ?>
								<input type="hidden" name="action" value="stotoswp_import_winback" />
								<p class="stwp-confirm-text">
									<?php
									if ( $import_new > 0 ) {
										printf(
											/* translators: %s: number of coupons */
											esc_html__( 'Import %s winback coupons into this history? Their redemptions are picked up from the orders.', 'stotos' ),
											esc_html( number_format_i18n( $import_new ) )
										);
									}
									if ( $import_failed > 0 ) {
										echo $import_new > 0 ? ' ' : '';
										printf(
											/* translators: %s: number of coupons */
											esc_html__( '%s imported coupons were never delivered by the Stotos app and will be marked as failed.', 'stotos' ),
											esc_html( number_format_i18n( $import_failed ) )
										);
									}
									?>
								</p>
								<span class="stwp-confirm-actions">
									<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Import', 'stotos' ); ?></button>
									<button type="button" class="stwp-btn stwp-btn-secondary stwp-confirm-cancel"><?php esc_html_e( 'Cancel', 'stotos' ); ?></button>
								</span>
							</form>
						</details>
						<span class="stwp-muted">
							<?php
							if ( $import_new > 0 ) {
								printf(
									/* translators: %s: number of coupons */
									esc_html__( '%s winback coupons in WooCommerce were created before this plugin, for example by the Stotos app. Import them to see the full history and keep the cooldown for those customers.', 'stotos' ),
									esc_html( number_format_i18n( $import_new ) )
								);
							} else {
								printf(
									/* translators: %s: number of coupons */
									esc_html__( '%s imported coupons were never delivered by the Stotos app. Mark them as failed so the history and the cooldown are right.', 'stotos' ),
									esc_html( number_format_i18n( $import_failed ) )
								);
							}
							?>
						</span>
					</div>
				<?php endif; ?>
				<div class="stwp-table-wrap">
					<table class="stwp-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Code', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Issued', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Expires', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Status', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Source', 'stotos' ); ?></th>
								<th><?php esc_html_e( 'Winback emails', 'stotos' ); ?></th>
							</tr>
						</thead>
						<tbody id="stwp-wb-tbody"></tbody>
					</table>
				</div>
				<div class="stwp-pager" id="stwp-wb-pager"></div>
			</div>

			<p class="stwp-footnote"><?php esc_html_e( 'Deleting the plugin keeps the coupons in WooCommerce.', 'stotos' ); ?></p>
		</div>
		<?php
	}
}
