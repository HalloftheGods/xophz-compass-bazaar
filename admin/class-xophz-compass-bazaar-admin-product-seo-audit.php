<?php
/**
 * Self-contained SEO audit and AI-assisted SEO + Product Tags generator for
 * the Bazaar Product Editor.
 *
 * Works with or without Alphabet Soup / SmartCrawl, and works on both saved
 * and unsaved products using the live editor state.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/admin
 */
class Xophz_Compass_Bazaar_Admin_Product_Seo_Audit {

  const AI_TIMEOUT_SECONDS = 25;

  /** @var string */
  private $plugin_name;

  /** @var string */
  private $version;

  public $action_hooks = [
    'wp_ajax_bazaar_audit_product_seo' => 'auditProductSeo',
  ];

  public function __construct( $plugin_name = 'xophz-compass-bazaar', $version = '1.0.0' ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  /** AJAX bazaar_audit_product_seo: live SEO/readability audit + AI SEO & tag suggestions. */
  public function auditProductSeo() {
    try {
      if ( ! Xophz_Compass_Bazaar_Security_Guard::can_any( 'bazaar_manage_catalog' ) ) {
        throw new \Exception( 'Permission denied.' );
      }

      $args  = Xophz_Compass_Bazaar_Core_Request::legacy_args();
      $input = self::normalize_input( $args );
      if ( '' === $input['title'] && '' === $input['description'] ) {
        throw new \Exception( 'Add a product name or description before running an SEO audit.' );
      }

      $ai_fill           = ! isset( $args->ai_fill ) || (bool) $args->ai_fill;
      $overwrite         = ! empty( $args->overwrite );
      $suggestions       = null;
      $suggestion_source = 'none';
      $provider          = '';
      $notice            = '';

      if ( $ai_fill ) {
        $ai = self::generate_ai_suggestions( $input );
        if ( ! empty( $ai['suggestions'] ) ) {
          $suggestions       = $ai['suggestions'];
          $suggestion_source = 'ai';
          $provider          = (string) ( $ai['provider'] ?? '' );
        } else {
          $suggestions       = self::fallback_suggestions( $input );
          $suggestion_source = 'local';
          $notice            = (string) ( $ai['notice'] ?? '' );
        }
      }

      $effective = $suggestions ? self::merge_suggestions( $input, $suggestions, $overwrite ) : $input;
      $audit     = self::compute_audit( $effective );

      $this->send_json_response( [
        'success'           => true,
        'seo_score'         => $audit['seo_score'],
        'geo_score'         => $audit['geo_score'],
        'readability_score' => $audit['readability_score'],
        'readability_grade' => $audit['readability_grade'],
        'seo'               => $audit['seo_html'],
        'checks'            => $audit['checks'],
        'focus_keyword'     => $effective['focus_keyword'],
        'suggestions'       => $suggestions,
        'suggestion_source' => $suggestion_source,
        'provider'          => $provider,
        'notice'            => $notice,
      ] );
    } catch ( \Throwable $e ) {
      $this->send_json_response( [
        'success' => false,
        'message' => $e->getMessage(),
      ] );
    }
  }

  /** Normalize request args into a clean product audit input array. */
  public static function normalize_input( $args ): array {
    $a = is_object( $args ) ? (array) $args : ( is_array( $args ) ? $args : [] );
    $clean_str = static function ( $val ): string {
      return is_scalar( $val ) ? trim( wp_strip_all_tags( (string) $val ) ) : '';
    };
    $clean_list = static function ( $val ) use ( $clean_str ): array {
      if ( ! is_array( $val ) ) {
        return [];
      }
      $out = [];
      foreach ( $val as $item ) {
        $s = $clean_str( is_array( $item ) ? ( $item['name'] ?? '' ) : ( is_object( $item ) ? ( $item->name ?? '' ) : $item ) );
        if ( '' !== $s && ! in_array( $s, $out, true ) ) {
          $out[] = $s;
        }
      }
      return $out;
    };

    $clean_faqs = static function ( $val ) use ( $clean_str ): array {
      if ( ! is_array( $val ) ) {
        return [];
      }
      $out = [];
      foreach ( $val as $row ) {
        $r = is_object( $row ) ? (array) $row : ( is_array( $row ) ? $row : [] );
        $q = $clean_str( $r['question'] ?? '' );
        $ans = $clean_str( $r['answer'] ?? '' );
        if ( '' !== $q && '' !== $ans ) {
          $out[] = [ 'question' => $q, 'answer' => $ans ];
        }
        if ( count( $out ) >= 6 ) {
          break;
        }
      }
      return $out;
    };

    return [
      'title'             => $clean_str( $a['title'] ?? '' ),
      'description'       => $clean_str( $a['description'] ?? '' ),
      'short_description' => $clean_str( $a['short_description'] ?? '' ),
      'focus_keyword'     => $clean_str( $a['focus_keyword'] ?? '' ),
      'seo_title'         => $clean_str( $a['seo_title'] ?? '' ),
      'meta_desc'         => $clean_str( $a['meta_desc'] ?? '' ),
      'og_title'          => $clean_str( $a['og_title'] ?? '' ),
      'og_desc'           => $clean_str( $a['og_desc'] ?? '' ),
      'geo_summary'       => $clean_str( $a['geo_summary'] ?? '' ),
      'geo_faqs'          => $clean_faqs( $a['geo_faqs'] ?? [] ),
      'price'             => $clean_str( $a['price'] ?? '' ),
      'sku'               => $clean_str( $a['sku'] ?? '' ),
      'tags'              => $clean_list( $a['tags'] ?? [] ),
      'categories'        => $clean_list( $a['categories'] ?? [] ),
      'has_image'         => ! empty( $a['has_image'] ),
    ];
  }

  /** Merge suggestions into input without overwriting existing fields unless $overwrite is true. */
  public static function merge_suggestions( array $input, array $suggestions, bool $overwrite = false ): array {
    $out = $input;
    foreach ( [ 'focus_keyword', 'seo_title', 'meta_desc', 'og_title', 'og_desc', 'geo_summary' ] as $field ) {
      $val = trim( (string) ( $suggestions[ $field ] ?? '' ) );
      if ( '' !== $val && ( $overwrite || '' === trim( (string) ( $out[ $field ] ?? '' ) ) ) ) {
        $out[ $field ] = $val;
      }
    }
    $existing_faqs = is_array( $out['geo_faqs'] ?? null ) ? $out['geo_faqs'] : [];
    $next_faqs     = is_array( $suggestions['geo_faqs'] ?? null ) ? $suggestions['geo_faqs'] : [];
    if ( [] !== $next_faqs && ( $overwrite || [] === $existing_faqs ) ) {
      $out['geo_faqs'] = $next_faqs;
    }
    $existing_lower = array_map( 'strtolower', $out['tags'] );
    foreach ( (array) ( $suggestions['tags'] ?? [] ) as $tag ) {
      $t = trim( (string) $tag );
      if ( '' !== $t && ! in_array( strtolower( $t ), $existing_lower, true ) ) {
        $out['tags'][]    = $t;
        $existing_lower[] = strtolower( $t );
      }
    }
    return $out;
  }

  /**
   * Pure PHP SEO + Readability audit. Runs without external SEO plugins.
   *
   * @param array $input Normalized product fields.
   * @return array{seo_score:int,readability_score:int,readability_grade:string,checks:array,seo_html:string}
   */
  public static function compute_audit( array $input ): array {
    $title      = trim( (string) ( $input['title'] ?? '' ) );
    $desc       = trim( (string) ( $input['description'] ?? '' ) );
    $short      = trim( (string) ( $input['short_description'] ?? '' ) );
    $body       = trim( $desc . ' ' . $short );
    $kw         = trim( (string) ( $input['focus_keyword'] ?? '' ) );
    $seo_title  = trim( (string) ( $input['seo_title'] ?? '' ) );
    $meta_desc  = trim( (string) ( $input['meta_desc'] ?? '' ) );
    $tags       = is_array( $input['tags'] ?? null ) ? $input['tags'] : [];
    $categories = is_array( $input['categories'] ?? null ) ? $input['categories'] : [];
    $has_image  = ! empty( $input['has_image'] );

    $checks = [];
    $points = 0;
    $max    = 0;

    $add = static function ( string $status, string $label, string $detail, int $earned, int $possible ) use ( &$checks, &$points, &$max ) {
      $checks[] = [ 'status' => $status, 'label' => $label, 'detail' => $detail ];
      $points  += $earned;
      $max     += $possible;
    };

    // 1. Focus keyword
    if ( '' === $kw ) {
      $add( 'fail', 'Focus Keyword', 'Missing focus keyword. Add a 2-4 word search phrase.', 0, 15 );
    } else {
      $kw_in_title = false !== stripos( $title . ' ' . $seo_title, $kw );
      if ( $kw_in_title ) {
        $add( 'pass', 'Focus Keyword', "Focus keyword \"{$kw}\" appears in title.", 15, 15 );
      } else {
        $add( 'warn', 'Focus Keyword', "Include \"{$kw}\" in your title or SEO title.", 9, 15 );
      }
    }

    // 2. SEO Title
    $seo_title_len = strlen( $seo_title );
    if ( 0 === $seo_title_len ) {
      $add( 'fail', 'SEO Title', 'Empty SEO title. Aim for 30-60 characters.', 0, 15 );
    } elseif ( $seo_title_len <= 60 && $seo_title_len >= 20 ) {
      $add( 'pass', 'SEO Title', "Good length ({$seo_title_len}/60 chars).", 15, 15 );
    } else {
      $add( 'warn', 'SEO Title', "Length is {$seo_title_len} chars (target 20-60).", 8, 15 );
    }

    // 3. Meta Description
    $meta_len = strlen( $meta_desc );
    if ( 0 === $meta_len ) {
      $add( 'fail', 'Meta Description', 'Missing meta description. Aim for 110-160 characters.', 0, 15 );
    } elseif ( $meta_len >= 90 && $meta_len <= 160 ) {
      $add( 'pass', 'Meta Description', "Great length ({$meta_len}/160 chars).", 15, 15 );
    } else {
      $add( 'warn', 'Meta Description', "Length is {$meta_len} chars (target 90-160).", 9, 15 );
    }

    // 4. Description Depth
    $words = '' === $body ? 0 : count( preg_split( '/\s+/', $body ) ?: [] );
    if ( $words >= 25 ) {
      $add( 'pass', 'Product Description', "Solid product copy ({$words} words).", 15, 15 );
    } elseif ( $words >= 10 ) {
      $add( 'warn', 'Product Description', "Short copy ({$words} words). Aim for 25+ words.", 9, 15 );
    } else {
      $add( 'fail', 'Product Description', 'Very thin description. Add key product details and benefits.', 2, 15 );
    }

    // 5. Product Tags
    $tag_count = count( $tags );
    if ( $tag_count >= 3 ) {
      $add( 'pass', 'Product Tags', "{$tag_count} tags assigned for store search and discovery.", 15, 15 );
    } elseif ( $tag_count > 0 ) {
      $add( 'warn', 'Product Tags', "Only {$tag_count} tag(s). Add 3-6 relevant tags.", 8, 15 );
    } else {
      $add( 'fail', 'Product Tags', 'No product tags assigned.', 0, 15 );
    }

    // 6. Category
    if ( count( $categories ) > 0 ) {
      $add( 'pass', 'Category', 'Assigned to ' . implode( ', ', array_slice( $categories, 0, 2 ) ) . '.', 15, 15 );
    } else {
      $add( 'fail', 'Category', 'Assign at least one store category.', 0, 15 );
    }

    // 7. Product Image
    if ( $has_image ) {
      $add( 'pass', 'Product Image', 'Product image is set.', 10, 10 );
    } else {
      $add( 'warn', 'Product Image', 'Add a product photo to improve clicks and conversions.', 0, 10 );
    }

    // GEO (Generative Engine Optimization) scoring & checklist
    $geo_summary = trim( (string) ( $input['geo_summary'] ?? '' ) );
    $geo_faqs    = is_array( $input['geo_faqs'] ?? null ) ? $input['geo_faqs'] : [];
    $price       = trim( (string) ( $input['price'] ?? '' ) );
    $sku         = trim( (string) ( $input['sku'] ?? '' ) );
    $geo_points  = 0;

    if ( strlen( $geo_summary ) >= 50 ) {
      $geo_points += 35;
      $checks[] = [ 'status' => 'pass', 'label' => 'GEO Citation Summary', 'detail' => 'Answer-ready product summary set for AI engines.' ];
    } elseif ( '' !== $geo_summary ) {
      $geo_points += 18;
      $checks[] = [ 'status' => 'warn', 'label' => 'GEO Citation Summary', 'detail' => 'Summary is brief. Expand to 1-2 factual sentences.' ];
    } else {
      $checks[] = [ 'status' => 'fail', 'label' => 'GEO Citation Summary', 'detail' => 'Missing AI citation summary for ChatGPT, Perplexity, and Google AI.' ];
    }

    $faq_count = count( $geo_faqs );
    if ( $faq_count >= 2 ) {
      $geo_points += 30;
      $checks[] = [ 'status' => 'pass', 'label' => 'GEO Buyer Q&A (FAQPage)', 'detail' => "{$faq_count} buyer Q&A pairs ready for FAQPage JSON-LD." ];
    } elseif ( 1 === $faq_count ) {
      $geo_points += 15;
      $checks[] = [ 'status' => 'warn', 'label' => 'GEO Buyer Q&A (FAQPage)', 'detail' => 'Add at least 2 Q&A pairs for stronger AI citations.' ];
    } else {
      $checks[] = [ 'status' => 'fail', 'label' => 'GEO Buyer Q&A (FAQPage)', 'detail' => 'No buyer Q&As yet. Run AI Audit to generate FAQPage schema.' ];
    }

    if ( count( $categories ) > 0 ) {
      $geo_points += 10;
    }
    if ( $tag_count >= 3 ) {
      $geo_points += 10;
    }
    if ( $has_image ) {
      $geo_points += 5;
    }
    if ( '' !== $price ) {
      $geo_points += 5;
    }
    if ( '' !== $sku ) {
      $geo_points += 5;
    }

    $seo_score   = $max > 0 ? (int) round( ( $points / $max ) * 100 ) : 0;
    $geo_score   = max( 0, min( 100, $geo_points ) );
    $readability = self::readability_score( '' !== $body ? $body : $title );
    $grade       = $readability >= 70 ? 'Easy' : ( $readability >= 50 ? 'Good' : ( $readability >= 30 ? 'Fair' : 'Needs Work' ) );
    $seo_html    = self::render_checks_html( $checks );

    return [
      'seo_score'         => max( 0, min( 100, $seo_score ) ),
      'geo_score'         => $geo_score,
      'readability_score' => $readability,
      'readability_grade' => $grade,
      'checks'            => $checks,
      'seo_html'          => $seo_html,
    ];
  }

  /** Deterministic fallback SEO & tags when no AI API key is configured. */
  public static function fallback_suggestions( array $input ): array {
    $title      = trim( (string) ( $input['title'] ?? '' ) );
    $desc       = trim( (string) ( $input['description'] ?? '' ) );
    $short      = trim( (string) ( $input['short_description'] ?? '' ) );
    $categories = is_array( $input['categories'] ?? null ) ? $input['categories'] : [];

    $clean_title = preg_replace( '/\s+/', ' ', $title );
    $clean_title = trim( (string) $clean_title );
    $tokens      = self::extract_keywords( $clean_title . ' ' . implode( ' ', $categories ) . ' ' . $desc );

    $focus = implode( ' ', array_slice( $tokens, 0, 3 ) );
    if ( '' === $focus ) {
      $focus = strtolower( substr( $clean_title, 0, 40 ) );
    }

    $seo_title = strlen( $clean_title ) <= 60 ? $clean_title : rtrim( substr( $clean_title, 0, 57 ) ) . '...';
    $base_desc = '' !== $desc ? $desc : ( '' !== $short ? $short : "Shop {$clean_title} at great everyday value." );
    if ( strlen( $base_desc ) < 90 && '' !== $clean_title ) {
      $base_desc = rtrim( $base_desc, '. ' ) . ". Shop {$clean_title} online or in-store today.";
    }
    $meta_desc = strlen( $base_desc ) <= 158 ? $base_desc : rtrim( substr( $base_desc, 0, 155 ) ) . '...';

    $tags     = array_slice( $tokens, 0, 6 );
    $cat_text = count( $categories ) > 0 ? ' in ' . $categories[0] : '';
    $geo_summary = '' !== $desc
      ? ( strlen( $desc ) <= 240 ? $desc : rtrim( substr( $desc, 0, 237 ) ) . '...' )
      : "{$clean_title} is an everyday value retail item{$cat_text}, available for quick pickup or delivery.";

    $geo_faqs = [
      [
        'question' => "What is {$clean_title}?",
        'answer'   => $geo_summary,
      ],
      [
        'question' => "Where can I buy {$clean_title}?",
        'answer'   => "You can order {$clean_title} online or pick it up in-store while supplies last.",
      ],
    ];

    return [
      'focus_keyword' => $focus,
      'seo_title'     => $seo_title,
      'meta_desc'     => $meta_desc,
      'og_title'      => $seo_title,
      'og_desc'       => $meta_desc,
      'geo_summary'   => $geo_summary,
      'geo_faqs'      => $geo_faqs,
      'tags'          => $tags,
    ];
  }

  /** Parse and sanitize JSON returned by an AI text provider. */
  public static function parse_ai_seo_json( string $raw ): ?array {
    $text = trim( $raw );
    if ( preg_match( '/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $m ) ) {
      $text = $m[1];
    } elseif ( preg_match( '/(\{.*\})/s', $text, $m ) ) {
      $text = $m[1];
    }
    $decoded = json_decode( $text, true );
    if ( ! is_array( $decoded ) ) {
      return null;
    }

    $str = static function ( $key, int $max ) use ( $decoded ): string {
      if ( ! isset( $decoded[ $key ] ) || ! is_scalar( $decoded[ $key ] ) ) {
        return '';
      }
      $val = trim( strip_tags( (string) $decoded[ $key ] ) );
      return strlen( $val ) > $max ? rtrim( substr( $val, 0, $max ) ) : $val;
    };

    $tags = [];
    if ( isset( $decoded['tags'] ) && is_array( $decoded['tags'] ) ) {
      foreach ( $decoded['tags'] as $tag ) {
        if ( ! is_scalar( $tag ) ) {
          continue;
        }
        $clean = strtolower( trim( strip_tags( (string) $tag ) ) );
        if ( '' !== $clean && strlen( $clean ) <= 40 && ! in_array( $clean, $tags, true ) ) {
          $tags[] = $clean;
        }
      }
    }

    $geo_faqs = [];
    if ( isset( $decoded['geo_faqs'] ) && is_array( $decoded['geo_faqs'] ) ) {
      foreach ( $decoded['geo_faqs'] as $row ) {
        if ( ! is_array( $row ) ) {
          continue;
        }
        $q = isset( $row['question'] ) && is_scalar( $row['question'] ) ? trim( strip_tags( (string) $row['question'] ) ) : '';
        $a = isset( $row['answer'] ) && is_scalar( $row['answer'] ) ? trim( strip_tags( (string) $row['answer'] ) ) : '';
        if ( '' !== $q && '' !== $a ) {
          $geo_faqs[] = [ 'question' => $q, 'answer' => $a ];
        }
        if ( count( $geo_faqs ) >= 4 ) {
          break;
        }
      }
    }

    return [
      'focus_keyword' => $str( 'focus_keyword', 60 ),
      'seo_title'     => $str( 'seo_title', 60 ),
      'meta_desc'     => $str( 'meta_desc', 160 ),
      'og_title'      => $str( 'og_title', 65 ),
      'og_desc'       => $str( 'og_desc', 160 ),
      'geo_summary'   => $str( 'geo_summary', 260 ),
      'geo_faqs'      => $geo_faqs,
      'tags'          => array_slice( $tags, 0, 8 ),
    ];
  }

  /** Attempt AI generation via configured Gemini, OpenAI, or Anthropic connector. */
  private static function generate_ai_suggestions( array $input ): array {
    $keys = [
      'google'    => self::connector_key( 'google' ),
      'openai'    => self::connector_key( 'openai' ),
      'anthropic' => self::connector_key( 'anthropic' ),
    ];

    $prompt = self::build_prompt( $input );

    if ( '' !== $keys['google'] ) {
      $raw = self::call_gemini_text( $keys['google'], $prompt );
      if ( is_string( $raw ) ) {
        $parsed = self::parse_ai_seo_json( $raw );
        if ( $parsed ) {
          return [ 'suggestions' => $parsed, 'provider' => 'google' ];
        }
      }
    }

    if ( '' !== $keys['openai'] ) {
      $raw = self::call_openai_text( $keys['openai'], $prompt );
      if ( is_string( $raw ) ) {
        $parsed = self::parse_ai_seo_json( $raw );
        if ( $parsed ) {
          return [ 'suggestions' => $parsed, 'provider' => 'openai' ];
        }
      }
    }

    if ( '' !== $keys['anthropic'] ) {
      $raw = self::call_anthropic_text( $keys['anthropic'], $prompt );
      if ( is_string( $raw ) ) {
        $parsed = self::parse_ai_seo_json( $raw );
        if ( $parsed ) {
          return [ 'suggestions' => $parsed, 'provider' => 'anthropic' ];
        }
      }
    }

    $has_any = '' !== $keys['google'] || '' !== $keys['openai'] || '' !== $keys['anthropic'];
    return [
      'suggestions' => null,
      'notice'      => $has_any
        ? 'AI provider did not respond; applied smart local SEO and tag suggestions.'
        : 'No AI API key configured under Settings > Connectors; applied smart local SEO and tag suggestions.',
    ];
  }

  private static function build_prompt( array $input ): string {
    $cats = '' !== implode( ', ', $input['categories'] ) ? implode( ', ', $input['categories'] ) : 'General';
    $tags = implode( ', ', $input['tags'] );
    return "You are an ecommerce SEO and GEO (Generative Engine Optimization) specialist for a retail discount store.\n"
      . "Generate clean SEO metadata, AI-citation-ready GEO copy, buyer Q&As, and WooCommerce product tags for this product.\n"
      . "Product Name: {$input['title']}\n"
      . "Categories: {$cats}\n"
      . "Existing Tags: {$tags}\n"
      . "Description: {$input['description']}\n"
      . "Short Description: {$input['short_description']}\n\n"
      . 'Return ONLY valid JSON with exact keys: '
      . '"focus_keyword" (2-4 word search phrase), '
      . '"seo_title" (35-60 chars, readable, includes focus keyword), '
      . '"meta_desc" (120-155 chars, includes focus keyword and clear value), '
      . '"og_title" (<= 65 chars for social sharing), '
      . '"og_desc" (110-155 chars for social sharing), '
      . '"geo_summary" (1-2 factual, citation-ready sentences under 240 chars stating what the product is, key specs, and who it is for), '
      . '"geo_faqs" (array of 2-3 objects with "question" and "answer" keys answering real shopper questions concisely), '
      . '"tags" (array of 5-7 concise lowercase retail search tags, no hashtags).';
  }

  private static function connector_key( string $id ): string {
    if ( 'google' === $id && class_exists( 'Xophz_Compass_HTTP' ) ) {
      $key = Xophz_Compass_HTTP::get_gemini_api_key();
      if ( is_string( $key ) && '' !== $key ) {
        return $key;
      }
    }
    if ( class_exists( 'Xophz_Compass_Connector_Key' ) ) {
      return Xophz_Compass_Connector_Key::get( $id );
    }
    return '';
  }

  private static function call_gemini_text( string $api_key, string $prompt ): ?string {
    $models  = [ 'gemini-2.5-flash', 'gemini-2.0-flash' ];
    $payload = [
      'contents'         => [ [ 'parts' => [ [ 'text' => $prompt ] ] ] ],
      'generationConfig' => [
        'responseMimeType' => 'application/json',
        'temperature'      => 0.3,
      ],
    ];
    foreach ( $models as $model ) {
      $res = wp_safe_remote_post( "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
        'headers' => [
          'Content-Type'   => 'application/json',
          'x-goog-api-key' => $api_key,
        ],
        'body'    => wp_json_encode( $payload ),
        'timeout' => self::AI_TIMEOUT_SECONDS,
      ] );
      if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
        continue;
      }
      $data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
      $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
      if ( is_string( $text ) && '' !== trim( $text ) ) {
        return $text;
      }
    }
    return null;
  }

  private static function call_openai_text( string $api_key, string $prompt ): ?string {
    $res = wp_safe_remote_post( 'https://api.openai.com/v1/chat/completions', [
      'headers' => [
        'Content-Type'  => 'application/json',
        'Authorization' => 'Bearer ' . $api_key,
      ],
      'body'    => wp_json_encode( [
        'model'           => 'gpt-4o-mini',
        'response_format' => [ 'type' => 'json_object' ],
        'messages'        => [ [ 'role' => 'user', 'content' => $prompt ] ],
        'temperature'     => 0.3,
      ] ),
      'timeout' => self::AI_TIMEOUT_SECONDS,
    ] );
    if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
      return null;
    }
    $data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
    $text = $data['choices'][0]['message']['content'] ?? '';
    return is_string( $text ) && '' !== trim( $text ) ? $text : null;
  }

  private static function call_anthropic_text( string $api_key, string $prompt ): ?string {
    $res = wp_safe_remote_post( 'https://api.anthropic.com/v1/messages', [
      'headers' => [
        'Content-Type'      => 'application/json',
        'x-api-key'         => $api_key,
        'anthropic-version' => '2023-06-01',
      ],
      'body'    => wp_json_encode( [
        'model'      => 'claude-3-5-haiku-latest',
        'max_tokens' => 450,
        'messages'   => [ [ 'role' => 'user', 'content' => $prompt ] ],
      ] ),
      'timeout' => self::AI_TIMEOUT_SECONDS,
    ] );
    if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
      return null;
    }
    $data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
    $text = $data['content'][0]['text'] ?? '';
    return is_string( $text ) && '' !== trim( $text ) ? $text : null;
  }

  private static function readability_score( string $text ): int {
    $clean = trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) );
    if ( '' === $clean ) {
      return 0;
    }
    $words     = max( 1, count( preg_split( '/\s+/', $clean ) ?: [] ) );
    $sentences = max( 1, preg_match_all( '/[.!?]+/', $clean ) );
    $syllables = max( $words, preg_match_all( '/[aeiouy]+/i', $clean ) );
    $flesch    = 206.835 - ( 1.015 * ( $words / $sentences ) ) - ( 84.6 * ( $syllables / $words ) );
    return (int) max( 0, min( 100, round( $flesch ) ) );
  }

  private static function extract_keywords( string $text ): array {
    $stop = [
      'the', 'and', 'for', 'with', 'from', 'that', 'this', 'your', 'each',
      'has', 'are', 'was', 'were', 'pack', 'per', 'title', 'titles', 'bundle',
      'great', 'easy', 'while', 'into', 'over', 'under', 'only', 'just', 'more',
    ];
    $parts = preg_split( '/[^a-z0-9]+/', strtolower( $text ) ) ?: [];
    $out   = [];
    foreach ( $parts as $p ) {
      if ( strlen( $p ) < 3 || is_numeric( $p ) || in_array( $p, $stop, true ) ) {
        continue;
      }
      if ( ! in_array( $p, $out, true ) ) {
        $out[] = $p;
      }
    }
    return $out;
  }

  private static function render_checks_html( array $checks ): string {
    $icons = [
      'pass' => '✓',
      'warn' => '!',
      'fail' => '✕',
    ];
    $items = [];
    foreach ( $checks as $c ) {
      $status = in_array( $c['status'], [ 'pass', 'warn', 'fail' ], true ) ? $c['status'] : 'warn';
      $icon   = $icons[ $status ];
      $label  = htmlspecialchars( (string) $c['label'], ENT_QUOTES, 'UTF-8' );
      $detail = htmlspecialchars( (string) $c['detail'], ENT_QUOTES, 'UTF-8' );
      $items[] = "<li class=\"bazaar-seo-check bazaar-seo-check--{$status}\"><strong>{$icon} {$label}:</strong> {$detail}</li>";
    }
    return '<ul class="bazaar-seo-checks">' . implode( '', $items ) . '</ul>';
  }

  private function send_json_response( $payload ): void {
    while ( ob_get_level() > 0 ) {
      @ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
    }
    Xophz_Compass::output_json( $payload );
  }
}
