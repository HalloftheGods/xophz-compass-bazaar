<?php
/**
 * Emits GEO-ready Product + FAQPage JSON-LD structured data on single
 * WooCommerce product pages so AI search engines (ChatGPT, Perplexity, Claude,
 * Google AI Overviews) can cite accurate product summaries, pricing, and Q&As.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/includes
 */
class Xophz_Compass_Bazaar_Product_Geo_Schema {

  /** Register front-end hook. */
  public static function register(): void {
    add_action( 'wp_head', [ __CLASS__, 'render_product_geo_jsonld' ], 30 );
  }

  /** Output JSON-LD on single product pages when GEO summary or FAQs exist. */
  public static function render_product_geo_jsonld(): void {
    if ( ! function_exists( 'is_singular' ) || ! is_singular( 'product' ) || ! function_exists( 'wc_get_product' ) ) {
      return;
    }
    $product_id = (int) get_queried_object_id();
    if ( $product_id <= 0 ) {
      return;
    }
    $product = wc_get_product( $product_id );
    if ( ! $product ) {
      return;
    }

    $summary = trim( (string) get_post_meta( $product_id, '_bazaar_geo_summary', true ) );
    $faqs    = get_post_meta( $product_id, '_bazaar_geo_faqs', true );
    $faqs    = is_array( $faqs ) ? $faqs : [];

    $graph = self::build_graph(
      [
        'name'        => (string) $product->get_name(),
        'url'         => (string) get_permalink( $product_id ),
        'description' => '' !== $summary ? $summary : wp_strip_all_tags( (string) ( $product->get_short_description() ?: $product->get_description() ) ),
        'sku'         => (string) $product->get_sku(),
        'price'       => (string) $product->get_price(),
        'currency'    => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD',
        'in_stock'    => $product->is_in_stock(),
        'image'       => (string) wp_get_attachment_url( (int) $product->get_image_id() ),
        'store_name'  => (string) get_bloginfo( 'name' ),
        'faqs'        => $faqs,
      ]
    );

    if ( empty( $graph ) ) {
      return;
    }

    echo "\n<script type=\"application/ld+json\">" . wp_json_encode( [
      '@context' => 'https://schema.org',
      '@graph'   => $graph,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
  }

  /**
   * Pure builder for Product + FAQPage JSON-LD nodes (unit-testable without WP).
   *
   * @param array<string,mixed> $data
   * @return array<int,array<string,mixed>>
   */
  public static function build_graph( array $data ): array {
    $graph = [];
    $name  = trim( (string) ( $data['name'] ?? '' ) );
    if ( '' !== $name ) {
      $node = [
        '@type'       => 'Product',
        'name'        => $name,
        'description' => trim( (string) ( $data['description'] ?? '' ) ),
      ];
      if ( ! empty( $data['url'] ) ) {
        $node['url'] = (string) $data['url'];
      }
      if ( ! empty( $data['sku'] ) ) {
        $sku = trim( (string) $data['sku'] );
        $node['sku'] = $sku;
        if ( preg_match( '/^\d{8,14}$/', $sku ) ) {
          $node['gtin'] = $sku;
        }
      }
      if ( ! empty( $data['image'] ) ) {
        $node['image'] = (string) $data['image'];
      }
      if ( isset( $data['price'] ) && '' !== trim( (string) $data['price'] ) ) {
        $node['offers'] = [
          '@type'         => 'Offer',
          'price'         => (string) $data['price'],
          'priceCurrency' => (string) ( $data['currency'] ?: 'USD' ),
          'availability'  => ! empty( $data['in_stock'] ) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
          'seller'        => [
            '@type' => 'Organization',
            'name'  => (string) ( $data['store_name'] ?: 'Store' ),
          ],
        ];
      }
      $graph[] = $node;
    }

    $faq_entities = [];
    foreach ( (array) ( $data['faqs'] ?? [] ) as $faq ) {
      if ( ! is_array( $faq ) ) {
        continue;
      }
      $q = trim( (string) ( $faq['question'] ?? '' ) );
      $a = trim( (string) ( $faq['answer'] ?? '' ) );
      if ( '' !== $q && '' !== $a ) {
        $faq_entities[] = [
          '@type'          => 'Question',
          'name'           => $q,
          'acceptedAnswer' => [
            '@type' => 'Answer',
            'text'  => $a,
          ],
        ];
      }
    }
    if ( ! empty( $faq_entities ) ) {
      $graph[] = [
        '@type'      => 'FAQPage',
        'mainEntity' => $faq_entities,
      ];
    }

    return $graph;
  }
}
