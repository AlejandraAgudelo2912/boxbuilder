<?php
/**
 * Plugin Name: BoxBuilder for WooCommerce
 * Description: Crea paquetes y cajas de productos personalizables para WooCommerce.
 * Version: 0.3.1
 * Author: Alejandra y Mariano
 * Text Domain: boxbuilder-woocommerce
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function boxbuilder_declare_hpos_compatibility() {

    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
}

add_action( 'before_woocommerce_init', 'boxbuilder_declare_hpos_compatibility' );

define( 'BOXBUILDER_VERSION', '0.3.1' );
define( 'BOXBUILDER_PATH', plugin_dir_path( __FILE__ ) );
define( 'BOXBUILDER_URL', plugin_dir_url( __FILE__ ) );

function boxbuilder_init() {

    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Clase del producto personalizado.
    require_once BOXBUILDER_PATH . 'includes/class-wc-product-boxbuilder.php';

    // Clases administrativas.
    require_once BOXBUILDER_PATH . 'includes/admin/class-product-selector.php';
    require_once BOXBUILDER_PATH . 'includes/class-admin.php';

    // Clase del frontend.
    require_once BOXBUILDER_PATH . 'includes/frontend/class-frontend.php';
    require_once BOXBUILDER_PATH . 'includes/frontend/class-cart.php';
    require_once BOXBUILDER_PATH . 'includes/frontend/class-taxes.php';

    // Inicializar administración.
    new BoxBuilder_Admin();

    // Inicializar interfaz pública.
    new BoxBuilder_Frontend();

    // Carrito, precios y pedidos.
    new BoxBuilder_Cart();

    // Impuestos por componente y desglose en facturas.
    new BoxBuilder_Taxes();
}

add_action( 'woocommerce_loaded', 'boxbuilder_init', 20 );

function boxbuilder_add_product_type( $types ) {

    $types['boxbuilder'] = 'BoxBuilder Bundle';

    return $types;
}

add_filter( 'product_type_selector', 'boxbuilder_add_product_type' );

function boxbuilder_product_class( $classname, $product_type, $post_type = '', $product_id = 0 ) {

    if ( 'boxbuilder' === $product_type ) {
        return 'WC_Product_BoxBuilder';
    }

    return $classname;
}

add_filter(
    'woocommerce_product_class',
    'boxbuilder_product_class',
    10,
    4
);

function boxbuilder_activate() {

    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Tipos de producto de otros plugins de cajas/packs.
    $legacy_types = apply_filters(
        'boxbuilder_legacy_product_types',
        array( 'bundle', 'woosb', 'yith_bundle', 'mix-and-match' )
    );

    $product_ids = get_posts(
        array(
            'post_type'   => 'product',
            'post_status' => array( 'publish', 'draft', 'private' ),
            'numberposts' => -1,
            'fields'      => 'ids',
            'tax_query'   => array(
                array(
                    'taxonomy' => 'product_type',
                    'field'    => 'slug',
                    'terms'    => $legacy_types,
                ),
            ),
        )
    );

    foreach ( $product_ids as $product_id ) {

        // Si ya tiene configuración de BoxBuilder, no la tocamos.
        if ( '' !== get_post_meta( $product_id, '_boxbuilder_mode', true ) ) {
            continue;
        }

        // Configuración por defecto.
        update_post_meta( $product_id, '_boxbuilder_mode', 'custom' );
        update_post_meta( $product_id, '_boxbuilder_pricing', 'fixed' );
        update_post_meta( $product_id, '_boxbuilder_allow_extras', 'yes' );
        update_post_meta( $product_id, '_boxbuilder_min_products', 1 );
        update_post_meta( $product_id, '_boxbuilder_max_products', '' );

        // Cambiar el tipo de producto a BoxBuilder.
        wp_set_object_terms( $product_id, 'boxbuilder', 'product_type' );

        wc_delete_product_transients( $product_id );
    }
}

register_activation_hook( __FILE__, 'boxbuilder_activate' );
