<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Impuestos de las cajas: una sola línea, con los tipos de sus componentes.
 */
class BoxBuilder_Taxes {

    const PARTS_KEY  = 'boxbuilder_tax_parts';
    const PARTS_META = '_boxbuilder_tax_parts';

    public function __construct() {

        add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this, 'cart_item_rates' ), 99, 3 );
        add_filter( 'woocommerce_calc_tax', array( $this, 'keep_inclusive_cents' ), 99, 4 );
        add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_parts' ), 20, 3 );
        add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'order_item_taxes' ), 20, 2 );
        add_filter( 'wpo_wcpdf_raw_order_totals', array( $this, 'invoice_totals' ), 10, 2 );
    }

    public function cart_item_rates( $rates, $item, $cart ) {

        $line = $item->object;

        if ( empty( $line['boxbuilder_items'] ) || ! $item->taxable ) {
            return $rates;
        }

        $box = wc_get_product( $line['product_id'] );

        if ( ! $box instanceof WC_Product_BoxBuilder ) {
            return $rates;
        }

        $replacements = isset( $line['boxbuilder_replacements'] ) ? $line['boxbuilder_replacements'] : array();
        $allocations  = $this->get_allocations( $box, $line['boxbuilder_items'], $replacements );
        $customer     = $cart->get_customer();
        $inclusive    = wc_prices_include_tax();
        $parts        = array();
        $sum          = 0.0;

        foreach ( $allocations as $allocation ) {
            $product = $allocation['product'];
            $taxable = 'taxable' === $product->get_tax_status();
            $class   = $product->get_tax_class();
            $net     = $allocation['amount'];

            // Con precios IVA incluido, la base sale del tipo de la tienda.
            if ( $inclusive && $taxable ) {
                $net -= array_sum( WC_Tax::calc_tax( $net, WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) ), true ) );
            }

            $key = $taxable ? 'class:' . $class : 'none';

            if ( ! isset( $parts[ $key ] ) ) {
                $parts[ $key ] = array(
                    'taxable'   => $taxable,
                    'tax_class' => $class,
                    'share'     => 0.0,
                    'rate_ids'  => array(),
                );
            }

            $parts[ $key ]['share'] += $net;
            $sum                    += $net;
        }

        if ( $sum <= 0 ) {
            return $rates;
        }

        $weighted = array();

        foreach ( $parts as &$part ) {
            $part['share'] /= $sum;
            $part_rates     = $part['taxable'] ? WC_Tax::get_rates( $part['tax_class'], $customer ) : array();
            $part['rate_ids'] = array_keys( $part_rates );

            foreach ( WC_Tax::calc_tax( $part['share'], $part_rates, false ) as $rate_id => $tax ) {
                if ( ! isset( $weighted[ $rate_id ] ) ) {
                    $weighted[ $rate_id ]             = $part_rates[ $rate_id ];
                    $weighted[ $rate_id ]['rate']     = 0.0;
                    $weighted[ $rate_id ]['compound'] = 'no';
                    $weighted[ $rate_id ]['boxbuilder'] = true;
                }

                $weighted[ $rate_id ]['rate'] += 100 * $tax;
            }
        }
        unset( $part );

        $cart->cart_contents[ $item->key ][ self::PARTS_KEY ] = array_values( $parts );

        $this->keep_box_price( $item, $parts, $weighted, $customer );

        return $weighted;
    }

    private function keep_box_price( $item, $parts, $weighted, $customer ) {

        if ( ! $item->price_includes_tax ) {
            return;
        }

        $exempt = $customer && $customer->get_is_vat_exempt();

        // Tipo ponderado en el país de la tienda.
        $base_rate = 0.0;

        foreach ( $parts as $part ) {
            if ( $part['taxable'] ) {
                $base_rate += $part['share'] * array_sum( WC_Tax::calc_tax( 1, WC_Tax::get_base_tax_rates( $part['tax_class'] ), false ) );
            }
        }

        $net  = $item->price / ( 1 + $base_rate );
        $rate = array_sum( array_column( $weighted, 'rate' ) ) / 100;

        if ( ! apply_filters( 'woocommerce_adjust_non_base_location_prices', true ) ) {
            if ( $exempt ) {
                $item->price = $net * ( 1 + $rate );
            }
            return;
        }

        $box_base = WC_Tax::get_base_tax_rates( $item->product->get_tax_class( 'unfiltered' ) );

        if ( ! $exempt && $weighted === $box_base ) {
            $item->price = $net * ( 1 + $rate );
            return;
        }

        // Inversa de la retirada del IVA de la caja que WooCommerce aplicará después.
        $item->price = $net / ( 1 - array_sum( WC_Tax::calc_tax( 1, $box_base, true ) ) );
    }

    public function keep_inclusive_cents( $taxes, $price, $rates, $inclusive ) {

        $first = reset( $rates );

        if (
            ! $inclusive
            || empty( $first['boxbuilder'] )
            || 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' )
        ) {
            return $taxes;
        }

        return $this->distribute_cents( $taxes, round( array_sum( $taxes ) ) );
    }

    private function distribute_cents( $taxes, $target ) {

        $rounded = array_map( 'floor', $taxes );
        $missing = (int) ( $target - array_sum( $rounded ) );
        $rest    = array();

        foreach ( $taxes as $rate_id => $tax ) {
            $rest[ $rate_id ] = $tax - $rounded[ $rate_id ];
        }

        arsort( $rest );

        foreach ( array_slice( array_keys( $rest ), 0, max( 0, $missing ) ) as $rate_id ) {
            ++$rounded[ $rate_id ];
        }

        return $rounded;
    }

    private function get_allocations( $box, $selection, $replacements ) {

        $configured = $box->get_box_items();
        $replaced   = array_map( 'absint', array_values( (array) $replacements ) );
        $fixed      = 'fixed' === $box->get_pricing_mode();
        $included   = array();
        $extras     = array();

        foreach ( $selection as $item_id => $quantity ) {
            $product  = wc_get_product( $item_id );
            $quantity = absint( $quantity );

            if ( ! $product || ! $quantity ) {
                continue;
            }

            $entry = array(
                'product'  => $product,
                'quantity' => $quantity,
                'amount'   => max( 0, (float) $product->get_price() * $quantity ),
            );

            if ( $fixed && ( isset( $configured[ $item_id ] ) || in_array( absint( $item_id ), $replaced, true ) ) ) {
                $included[] = $entry;
            } else {
                $extras[] = $entry;
            }
        }

        // El precio fijo se reparte según el valor de cada componente.
        if ( $included ) {
            $price  = max( 0, (float) $box->get_price() );
            $column = array_sum( array_column( $included, 'amount' ) ) > 0 ? 'amount' : 'quantity';
            $weight = array_sum( array_column( $included, $column ) );

            foreach ( $included as &$entry ) {
                $entry['amount'] = $price * $entry[ $column ] / $weight;
            }
            unset( $entry );
        }

        return array_merge( $included, $extras );
    }

    public function save_parts( $item, $cart_item_key, $values ) {

        if ( ! empty( $values['boxbuilder_items'] ) && ! empty( $values[ self::PARTS_KEY ] ) ) {
            $item->add_meta_data( self::PARTS_META, $values[ self::PARTS_KEY ], true );
        }
    }

    /** Recálculos del pedido (administración y checkout por bloques). */
    public function order_item_taxes( $item, $location ) {

        if ( ! $item instanceof WC_Order_Item_Product || 'taxable' !== $item->get_tax_status() ) {
            return;
        }

        $parts = $item->get_meta( self::PARTS_META, true );

        if ( ! is_array( $parts ) || empty( $parts ) ) {
            return;
        }

        $taxes = array(
            'total'    => array(),
            'subtotal' => array(),
        );

        foreach ( $parts as &$part ) {
            $rates = array();

            if ( $part['taxable'] ) {
                $location['tax_class'] = $part['tax_class'];
                $rates                 = WC_Tax::find_rates( $location );
            }

            $part['rate_ids'] = array_keys( $rates );
            $amounts          = array(
                'total'    => (float) $item->get_total(),
                'subtotal' => (float) $item->get_subtotal(),
            );

            foreach ( $amounts as $type => $amount ) {
                foreach ( WC_Tax::calc_tax( $amount * $part['share'], $rates, false ) as $rate_id => $tax ) {
                    $taxes[ $type ][ $rate_id ] = ( isset( $taxes[ $type ][ $rate_id ] ) ? $taxes[ $type ][ $rate_id ] : 0 ) + $tax;
                }
            }
        }
        unset( $part );

        $order = $item->get_order();

        if ( $order && $order->get_prices_include_tax() && 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
            $factor = pow( 10, wc_get_price_decimals() );

            foreach ( $amounts as $type => $amount ) {
                $cents = array();

                foreach ( $taxes[ $type ] as $rate_id => $tax ) {
                    $cents[ $rate_id ] = $tax * $factor;
                }

                $target = round( $amount * $factor + array_sum( $cents ) ) - round( $amount * $factor );

                foreach ( $this->distribute_cents( $cents, $target ) as $rate_id => $tax ) {
                    $taxes[ $type ][ $rate_id ] = $tax / $factor;
                }
            }
        }

        $item->set_taxes( $taxes );
        $item->update_meta_data( self::PARTS_META, $parts );
    }

    /** Bases por tipo, a partir de lo guardado en el pedido. */
    public function get_order_tax_bases( $order ) {

        $bases  = array();
        $exempt = 0.0;

        foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
            $total = (float) $item->get_total();
            $parts = $item instanceof WC_Order_Item_Product ? $item->get_meta( self::PARTS_META, true ) : '';
            $taxes = $item->get_taxes();
            $ids   = isset( $taxes['total'] ) ? array_keys( array_filter( $taxes['total'], 'strlen' ) ) : array();

            if ( ! is_array( $parts ) || empty( $parts ) ) {
                $parts = array(
                    array(
                        'share'    => 1,
                        'rate_ids' => $ids,
                    ),
                );
            }

            foreach ( $parts as $part ) {
                $rate_ids = array_intersect( $part['rate_ids'], $ids );

                if ( ! $rate_ids ) {
                    $exempt += $total * $part['share'];
                    continue;
                }

                foreach ( $rate_ids as $rate_id ) {
                    $bases[ $rate_id ] = ( isset( $bases[ $rate_id ] ) ? $bases[ $rate_id ] : 0 ) + $total * $part['share'];
                }
            }
        }

        $decimals = wc_get_price_decimals();
        $bases    = array_map(
            function ( $base ) use ( $decimals ) {
                return round( $base, $decimals );
            },
            $bases
        );
        $exempt = round( $exempt, $decimals );
        $net    = round( (float) $order->get_total() - (float) $order->get_total_tax(), $decimals );
        $diff   = round( $net - array_sum( $bases ) - $exempt, $decimals );

        // El céntimo de redondeo se asigna a la base mayor, para que la suma cuadre.
        if ( $bases && 0.0 !== $diff && abs( $diff ) <= ( count( $bases ) + 1 ) / pow( 10, $decimals ) ) {
            $largest            = array_search( max( $bases ), $bases, true );
            $bases[ $largest ] += $diff;
        }

        return array(
            'rates'  => $bases,
            'exempt' => $exempt,
            'total'  => $net,
        );
    }

    public function invoice_totals( $totals, $order ) {

        if ( ! is_array( $totals ) || ! $order instanceof WC_Order ) {
            return $totals;
        }

        $has_box = false;

        foreach ( $order->get_items() as $item ) {
            $has_box = $has_box || (bool) $item->get_meta( self::PARTS_META, true );
        }

        if ( ! $has_box ) {
            return $totals;
        }

        $bases = $this->get_order_tax_bases( $order );
        $args  = array( 'currency' => $order->get_currency() );
        $rows  = array();
        $row   = function ( $key, $label, $amount ) use ( &$rows, $args ) {
            $rows[ 'boxbuilder_' . $key ] = array(
                'label' => $label,
                'value' => wc_price( $amount, $args ),
            );
        };

        // Dos clases de impuesto con el mismo tipo se muestran en una sola fila.
        $groups = array();

        foreach ( $order->get_taxes() as $tax ) {
            $rate_id = $tax->get_rate_id();
            $name    = $tax->get_label();

            if ( false === strpos( $name, '%' ) && null !== $tax->get_rate_percent() ) {
                $name .= ' ' . wc_format_localized_decimal( $tax->get_rate_percent() ) . ' %';
            }

            if ( ! isset( $groups[ $name ] ) ) {
                $groups[ $name ] = array(
                    'id'   => $rate_id,
                    'base' => 0.0,
                    'tax'  => 0.0,
                );
            }

            $groups[ $name ]['base'] += isset( $bases['rates'][ $rate_id ] ) ? $bases['rates'][ $rate_id ] : 0;
            $groups[ $name ]['tax']  += (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
        }

        foreach ( $groups as $name => $group ) {
            $row( 'tax_rate_' . $group['id'], $name, $group['tax'] );
        }

        $row( 'tax_total', __( 'Total de impuestos', 'boxbuilder-woocommerce' ), $order->get_total_tax() );

        $result   = array();
        $inserted = false;

        foreach ( $totals as $key => $total ) {
            $is_tax = in_array( $key, array( 'tax', 'taxes' ), true ) || ( isset( $total['type'] ) && 'tax' === $total['type'] );

            if ( ! $inserted && ( $is_tax || 'order_total' === $key ) ) {
                $result  += $rows;
                $inserted = true;
            }

            if ( ! $is_tax ) {
                $result[ $key ] = $total;
            }
        }

        return $inserted ? $result : $result + $rows;
    }
}
