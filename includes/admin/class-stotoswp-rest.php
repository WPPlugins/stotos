<?php
/**
 * Same-origin REST API for the admin dashboard.
 *
 * The browser only ever talks to this site's own REST API; the plugin makes
 * no requests to outside services.
 *
 * @package Stotos_WP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Stotoswp_Rest {

	const NS = 'stotos-wp/v1';

	/** Orders shown in the customer drawer. */
	const ORDERS_LIMIT = 10;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_health' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'period' => array(
						'type'    => 'string',
						'default' => '30d',
						'enum'    => Stotoswp_WC_Data::PERIODS,
					),
					'force'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/customer-orders',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_customer_orders' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'customer' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);
		$this->register_winback_routes();
		$this->register_feedback_routes();
	}

	/** Review Requests routes, admin-only. The opt-out list and unsubscribe link are shared with Winback. */
	private function register_feedback_routes() {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			self::NS,
			'/reviews/email-preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'feedback_email_preview' ),
				'permission_callback' => $admin,
				'args'                => array(
					'subject' => array( 'type' => 'string', 'default' => '' ),
					'heading' => array( 'type' => 'string', 'default' => '' ),
					'message' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/reviews/send',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'feedback_send' ),
				'permission_callback' => $admin,
				'args'                => array(
					'customer' => array( 'type' => 'integer', 'required' => true ),
					'order_id' => array( 'type' => 'integer', 'default' => 0 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/reviews/log',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'feedback_log' ),
				'permission_callback' => $admin,
				'args'                => array(
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'default' => 50, 'enum' => array( 10, 25, 50, 100 ) ),
					'status'   => array( 'type' => 'string', 'default' => 'all', 'enum' => array( 'all', 'sent', 'reviewed', 'failed' ) ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/reviews/customer',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'feedback_customer' ),
				'permission_callback' => $admin,
				'args'                => array( 'customer' => array( 'type' => 'integer', 'required' => true ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/reviews/optout',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'winback_optout' ), // one list for every Stotos email
				'permission_callback' => $admin,
				'args'                => array(
					'customer' => array( 'type' => 'integer' ),
					'email'    => array( 'type' => 'string' ),
					'excluded' => array( 'type' => 'boolean', 'required' => true ),
				),
			)
		);
	}

	/** Winback routes: all admin-only except the signed unsubscribe link. */
	private function register_winback_routes() {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			self::NS,
			'/winback/email-preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'winback_email_preview' ),
				'permission_callback' => $admin,
				'args'                => array(
					'subject' => array( 'type' => 'string', 'default' => '' ),
					'heading' => array( 'type' => 'string', 'default' => '' ),
					'message' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/winback/send',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'winback_send' ),
				'permission_callback' => $admin,
				'args'                => array(
					'customer'       => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
					'code'           => array( 'type' => 'string' ),
					'discount_type'  => array( 'type' => 'string', 'enum' => array( 'percent', 'fixed_cart' ) ),
					'amount'         => array( 'type' => 'number' ),
					'min_amount'     => array( 'type' => 'number' ),
					'expires'        => array( 'type' => 'string' ),
					'usage_limit'    => array( 'type' => 'integer', 'minimum' => 0 ),
					'individual_use' => array( 'type' => 'boolean' ),
					'free_shipping'  => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/winback/coupons',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'winback_coupons' ),
				'permission_callback' => $admin,
				'args'                => array(
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'default' => 50, 'enum' => array( 10, 25, 50, 100 ) ),
					'status'   => array( 'type' => 'string', 'default' => 'all', 'enum' => array( 'all', 'sent', 'failed', 'redeemed' ) ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/winback/customer',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'winback_customer' ),
				'permission_callback' => $admin,
				'args'                => array( 'customer' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/winback/optout',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'winback_optout' ),
				'permission_callback' => $admin,
				'args'                => array(
					'customer' => array( 'type' => 'integer', 'minimum' => 1 ),
					'email'    => array( 'type' => 'string' ),
					'excluded' => array( 'type' => 'boolean', 'required' => true ),
				),
			)
		);
		// One signed unsubscribe for every Stotos email; the winback path stays for links already sent.
		foreach ( array( '/unsubscribe', '/winback/unsubscribe' ) as $route ) {
			register_rest_route(
				self::NS,
				$route,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'unsubscribe' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'e' => array( 'type' => 'string', 'required' => true ),
						't' => array( 'type' => 'string', 'required' => true ),
					),
				)
			);
		}
	}

	private function wc_error() {
		return new WP_Error( 'stotoswp_no_woocommerce', __( 'WooCommerce is not active.', 'stotos' ), array( 'status' => 409 ) );
	}

	public function feedback_email_preview( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		$subject = mb_substr( sanitize_text_field( (string) $request->get_param( 'subject' ) ), 0, 200 );
		$heading = mb_substr( sanitize_text_field( (string) $request->get_param( 'heading' ) ), 0, 200 );
		$message = mb_substr( sanitize_textarea_field( (string) $request->get_param( 'message' ) ), 0, 2000 );
		return rest_ensure_response( Stotoswp_Feedback::sample_email( $subject, $message, $heading ) );
	}

	public function feedback_send( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		$id = (int) $request->get_param( 'customer' );
		if ( ! Stotoswp_WC_Data::customer_identity( $id ) ) {
			return new WP_Error( 'stotoswp_unknown_customer', __( 'Customer not found.', 'stotos' ), array( 'status' => 404 ) );
		}
		$row = Stotoswp_Feedback::run( 'manual', $id, (int) $request->get_param( 'order_id' ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return rest_ensure_response( array( 'row' => $row ) );
	}

	public function feedback_log( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		Stotoswp_Feedback::backfill_reviews();
		$list          = Stotoswp_Feedback::list_rows( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ), (string) $request->get_param( 'status' ) );
		$list['stats'] = Stotoswp_Feedback::stats();
		return rest_ensure_response( $list );
	}

	public function feedback_customer( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		return rest_ensure_response( Stotoswp_Feedback::customer_state( (int) $request->get_param( 'customer' ) ) );
	}

	public function winback_email_preview( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		$subject = mb_substr( sanitize_text_field( (string) $request->get_param( 'subject' ) ), 0, 200 );
		$heading = mb_substr( sanitize_text_field( (string) $request->get_param( 'heading' ) ), 0, 200 );
		$message = mb_substr( sanitize_textarea_field( (string) $request->get_param( 'message' ) ), 0, 2000 );
		return rest_ensure_response( Stotoswp_Winback::sample_email( $subject, $message, $heading ) );
	}

	public function winback_send( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		$id = (int) $request->get_param( 'customer' );
		if ( ! Stotoswp_WC_Data::customer_identity( $id ) ) {
			return new WP_Error( 'stotoswp_unknown_customer', __( 'Customer not found.', 'stotos' ), array( 'status' => 404 ) );
		}
		$overrides = array();
		foreach ( array( 'code', 'discount_type', 'amount', 'min_amount', 'expires', 'usage_limit', 'individual_use', 'free_shipping' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$overrides[ $key ] = $request->get_param( $key );
			}
		}
		if ( isset( $overrides['code'] ) ) {
			$overrides['code'] = sanitize_text_field( (string) $overrides['code'] );
		}
		if ( isset( $overrides['expires'] ) ) {
			$overrides['expires'] = sanitize_text_field( (string) $overrides['expires'] );
		}
		$row = Stotoswp_Winback::run( 'manual', $id, $overrides );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return rest_ensure_response( array( 'row' => Stotoswp_Winback::format_row( $row ) ) );
	}

	public function winback_coupons( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		Stotoswp_Winback::backfill_redemptions();
		$list          = Stotoswp_Winback::list_rows( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ), (string) $request->get_param( 'status' ) );
		$list['stats'] = Stotoswp_Winback::stats();
		return rest_ensure_response( $list );
	}

	public function winback_customer( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return $this->wc_error();
		}
		return rest_ensure_response( Stotoswp_Winback::customer_state( (int) $request->get_param( 'customer' ) ) );
	}

	public function winback_optout( WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$id    = (int) $request->get_param( 'customer' );
		if ( '' === $email && $id > 0 ) {
			$identity = Stotoswp_WC_Data::customer_identity( $id );
			$email    = $identity ? $identity['email'] : '';
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'stotoswp_winback_no_email', __( 'This customer has no email address.', 'stotos' ), array( 'status' => 409 ) );
		}
		$excluded = Stotoswp_Winback::set_optout( $email, (bool) $request->get_param( 'excluded' ) );
		return rest_ensure_response( array( 'excluded' => $excluded, 'email' => strtolower( $email ) ) );
	}

	/**
	 * Public, signed one-click unsubscribe from every email this plugin sends
	 * (winback coupons, review requests). Renders a tiny HTML page instead of JSON.
	 */
	public function unsubscribe( WP_REST_Request $request ) {
		$email = strtolower( trim( (string) $request->get_param( 'e' ) ) );
		$token = (string) $request->get_param( 't' );
		$store = Stotoswp_Mail::store_name();
		$ok    = is_email( $email ) && hash_equals( Stotoswp_Mail::unsubscribe_token( $email ), $token );
		if ( $ok ) {
			Stotoswp_Mail::set_optout( $email, true );
			/* translators: %s: store name */
			$text = sprintf( __( 'You will not receive further emails from %s.', 'stotos' ), $store );
		} else {
			$text = __( 'This unsubscribe link is not valid.', 'stotos' );
		}
		nocache_headers();
		status_header( $ok ? 200 : 403 );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $store ) . '</title></head>'
			. '<body style="font-family:-apple-system,sans-serif;max-width:560px;margin:60px auto;padding:24px;color:#1a1a1a;text-align:center">'
			. '<h1 style="font-size:22px">' . esc_html( $store ) . '</h1><p>' . esc_html( $text ) . '</p>'
			. '<p><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#aa66ff">' . esc_html__( 'Back to the store', 'stotos' ) . '</a></p></body></html>';
		exit;
	}

	/**
	 * GET /stotos-wp/v1/customer-orders?customer=<wc customer_lookup id>
	 *
	 * Last orders of one customer for the drawer, read through the WC order
	 * API (HPOS-safe), plus the admin URL of the orders list filtered to them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_customer_orders( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() || ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'stotoswp_no_woocommerce', __( 'WooCommerce is not active.', 'stotos' ), array( 'status' => 409 ) );
		}
		$lookup = Stotoswp_WC_Data::customer_identity( (int) $request->get_param( 'customer' ) );
		if ( ! $lookup ) {
			return new WP_Error( 'stotoswp_unknown_customer', __( 'Customer not found.', 'stotos' ), array( 'status' => 404 ) );
		}

		$args = array(
			'limit'   => self::ORDERS_LIMIT,
			'orderby' => 'date',
			'order'   => 'DESC',
			'type'    => 'shop_order',
			'status'  => array_keys( wc_get_order_statuses() ),
		);
		if ( $lookup['user_id'] > 0 ) {
			$args['customer_id'] = $lookup['user_id'];
		} elseif ( '' !== $lookup['email'] ) {
			$args['billing_email'] = $lookup['email'];
		} else {
			return rest_ensure_response( array( 'orders' => array(), 'all_url' => '' ) );
		}

		$orders = wc_get_orders( $args );
		$rows   = array();
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			$status  = $order->get_status();
			$rows[]  = array(
				'id'           => (int) $order->get_id(),
				'number'       => (string) $order->get_order_number(),
				'date'         => $created ? $created->date( 'c' ) : '',
				'status'       => sanitize_key( $status ),
				'status_label' => wc_get_order_status_name( $status ),
				'total'        => (float) $order->get_total(),
			);
		}

		// The WooCommerce orders list filtered to this customer (HPOS or legacy screen).
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$base = $hpos ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );
		$all  = $lookup['user_id'] > 0
			? add_query_arg( '_customer_user', $lookup['user_id'], $base )
			: add_query_arg( 's', rawurlencode( $lookup['email'] ), $base );

		return rest_ensure_response(
			array(
				'orders'  => $rows,
				'all_url' => esc_url_raw( $all ),
			)
		);
	}

	/**
	 * GET /stotos-wp/v1/health?period=30d&force=0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_health( WP_REST_Request $request ) {
		if ( ! stotoswp_wc_active() ) {
			return new WP_Error(
				'stotoswp_no_woocommerce',
				__( 'WooCommerce is not active.', 'stotos' ),
				array( 'status' => 409 )
			);
		}

		$payload = Stotoswp_WC_Data::get_dashboard(
			(string) $request->get_param( 'period' ),
			(bool) $request->get_param( 'force' )
		);

		if ( is_wp_error( $payload ) ) {
			$payload->add_data( array( 'status' => 500 ) );
			return $payload;
		}

		return rest_ensure_response( $payload );
	}
}
