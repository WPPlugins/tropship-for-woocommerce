<?php
/**
 * The TropShip screen (WooCommerce → TropShip).
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * One screen with five tabs: Set-up, Products, Pricing & settings, Orders, Plan. The screen's script
 * talks to this class (admin-ajax, shop managers only, with a nonce), and this class talks to TropShip:
 * the shop's key never reaches the browser.
 */
class TropShip_WC_Admin {

	const PAGE = 'tropship-for-woocommerce';

	/**
	 * The only screens the "connect again" notice shows on.
	 */
	const NOTICE_SCREENS = array(
		'dashboard',
		'plugins',
		'woocommerce_page_wc-orders',
		'edit-shop_order',
		'edit-product',
		'woocommerce_page_wc-admin',
		'woocommerce_page_wc-settings',
	);

	/**
	 * What the screen may ask TropShip for: route => method.
	 *
	 * @var array
	 */
	private static $routes = array(
		'state'                 => 'POST',
		'verify-site'           => 'POST',
		'tropship'              => 'POST',
		'setup-test'            => 'POST',
		'settings'              => 'POST',
		'go-live'               => 'POST',
		'pause'                 => 'POST',
		'resync'                => 'POST',
		'brands'                => 'GET',
		'families'              => 'GET',
		'selection'             => 'POST',
		'plan/start'            => 'POST',
		'plan/portal'           => 'POST',
		'plan/refresh'          => 'POST',
		'orders'                => 'GET',
		'orders/send-again'     => 'POST',
		'orders/confirm-placed' => 'POST',
	);

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_tropship_wc_connect', array( __CLASS__, 'ajax_connect' ) );
		add_action( 'wp_ajax_tropship_wc_call', array( __CLASS__, 'ajax_call' ) );
		add_action( 'wp_ajax_tropship_wc_fetch', array( __CLASS__, 'ajax_fetch' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TROPSHIP_WC_FILE ), array( __CLASS__, 'plugin_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * The screen's address.
	 *
	 * @param string $tab A tab to open.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		return admin_url( 'admin.php?page=' . self::PAGE . ( $tab ? '&tab=' . rawurlencode( $tab ) : '' ) );
	}

	/**
	 * WooCommerce → TropShip.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'TropShip', 'tropship-for-woocommerce' ), __( 'TropShip', 'tropship-for-woocommerce' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * A "Set up" link beside the plugin in the Plugins list.
	 *
	 * @param array $links The plugin's links.
	 * @return array
	 */
	public static function plugin_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Set up', 'tropship-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Tells shop managers when the shop has to connect again. Only where it matters (the dashboard, the
	 * Plugins list and WooCommerce's own orders, products and settings screens), it can be closed, and it
	 * goes by itself once the shop is connected again.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! get_option( 'tropship_wc_needs_connect' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->id, self::NOTICE_SCREENS, true ) ) {
			return;
		}
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'TropShip for WooCommerce is no longer connected, so orders aren\'t being sent to Tropicana Wholesale.', 'tropship-for-woocommerce' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect it again', 'tropship-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Suggested wording for the shop's own privacy policy (Settings → Privacy → policy guide).
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'Some of our products are delivered straight to you by our supplier. When you order one, we pass your name, delivery address, email address and mobile number to TropShip (the service that places these orders for us) and to our supplier, Tropicana Wholesale, who pass them to the courier (DPD) so your parcel can be delivered and you can be sent delivery updates. TropShip keeps these details for up to 120 days.', 'tropship-for-woocommerce' ) . '</p>';
		wp_add_privacy_policy_content( __( 'TropShip for WooCommerce', 'tropship-for-woocommerce' ), wp_kses_post( $text ) );
	}

	/**
	 * The screen's script and styles (on the TropShip screen only).
	 *
	 * @param string $hook The admin page.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'tropship-wc-admin', TROPSHIP_WC_URL . 'assets/admin.css', array(), TROPSHIP_WC_VERSION );
		wp_enqueue_script( 'tropship-wc-admin', TROPSHIP_WC_URL . 'assets/admin.js', array( 'wp-i18n' ), TROPSHIP_WC_VERSION, true );
		wp_set_script_translations( 'tropship-wc-admin', 'tropship-for-woocommerce' );
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which tab to open.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup';
		wp_localize_script(
			'tropship-wc-admin',
			'tropshipWC',
			array(
				'ajax'         => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'tropship_wc' ),
				'connected'    => TropShip_WC_API::connected() && ! get_option( 'tropship_wc_needs_connect' ),
				'tab'          => $tab,
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says the owner is back from Stripe's page.
				'planDone'     => isset( $_GET['tropship_plan'] ),
				'pageUrl'      => self::url(),
				'orderUrl'     => $hpos ? admin_url( 'admin.php?page=wc-orders&action=edit&id=' ) : admin_url( 'post.php?action=edit&post=' ),
				'productsUrl'  => admin_url( 'edit.php?post_type=product' ),
				'checkoutUrl'  => admin_url( 'admin.php?page=wc-settings&tab=advanced' ),
				'shippingUrl'  => admin_url( 'admin.php?page=wc-settings&tab=shipping' ),
				'generalUrl'   => admin_url( 'admin.php?page=wc-settings' ),
				'siteUrl'      => home_url(),
				'email'        => wp_get_current_user()->user_email,
				'termsUrl'     => 'https://tropshipconnect.co.uk/woocommerce/terms',
				'privacyUrl'   => 'https://tropshipconnect.co.uk/woocommerce/privacy',
				'tropicanaUrl' => 'https://www.tropicanawholesale.com/',
			)
		);
	}

	/**
	 * The screen itself: the script fills it in.
	 */
	public static function render() {
		echo '<div class="wrap tropship-wc"><h1>' . esc_html__( 'TropShip', 'tropship-for-woocommerce' ) . '</h1>';
		echo '<div id="tropship-wc-app"><p>' . esc_html__( 'Loading…', 'tropship-for-woocommerce' ) . '</p></div>';
		echo '<noscript><p>' . esc_html__( 'This screen needs JavaScript.', 'tropship-for-woocommerce' ) . '</p></noscript></div>';
	}

	/**
	 * Only shop managers (each request's nonce is checked first, where the request is handled).
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You don\'t have permission to do this.', 'tropship-for-woocommerce' ) ), 403 );
		}
	}

	/**
	 * Sends a reply from TropShip (or its error) back to the screen.
	 *
	 * @param array|WP_Error $res The reply.
	 */
	private static function send( $res ) {
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			wp_send_json_error(
				array(
					'message'   => $res->get_error_message(),
					'reconnect' => is_array( $data ) && isset( $data['status'] ) && 401 === $data['status'],
				)
			);
		}
		wp_send_json_success( $res );
	}

	/**
	 * "Connect this shop to TropShip".
	 */
	public static function ajax_connect() {
		check_ajax_referer( 'tropship_wc', 'nonce' );
		self::guard();
		$res = TropShip_WC_API::connect();
		if ( is_wp_error( $res ) ) {
			self::send( $res );
		}
		TropShip_WC_Sync::ensure_scheduled();
		self::send( TropShip_WC_API::request( 'POST', '/state', array( 'facts' => TropShip_WC_API::facts() ) ) );
	}

	/**
	 * One of the screen's questions for TropShip, passed on with the shop's key.
	 */
	public static function ajax_call() {
		check_ajax_referer( 'tropship_wc', 'nonce' );
		self::guard();
		$route = isset( $_POST['route'] ) ? sanitize_text_field( wp_unslash( $_POST['route'] ) ) : '';
		if ( ! isset( self::$routes[ $route ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown request.', 'tropship-for-woocommerce' ) ), 400 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded and passed on as data; TropShip checks every field.
		$payload = isset( $_POST['payload'] ) ? json_decode( wp_unslash( $_POST['payload'] ), true ) : array();
		$payload = is_array( $payload ) ? $payload : array();
		$method  = self::$routes[ $route ];
		$path    = '/' . $route;
		if ( 'GET' === $method ) {
			$query = array();
			foreach ( array( 'brand', 'search', 'offset', 'limit' ) as $k ) {
				if ( isset( $payload[ $k ] ) && '' !== $payload[ $k ] ) {
					$query[ $k ] = sanitize_text_field( (string) $payload[ $k ] );
				}
			}
			$path   .= $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '';
			$payload = null;
		} elseif ( 'state' === $route ) {
			$payload = array( 'facts' => TropShip_WC_API::facts() );
		} elseif ( 'plan/start' === $route || 'plan/portal' === $route ) {
			$payload = array( 'return_url' => self::url( 'plan' ) );
		}
		self::send( TropShip_WC_API::request( $method, $path, $payload, 45 ) );
	}

	/**
	 * "Update my shop now": one round of fetching (the screen asks again while there's more).
	 */
	public static function ajax_fetch() {
		check_ajax_referer( 'tropship_wc', 'nonce' );
		self::guard();
		wp_send_json_success( TropShip_WC_Sync::fetch( 15 ) );
	}
}
