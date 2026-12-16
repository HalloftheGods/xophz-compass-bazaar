<?php
/**
 * Unit tests for Bazaar shipping weight parsing, packaging buffer, and category fallbacks.
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-xophz-compass-bazaar-barcode-weight.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-xophz-compass-bazaar-barcode-sources.php';

$W = 'Xophz_Compass_Bazaar_Barcode_Weight';
$S = 'Xophz_Compass_Bazaar_Barcode_Sources';

// 1. Unit parsing
check( 'parse ounces', round( (float) $W::parse_weight_to_lbs( 'Yankee Candle Wax Cubes 2.6 oz' ), 4 ), 0.1625 );
check( 'parse fluid ounces', round( (float) $W::parse_weight_to_lbs( '12 fl. oz. Soda' ), 4 ), 0.75 );
check( 'parse pounds', round( (float) $W::parse_weight_to_lbs( '2.5 lbs Sugar' ), 4 ), 2.5 );
check( 'parse grams', round( (float) $W::parse_weight_to_lbs( 'Chocolate Bar 453.59237 g' ), 2 ), 1.0 );
check( 'parse kilograms', round( (float) $W::parse_weight_to_lbs( 'Rice 1.5 kg' ), 2 ), 3.31 );
check( 'parse milliliters', round( (float) $W::parse_weight_to_lbs( 'Lotion 453.59 ml' ), 2 ), 1.0 );
check( 'parse liters', round( (float) $W::parse_weight_to_lbs( 'Soda Bottle 2L' ), 2 ), 4.41 );

// 2. Pack multipliers & false-positive guards
check( 'parse 12 x 12 fl oz', round( (float) $W::parse_weight_to_lbs( '12 x 12 fl oz Soda Pack' ), 4 ), 9.0 );
check( 'parse 2.6 oz (Pack of 6)', round( (float) $W::parse_weight_to_lbs( 'Wax Cubes 2.6 oz (Pack of 6)' ), 4 ), 0.975 );
check( 'ignore 5G telecom band', $W::parse_weight_to_lbs( 'Rugged 5G Case Black' ), null );
check( 'ignore 16GB flash storage', $W::parse_weight_to_lbs( '16GB USB Flash Drive' ), null );
check( 'ignore box dimensions with L', $W::parse_weight_to_lbs( 'Storage Box 12" L x 8" W' ), null );
check( 'do not multiply bare Count by weight', round( (float) $W::parse_weight_to_lbs( '100 Count Wipes, 8 oz' ), 4 ), 0.5 );

// 3. Packaging buffer (+0.15 lb) and 0.25 lb minimum floor
check( 'net 0.05 lb floored at 0.25 lb', $W::shipping_weight_from_net( 0.05 ), '0.25' );
check( 'net 2.6 oz (0.1625 lb) -> 0.31 lb', $W::shipping_weight_from_net( 2.6 / 16 ), '0.31' );
check( 'net 1.0 lb -> 1.15 lb', $W::shipping_weight_from_net( 1.0 ), '1.15' );
check( 'gross 0.1 lb floored at 0.25 lb without extra buffer', $W::shipping_weight_from_gross( 0.1 ), '0.25' );
check( 'gross 1.0 lb stays 1 lb without double buffer', $W::shipping_weight_from_gross( 1.0 ), '1' );

// 4. User input validation
check( 'valid user weight 0.01', $W::parse_user_weight( '0.01' ), '0.01' );
check( 'valid user weight 0.25', $W::parse_user_weight( '0.25' ), '0.25' );
check( 'valid user weight 150', $W::parse_user_weight( 150 ), '150' );
check( 'reject user weight 0', $W::parse_user_weight( '0' ), null );
check( 'reject negative user weight', $W::parse_user_weight( '-1' ), null );
check( 'reject over-max user weight 200', $W::parse_user_weight( '200' ), null );
check( 'reject non-numeric user weight', $W::parse_user_weight( 'abc' ), null );

// 5. Category & keyword fallbacks
check( 'cosmetics defaults to 0.25', $W::fallback_for_categories( [ 'cosmetics' ], 'Matte Lipstick' )['weight_lbs'], '0.25' );
check( 'books defaults to 0.5', $W::fallback_for_categories( [ 'books' ], 'Activity Pad' )['weight_lbs'], '0.5' );
check( 'puzzles-activities defaults to 0.25', $W::fallback_for_categories( [ 'books-puzzles-activities' ], 'Sticker Fun' )['weight_lbs'], '0.25' );
check( 'lantern keyword overrides to 1', $W::fallback_for_categories( [ 'cosmetics' ], 'LED Lantern' )['weight_lbs'], '1' );
check( 'display box keyword overrides to 2', $W::fallback_for_categories( [ 'cosmetics' ], 'Counter Display Box' )['weight_lbs'], '2' );
check( '480 piece keyword overrides to 5', $W::fallback_for_categories( [], '480 Piece Assortment' )['weight_lbs'], '5' );

// 6. Provider parser integration
$off_body = (string) json_encode( [
  'status'  => 1,
  'product' => [
    'product_name'          => 'Sparkling Water',
    'brands'                => 'Acme',
    'product_quantity'      => '500',
    'product_quantity_unit' => 'ml',
  ],
] );
$off = $S::parse_open_facts( 200, $off_body, 'openfoodfacts' );
check( 'open_facts attaches buffered weight', $off['product']['weight_lbs'], '1.25' );
check( 'open_facts attaches source', $off['product']['weight_source'], 'openfacts' );

$upc_body = (string) json_encode( [
  'items' => [
    [
      'title'  => 'Sample Gadget',
      'weight' => '0.8 lbs',
    ],
  ],
] );
$upc = $S::parse_upcitemdb( 200, $upc_body );
check( 'upcitemdb attaches gross weight', $upc['product']['weight_lbs'], '0.8' );
check( 'upcitemdb attaches source', $upc['product']['weight_source'], 'upcitemdb' );

bazaar_test_standalone( __FILE__ );
