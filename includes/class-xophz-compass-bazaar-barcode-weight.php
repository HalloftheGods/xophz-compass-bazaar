<?php
/**
 * Shipping weight parser and category fallback resolver for Bazaar barcode lookups.
 *
 * Pure PHP with zero WordPress calls so unit tests can load this file standalone.
 * Net label/container weights receive a packaging buffer (+0.15 lb) and every
 * shipping weight enforces a 0.25 lb minimum floor.
 *
 * @package Xophz_Compass_Bazaar
 */
class Xophz_Compass_Bazaar_Barcode_Weight {

  const PACKAGING_BUFFER_LBS = 0.15;
  const MIN_WEIGHT_LBS       = 0.25;
  const MAX_WEIGHT_LBS       = 150.0;
  const USER_MIN_WEIGHT_LBS  = 0.01;
  const MAX_PARSED_LBS       = 500.0;
  const ML_TO_LBS            = 453.59237;
  const KG_TO_LBS            = 2.20462262;
  const OZ_TO_LBS            = 16.0;

  /** Format pounds cleanly (up to 2 decimals, no trailing zeroes). */
  public static function format_lbs( float $lbs ): string {
    $rounded = round( $lbs, 2 );
    if ( $rounded <= 0 ) {
      return '';
    }
    $formatted = number_format( $rounded, 2, '.', '' );
    return rtrim( rtrim( $formatted, '0' ), '.' );
  }

  /** Apply +0.15 lb packaging allowance and 0.25 lb floor to a net weight. */
  public static function shipping_weight_from_net( float $net_lbs ): string {
    if ( $net_lbs <= 0 ) {
      return '';
    }
    $buffered = $net_lbs + self::PACKAGING_BUFFER_LBS;
    $clamped  = min( self::MAX_WEIGHT_LBS, max( self::MIN_WEIGHT_LBS, $buffered ) );
    return self::format_lbs( $clamped );
  }

  /** Apply 0.25 lb floor and 150 lb cap to an existing shipping/gross weight. */
  public static function shipping_weight_from_gross( float $gross_lbs ): string {
    if ( $gross_lbs <= 0 ) {
      return '';
    }
    $clamped = min( self::MAX_WEIGHT_LBS, max( self::MIN_WEIGHT_LBS, $gross_lbs ) );
    return self::format_lbs( $clamped );
  }

  /** Validate user-supplied weight in lbs (0.01 to 150.00), else null. */
  public static function parse_user_weight( $raw ): ?string {
    if ( is_int( $raw ) || is_float( $raw ) ) {
      $raw = (string) $raw;
    }
    if ( ! is_string( $raw ) ) {
      return null;
    }
    $trimmed = trim( str_replace( ',', '', $raw ) );
    if ( '' === $trimmed || ( ! preg_match( '/^\d{1,3}(?:\.\d{1,2})?$/', $trimmed ) && ! preg_match( '/^\d{0,3}\.\d{1,2}$/', $trimmed ) ) ) {
      return null;
    }
    $val = round( (float) $trimmed, 2 );
    if ( $val < self::USER_MIN_WEIGHT_LBS || $val > self::MAX_WEIGHT_LBS ) {
      return null;
    }
    return self::format_lbs( $val );
  }

  /**
   * Parse the first valid weight or liquid volume from text and return net pounds.
   * Applies pack multipliers for explicit multi-pack forms (e.g. "12 x 12 fl oz",
   * "2.6 oz (Pack of 6)"), while ignoring bare counts like "100 Count Wipes, 8 oz".
   */
  public static function parse_weight_to_lbs( string $raw ): ?float {
    if ( '' === trim( $raw ) ) {
      return null;
    }
    $pattern = '/(?<![A-Za-z0-9.])(\d+(?:\.\d+)?)[\s-]*(fl\.?\s*oz\.?|fluid\s+ounces?|floz|ounces?|oz\.?|pounds?|lbs?|kilograms?|kgs?|grams?|gms?|g|milliliters?|millilitres?|ml|liters?|litres?|l)(?![A-Za-z0-9])/iu';
    if ( ! preg_match_all( $pattern, $raw, $matches, PREG_OFFSET_CAPTURE ) ) {
      return null;
    }
    foreach ( $matches[0] as $idx => $full_match ) {
      $offset   = (int) $full_match[1];
      $len      = strlen( (string) $full_match[0] );
      $num_str  = (string) $matches[1][ $idx ][0];
      $unit_raw = (string) $matches[2][ $idx ][0];
      $value    = (float) $num_str;
      if ( $value <= 0 ) {
        continue;
      }
      if ( self::is_false_positive_unit( $raw, $offset, $len, $unit_raw, $value ) ) {
        continue;
      }
      $single_lbs = self::unit_value_to_lbs( $value, $unit_raw );
      if ( null === $single_lbs ) {
        continue;
      }
      $multiplier = self::detect_pack_multiplier( $raw, $offset, $len );
      $total_lbs  = $single_lbs * $multiplier;
      if ( $total_lbs <= 0 || $total_lbs > self::MAX_PARSED_LBS ) {
        return null;
      }
      return $total_lbs;
    }
    return null;
  }

  /** Extract net weight from title first, then first 300 chars of description. */
  public static function from_text( string $title, string $description = '' ): array {
    $empty = [ 'weight_lbs' => '', 'weight_source' => '' ];
    $lbs   = self::parse_weight_to_lbs( $title );
    if ( null === $lbs && '' !== trim( $description ) ) {
      $snippet = substr( $description, 0, 300 );
      $lbs     = self::parse_weight_to_lbs( $snippet );
    }
    if ( null === $lbs ) {
      return $empty;
    }
    $shipping = self::shipping_weight_from_net( $lbs );
    return '' !== $shipping
      ? [ 'weight_lbs' => $shipping, 'weight_source' => 'label' ]
      : $empty;
  }

  /** Extract shipping weight from an Open*Facts product payload. */
  public static function from_open_facts( array $p, string $title = '', string $description = '' ): array {
    $qty  = $p['product_quantity'] ?? '';
    $unit = $p['product_quantity_unit'] ?? '';
    if ( is_scalar( $qty ) && is_scalar( $unit ) && '' !== trim( (string) $qty ) && '' !== trim( (string) $unit ) ) {
      $lbs = self::parse_weight_to_lbs( trim( (string) $qty ) . ' ' . trim( (string) $unit ) );
      if ( null !== $lbs ) {
        return [ 'weight_lbs' => self::shipping_weight_from_net( $lbs ), 'weight_source' => 'openfacts' ];
      }
    }
    $quantity_text = isset( $p['quantity'] ) && is_scalar( $p['quantity'] ) ? trim( (string) $p['quantity'] ) : '';
    if ( '' !== $quantity_text ) {
      $lbs = self::parse_weight_to_lbs( $quantity_text );
      if ( null !== $lbs ) {
        return [ 'weight_lbs' => self::shipping_weight_from_net( $lbs ), 'weight_source' => 'openfacts' ];
      }
    }
    return self::from_text( $title, $description );
  }

  /** Extract shipping weight from a UPCitemdb item payload. */
  public static function from_upcitemdb( array $item, string $title = '', string $description = '' ): array {
    $weight_raw = isset( $item['weight'] ) && is_scalar( $item['weight'] ) ? trim( (string) $item['weight'] ) : '';
    if ( '' !== $weight_raw ) {
      $lbs = self::parse_weight_to_lbs( $weight_raw );
      if ( null !== $lbs ) {
        return [ 'weight_lbs' => self::shipping_weight_from_gross( $lbs ), 'weight_source' => 'upcitemdb' ];
      }
    }
    $size_raw = isset( $item['size'] ) && is_scalar( $item['size'] ) ? trim( (string) $item['size'] ) : '';
    if ( '' !== $size_raw ) {
      $lbs = self::parse_weight_to_lbs( $size_raw );
      if ( null !== $lbs ) {
        return [ 'weight_lbs' => self::shipping_weight_from_net( $lbs ), 'weight_source' => 'upcitemdb' ];
      }
    }
    return self::from_text( $title, $description );
  }

  /** Category and title keyword fallback when no barcode or label weight exists. */
  public static function fallback_for_categories( array $category_slugs, string $title = '' ): array {
    $lower_title = strtolower( $title );
    foreach ( [ '480 piece', 'display case' ] as $heavy_kw ) {
      if ( false !== strpos( $lower_title, $heavy_kw ) ) {
        return [ 'weight_lbs' => '5', 'weight_source' => 'default' ];
      }
    }
    foreach ( [ 'case of', 'display box', '12 piece', '24 piece', '48 piece', 'bulk' ] as $bulk_kw ) {
      if ( false !== strpos( $lower_title, $bulk_kw ) ) {
        return [ 'weight_lbs' => '2', 'weight_source' => 'default' ];
      }
    }
    foreach ( [ 'lantern', 'sprinkler', 'candle jar', 'tumbler', 'thermos' ] as $med_kw ) {
      if ( false !== strpos( $lower_title, $med_kw ) ) {
        return [ 'weight_lbs' => '1', 'weight_source' => 'default' ];
      }
    }

    $light_slugs  = [ 'cosmetics', 'beauty', 'makeup', 'lips', 'nails', 'eyes', 'party', 'sports', 'auto', 'automotive', 'electronics-accessories', 'accessories', 'books-puzzles-activities', 'jewelry', 'socks', 'stickers', 'cards' ];
    $medium_slugs = [ 'garden', 'outdoor', 'tools', 'hardware', 'kitchen', 'cookware', 'appliances', 'shoes', 'boots' ];
    $std_slugs    = [ 'household', 'air-fresheners', 'books', 'coloring', 'books-other', 'educational', 'personal-care', 'bath-supplies', 'toys', 'games', 'snacks', 'food', 'grocery', 'health', 'pet', 'office', 'crafts' ];

    $normalized = [];
    foreach ( $category_slugs as $slug ) {
      if ( is_scalar( $slug ) ) {
        $clean = strtolower( trim( (string) $slug ) );
        if ( '' !== $clean ) {
          $normalized[] = $clean;
        }
      }
    }
    foreach ( $normalized as $slug ) {
      if ( self::matches_any_slug( $slug, $light_slugs ) ) {
        return [ 'weight_lbs' => '0.25', 'weight_source' => 'category' ];
      }
    }
    foreach ( $normalized as $slug ) {
      if ( self::matches_any_slug( $slug, $medium_slugs ) ) {
        return [ 'weight_lbs' => '1', 'weight_source' => 'category' ];
      }
    }
    foreach ( $normalized as $slug ) {
      if ( self::matches_any_slug( $slug, $std_slugs ) ) {
        return [ 'weight_lbs' => '0.5', 'weight_source' => 'category' ];
      }
    }
    return [ 'weight_lbs' => '0.5', 'weight_source' => 'default' ];
  }

  /** Resolve weight for a product array: existing weight, then text, then category/default. */
  public static function resolve_for_product( array $product, array $category_slugs = [] ): array {
    $existing = self::parse_user_weight( $product['weight_lbs'] ?? ( $product['weight'] ?? null ) );
    if ( null !== $existing ) {
      $source = isset( $product['weight_source'] ) && is_scalar( $product['weight_source'] )
        ? (string) $product['weight_source']
        : '';
      return [ 'weight_lbs' => $existing, 'weight_source' => $source ];
    }
    $from_text = self::from_text(
      (string) ( $product['title'] ?? '' ),
      (string) ( $product['description'] ?? '' )
    );
    if ( '' !== $from_text['weight_lbs'] ) {
      return $from_text;
    }
    return self::fallback_for_categories( $category_slugs, (string) ( $product['title'] ?? '' ) );
  }

  private static function matches_any_slug( string $candidate, array $targets ): bool {
    foreach ( $targets as $target ) {
      if ( $candidate === $target || false !== strpos( $candidate, $target ) ) {
        return true;
      }
    }
    return false;
  }

  private static function is_false_positive_unit( string $raw, int $offset, int $len, string $unit_raw, float $value ): bool {
    $unit_lower = strtolower( rtrim( $unit_raw, '.' ) );
    if ( 'g' === $unit_lower ) {
      $token = substr( $raw, $offset, $len );
      $is_cellular_band = in_array( (int) $value, [ 2, 3, 4, 5 ], true )
        && $value === floor( $value )
        && 1 === preg_match( '/^\d+G$/', $token );
      if ( $is_cellular_band ) {
        return true;
      }
      $context = strtolower( substr( $raw, max( 0, $offset - 30 ), 60 + $len ) );
      $has_tech_context = 1 === preg_match( '/\b(?:phone|iphone|samsung|galaxy|pixel|router|wifi|modem|lte|cellular|network|ssd|ram|ddr|usb)\b/', $context );
      if ( $has_tech_context && in_array( (int) $value, [ 2, 3, 4, 5 ], true ) ) {
        return true;
      }
    }
    if ( 'l' === $unit_lower ) {
      if ( $value < 0.25 || $value > 10.0 ) {
        return true;
      }
      $before = substr( $raw, max( 0, $offset - 6 ), min( 6, $offset ) );
      $after  = substr( $raw, $offset + $len, 8 );
      if ( preg_match( '/(?:"|\'\'|in|ft|cm|mm)\s*$/iu', $before ) || preg_match( '/^\s*[x×]/iu', $after ) ) {
        return true;
      }
    }
    return false;
  }

  private static function unit_value_to_lbs( float $value, string $unit_raw ): ?float {
    $u = strtolower( (string) preg_replace( '/[\s.]+/', '', $unit_raw ) );
    if ( in_array( $u, [ 'lb', 'lbs', 'pound', 'pounds' ], true ) ) {
      return $value;
    }
    if ( in_array( $u, [ 'floz', 'fluidounce', 'fluidounces', 'oz', 'ounce', 'ounces' ], true ) ) {
      return $value / self::OZ_TO_LBS;
    }
    if ( in_array( $u, [ 'kg', 'kgs', 'kilogram', 'kilograms' ], true ) ) {
      return $value * self::KG_TO_LBS;
    }
    if ( in_array( $u, [ 'g', 'gm', 'gms', 'gram', 'grams' ], true ) ) {
      return $value / self::ML_TO_LBS;
    }
    if ( in_array( $u, [ 'ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres' ], true ) ) {
      return $value / self::ML_TO_LBS;
    }
    if ( in_array( $u, [ 'l', 'liter', 'liters', 'litre', 'litres' ], true ) ) {
      return $value * self::KG_TO_LBS;
    }
    return null;
  }

  private static function detect_pack_multiplier( string $raw, int $offset, int $len ): int {
    $before = substr( $raw, max( 0, $offset - 20 ), min( 20, $offset ) );
    if ( preg_match( '/\b(\d+)\s*[x×]\s*$/iu', $before, $m ) ) {
      $n = (int) $m[1];
      if ( $n >= 2 && $n <= 48 ) {
        return $n;
      }
    }
    $after = substr( $raw, $offset + $len, 20 );
    if ( preg_match( '/^\s*[x×]\s*(\d+)\b/iu', $after, $m ) ) {
      $n = (int) $m[1];
      if ( $n >= 2 && $n <= 48 ) {
        return $n;
      }
    }
    $near = substr( $raw, max( 0, $offset - 15 ), $len + 30 );
    if ( preg_match( '/\b(?:total|net\s*wt)\b/i', $near ) ) {
      return 1;
    }
    if ( preg_match( '/(?:pack\s+of|case\s+of)\s*(\d+)\b|\b(\d+)[\s-]*pack\b/iu', $raw, $m ) ) {
      $n = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? 0 ) );
      if ( $n >= 2 && $n <= 48 ) {
        return $n;
      }
    }
    return 1;
  }
}
