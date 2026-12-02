<?php
/**
 * What a barcode lookup tells a product page: the long and short description
 * and a category hint, built from a lookup's product the way the Add Product
 * editor takes them (mergeBarcodeLookup.ts): the lookup's description fills an
 * empty description and nothing else.
 *
 * Pure PHP apart from the Barcode_Memory string helpers it calls, which are
 * pure too, so tests/unit/barcode-details-test.php loads it without WordPress.
 *
 * Guarantees:
 * - Plain text out: tags are dropped, money amounts are taken out
 *   (Barcode_Memory::strip_money), whitespace is collapsed, and the text is
 *   cut at a word to DESCRIPTION_MAX characters. The caller still passes it
 *   through wp_kses_post before it reaches a product.
 * - fill() only fills what is empty. It never returns a field that already has text.
 * - Brand is not a field here: the editor does nothing with a brand except
 *   what the providers already did, joining it to the title.
 *
 * @package Xophz_Compass_Bazaar
 */
class Xophz_Compass_Bazaar_Barcode_Details {

  /** Longest description kept, in characters (also the Barcode_Memory column). */
  const DESCRIPTION_MAX = 1000;

  /** Longest short description, in characters. */
  const SHORT_MAX = 160;

  /** Category hints read from one lookup. */
  const HINTS_MAX = 8;

  /** The empty answer: every key present. */
  public static function none(): array {
    return [ 'description' => '', 'short_description' => '', 'category_hints' => [] ];
  }

  /**
   * The text a lookup gave, as plain text a product page may show; '' when
   * nothing is left.
   *
   * @param mixed $value
   */
  public static function clean_description( $value ): string {
    if ( ! is_scalar( $value ) ) {
      return '';
    }
    $text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', ' ', (string) $value );
    $text = strip_tags( $text );
    $text = (string) preg_replace( '/\s+/u', ' ', $text );
    $text = Xophz_Compass_Bazaar_Barcode_Memory::strip_money( trim( $text ) );
    return self::cut_at_word( $text, self::DESCRIPTION_MAX );
  }

  /**
   * A short version: the text itself when it fits, else its first sentence
   * when that fits and is not tiny, else a word-boundary cut ending in "...".
   */
  public static function short_description( string $description ): string {
    $text = trim( $description );
    if ( self::length( $text ) <= self::SHORT_MAX ) {
      return $text;
    }
    $head = self::slice( $text, self::SHORT_MAX );
    if ( preg_match( '/^(.{40,}?[.!?])(?:\s|$)/us', $head, $m ) ) {
      return trim( $m[1] );
    }
    return self::cut_at_word( $text, self::SHORT_MAX - 3 ) . '...';
  }

  /**
   * Category names a lookup suggests, most general first, as the provider
   * wrote them: Open*Facts gives a comma list, UPCitemdb a path joined by ">".
   * Plain strings only; the caller decides whether a store category with that
   * name exists.
   *
   * @param mixed $value
   * @return string[]
   */
  public static function category_hints( $value ): array {
    if ( ! is_scalar( $value ) ) {
      return [];
    }
    $found = [];
    foreach ( preg_split( '/[,>]/', strip_tags( (string) $value ) ) ?: [] as $part ) {
      // Open*Facts writes some names with a language prefix: "en:Snacks".
      $name = trim( (string) preg_replace( '/^[a-z]{2}:/', '', trim( $part ) ) );
      if ( '' !== $name && self::length( $name ) <= 100 && ! in_array( $name, $found, true ) ) {
        $found[] = $name;
      }
    }
    return array_slice( $found, 0, self::HINTS_MAX );
  }

  /**
   * The details of a lookup's product (title, brand, description, category,
   * ...): description, short_description and category_hints. A missing or
   * empty product gives none().
   *
   * @param array|null $product
   */
  public static function from_product( $product ): array {
    if ( ! is_array( $product ) ) {
      return self::none();
    }
    $description = self::clean_description( $product['description'] ?? '' );
    return [
      'description'       => $description,
      'short_description' => self::short_description( $description ),
      'category_hints'    => self::category_hints( $product['category'] ?? '' ),
    ];
  }

  /**
   * What to write on a product that has these texts now: a field of $details
   * comes back only when the product's own field is empty and the lookup has
   * text for it. A short description is only offered together with, or on
   * top of, a description that exists after the write.
   *
   * @param array $current {description, short_description} as the product has them.
   * @param array $details from_product() output.
   * @return array{description?:string,short_description?:string}
   */
  public static function fill( array $current, array $details ): array {
    $out   = [];
    $long  = trim( (string) ( $current['description'] ?? '' ) );
    $short = trim( (string) ( $current['short_description'] ?? '' ) );
    $new_l = trim( (string) ( $details['description'] ?? '' ) );
    $new_s = trim( (string) ( $details['short_description'] ?? '' ) );
    if ( '' === $long && '' !== $new_l ) {
      $out['description'] = $new_l;
    }
    if ( '' === $short && '' !== $new_s && ( '' !== $long || '' !== $new_l ) ) {
      $out['short_description'] = $new_s;
    }
    return $out;
  }

  /**
   * Match barcode category hints, product title, and description to the best
   * existing store category. Pure PHP so unit tests run without WordPress.
   *
   * @param string[]                                        $hints
   * @param string                                          $title
   * @param string                                          $description
   * @param array<int,array{id:int,name:string,slug:string}> $categories
   * @return int[] One-item list with the best matching term_id, or [].
   */
  public static function match_category_ids(
    array $hints,
    string $title,
    string $description,
    array $categories
  ): array {
    $usable = [];
    foreach ( $categories as $cat ) {
      $id   = (int) ( $cat['id'] ?? 0 );
      $slug = strtolower( trim( (string) ( $cat['slug'] ?? '' ) ) );
      $name = html_entity_decode( (string) ( $cat['name'] ?? '' ), ENT_QUOTES, 'UTF-8' );
      if ( $id <= 0 || 'uncategorized' === $slug || '' === trim( $name ) ) {
        continue;
      }
      $usable[] = [
        'id'     => $id,
        'name'   => $name,
        'lower'  => strtolower( trim( $name ) ),
        'slug'   => $slug,
        'tokens' => self::tokenize( $name ),
      ];
    }
    if ( [] === $usable ) {
      return [];
    }

    // Stage 1: Exact case-insensitive match on category hint (most specific first).
    foreach ( array_reverse( $hints ) as $hint ) {
      $needle = strtolower( trim( (string) $hint ) );
      if ( '' === $needle ) {
        continue;
      }
      foreach ( $usable as $cat ) {
        if ( $cat['lower'] === $needle || $cat['slug'] === $needle ) {
          return [ $cat['id'] ];
        }
      }
    }

    // Stage 2: Weighted token overlap + retail domain keyword matching.
    $sources = [
      [ 'text' => implode( ' ', $hints ), 'weight' => 4 ],
      [ 'text' => $title,                 'weight' => 3 ],
      [ 'text' => $description,           'weight' => 1 ],
    ];

    $buckets    = self::retail_category_buckets();
    $best_id    = 0;
    $best_score = 0;

    foreach ( $usable as $cat ) {
      $score       = 0;
      $cat_buckets = self::matching_buckets_for_category( $cat['lower'], $cat['tokens'], $buckets );

      foreach ( $sources as $src ) {
        $raw_text = strtolower( html_entity_decode( (string) $src['text'], ENT_QUOTES, 'UTF-8' ) );
        if ( '' === trim( $raw_text ) ) {
          continue;
        }
        $src_tokens = self::tokenize( $raw_text );
        $weight     = $src['weight'];

        // Direct token overlap with store category name tokens.
        $overlap = array_intersect( $cat['tokens'], $src_tokens );
        if ( [] !== $overlap ) {
          $score += count( $overlap ) * 3 * $weight;
        }

        // Domain keyword bucket matches (handles multi-word phrases and synonyms).
        foreach ( $cat_buckets as $bucket_key ) {
          foreach ( $buckets[ $bucket_key ]['keywords'] as $kw ) {
            if ( self::contains_phrase( $raw_text, $src_tokens, $kw ) ) {
              $score += 2 * $weight;
              break;
            }
          }
        }
      }

      if ( $score > $best_score ) {
        $best_score = $score;
        $best_id    = $cat['id'];
      }
    }

    return $best_score >= 4 && $best_id > 0 ? [ $best_id ] : [];
  }

  /** Retail domain keyword buckets mapping product clues to store category roots. */
  private static function retail_category_buckets(): array {
    return [
      'books'       => [
        'cat_roots' => [ 'book', 'puzzle', 'activit', 'media', 'reading' ],
        'keywords'  => [ 'book', 'coloring', 'puzzle', 'sudoku', 'word find', 'word search', 'activity', 'paint with water', 'paperback', 'hardcover', 'comic', 'manga', 'novel', 'bendon', 'kappa', 'school zone' ],
      ],
      'electronics' => [
        'cat_roots' => [ 'electronic', 'tech', 'gadget', 'accessor', 'computer', 'phone' ],
        'keywords'  => [ 'charger', 'usb', 'usb-c', 'cable', 'adapter', 'battery', 'headphone', 'earbud', 'speaker', 'hdmi', 'bluetooth', 'electronic', 'power bank', 'cord' ],
      ],
      'outdoor'     => [
        'cat_roots' => [ 'outdoor', 'garden', 'lawn', 'sport', 'patio', 'camp', 'swim', 'pool' ],
        'keywords'  => [ 'sprinkler', 'hose', 'garden', 'lawn', 'diver', 'snorkel', 'swim', 'pool', 'camping', 'patio', 'grill', 'outdoor', 'sport', 'fishing', 'hiking', 'oscillating' ],
      ],
      'party'       => [
        'cat_roots' => [ 'party', 'decor', 'celebrat', 'event' ],
        'keywords'  => [ 'party', 'napkin', 'balloon', 'streamer', 'confetti', 'new years', 'birthday', 'tablecloth', 'banner', 'assortment', 'favor', 'decor', 'plate', 'cup' ],
      ],
      'seasonal'    => [
        'cat_roots' => [ 'seasonal', 'holiday', 'home', 'living', 'gift' ],
        'keywords'  => [ 'snowman', 'lantern', 'christmas', 'halloween', 'holiday', 'seasonal', 'ornament', 'wreath', 'candle', 'tabletop', 'flicker', 'magic seasons', 'festive' ],
      ],
      'toys'        => [
        'cat_roots' => [ 'toy', 'stuffed', 'plush', 'game', 'kid' ],
        'keywords'  => [ 'toy', 'plush', 'stuffed', 'doll', 'action figure', 'lego', 'board game', 'playset', 'fidget', 'nerf', 'hot wheels', 'barbie', 'funko', 'squishmallow' ],
      ],
      'snacks'      => [
        'cat_roots' => [ 'snack', 'food', 'candy', 'grocery', 'beverage', 'drink' ],
        'keywords'  => [ 'snack', 'candy', 'chips', 'cookie', 'cracker', 'chocolate', 'popcorn', 'gum', 'mint', 'jerky', 'granola', 'pretzel', 'soda', 'drink', 'beverage', 'spread', 'biscuit' ],
      ],
      'cosmetics'   => [
        'cat_roots' => [ 'cosmetic', 'beauty', 'skincare', 'makeup', 'personal' ],
        'keywords'  => [ 'cosmetic', 'makeup', 'lipstick', 'mascara', 'eyeshadow', 'lotion', 'shampoo', 'conditioner', 'soap', 'nail polish', 'perfume', 'skincare', 'serum', 'beauty', 'cleanser' ],
      ],
      'clothes'     => [
        'cat_roots' => [ 'cloth', 'shoe', 'apparel', 'fashion', 'wear', 'footwear' ],
        'keywords'  => [ 'shirt', 't-shirt', 'pants', 'jeans', 'dress', 'jacket', 'hoodie', 'sweater', 'sock', 'shoe', 'sneaker', 'boot', 'sandal', 'hat', 'cap', 'apparel', 'clothing', 'footwear' ],
      ],
      'stationery'  => [
        'cat_roots' => [ 'stationery', 'office', 'school', 'craft', 'supply' ],
        'keywords'  => [ 'pen', 'pencil', 'notebook', 'marker', 'crayon', 'folder', 'binder', 'tape', 'glue', 'stapler', 'envelope', 'planner', 'calendar', 'stationery', 'office', 'highlight' ],
      ],
    ];
  }

  /** @return string[] Bucket keys whose category roots match a store category name. */
  private static function matching_buckets_for_category( string $cat_lower, array $cat_tokens, array $buckets ): array {
    $matched = [];
    foreach ( $buckets as $key => $def ) {
      foreach ( $def['cat_roots'] as $root ) {
        if ( false !== strpos( $cat_lower, $root ) || in_array( $root, $cat_tokens, true ) ) {
          $matched[] = $key;
          break;
        }
      }
    }
    return $matched;
  }

  /** Match single-word keywords against normalized tokens, or multi-word phrases in raw text. */
  private static function contains_phrase( string $raw_lower, array $tokens, string $keyword ): bool {
    if ( false !== strpos( $keyword, ' ' ) || false !== strpos( $keyword, '-' ) ) {
      return false !== strpos( $raw_lower, $keyword );
    }
    $norm = self::singularize( $keyword );
    return in_array( $norm, $tokens, true );
  }

  /** Split text into normalized lowercase singular tokens without common stop words. */
  private static function tokenize( string $text ): array {
    $clean = strtolower( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
    $clean = str_replace( [ 'é', 'è', 'ê', 'á', 'à', 'ó', 'ú', 'ñ' ], [ 'e', 'e', 'e', 'a', 'a', 'o', 'u', 'n' ], $clean );
    $parts = preg_split( '/[^a-z0-9]+/', $clean ) ?: [];
    $stop  = [ 'and', 'the', 'for', 'with', 'from', 'pack', 'piece', 'pieces', 'title', 'titles', 'bundle', 'box', 'display', 'size', 'page', 'pages', 'set', 'assorted', 'count', 'bundle', 'per', 'his', 'her', 'new' ];
    $out   = [];
    foreach ( $parts as $p ) {
      if ( strlen( $p ) < 3 || is_numeric( $p ) || in_array( $p, $stop, true ) ) {
        continue;
      }
      $norm = self::singularize( $p );
      if ( ! in_array( $norm, $out, true ) ) {
        $out[] = $norm;
      }
    }
    return $out;
  }

  /** Simple English plural-to-singular stemmer for retail nouns. */
  private static function singularize( string $word ): string {
    if ( strlen( $word ) > 4 && 'ies' === substr( $word, -3 ) ) {
      return substr( $word, 0, -3 ) . 'y';
    }
    if ( strlen( $word ) > 4 && 'es' === substr( $word, -2 ) && in_array( substr( $word, -3, 1 ), [ 's', 'x', 'z', 'h' ], true ) ) {
      return substr( $word, 0, -2 );
    }
    if ( strlen( $word ) > 3 && 's' === substr( $word, -1 ) && 'ss' !== substr( $word, -2 ) ) {
      return substr( $word, 0, -1 );
    }
    return $word;
  }

  private static function length( string $text ): int {
    return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
  }

  private static function slice( string $text, int $max ): string {
    return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
  }

  /** The text cut to $max characters at the last space, never mid-word. */
  private static function cut_at_word( string $text, int $max ): string {
    if ( self::length( $text ) <= $max ) {
      return trim( $text );
    }
    $head  = self::slice( $text, $max );
    $space = strrpos( $head, ' ' );
    // Keep the whole cut when the first word alone is longer than the limit.
    return trim( false !== $space && $space > 0 ? substr( $head, 0, $space ) : $head );
  }
}
