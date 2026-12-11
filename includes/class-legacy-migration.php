<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Convierte las cajas de otros plugins (principalmente WPC Product Bundles)
 * en cajas BoxBuilder con una configuración básica.
 */
class BoxBuilder_Legacy_Migration {

    const VERSION_OPTION = 'boxbuilder_legacy_migration';
    const NOTICE_OPTION  = 'boxbuilder_migration_notice';
    const CURRENT        = '2';

    public static function init() {
        add_action( 'admin_init', array( __CLASS__, 'maybe_run' ) );
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
    }

    /**
     * Se ejecuta una sola vez por versión de la migración, también en
     * instalaciones que ya tenían el plugin activado.
     */
    public static function maybe_run() {

        if ( ! class_exists( 'WooCommerce' ) || ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        if ( self::CURRENT === get_option( self::VERSION_OPTION ) ) {
            return;
        }

        self::run();
    }

    public static function run() {

        $legacy_types = self::get_legacy_types();
        $statuses     = array( 'publish', 'draft', 'private', 'pending' );

        $by_type = get_posts(
            array(
                'post_type'   => 'product',
                'post_status' => $statuses,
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

        // Cajas ya convertidas con una versión anterior: conservan el meta de WPC.
        $by_meta = get_posts(
            array(
                'post_type'    => 'product',
                'post_status'  => $statuses,
                'numberposts'  => -1,
                'fields'       => 'ids',
                'meta_key'     => 'woosb_ids', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_compare' => 'EXISTS',
            )
        );

        $notice = array();

        foreach ( array_unique( array_merge( $by_type, $by_meta ) ) as $product_id ) {
            $skipped = self::convert_box( absint( $product_id ), $legacy_types );

            if ( ! empty( $skipped ) ) {
                $notice[ $product_id ] = $skipped;
            }
        }

        if ( ! empty( $notice ) ) {
            update_option( self::NOTICE_OPTION, $notice, false );
        }

        update_option( self::VERSION_OPTION, self::CURRENT );
    }

    private static function get_legacy_types() {

        return apply_filters(
            'boxbuilder_legacy_product_types',
            array( 'bundle', 'woosb', 'yith_bundle', 'mix-and-match' )
        );
    }

    /**
     * @return string[] Nombres de los productos que no se han podido copiar.
     */
    private static function convert_box( $product_id, $legacy_types ) {

        $types = wp_get_object_terms( $product_id, 'product_type', array( 'fields' => 'slugs' ) );

        if ( is_wp_error( $types ) ) {
            return array();
        }

        $is_legacy = (bool) array_intersect( $types, $legacy_types );
        $is_box    = in_array( 'boxbuilder', $types, true );

        if ( ! $is_legacy && ! $is_box ) {
            return array();
        }

        $has_mode       = '' !== get_post_meta( $product_id, '_boxbuilder_mode', true );
        $saved_products = get_post_meta( $product_id, '_boxbuilder_products', true );
        $needs_items    = empty( $saved_products );

        // Caja que ya tiene configuración y productos: no se toca.
        if ( $has_mode && ! $needs_items ) {
            return array();
        }

        $skipped = array();
        $items   = $needs_items ? self::read_wpc_items( $product_id, $skipped ) : array();

        if ( ! $has_mode ) {
            // Configuración básica por defecto.
            update_post_meta( $product_id, '_boxbuilder_mode', 'custom' );
            update_post_meta( $product_id, '_boxbuilder_pricing', 'fixed' );
            update_post_meta( $product_id, '_boxbuilder_allow_extras', 'yes' );
            update_post_meta( $product_id, '_boxbuilder_min_products', 1 );
            update_post_meta( $product_id, '_boxbuilder_max_products', '' );
        }

        if ( ! empty( $items ) ) {
            $settings    = array();
            $total_units = 0;
            $sum_price   = 0.0;

            foreach ( $items as $item_id => $quantity ) {
                // Mínimo 0 por producto para que se pueda cambiar por otro;
                // el mínimo de unidades de la caja se controla con el global.
                $settings[ $item_id ] = array(
                    'min'      => 0,
                    'max'      => '',
                    'default'  => $quantity,
                    'required' => 'no',
                );

                $total_units += $quantity;
                $component    = wc_get_product( $item_id );
                $sum_price   += $component ? (float) $component->get_price() * $quantity : 0;
            }

            update_post_meta( $product_id, '_boxbuilder_products', $settings );
            // Caja prediseñada modificable: arranca con el contenido original.
            update_post_meta( $product_id, '_boxbuilder_mode', 'fixed' );
            update_post_meta( $product_id, '_boxbuilder_pricing', 'fixed' );
            // No se puede quedar por debajo de las unidades originales.
            update_post_meta( $product_id, '_boxbuilder_min_products', $total_units );

            // Si la caja de WPC calculaba el precio sola, no hay precio propio:
            // se usa la suma del contenido original.
            if (
                (float) get_post_meta( $product_id, '_regular_price', true ) <= 0
                && (float) get_post_meta( $product_id, '_price', true ) <= 0
            ) {
                $sum_price = round( $sum_price, wc_get_price_decimals() );

                update_post_meta( $product_id, '_regular_price', $sum_price );
                update_post_meta( $product_id, '_price', $sum_price );
            }
        }

        if ( $is_legacy ) {
            wp_set_object_terms( $product_id, 'boxbuilder', 'product_type' );
        }

        wc_delete_product_transients( $product_id );

        return $skipped;
    }

    /**
     * Lee el contenido de una caja de WPC Product Bundles.
     *
     * WPC guarda los productos en el meta «woosb_ids» como texto:
     * «ID/cantidad,ID/cantidad». Se admite también un prefijo «clave:».
     *
     * @return array<int,int> ID de producto => cantidad.
     */
    private static function read_wpc_items( $box_id, &$skipped ) {

        $raw = get_post_meta( $box_id, 'woosb_ids', true );

        if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
            return array();
        }

        $items = array();

        foreach ( explode( ',', $raw ) as $entry ) {
            $entry = trim( $entry );

            if ( '' === $entry ) {
                continue;
            }

            $colon = strpos( $entry, ':' );

            if ( false !== $colon ) {
                $entry = substr( $entry, $colon + 1 );
            }

            $parts      = explode( '/', $entry );
            $product_id = isset( $parts[0] ) && ctype_digit( trim( $parts[0] ) )
                ? absint( $parts[0] )
                : 0;
            $quantity   = isset( $parts[1] ) && is_numeric( $parts[1] )
                ? max( 1, (int) round( (float) $parts[1] ) )
                : 1;

            if ( ! $product_id || $product_id === $box_id ) {
                continue;
            }

            $component = wc_get_product( $product_id );

            if ( ! $component ) {
                continue;
            }

            $is_valid = $component->is_type( 'simple' );

            if ( $component->is_type( 'variation' ) ) {
                $parent   = wc_get_product( $component->get_parent_id() );
                $is_valid = $parent && $parent->is_type( 'variable' );
            }

            if ( ! $is_valid ) {
                $skipped[] = $component->get_name();
                continue;
            }

            $items[ $product_id ] = isset( $items[ $product_id ] )
                ? $items[ $product_id ] + $quantity
                : $quantity;
        }

        return $items;
    }

    public static function render_notice() {

        $notice = get_option( self::NOTICE_OPTION );

        if ( empty( $notice ) || ! is_array( $notice ) || ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        echo '<div class="notice notice-warning is-dismissible"><p><strong>BoxBuilder:</strong> '
            . esc_html__( 'al convertir las cajas del plugin anterior, estos productos no se han podido copiar (solo se admiten productos simples o variaciones concretas). Añádelos a mano en la caja:', 'boxbuilder-woocommerce' )
            . '</p><ul style="list-style:disc;margin-left:20px;">';

        foreach ( $notice as $box_id => $names ) {
            $title = get_the_title( $box_id );
            $link  = get_edit_post_link( $box_id );

            echo '<li><a href="' . esc_url( (string) $link ) . '">' . esc_html( $title ) . '</a>: '
                . esc_html( implode( ', ', (array) $names ) ) . '</li>';
        }

        echo '</ul></div>';

        delete_option( self::NOTICE_OPTION );
    }
}
