<?php
/**
 * TropShip's two calls to the shop.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two routes, both only for TropShip, both signed with a key only this shop and TropShip can work out:
 *   POST /wp-json/tropship/v1/verify  proves this address is this shop's (answers a random challenge)
 *   POST /wp-json/tropship/v1/nudge   "there's something to fetch": the shop then fetches it itself
 * Neither takes any data from the caller or gives any of the shop's away.
 */
class TropShip_WC_REST {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * The routes.
	 */
	public static function routes() {
		register_rest_route(
			'tropship/v1',
			'/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify' ),
				'permission_callback' => array( __CLASS__, 'signed' ),
			)
		);
		register_rest_route(
			'tropship/v1',
			'/nudge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'nudge' ),
				'permission_callback' => array( __CLASS__, 'signed' ),
			)
		);
	}

	/**
	 * Whether a call really is TropShip's: an HMAC of "<time>.<body>" made with this shop's own key,
	 * no more than five minutes old.
	 *
	 * @param WP_REST_Request $request The call.
	 * @return bool
	 */
	public static function signed( $request ) {
		$key = TropShip_WC_API::nudge_key();
		$ts  = (string) $request->get_header( 'x_tropship_timestamp' );
		$sig = (string) $request->get_header( 'x_tropship_signature' );
		if ( '' === $key || '' === $sig || ! ctype_digit( $ts ) || abs( time() - (int) $ts ) > 300 ) {
			return false;
		}
		if ( ! hash_equals( hash_hmac( 'sha256', $ts . '.' . $request->get_body(), $key ), $sig ) ) {
			return false;
		}
		$body = json_decode( $request->get_body(), true );
		return is_array( $body ) && isset( $body['store'] ) && hash_equals( (string) get_option( 'tropship_wc_store_id' ), (string) $body['store'] );
	}

	/**
	 * Proves this address is this shop's.
	 *
	 * @param WP_REST_Request $request The call.
	 * @return WP_REST_Response
	 */
	public static function verify( $request ) {
		$body      = json_decode( $request->get_body(), true );
		$challenge = isset( $body['challenge'] ) && is_string( $body['challenge'] ) ? $body['challenge'] : '';
		return new WP_REST_Response( array( 'proof' => hash_hmac( 'sha256', 'verify:' . $challenge, TropShip_WC_API::nudge_key() ) ), 200 );
	}

	/**
	 * Fetches from TropShip now.
	 *
	 * @return WP_REST_Response
	 */
	public static function nudge() {
		$r = TropShip_WC_Sync::fetch( 18 );
		return new WP_REST_Response(
			array(
				'ok'   => true,
				'more' => ! empty( $r['more'] ),
			),
			200
		);
	}
}
