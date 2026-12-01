<?php
/**
 * TropShip's products in WooCommerce: writing one as TropShip describes it, its stock, and its photos.
 *
 * @package TropShip_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Each Tropicana Wholesale product family is one WooCommerce product, found again by its `_tropship_family_id`;
 * each thing you can buy (a variation, or a simple product) carries Tropicana Wholesale's product code in
 * `_tropship_code`. Only products with those marks are ever touched.
 */
class TropShip_WC_Products {

	/**
	 * True while the plugin itself is saving a product (so its own changes aren't taken for the owner's).
	 *
	 * @var bool
	 */
	private static $applying = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_trash_post', array( __CLASS__, 'binned' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'binned' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'restored' ) );
		add_action( 'edit_form_top', array( __CLASS__, 'edit_notice' ) );
	}

	/**
	 * The WooCommerce product for a Tropicana Wholesale family, if the shop has one (not in the bin).
	 *
	 * @param string   $family_id Tropicana Wholesale's family ID.
	 * @param int|null $hint      The product ID TropShip has on record.
	 * @return int 0 if there's none.
	 */
	public static function find( $family_id, $hint = null ) {
		$hint = absint( $hint );
		if ( $hint && 'product' === get_post_type( $hint ) && 'trash' !== get_post_status( $hint ) && get_post_meta( $hint, '_tropship_family_id', true ) === $family_id ) {
			return $hint;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'meta_key'         => '_tropship_family_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $family_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Writes one product as TropShip describes it, or takes it off sale.
	 *
	 * @param array $doc What TropShip sent (see the service's buildWooProduct).
	 * @return array How it went, for TropShip.
	 */
	public static function apply( $doc ) {
		$family = isset( $doc['family_id'] ) ? (string) $doc['family_id'] : '';
		$ack    = array(
			'family_id' => $family,
			'action'    => isset( $doc['action'] ) ? $doc['action'] : 'upsert',
			'key'       => isset( $doc['key'] ) ? $doc['key'] : '',
			'ok'        => false,
		);
		self::$applying = true;
		try {
			$id = self::find( $family, isset( $doc['wc_product_id'] ) ? $doc['wc_product_id'] : null );
			if ( 'remove' === $ack['action'] ) {
				if ( $id ) {
					$product = wc_get_product( $id );
					if ( $product && 'publish' === $product->get_status() ) {
						$product->set_status( 'draft' );
						$product->save();
					}
					delete_post_meta( $id, '_tropship_publish_when_ready' );
				}
				$ack['ok']            = true;
				$ack['wc_product_id'] = $id ? $id : null;
			} else {
				$ack = array_merge( $ack, self::write( $doc, $id ) );
			}
		} catch ( Throwable $e ) {
			$ack['ok']    = false;
			$ack['error'] = wp_strip_all_tags( $e->getMessage() );
		}
		self::$applying = false;
		return $ack;
	}

	/**
	 * Creates or updates the product and its variations.
	 *
	 * @param array $doc What TropShip sent.
	 * @param int   $id  The existing product, or 0.
	 * @return array Part of the acknowledgement: ok, wc_product_id, variations.
	 * @throws Exception If WooCommerce can't save it.
	 */
	private static function write( $doc, $id ) {
		$variable = isset( $doc['type'] ) && 'variable' === $doc['type'];
		$type     = $variable ? 'variable' : 'simple';
		$variants = isset( $doc['variants'] ) && is_array( $doc['variants'] ) ? $doc['variants'] : array();
		if ( ! $variants ) {
			throw new Exception( 'Nothing to sell in this product.' );
		}
		$new     = ! $id;
		$product = $id ? wc_get_product( $id ) : null;
		if ( $product && $product->get_type() !== $type ) {
			// One flavour became several, or the other way round: the same product, as the other type.
			if ( ! $variable ) {
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child ) {
						$child->delete( true );
					}
				}
			}
			wp_set_object_terms( $id, $type, 'product_type' );
			wc_delete_product_transients( $id );
			clean_post_cache( $id );
			$product = $variable ? new WC_Product_Variable( $id ) : new WC_Product_Simple( $id );
		}
		if ( ! $product ) {
			$product = $variable ? new WC_Product_Variable() : new WC_Product_Simple();
		}

		$images = self::image_plan( $doc );
		$wanted = isset( $doc['status'] ) && 'publish' === $doc['status'] ? 'publish' : 'draft';
		// A new product isn't shown to customers before its photos are in.
		$wait_for_photos = $new && 'publish' === $wanted && ! empty( $images['images'] );

		$product->set_name( wp_strip_all_tags( (string) $doc['name'] ) );
		$product->set_description( wp_kses_post( isset( $doc['description'] ) ? (string) $doc['description'] : '' ) );
		$product->set_status( $wait_for_photos ? 'draft' : $wanted );
		$product->set_catalog_visibility( 'visible' );
		$product->update_meta_data( '_tropship_family_id', (string) $doc['family_id'] );

		if ( $variable ) {
			$attributes = array();
			foreach ( (array) $doc['attributes'] as $i => $a ) {
				$attribute = new WC_Product_Attribute();
				$attribute->set_id( 0 );
				$attribute->set_name( self::text( $a['name'] ) );
				$attribute->set_options( array_map( array( __CLASS__, 'option' ), (array) $a['options'] ) );
				$attribute->set_position( $i );
				$attribute->set_visible( true );
				$attribute->set_variation( true );
				$attributes[] = $attribute;
			}
			$product->set_attributes( $attributes );
			$product->set_manage_stock( false );
			$product->set_sku( '' );
		} else {
			$product->set_attributes( array() );
			self::set_sellable( $product, $variants[0] );
			$product->update_meta_data( '_tropship_code', (string) $variants[0]['product_code'] );
		}
		$id = $product->save();
		if ( ! $id ) {
			throw new Exception( 'WooCommerce couldn\'t save the product.' );
		}
		if ( $new ) {
			// Where it sits in the shop is set once; after that it's the owner's to arrange.
			self::set_terms( $id, 'product_cat', isset( $doc['category'] ) ? $doc['category'] : '' );
			if ( taxonomy_exists( 'product_brand' ) ) {
				self::set_terms( $id, 'product_brand', isset( $doc['brand'] ) ? $doc['brand'] : '' );
			}
		}

		$acked = array();
		if ( $variable ) {
			$have = array();
			foreach ( $product->get_children() as $child_id ) {
				$code = (string) get_post_meta( $child_id, '_tropship_code', true );
				if ( '' !== $code && ! isset( $have[ $code ] ) ) {
					$have[ $code ] = (int) $child_id;
				} else {
					$have[ 'extra-' . $child_id ] = (int) $child_id;
				}
			}
			foreach ( $variants as $v ) {
				$code      = (string) $v['product_code'];
				$variation = isset( $have[ $code ] ) ? wc_get_product( $have[ $code ] ) : null;
				if ( ! $variation instanceof WC_Product_Variation ) {
					$variation = new WC_Product_Variation();
				}
				unset( $have[ $code ] );
				$chosen = array();
				foreach ( (array) $v['attributes'] as $name => $value ) {
					$chosen[ sanitize_title( self::text( $name ) ) ] = self::option( $value );
				}
				$variation->set_parent_id( $id );
				$variation->set_attributes( $chosen );
				$variation->set_status( 'publish' );
				self::set_sellable( $variation, $v );
				$variation->update_meta_data( '_tropship_code', $code );
				$variation_id = $variation->save();
				$acked[]      = array(
					'product_code'    => $code,
					'wc_variation_id' => $variation_id,
					'price'           => (string) $v['price'],
					'available'       => (int) $v['stock'],
				);
			}
			// Flavours or sizes Tropicana Wholesale no longer sells
			foreach ( $have as $gone_id ) {
				$gone = wc_get_product( $gone_id );
				if ( $gone ) {
					$gone->delete( true );
				}
			}
			WC_Product_Variable::sync( $id );
			wc_delete_product_transients( $id );
		} else {
			$acked[] = array(
				'product_code'    => (string) $variants[0]['product_code'],
				'wc_variation_id' => $id,
				'price'           => (string) $variants[0]['price'],
				'available'       => (int) $variants[0]['stock'],
			);
		}

		// Photos are fetched afterwards (they take a while): see photos().
		$plan_hash = md5( wp_json_encode( $images ) );
		if ( get_post_meta( $id, '_tropship_images_done', true ) !== $plan_hash ) {
			update_post_meta( $id, '_tropship_images_todo', wp_slash( wp_json_encode( $images ) ) );
			if ( $wait_for_photos ) {
				update_post_meta( $id, '_tropship_publish_when_ready', 1 );
			}
			self::queue_photos( $id );
		}
		if ( ! $wait_for_photos && 'draft' === $wanted ) {
			delete_post_meta( $id, '_tropship_publish_when_ready' );
		} elseif ( ! $wait_for_photos && get_post_meta( $id, '_tropship_publish_when_ready', true ) && 'publish' === $wanted ) {
			// (still waiting for its photos from an earlier write: it stays a draft until they're in)
			$waiting = wc_get_product( $id );
			if ( $waiting && self::has_todo( $id ) ) {
				$waiting->set_status( 'draft' );
				$waiting->save();
			} else {
				delete_post_meta( $id, '_tropship_publish_when_ready' );
			}
		}

		return array(
			'ok'            => true,
			'wc_product_id' => $id,
			'variations'    => $acked,
		);
	}

	/**
	 * Everything about one thing you can buy: its price, code, barcode, weight, VAT and stock.
	 *
	 * @param WC_Product $p The simple product or variation.
	 * @param array      $v TropShip's details for it.
	 */
	private static function set_sellable( $p, $v ) {
		$p->set_regular_price( wc_format_decimal( $v['price'] ) );
		$p->set_sale_price( '' );
		$p->set_virtual( false );
		$p->set_downloadable( false );
		// Tropicana Wholesale's product code as the SKU, unless one of the shop's own products already uses it.
		try {
			$p->set_sku( (string) $v['product_code'] );
		} catch ( WC_Data_Exception $e ) {
			unset( $e );
		}
		if ( ! empty( $v['barcode'] ) && is_callable( array( $p, 'set_global_unique_id' ) ) ) {
			try {
				$p->set_global_unique_id( (string) $v['barcode'] );
			} catch ( WC_Data_Exception $e ) {
				unset( $e );
			}
		}
		if ( ! empty( $v['weight_g'] ) ) {
			$p->set_weight( wc_format_decimal( wc_get_weight( (float) $v['weight_g'], get_option( 'woocommerce_weight_unit', 'kg' ), 'g' ) ) );
		}
		// Zero-rated items (most foods) carry no VAT: WooCommerce's "Zero rate" class if the shop has it.
		if ( ! empty( $v['taxable'] ) ) {
			$p->set_tax_status( 'taxable' );
			$p->set_tax_class( '' );
		} elseif ( in_array( 'zero-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
			$p->set_tax_status( 'taxable' );
			$p->set_tax_class( 'zero-rate' );
		} else {
			$p->set_tax_status( 'none' );
		}
		$p->set_manage_stock( true );
		$p->set_backorders( 'no' );
		$p->set_stock_quantity( max( 0, (int) $v['stock'] ) );
		// What the shop pays Tropicana Wholesale (ex VAT), where WooCommerce's cost of goods is switched on.
		if ( isset( $v['cost'] ) && self::cogs_on() && is_callable( array( $p, 'set_cogs_value' ) ) ) {
			try {
				$p->set_cogs_value( (float) $v['cost'] );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Whether the shop has WooCommerce's cost of goods switched on.
	 *
	 * @return bool
	 */
	private static function cogs_on() {
		static $on = null;
		if ( null === $on ) {
			$on = false;
			try {
				$on = class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) && \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
			} catch ( Throwable $e ) {
				$on = false;
			}
		}
		return $on;
	}

	/**
	 * Sets the stock of one thing you can buy.
	 *
	 * @param array $item product_code, wc_variation_id, available.
	 * @return array The acknowledgement.
	 */
	public static function set_stock( $item ) {
		$code = isset( $item['product_code'] ) ? (string) $item['product_code'] : '';
		$qty  = max( 0, (int) ( isset( $item['available'] ) ? $item['available'] : 0 ) );
		$id   = absint( isset( $item['wc_variation_id'] ) ? $item['wc_variation_id'] : 0 );
		$p    = $id ? wc_get_product( $id ) : null;
		if ( ! $p || (string) $p->get_meta( '_tropship_code' ) !== $code || 'trash' === $p->get_status() ) {
			return array(
				'product_code' => $code,
				'missing'      => true,
			);
		}
		self::$applying = true;
		if ( ! $p->get_manage_stock() ) {
			$p->set_manage_stock( true );
			$p->save();
		}
		wc_update_product_stock( $p, $qty, 'set' );
		self::$applying = false;
		return array(
			'product_code' => $code,
			'available'    => $qty,
		);
	}

	/**
	 * Which photos a product should have: the product's own, and one per thing you can buy.
	 *
	 * @param array $doc What TropShip sent.
	 * @return array
	 */
	private static function image_plan( $doc ) {
		$plan = array(
			'images'   => array(),
			'variants' => array(),
		);
		foreach ( (array) ( isset( $doc['images'] ) ? $doc['images'] : array() ) as $url ) {
			$url = esc_url_raw( (string) $url, array( 'https' ) );
			if ( $url ) {
				$plan['images'][] = $url;
			}
		}
		foreach ( (array) ( isset( $doc['variants'] ) ? $doc['variants'] : array() ) as $v ) {
			$url = ! empty( $v['image'] ) ? esc_url_raw( (string) $v['image'], array( 'https' ) ) : '';
			if ( $url ) {
				$plan['variants'][ (string) $v['product_code'] ] = $url;
			}
		}
		return $plan;
	}

	/**
	 * Adds a product to the list of those waiting for their photos.
	 *
	 * @param int $id Product ID.
	 */
	private static function queue_photos( $id ) {
		$queue = get_option( 'tropship_wc_photo_queue', array() );
		$queue = is_array( $queue ) ? $queue : array();
		if ( ! in_array( $id, $queue, true ) ) {
			$queue[] = (int) $id;
			update_option( 'tropship_wc_photo_queue', $queue, false );
		}
	}

	/**
	 * Whether a product still has photos to fetch.
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	private static function has_todo( $id ) {
		return '' !== (string) get_post_meta( $id, '_tropship_images_todo', true );
	}

	/**
	 * Fetches photos for the products waiting for them, until the time is up.
	 *
	 * @param float $deadline When to stop (microtime).
	 * @return int How many products are still waiting.
	 */
	public static function photos( $deadline ) {
		$queue = get_option( 'tropship_wc_photo_queue', array() );
		$queue = is_array( $queue ) ? array_values( array_unique( array_map( 'absint', $queue ) ) ) : array();
		if ( ! $queue ) {
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		self::$applying = true;
		while ( $queue && microtime( true ) < $deadline ) {
			$id = $queue[0];
			if ( self::photos_for( $id, $deadline ) ) {
				array_shift( $queue );
				update_option( 'tropship_wc_photo_queue', $queue, false );
			} else {
				break; // out of time part-way through this one: it carries on from where it stopped next time
			}
		}
		self::$applying = false;
		update_option( 'tropship_wc_photo_queue', $queue, false );
		return count( $queue );
	}

	/**
	 * Fetches one product's photos. Each is downloaded once and found again by where it came from.
	 *
	 * @param int   $id       Product ID.
	 * @param float $deadline When to stop.
	 * @return bool True when the product is finished with (false: out of time).
	 */
	private static function photos_for( $id, $deadline ) {
		$product = wc_get_product( $id );
		$todo    = json_decode( (string) get_post_meta( $id, '_tropship_images_todo', true ), true );
		if ( ! $product || ! is_array( $todo ) || 'trash' === $product->get_status() ) {
			delete_post_meta( $id, '_tropship_images_todo' );
			return true;
		}
		$alt     = $product->get_name();
		$urls    = array_values( array_unique( array_merge( (array) $todo['images'], array_values( (array) $todo['variants'] ) ) ) );
		$failed  = get_post_meta( $id, '_tropship_image_failures', true );
		$failed  = is_array( $failed ) ? $failed : array();
		$fetched = array();
		foreach ( $urls as $i => $url ) {
			// (a photo that couldn't be had three times is left out, so one bad link can't hold a product up for ever)
			if ( isset( $failed[ md5( $url ) ] ) && $failed[ md5( $url ) ] >= 3 ) {
				continue;
			}
			$attachment = self::attachment( $url, $id, $alt );
			if ( $attachment ) {
				$fetched[ $url ] = $attachment;
			} else {
				$failed[ md5( $url ) ] = ( isset( $failed[ md5( $url ) ] ) ? (int) $failed[ md5( $url ) ] : 0 ) + 1;
				update_post_meta( $id, '_tropship_image_failures', $failed );
			}
			if ( microtime( true ) >= $deadline && $i < count( $urls ) - 1 ) {
				return false;
			}
		}
		foreach ( $urls as $url ) {
			if ( empty( $fetched[ $url ] ) && ( ! isset( $failed[ md5( $url ) ] ) || $failed[ md5( $url ) ] < 3 ) ) {
				return false; // one didn't come this time: tried again next time
			}
		}
		$gallery = array();
		foreach ( (array) $todo['images'] as $url ) {
			if ( ! empty( $fetched[ $url ] ) ) {
				$gallery[] = $fetched[ $url ];
			}
		}
		foreach ( (array) $todo['variants'] as $url ) {
			if ( ! empty( $fetched[ $url ] ) && ! in_array( $fetched[ $url ], $gallery, true ) ) {
				$gallery[] = $fetched[ $url ];
			}
		}
		if ( $gallery ) {
			$product->set_image_id( $gallery[0] );
			$product->set_gallery_image_ids( array_slice( $gallery, 1 ) );
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$code = (string) get_post_meta( $child_id, '_tropship_code', true );
				if ( isset( $todo['variants'][ $code ] ) && ! empty( $fetched[ $todo['variants'][ $code ] ] ) ) {
					$child = wc_get_product( $child_id );
					if ( $child ) {
						$child->set_image_id( $fetched[ $todo['variants'][ $code ] ] );
						$child->save();
					}
				}
			}
		}
		if ( get_post_meta( $id, '_tropship_publish_when_ready', true ) ) {
			// (unless TropShip has since said the shop isn't selling: then it stays a draft)
			if ( get_option( 'tropship_wc_selling' ) ) {
				$product->set_status( 'publish' );
			}
			delete_post_meta( $id, '_tropship_publish_when_ready' );
		}
		$product->save();
		update_post_meta( $id, '_tropship_images_done', md5( wp_json_encode( $todo ) ) );
		delete_post_meta( $id, '_tropship_images_todo' );
		return true;
	}

	/**
	 * The media library's copy of a photo, downloading it (once) if the shop doesn't have it yet.
	 *
	 * @param string $url     Where the photo is.
	 * @param int    $post_id The product it's for.
	 * @param string $alt     Its description.
	 * @return int 0 if it couldn't be had.
	 */
	private static function attachment( $url, $post_id, $alt ) {
		$found = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'meta_key'         => '_tropship_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}
		$tmp = download_url( $url, 20 );
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}
		// Only real photos: the file's own contents say what it is, whatever its address ends in.
		$types = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
			'image/gif'  => 'gif',
		);
		$mime  = wp_get_image_mime( $tmp );
		if ( ! $mime || ! isset( $types[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return 0;
		}
		$name = sanitize_file_name( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
		$file = array(
			'name'     => ( $name ? $name : 'tropship-photo' ) . '.' . $types[ $mime ],
			'tmp_name' => $tmp,
		);
		$attachment = media_handle_sideload( $file, $post_id, $alt );
		if ( is_wp_error( $attachment ) || ! $attachment ) {
			wp_delete_file( $tmp );
			return 0;
		}
		update_post_meta( $attachment, '_tropship_source_url', $url );
		update_post_meta( $attachment, '_wp_attachment_image_alt', $alt );
		return (int) $attachment;
	}

	/**
	 * Puts a new product in a category (or brand), making it if the shop doesn't have it.
	 *
	 * @param int    $id       Product ID.
	 * @param string $taxonomy product_cat or product_brand.
	 * @param string $name     The category's or brand's name.
	 */
	private static function set_terms( $id, $taxonomy, $name ) {
		$name = self::text( $name );
		if ( '' === $name ) {
			return;
		}
		$term = term_exists( $name, $taxonomy );
		if ( ! $term ) {
			$term = wp_insert_term( $name, $taxonomy );
		}
		if ( ! is_wp_error( $term ) && ! empty( $term['term_id'] ) ) {
			wp_set_object_terms( $id, array( (int) $term['term_id'] ), $taxonomy );
		}
	}

	/**
	 * Plain text.
	 *
	 * @param mixed $s Anything.
	 * @return string
	 */
	private static function text( $s ) {
		return trim( wp_strip_all_tags( (string) $s ) );
	}

	/**
	 * A flavour's or size's name, as an attribute value (WooCommerce keeps a product's values in one
	 * "A | B | C" line, so a name can't contain the bar itself).
	 *
	 * @param mixed $s The name.
	 * @return string
	 */
	public static function option( $s ) {
		return trim( str_replace( '|', '/', self::text( $s ) ) );
	}

	/**
	 * The owner binned (or deleted) a TropShip product: that means "don't sell this", so TropShip is told
	 * and doesn't add it back.
	 *
	 * @param int $post_id The post.
	 */
	public static function binned( $post_id ) {
		if ( self::$applying || 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$family = (string) get_post_meta( $post_id, '_tropship_family_id', true );
		if ( '' === $family || 'trash' === get_post_status( $post_id ) ) {
			return;
		}
		TropShip_WC_Sync::tell_later( 'removed', $family );
	}

	/**
	 * The owner took a TropShip product back out of the bin: it's sold again.
	 *
	 * @param int $post_id The post.
	 */
	public static function restored( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$family = (string) get_post_meta( $post_id, '_tropship_family_id', true );
		if ( '' !== $family ) {
			TropShip_WC_Sync::tell_later( 'restored', $family );
		}
	}

	/**
	 * A line on a TropShip product's edit screen saying who keeps it up to date.
	 *
	 * @param WP_Post $post The post being edited.
	 */
	public static function edit_notice( $post ) {
		if ( ! $post || 'product' !== $post->post_type || '' === (string) get_post_meta( $post->ID, '_tropship_family_id', true ) ) {
			return;
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'TropShip keeps this product up to date: its name, description, options, prices and stock are overwritten when Tropicana Wholesale\'s details or your TropShip pricing change. Its categories, tags and short description are yours. To stop selling it, move it to the bin.', 'tropship-for-woocommerce' ) . '</p></div>';
	}

	/**
	 * Every TropShip product on sale becomes a draft (when the plugin is switched off: nothing would
	 * send their orders to Tropicana Wholesale).
	 *
	 * @return int How many.
	 */
	public static function all_to_drafts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'product' AND p.post_status = 'publish'",
				'_tropship_family_id'
			)
		);
		self::$applying = true;
		foreach ( $ids as $id ) {
			wp_update_post(
				array(
					'ID'          => (int) $id,
					'post_status' => 'draft',
				)
			);
			wc_delete_product_transients( (int) $id );
		}
		self::$applying = false;
		return count( $ids );
	}
}
