<?php
/**
 * The plugin is being deleted from the shop: TropShip is told (orders that hadn't gone won't go, and the
 * plan is set to end with the period already paid), then everything the plugin kept in the shop's
 * settings is removed. The shop's TropShip products stay, as drafts, with the photos in the media library.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$tropship_wc_store = get_option( 'tropship_wc_store_id' );
$tropship_wc_key   = get_option( 'tropship_wc_key' );
if ( $tropship_wc_store && $tropship_wc_key ) {
	$tropship_wc_url = defined( 'TROPSHIP_WC_API_URL' ) && TROPSHIP_WC_API_URL ? TROPSHIP_WC_API_URL : 'https://dmvxfoepsoobrpdmburt.supabase.co/functions/v1/tropship-woo';
	wp_remote_post(
		untrailingslashit( $tropship_wc_url ) . '/disconnect',
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $tropship_wc_store . '.' . $tropship_wc_key,
			),
			'body'        => wp_json_encode( array( 'reason' => 'removed' ) ),
		)
	);
}

foreach ( array( 'tropship_wc_store_id', 'tropship_wc_key', 'tropship_wc_needs_connect', 'tropship_wc_selling', 'tropship_wc_last_fetch', 'tropship_wc_fetching', 'tropship_wc_photo_queue', 'tropship_wc_orders_waiting', 'tropship_wc_to_tell' ) as $tropship_wc_option ) {
	delete_option( $tropship_wc_option );
}
wp_clear_scheduled_hook( 'tropship_wc_fetch' );
wp_clear_scheduled_hook( 'tropship_wc_fetch_soon' );
