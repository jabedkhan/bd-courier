<?php
defined( 'ABSPATH' ) || exit;

/**
 * Checkout offers: extra products a buyer can add with one tap. Set under
 * Products → Offers. Any number of offers, each with its own rules.
 */
class BDC_Offers {

	const OPTION = 'bdc_offers';

	/** The on/off switch under BD Courier → Settings → Checkout. */
	public static function enabled() {
		return 'yes' === BDC_Settings::get( 'checkout', 'offers', 'yes' );
	}

	public static function init() {
		if ( ! self::enabled() ) {
			return;
		}

		// An empty box is always printed, so WooCommerce has something to redraw.
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'output' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'fragment' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Saved offers: on, title, offer (product IDs), products (IDs), cats (term IDs).
	 * Offers made with the earlier "helmety_offers" snippet are picked up until saved here.
	 */
	public static function all() {
		$saved = get_option( self::OPTION, null );
		if ( null === $saved ) {
			$saved = get_option( 'helmety_offers', array() );
		}

		$offers = array();
		foreach ( is_array( $saved ) ? $saved : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$offer = array(
				'on'    => empty( $row['on'] ) ? 0 : 1,
				'title' => isset( $row['title'] ) ? (string) $row['title'] : '',
			);
			foreach ( array( 'offer', 'products', 'cats' ) as $key ) {
				$offer[ $key ] = array_values( array_unique( array_filter( array_map( 'absint', isset( $row[ $key ] ) ? (array) $row[ $key ] : array() ) ) ) );
			}
			$offers[] = $offer;
		}
		return $offers;
	}

	/** Only products that can go in the cart with one tap. */
	public static function can_offer( $product ) {
		return $product && 'publish' === $product->get_status() && $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock();
	}

	private static function matches( array $offer ) {
		if ( ! $offer['products'] && ! $offer['cats'] ) {
			return true;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( array_intersect( $offer['products'], array( (int) $item['product_id'], (int) $item['variation_id'] ) ) ) {
				return true;
			}
			if ( $offer['cats'] && has_term( $offer['cats'], 'product_cat', $item['product_id'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Heading => products to show for the current cart. A product is listed once. */
	private static function for_cart() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return array();
		}

		$groups = array();
		$seen   = array();
		foreach ( self::all() as $offer ) {
			if ( ! $offer['on'] || ! self::matches( $offer ) ) {
				continue;
			}
			$title = '' !== $offer['title'] ? $offer['title'] : 'সাথে আরও নিন';
			foreach ( $offer['offer'] as $id ) {
				$product = isset( $seen[ $id ] ) ? null : wc_get_product( $id );
				if ( self::can_offer( $product ) ) {
					$seen[ $id ]        = true;
					$groups[ $title ][] = $product;
				}
			}
		}
		return $groups;
	}

	public static function html() {
		$groups = self::for_cart();
		if ( ! $groups ) {
			return '<div class="bdc-offers"></div>';
		}

		$keys = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$keys[ (int) $item['product_id'] ] = $key;
		}

		$html = '<div class="bdc-offers has-offers">';
		foreach ( $groups as $title => $products ) {
			$html .= '<p class="bdc-offers__title">' . esc_html( $title ) . '</p>';
			foreach ( $products as $product ) {
				$id    = $product->get_id();
				$in    = isset( $keys[ $id ] );
				$label = $in ? 'বাদ দিন' : '+ যোগ করুন';
				$html .= '<div class="bdc-offer' . ( $in ? ' is-in' : '' ) . '">';
				$html .= $product->get_image( 'woocommerce_gallery_thumbnail', array( 'class' => 'bdc-offer__img' ) );
				$html .= '<span class="bdc-offer__info"><span class="bdc-offer__name">' . esc_html( $product->get_name() ) . '</span>';
				$html .= '<span class="bdc-offer__price">' . wp_kses_post( wc_price( wc_get_price_to_display( $product ) ) ) . '</span></span>';
				$html .= sprintf(
					'<button type="button" class="bdc-offer__btn" data-id="%d" data-key="%s" aria-label="%s">%s</button></div>',
					$id,
					esc_attr( $in ? $keys[ $id ] : '' ),
					esc_attr( $label . ': ' . $product->get_name() ),
					esc_html( $label )
				);
			}
		}
		return $html . '<p class="bdc-offers__error" role="alert"></p></div>';
	}

	public static function output() {
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped while built.
	}

	public static function fragment( $fragments ) {
		$fragments['.bdc-offers'] = self::html();
		return $fragments;
	}

	public static function assets() {
		if ( ! is_checkout() || is_order_received_page() || ! self::all() ) {
			return;
		}
		wp_enqueue_style( 'bdc-offers', BDC_URL . 'assets/css/offers.css', array(), BDC_VERSION );
		wp_add_inline_style( 'bdc-offers', BDC_Brand::css() );
		wp_enqueue_script( 'bdc-offers', BDC_URL . 'assets/js/offers.js', array( 'jquery', 'wc-checkout' ), BDC_VERSION, true );
		wp_localize_script(
			'bdc-offers',
			'bdcOffers',
			array(
				'api'   => esc_url_raw( rest_url( 'wc/store/v1/cart/' ) ),
				'nonce' => wp_create_nonce( 'wc_store_api' ),
				'wait'  => 'অপেক্ষা করুন...',
				'error' => 'যোগ করা যায়নি, আবার চেষ্টা করুন।',
			)
		);
	}
}
