<?php
/**
 * Product options (Size, Color...) and their variations for the product editor.
 *
 * The editor sends `options` [{name, values[]}] and `variations`
 * [{attributes:{<option name>: <value>}, regular_price, sale_price, sku,
 * manage_stock, stock_quantity, enabled}]. Options become local (per-product)
 * WooCommerce attributes used for variations; a variation is matched to the
 * one already saved by its combination of values, so its id never has to
 * round-trip. A combination left out of the list is deleted, as WooCommerce's
 * own editor does.
 *
 * Products whose variations use global attributes (pa_*) were set up in the
 * WooCommerce admin: they read back with `options_locked` and are not changed.
 *
 * clean_options(), clean_variations() and combo_key() are pure (unit tested).
 *
 * @package Xophz_Compass_Bazaar
 */
class Xophz_Compass_Bazaar_Admin_Product_Variations {

  const MAX_OPTIONS    = 3;
  const MAX_VALUES     = 30;
  const MAX_VARIATIONS = 100;

  /**
   * The options from a request: names and values trimmed, "|" removed (it is
   * WooCommerce's value separator), blanks and repeats (ignoring case) dropped,
   * and an option with no values dropped.
   *
   * @return array<int, array{name: string, values: string[]}>
   * @throws Xophz_Compass_Bazaar_Core_Http_Error When there are too many.
   */
  public static function clean_options( $raw ): array {
    $raw = self::to_array( $raw );
    if ( ! is_array( $raw ) ) {
      return [];
    }
    $out   = [];
    $names = [];
    foreach ( $raw as $option ) {
      $option = self::to_array( $option );
      if ( ! is_array( $option ) ) {
        continue;
      }
      $name = self::text( $option['name'] ?? '' );
      $key  = self::fold( $name );
      if ( '' === $name || isset( $names[ $key ] ) ) {
        continue;
      }
      $values = [];
      $seen   = [];
      foreach ( (array) ( self::to_array( $option['values'] ?? [] ) ?: [] ) as $value ) {
        $value = is_scalar( $value ) ? self::text( (string) $value ) : '';
        if ( '' === $value || isset( $seen[ self::fold( $value ) ] ) ) {
          continue;
        }
        $seen[ self::fold( $value ) ] = true;
        $values[]                     = $value;
      }
      if ( ! $values ) {
        continue;
      }
      if ( count( $values ) > self::MAX_VALUES ) {
        throw new Xophz_Compass_Bazaar_Core_Http_Error( 'too_many_values', sprintf( '%s can have at most %d choices.', $name, self::MAX_VALUES ), 422 );
      }
      $names[ $key ] = true;
      $out[]         = [ 'name' => $name, 'values' => $values ];
    }
    if ( count( $out ) > self::MAX_OPTIONS ) {
      throw new Xophz_Compass_Bazaar_Core_Http_Error( 'too_many_options', sprintf( 'A product can have at most %d options.', self::MAX_OPTIONS ), 422 );
    }
    return $out;
  }

  /**
   * The variations from a request, keyed by combo_key(). Each must name one of
   * the option's values for every option (matched ignoring case, saved in the
   * option's own spelling); others are dropped, as is a repeated combination.
   *
   * @param array $options From clean_options().
   * @return array<string, array>
   * @throws Xophz_Compass_Bazaar_Core_Http_Error When there are too many or a price is not a number.
   */
  public static function clean_variations( $raw, array $options ): array {
    $raw = self::to_array( $raw );
    if ( ! is_array( $raw ) || ! $options ) {
      return [];
    }
    $out = [];
    foreach ( $raw as $row ) {
      $row   = self::to_array( $row );
      $given = is_array( $row ) ? self::to_array( $row['attributes'] ?? null ) : null;
      if ( ! is_array( $given ) ) {
        continue;
      }
      $given_folded = [];
      foreach ( $given as $name => $value ) {
        if ( is_scalar( $value ) ) {
          $given_folded[ self::fold( self::text( (string) $name ) ) ] = self::fold( self::text( (string) $value ) );
        }
      }
      $attributes = [];
      foreach ( $options as $option ) {
        $wanted = $given_folded[ self::fold( $option['name'] ) ] ?? '';
        foreach ( $option['values'] as $value ) {
          if ( self::fold( $value ) === $wanted ) {
            $attributes[ $option['name'] ] = $value;
            break;
          }
        }
        if ( ! isset( $attributes[ $option['name'] ] ) ) {
          continue 2;
        }
      }
      $key = self::combo_key( $attributes );
      if ( isset( $out[ $key ] ) ) {
        continue;
      }
      $out[ $key ] = [
        'attributes'     => $attributes,
        'regular_price'  => self::price( $row['regular_price'] ?? '', $attributes ),
        'sale_price'     => self::price( $row['sale_price'] ?? '', $attributes ),
        'sku'            => self::text( is_scalar( $row['sku'] ?? '' ) ? (string) ( $row['sku'] ?? '' ) : '' ),
        'manage_stock'   => self::flag( $row['manage_stock'] ?? false ),
        'stock_quantity' => Xophz_Compass_Bazaar_Admin_Product_Stock::number( $row['stock_quantity'] ?? null ),
        'enabled'        => ! array_key_exists( 'enabled', $row ) || self::flag( $row['enabled'] ),
      ];
    }
    if ( count( $out ) > self::MAX_VARIATIONS ) {
      throw new Xophz_Compass_Bazaar_Core_Http_Error( 'too_many_variations', sprintf( 'A product can have at most %d combinations.', self::MAX_VARIATIONS ), 422 );
    }
    return $out;
  }

  /** One key per combination of values: names and values ignoring case, in name order. */
  public static function combo_key( array $attributes ): string {
    $parts = [];
    foreach ( $attributes as $name => $value ) {
      $parts[ self::fold( (string) $name ) ] = self::fold( (string) $value );
    }
    ksort( $parts );
    $out = [];
    foreach ( $parts as $name => $value ) {
      $out[] = $name . '=' . $value;
    }
    return implode( '|', $out );
  }

  /**
   * The product object saveProduct() should write: a variable product when the
   * request sends options, a simple one when it sends none, and the product as
   * it is when the request does not mention options.
   *
   * @throws Xophz_Compass_Bazaar_Core_Http_Error
   */
  public static function product_for_save( int $product_id, $args ) {
    $want = self::wanted_type( $args );
    if ( $product_id <= 0 ) {
      return 'variable' === $want ? new WC_Product_Variable() : new WC_Product_Simple();
    }
    $product = wc_get_product( $product_id );
    if ( ! $product || null === $want || $product->get_type() === $want || self::is_locked( $product ) ) {
      return $product;
    }
    // No options on a grouped or external product: nothing to change.
    if ( 'simple' === $want && ! $product->is_type( 'variable' ) ) {
      return $product;
    }
    if ( ! in_array( $product->get_type(), [ 'simple', 'variable' ], true ) ) {
      throw new Xophz_Compass_Bazaar_Core_Http_Error( 'unsupported_type', 'Options can only be added to a regular product.', 422 );
    }
    $class = WC_Product_Factory::get_product_classname( $product_id, $want );
    return new $class( $product_id );
  }

  /** 'variable' or 'simple' from the request's options, null when it sent none. */
  public static function wanted_type( $args ): ?string {
    if ( ! is_object( $args ) || ! property_exists( $args, 'options' ) ) {
      return null;
    }
    return self::clean_options( $args->options ) ? 'variable' : 'simple';
  }

  /**
   * Before the parent's save: replace its variation attributes with the
   * options, keeping any attribute that is only shown on the product page.
   */
  public static function apply_attributes( WC_Product $product, $args ): void {
    if ( ! $product->is_type( 'variable' ) || ! property_exists( $args, 'options' ) || self::is_locked( $product ) ) {
      return;
    }
    $options = self::clean_options( $args->options );
    $names   = [];
    foreach ( $options as $option ) {
      $names[ sanitize_title( $option['name'] ) ] = true;
    }
    $attributes = [];
    foreach ( $product->get_attributes() as $slug => $attribute ) {
      if ( ! $attribute->get_variation() && ! isset( $names[ $slug ] ) ) {
        $attributes[ $slug ] = $attribute;
      }
    }
    foreach ( $options as $position => $option ) {
      $attribute = new WC_Product_Attribute();
      $attribute->set_id( 0 );
      $attribute->set_name( $option['name'] );
      $attribute->set_options( $option['values'] );
      $attribute->set_position( $position );
      $attribute->set_visible( true );
      $attribute->set_variation( true );
      $attributes[ sanitize_title( $option['name'] ) ] = $attribute;
    }
    $product->set_attributes( $attributes );
  }

  /**
   * After the parent's save: create, update and delete its variations to match
   * the request. Returns the problems with single variations (a SKU already
   * used...), which do not stop the others from saving.
   *
   * @return string[]
   * @throws Xophz_Compass_Bazaar_Core_Http_Error When stock changes without permission.
   */
  public static function sync( int $parent_id, $args, string $uuid ): array {
    $parent = wc_get_product( $parent_id );
    if ( ! $parent || ! $parent->is_type( 'variable' ) || ! property_exists( $args, 'options' ) || self::is_locked( $parent ) ) {
      return [];
    }
    $options  = self::clean_options( $args->options );
    $wanted   = self::clean_variations( $args->variations ?? [], $options );
    $existing = self::existing( $parent, $options );
    self::check_stock_permission( $wanted, $existing );

    $problems = [];
    $index    = 0;
    foreach ( $wanted as $key => $row ) {
      $index++;
      $variation = $existing[ $key ] ?? new WC_Product_Variation();
      unset( $existing[ $key ] );
      $label = implode( ' / ', $row['attributes'] );
      try {
        $variation->set_parent_id( $parent_id );
        $slugged = [];
        foreach ( $row['attributes'] as $name => $value ) {
          $slugged[ sanitize_title( $name ) ] = $value;
        }
        $variation->set_attributes( $slugged );
        $variation->set_regular_price( $row['regular_price'] );
        $variation->set_sale_price( $row['sale_price'] );
        $variation->set_status( $row['enabled'] ? 'publish' : 'private' );
        $variation->set_manage_stock( $row['manage_stock'] );
        try {
          $variation->set_sku( $row['sku'] );
        } catch ( WC_Data_Exception $e ) {
          $problems[] = sprintf( '%s: the SKU %s is already used by another product.', $label, $row['sku'] );
        }
        $variation_id = $variation->save();
        if ( $variation_id && $row['manage_stock'] && null !== $row['stock_quantity']
          && abs( $row['stock_quantity'] - (float) $variation->get_stock_quantity() ) > 0.00005 ) {
          $problem = Xophz_Compass_Bazaar_Admin_Product_Stock::quantity_problem( $row['stock_quantity'] );
          if ( $problem ) {
            $problems[] = $label . ': ' . $problem;
          } else {
            Xophz_Compass_Bazaar_Admin_Product_Stock::set_quantity(
              (int) $variation_id,
              $row['stock_quantity'],
              'product_form',
              Xophz_Compass_Bazaar_Admin_Product_Stock::adjust_key( $uuid . '-v' . $index )
            );
          }
        }
      } catch ( Xophz_Compass_Bazaar_Core_Http_Error $e ) {
        throw $e;
      } catch ( \Throwable $e ) {
        $problems[] = $label . ': ' . $e->getMessage();
      }
    }
    foreach ( $existing as $left_out ) {
      $left_out->delete( true );
    }
    WC_Product_Variable::sync( $parent_id );
    wc_delete_product_transients( $parent_id );
    return $problems;
  }

  /**
   * What the editor reads back: product_type, options, variations and
   * options_locked (true when the variations use global attributes).
   */
  public static function read( WC_Product $product ): array {
    $out = [ 'product_type' => $product->get_type(), 'options' => [], 'variations' => [], 'options_locked' => false ];
    if ( ! $product->is_type( 'variable' ) ) {
      return $out;
    }
    if ( self::is_locked( $product ) ) {
      $out['options_locked'] = true;
      return $out;
    }
    $options = self::options_of( $product );
    $out['options'] = $options;
    $names = [];
    foreach ( $options as $option ) {
      $names[ sanitize_title( $option['name'] ) ] = $option['name'];
    }
    foreach ( $product->get_children() as $child_id ) {
      $variation = wc_get_product( $child_id );
      if ( ! $variation ) {
        continue;
      }
      $attributes = [];
      foreach ( $variation->get_attributes() as $slug => $value ) {
        if ( isset( $names[ $slug ] ) ) {
          $attributes[ $names[ $slug ] ] = (string) $value;
        }
      }
      $out['variations'][] = [
        'id'             => $variation->get_id(),
        'attributes'     => $attributes,
        'regular_price'  => (string) $variation->get_regular_price( 'edit' ),
        'sale_price'     => (string) $variation->get_sale_price( 'edit' ),
        'sku'            => (string) $variation->get_sku( 'edit' ),
        'manage_stock'   => true === $variation->get_manage_stock( 'edit' ),
        'stock_quantity' => $variation->get_stock_quantity( 'edit' ),
        'enabled'        => 'publish' === $variation->get_status( 'edit' ),
      ];
    }
    return $out;
  }

  /** True when a variable product's variations use a global (pa_*) attribute. */
  public static function is_locked( WC_Product $product ): bool {
    if ( ! $product->is_type( 'variable' ) ) {
      return false;
    }
    foreach ( $product->get_attributes() as $attribute ) {
      if ( $attribute->get_variation() && $attribute->is_taxonomy() ) {
        return true;
      }
    }
    return false;
  }

  /** The product's local variation attributes as options. */
  private static function options_of( WC_Product $product ): array {
    $options = [];
    foreach ( $product->get_attributes() as $attribute ) {
      if ( $attribute->get_variation() && ! $attribute->is_taxonomy() ) {
        $options[] = [ 'name' => $attribute->get_name(), 'values' => array_values( array_map( 'strval', $attribute->get_options() ) ) ];
      }
    }
    return $options;
  }

  /**
   * The parent's saved variations keyed by combo_key() over the options.
   * Saved values are matched to the options' own spelling.
   *
   * @return array<string, WC_Product_Variation>
   */
  private static function existing( WC_Product $parent, array $options ): array {
    $out = [];
    foreach ( $parent->get_children() as $child_id ) {
      $variation = wc_get_product( $child_id );
      if ( ! $variation ) {
        continue;
      }
      $saved      = $variation->get_attributes();
      $attributes = [];
      foreach ( $options as $option ) {
        $attributes[ $option['name'] ] = (string) ( $saved[ sanitize_title( $option['name'] ) ] ?? '' );
      }
      $key = self::combo_key( $attributes );
      // A duplicate made elsewhere is left as it is: only the first is edited or deleted.
      if ( ! isset( $out[ $key ] ) ) {
        $out[ $key ] = $variation;
      }
    }
    return $out;
  }

  /** A change to any variation's stock fields needs bazaar_manage_stock, like the product's own. */
  private static function check_stock_permission( array $wanted, array $existing ): void {
    foreach ( $wanted as $key => $row ) {
      $saved   = $existing[ $key ] ?? null;
      $manage  = $saved ? true === $saved->get_manage_stock( 'edit' ) : false;
      $changed = $row['manage_stock'] !== $manage
        || ( $row['manage_stock'] && null !== $row['stock_quantity']
          && abs( $row['stock_quantity'] - (float) ( $saved ? $saved->get_stock_quantity() : 0 ) ) > 0.00005 );
      if ( $changed && ! Xophz_Compass_Bazaar_Security_Guard::can_any( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK ) ) {
        throw new Xophz_Compass_Bazaar_Core_Http_Error( 'forbidden', 'You do not have permission to change stock.', 403 );
      }
    }
  }

  /** A price as WooCommerce stores it ('' for none). */
  private static function price( $value, array $attributes ): string {
    if ( null === $value || '' === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
      return '';
    }
    if ( ! is_numeric( is_string( $value ) ? trim( $value ) : $value ) || (float) $value < 0 ) {
      throw new Xophz_Compass_Bazaar_Core_Http_Error( 'invalid_price', sprintf( 'The price for %s must be a number.', implode( ' / ', $attributes ) ), 422 );
    }
    return function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( $value ) : (string) ( 0 + $value );
  }

  private static function text( string $value ): string {
    return trim( str_replace( '|', '', sanitize_text_field( $value ) ) );
  }

  private static function fold( string $value ): string {
    return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
  }

  private static function flag( $value ): bool {
    return true === $value || 1 === $value || '1' === $value || 'true' === $value || 'yes' === $value;
  }

  /** JSON objects decode to stdClass; a form post may send a JSON string. */
  private static function to_array( $value ) {
    if ( is_string( $value ) ) {
      $decoded = json_decode( $value, true );
      return is_array( $decoded ) ? $decoded : null;
    }
    if ( is_object( $value ) ) {
      return json_decode( (string) json_encode( $value ), true );
    }
    return $value;
  }
}
