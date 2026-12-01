<?php
/**
 * Dashboard money series keep their cents: a $0.99 sale is not $0.
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$root = dirname( dirname( __DIR__ ) );
require_once $root . '/includes/core/class-xophz-compass-bazaar-core-autoloader.php';
Xophz_Compass_Bazaar_Core_Autoloader::register( $root );

$R = 'Xophz_Compass_Bazaar_Admin_Reports';

check( 'money: keeps cents', $R::money_series( [ '0.99000000', '12.50' ] ), [ 0.99, 12.5 ] );
check( 'money: rounds to cents', $R::money_series( [ '1.005', '2.999' ] ), [ 1.01, 3.0 ] );
check( 'money: null and empty are 0', $R::money_series( [ null, '' ] ), [ 0.0, 0.0 ] );
check( 'money: sum keeps cents', round( array_sum( $R::money_series( [ '0.99', '0.02' ] ) ), 2 ), 1.01 );

bazaar_test_standalone( __FILE__ );
