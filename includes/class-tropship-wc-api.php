<?php
/**
 * Talks to the TropShip service (the only outside service this plugin uses; see readme.txt).
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The connection to TropShip: this shop's ID and key, and the calls made with them.
 */
class TropShip_WC_API {

	const DEFAULT_URL = 'https://dmvxfoepsoobrpdmburt.supabase.co/functions/v1/tropship-woo';

	/**
	 * Where the TropShip service is. (TROPSHIP_WC_API_URL in wp-config.php is for testing against a copy of it.)
	 *
	 * @return string
	 */
	public static function base() {
		$url = defined( 'TROPSHIP_WC_API_URL' ) && TROPSHIP_WC_API_URL ? TROPSHIP_WC_API_URL : self::DEFAULT_URL;
		return untrailingslashit( $url );
	}

	/**
	 * Whether this shop has connected to TropShip.
	 *
	 * @return bool
	 */
	public static function connected() {
		return (bool) get_option( 'tropship_wc_store_id' ) && (bool) get_option( 'tropship_wc_key' );
	}

	/**
	 * What signs TropShip's calls to this shop. Worked out from the key, so it's never sent anywhere.
	 *
	 * @return string
	 */
	public static function nudge_key() {
		$key = (string) get_option( 'tropship_wc_key' );
		return '' === $key ? '' : hash( 'sha256', 'nudge:' . $key );
	}

	/**
	 * What TropShip needs to know about the shop: its currency, whether its prices include VAT, whether
	 * checkout asks for a phone number, whether it ships to the UK, and its versions.
	 *
	 * @return array
	 */
	public static function facts() {
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_shipping_countries() : array();
		return array(
			'currency'           => get_woocommerce_currency(),
			// A shop that doesn't use WooCommerce's taxes charges what its prices say, so those include the VAT it pays Tropicana Wholesale.
			'prices_include_tax' => ! wc_tax_enabled() || wc_prices_include_tax(),
			'phone_field'        => (string) get_option( 'woocommerce_checkout_phone_field', 'required' ),
			'ships_to_uk'        => is_array( $countries ) && array_key_exists( 'GB', $countries ),
			'wc_version'         => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'wp_version'         => get_bloginfo( 'version' ),
			'plugin_version'     => TROPSHIP_WC_VERSION,
			'site_name'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'admin_url'          => admin_url( 'admin.php?page=tropship-for-woocommerce' ),
		);
	}

	/**
	 * A call to TropShip.
	 *
	 * @param string     $method  GET or POST.
	 * @param string     $path    The route, e.g. "/state".
	 * @param array|null $body    What to send (POST).
	 * @param int        $timeout Seconds to wait.
	 * @param bool       $signed  False for the one call made before the shop has a key (connecting).
	 * @return array|WP_Error The reply, or an error with a message meant for the shop's owner.
	 */
	public static function request( $method, $path, $body = null, $timeout = 20, $signed = true ) {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		if ( $signed ) {
			if ( ! self::connected() ) {
				return new WP_Error( 'tropship_not_connected', __( 'This shop isn\'t connected to TropShip yet.', 'tropship-for-woocommerce' ) );
			}
			$headers['Authorization'] = 'Bearer ' . get_option( 'tropship_wc_store_id' ) . '.' . get_option( 'tropship_wc_key' );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => $headers,
			'user-agent'  => 'TropShip-for-WooCommerce/' . TROPSHIP_WC_VERSION . '; ' . home_url(),
		);
		if ( 'POST' === $method ) {
			// (an empty PHP array would go as "[]": TropShip always expects an object)
			$args['body'] = wp_json_encode( empty( $body ) ? new stdClass() : $body );
		}
		$res = wp_remote_request( self::base() . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'tropship_unreachable', __( 'Couldn\'t reach TropShip. Check your connection and try again.', 'tropship-for-woocommerce' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		if ( 401 === $code && $signed ) {
			// The key no longer opens this shop (the plugin was deleted and put back, say): it has to connect again.
			update_option( 'tropship_wc_needs_connect', 1, false );
		}
		if ( $code < 200 || $code >= 300 ) {
			$message = isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : __( 'Something went wrong. Please try again.', 'tropship-for-woocommerce' );
			return new WP_Error( 'tropship_' . $code, $message, array( 'status' => $code ) );
		}
		return $data;
	}

	/**
	 * Connects this shop to TropShip: it's given an ID and a key, kept in this shop's database and
	 * nowhere else, then asked to prove this address is its own.
	 *
	 * @return true|WP_Error
	 */
	public static function connect() {
		$user = wp_get_current_user();
		$res  = self::request(
			'POST',
			'/register',
			array(
				'site_url'  => home_url(),
				'rest_url'  => rest_url( 'tropship/v1' ),
				'site_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'email'     => $user && $user->user_email ? $user->user_email : get_option( 'admin_email' ),
				'facts'     => self::facts(),
			),
			20,
			false
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['store_id'] ) || empty( $res['key'] ) ) {
			return new WP_Error( 'tropship_bad_reply', __( 'TropShip\'s reply couldn\'t be read. Please try again.', 'tropship-for-woocommerce' ) );
		}
		update_option( 'tropship_wc_store_id', sanitize_text_field( $res['store_id'] ), false );
		update_option( 'tropship_wc_key', sanitize_text_field( $res['key'] ), false );
		delete_option( 'tropship_wc_needs_connect' );
		// Now that the key is saved, TropShip can check this address really is this shop's.
		self::request( 'POST', '/verify-site', array(), 20 );
		return true;
	}
}
