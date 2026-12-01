<?php
/**
 * Orders: handing a paid order's Tropicana Wholesale items to TropShip, and writing what happened into the order.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * A paid order's TropShip items are sent to TropShip (which sends them to Tropicana Wholesale with the shop's own
 * TropShip login). Everything is done through WooCommerce's order objects, so it works with either way
 * WooCommerce stores orders.
 */
class TropShip_WC_Orders {

	/**
	 * Orders to hand over once this request has answered: order ID => "send" or "cancel".
	 *
	 * @var array
	 */
	private static $after = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'mark_line' ), 10, 4 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_changed' ), 20, 3 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refunded' ), 20, 1 );
		add_action( 'shutdown', array( __CLASS__, 'after_response' ), 5 );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'actions' ), 20, 2 );
		add_action( 'woocommerce_order_action_tropship_wc_send', array( __CLASS__, 'action_send' ) );
		add_action( 'woocommerce_order_action_tropship_wc_placed', array( __CLASS__, 'action_placed' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ), 30 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'erased' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hidden_meta' ) );
	}

	/**
	 * Remembers Tropicana Wholesale's product code on the order line itself, as it was when the customer bought it.
	 *
	 * @param WC_Order_Item_Product $item          The line.
	 * @param string                $cart_item_key Unused.
	 * @param array                 $values        The cart line.
	 */
	public static function mark_line( $item, $cart_item_key, $values ) {
		unset( $cart_item_key );
		$product = isset( $values['data'] ) && $values['data'] instanceof WC_Product ? $values['data'] : $item->get_product();
		$code    = $product ? (string) $product->get_meta( '_tropship_code' ) : '';
		if ( '' !== $code ) {
			$item->update_meta_data( '_tropship_code', $code );
		}
	}

	/**
	 * Keeps the code out of the order screen's line details (it's the SKU anyway).
	 *
	 * @param array $keys Hidden keys.
	 * @return array
	 */
	public static function hidden_meta( $keys ) {
		$keys[] = '_tropship_code';
		return $keys;
	}

	/**
	 * The order's Tropicana Wholesale lines: product code, how many are still wanted (bought less refunded), and the name.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function lines( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$code = (string) $item->get_meta( '_tropship_code' );
			if ( '' === $code ) {
				// (an order made in the admin, say: the line wasn't marked at checkout)
				$product = $item->get_product();
				$code    = $product ? (string) $product->get_meta( '_tropship_code' ) : '';
				if ( '' === $code ) {
					continue;
				}
				$item->update_meta_data( '_tropship_code', $code );
				$item->save();
			}
			$qty     = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item->get_id() );
			$lines[] = array(
				'product_code' => $code,
				'quantity'     => max( 0, $qty ),
				'name'         => $item->get_name(),
			);
		}
		return $lines;
	}

	/**
	 * Whether everything on the order that needs delivering is TropShip's.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function all_tropship( $order ) {
		$any = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( '' !== (string) $item->get_meta( '_tropship_code' ) ) {
				$any = true;
				continue;
			}
			$product = $item->get_product();
			if ( ! $product || $product->needs_shipping() ) {
				return false;
			}
		}
		return $any;
	}

	/**
	 * An order was paid (it became "processing" or "completed").
	 *
	 * @param int $order_id The order.
	 */
	public static function paid( $order_id ) {
		if ( TropShip_WC_API::connected() ) {
			self::$after[ (int) $order_id ] = 'send';
		}
	}

	/**
	 * An order stopped being paid (cancelled, refunded, failed, put on hold): it mustn't go to Tropicana Wholesale.
	 *
	 * @param int    $order_id The order.
	 * @param string $from     Its status before.
	 * @param string $to       Its status now.
	 */
	public static function status_changed( $order_id, $from, $to ) {
		$paid = wc_get_is_paid_statuses();
		if ( TropShip_WC_API::connected() && in_array( $from, $paid, true ) && ! in_array( $to, $paid, true ) ) {
			self::$after[ (int) $order_id ] = 'cancel';
		}
	}

	/**
	 * Part of an order was refunded: what's left of its Tropicana Wholesale items is what goes.
	 *
	 * @param int $order_id The order.
	 */
	public static function refunded( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && TropShip_WC_API::connected() && $order->get_meta( '_tropship_reference' ) && $order->is_paid() && ! isset( self::$after[ (int) $order_id ] ) ) {
			self::$after[ (int) $order_id ] = 'send';
		}
	}

	/**
	 * Hands this request's orders to TropShip, once the customer has their answer (so checkout never
	 * waits for it). One that can't be handed over now is kept and tried again within minutes.
	 */
	public static function after_response() {
		if ( ! self::$after ) {
			return;
		}
		$todo        = self::$after;
		self::$after = array();
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		foreach ( $todo as $order_id => $what ) {
			self::hand_over( $order_id, $what );
		}
	}

	/**
	 * Sends (or cancels) one order with TropShip; kept for later if TropShip can't be reached.
	 *
	 * @param int    $order_id The order.
	 * @param string $what     "send" or "cancel".
	 * @param bool   $manual   The owner pressed "Send to TropShip" themselves.
	 * @return true|WP_Error
	 */
	public static function hand_over( $order_id, $what, $manual = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			self::forget( $order_id );
			return true;
		}
		$known = '' !== (string) $order->get_meta( '_tropship_reference' );
		if ( 'cancel' === $what ) {
			if ( ! $known ) {
				self::forget( $order_id );
				return true;
			}
			$res = TropShip_WC_API::request( 'POST', '/orders/cancel', array( 'wc_order_id' => (int) $order_id ) );
		} else {
			$lines   = self::lines( $order );
			$wanted  = array_filter(
				$lines,
				static function ( $l ) {
					return $l['quantity'] > 0;
				}
			);
			if ( ! $lines || ( ! $wanted && ! $known ) ) {
				self::forget( $order_id );
				return true; // nothing of TropShip's on it
			}
			$shipping = $order->has_shipping_address()
				? array(
					'first_name' => $order->get_shipping_first_name(),
					'last_name'  => $order->get_shipping_last_name(),
					'company'    => $order->get_shipping_company(),
					'address_1'  => $order->get_shipping_address_1(),
					'address_2'  => $order->get_shipping_address_2(),
					'city'       => $order->get_shipping_city(),
					'state'      => $order->get_shipping_state(),
					'postcode'   => $order->get_shipping_postcode(),
					'country'    => $order->get_shipping_country(),
					'phone'      => is_callable( array( $order, 'get_shipping_phone' ) ) ? $order->get_shipping_phone() : '',
				)
				: array(
					'first_name' => $order->get_billing_first_name(),
					'last_name'  => $order->get_billing_last_name(),
					'company'    => $order->get_billing_company(),
					'address_1'  => $order->get_billing_address_1(),
					'address_2'  => $order->get_billing_address_2(),
					'city'       => $order->get_billing_city(),
					'state'      => $order->get_billing_state(),
					'postcode'   => $order->get_billing_postcode(),
					'country'    => $order->get_billing_country(),
					'phone'      => $order->get_billing_phone(),
				);
			$res      = TropShip_WC_API::request(
				'POST',
				'/orders',
				array(
					'wc_order_id'   => (int) $order_id,
					'number'        => (string) $order->get_order_number(),
					'items'         => array_values( $lines ),
					'shipping'      => $shipping,
					'billing_phone' => $order->get_billing_phone(),
					'email'         => $order->get_billing_email(),
					'manual'        => (bool) $manual,
				)
			);
		}
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && $data['status'] >= 400 && $data['status'] < 500 && 401 !== $data['status'] && 409 !== $data['status'] ) {
				// TropShip understood and said no (an item it doesn't list, say): told once, not tried again.
				self::forget( $order_id );
				$order->add_order_note( sprintf( /* translators: %s: the reason */ __( 'TropShip: this order wasn\'t taken. %s', 'tropship-for-woocommerce' ), $res->get_error_message() ) );
				return $res;
			}
			self::remember( $order_id, $what );
			return $res;
		}
		self::forget( $order_id );
		if ( ! empty( $res['order'] ) && is_array( $res['order'] ) ) {
			self::write_news( $order, $res['order'] );
			if ( in_array( $res['order']['status'], array( 'received', 'sending' ), true ) ) {
				TropShip_WC_Sync::fetch_soon( 60 ); // Tropicana Wholesale's answer will be there in a moment
			}
		}
		return true;
	}

	/**
	 * Keeps an order that couldn't be handed over, to try again.
	 *
	 * @param int    $order_id The order.
	 * @param string $what     "send" or "cancel".
	 */
	private static function remember( $order_id, $what ) {
		$waiting = get_option( 'tropship_wc_orders_waiting', array() );
		$waiting = is_array( $waiting ) ? $waiting : array();
		$waiting[ (int) $order_id ] = $what;
		update_option( 'tropship_wc_orders_waiting', $waiting, false );
		TropShip_WC_Sync::fetch_soon( 120 );
	}

	/**
	 * Drops an order from the try-again list.
	 *
	 * @param int $order_id The order.
	 */
	private static function forget( $order_id ) {
		$waiting = get_option( 'tropship_wc_orders_waiting', array() );
		if ( is_array( $waiting ) && isset( $waiting[ (int) $order_id ] ) ) {
			unset( $waiting[ (int) $order_id ] );
			update_option( 'tropship_wc_orders_waiting', $waiting, false );
		}
	}

	/**
	 * Tries the orders that couldn't be handed over earlier.
	 */
	public static function retry_waiting() {
		$waiting = get_option( 'tropship_wc_orders_waiting', array() );
		if ( ! is_array( $waiting ) ) {
			return;
		}
		foreach ( array_slice( $waiting, 0, 20, true ) as $order_id => $what ) {
			self::hand_over( (int) $order_id, 'cancel' === $what ? 'cancel' : 'send' );
		}
	}

	/**
	 * Writes TropShip's news about an order into the order: its TropShip box, a note when something
	 * changed, and (if the shop asked for it) "completed" once Tropicana Wholesale has taken every item on it.
	 *
	 * @param WC_Order $order The order.
	 * @param array    $news  status, mode, hold_reason, message, request_id, reference, seq, waiting, auto_complete.
	 */
	public static function write_news( $order, $news ) {
		$seq = isset( $news['seq'] ) ? (int) $news['seq'] : 0;
		if ( $seq && (int) $order->get_meta( '_tropship_seq' ) >= $seq ) {
			return;
		}
		$status  = isset( $news['status'] ) ? (string) $news['status'] : '';
		$mode    = isset( $news['mode'] ) ? (string) $news['mode'] : 'live';
		$request = isset( $news['request_id'] ) ? (string) $news['request_id'] : '';
		$message = isset( $news['message'] ) ? (string) $news['message'] : '';
		$hold    = isset( $news['hold_reason'] ) ? (string) $news['hold_reason'] : '';
		$waiting = isset( $news['waiting'] ) ? (string) $news['waiting'] : '';
		$before  = $order->get_meta( '_tropship_status' ) . '|' . $order->get_meta( '_tropship_message' );

		$order->update_meta_data( '_tropship_status', $status );
		$order->update_meta_data( '_tropship_mode', $mode );
		$order->update_meta_data( '_tropship_reference', isset( $news['reference'] ) ? (string) $news['reference'] : '' );
		$order->update_meta_data( '_tropship_request_id', $request );
		$order->update_meta_data( '_tropship_message', '' !== $hold ? $hold : ( '' !== $waiting ? $waiting : $message ) );
		if ( $seq ) {
			$order->update_meta_data( '_tropship_seq', $seq );
		}
		$order->save();

		$after = $status . '|' . $order->get_meta( '_tropship_message' );
		if ( $after !== $before ) {
			$note = self::note( $status, $mode, $request, $order->get_meta( '_tropship_message' ) );
			if ( $note ) {
				$order->add_order_note( $note );
			}
		}
		if ( 'sent' === $status && 'live' === $mode && ! empty( $news['auto_complete'] ) && $order->has_status( 'processing' ) && self::all_tropship( $order ) ) {
			$order->update_status( 'completed', __( 'TropShip: every item on this order is on its way from Tropicana Wholesale.', 'tropship-for-woocommerce' ) );
		}
	}

	/**
	 * The private note for a piece of news.
	 *
	 * @param string $status  TropShip's status.
	 * @param string $mode    live or test.
	 * @param string $request Tropicana Wholesale's request number.
	 * @param string $message What TropShip said.
	 * @return string
	 */
	private static function note( $status, $mode, $request, $message ) {
		switch ( $status ) {
			case 'sent':
				if ( 'test' === $mode ) {
					return __( 'TropShip (test): Tropicana Wholesale checked this order\'s TropShip items. Nothing was ordered.', 'tropship-for-woocommerce' );
				}
				/* translators: %s: Tropicana Wholesale's request number */
				return sprintf( __( 'TropShip: sent to Tropicana Wholesale (TropShip request %s). Tropicana Wholesale delivers by DPD next working day, and DPD texts the customer.', 'tropship-for-woocommerce' ), $request ? $request : '–' );
			case 'rejected':
				/* translators: %s: the reason */
				return sprintf( __( 'TropShip: not sent to Tropicana Wholesale. %s', 'tropship-for-woocommerce' ), $message );
			case 'needs_check':
				/* translators: %s: what happened */
				return sprintf( __( 'TropShip: please check this order. %s Then choose "TropShip: it was placed" or "TropShip: send to TropShip" in the order actions.', 'tropship-for-woocommerce' ), $message );
			case 'cancelled':
				/* translators: %s: the reason */
				return sprintf( __( 'TropShip: %s', 'tropship-for-woocommerce' ), $message ? $message : __( 'this order won\'t be sent to Tropicana Wholesale.', 'tropship-for-woocommerce' ) );
			case 'received':
				/* translators: %s: why it's waiting */
				return '' !== $message ? sprintf( __( 'TropShip: waiting to go to Tropicana Wholesale. %s', 'tropship-for-woocommerce' ), $message ) : '';
		}
		return '';
	}

	/**
	 * TropShip's status for an order, in words.
	 *
	 * @param string $status TropShip's status.
	 * @param string $mode   live or test.
	 * @return string
	 */
	public static function status_label( $status, $mode = 'live' ) {
		switch ( $status ) {
			case 'sent':
				return 'test' === $mode ? __( 'Checked by Tropicana Wholesale (test)', 'tropship-for-woocommerce' ) : __( 'Sent to Tropicana Wholesale', 'tropship-for-woocommerce' );
			case 'rejected':
				return __( 'Not sent', 'tropship-for-woocommerce' );
			case 'needs_check':
				return __( 'Please check', 'tropship-for-woocommerce' );
			case 'cancelled':
				return __( 'Won\'t be sent', 'tropship-for-woocommerce' );
			case 'received':
			case 'sending':
				return __( 'Waiting to go', 'tropship-for-woocommerce' );
		}
		return __( 'Not sent yet', 'tropship-for-woocommerce' );
	}

	/**
	 * The order screen's actions for an order with TropShip items.
	 *
	 * @param array         $actions The actions.
	 * @param WC_Order|null $order   The order (older WooCommerce passes none).
	 * @return array
	 */
	public static function actions( $actions, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			global $theorder;
			$order = $theorder instanceof WC_Order ? $theorder : null;
		}
		if ( ! $order || ! TropShip_WC_API::connected() || ! self::lines( $order ) ) {
			return $actions;
		}
		$status = (string) $order->get_meta( '_tropship_status' );
		if ( 'sent' !== $status ) {
			$actions['tropship_wc_send'] = 'needs_check' === $status
				? __( 'TropShip: it wasn\'t placed, send it again', 'tropship-for-woocommerce' )
				: __( 'TropShip: send to TropShip', 'tropship-for-woocommerce' );
		}
		if ( 'needs_check' === $status ) {
			$actions['tropship_wc_placed'] = __( 'TropShip: it was placed', 'tropship-for-woocommerce' );
		}
		return $actions;
	}

	/**
	 * "Send to TropShip" / "It wasn't placed, send it again".
	 *
	 * @param WC_Order $order The order.
	 */
	public static function action_send( $order ) {
		$status = (string) $order->get_meta( '_tropship_status' );
		$hold   = (string) $order->get_meta( '_tropship_message' );
		if ( ! $order->is_paid() ) {
			$order->add_order_note( __( 'TropShip: only a paid order (processing or completed) can be sent.', 'tropship-for-woocommerce' ) );
			return;
		}
		if ( 'needs_check' === $status || ( 'received' === $status && '' !== $hold && 'Waiting for you to send it' !== $hold ) ) {
			$res = TropShip_WC_API::request( 'POST', '/orders/send-again', array( 'wc_order_id' => $order->get_id() ) );
			if ( ! is_wp_error( $res ) && ! empty( $res['order'] ) ) {
				self::write_news( $order, $res['order'] );
				TropShip_WC_Sync::fetch_soon( 60 );
			}
		} else {
			$res = self::hand_over( $order->get_id(), 'send', true );
		}
		if ( is_wp_error( $res ) ) {
			/* translators: %s: the reason */
			$order->add_order_note( sprintf( __( 'TropShip: couldn\'t send this order. %s', 'tropship-for-woocommerce' ), $res->get_error_message() ) );
		}
	}

	/**
	 * "It was placed" (the owner found it in their TropShip orders on Tropicana Wholesale's site).
	 *
	 * @param WC_Order $order The order.
	 */
	public static function action_placed( $order ) {
		$res = TropShip_WC_API::request( 'POST', '/orders/confirm-placed', array( 'wc_order_id' => $order->get_id() ) );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: the reason */
			$order->add_order_note( sprintf( __( 'TropShip: %s', 'tropship-for-woocommerce' ), $res->get_error_message() ) );
		} elseif ( ! empty( $res['order'] ) ) {
			self::write_news( $order, $res['order'] );
		}
	}

	/**
	 * Before an order that has waited goes to Tropicana Wholesale, TropShip asks: is it still paid, with the same items?
	 *
	 * @param int $order_id The order.
	 * @return array wc_order_id, ok, reason.
	 */
	public static function still_wanted( $order_id ) {
		$order = wc_get_order( $order_id );
		$ack   = array(
			'wc_order_id' => (int) $order_id,
			'ok'          => false,
		);
		if ( ! $order ) {
			$ack['reason'] = 'The order no longer exists in WooCommerce, so it wasn\'t sent to Tropicana Wholesale.';
			return $ack;
		}
		if ( ! $order->is_paid() ) {
			/* translators: %s: the order's status */
			$ack['reason'] = sprintf( 'The order is "%s" in WooCommerce, so it wasn\'t sent to Tropicana Wholesale.', wc_get_order_status_name( $order->get_status() ) );
			return $ack;
		}
		// (what's on it now is what goes: a part refund since it came in is passed on first)
		$res = self::hand_over( $order_id, 'send' );
		$ack['ok'] = ! is_wp_error( $res );
		return $ack;
	}

	/**
	 * The TropShip box on the order screen.
	 */
	public static function meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'tropship-wc-order', __( 'TropShip', 'tropship-for-woocommerce' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'default' );
		}
	}

	/**
	 * What the box shows.
	 *
	 * @param WP_Post|WC_Order $post_or_order The order being edited.
	 */
	public static function render_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order || ! self::lines( $order ) ) {
			echo '<p>' . esc_html__( 'Nothing on this order is a TropShip product.', 'tropship-for-woocommerce' ) . '</p>';
			return;
		}
		$status  = (string) $order->get_meta( '_tropship_status' );
		$mode    = (string) $order->get_meta( '_tropship_mode' );
		$request = (string) $order->get_meta( '_tropship_request_id' );
		$ref     = (string) $order->get_meta( '_tropship_reference' );
		$message = (string) $order->get_meta( '_tropship_message' );
		echo '<p><strong>' . esc_html( self::status_label( $status, $mode ) ) . '</strong></p>';
		if ( '' !== $request ) {
			/* translators: %s: Tropicana Wholesale's request number */
			echo '<p>' . esc_html( sprintf( __( 'TropShip request: %s', 'tropship-for-woocommerce' ), $request ) ) . '</p>';
		}
		if ( '' !== $ref ) {
			/* translators: %s: the reference Tropicana Wholesale sees */
			echo '<p>' . esc_html( sprintf( __( 'Reference: %s', 'tropship-for-woocommerce' ), $ref ) ) . '</p>';
		}
		if ( '' !== $message && 'sent' !== $status ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
		if ( '' === $status ) {
			echo '<p>' . esc_html__( 'Its TropShip items go to Tropicana Wholesale once the order is paid (processing).', 'tropship-for-woocommerce' ) . '</p>';
		} elseif ( 'sent' !== $status ) {
			echo '<p class="description">' . esc_html__( 'To send it, use "Order actions" above.', 'tropship-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * WooCommerce erased an order's personal data (the shop's privacy tools): TropShip's copy of the
	 * delivery details goes too.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function erased( $order ) {
		if ( $order instanceof WC_Order && TropShip_WC_API::connected() && $order->get_meta( '_tropship_reference' ) ) {
			TropShip_WC_API::request( 'POST', '/orders/redact', array( 'wc_order_id' => $order->get_id() ), 10 );
		}
	}
}
