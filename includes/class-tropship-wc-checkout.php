<?php
/**
 * Checkout: what TropShip's items need before they can be bought.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tropicana Wholesale delivers to mainland UK only, by DPD, who text the customer: so a basket with TropShip
 * items needs a mainland UK delivery address and a UK mobile number. Checked at checkout (the classic
 * one and the block one), so nobody pays for something that can't be sent.
 */
class TropShip_WC_Checkout {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'blocks' ), 10, 1 );
	}

	/**
	 * Same rule as TropShip's own: an 07 number, however it's written (+44 7…, 0044 7…, spaces, dashes).
	 *
	 * @param string $phone What the customer typed.
	 * @return bool
	 */
	public static function is_uk_mobile( $phone ) {
		$s = trim( preg_replace( '/\s+/', ' ', (string) $phone ) );
		if ( ! preg_match( '/^[0-9+ ().-]{10,30}$/', $s ) ) {
			return false;
		}
		$c = preg_replace( '/[\s().-]/', '', $s );
		$v = $c;
		if ( 0 === strpos( $c, '+44' ) ) {
			$v = '0' . preg_replace( '/^0/', '', substr( $c, 3 ) );
		} elseif ( 0 === strpos( $c, '0044' ) ) {
			$v = '0' . preg_replace( '/^0/', '', substr( $c, 4 ) );
		} elseif ( preg_match( '/^44[0-9]{10}$/', $c ) ) {
			$v = '0' . substr( $c, 2 );
		}
		return (bool) preg_match( '/^07([1-57-9][0-9]{8}|624[0-9]{6})$/', $v );
	}

	/**
	 * What's wrong with a delivery for TropShip's items, in the customer's words (never Tropicana Wholesale's name).
	 *
	 * @param string $country  Delivery country code.
	 * @param string $postcode Delivery postcode.
	 * @param array  $phones   The phone numbers given (delivery first).
	 * @return string '' if it's fine.
	 */
	public static function problem( $country, $postcode, $phones ) {
		$country  = strtoupper( trim( (string) $country ) );
		$postcode = strtoupper( preg_replace( '/\s+/', '', (string) $postcode ) );
		if ( '' !== $country && 'GB' !== $country ) {
			return __( 'Sorry, some items in your basket can only be delivered to mainland UK addresses.', 'tropship-for-woocommerce' );
		}
		if ( preg_match( '/^(JE|GY|IM)[0-9]/', $postcode ) ) {
			return __( 'Sorry, some items in your basket can\'t be delivered to the Channel Islands or the Isle of Man.', 'tropship-for-woocommerce' );
		}
		foreach ( (array) $phones as $phone ) {
			if ( self::is_uk_mobile( $phone ) ) {
				return '';
			}
		}
		return __( 'Please enter a UK mobile number as your phone number: the courier texts delivery updates to it.', 'tropship-for-woocommerce' );
	}

	/**
	 * Whether the basket has TropShip items.
	 *
	 * @return bool
	 */
	private static function cart_has_tropship() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( ! empty( $line['data'] ) && $line['data'] instanceof WC_Product && '' !== (string) $line['data']->get_meta( '_tropship_code' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The classic checkout.
	 *
	 * @param array    $data   The posted fields.
	 * @param WP_Error $errors Where problems go.
	 */
	public static function classic( $data, $errors ) {
		if ( ! TropShip_WC_API::connected() || ! self::cart_has_tropship() ) {
			return;
		}
		$elsewhere = ! empty( $data['ship_to_different_address'] );
		$country   = $elsewhere && ! empty( $data['shipping_country'] ) ? $data['shipping_country'] : ( isset( $data['billing_country'] ) ? $data['billing_country'] : '' );
		$postcode  = $elsewhere && ! empty( $data['shipping_postcode'] ) ? $data['shipping_postcode'] : ( isset( $data['billing_postcode'] ) ? $data['billing_postcode'] : '' );
		$problem   = self::problem(
			$country,
			$postcode,
			array(
				isset( $data['shipping_phone'] ) ? $data['shipping_phone'] : '',
				isset( $data['billing_phone'] ) ? $data['billing_phone'] : '',
			)
		);
		if ( '' !== $problem ) {
			$errors->add( 'tropship_delivery', $problem );
		}
	}

	/**
	 * The block checkout.
	 *
	 * @param WC_Order $order The order being made.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the delivery can't be made.
	 */
	public static function blocks( $order ) {
		if ( ! TropShip_WC_API::connected() || ! $order instanceof WC_Order || ! self::cart_has_tropship() ) {
			return;
		}
		$has_shipping = $order->has_shipping_address();
		$problem      = self::problem(
			$has_shipping ? $order->get_shipping_country() : $order->get_billing_country(),
			$has_shipping ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
			array(
				is_callable( array( $order, 'get_shipping_phone' ) ) ? $order->get_shipping_phone() : '',
				$order->get_billing_phone(),
			)
		);
		if ( '' !== $problem && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'tropship_delivery', esc_html( $problem ), 400 );
		}
	}
}
