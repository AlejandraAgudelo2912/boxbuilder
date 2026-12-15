## Bloque PHP para etiquetas `unit_qty`

Este fragmento añade el metadato `unit_qty` a los elementos de pedido generados por **BoxBuilder** a partir de la cantidad (`quantity`) del artículo en el carrito. Garantiza un valor entero positivo mínimo de `1`.

### Código

```php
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
```
