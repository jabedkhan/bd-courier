<?php
defined( 'ABSPATH' ) || exit;

/**
 * Products → Offers.
 */
class BDC_Offers_Page {

	const SLUG = 'bd-courier-offers';

	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_bdc_save_offers', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'product',
					'page'      => self::SLUG,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	public static function menu() {
		self::$hook = add_submenu_page( 'edit.php?post_type=product', __( 'Offers', 'bd-courier' ), __( 'Offers', 'bd-courier' ), 'manage_woocommerce', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'bdc-admin', BDC_URL . 'assets/css/admin.css', array( 'dashicons' ), BDC_VERSION );
		wp_enqueue_style( 'bdc-offers-admin', BDC_URL . 'assets/css/offers-admin.css', array( 'bdc-admin' ), BDC_VERSION );
		wp_add_inline_style( 'bdc-offers-admin', BDC_Brand::css() );
		wp_enqueue_script( 'bdc-offers-admin', BDC_URL . 'assets/js/offers-admin.js', array( 'jquery', 'wc-enhanced-select' ), BDC_VERSION, true );
		wp_localize_script( 'bdc-offers-admin', 'bdcOffersAdmin', array( 'untitled' => __( 'New offer', 'bd-courier' ) ) );
	}

	public static function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'bd-courier' ) );
		}
		check_admin_referer( 'bdc_save_offers' );

		$rows    = isset( $_POST['offers'] ) && is_array( $_POST['offers'] ) ? wp_unslash( $_POST['offers'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$offers  = array();
		$dropped = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$offer = array(
				'on'    => empty( $row['on'] ) ? 0 : 1,
				'title' => isset( $row['title'] ) && is_scalar( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '',
			);
			foreach ( array( 'offer', 'products', 'cats' ) as $key ) {
				$offer[ $key ] = array_values( array_filter( array_map( 'absint', isset( $row[ $key ] ) ? (array) $row[ $key ] : array() ) ) );
			}
			if ( ! $offer['offer'] ) {
				++$dropped;
				continue;
			}
			$offers[] = $offer;
		}
		update_option( BDC_Offers::OPTION, $offers, false );

		wp_safe_redirect(
			self::url(
				array(
					'saved'   => 1,
					'dropped' => $dropped,
				)
			)
		);
		exit;
	}

	private static function product_select( $name, array $ids, $placeholder, $id ) {
		printf(
			'<select id="%s" class="wc-product-search" multiple="multiple" style="width:100%%" name="%s[]" data-placeholder="%s" data-action="woocommerce_json_search_products">',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $placeholder )
		);
		foreach ( $ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				printf( '<option value="%d" selected>%s</option>', (int) $product_id, esc_html( $product->get_name() ) );
			}
		}
		echo '</select>';
	}

	private static function card( $i, array $offer, array $terms ) {
		$name = 'offers[' . $i . ']';
		$id   = 'bdc-offer-' . $i;
		?>
		<section class="bdc-panel bdc-ofc<?php echo $offer['on'] ? '' : ' is-off'; ?>">
			<header class="bdc-ofc__head">
				<label class="bdc-switch">
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[on]" value="1" <?php checked( 1, $offer['on'] ); ?>>
					<span class="bdc-switch__track" aria-hidden="true"></span>
					<span class="bdc-pill bdc-switch__on bdc-pill--ok"><?php esc_html_e( 'Live', 'bd-courier' ); ?></span>
					<span class="bdc-pill bdc-switch__off"><?php esc_html_e( 'Paused', 'bd-courier' ); ?></span>
				</label>
				<strong class="bdc-ofc__name"><?php echo esc_html( '' !== $offer['title'] ? $offer['title'] : __( 'New offer', 'bd-courier' ) ); ?></strong>
				<button type="button" class="button bdc-ofc__remove"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Remove', 'bd-courier' ); ?></button>
			</header>

			<div class="bdc-ofc__field">
				<label for="<?php echo esc_attr( $id ); ?>-title"><?php esc_html_e( 'Heading shown to the buyer', 'bd-courier' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $id ); ?>-title" class="bdc-ofc__title" name="<?php echo esc_attr( $name ); ?>[title]" value="<?php echo esc_attr( $offer['title'] ); ?>" placeholder="সাথে আরও নিন">
			</div>

			<div class="bdc-ofc__cols">
				<div class="bdc-ofc__col">
					<h3><span>1</span><?php esc_html_e( 'What to offer', 'bd-courier' ); ?></h3>
					<div class="bdc-ofc__field">
						<label for="<?php echo esc_attr( $id ); ?>-offer"><?php esc_html_e( 'Products', 'bd-courier' ); ?></label>
						<?php self::product_select( $name . '[offer]', $offer['offer'], __( 'Search products to offer', 'bd-courier' ), $id . '-offer' ); ?>
						<p><?php esc_html_e( 'Only in-stock products without size or colour choices are shown.', 'bd-courier' ); ?></p>
					</div>
					<div class="bdc-ofc__items">
						<?php
						foreach ( $offer['offer'] as $product_id ) {
							$product = wc_get_product( $product_id );
							if ( ! $product ) {
								continue;
							}
							echo '<div class="bdc-ofc__item">' . wp_kses_post( $product->get_image( 'woocommerce_gallery_thumbnail' ) );
							echo '<span><b>' . esc_html( $product->get_name() ) . '</b><i>' . esc_html( BDC_View::money( $product->get_price() ) ) . '</i></span>';
							if ( ! BDC_Offers::can_offer( $product ) ) {
								echo '<em class="bdc-pill bdc-pill--warn">' . esc_html__( 'Hidden at checkout', 'bd-courier' ) . '</em>';
							}
							echo '</div>';
						}
						?>
					</div>
				</div>

				<div class="bdc-ofc__col">
					<h3><span>2</span><?php esc_html_e( 'When to show it', 'bd-courier' ); ?></h3>
					<div class="bdc-ofc__field">
						<label for="<?php echo esc_attr( $id ); ?>-products"><?php esc_html_e( 'The order contains any of these products', 'bd-courier' ); ?></label>
						<?php self::product_select( $name . '[products]', $offer['products'], __( 'Search products', 'bd-courier' ), $id . '-products' ); ?>
					</div>
					<div class="bdc-ofc__field">
						<label for="<?php echo esc_attr( $id ); ?>-cats"><?php esc_html_e( 'Or anything from these categories', 'bd-courier' ); ?></label>
						<select id="<?php echo esc_attr( $id ); ?>-cats" class="wc-enhanced-select" multiple="multiple" style="width:100%" name="<?php echo esc_attr( $name ); ?>[cats][]" data-placeholder="<?php esc_attr_e( 'Choose categories', 'bd-courier' ); ?>">
							<?php foreach ( $terms as $term ) : ?>
								<option value="<?php echo esc_attr( $term->term_id ); ?>" <?php selected( in_array( (int) $term->term_id, $offer['cats'], true ) ); ?>><?php echo esc_html( $term->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p><?php esc_html_e( 'Leave both empty to show this offer on every order.', 'bd-courier' ); ?></p>
					</div>
				</div>
			</div>
		</section>
		<?php
	}

	public static function render() {
		$offers = BDC_Offers::all();
		$terms  = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		$terms  = is_wp_error( $terms ) ? array() : $terms;
		$live   = count( array_filter( wp_list_pluck( $offers, 'on' ) ) );
		?>
		<div class="wrap bdc-page bdc-settings bdc-offers-page">
			<?php echo BDC_View::header( 'offers' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Offers', 'bd-courier' ); ?></h1>
			<hr class="wp-header-end">
			<?php
			// phpcs:disable WordPress.Security.NonceVerification
			if ( isset( $_GET['saved'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Offers saved.', 'bd-courier' ) . '</p></div>';
			}
			if ( ! empty( $_GET['dropped'] ) ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Offers with no product to offer were not saved.', 'bd-courier' ) . '</p></div>';
			}
			// phpcs:enable
			if ( ! BDC_Offers::enabled() ) {
				printf(
					'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
					esc_html__( 'Offers are turned off, so buyers do not see any of them.', 'bd-courier' ),
					esc_url( BDC_Settings_Page::url( 'checkout' ) ),
					esc_html__( 'Turn them on in Settings', 'bd-courier' )
				);
			}
			?>
			<p class="bdc-ofc__intro">
				<?php esc_html_e( 'Extra products a buyer can add with one tap at checkout.', 'bd-courier' ); ?>
				<span class="bdc-pill"><?php /* translators: %d: number of offers */ echo esc_html( sprintf( __( '%d total', 'bd-courier' ), count( $offers ) ) ); ?></span>
				<span class="bdc-pill bdc-pill--ok"><?php /* translators: %d: number of offers */ echo esc_html( sprintf( __( '%d live', 'bd-courier' ), $live ) ); ?></span>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bdc-settings__form" autocomplete="off">
				<input type="hidden" name="action" value="bdc_save_offers">
				<?php wp_nonce_field( 'bdc_save_offers' ); ?>
				<div class="bdc-ofc__list">
					<?php
					foreach ( $offers as $i => $offer ) {
						self::card( $i, $offer, $terms );
					}
					?>
				</div>
				<p class="bdc-ofc__empty"><?php esc_html_e( 'No offers yet. Add your first one below.', 'bd-courier' ); ?></p>
				<template class="bdc-ofc__template">
					<?php
					self::card(
						'__i__',
						array(
							'on'       => 1,
							'title'    => '',
							'offer'    => array(),
							'products' => array(),
							'cats'     => array(),
						),
						$terms
					);
					?>
				</template>
				<div class="bdc-actions bdc-ofc__bar">
					<button type="button" class="button bdc-ofc__add"><?php esc_html_e( '+ Add another offer', 'bd-courier' ); ?></button>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save offers', 'bd-courier' ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}
}
