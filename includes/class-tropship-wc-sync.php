<?php
/**
 * Fetching from TropShip: products to write, stock that changed, news about orders.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The shop always asks TropShip, never the other way round: TropShip's only call to the shop says
 * "there's something to fetch" (see TropShip_WC_REST). A fetch also runs every hour by itself, and
 * a minute or two after anything that's waiting on an answer.
 */
class TropShip_WC_Sync {

	const CRON = 'tropship_wc_fetch';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Keeps the hourly fetch scheduled while the shop is connected.
	 */
	public static function ensure_scheduled() {
		if ( TropShip_WC_API::connected() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON );
		}
	}

	/**
	 * The scheduled fetch.
	 */
	public static function cron() {
		if ( TropShip_WC_API::connected() ) {
			self::fetch( 40 );
		}
	}

	/**
	 * Asks for another fetch shortly (Tropicana Wholesale's answer about an order, the rest of a long list of products).
	 *
	 * @param int $seconds How soon.
	 */
	public static function fetch_soon( $seconds = 60 ) {
		$when = time() + max( 30, (int) $seconds );
		$next = wp_next_scheduled( self::CRON . '_soon' );
		if ( ! $next || $next > $when + 30 ) {
			wp_schedule_single_event( $when, self::CRON . '_soon' );
		}
	}

	/**
	 * Something TropShip should hear about a product (binned or restored), sent with the next fetch.
	 *
	 * @param string $what   "removed" or "restored".
	 * @param string $family Tropicana Wholesale's family ID.
	 */
	public static function tell_later( $what, $family ) {
		$list = get_option( 'tropship_wc_to_tell', array() );
		$list = is_array( $list ) ? $list : array();
		$list[ $family ] = $what;
		update_option( 'tropship_wc_to_tell', $list, false );
		self::fetch_soon( 30 );
	}

	/**
	 * Tells TropShip about products the owner binned or restored.
	 */
	private static function tell() {
		$list = get_option( 'tropship_wc_to_tell', array() );
		if ( ! is_array( $list ) || ! $list ) {
			return;
		}
		foreach ( $list as $family => $what ) {
			$res = 'restored' === $what
				? TropShip_WC_API::request( 'POST', '/selection', array( 'include' => array( $family ) ) )
				: TropShip_WC_API::request( 'POST', '/product-removed', array( 'family_id' => $family ) );
			$data = is_wp_error( $res ) ? $res->get_error_data() : null;
			// (kept for next time only if TropShip couldn't be reached; a "no" is final)
			if ( ! is_wp_error( $res ) || ( is_array( $data ) && isset( $data['status'] ) && $data['status'] >= 400 && $data['status'] < 500 ) ) {
				unset( $list[ $family ] );
			}
		}
		update_option( 'tropship_wc_to_tell', $list, false );
	}

	/**
	 * Only one fetch runs at a time.
	 *
	 * @return bool Whether this one may run.
	 */
	private static function lock() {
		$now  = time();
		$held = (int) get_option( 'tropship_wc_fetching', 0 );
		if ( $held && $held > $now - 180 ) {
			return false;
		}
		if ( $held ) {
			delete_option( 'tropship_wc_fetching' );
		}
		return add_option( 'tropship_wc_fetching', $now, '', false );
	}

	/**
	 * Fetches from TropShip and writes what comes, a batch at a time, until there's nothing more or the
	 * time is up (the rest follows in the next fetch).
	 *
	 * @param int $seconds How long this fetch may take.
	 * @return array ok, more (there's more to fetch), and how much is waiting.
	 */
	public static function fetch( $seconds = 20 ) {
		$result = array(
			'ok'      => true,
			'more'    => false,
			'waiting' => array(
				'products' => 0,
				'stock'    => 0,
				'photos'   => 0,
			),
		);
		if ( ! TropShip_WC_API::connected() ) {
			return $result;
		}
		if ( ! self::lock() ) {
			$result['more'] = true;
			return $result;
		}
		$started  = microtime( true );
		$deadline = $started + max( 5, (int) $seconds );
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( (int) $seconds + 60 );
		}

		self::tell();
		TropShip_WC_Orders::retry_waiting();

		$acks  = array( 'facts' => TropShip_WC_API::facts() );
		$more  = false;
		$error = null;
		do {
			$res = TropShip_WC_API::request( 'POST', '/pull', $acks + array( 'limit' => 5 ), 30 );
			if ( is_wp_error( $res ) ) {
				$error = $res;
				$acks  = array();
				break;
			}
			$acks = array();
			$work = false;
			update_option( 'tropship_wc_selling', empty( $res['selling'] ) ? 0 : 1, false );
			$more = ! empty( $res['more'] );
			if ( isset( $res['waiting'] ) && is_array( $res['waiting'] ) ) {
				$result['waiting']['products'] = (int) ( isset( $res['waiting']['products'] ) ? $res['waiting']['products'] : 0 );
				$result['waiting']['stock']    = (int) ( isset( $res['waiting']['stock'] ) ? $res['waiting']['stock'] : 0 );
			}
			foreach ( (array) ( isset( $res['products'] ) ? $res['products'] : array() ) as $doc ) {
				$work               = true;
				$acks['products'][] = TropShip_WC_Products::apply( $doc );
				--$result['waiting']['products'];
				if ( microtime( true ) >= $deadline ) {
					break; // the ones not written yet come again next time
				}
			}
			if ( microtime( true ) < $deadline ) {
				foreach ( (array) ( isset( $res['stock'] ) ? $res['stock'] : array() ) as $item ) {
					$work            = true;
					$acks['stock'][] = TropShip_WC_Products::set_stock( $item );
				}
			}
			foreach ( (array) ( isset( $res['orders'] ) ? $res['orders'] : array() ) as $news ) {
				$work  = true;
				$order = isset( $news['wc_order_id'] ) ? wc_get_order( (int) $news['wc_order_id'] ) : null;
				if ( $order ) {
					TropShip_WC_Orders::write_news( $order, $news );
				}
				$acks['orders'][] = array(
					'wc_order_id' => isset( $news['wc_order_id'] ) ? (int) $news['wc_order_id'] : 0,
					'seq'         => isset( $news['seq'] ) ? (int) $news['seq'] : 0,
				);
			}
			foreach ( (array) ( isset( $res['confirm'] ) ? $res['confirm'] : array() ) as $order_id ) {
				$work                = true;
				$acks['confirmed'][] = TropShip_WC_Orders::still_wanted( (int) $order_id );
			}
		} while ( $work && microtime( true ) < $deadline );

		if ( $acks ) {
			// Out of time with a batch just written: say so now, so it isn't sent again.
			$res = TropShip_WC_API::request( 'POST', '/pull', $acks + array( 'ack_only' => true ), 30 );
			if ( ! empty( $acks['products'] ) || ! empty( $acks['stock'] ) ) {
				$more = true;
			}
		}

		// Photos take the longest, so they get whatever time is left (and at least a few seconds).
		$result['waiting']['photos'] = TropShip_WC_Products::photos( max( $deadline, microtime( true ) + 4 ) );
		$result['waiting']['products'] = max( 0, $result['waiting']['products'] );
		$result['more']                = $more || $result['waiting']['photos'] > 0;
		if ( $error ) {
			$result['ok']    = false;
			$result['error'] = $error->get_error_message();
		}
		update_option( 'tropship_wc_last_fetch', time(), false );
		delete_option( 'tropship_wc_fetching' );
		if ( $result['more'] ) {
			self::fetch_soon( 60 );
		}
		return $result;
	}

	/**
	 * The plugin was switched on: carry on where it left off.
	 */
	public static function activated() {
		if ( ! class_exists( 'WooCommerce' ) || ! TropShip_WC_API::connected() ) {
			return;
		}
		TropShip_WC_API::request( 'POST', '/reconnect', array( 'facts' => TropShip_WC_API::facts() ), 15 );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON );
		}
		self::fetch_soon( 30 );
	}

	/**
	 * The plugin was switched off: nothing would send orders to Tropicana Wholesale any more, so its products come
	 * off sale (they go back on when it's switched on again), and TropShip is told.
	 */
	public static function deactivated() {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( self::CRON . '_soon' );
		delete_option( 'tropship_wc_fetching' );
		if ( class_exists( 'WooCommerce' ) && class_exists( 'TropShip_WC_Products' ) ) {
			TropShip_WC_Products::all_to_drafts();
		}
		if ( TropShip_WC_API::connected() ) {
			TropShip_WC_API::request( 'POST', '/disconnect', array( 'reason' => 'deactivated' ), 10 );
		}
	}
}
add_action( TropShip_WC_Sync::CRON . '_soon', array( 'TropShip_WC_Sync', 'cron' ) );
