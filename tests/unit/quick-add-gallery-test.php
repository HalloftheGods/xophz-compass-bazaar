<?php
/**
 * Quick Add extra pictures: which of the sent pictures become gallery images.
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$bazaar_root = dirname( dirname( __DIR__ ) );
require_once $bazaar_root . '/admin/class-xophz-compass-bazaar-admin-quick-add.php';

$QA  = 'Xophz_Compass_Bazaar_Admin_Quick_Add';
$jpg = 'data:image/jpeg;base64,QUJD';
$png = 'data:image/png;base64,REVG';

check( 'gallery: nothing sent', $QA::extra_pictures( null ), [] );
check( 'gallery: not a list', $QA::extra_pictures( 'data:image/jpeg;base64,QUJD' ), [] );
check( 'gallery: pictures kept in order', $QA::extra_pictures( [ $jpg, $png ] ), [ $jpg, $png ] );
check( 'gallery: blank and non-text dropped', $QA::extra_pictures( [ '', '  ', 5, null, [ 'x' ], $jpg ] ), [ $jpg ] );
check( 'gallery: only picture data, never a web address', $QA::extra_pictures( [ 'https://example.test/a.jpg', 'data:text/html;base64,QUJD', $png ] ), [ $png ] );
check( 'gallery: surrounding spaces trimmed', $QA::extra_pictures( [ "  $jpg\n" ] ), [ $jpg ] );
check( 'gallery: the same picture twice is kept once', $QA::extra_pictures( [ $jpg, $jpg ] ), [ $jpg ] );

$many = [];
for ( $i = 0; $i < $QA::GALLERY_MAX + 3; $i++ ) {
  $many[] = 'data:image/jpeg;base64,' . base64_encode( 'picture ' . $i );
}
check( 'gallery: capped at GALLERY_MAX', count( $QA::extra_pictures( $many ) ), $QA::GALLERY_MAX );
check( 'gallery: the cap keeps the first ones', $QA::extra_pictures( $many )[0], $many[0] );
check( 'gallery: a JSON object of pictures counts as a list', $QA::extra_pictures( (object) [ '0' => $jpg ] ), [ $jpg ] );
