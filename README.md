** Bloque php para etiquetas unidadades_qty **

<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter(
    'boxbuilder_order_item_extra_meta',
    function ( $meta, $item, $cart_item ) {

        $boxes = isset( $cart_item['quantity'] ) ? absint( $cart_item['quantity'] ) : 1;

        $meta['unit_qty'] = max( 1, $boxes );

        return $meta;
    },
    10,
    3
);
