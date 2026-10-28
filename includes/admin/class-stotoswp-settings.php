<?php
/**
 * Settings screen: Customer Loyalty thresholds and the email footer.
 * Local configuration only.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Settings {

	const SLUG   = 'stotos-settings';
	const OPTION = 'stotoswp_settings';

	const MIN_DAYS = 7;
	const MAX_DAYS = 730;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 30 );
		add_action( 'admin_post_stotoswp_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_stotoswp_save_branding', array( $this, 'handle_save_branding' ) );
	}

	public function register_menu() {
		add_submenu_page(
			Stotoswp_Dashboard::SLUG,
			__( 'Settings', 'stotos' ),
			__( 'Settings', 'stotos' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** @return string Settings screen URL. */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/* ---------- options ---------- */

	public static function defaults() {
		return array(
			'thresholds_mode' => 'manual', // auto | manual; 60/90 days out of the box
			'at_risk_days'    => 60,
			'churned_days'    => 90,
			'branding'        => 0, // the "Sent via Stotos" line in customer emails: off unless the admin opts in (Guideline 10)
		);
	}

	/** @return array Settings merged over defaults. */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Manual churn thresholds, or null when the dynamic ones apply.
	 *
	 * @return array{at_risk:int, churned:int}|null
	 */
	public static function manual_thresholds() {
		$s = self::get();
		if ( 'manual' !== $s['thresholds_mode'] ) {
			return null;
		}
		list( $at_risk, $churned ) = self::normalize_thresholds( 'auto', $s['at_risk_days'], $s['churned_days'] ); // never out of range
		return array(
			'at_risk' => $at_risk,
			'churned' => $churned,
		);
	}

	/**
	 * A valid pair of thresholds to store: both within MIN_DAYS..MAX_DAYS and
	 * churned greater than at risk.
	 *
	 * Manual mode: the submitted pair, or null when it is out of range.
	 * Automatic mode ignores the manual fields for the segments but keeps a
	 * valid pair for switching back: the submitted one when valid, otherwise
	 * the stored one, otherwise the defaults (60 / 90).
	 *
	 * @param string $mode    'manual' | 'auto'.
	 * @param int    $at_risk Submitted at-risk days.
	 * @param int    $churned Submitted churned days.
	 * @return int[]|null [at_risk, churned]
	 */
	public static function normalize_thresholds( $mode, $at_risk, $churned ) {
		$valid = function ( $a, $c ) {
			return $a >= self::MIN_DAYS && $a <= self::MAX_DAYS && $c >= self::MIN_DAYS && $c <= self::MAX_DAYS && $c > $a;
		};
		$at_risk = (int) $at_risk;
		$churned = (int) $churned;
		if ( $valid( $at_risk, $churned ) ) {
			return array( $at_risk, $churned );
		}
		if ( 'manual' === $mode ) {
			return null;
		}
		$current = self::get();
		if ( $valid( (int) $current['at_risk_days'], (int) $current['churned_days'] ) ) {
			return array( (int) $current['at_risk_days'], (int) $current['churned_days'] );
		}
		$d = self::defaults();
		return array( (int) $d['at_risk_days'], (int) $d['churned_days'] );
	}

	/* ---------- save ---------- */

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'stotos' ) );
		}
		check_admin_referer( 'stotoswp_save_settings' );

		$mode    = isset( $_POST['stotoswp_thresholds_mode'] ) ? sanitize_key( wp_unslash( $_POST['stotoswp_thresholds_mode'] ) ) : 'auto';
		$at_risk = isset( $_POST['stotoswp_at_risk_days'] ) ? absint( wp_unslash( $_POST['stotoswp_at_risk_days'] ) ) : 0;
		$churned = isset( $_POST['stotoswp_churned_days'] ) ? absint( wp_unslash( $_POST['stotoswp_churned_days'] ) ) : 0;

		$mode = 'manual' === $mode ? 'manual' : 'auto';

		$pair = self::normalize_thresholds( $mode, $at_risk, $churned );
		if ( null === $pair ) {
			wp_safe_redirect( add_query_arg( 'stotoswp_msg', 'settings_invalid', self::url() ) );
			exit;
		}
		list( $at_risk, $churned ) = $pair;

		update_option(
			self::OPTION,
			array_merge(
				self::get(),
				array(
					'thresholds_mode' => $mode,
					'at_risk_days'    => $at_risk,
					'churned_days'    => $churned,
				)
			),
			false
		);
		Stotoswp_WC_Data::flush_cache(); // thresholds changed → recompute segments.
		wp_safe_redirect( add_query_arg( 'stotoswp_msg', 'settings_saved', self::url() ) );
		exit;
	}

	/** Emails card: the "Sent via Stotos" line on or off. */
	public function handle_save_branding() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'stotos' ) );
		}
		check_admin_referer( 'stotoswp_save_branding' );
		$on = ! empty( $_POST['stotoswp_branding'] ) ? 1 : 0;
		update_option( self::OPTION, array_merge( self::get(), array( 'branding' => $on ) ), false );
		wp_safe_redirect( add_query_arg( 'stotoswp_msg', 'branding_saved', self::url() ) );
		exit;
	}

	/** @return bool Whether customer emails carry the "Sent via Stotos" line. */
	public static function branding_enabled() {
		$s = self::get();
		return ! empty( $s['branding'] );
	}

	/* ---------- screen ---------- */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Stotoswp_Dashboard::wc_required_screen( __( 'Settings', 'stotos' ) ) ) {
			return;
		}
		$s         = self::get();
		$detected  = get_transient( Stotoswp_WC_Data::CACHE_PREFIX . '30d' );
		$detected  = is_array( $detected ) && isset( $detected['thresholds_auto'] ) ? $detected['thresholds_auto'] : null;
		?>
		<div class="wrap stwp-wrap stwp-settings">
			<hr class="wp-header-end" />
			<div class="stwp-header">
				<div>
					<h1 class="stwp-title"><?php esc_html_e( 'Settings', 'stotos' ); ?></h1>
					<p class="stwp-subtitle"><?php esc_html_e( 'How customers are segmented, and the footer of your emails.', 'stotos' ); ?></p>
				</div>
				<div class="stwp-header-actions">
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Docs_Screen::url() ); ?>">
						<span class="dashicons dashicons-book"></span>
						<?php esc_html_e( 'Documentation', 'stotos' ); ?>
					</a>
					<a class="stwp-btn stwp-btn-secondary" href="<?php echo esc_url( Stotoswp_Dashboard::url() ); ?>">
						<span class="dashicons dashicons-arrow-left-alt"></span>
						<?php esc_html_e( 'Back to Stotos Dashboard', 'stotos' ); ?>
					</a>
				</div>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'stotoswp_save_settings' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_settings" />

				<div class="stwp-card stwp-card-accent stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Customer Loyalty', 'stotos' ); ?></h2>
					<p class="stwp-muted"><?php esc_html_e( 'Choose when a customer counts as "at risk" and when as "churned". The defaults are 60 and 90 days.', 'stotos' ); ?></p>

					<div class="stwp-field">
						<label class="stwp-radio">
							<input type="radio" name="stotoswp_thresholds_mode" value="auto" <?php checked( 'auto', $s['thresholds_mode'] ); ?> />
							<span>
								<strong><?php esc_html_e( 'Automatic', 'stotos' ); ?></strong>
								<span class="stwp-muted">
									<?php
									if ( $detected ) {
										printf(
											/* translators: 1: at-risk days, 2: churned days */
											esc_html__( 'Currently set for your store: at risk after %1$d days, churned after %2$d days.', 'stotos' ),
											(int) $detected['at_risk'],
											(int) $detected['churned']
										);
									} else {
										esc_html_e( 'Adapts to how often your customers come back. Uses 60 / 90 days until there are enough repeat buyers.', 'stotos' );
									}
									?>
								</span>
							</span>
						</label>
						<label class="stwp-radio">
							<input type="radio" name="stotoswp_thresholds_mode" value="manual" <?php checked( 'manual', $s['thresholds_mode'] ); ?> />
							<span>
								<strong><?php esc_html_e( 'Set manually', 'stotos' ); ?></strong>
								<span class="stwp-muted"><?php esc_html_e( 'Fixed number of days. Adjust for seasonal stores.', 'stotos' ); ?></span>
							</span>
						</label>
						<div class="stwp-inline-form stwp-days" id="stwp-threshold-days"<?php echo 'manual' === $s['thresholds_mode'] ? '' : ' hidden'; ?>>
							<label>
								<?php esc_html_e( 'At risk after', 'stotos' ); ?>
								<input type="number" name="stotoswp_at_risk_days" class="stwp-input stwp-input-num" min="<?php echo (int) self::MIN_DAYS; ?>" max="<?php echo (int) self::MAX_DAYS; ?>" value="<?php echo (int) $s['at_risk_days']; ?>" />
								<?php esc_html_e( 'days', 'stotos' ); ?>
							</label>
							<label>
								<?php esc_html_e( 'Churned after', 'stotos' ); ?>
								<input type="number" name="stotoswp_churned_days" class="stwp-input stwp-input-num" min="<?php echo (int) self::MIN_DAYS; ?>" max="<?php echo (int) self::MAX_DAYS; ?>" value="<?php echo (int) $s['churned_days']; ?>" />
								<?php esc_html_e( 'days', 'stotos' ); ?>
							</label>
						</div>
					</div>
					<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Save settings', 'stotos' ); ?></button>
				</div>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'stotoswp_save_branding' ); ?>
				<input type="hidden" name="action" value="stotoswp_save_branding" />
				<div class="stwp-card stwp-settings-card">
					<h2 class="stwp-card-title"><?php esc_html_e( 'Emails', 'stotos' ); ?></h2>
					<p class="stwp-muted"><?php esc_html_e( 'Winback coupons and review requests are sent by your site with your WooCommerce sender.', 'stotos' ); ?></p>
					<label class="stwp-wb-switch <?php echo ! empty( $s['branding'] ) ? 'is-on' : ''; ?>" for="stwp-branding-toggle">
						<span class="stwp-wb-switch-text">
							<strong><?php esc_html_e( 'Show a small "Sent via Stotos" line at the bottom of the emails', 'stotos' ); ?></strong>
							<span class="stwp-muted"><?php esc_html_e( 'Off by default: the emails carry only your store name and the unsubscribe link.', 'stotos' ); ?></span>
						</span>
						<input type="checkbox" id="stwp-branding-toggle" class="stwp-toggle-input" name="stotoswp_branding" value="1" <?php checked( ! empty( $s['branding'] ) ); ?> />
						<span class="stwp-toggle" aria-hidden="true"></span>
					</label>
					<button type="submit" class="stwp-btn stwp-btn-primary"><?php esc_html_e( 'Save', 'stotos' ); ?></button>
				</div>
			</form>

		</div>
		<?php
	}
}
