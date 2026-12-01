<?php
/**
 * Plugin Name:       TropShip for WooCommerce
 * Plugin URI:        https://tropshipconnect.co.uk/woocommerce
 * Description:       Sell Tropicana Wholesale's sports nutrition range from your WooCommerce shop. TropShip keeps your chosen products, prices and stock up to date and sends paid orders to TropShip; Tropicana Wholesale delivers to your customer.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            TropShip Connect
 * Author URI:        https://tropshipconnect.co.uk
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tropship-for-woocommerce
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'TROPSHIP_WC_VERSION', '1.0.0' );
define( 'TROPSHIP_WC_FILE', __FILE__ );
define( 'TROPSHIP_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'TROPSHIP_WC_URL', plugin_dir_url( __FILE__ ) );

require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-api.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-products.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-orders.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-sync.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-checkout.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-rest.php';
require_once TROPSHIP_WC_DIR . 'includes/class-tropship-wc-admin.php';

// Works with WooCommerce's order tables (HPOS) and the block checkout: orders are only ever read and
// written through WooCommerce's own order objects.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					// (on the Plugins screen only, where it can be put right)
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'TropShip for WooCommerce needs WooCommerce to be installed and active.', 'tropship-for-woocommerce' ) . '</p></div>';
				}
			);
			return;
		}
		TropShip_WC_Products::init();
		TropShip_WC_Orders::init();
		TropShip_WC_Sync::init();
		TropShip_WC_Checkout::init();
		TropShip_WC_REST::init();
		TropShip_WC_Admin::init();
	}
);

register_activation_hook( __FILE__, array( 'TropShip_WC_Sync', 'activated' ) );
register_deactivation_hook( __FILE__, array( 'TropShip_WC_Sync', 'deactivated' ) );
