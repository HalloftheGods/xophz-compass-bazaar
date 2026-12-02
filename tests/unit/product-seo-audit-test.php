<?php
/**
 * Product SEO Audit & AI SEO/Tags suggestion unit tests (runs without WordPress).
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
require_once dirname( __DIR__, 2 ) . '/admin/class-xophz-compass-bazaar-admin-product-seo-audit.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-xophz-compass-bazaar-product-geo-schema.php';

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
  function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
}

$A = 'Xophz_Compass_Bazaar_Admin_Product_Seo_Audit';

// 1. Audit scoring on empty SEO fields.
$sparse = $A::compute_audit( [
  'title'             => 'PUZZLE BOOK SUDOku 2 titles 12 per title',
  'description'       => 'The Puzzle Book Sudoku is great for killing time in waiting rooms on airplanes or while on road trips. Each book has large print for easy viewing.',
  'short_description' => '',
  'focus_keyword'     => '',
  'seo_title'         => '',
  'meta_desc'         => '',
  'tags'              => [],
  'categories'        => [ 'Books, Puzzles & Activities' ],
  'has_image'         => true,
] );

check( 'audit: sparse score is under 60', $sparse['seo_score'] < 60, true );
check( 'audit: readability score computed', $sparse['readability_score'] > 0, true );
check( 'audit: html checklist rendered', false !== strpos( $sparse['seo_html'], 'bazaar-seo-checks' ), true );

// 2. Fallback suggestions fill SEO fields and tags cleanly.
$fallback = $A::fallback_suggestions( [
  'title'       => 'PUZZLE BOOK SUDOku 2 titles 12 per title',
  'description' => 'The Puzzle Book Sudoku is great for killing time in waiting rooms on airplanes or while on road trips. Each book has large print for easy viewing.',
  'categories'  => [ 'Books, Puzzles & Activities' ],
] );

check( 'fallback: focus keyword generated', '' !== $fallback['focus_keyword'], true );
check( 'fallback: seo_title <= 60 chars', strlen( $fallback['seo_title'] ) > 0 && strlen( $fallback['seo_title'] ) <= 60, true );
check( 'fallback: meta_desc <= 160 chars', strlen( $fallback['meta_desc'] ) >= 90 && strlen( $fallback['meta_desc'] ) <= 160, true );
check( 'fallback: tags generated', count( $fallback['tags'] ) >= 3, true );

// 3. Merging suggestions raises SEO score significantly without overwriting existing tags.
$merged = $A::merge_suggestions( [
  'title'             => 'PUZZLE BOOK SUDOku 2 titles 12 per title',
  'description'       => 'The Puzzle Book Sudoku is great for killing time in waiting rooms on airplanes or while on road trips. Each book has large print for easy viewing.',
  'short_description' => '',
  'focus_keyword'     => '',
  'seo_title'         => '',
  'meta_desc'         => '',
  'og_title'          => '',
  'og_desc'           => '',
  'tags'              => [ 'travel' ],
  'categories'        => [ 'Books, Puzzles & Activities' ],
  'has_image'         => true,
], $fallback, false );

$after = $A::compute_audit( $merged );
check( 'audit: merged score improves over sparse', $after['seo_score'] > $sparse['seo_score'], true );
check( 'merge: preserves existing tag', in_array( 'travel', $merged['tags'], true ), true );

// 4. AI JSON parsing strips code fences and sanitizes tags.
$ai = $A::parse_ai_seo_json( "```json\n{\"focus_keyword\":\"sudoku puzzle book\",\"seo_title\":\"Large Print Sudoku Puzzle Book | Travel Edition\",\"meta_desc\":\"Enjoy hours of brain-teasing fun with this large print Sudoku puzzle book, ideal for road trips, flights, and waiting rooms.\",\"og_title\":\"Large Print Sudoku Puzzle Book\",\"og_desc\":\"Easy-to-read large print Sudoku puzzle book for travel.\",\"tags\":[\"Sudoku\",\"Puzzle Book\",\"Large Print\",\"Travel Games\",\"sudoku\"]}\n```" );

check( 'ai parse: focus keyword', $ai['focus_keyword'], 'sudoku puzzle book' );
check( 'ai parse: tags deduplicated and lowercased', $ai['tags'], [ 'sudoku', 'puzzle book', 'large print', 'travel games' ] );

// 5. GEO score and Product + FAQPage JSON-LD graph.
check( 'geo: fallback generates geo_summary and 2 faqs', '' !== $fallback['geo_summary'] && count( $fallback['geo_faqs'] ) >= 2, true );
check( 'geo: merged geo_score improves over sparse', $after['geo_score'] > $sparse['geo_score'], true );

$graph = Xophz_Compass_Bazaar_Product_Geo_Schema::build_graph( [
  'name'        => 'Large Print Sudoku Puzzle Book',
  'url'         => 'https://www.westwooddiscount.com/product/sudoku/',
  'description' => $fallback['geo_summary'],
  'sku'         => '088908375000',
  'price'       => '2.99',
  'currency'    => 'USD',
  'in_stock'    => true,
  'store_name'  => 'Westwood Discount',
  'faqs'        => $fallback['geo_faqs'],
] );
check( 'geo schema: emits Product and FAQPage nodes', count( $graph ), 2 );
check( 'geo schema: numeric barcode emits gtin', $graph[0]['gtin'], '088908375000' );
check( 'geo schema: FAQPage has mainEntity', count( $graph[1]['mainEntity'] ), 2 );

bazaar_test_standalone( __FILE__ );
