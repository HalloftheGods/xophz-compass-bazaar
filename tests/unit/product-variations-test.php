<?php
/**
 * Product options and variations from the editor: cleaning, limits and the
 * combination key a saved variation is matched by (pure parts only).
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$bazaar_root = dirname( __DIR__, 2 );
require_once $bazaar_root . '/includes/core/class-xophz-compass-bazaar-core-http-error.php';
require_once $bazaar_root . '/admin/class-xophz-compass-bazaar-admin-product-stock.php';
require_once $bazaar_root . '/admin/class-xophz-compass-bazaar-admin-product-variations.php';

$V = 'Xophz_Compass_Bazaar_Admin_Product_Variations';

// clean_options()
$options = $V::clean_options( json_decode( json_encode( [
  [ 'name' => ' Size ', 'values' => [ 'S', ' M ', 's', '', 'L|XL' ] ],
  [ 'name' => 'size', 'values' => [ 'Huge' ] ],
  [ 'name' => 'Color', 'values' => [ 'Red', 'Blue' ] ],
  [ 'name' => 'Empty', 'values' => [ '', '  ' ] ],
  [ 'name' => '', 'values' => [ 'x' ] ],
] ) ) );
check( 'options: trimmed, repeats and blanks dropped, | removed', $options, [
  [ 'name' => 'Size', 'values' => [ 'S', 'M', 'LXL' ] ],
  [ 'name' => 'Color', 'values' => [ 'Red', 'Blue' ] ],
] );
check( 'options: a JSON string from a form post', $V::clean_options( '[{"name":"Fit","values":["Slim"]}]' ), [ [ 'name' => 'Fit', 'values' => [ 'Slim' ] ] ] );
check( 'options: not a list gives none', $V::clean_options( 'nope' ), [] );
check_throws( 'options: four is too many', function () use ( $V ) {
  $V::clean_options( [
    [ 'name' => 'A', 'values' => [ '1' ] ], [ 'name' => 'B', 'values' => [ '1' ] ],
    [ 'name' => 'C', 'values' => [ '1' ] ], [ 'name' => 'D', 'values' => [ '1' ] ],
  ] );
} );
check_throws( 'options: 31 values is too many', function () use ( $V ) {
  $V::clean_options( [ [ 'name' => 'N', 'values' => range( 1, 31 ) ] ] );
} );

// wanted_type()
check( 'type: options make it variable', $V::wanted_type( (object) [ 'options' => [ [ 'name' => 'Size', 'values' => [ 'S' ] ] ] ] ), 'variable' );
check( 'type: an empty list makes it simple', $V::wanted_type( (object) [ 'options' => [] ] ), 'simple' );
check( 'type: no options key leaves it alone', $V::wanted_type( (object) [ 'title' => 'x' ] ), null );

// combo_key()
check( 'key: order and case do not matter', $V::combo_key( [ 'Size' => 'S', 'Color' => 'Red' ] ), $V::combo_key( [ 'color' => 'RED', 'size' => 's' ] ) );
check( 'key: different values differ', $V::combo_key( [ 'Size' => 'S' ] ) === $V::combo_key( [ 'Size' => 'M' ] ), false );

// clean_variations()
$rows = $V::clean_variations( json_decode( json_encode( [
  [ 'attributes' => [ 'size' => 's', 'COLOR' => 'red' ], 'regular_price' => '12.5', 'sale_price' => '', 'sku' => ' TS-S-R ', 'manage_stock' => true, 'stock_quantity' => '4' ],
  [ 'attributes' => [ 'Size' => 'S', 'Color' => 'Red' ], 'regular_price' => '99' ],
  [ 'attributes' => [ 'Size' => 'M' ], 'regular_price' => '1' ],
  [ 'attributes' => [ 'Size' => 'M', 'Color' => 'Green' ], 'regular_price' => '1' ],
  [ 'attributes' => [ 'Size' => 'M', 'Color' => 'Blue' ], 'regular_price' => 10, 'enabled' => false ],
] ) ), $options );
check( 'variations: only full, known, first combinations', count( $rows ), 2 );
$first = $rows[ $V::combo_key( [ 'Size' => 'S', 'Color' => 'Red' ] ) ];
check( 'variations: values saved in the option spelling', $first['attributes'], [ 'Size' => 'S', 'Color' => 'Red' ] );
check( 'variations: the first of a repeat wins', $first['regular_price'], '12.5' );
check( 'variations: SKU trimmed', $first['sku'], 'TS-S-R' );
check( 'variations: stock read as a number', [ $first['manage_stock'], $first['stock_quantity'] ], [ true, 4.0 ] );
check( 'variations: enabled unless turned off', [ $first['enabled'], $rows[ $V::combo_key( [ 'Size' => 'M', 'Color' => 'Blue' ] ) ]['enabled'] ], [ true, false ] );
check( 'variations: none without options', $V::clean_variations( [ [ 'attributes' => [ 'Size' => 'S' ] ] ], [] ), [] );
check_throws( 'variations: a price that is not a number', function () use ( $V, $options ) {
  $V::clean_variations( [ [ 'attributes' => [ 'Size' => 'S', 'Color' => 'Red' ], 'regular_price' => 'ten' ] ], $options );
} );
check_throws( 'variations: a negative price', function () use ( $V, $options ) {
  $V::clean_variations( [ [ 'attributes' => [ 'Size' => 'S', 'Color' => 'Red' ], 'regular_price' => '-1' ] ], $options );
} );

bazaar_test_standalone( __FILE__ );
