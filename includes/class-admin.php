<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class BoxBuilder_Admin {

    const STYLE_OPTION_NAME = 'boxbuilder_style_options';
    const STYLE_SETTINGS_GROUP = 'boxbuilder_style_settings';

    private $product_selector;

    public function __construct() {

        $this->product_selector = new BoxBuilder_Product_Selector();

        add_action(
            'admin_enqueue_scripts',
            array( $this, 'enqueue_admin_assets' )
        );
        add_action(
            'admin_menu',
            array( $this, 'add_style_settings_page' )
        );
        add_action(
            'admin_init',
            array( $this, 'register_style_settings' )
        );

        add_filter(
            'woocommerce_product_data_tabs',
            array( $this, 'add_product_tab' )
        );

        add_action(
            'woocommerce_product_data_panels',
            array( $this, 'render_product_panel' )
        );

        add_action(
            'woocommerce_admin_process_product_object',
            array( $this, 'save_product_data' )
        );
    }

    public static function get_default_style_options() {

        return array(
            'primary'      => '#c0262d',
            'primary_dark' => '#1e4d2b',
            'primary_light' => '#e4efd0',
            'border'        => '#d9e6c3',
            'text'          => '#1b3a26',
            'muted'         => '#5f7767',
            'surface'       => '#ffffff',
            'background'    => '#f5f9ee',
        );
    }

    public static function get_style_options() {

        $options  = self::get_default_style_options();
        $stored   = get_option( self::STYLE_OPTION_NAME, array() );

        if ( ! is_array( $stored ) ) {
            return $options;
        }

        foreach ( $options as $key => $default ) {
            if ( isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) ) {
                $color = sanitize_hex_color( $stored[ $key ] );

                if ( $color ) {
                    $options[ $key ] = $color;
                }
            }
        }

        return $options;
    }

    public function add_style_settings_page() {

        add_submenu_page(
            'woocommerce',
            __( 'Estilos de BoxBuilder', 'boxbuilder-woocommerce' ),
            __( 'Estilos BoxBuilder', 'boxbuilder-woocommerce' ),
            'manage_woocommerce',
            'boxbuilder-style-settings',
            array( $this, 'render_style_settings_page' )
        );
    }

    public function register_style_settings() {

        register_setting(
            self::STYLE_SETTINGS_GROUP,
            self::STYLE_OPTION_NAME,
            array(
                'type'              => 'array',
                'sanitize_callback' => array( $this, 'sanitize_style_options' ),
                'default'           => self::get_default_style_options(),
            )
        );

        add_filter(
            'option_page_capability_' . self::STYLE_SETTINGS_GROUP,
            function () {
                return 'manage_woocommerce';
            }
        );
    }

    public function sanitize_style_options( $input ) {

        $defaults = self::get_default_style_options();

        // Botón «Restablecer valores predeterminados»: se vuelve a la paleta original.
        if ( isset( $_POST['boxbuilder_reset_styles'] ) ) {
            add_settings_error(
                self::STYLE_OPTION_NAME,
                'styles_reset',
                __( 'Se han restablecido los colores predeterminados.', 'boxbuilder-woocommerce' ),
                'updated'
            );

            return $defaults;
        }

        $input    = is_array( $input ) ? $input : array();
        $options  = array();

        foreach ( $defaults as $key => $default ) {
            $color = isset( $input[ $key ] ) && is_string( $input[ $key ] )
                ? sanitize_hex_color( $input[ $key ] )
                : false;

            if ( $color ) {
                $options[ $key ] = $color;
                continue;
            }

            $options[ $key ] = $default;

            if ( isset( $input[ $key ] ) && '' !== $input[ $key ] ) {
                add_settings_error(
                    self::STYLE_OPTION_NAME,
                    'invalid_' . $key,
                    sprintf(
                        /* translators: %s: etiqueta del color. */
                        __( 'El valor del color «%s» no es válido. Se ha restaurado su valor predeterminado.', 'boxbuilder-woocommerce' ),
                        $key
                    ),
                    'error'
                );
            }
        }

        return $options;
    }

    public function render_style_settings_page() {

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'No tienes permisos para cambiar estos ajustes.', 'boxbuilder-woocommerce' ) );
        }

        $options = self::get_style_options();
        $labels  = array(
            'primary'       => __( 'Color principal', 'boxbuilder-woocommerce' ),
            'primary_dark'  => __( 'Color principal oscuro', 'boxbuilder-woocommerce' ),
            'primary_light' => __( 'Color principal claro', 'boxbuilder-woocommerce' ),
            'border'        => __( 'Color de bordes', 'boxbuilder-woocommerce' ),
            'text'          => __( 'Color de texto', 'boxbuilder-woocommerce' ),
            'muted'         => __( 'Color de texto secundario', 'boxbuilder-woocommerce' ),
            'surface'       => __( 'Color de las tarjetas', 'boxbuilder-woocommerce' ),
            'background'    => __( 'Color de fondo', 'boxbuilder-woocommerce' ),
        );

        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Estilos de BoxBuilder', 'boxbuilder-woocommerce' ); ?></h1>
            <p><?php esc_html_e( 'Personaliza los colores del constructor de cajas. Los cambios se aplican a todos los productos BoxBuilder.', 'boxbuilder-woocommerce' ); ?></p>
            <?php settings_errors(); ?>
            <form action="options.php" method="post">
                <?php settings_fields( self::STYLE_SETTINGS_GROUP ); ?>
                <table class="form-table" role="presentation">
                    <tbody>
                        <?php foreach ( $labels as $key => $label ) : ?>
                            <tr>
                                <th scope="row">
                                    <label for="boxbuilder-style-<?php echo esc_attr( $key ); ?>">
                                        <?php echo esc_html( $label ); ?>
                                    </label>
                                </th>
                                <td>
                                    <input
                                        type="color"
                                        id="boxbuilder-style-<?php echo esc_attr( $key ); ?>"
                                        name="<?php echo esc_attr( self::STYLE_OPTION_NAME . '[' . $key . ']' ); ?>"
                                        value="<?php echo esc_attr( $options[ $key ] ); ?>"
                                    >
                                    <code><?php echo esc_html( $options[ $key ] ); ?></code>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="submit">
                    <?php submit_button( __( 'Guardar colores', 'boxbuilder-woocommerce' ), 'primary', 'submit', false ); ?>
                    <?php
                    submit_button(
                        __( 'Restablecer valores predeterminados', 'boxbuilder-woocommerce' ),
                        'secondary',
                        'boxbuilder_reset_styles',
                        false,
                        array(
                            'onclick' => 'return confirm("' . esc_js( __( '¿Restablecer todos los colores a sus valores predeterminados? Se perderán tus colores personalizados.', 'boxbuilder-woocommerce' ) ) . '");',
                        )
                    );
                    ?>
                </p>
            </form>
        </div>
        <?php
    }

    public function enqueue_admin_assets( $hook ) {

        // Solo necesitamos el script en las pantallas de productos.
        if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
            return;
        }

        $screen = get_current_screen();

        if ( ! $screen || 'product' !== $screen->post_type ) {
            return;
        }

        wp_enqueue_media();

        wp_enqueue_script(
            'boxbuilder-admin-product-selector',
            BOXBUILDER_URL . 'assets/js/admin-product-selector.js',
            array( 'jquery', 'selectWoo', 'jquery-ui-sortable' ),
            filemtime( BOXBUILDER_PATH . 'assets/js/admin-product-selector.js' ),
            true
        );
    }

    public function add_product_tab( $tabs ) {

        $tabs['boxbuilder'] = array(
            'label'    => __( 'BoxBuilder', 'boxbuilder-woocommerce' ),
            'target'   => 'boxbuilder_product_data',
            'class'    => array( 'show_if_boxbuilder' ),
            'priority' => 80,
        );

        return $tabs;
    }

    public function render_product_panel() {

        global $post;

        $product = wc_get_product( $post->ID );

        if ( ! $product ) {
            return;
        }

        $current_mode = 'custom' === $product->get_meta( '_boxbuilder_mode', true )
            ? 'custom'
            : 'fixed';
        // Las cajas con el antiguo modo «adjusted» se muestran como precio fijo.
        $current_pricing = in_array(
            $product->get_meta( '_boxbuilder_pricing', true ),
            array( 'fixed', 'adjusted' ),
            true
        )
            ? 'fixed'
            : 'dynamic';
        $allow_extras = 'no' === $product->get_meta( '_boxbuilder_allow_extras', true )
            ? 'no'
            : 'yes';
        $box_display_name = $product->get_meta( '_boxbuilder_display_name', true );
        $box_display_name = is_string( $box_display_name ) ? $box_display_name : '';
        $box_image_id     = absint( $product->get_meta( '_boxbuilder_image_id', true ) );
        $box_image_preview = $box_image_id
            ? wp_get_attachment_image( $box_image_id, 'thumbnail' )
            : '';

        ?>
        <div id="boxbuilder_product_data"
            class="panel woocommerce_options_panel hidden show_if_boxbuilder">

            <div class="options_group show_if_boxbuilder">
                <?php
                woocommerce_wp_text_input(
                    array(
                        'id'          => '_boxbuilder_display_name',
                        'label'       => __( 'Nombre de la caja', 'boxbuilder-woocommerce' ),
                        'description' => __( 'Nombre mostrado en la tarjeta fija del constructor. Si se deja vacío, se usa el nombre del producto de WooCommerce.', 'boxbuilder-woocommerce' ),
                        'desc_tip'    => true,
                        'value'       => $box_display_name,
                    )
                );
                ?>

                <p class="form-field">
                    <label for="_boxbuilder_image_id"><?php esc_html_e( 'Imagen de la caja', 'boxbuilder-woocommerce' ); ?></label>
                    <input
                        type="hidden"
                        id="_boxbuilder_image_id"
                        name="_boxbuilder_image_id"
                        value="<?php echo esc_attr( $box_image_id ); ?>"
                    >
                    <span
                        id="boxbuilder-box-image-preview"
                        class="boxbuilder-box-image-preview"
                        data-empty-text="<?php esc_attr_e( 'Se usará la imagen destacada del producto si no eliges otra.', 'boxbuilder-woocommerce' ); ?>"
                    >
                        <?php if ( $box_image_preview ) : ?>
                            <?php echo wp_kses_post( $box_image_preview ); ?>
                        <?php else : ?>
                            <span><?php esc_html_e( 'Se usará la imagen destacada del producto si no eliges otra.', 'boxbuilder-woocommerce' ); ?></span>
                        <?php endif; ?>
                    </span>
                    <button type="button" class="button" id="boxbuilder-select-box-image">
                        <?php esc_html_e( 'Elegir imagen', 'boxbuilder-woocommerce' ); ?>
                    </button>
                    <button type="button" class="button" id="boxbuilder-remove-box-image" <?php disabled( ! $box_image_id ); ?>>
                        <?php esc_html_e( 'Quitar imagen', 'boxbuilder-woocommerce' ); ?>
                    </button>
                </p>
            </div>

            <div class="options_group">

                <?php
                woocommerce_wp_select(
                    array(
                        'id'          => '_boxbuilder_mode',
                        'label'       => __( 'Modalidad de caja', 'boxbuilder-woocommerce' ),
                        'description' => __( 'Prediseñada: comienza con las cantidades predeterminadas. Personalizada: comienza desde cero o desde los mínimos obligatorios.', 'boxbuilder-woocommerce' ),
                        'desc_tip'    => true,
                        'value'       => $current_mode,
                        'options'     => array(
                            'fixed'  => __( 'Caja prediseñada modificable', 'boxbuilder-woocommerce' ),
                            'custom' => __( 'Caja personalizada desde cero', 'boxbuilder-woocommerce' ),
                        ),
                    )
                );
                ?>

            </div>

            <div class="options_group">

                <?php
                woocommerce_wp_select(
                    array(
                        'id'          => '_boxbuilder_pricing',
                        'label'       => __( 'Sistema de precios', 'boxbuilder-woocommerce' ),
                        'description' => __( 'Precio fijo: el cliente paga el precio de la caja (campo «Precio» de arriba) más los productos adicionales que añada con el buscador. Suma de productos: el precio regular de WooCommerce se calcula al guardar con los productos y cantidades predeterminadas; durante la compra se cobra la suma de los productos que elija el cliente.', 'boxbuilder-woocommerce' ),
                        'desc_tip'    => true,
                        'value'       => $current_pricing,
                        'options'     => array(
                            'fixed'   => __( 'Precio fijo de la caja', 'boxbuilder-woocommerce' ),
                            'dynamic' => __( 'Suma de los productos elegidos', 'boxbuilder-woocommerce' ),
                        ),
                    )
                );

                woocommerce_wp_checkbox(
                    array(
                        'id'          => '_boxbuilder_allow_extras',
                        'label'       => __( 'Productos adicionales', 'boxbuilder-woocommerce' ),
                        'description' => __( 'Permitir que el comprador busque y añada otros productos simples o variaciones.', 'boxbuilder-woocommerce' ),
                        'value'       => $allow_extras,
                        'cbvalue'     => 'yes',
                    )
                );
                ?>

            </div>

            <div class="options_group">

                <?php
                woocommerce_wp_text_input(
                    array(
                        'id'                => '_boxbuilder_min_products',
                        'label'             => __( 'Cantidad mínima', 'boxbuilder-woocommerce' ),
                        'description'       => __( 'Número mínimo de productos que deberá contener la caja.', 'boxbuilder-woocommerce' ),
                        'desc_tip'          => true,
                        'type'              => 'number',
                        'custom_attributes' => array(
                            'min'  => '0',
                            'step' => '1',
                        ),
                    )
                );

                woocommerce_wp_text_input(
                    array(
                        'id'                => '_boxbuilder_max_products',
                        'label'             => __( 'Cantidad máxima', 'boxbuilder-woocommerce' ),
                        'description'       => __( 'Limita las unidades totales de la caja y el número de productos distintos configurados. Déjalo vacío si no hay límite.', 'boxbuilder-woocommerce' ),
                        'desc_tip'          => true,
                        'type'              => 'number',
                        'custom_attributes' => array(
                            'min'  => '0',
                            'step' => '1',
                        ),
                    )
                );
                ?>

            </div>

            <?php
            // Buscador de productos y variaciones.
            $this->product_selector->render_field( $product );
            ?>

            <?php // Centinela: va al final del panel para detectar formularios recortados por el servidor. ?>
            <input type="hidden" name="boxbuilder_form_present" value="1">

        </div>
        <?php
    }


    public function save_product_data( $product ) {

        if ( 'boxbuilder' !== $product->get_type() ) {
            return;
        }

        $nonce = isset( $_POST['woocommerce_meta_nonce'] ) && is_scalar( $_POST['woocommerce_meta_nonce'] )
            ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) )
            : '';

        if (
            ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
            || ! current_user_can( 'edit_post', $product->get_id() )
            || ! wp_verify_nonce( $nonce, 'woocommerce_save_data' )
        ) {
            return;
        }

        // Si el formulario de BoxBuilder no llegó completo (p. ej. por max_input_vars
        // o un WAF), no se toca la configuración existente.
        if ( empty( $_POST['boxbuilder_form_present'] ) ) {
            if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
                WC_Admin_Meta_Boxes::add_error(
                    __( 'BoxBuilder: el formulario llegó incompleto y no se ha modificado la configuración de la caja. Revisa el límite max_input_vars del servidor.', 'boxbuilder-woocommerce' )
                );
            }

            return;
        }

        $errors = array();
        $min    = $product->get_min_products();
        $max = $product->get_max_products();

        if ( isset( $_POST['_boxbuilder_min_products'] ) ) {
            $raw_min = wp_unslash( $_POST['_boxbuilder_min_products'] );

            if ( is_scalar( $raw_min ) && '' === (string) $raw_min ) {
                $min = 0;
            } elseif ( ! is_scalar( $raw_min ) || ! ctype_digit( (string) $raw_min ) ) {
                $errors[] = __( 'La cantidad mínima global debe ser un entero no negativo.', 'boxbuilder-woocommerce' );
            } else {
                $min = absint( $raw_min );
            }
        }

        if ( isset( $_POST['_boxbuilder_max_products'] ) ) {
            $raw_max = wp_unslash( $_POST['_boxbuilder_max_products'] );

            if ( ! is_scalar( $raw_max ) ) {
                $errors[] = __( 'La cantidad máxima global no es válida.', 'boxbuilder-woocommerce' );
            } else {
                $raw_max = sanitize_text_field( (string) $raw_max );

                if ( '' === $raw_max ) {
                    $max = '';
                } elseif ( ctype_digit( $raw_max ) ) {
                    $max = absint( $raw_max );
                } else {
                    $errors[] = __( 'La cantidad máxima global debe ser un entero no negativo o estar vacía.', 'boxbuilder-woocommerce' );
                }
            }
        }

        $items   = $this->product_selector->get_submitted_products( $product->get_id() );
        $dropped = $this->product_selector->get_dropped_products();

        if ( ! empty( $dropped ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
            WC_Admin_Meta_Boxes::add_error(
                sprintf(
                    /* translators: %s: lista de productos. */
                    __( 'BoxBuilder: estos productos no son compatibles y no se han añadido (usa productos simples o variaciones concretas): %s', 'boxbuilder-woocommerce' ),
                    implode( ', ', $dropped )
                )
            );
        }

        $errors = array_merge( $errors, WC_Product_BoxBuilder::validate_limits( $max, $items ) );

        if ( '' !== $max && $min > $max ) {
            $errors[] = __( 'La cantidad mínima global no puede superar la cantidad máxima global.', 'boxbuilder-woocommerce' );
        }

        // Guardado parcial: si hay errores se conservan los productos y límites
        // anteriores, pero los ajustes generales sí se guardan.
        $blocked = ! empty( $errors );

        if ( $blocked && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
            foreach ( array_unique( $errors ) as $error ) {
                WC_Admin_Meta_Boxes::add_error( $error );
            }

            WC_Admin_Meta_Boxes::add_error(
                __( 'BoxBuilder: se han guardado los ajustes generales, pero NO los productos ni los límites. Corrige los errores indicados e inténtalo de nuevo.', 'boxbuilder-woocommerce' )
            );
        }

        if ( isset( $_POST['_boxbuilder_display_name'] ) && is_scalar( $_POST['_boxbuilder_display_name'] ) ) {
            $product->update_meta_data(
                '_boxbuilder_display_name',
                sanitize_text_field( wp_unslash( $_POST['_boxbuilder_display_name'] ) )
            );
        }

        if ( isset( $_POST['_boxbuilder_image_id'] ) && is_scalar( $_POST['_boxbuilder_image_id'] ) ) {
            $box_image_id = absint( wp_unslash( $_POST['_boxbuilder_image_id'] ) );

            if ( $box_image_id && ! wp_attachment_is_image( $box_image_id ) ) {
                $box_image_id = 0;
            }

            $product->update_meta_data( '_boxbuilder_image_id', $box_image_id );
        }

        if ( isset( $_POST['_boxbuilder_mode'] ) && is_scalar( $_POST['_boxbuilder_mode'] ) ) {
            $mode = sanitize_key( wp_unslash( $_POST['_boxbuilder_mode'] ) );

            if ( in_array( $mode, array( 'fixed', 'custom' ), true ) ) {
                $product->update_meta_data( '_boxbuilder_mode', $mode );
            }
        }

        if ( isset( $_POST['_boxbuilder_pricing'] ) && is_scalar( $_POST['_boxbuilder_pricing'] ) ) {
            $pricing = sanitize_key( wp_unslash( $_POST['_boxbuilder_pricing'] ) );

            if ( in_array( $pricing, array( 'fixed', 'dynamic' ), true ) ) {
                $product->update_meta_data( '_boxbuilder_pricing', $pricing );
            }
        }

        $product->update_meta_data(
            '_boxbuilder_allow_extras',
            isset( $_POST['_boxbuilder_allow_extras'] )
                && is_scalar( $_POST['_boxbuilder_allow_extras'] )
                && 'yes' === sanitize_key( wp_unslash( $_POST['_boxbuilder_allow_extras'] ) )
                    ? 'yes'
                    : 'no'
        );

        if ( ! $blocked ) {
            $product->update_meta_data( '_boxbuilder_min_products', $min );
            $product->update_meta_data( '_boxbuilder_max_products', $max );
            $product->update_meta_data( '_boxbuilder_products', $items );

            if ( 'dynamic' === $product->get_pricing_mode() ) {
                $default_selection = array();

                foreach ( $items as $item_id => $settings ) {
                    $default_selection[ $item_id ] = $settings['default'];
                }

                $calculated_price = $product->calculate_price( $default_selection );
                $product->set_regular_price( $calculated_price );
                $product->set_price( $calculated_price );
            }
        }
    }
}
