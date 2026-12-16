<?php
/**
 * Quick Add: the phone-first add/restock screen's four admin-ajax actions.
 *
 *   bazaar_quick_lookup  {barcode}                  -> barcode, existing, draft, price_hint
 *   bazaar_quick_save    {client_uuid, mode, ...}   -> action, product, stock_before/after, undo_token
 *   bazaar_quick_undo    {undo_token}               -> action 'undone', product|null
 *   bazaar_quick_recent  {}                         -> today_count, items (current user, today)
 *   bazaar_quick_image   {url}                      -> mime, data_base64 (a found picture, through this server)
 *
 * bazaar_quick_image answers JSON, not image bytes: an <img> cannot send the
 * X-WP-Nonce header the guard asks for, and a nonce should not sit in a URL.
 *
 * Scan a pile (see Admin_Quick_Pile): a save may carry pile_id (modes add and
 * create). The pile row is taken before any stock is written and marked done
 * (saved_product_id, done_at) when the save succeeds, else put back; a row
 * that is already done answers code pile_done and changes nothing. With
 * pile_qty_seen (the count the screen showed), scans of that code that
 * landed after it stay in the pile as an open row. The
 * response then carries pile_item, the undo data records pile_id, and an
 * undo puts the row back in the pile (response pile_item).
 *
 * Guarantees:
 * - The computer never sets a price or a count: every price and quantity
 *   written comes from the request. A lookup never writes to the catalog.
 * - Existing items are found by exact SKU match on each candidate form of the
 *   code (never LIKE or prefix), then by WooCommerce's global unique id.
 * - Stock writes go through the same path as Admin_Product_Stock: the ledger
 *   service (adjust / set_count with adjust:{user}:{uuid} keys) in ledger
 *   mode, wc_update_product_stock inside a Stock_Context otherwise.
 * - Fix it ('set') and every undo change stock by a difference (adjust at
 *   the default location), never by writing a total, so sales made in
 *   between are kept and other stock locations are not touched.
 * - A create that fails after its product was saved removes that product,
 *   so a failed save leaves nothing behind.
 * - All four actions are mapped for the Bazaar Security_Guard through
 *   policy() (see Security_Guard::MODULE_POLICIES).
 * - A save is applied at most once per user and client_uuid within 24
 *   hours: a repeat returns the stored result. A save with no answer stays
 *   on the phone, so the repeat can come long after the first try. Only
 *   successes are stored, so "Try again" with the same client_uuid re-runs
 *   a failed save.
 * - A create attaches a picture only from this user's last lookup of the
 *   code, or an Open*Facts host, trying each in turn for at most
 *   IMAGE_BUDGET seconds; no picture still saves the item.
 * - A create with a valid code fills the long and short description (and an
 *   existing store category) from this server's own lookup of the code, see
 *   Admin_Product_Details. Text from the request is never used; a lookup that
 *   fails or is slow still saves the item, with no description.
 * - A create with a shareable code also goes in the Barcode_Memory, so other
 *   stores on this install can name the item (never its price or stock). An
 *   undo of that create takes the memory row back to how it was. A failure
 *   there never fails the save or the undo.
 * - A price under 0.25 or over 50 is refused with code confirm_price unless
 *   the request has price_confirmed true.
 * - An undo token works once, for 15 minutes, for the user who saved.
 *
 * Not guaranteed: in off and shadow modes two different client_uuids saving
 * the same item at the same moment both apply (as with update_product_stock);
 * an undo of a restock after the item sold below the added quantity can be
 * refused by the ledger (code failed).
 *
 * TODO(quick-add v2): photo + AI naming for items with no barcode or no
 * global record. The hook point is the 'not found' branch of quickLookup()
 * (draft stays null today) and the 'create' save, which already accepts a
 * title and an allowlisted image_url.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/admin
 */
class Xophz_Compass_Bazaar_Admin_Quick_Add {

  /** @var string */
  private $plugin_name;

  /** @var string */
  private $version;

  public $action_hooks = [
    'wp_ajax_bazaar_quick_lookup'      => 'quickLookup',
    'wp_ajax_bazaar_quick_restore'     => 'quickRestore',
    'wp_ajax_bazaar_quick_save'        => 'quickSave',
    'wp_ajax_bazaar_quick_undo'        => 'quickUndo',
    'wp_ajax_bazaar_quick_recent'      => 'quickRecent',
    'wp_ajax_bazaar_quick_image'       => 'quickImage',
    'wp_ajax_bazaar_quick_ai_identify' => 'quickAiIdentify',
  ];

  const MODES              = [ 'add', 'create', 'set' ];
  const IDEMPOTENCY_TTL    = 86400; // 24 hours (a literal: unit tests load this class without WordPress).
  const IDEM_PREFIX        = 'bazaar_qa_idem_';
  const LOCK_PREFIX        = 'bazaar_qa_lock_';
  const UNDO_TTL           = 900;
  const LOCK_STALE_AFTER   = 60;
  const LOG_META           = '_bazaar_quick_add';
  const LOG_MAX            = 200;
  const RECENT_MAX         = 20;
  const LAST_QTY_META      = '_bazaar_quick_add_last_qty';
  const CREATED_META       = '_bazaar_quick_add_created';
  const SKU_PREFIX_OPTION  = 'bazaar_quick_add_sku_prefix';
  const SKU_COUNTER_OPTION = 'bazaar_quick_add_sku_counter';
  const DEFAULT_SKU_PREFIX = 'QA-';
  const PRICE_MIN          = 0.01;
  const PRICE_MAX          = 100000.0;
  const CONFIRM_BELOW      = 0.25;
  const CONFIRM_ABOVE      = 50.0;
  const QTY_MAX_ADD        = 10000;
  const QTY_MAX_SET        = 100000;
  const TITLE_MAX          = 200;
  const IMAGE_HOSTS        = Xophz_Compass_Bazaar_Barcode_Sources::IMAGE_HOSTS;
  const IMAGE_BUDGET       = 15;
  // Extra pictures a new item may bring (the product gallery); the first picture is the main image.
  const GALLERY_MAX        = 6;
  // AI photo guardrails: one cashier scanning a pile cannot run up the AI bill.
  const AI_IMAGE_MAX_BYTES = 4194304; // 4 MB decoded.
  const AI_PER_MINUTE      = 12;
  const AI_PER_DAY         = 300;
  // Prepaid AI credit: the amount bought (dollars, set in this option) and what the AI has used of it (millionths of a dollar).
  const AI_CREDIT_OPTION       = 'bazaar_quick_ai_credit_usd';
  const AI_SPENT_OPTION        = 'bazaar_quick_ai_spent_micro_usd';
  const AI_TOKENS_OPTION       = 'bazaar_quick_ai_tokens_used';
  const AI_DEFAULT_CREDIT_USD  = 5.0;
  // One AI call, and everything one provider may spend, in seconds (the web server gives up near 60-100).
  const AI_CALL_TIMEOUT_SECONDS    = 15;
  const AI_PROVIDER_BUDGET_SECONDS = 25;

  /**
   * The Bazaar caps each action needs (any one of them). Read by
   * Security_Guard::caps_for for the admin-ajax wrapper, and by authorize()
   * here, so the guard and the handler can never disagree.
   *
   * @return array<string,string[]> action (without wp_ajax_) => caps
   */
  public static function policy(): array {
    $c = 'Xophz_Compass_Bazaar_Security_Capabilities';
    return [
      'bazaar_quick_lookup'      => [ $c::MANAGE_CATALOG, $c::MANAGE_STOCK, $c::RECEIVE ],
      'bazaar_quick_restore'     => [ $c::MANAGE_STOCK, $c::MANAGE_CATALOG ],
      'bazaar_quick_save'        => [ $c::MANAGE_STOCK, $c::MANAGE_CATALOG ],
      'bazaar_quick_undo'        => [ $c::MANAGE_STOCK, $c::MANAGE_CATALOG ],
      'bazaar_quick_recent'      => [ $c::MANAGE_CATALOG, $c::MANAGE_STOCK, $c::RECEIVE ],
      'bazaar_quick_image'       => [ $c::MANAGE_CATALOG, $c::MANAGE_STOCK, $c::RECEIVE ],
      'bazaar_quick_ai_identify' => [ $c::MANAGE_CATALOG, $c::MANAGE_STOCK, $c::RECEIVE ],
    ];
  }

  public function __construct( $plugin_name, $version ) {
    $this->plugin_name = $plugin_name;
    $this->version     = $version;
  }

  /* ------------------------------------------------------------------ */
  /* Actions                                                             */
  /* ------------------------------------------------------------------ */

  /** AJAX bazaar_quick_lookup. */
  public function quickLookup() {
    $this->authorize( 'bazaar_quick_lookup' );
    $args = Xophz_Compass::get_input_json();
    $fresh = ! empty( $args->fresh );
    try {
      $response = $this->lookup( isset( $args->barcode ) ? $args->barcode : '', $fresh );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_lookup: ' . $e->getMessage() );
      $response = self::failure( 'failed', 'That did not work. Try again.' );
    }
    self::respond( $response );
  }

  /** AJAX bazaar_quick_restore: untrash a trashed product so Quick Add can restock it. */
  public function quickRestore() {
    $this->authorize( 'bazaar_quick_restore' );
    $args       = Xophz_Compass::get_input_json();
    $product_id = isset( $args->product_id ) ? absint( $args->product_id ) : 0;
    if ( $product_id <= 0 ) {
      self::respond( self::failure( 'invalid_product', 'No trashed product specified.' ) );
      return;
    }
    $raw = wc_get_product( $product_id );
    if ( ! $raw ) {
      self::respond( self::failure( 'not_found', 'That item is no longer in the trash.' ) );
      return;
    }
    if ( 'trash' === $raw->get_status() ) {
      wp_untrash_post( $product_id );
    }
    $product = self::editable_product( $product_id );
    if ( ! $product ) {
      self::respond( self::unavailable( $product_id ) );
      return;
    }
    $last = get_post_meta( $product->get_id(), self::LAST_QTY_META, true );
    self::respond( [
      'success'  => true,
      'existing' => self::product_view( $product ) + [
        'last_added_qty' => is_numeric( $last ) && (int) $last > 0 ? (int) $last : null,
      ],
    ] );
  }

  /** AJAX bazaar_quick_save. */
  public function quickSave() {
    $this->authorize( 'bazaar_quick_save' );
    $args = Xophz_Compass::get_input_json();
    $uuid = isset( $args->client_uuid ) && is_string( $args->client_uuid ) ? $args->client_uuid : '';
    // 62, not Stock_Keys' 64: the stock writes append a two-character suffix (-a, -c, -s).
    if ( ! preg_match( '/^[A-Za-z0-9_-]{1,62}$/', $uuid ) ) {
      self::respond( self::failure( 'invalid_request', 'client_uuid is required (1 to 62 letters, digits, _ or -).' ) );
    }

    $user_id  = (int) get_current_user_id();
    $idem_key = self::IDEM_PREFIX . self::save_hash( $user_id, $uuid );
    $stored   = get_transient( $idem_key );
    if ( is_array( $stored ) ) {
      self::respond( $stored );
    }

    $lock = self::LOCK_PREFIX . self::save_hash( $user_id, $uuid );
    if ( ! self::acquire_lock( $lock ) ) {
      self::respond( self::failure( 'in_progress', 'Still saving. Try again in a moment.' ) );
    }
    // Read again under the lock: a twin request may have finished in between.
    $stored = self::stored_answer( $idem_key );
    if ( is_array( $stored ) ) {
      self::release_lock( $lock );
      self::respond( $stored );
    }
    try {
      $response = $this->save( $args, $uuid, $user_id );
    } catch ( Xophz_Compass_Bazaar_Core_Http_Error $e ) {
      $response = self::failure( $e->error_code(), $e->getMessage() );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: ' . $e->getMessage() );
      $response = self::failure( 'failed', "That didn't save. Nothing was lost." );
    }
    if ( ! empty( $response['success'] ) ) {
      set_transient( $idem_key, $response, self::IDEMPOTENCY_TTL );
    }
    self::release_lock( $lock );
    self::respond( $response );
  }

  /** AJAX bazaar_quick_undo. */
  public function quickUndo() {
    $this->authorize( 'bazaar_quick_undo' );
    $args  = Xophz_Compass::get_input_json();
    $token = isset( $args->undo_token ) && is_string( $args->undo_token ) ? $args->undo_token : '';
    try {
      $response = $this->undo( $token, (int) get_current_user_id() );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_undo: ' . $e->getMessage() );
      $response = self::failure( 'failed', 'That did not undo. Nothing was changed.' );
    }
    self::respond( $response );
  }

  /** AJAX bazaar_quick_recent. */
  public function quickRecent() {
    $this->authorize( 'bazaar_quick_recent' );
    $user_id = (int) get_current_user_id();
    $today   = wp_date( 'Y-m-d' );
    $items   = [];
    $count   = 0;
    foreach ( array_reverse( self::read_log( $user_id ) ) as $entry ) {
      if ( ! empty( $entry['undone'] ) || wp_date( 'Y-m-d', (int) $entry['at'] ) !== $today ) {
        continue;
      }
      if ( in_array( $entry['action'], [ 'created', 'stock_added' ], true ) ) {
        $count++;
      }
      if ( count( $items ) < self::RECENT_MAX ) {
        $items[] = [
          'product_id' => (int) $entry['product_id'],
          'title'      => (string) ( $entry['title'] ?? '' ),
          'qty'        => self::number_out( (float) ( $entry['qty'] ?? 0 ) ),
          'price'      => (string) ( $entry['price'] ?? '' ),
          'action'     => (string) $entry['action'],
          'at'         => wp_date( 'c', (int) $entry['at'] ),
        ];
      }
    }
    self::respond( [
      'success'     => true,
      'today_count' => $count,
      'items'       => $items,
      'ai_info'     => self::ai_vision_info() + [ 'quota' => self::ai_quota() ],
    ] );
  }

  /** AJAX bazaar_quick_image. */
  public function quickImage() {
    $this->authorize( 'bazaar_quick_image' );
    $args = Xophz_Compass::get_input_json();
    try {
      $picture = Xophz_Compass_Bazaar_Barcode_Image::fetch( isset( $args->url ) && is_string( $args->url ) ? $args->url : '' );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_image: ' . $e->getMessage() );
      $picture = null;
    }
    self::respond( $picture ? [ 'success' => true ] + $picture : self::failure( 'no_picture', 'That picture could not be shown.' ) );
  }

  /** AJAX bazaar_quick_ai_identify. Uses WP/Compass AI Connectors to identify a product from its photo. */
  public function quickAiIdentify() {
    $this->authorize( 'bazaar_quick_ai_identify' );
    $args       = Xophz_Compass::get_input_json();
    $image_data = isset( $args->image_data ) && is_string( $args->image_data ) ? trim( $args->image_data ) : '';
    $barcode    = isset( $args->barcode ) && is_string( $args->barcode ) ? sanitize_text_field( $args->barcode ) : '';
    $provider   = isset( $args->provider ) && is_string( $args->provider ) ? sanitize_key( $args->provider ) : '';

    if ( ! preg_match( '#^data:(image/(?:jpeg|png|webp|gif));base64,([A-Za-z0-9+/=\s]+)$#i', $image_data, $matches ) ) {
      self::respond( self::failure( 'invalid_image', 'Take a clear product photo first.' ) );
    }

    $mime = strtolower( $matches[1] );
    $b64  = preg_replace( '/\s+/', '', $matches[2] );
    if ( '' === $b64 ) {
      self::respond( self::failure( 'invalid_image', 'Take a clear product photo first.' ) );
    }

    $refusal = self::ai_guard_refusal( self::ai_decoded_size( $b64 ), self::ai_usage_count( 'minute' ), self::ai_usage_count( 'day' ), (array) apply_filters( 'bazaar_quick_ai_limits', [] ), (float) self::ai_quota()['left_usd'] );
    if ( null !== $refusal ) {
      self::respond( self::failure( $refusal['code'], $refusal['message'] ) + [ 'quota' => self::ai_quota() ] );
    }
    self::ai_usage_bump();

    try {
      $result = self::ai_identify_from_photo( $mime, $b64, $barcode, $provider );
      if ( ! empty( $result['success'] ) && is_array( $result['usage'] ?? null ) ) {
        self::ai_usage_record( (int) $result['usage']['input_tokens'] + (int) $result['usage']['output_tokens'], (float) $result['usage']['cost_usd'] );
      }
      self::respond( $result + [ 'quota' => self::ai_quota() ] );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_ai_identify: ' . $e->getMessage() );
      self::respond( self::failure( 'ai_failed', 'AI identification failed. Try again or enter details manually.' ) );
    }
  }

  /** Bytes the base64 text decodes to, without decoding it. */
  public static function ai_decoded_size( string $b64 ): int {
    $padding = strlen( $b64 ) - strlen( rtrim( $b64, '=' ) );
    return max( 0, (int) ( strlen( $b64 ) * 3 / 4 ) - min( 2, $padding ) );
  }

  /**
   * Pure verdict for one AI photo request: null to proceed, else the refusal.
   * Limits are filterable via `bazaar_quick_ai_limits` (max_bytes, per_minute, per_day).
   *
   * @return array{code:string,message:string}|null
   */
  public static function ai_guard_refusal( int $bytes, int $used_minute, int $used_day, array $limits = [], ?float $credit_left_usd = null ): ?array {
    $max_bytes  = (int) ( $limits['max_bytes'] ?? self::AI_IMAGE_MAX_BYTES );
    $per_minute = (int) ( $limits['per_minute'] ?? self::AI_PER_MINUTE );
    $per_day    = (int) ( $limits['per_day'] ?? self::AI_PER_DAY );
    if ( $bytes > $max_bytes ) {
      return [ 'code' => 'image_too_large', 'message' => 'That picture is too big. Take it again a little farther back.' ];
    }
    if ( null !== $credit_left_usd && $credit_left_usd <= 0 ) {
      return [ 'code' => 'ai_out_of_credit', 'message' => 'The AI credit is used up. Type the name instead.' ];
    }
    if ( $used_day >= $per_day ) {
      return [ 'code' => 'ai_daily_limit', 'message' => 'The AI has done its share for today. Type the name instead.' ];
    }
    if ( $used_minute >= $per_minute ) {
      return [ 'code' => 'ai_slow_down', 'message' => 'Slow down a moment, then try the AI again. You can type the name now.' ];
    }
    return null;
  }

  private static function ai_usage_key( string $window ): string {
    $stamp = 'minute' === $window ? gmdate( 'YmdHi' ) : gmdate( 'Ymd' );
    return 'bazaar_quick_ai_' . $window . '_' . get_current_user_id() . '_' . $stamp;
  }

  private static function ai_usage_count( string $window ): int {
    return (int) get_transient( self::ai_usage_key( $window ) );
  }

  /** Add one answered look's tokens and cost to the credit's running totals (cost kept in millionths of a dollar). */
  private static function ai_usage_record( int $tokens, float $cost_usd ): void {
    self::ai_add_to_option( self::AI_SPENT_OPTION, (int) round( max( 0.0, $cost_usd ) * 1000000 ) );
    self::ai_add_to_option( self::AI_TOKENS_OPTION, max( 0, $tokens ) );
  }

  /** Add to a running total in one step, so two looks finishing together both count. */
  private static function ai_add_to_option( string $name, int $add ): void {
    global $wpdb;
    if ( $add <= 0 ) {
      return;
    }
    add_option( $name, 0, '', 'no' );
    $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $add, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    wp_cache_delete( $name, 'options' );
    wp_cache_delete( 'alloptions', 'options' );
  }

  /** The AI credit: bought, used, and how many tokens that leaves. */
  private static function ai_quota(): array {
    $credit = get_option( self::AI_CREDIT_OPTION, null );
    $info   = self::ai_vision_info();
    $tokens = (int) ( $info['est_input_tokens'] + $info['est_output_tokens'] );
    return self::ai_credit_view(
      is_numeric( $credit ) ? (float) $credit : self::AI_DEFAULT_CREDIT_USD,
      (int) get_option( self::AI_SPENT_OPTION, 0 ),
      (int) get_option( self::AI_TOKENS_OPTION, 0 ),
      $tokens > 0 ? (float) $info['est_cost_usd'] / $tokens : 0.0,
      (array) apply_filters( 'bazaar_quick_ai_limits', [] )
    );
  }

  /**
   * Pure shape of the "gas gauge". The credit is the store's own number (what was bought),
   * not the AI company's balance, which a key cannot read. Tokens left is an estimate:
   * dollars left over the price of one token, learned from what the looks really cost
   * once there are enough of them, else from the model's price table.
   *
   * @return array{credit_usd:float,spent_usd:float,left_usd:float,tokens_used:int,tokens_left:int,share_left:float,per_minute:int}
   */
  public static function ai_credit_view( float $credit_usd, int $spent_micro_usd, int $tokens_used, float $fallback_usd_per_token, array $limits = [] ): array {
    $credit   = max( 0.0, $credit_usd );
    $spent    = max( 0, $spent_micro_usd ) / 1000000;
    $left     = max( 0.0, $credit - $spent );
    $learned  = $tokens_used >= 1000 && $spent > 0 ? $spent / $tokens_used : 0.0;
    $price    = $learned > 0 ? $learned : max( 0.0, $fallback_usd_per_token );
    return [
      'credit_usd'  => round( $credit, 6 ),
      'spent_usd'   => round( $spent, 6 ),
      'left_usd'    => round( $left, 6 ),
      'tokens_used' => max( 0, $tokens_used ),
      'tokens_left' => $price > 0 ? (int) floor( $left / $price ) : 0,
      'share_left'  => $credit > 0 ? round( $left / $credit, 4 ) : 0.0,
      'per_minute'  => max( 1, (int) ( $limits['per_minute'] ?? self::AI_PER_MINUTE ) ),
    ];
  }

  private static function ai_usage_bump(): void {
    foreach ( [ 'minute' => 120, 'day' => DAY_IN_SECONDS ] as $window => $ttl ) {
      set_transient( self::ai_usage_key( $window ), self::ai_usage_count( $window ) + 1, $ttl );
    }
  }

  /* ------------------------------------------------------------------ */
  /* Lookup                                                              */
  /* ------------------------------------------------------------------ */

  private function lookup( $raw, bool $fresh = false ): array {
    $code = Xophz_Compass_Bazaar_Barcode::normalize( is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '' );
    if ( '' === $code['raw'] ) {
      return self::failure( 'invalid_barcode', 'Scan or type the numbers under the bars.' );
    }
    $out = [
      'success'       => true,
      'barcode'       => [ 'raw' => $code['raw'], 'normalized' => $code['normalized'], 'valid' => $code['valid'] ],
      'existing'      => null,
      'trashed'       => null,
      'draft'         => null,
      'price_hint'    => null,
      'sources_tried' => [],
    ];

    $product_id = self::find_existing( $code );
    if ( $product_id > 0 ) {
      $raw_product = wc_get_product( $product_id );
      if ( $raw_product && 'trash' === $raw_product->get_status() ) {
        $last = get_post_meta( $raw_product->get_id(), self::LAST_QTY_META, true );
        $out['trashed'] = self::product_view( $raw_product ) + [
          'last_added_qty' => is_numeric( $last ) && (int) $last > 0 ? (int) $last : null,
        ];
      } elseif ( $raw_product ) {
        $product = self::editable_product( $product_id );
        if ( ! $product ) {
          return self::unavailable( $product_id );
        }
        $last = get_post_meta( $product->get_id(), self::LAST_QTY_META, true );
        $out['existing'] = self::product_view( $product ) + [
          'last_added_qty' => is_numeric( $last ) && (int) $last > 0 ? (int) $last : null,
        ];
        return $out;
      }
      // Orphaned postmeta row (deleted post): ignore and fall through to online lookup.
    }

    // Only a code with a valid check digit is worth a provider call; a typo is not.
    if ( $code['valid'] ) {
      $found = Xophz_Compass_Bazaar_Admin::global_barcode_lookup( $code['normalized'], true, $fresh );
      if ( isset( $found['sources_tried'] ) && is_array( $found['sources_tried'] ) ) {
        $out['sources_tried'] = $found['sources_tried'];
      }
      if ( 'found' === $found['status'] && is_array( $found['product'] ) ) {
        $p      = $found['product'];
        $images = Xophz_Compass_Bazaar_Barcode_Image::clean_list( $p['image_urls'] ?? [ $p['image_url'] ] );
        $out['draft'] = [
          'title'         => (string) $p['title'],
          'brand'         => (string) $p['brand'],
          'description'   => (string) $p['description'],
          'image_url'     => $images[0] ?? '',
          'image_urls'    => $images,
          'source'        => (string) $found['source'],
          'weight_lbs'    => (string) ( $p['weight_lbs'] ?? '' ),
          'weight_source' => (string) ( $p['weight_source'] ?? '' ),
        ];
        Xophz_Compass_Bazaar_Barcode_Image::remember_candidates( (int) get_current_user_id(), $code['normalized'], $images );
      }
      if ( is_array( $found['price_hint'] ) ) {
        $out['price_hint'] = $found['price_hint'];
      }
    }
    // TODO(quick-add v2): when draft is null, offer photo + AI naming here.
    return $out;
  }

  /**
   * The product whose SKU exactly equals one of the code's candidate forms,
   * else whose global unique id does. 0 when none.
   */
  public static function find_existing( array $code ): int {
    $candidates = isset( $code['candidates'] ) && is_array( $code['candidates'] ) ? $code['candidates'] : [];
    foreach ( $candidates as $candidate ) {
      $id = (int) wc_get_product_id_by_sku( $candidate );
      if ( $id > 0 ) {
        return $id;
      }
    }
    if ( function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
      foreach ( $candidates as $candidate ) {
        if ( ! ctype_digit( $candidate ) ) {
          continue;
        }
        $id = (int) wc_get_product_id_by_global_unique_id( $candidate );
        if ( $id > 0 ) {
          return $id;
        }
      }
    }
    global $wpdb;
    foreach ( $candidates as $candidate ) {
      if ( '' === $candidate ) {
        continue;
      }
      $id = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_barcode', 'barcode') AND meta_value = %s LIMIT 1",
        $candidate
      ) );
      if ( $id > 0 ) {
        return $id;
      }
    }
    return 0;
  }

  /* ------------------------------------------------------------------ */
  /* Save                                                                */
  /* ------------------------------------------------------------------ */

  /** Validate and apply one save. Returns the response body. */
  private function save( $args, string $uuid, int $user_id ): array {
    $mode = isset( $args->mode ) && is_string( $args->mode ) ? $args->mode : '';
    if ( ! in_array( $mode, self::MODES, true ) ) {
      return self::failure( 'invalid_request', 'mode must be add, create or set.' );
    }

    $price_raw = $args->regular_price ?? null;
    $price     = null;
    if ( null !== $price_raw && '' !== $price_raw ) {
      $price = self::parse_price( $price_raw );
      if ( null === $price ) {
        return self::failure( 'invalid_price', 'The price must be between $0.01 and $100,000.' );
      }
    }

    $qty_raw = $args->quantity ?? null;
    $qty     = null;
    if ( 'set' !== $mode || ( null !== $qty_raw && '' !== $qty_raw ) ) {
      $qty = self::parse_quantity( $qty_raw, 'set' === $mode ? 0 : 1, 'set' === $mode ? self::QTY_MAX_SET : self::QTY_MAX_ADD );
      if ( null === $qty ) {
        return 'set' === $mode
          ? self::failure( 'invalid_quantity', 'The count must be a whole number from 0 to 100,000.' )
          : self::failure( 'invalid_quantity', 'The count must be a whole number from 1 to 10,000.' );
      }
    }

    if ( 'create' === $mode && null === $price ) {
      return self::failure( 'price_required', 'A new item needs a price.' );
    }
    if ( 'set' === $mode && null === $price && null === $qty ) {
      return self::failure( 'invalid_request', 'Send a price, a count, or both.' );
    }
    if ( null !== $price && ( $price < self::CONFIRM_BELOW || $price > self::CONFIRM_ABOVE ) && ! self::confirmed( $args ) ) {
      return [
        'success' => false,
        'code'    => 'confirm_price',
        'message' => 'Is $' . self::price_out( $price ) . ' right?',
        'price'   => self::price_out( $price ),
      ];
    }

    $barcode = Xophz_Compass_Bazaar_Barcode::normalize( isset( $args->barcode ) && is_scalar( $args->barcode ) ? sanitize_text_field( (string) $args->barcode ) : '' );

    // Scan a pile: a save of a pile row (add or create) takes that row first,
    // so the same row can never add stock twice. Fix it ('set') ignores pile_id.
    $pile_id  = 0;
    $raw_pile = $args->pile_id ?? null;
    if ( in_array( $mode, [ 'add', 'create' ], true ) && null !== $raw_pile && '' !== $raw_pile ) {
      $pile_id = Xophz_Compass_Bazaar_Quick_Pile_Store::parse_id( $raw_pile );
      if ( $pile_id <= 0 ) {
        return self::failure( 'invalid_request', 'pile_id must be a number.' );
      }
      // pile_qty_seen: the count the screen showed. Scans that landed after it
      // go back in the pile instead of being closed with this row.
      $seen_raw = $args->pile_qty_seen ?? null;
      $seen_qty = null === $seen_raw ? null : Xophz_Compass_Bazaar_Quick_Pile_Store::parse_qty( $seen_raw );
      $claim    = Xophz_Compass_Bazaar_Quick_Pile_Store::claim( $pile_id, self::save_hash( $user_id, $uuid ), $seen_qty );
      if ( 'done' === $claim ) {
        return self::failure( 'pile_done', 'This item was already put on the shelf. Nothing was added.' );
      }
      if ( 'missing' === $claim ) {
        // Taken out of the pile meanwhile; the item is still in hand, so save it.
        $pile_id = 0;
      }
    }
    if ( $pile_id <= 0 ) {
      return $this->apply_mode( $mode, $args, $barcode, $qty, $price, $uuid, $user_id );
    }

    try {
      $response = $this->apply_mode( $mode, $args, $barcode, $qty, $price, $uuid, $user_id );
    } catch ( \Throwable $e ) {
      self::put_back_in_pile( $pile_id );
      throw $e;
    }
    if ( empty( $response['success'] ) || ! in_array( $response['action'] ?? '', [ 'created', 'stock_added' ], true ) ) {
      self::put_back_in_pile( $pile_id );
      return $response;
    }
    // The stock is written: a failure from here on must not turn the save into an error.
    try {
      Xophz_Compass_Bazaar_Quick_Pile_Store::finish( $pile_id, (int) $response['product']['product_id'] );
      self::attach_to_undo( (string) $response['undo_token'], [ 'pile_id' => $pile_id ] );
      $response['pile_item'] = Xophz_Compass_Bazaar_Quick_Pile_Store::item( $pile_id );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: pile row ' . $pile_id . ' saved but not recorded: ' . $e->getMessage() );
      $response['pile_item'] = null;
    }
    return $response;
  }

  /** Put a taken pile row back after a save that changed nothing (never throws). */
  private static function put_back_in_pile( int $pile_id ): void {
    try {
      Xophz_Compass_Bazaar_Quick_Pile_Store::reopen( $pile_id );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: could not put pile row ' . $pile_id . ' back: ' . $e->getMessage() );
    }
  }

  /** The save for one validated mode (add, create or set). */
  private function apply_mode( string $mode, $args, array $barcode, ?float $qty, ?float $price, string $uuid, int $user_id ): array {
    if ( 'create' === $mode ) {
      // A create that failed after the product was saved left nothing behind
      // (see apply_create), so a retry with the same client_uuid starts clean.
      $existing = self::find_existing( $barcode );
      if ( $existing > 0 ) {
        // apply_add answers unsupported_product when the match cannot be restocked here.
        return $this->apply_add( $existing, $qty, $price, $uuid, $user_id, $barcode );
      }
      $title = self::parse_title( $args->title ?? '' );
      if ( '' === $title ) {
        return self::failure( 'title_required', 'A new item needs a short name.' );
      }
      $images      = self::images_to_try( $args->image_url ?? null, $barcode, $user_id );
      $description = isset( $args->description ) && is_string( $args->description ) ? sanitize_textarea_field( $args->description ) : '';
      $image_data  = isset( $args->image_data ) && is_string( $args->image_data ) ? trim( $args->image_data ) : '';
      $gallery      = self::extra_pictures( $args->extra_image_data ?? null );
      $category_ids = self::parse_category_ids( $args->category_ids ?? null );
      $weight_raw   = $args->weight ?? null;
      $weight       = null;
      if ( null !== $weight_raw && '' !== trim( (string) $weight_raw ) ) {
        $weight = Xophz_Compass_Bazaar_Barcode_Weight::parse_user_weight( $weight_raw );
        if ( null === $weight ) {
          return self::failure( 'invalid_weight', 'Weight must be between 0.01 and 150 lbs.' );
        }
      }
      return $this->apply_create( $barcode, $title, $price, $qty, $images, $uuid, $user_id, $description, $image_data, $gallery, $category_ids, $weight );
    }

    $product_id = isset( $args->product_id ) && is_numeric( $args->product_id ) ? (int) $args->product_id : 0;
    if ( $product_id <= 0 ) {
      return self::failure( 'invalid_request', 'product_id is required.' );
    }
    if ( 'add' === $mode ) {
      return $this->apply_add( $product_id, $qty, $price, $uuid, $user_id, $barcode );
    }
    $seen_raw = $args->stock_seen ?? null;
    $seen     = is_int( $seen_raw ) || is_float( $seen_raw ) || ( is_string( $seen_raw ) && is_numeric( $seen_raw ) ) ? (float) $seen_raw : null;
    return $this->apply_set( $product_id, $qty, $price, $seen, $uuid, $user_id );
  }

  /** mode add (and create of a code that already exists): add to stock, change the price when sent and different. */
  private function apply_add( int $product_id, float $qty, ?float $price, string $uuid, int $user_id, array $barcode = [] ): array {
    $product = self::editable_product( $product_id );
    if ( ! $product ) {
      return self::unavailable( $product_id );
    }
    self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK );

    $prev_price    = (string) $product->get_regular_price();
    $price_changed = null !== $price && ! self::same_price( $prev_price, $price );
    if ( $price_changed ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_CATALOG );
    }
    $stock_before = $product->managing_stock() ? self::stock_number( $product ) : null;

    $dirty = self::ensure_stock_managed( $product );
    if ( $price_changed ) {
      $product->set_regular_price( self::price_out( $price ) );
      $dirty = true;
    }
    if ( $dirty ) {
      $product->save();
    }

    self::add_stock( $product_id, $qty, $uuid . '-a' );
    $product = self::fresh( $product_id );

    update_post_meta( $product_id, self::LAST_QTY_META, (int) $qty );
    if ( ! empty( $barcode ) ) {
      $barcode_val = ! empty( $barcode['normalized'] ) ? $barcode['normalized'] : ( ! empty( $barcode['digits'] ) ? $barcode['digits'] : ( $barcode['raw'] ?? '' ) );
      if ( '' !== $barcode_val ) {
        if ( empty( get_post_meta( $product_id, '_barcode', true ) ) ) {
          update_post_meta( $product_id, '_barcode', $barcode_val );
        }
        if ( empty( get_post_meta( $product_id, 'barcode', true ) ) ) {
          update_post_meta( $product_id, 'barcode', $barcode_val );
        }
        $restock_dirty = false;
        if ( '' === trim( (string) $product->get_sku( 'edit' ) ) ) {
          try {
            $product->set_sku( $barcode_val );
            $restock_dirty = true;
          } catch ( \Throwable $e ) {
            // SKU conflict
          }
        }
        if ( '' === trim( (string) $product->get_description( 'edit' ) ) && ! empty( $barcode['valid'] ) ) {
          $desc = self::describe_new( $product, $barcode );
          if ( '' !== $desc ) {
            $restock_dirty = true;
          }
        }
        if ( $restock_dirty ) {
          $product->save();
        }
      }
    }
    $log_id = self::log( $user_id, [
      'product_id' => $product_id,
      'title'      => $product->get_name(),
      'qty'        => $qty,
      'price'      => self::price_string( $product ),
      'action'     => 'stock_added',
    ] );
    $token = self::issue_undo( $user_id, [
      'action'        => 'stock_added',
      'product_id'    => $product_id,
      'qty'           => $qty,
      'price_changed' => $price_changed,
      'prev_price'    => $prev_price,
      'new_price'     => $price_changed ? self::price_out( $price ) : null,
      'log_id'        => $log_id,
    ] );
    return self::success( 'stock_added', $product, $stock_before, $token );
  }

  /** mode create: a new simple product, published, managing stock. */
  private function apply_create( array $barcode, string $title, float $price, float $qty, array $images, string $uuid, int $user_id, string $client_description = '', string $image_data = '', array $gallery = [], array $category_ids = [], ?string $weight = null ): array {
    self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_CATALOG );
    self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK );

    $sku     = self::sku_for( $barcode );
    $product = new WC_Product_Simple();
    $product->set_name( $title );
    $product->set_regular_price( self::price_out( $price ) );
    $product->set_status( 'publish' );
    $product->set_manage_stock( true );
    try {
      $product->set_sku( $sku );
    } catch ( WC_Data_Exception $e ) {
      $existing = self::find_existing( $barcode );
      if ( $existing > 0 ) {
        $existing_product = wc_get_product( $existing );
        if ( $existing_product && 'trash' === $existing_product->get_status() ) {
          $existing_product->set_sku( '' );
          $existing_product->save();
          $product->set_sku( $sku );
        } else {
          // Another save took this SKU since the duplicate check: restock that item instead.
          return $this->apply_add( $existing, $qty, $price, $uuid, $user_id, $barcode );
        }
      } else {
        throw $e;
      }
    }
    if ( $barcode['valid'] && method_exists( $product, 'set_global_unique_id' ) ) {
      try {
        $product->set_global_unique_id( $barcode['normalized'] );
      } catch ( WC_Data_Exception $e ) {
        // chemx-allow: the SKU already holds the code; a refused global id (taken or malformed) is not worth failing the save.
      }
    }
    if ( ! empty( $category_ids ) ) {
      $product->set_category_ids( $category_ids );
    }
    if ( '' !== $client_description && '' === $product->get_description( 'edit' ) ) {
      $product->set_description( wp_kses_post( $client_description ) );
    }
    $description = self::describe_new( $product, $barcode );
    if ( empty( $description ) && '' !== $client_description ) {
      $description = $client_description;
    }
    $resolved_weight = self::resolve_create_weight( $weight, $product, $title, (string) $description );
    if ( '' !== $resolved_weight ) {
      $product->set_weight( $resolved_weight );
    }
    $product_id  = (int) $product->save();
    if ( $product_id <= 0 ) {
      return self::failure( 'failed', "That didn't save. Nothing was lost." );
    }
    // From here until the stock is written, a failure removes the new
    // product again, so "Nothing was lost" is true and a retry with the same
    // client_uuid does not find (or duplicate) a half-made item.
    try {
      update_post_meta( $product_id, self::CREATED_META, time() );
      $barcode_val = ! empty( $barcode['normalized'] ) ? $barcode['normalized'] : ( ! empty( $barcode['digits'] ) ? $barcode['digits'] : ( $barcode['raw'] ?? '' ) );
      if ( '' !== $barcode_val ) {
        update_post_meta( $product_id, '_barcode', $barcode_val );
        update_post_meta( $product_id, 'barcode', $barcode_val );
      }
      $image = '' !== $image_data ? self::store_uploaded_image( $product_id, $image_data, $title ) : '';
      if ( '' === $image ) {
        $image = self::attach_first_image( $product_id, $images, $title );
      }
      self::store_gallery( $product_id, $gallery, $title );
      // Same path as saveProduct: save first, then write the quantity.
      Xophz_Compass_Bazaar_Admin_Product_Stock::set_quantity(
        $product_id,
        $qty,
        'product_form',
        Xophz_Compass_Bazaar_Admin_Product_Stock::adjust_key( $uuid . '-c' )
      );
    } catch ( \Throwable $e ) {
      self::discard_new_product( $product_id );
      throw $e;
    }
    $product = self::fresh( $product_id );

    update_post_meta( $product_id, self::LAST_QTY_META, (int) $qty );
    $log_id = self::log( $user_id, [
      'product_id' => $product_id,
      'title'      => $product->get_name(),
      'qty'        => $qty,
      'price'      => self::price_string( $product ),
      'action'     => 'created',
    ] );
    $token = self::issue_undo( $user_id, [
      'action'     => 'created',
      'product_id' => $product_id,
      'qty'        => $qty,
      'log_id'     => $log_id,
      'memory'     => self::remember_created( $barcode, $product->get_name(), $image, $description ),
    ] );
    return self::success( 'created', $product, null, $token );
  }

  /**
   * Resolve shipping weight in lbs for a newly created product.
   * Priority: explicit user weight -> text extraction -> category/default fallback.
   */
  private static function resolve_create_weight( ?string $weight, WC_Product $product, string $title, string $description ): string {
    if ( null !== $weight && '' !== $weight ) {
      return $weight;
    }
    $slugs = [];
    if ( function_exists( 'get_term' ) ) {
      foreach ( $product->get_category_ids() as $term_id ) {
        $term = get_term( (int) $term_id, 'product_cat' );
        if ( $term && ! is_wp_error( $term ) ) {
          $slugs[] = (string) $term->slug;
          $slugs[] = (string) $term->name;
        }
      }
    }
    $resolved = Xophz_Compass_Bazaar_Barcode_Weight::resolve_for_product(
      [ 'title' => $title, 'description' => $description ],
      $slugs
    );
    return (string) ( $resolved['weight_lbs'] ?? '' );
  }

  /**
   * Fill the descriptions and category of a product not yet saved from the
   * server's lookup of its code (never throws: no details is a fine answer).
   *
   * @return string The long description written, '' when none.
   */
  private static function describe_new( WC_Product $product, array $barcode ): string {
    try {
      $answer  = Xophz_Compass_Bazaar_Admin_Product_Details::details_for( $barcode );
      $written = Xophz_Compass_Bazaar_Admin_Product_Details::fill_new_product( $product, $answer['details'] );
      return (string) ( $written['description'] ?? '' );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: no details for the new item: ' . $e->getMessage() );
      return '';
    }
  }

  /** Tell the Barcode_Memory about a saved create (never throws). @return array|null Its undo record. */
  private static function remember_created( array $barcode, string $title, string $image, string $description = '' ): ?array {
    if ( ! $barcode['valid'] ) {
      return null;
    }
    try {
      return Xophz_Compass_Bazaar_Barcode_Memory::remember_store( $barcode['normalized'], $title, $image, $description );
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: barcode memory not updated: ' . $e->getMessage() );
      return null;
    }
  }

  /**
   * mode set (Fix it): a price and/or a stock total on one product.
   *
   * The stock is written as a change, never as an absolute: the change is
   * quantity minus stock_seen (the total the phone last showed), else minus
   * the stock now. So a sale between the save and the fix is kept, and in
   * ledger mode only the default location moves (as with add_stock).
   */
  private function apply_set( int $product_id, ?float $qty, ?float $price, ?float $stock_seen, string $uuid, int $user_id ): array {
    $product = self::editable_product( $product_id );
    if ( ! $product ) {
      return self::unavailable( $product_id );
    }
    if ( null !== $qty ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK );
    }
    $prev_price    = (string) $product->get_regular_price();
    $price_changed = null !== $price && ! self::same_price( $prev_price, $price );
    if ( $price_changed ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_CATALOG );
    }
    $stock_before = $product->managing_stock() ? self::stock_number( $product ) : null;

    $dirty = null !== $qty && self::ensure_stock_managed( $product );
    if ( $price_changed ) {
      $product->set_regular_price( self::price_out( $price ) );
      $dirty = true;
    }
    if ( $dirty ) {
      $product->save();
    }
    $delta = 0.0;
    if ( null !== $qty ) {
      $now   = null !== $stock_before ? $stock_before : 0.0;
      $base  = null !== $stock_seen ? $stock_seen : $now;
      // Never take the shelf below 0.
      $delta = max( $qty - $base, -max( 0.0, $now ) );
      if ( abs( $delta ) > 0.00005 ) {
        self::add_stock( $product_id, $delta, $uuid . '-s' );
      } else {
        $delta = 0.0;
      }
    }
    $stock_changed = 0.0 !== $delta;
    $product       = self::fresh( $product_id );
    $stock_after   = $product->managing_stock() ? self::stock_number( $product ) : null;

    // Fix it corrects today's entry for this item instead of adding a second one.
    $fixed = self::fix_log_entry( $user_id, $product_id, $product, $delta );
    if ( null === $fixed ) {
      $log_id = self::log( $user_id, [
        'product_id' => $product_id,
        'title'      => $product->get_name(),
        'qty'        => null !== $stock_after ? $stock_after : 0,
        'price'      => self::price_string( $product ),
        'action'     => 'updated',
      ] );
      $fixed = [ 'log_id' => $log_id, 'log_before' => null ];
    }
    $token = self::issue_undo( $user_id, [
      'action'        => 'updated',
      'product_id'    => $product_id,
      'price_changed' => $price_changed,
      'prev_price'    => $prev_price,
      'new_price'     => $price_changed ? self::price_out( $price ) : null,
      'stock_changed' => $stock_changed,
      'stock_delta'   => $delta,
      'log_id'        => $fixed['log_id'],
      'log_before'    => $fixed['log_before'],
    ] );
    return self::success( 'updated', $product, $stock_before, $token );
  }

  /* ------------------------------------------------------------------ */
  /* Undo                                                                */
  /* ------------------------------------------------------------------ */

  private function undo( string $token, int $user_id ): array {
    if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
      return self::failure( 'expired', 'It is too late to undo that.' );
    }
    $key  = self::undo_key( $token );
    $data = get_transient( $key );
    if ( ! is_array( $data ) || empty( $data['action'] ) ) {
      return self::failure( 'expired', 'It is too late to undo that.' );
    }
    if ( (int) ( $data['user_id'] ?? 0 ) !== $user_id ) {
      return self::failure( 'forbidden', 'Only the person who saved this can undo it.' );
    }
    // Claim the token: a second tap (or a second device) finds it gone.
    if ( ! delete_transient( $key ) ) {
      return self::failure( 'expired', 'It is too late to undo that.' );
    }

    try {
      $product = $this->reverse( $data, $token );
    } catch ( \Throwable $e ) {
      $left = max( 60, (int) ( $data['expires'] ?? 0 ) - time() );
      set_transient( $key, $data, $left );
      if ( $e instanceof Xophz_Compass_Bazaar_Core_Http_Error ) {
        return self::failure( $e->error_code(), $e->getMessage() );
      }
      throw $e;
    }

    if ( ! empty( $data['log_before'] ) && is_array( $data['log_before'] ) ) {
      self::replace_log_entry( $user_id, (string) $data['log_id'], $data['log_before'] );
    } else {
      self::mark_undone( $user_id, (string) ( $data['log_id'] ?? '' ) );
    }
    $response = [ 'success' => true, 'action' => 'undone', 'product' => $product ? self::product_view( $product ) : null ];
    if ( ! empty( $data['memory'] ) && is_array( $data['memory'] ) ) {
      // The stock is already back: a failure here must not report the undo as failed.
      try {
        Xophz_Compass_Bazaar_Barcode_Memory::restore( $data['memory'] );
      } catch ( \Throwable $e ) {
        error_log( 'bazaar_quick_undo: barcode memory not restored: ' . $e->getMessage() );
      }
    }
    if ( ! empty( $data['pile_id'] ) ) {
      // The stock is already back: a failure here must not report the undo as failed.
      try {
        $open_id               = Xophz_Compass_Bazaar_Quick_Pile_Store::reopen( (int) $data['pile_id'] );
        $response['pile_item'] = $open_id > 0 ? Xophz_Compass_Bazaar_Quick_Pile_Store::item( $open_id ) : null;
      } catch ( \Throwable $e ) {
        error_log( 'bazaar_quick_undo: could not put pile row ' . (int) $data['pile_id'] . ' back: ' . $e->getMessage() );
        $response['pile_item'] = null;
      }
    }
    return $response;
  }

  /** Apply the reverse of one save. Returns the product afterwards, null when it was trashed or is gone. */
  private function reverse( array $data, string $token ): ?WC_Product {
    $product_id = (int) $data['product_id'];
    $product    = wc_get_product( $product_id );
    if ( ! $product || 'trash' === $product->get_status() ) {
      return null;
    }
    $undo_uuid = 'undo-' . $token;
    $qty       = (float) ( $data['qty'] ?? 0 );

    if ( 'created' === $data['action'] ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_CATALOG );
      $untouched = 0 === (int) $product->get_total_sales()
        && $product->managing_stock()
        && abs( self::stock_number( $product ) - $qty ) < 0.00005;
      $take = self::undo_quantity( $product, $qty );
      if ( $take > 0 ) {
        self::add_stock( $product_id, -$take, $undo_uuid );
      }
      if ( $untouched ) {
        $product = self::fresh( $product_id );
        $product->delete( false );
        return null;
      }
      return self::fresh( $product_id );
    }

    if ( 'stock_added' === $data['action'] ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK );
      $take = self::undo_quantity( $product, $qty );
      if ( $take > 0 ) {
        self::add_stock( $product_id, -$take, $undo_uuid );
      }
      self::restore_price( $product_id, $data );
      return self::fresh( $product_id );
    }

    // updated: take back exactly the change the fix made, so sales since stay counted.
    self::restore_price( $product_id, $data );
    $delta = (float) ( $data['stock_delta'] ?? 0 );
    if ( ! empty( $data['stock_changed'] ) && 0.0 !== $delta ) {
      self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_STOCK );
      $back = $delta > 0 ? -self::undo_quantity( $product, $delta ) : -$delta;
      if ( 0.0 !== $back ) {
        self::add_stock( $product_id, $back, $undo_uuid );
      }
    }
    return self::fresh( $product_id );
  }

  /**
   * How much an undo takes back: the quantity added, but never more than is
   * on hand now (so an undo after a sale does not leave stock below 0).
   */
  private static function undo_quantity( WC_Product $product, float $qty ): float {
    if ( ! $product->managing_stock() || $qty <= 0 ) {
      return 0.0;
    }
    return min( $qty, max( 0.0, self::stock_number( $product ) ) );
  }

  /** Put the previous regular price back when this save changed it and nobody changed it since. */
  private static function restore_price( int $product_id, array $data ): void {
    if ( empty( $data['price_changed'] ) ) {
      return;
    }
    $product = self::fresh( $product_id );
    if ( null !== $data['new_price'] && ! self::same_price( (string) $product->get_regular_price(), (float) $data['new_price'] ) ) {
      return;
    }
    self::require_cap( Xophz_Compass_Bazaar_Security_Capabilities::MANAGE_CATALOG );
    $product->set_regular_price( (string) $data['prev_price'] );
    $product->save();
  }

  /** Store the undo data for 15 minutes and return its token. */
  private static function issue_undo( int $user_id, array $data ): string {
    $token = bin2hex( random_bytes( 16 ) );
    $data  = array_merge( $data, [ 'user_id' => $user_id, 'expires' => time() + self::UNDO_TTL ] );
    set_transient( self::undo_key( $token ), $data, self::UNDO_TTL );
    return $token;
  }

  /** Add fields to stored undo data, keeping its expiry. */
  private static function attach_to_undo( string $token, array $fields ): void {
    $key  = self::undo_key( $token );
    $data = get_transient( $key );
    if ( ! is_array( $data ) ) {
      return;
    }
    $left = max( 60, (int) ( $data['expires'] ?? 0 ) - time() );
    set_transient( $key, array_merge( $data, $fields ), $left );
  }

  private static function undo_key( string $token ): string {
    return 'bazaar_qa_undo_' . $token;
  }

  /* ------------------------------------------------------------------ */
  /* Stock path (same as Admin_Product_Stock)                            */
  /* ------------------------------------------------------------------ */

  /**
   * Add (or, with a negative delta, subtract) stock. Ledger mode: Stock_Service
   * adjust at the product's location with key adjust:{user}:{uuid}. Off and
   * shadow modes: an atomic wc_update_product_stock inside a Stock_Context.
   *
   * @throws Xophz_Compass_Bazaar_Core_Http_Error|InvalidArgumentException
   */
  private static function add_stock( int $product_id, float $delta, string $uuid ): void {
    $product = self::fresh( $product_id );
    if ( Xophz_Compass_Bazaar_Stock_Mode::is_ledger() ) {
      $location = Xophz_Compass_Bazaar_Admin_Product_Stock::location( $product_id );
      Xophz_Compass_Bazaar_Admin_Product_Stock::prepare_stock( [ (int) $product->get_stock_managed_by_id() ] );
      Xophz_Compass_Bazaar_Stock_Factory::service()->adjust(
        Xophz_Compass_Bazaar_Admin_Product_Stock::adjust_key( $uuid ),
        $product_id,
        $location,
        $delta,
        'adjust',
        Xophz_Compass_Bazaar_Admin_Product_Stock::meta()
      );
      return;
    }
    Xophz_Compass_Bazaar_Stock_Context::with(
      'adjust',
      function () use ( $product, $delta ) {
        wc_update_product_stock( $product, abs( $delta ), $delta >= 0 ? 'increase' : 'decrease' );
      },
      [ 'type' => 'adjustment' ]
    );
  }

  /**
   * Turn stock management on when it is off. Off and shadow modes also give a
   * NULL `_stock` a 0 so an increase has a number to add to (ledger mode does
   * that in prepare_stock). Returns true when the product needs a save.
   */
  private static function ensure_stock_managed( WC_Product $product ): bool {
    $dirty = false;
    if ( ! $product->get_manage_stock() ) {
      $product->set_manage_stock( true );
      $dirty = true;
    }
    if ( ! Xophz_Compass_Bazaar_Stock_Mode::is_ledger() && null === $product->get_stock_quantity() ) {
      $product->set_stock_quantity( 0 );
      $dirty = true;
    }
    return $dirty;
  }

  /* ------------------------------------------------------------------ */
  /* Log ("Items added today")                                           */
  /* ------------------------------------------------------------------ */

  /** @return array[] Oldest first. */
  private static function read_log( int $user_id ): array {
    $log = get_user_meta( $user_id, self::LOG_META, true );
    if ( ! is_array( $log ) ) {
      return [];
    }
    return array_values( array_filter( $log, function ( $entry ) {
      return is_array( $entry ) && isset( $entry['id'], $entry['product_id'], $entry['action'], $entry['at'] );
    } ) );
  }

  /** Keep entries from the last two days, at most LOG_MAX. */
  private static function write_log( int $user_id, array $log ): void {
    $cutoff = time() - 2 * DAY_IN_SECONDS;
    $log    = array_values( array_filter( $log, function ( $entry ) use ( $cutoff ) {
      return (int) $entry['at'] >= $cutoff;
    } ) );
    if ( count( $log ) > self::LOG_MAX ) {
      $log = array_slice( $log, -self::LOG_MAX );
    }
    update_user_meta( $user_id, self::LOG_META, $log );
  }

  /** Append an entry; returns its id. */
  private static function log( int $user_id, array $entry ): string {
    $id    = bin2hex( random_bytes( 8 ) );
    $log   = self::read_log( $user_id );
    $log[] = array_merge( $entry, [ 'id' => $id, 'at' => time(), 'undone' => false ] );
    self::write_log( $user_id, $log );
    return $id;
  }

  private static function mark_undone( int $user_id, string $id ): void {
    if ( '' === $id ) {
      return;
    }
    $log = self::read_log( $user_id );
    foreach ( $log as $i => $entry ) {
      if ( $entry['id'] === $id ) {
        $log[ $i ]['undone'] = true;
      }
    }
    self::write_log( $user_id, $log );
  }

  private static function replace_log_entry( int $user_id, string $id, array $before ): void {
    $log = self::read_log( $user_id );
    foreach ( $log as $i => $entry ) {
      if ( $entry['id'] === $id ) {
        $log[ $i ] = $before;
      }
    }
    self::write_log( $user_id, $log );
  }

  /**
   * After a Fix it: update the newest of today's add/create entries for the
   * product (its price, and its qty by the stock change the fix made).
   * Returns log_id and log_before, or null when there is no such entry.
   */
  private static function fix_log_entry( int $user_id, int $product_id, WC_Product $product, float $delta ): ?array {
    $log   = self::read_log( $user_id );
    $today = wp_date( 'Y-m-d' );
    for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
      $entry = $log[ $i ];
      if ( (int) $entry['product_id'] !== $product_id || ! empty( $entry['undone'] )
        || ! in_array( $entry['action'], [ 'created', 'stock_added' ], true )
        || wp_date( 'Y-m-d', (int) $entry['at'] ) !== $today ) {
        continue;
      }
      $before         = $entry;
      $entry['price'] = self::price_string( $product );
      $entry['title'] = $product->get_name();
      $entry['qty'] = max( 0.0, (float) $entry['qty'] + $delta );
      $log[ $i ] = $entry;
      self::write_log( $user_id, $log );
      return [ 'log_id' => (string) $entry['id'], 'log_before' => $before ];
    }
    return null;
  }

  /* ------------------------------------------------------------------ */
  /* Products                                                            */
  /* ------------------------------------------------------------------ */

  /** A product Quick Add may change: simple or variation, or any type that already manages its own stock. */
  private static function editable_product( int $product_id ): ?WC_Product {
    $product = wc_get_product( $product_id );
    if ( ! $product || 'trash' === $product->get_status() ) {
      return null;
    }
    if ( in_array( $product->get_type(), [ 'grouped', 'external' ], true ) ) {
      return null;
    }
    if ( ! in_array( $product->get_type(), [ 'simple', 'variation' ], true ) && ! $product->get_manage_stock() ) {
      return null;
    }
    return $product;
  }

  /** Why a product cannot be changed here: gone, or a kind Quick Add does not restock. */
  private static function unavailable( int $product_id ): array {
    $product = $product_id > 0 ? wc_get_product( $product_id ) : null;
    if ( ! $product || 'trash' === $product->get_status() ) {
      return self::failure( 'not_found', 'That item is not in the store any more.' );
    }
    return self::failure(
      'unsupported_product',
      'This item is set up in a way Quick Add cannot change. Edit it by clicking the pencil on the Inventory page.'
    );
  }

  /** Remove a product this request just created (and the picture it sideloaded), for a create that failed partway. */
  private static function discard_new_product( int $product_id ): void {
    try {
      $product   = wc_get_product( $product_id );
      $image_ids = array_merge(
        [ (int) get_post_thumbnail_id( $product_id ) ],
        $product ? array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) : []
      );
      foreach ( array_filter( $image_ids ) as $image_id ) {
        wp_delete_attachment( $image_id, true );
      }
      if ( $product ) {
        $product->delete( true );
      } else {
        wp_delete_post( $product_id, true );
      }
    } catch ( \Throwable $e ) {
      error_log( 'bazaar_quick_save: could not remove half-made product ' . $product_id . ': ' . $e->getMessage() );
    }
  }

  /** The product read again after a stock write (meta cache dropped). */
  private static function fresh( int $product_id ): WC_Product {
    wp_cache_delete( $product_id, 'post_meta' );
    $product = wc_get_product( $product_id );
    if ( ! $product ) {
      throw new RuntimeException( 'Product ' . $product_id . ' could not be read.' );
    }
    return $product;
  }

  /** {product_id, title, price, stock, thumb} */
  private static function product_view( WC_Product $product ): array {
    return [
      'product_id' => (int) $product->get_id(),
      'title'      => (string) $product->get_name(),
      'price'      => self::price_string( $product ),
      'stock'      => $product->managing_stock() ? self::number_out( self::stock_number( $product ) ) : null,
      'thumb'      => self::thumb( $product ),
    ];
  }

  private static function success( string $action, WC_Product $product, ?float $stock_before, string $token ): array {
    $view = self::product_view( $product );
    return [
      'success'      => true,
      'action'       => $action,
      'product'      => $view,
      'stock_before' => null === $stock_before ? null : self::number_out( $stock_before ),
      'stock_after'  => $view['stock'],
      'undo_token'   => $token,
    ];
  }

  private static function stock_number( WC_Product $product ): float {
    return (float) $product->get_stock_quantity();
  }

  /** The regular price with 2 decimals, else the active price, else ''. */
  private static function price_string( WC_Product $product ): string {
    $price = $product->get_regular_price();
    if ( '' === (string) $price ) {
      $price = $product->get_price();
    }
    return is_numeric( $price ) ? self::price_out( (float) $price ) : '';
  }

  private static function thumb( WC_Product $product ): string {
    $image_id = (int) $product->get_image_id();
    if ( ! $image_id && $product->get_parent_id() ) {
      $parent   = wc_get_product( $product->get_parent_id() );
      $image_id = $parent ? (int) $parent->get_image_id() : 0;
    }
    if ( ! $image_id ) {
      return '';
    }
    $url = wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
    return is_string( $url ) ? $url : '';
  }

  /**
   * The SKU of a new item: the normalized code when its check digit is valid;
   * the digits of an all-digit code that is not (a typed code is kept as the
   * person read it); a house code with letters exactly as typed; else a
   * generated code.
   */
  private static function sku_for( array $barcode ): string {
    if ( $barcode['valid'] ) {
      return $barcode['normalized'];
    }
    $raw = (string) $barcode['raw'];
    if ( '' !== $barcode['digits'] && ! preg_match( '/[A-Za-z]/', $raw ) ) {
      return $barcode['digits'];
    }
    $house = (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $raw );
    return '' !== $house ? $house : self::generated_sku();
  }

  /**
   * The SKU for an item with no barcode: prefix (option
   * bazaar_quick_add_sku_prefix, else the filter
   * bazaar_quick_add_default_sku_prefix, default 'QA-') and a per-site
   * counter, e.g. QA-00042. Skips numbers already used as SKUs.
   */
  private static function generated_sku(): string {
    $prefix = get_option( self::SKU_PREFIX_OPTION, '' );
    if ( ! is_string( $prefix ) || '' === trim( $prefix ) ) {
      $prefix = (string) apply_filters( 'bazaar_quick_add_default_sku_prefix', self::DEFAULT_SKU_PREFIX );
    }
    $prefix = strtoupper( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $prefix ) );
    if ( '' === $prefix ) {
      $prefix = self::DEFAULT_SKU_PREFIX;
    }
    for ( $i = 0; $i < 50; $i++ ) {
      $sku = $prefix . str_pad( (string) self::next_counter(), 5, '0', STR_PAD_LEFT );
      if ( ! wc_get_product_id_by_sku( $sku ) ) {
        return $sku;
      }
    }
    return $prefix . strtoupper( wp_generate_password( 8, false ) );
  }

  /** Increment the per-site counter in one UPDATE and read it back. */
  private static function next_counter(): int {
    global $wpdb;
    add_option( self::SKU_COUNTER_OPTION, '0', '', 'no' );
    $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s", self::SKU_COUNTER_OPTION ) );
    wp_cache_delete( self::SKU_COUNTER_OPTION, 'options' );
    wp_cache_delete( 'alloptions', 'options' );
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SKU_COUNTER_OPTION ) );
  }

  /** The URL when it is https on an allowlisted image host (filter bazaar_quick_add_image_hosts), else null. */
  private static function allowed_image_url( $url ): ?string {
    if ( ! is_string( $url ) || '' === trim( $url ) ) {
      return null;
    }
    $parts = wp_parse_url( trim( $url ) );
    if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
      || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
      return null;
    }
    $hosts = (array) apply_filters( 'bazaar_quick_add_image_hosts', self::IMAGE_HOSTS );
    if ( ! in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), $hosts, true ) ) {
      return null;
    }
    return esc_url_raw( trim( $url ), [ 'https' ] );
  }

  /**
   * The pictures a create may try, the one asked for first: it must be from
   * this user's last lookup of the code or on an Open*Facts host. No picture
   * asked for (the suggestion was turned down) means none.
   *
   * @return string[]
   */
  private static function images_to_try( $asked, array $barcode, int $user_id ): array {
    $url = Xophz_Compass_Bazaar_Barcode_Image::accept_url( $asked );
    if ( '' === $url ) {
      return [];
    }
    $found = Xophz_Compass_Bazaar_Barcode_Image::candidates( $user_id, $barcode['normalized'] );
    if ( ! in_array( $url, $found, true ) && null === self::allowed_image_url( $url ) ) {
      return [];
    }
    return array_values( array_unique( array_merge( [ $url ], $found ) ) );
  }

  /** Attach the first picture that works, within IMAGE_BUDGET seconds. Returns its URL, '' when none did. */
  private static function attach_first_image( int $product_id, array $urls, string $title ): string {
    $deadline = time() + self::IMAGE_BUDGET;
    foreach ( $urls as $url ) {
      if ( time() >= $deadline ) {
        return '';
      }
      if ( self::sideload_image( $product_id, $url, $title ) ) {
        return $url;
      }
    }
    return '';
  }

  /** Fetch the picture and make it the product image. False leaves the product without one. */
  private static function sideload_image( int $product_id, string $url, string $title ): bool {
    $attachment_id = Xophz_Compass_Bazaar_Barcode_Image::sideload( $product_id, $url, $title );
    if ( $attachment_id < 1 ) {
      return false;
    }
    $product = self::fresh( $product_id );
    $product->set_image_id( $attachment_id );
    $product->save();
    return true;
  }

  /**
   * The extra pictures sent with a new item, as the gallery will keep them:
   * picture data only (never a web address), each once, in the order taken,
   * at most GALLERY_MAX.
   *
   * @param mixed $raw extra_image_data from the request.
   * @return string[]
   */
  public static function extra_pictures( $raw ): array {
    if ( is_object( $raw ) ) {
      $raw = array_values( get_object_vars( $raw ) );
    }
    if ( ! is_array( $raw ) ) {
      return [];
    }
    $kept = [];
    foreach ( $raw as $picture ) {
      if ( count( $kept ) >= self::GALLERY_MAX ) {
        break;
      }
      if ( ! is_string( $picture ) ) {
        continue;
      }
      $picture = trim( $picture );
      if ( ! preg_match( '#^data:image/[\w.+-]+;base64,#i', $picture ) || in_array( $picture, $kept, true ) ) {
        continue;
      }
      $kept[] = $picture;
    }
    return $kept;
  }

  /**
   * Positive, unique product_cat term IDs chosen in Quick Add (at most 20).
   * Invalid or nonexistent IDs are silently dropped so a stale phone cache never blocks a save.
   *
   * @param mixed $raw category_ids from the request.
   * @return int[]
   */
  public static function parse_category_ids( $raw ): array {
    if ( is_string( $raw ) ) {
      $decoded = json_decode( $raw, true );
      $raw     = is_array( $decoded ) ? $decoded : [];
    } elseif ( is_object( $raw ) ) {
      $raw = array_values( get_object_vars( $raw ) );
    }
    if ( ! is_array( $raw ) ) {
      return [];
    }
    $ids = [];
    foreach ( $raw as $value ) {
      if ( count( $ids ) >= 20 ) {
        break;
      }
      if ( ! is_numeric( $value ) ) {
        continue;
      }
      $id = (int) $value;
      if ( $id <= 0 || in_array( $id, $ids, true ) ) {
        continue;
      }
      if ( function_exists( 'term_exists' ) && ! term_exists( $id, 'product_cat' ) ) {
        continue;
      }
      $ids[] = $id;
    }
    return $ids;
  }

  /** Save the extra pictures into the Media Library as the product gallery. A picture that will not save is left out. */
  private static function store_gallery( int $product_id, array $pictures, string $title ): void {
    $ids = [];
    foreach ( $pictures as $picture ) {
      $id = self::save_uploaded_attachment( $product_id, $picture, $title );
      if ( $id > 0 ) {
        $ids[] = $id;
      }
    }
    if ( empty( $ids ) ) {
      return;
    }
    $product = self::fresh( $product_id );
    $product->set_gallery_image_ids( $ids );
    $product->save();
  }

  /** Save a captured data-URI product photo into the Media Library and make it the main image. */
  private static function store_uploaded_image( int $product_id, string $data, string $title ): string {
    $attach_id = self::save_uploaded_attachment( $product_id, $data, $title );
    if ( $attach_id < 1 ) {
      return '';
    }
    $product = self::fresh( $product_id );
    $product->set_image_id( $attach_id );
    $product->save();
    return (string) ( wp_get_attachment_url( $attach_id ) ?: '' );
  }

  /** A captured data-URI photo saved into the Media Library under the product. @return int Attachment id, 0 when it could not be saved. */
  private static function save_uploaded_attachment( int $product_id, string $data, string $title ): int {
    $raw   = preg_replace( '#^data:image/[\w.+-]+;base64,#i', '', $data );
    $bytes = is_string( $raw ) ? base64_decode( $raw, true ) : false;
    if ( ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > 8 * 1024 * 1024 ) {
      return 0;
    }
    $extensions = [
      'image/jpeg' => 'jpg',
      'image/png'  => 'png',
      'image/webp' => 'webp',
      'image/gif'  => 'gif',
    ];
    $tmp = wp_tempnam( 'quick-add-photo' );
    if ( ! $tmp ) {
      return 0;
    }
    file_put_contents( $tmp, $bytes );
    $mime = wp_get_image_mime( $tmp );
    if ( ! $mime || ! isset( $extensions[ $mime ] ) ) {
      wp_delete_file( $tmp );
      return 0;
    }
    $upload_dir = wp_upload_dir();
    $slug       = sanitize_title( $title ?: 'product-photo' ) ?: 'product-photo';
    $filename   = wp_unique_filename( $upload_dir['path'], $slug . '-' . time() . '.' . $extensions[ $mime ] );
    $file_path  = $upload_dir['path'] . '/' . $filename;
    $moved      = @copy( $tmp, $file_path );
    wp_delete_file( $tmp );
    if ( ! $moved ) {
      return 0;
    }
    $attach_id = wp_insert_attachment( [
      'post_mime_type' => $mime,
      'post_title'     => '' !== $title ? $title : sanitize_file_name( $filename ),
      'post_content'   => '',
      'post_status'    => 'inherit',
    ], $file_path, $product_id );
    if ( ! $attach_id || is_wp_error( $attach_id ) ) {
      return 0;
    }
    require_once ABSPATH . 'wp-admin/includes/image.php';
    wp_update_attachment_metadata( $attach_id, wp_generate_attachment_metadata( $attach_id, $file_path ) );
    return (int) $attach_id;
  }

  /* ------------------------------------------------------------------ */
  /* AI Connectors Vision Identification                                  */
  /* ------------------------------------------------------------------ */

  /** Vision providers in the order they are asked. */
  const AI_PROVIDERS = [ 'google', 'openai', 'anthropic' ];

  /** Providers that have a key, best first. */
  public static function ai_configured_providers( array $keys ): array {
    return array_values( array_filter( self::AI_PROVIDERS, static fn( $id ) => '' !== (string) ( $keys[ $id ] ?? '' ) ) );
  }

  /** The provider after $current in $configured, or '' when it was the last. */
  public static function ai_next_provider( array $configured, string $current ): string {
    $at = array_search( $current, $configured, true );
    return false === $at ? '' : (string) ( $configured[ $at + 1 ] ?? '' );
  }

  /**
   * Identify a product title, short description, MSRP, and category from a photo.
   *
   * One provider per request, so the screen can say who is being asked and no
   * single request outlives the web server's patience. $only names the provider
   * to ask; '' means the first one with a key. The answer always carries the
   * provider asked and `next_provider` (who to ask if this one fails, or '').
   */
  private static function ai_identify_from_photo( string $mime, string $b64, string $barcode = '', string $only = '' ): array {
    $prompt     = self::build_ai_vision_prompt( $barcode );
    $keys       = [
      'google'    => self::connector_key( 'google' ),
      'openai'    => self::connector_key( 'openai' ),
      'anthropic' => self::connector_key( 'anthropic' ),
    ];
    $configured = self::ai_configured_providers( $keys );

    if ( [] === $configured ) {
      return self::failure(
        'ai_not_configured',
        'No AI Connector API key is configured. Add Gemini, OpenAI, or Anthropic under Settings > Connectors.'
      );
    }

    $provider = '' === $only ? $configured[0] : $only;
    if ( ! in_array( $provider, $configured, true ) ) {
      return self::failure( 'ai_unknown_provider', 'That AI is not set up. Try again or enter details manually.' );
    }
    $next    = self::ai_next_provider( $configured, $provider );
    $who     = [ 'provider' => $provider, 'next_provider' => $next ];
    $runners = [
      'google'    => fn() => self::call_gemini_vision( $keys['google'], $prompt, $mime, $b64 ),
      'openai'    => fn() => self::call_openai_vision( $keys['openai'], $prompt, $mime, $b64 ),
      'anthropic' => fn() => self::call_anthropic_vision( $keys['anthropic'], $prompt, $mime, $b64 ),
    ];

    $raw = $runners[ $provider ]();
    if ( is_wp_error( $raw ) ) {
      return self::failure( 'ai_failed', $raw->get_error_message() ) + $who;
    }
    $draft = self::parse_ai_product_json( $raw['text'] );
    if ( null === $draft ) {
      return self::failure( 'ai_unreadable', 'AI returned an unreadable product suggestion.' ) + $who;
    }
    $in_tokens  = (int) ( $raw['input_tokens'] ?? 0 );
    $out_tokens = (int) ( $raw['output_tokens'] ?? 0 );
    $model_used = (string) ( $raw['model'] ?? '' );
    return [
      'success'    => true,
      'provider'   => $provider,
      'draft'      => $draft,
      'usage'      => [
        'provider'      => $provider,
        'model'         => $model_used,
        'input_tokens'  => $in_tokens,
        'output_tokens' => $out_tokens,
        'cost_usd'      => self::ai_estimate_cost_usd( $model_used, $in_tokens, $out_tokens ),
      ],
      'price_hint' => null !== $draft['msrp'] ? [
        'low'    => self::price_out( (float) $draft['msrp'] ),
        'high'   => null,
        'source' => 'ai',
      ] : null,
    ] + $who;
  }

  private static function build_ai_vision_prompt( string $barcode = '' ): string {
    $barcode_note = '' !== $barcode ? " Scanned or typed barcode: {$barcode}." : '';
    return 'You are a retail store merchandising assistant identifying an item from a product photo for POS intake.'
      . $barcode_note
      . ' Inspect the item, brand, model, size/count, and any visible packaging/tags.'
      . ' Return ONLY valid JSON with keys:'
      . ' "title" (concise retail product title under 90 characters, include brand/variant when clear),'
      . ' "description" (1-2 factual sentences describing the item and key specs for an online catalog),'
      . ' "msrp" (estimated US retail MSRP in USD as a positive number like 19.99, or null if uncertain),'
      . ' "category" (short 1-2 word retail category like "Snacks", "Toys", "Electronics", or ""),'
      . ' "weight_lbs" (estimated shipping weight in US pounds including light packaging as a positive number like 0.5, minimum 0.25, or null if uncertain).';
  }

  private static function connector_key( string $connector_id ): string {
    if ( 'google' === $connector_id && class_exists( 'Xophz_Compass_HTTP' ) ) {
      $key = Xophz_Compass_HTTP::get_gemini_api_key();
      if ( is_string( $key ) && '' !== $key ) {
        return $key;
      }
    }
    if ( class_exists( 'Xophz_Compass_Connector_Key' ) ) {
      return Xophz_Compass_Connector_Key::get( $connector_id );
    }
    return '';
  }

  private static function connector_model( string $connector_id, string $fallback ): string {
    $model = '';
    if ( function_exists( 'wp_get_connectors' ) ) {
      $connectors = wp_get_connectors();
      $setting    = $connectors[ $connector_id ]['options']['model']['setting_name'] ?? '';
      if ( is_string( $setting ) && '' !== $setting ) {
        $model = (string) get_option( $setting, '' );
      }
    }
    $model = preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $model );
    if ( 'google' === $connector_id && ( '' === $model || false !== strpos( $model, 'gemini-2.0' ) || false !== strpos( $model, 'gemini-2.5' ) ) ) {
      return $fallback;
    }
    return '' !== $model ? $model : $fallback;
  }

  /** Approximate USD per 1M tokens [ input, output ] for vision models. */
  private static function ai_model_rates( string $model ): array {
    $m = strtolower( $model );
    if ( false !== strpos( $m, 'gemini' ) ) {
      return false !== strpos( $m, 'pro' ) ? [ 1.25, 10.0 ] : [ 0.15, 0.60 ];
    }
    if ( false !== strpos( $m, 'gpt-4o-mini' ) ) {
      return [ 0.15, 0.60 ];
    }
    if ( false !== strpos( $m, 'gpt-4.1-mini' ) ) {
      return [ 0.40, 1.60 ];
    }
    if ( false !== strpos( $m, 'gpt-4.1' ) ) {
      return [ 2.00, 8.00 ];
    }
    if ( false !== strpos( $m, 'gpt-4o' ) ) {
      return [ 2.50, 10.0 ];
    }
    if ( false !== strpos( $m, 'haiku' ) ) {
      return [ 0.80, 4.00 ];
    }
    if ( false !== strpos( $m, 'opus' ) ) {
      return [ 15.0, 75.0 ];
    }
    if ( false !== strpos( $m, 'claude' ) ) {
      return [ 3.00, 15.0 ];
    }
    return [ 0.15, 0.60 ];
  }

  private static function ai_estimate_cost_usd( string $model, int $input_tokens, int $output_tokens ): float {
    [ $in_rate, $out_rate ] = self::ai_model_rates( $model );
    $usd                    = ( ( $input_tokens * $in_rate ) + ( $output_tokens * $out_rate ) ) / 1000000;
    return round( max( 0.0, $usd ), 6 );
  }

  private static function ai_vision_info(): array {
    $providers = [
      'google'    => [ 'fallback' => 'gemini-3.6-flash', 'in' => 400, 'out' => 120 ],
      'openai'    => [ 'fallback' => 'gpt-4o-mini', 'in' => 900, 'out' => 120 ],
      'anthropic' => [ 'fallback' => 'claude-sonnet-4-20250514', 'in' => 1200, 'out' => 120 ],
    ];
    $configured = [];
    foreach ( array_keys( $providers ) as $id ) {
      if ( '' !== self::connector_key( $id ) ) {
        $configured[] = $id;
      }
    }
    foreach ( $providers as $id => $spec ) {
      if ( '' === self::connector_key( $id ) ) {
        continue;
      }
      $model = self::connector_model( $id, $spec['fallback'] );
      return [
        'configured'        => true,
        'providers'         => $configured,
        'provider'          => $id,
        'model'             => $model,
        'est_input_tokens'  => $spec['in'],
        'est_output_tokens' => $spec['out'],
        'est_cost_usd'      => self::ai_estimate_cost_usd( $model, $spec['in'], $spec['out'] ),
      ];
    }
    return [
      'configured'        => false,
      'providers'         => [],
      'provider'          => '',
      'model'             => '',
      'est_input_tokens'  => 0,
      'est_output_tokens' => 0,
      'est_cost_usd'      => 0.0,
    ];
  }

  private static function call_gemini_vision( string $api_key, string $prompt, string $mime, string $b64 ) {
    $primary = self::connector_model( 'google', 'gemini-3.6-flash' );
    $models  = array_values( array_unique( [ $primary, 'gemini-3.6-flash', 'gemini-3.5-flash' ] ) );
    $payload = [
      'contents'         => [
        [
          'parts' => [
            [ 'text' => $prompt ],
            [
              'inline_data' => [
                'mime_type' => $mime,
                'data'      => $b64,
              ],
            ],
          ],
        ],
      ],
      'generationConfig' => [
        'responseMimeType' => 'application/json',
        'temperature'      => 0.2,
      ],
    ];

    // Whole Gemini step gets one time budget, however many models and retries it takes.
    $deadline = microtime( true ) + self::AI_PROVIDER_BUDGET_SECONDS;
    $post     = static function ( string $model ) use ( $api_key, $payload, $deadline ): array {
      $left = $deadline - microtime( true );
      if ( $left < 2 ) {
        return [ 'transport_error' => 'Ran out of time waiting for Google.' ];
      }
      $response = wp_safe_remote_post( "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
        'headers' => [
          'Content-Type'   => 'application/json',
          'x-goog-api-key' => $api_key,
        ],
        'body'    => wp_json_encode( $payload ),
        'timeout' => min( self::AI_CALL_TIMEOUT_SECONDS, $left ),
      ] );
      if ( is_wp_error( $response ) ) {
        return [ 'transport_error' => $response->get_error_message() ];
      }
      return [
        'code' => (int) wp_remote_retrieve_response_code( $response ),
        'body' => (string) wp_remote_retrieve_body( $response ),
      ];
    };
    $pause = static function ( int $ms ): void {
      usleep( $ms * 1000 );
    };

    $result = self::gemini_with_retry( $models, $post, $pause );
    if ( isset( $result['error_code'] ) ) {
      return new WP_Error( $result['error_code'], $result['message'] );
    }
    return $result;
  }

  /** Pause before asking a busy model once more. */
  const GEMINI_RETRY_PAUSE_MS = 1200;

  /**
   * Ask each model in turn. A busy answer (429, 5xx or a network failure) gets
   * one more try after a short pause; a missing model (404) is skipped; a
   * rejected key stops at once. Failures come back in words staff can act on.
   *
   * @param string[] $models Model ids, best first.
   * @param callable $post   fn( string $model ): array{code:int,body:string}|array{transport_error:string}
   * @param callable $pause  fn( int $ms ): void
   * @return array{text:string,model:string,input_tokens:int,output_tokens:int}|array{error_code:string,message:string}
   */
  public static function gemini_with_retry( array $models, callable $post, callable $pause ): array {
    $last = [ 'error_code' => 'ai_failed', 'message' => 'Gemini did not answer.' ];

    foreach ( $models as $model ) {
      for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
        $answer   = $post( $model );
        $code     = (int) ( $answer['code'] ?? 0 );
        $is_busy  = isset( $answer['transport_error'] ) || 429 === $code || $code >= 500;
        $can_wait = $is_busy && 1 === $attempt;

        if ( $can_wait ) {
          $pause( self::GEMINI_RETRY_PAUSE_MS );
          continue;
        }
        if ( $is_busy ) {
          $detail = self::gemini_failure_detail( $answer );
          error_log( "bazaar_quick_ai gemini {$model}: {$detail}" );
          $last = self::gemini_busy_error( $code, $detail );
          break;
        }
        if ( 404 === $code ) {
          break;
        }
        if ( $code < 200 || $code >= 300 ) {
          return self::gemini_http_error( $code, (string) ( $answer['body'] ?? '' ) );
        }

        $decoded = json_decode( (string) ( $answer['body'] ?? '' ), true );
        $text    = is_array( $decoded ) ? (string) ( $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '' ) : '';
        if ( '' === $text ) {
          $last = [ 'error_code' => 'gemini_empty', 'message' => 'Gemini returned an empty response.' ];
          break;
        }
        $usage = is_array( $decoded['usageMetadata'] ?? null ) ? $decoded['usageMetadata'] : [];
        return [
          'text'          => $text,
          'model'         => $model,
          'input_tokens'  => (int) ( $usage['promptTokenCount'] ?? 0 ),
          'output_tokens' => (int) ( $usage['candidatesTokenCount'] ?? 0 ),
        ];
      }
    }
    return $last;
  }

  /** What actually went wrong, for staff and the log: the connection error, or the HTTP code with Google's own words. */
  public static function gemini_failure_detail( array $answer ): string {
    if ( isset( $answer['transport_error'] ) ) {
      return (string) $answer['transport_error'];
    }
    $code   = (int) ( $answer['code'] ?? 0 );
    $err    = json_decode( (string) ( $answer['body'] ?? '' ), true );
    $google = is_array( $err ) ? trim( (string) ( $err['error']['message'] ?? '' ) ) : '';
    $google = strlen( $google ) > 160 ? substr( $google, 0, 160 ) . '...' : $google;
    return "HTTP {$code}" . ( '' !== $google ? ": {$google}" : '' );
  }

  private static function gemini_busy_error( int $code, string $detail = '' ): array {
    $tail = '' !== $detail ? " ({$detail})" : '';
    if ( 0 === $code ) {
      return [
        'error_code' => 'gemini_unreachable',
        'message'    => "This server could not reach Google's AI{$tail}. Try again, or type the name.",
      ];
    }
    if ( 429 === $code ) {
      return [
        'error_code' => 'gemini_rate_limited',
        'message'    => "Google's AI is getting too many requests right now{$tail}. Try again in a minute, or type the name.",
      ];
    }
    return [
      'error_code' => 'gemini_busy',
      'message'    => "Google's AI is busy right now{$tail}. Try again in a minute, or type the name.",
    ];
  }

  /** Any other non-2xx: a rejected key gets a pointer to Connectors; else Google's own words. */
  private static function gemini_http_error( int $code, string $body ): array {
    $err      = json_decode( $body, true );
    $google   = is_array( $err ) ? (string) ( $err['error']['message'] ?? '' ) : '';
    $is_key   = 401 === $code || 403 === $code || false !== stripos( $google, 'API key' );
    if ( $is_key ) {
      return [
        'error_code' => 'gemini_bad_key',
        'message'    => 'Google rejected the Gemini API key. Update it under Settings > Connectors.',
      ];
    }
    return [
      'error_code' => 'gemini_http_error',
      'message'    => '' !== $google ? $google : "Gemini HTTP {$code}",
    ];
  }

  private static function call_openai_vision( string $api_key, string $prompt, string $mime, string $b64 ) {
    $model    = self::connector_model( 'openai', 'gpt-4o-mini' );
    $response = wp_safe_remote_post( 'https://api.openai.com/v1/chat/completions', [
      'headers' => [
        'Authorization' => 'Bearer ' . $api_key,
        'Content-Type'  => 'application/json',
      ],
      'body'    => wp_json_encode( [
        'model'           => $model,
        'temperature'     => 0.2,
        'response_format' => [ 'type' => 'json_object' ],
        'messages'        => [
          [
            'role'    => 'user',
            'content' => [
              [ 'type' => 'text', 'text' => $prompt ],
              [ 'type' => 'image_url', 'image_url' => [ 'url' => "data:{$mime};base64,{$b64}" ] ],
            ],
          ],
        ],
      ] ),
      'timeout' => self::AI_CALL_TIMEOUT_SECONDS,
    ] );
    if ( is_wp_error( $response ) ) {
      return $response;
    }
    $code    = (int) wp_remote_retrieve_response_code( $response );
    $body    = (string) wp_remote_retrieve_body( $response );
    $decoded = json_decode( $body, true );
    if ( $code < 200 || $code >= 300 ) {
      $msg = is_array( $decoded ) ? (string) ( $decoded['error']['message'] ?? "OpenAI HTTP {$code}" ) : "OpenAI HTTP {$code}";
      return new WP_Error( 'openai_http_error', $msg );
    }
    $text = is_array( $decoded ) ? (string) ( $decoded['choices'][0]['message']['content'] ?? '' ) : '';
    if ( '' === $text ) {
      return new WP_Error( 'openai_empty', 'OpenAI returned an empty response.' );
    }
    $usage = is_array( $decoded['usage'] ?? null ) ? $decoded['usage'] : [];
    return [
      'text'          => $text,
      'model'         => $model,
      'input_tokens'  => (int) ( $usage['prompt_tokens'] ?? 0 ),
      'output_tokens' => (int) ( $usage['completion_tokens'] ?? 0 ),
    ];
  }

  private static function call_anthropic_vision( string $api_key, string $prompt, string $mime, string $b64 ) {
    $model    = self::connector_model( 'anthropic', 'claude-sonnet-4-20250514' );
    $response = wp_safe_remote_post( 'https://api.anthropic.com/v1/messages', [
      'headers' => [
        'x-api-key'         => $api_key,
        'anthropic-version' => '2023-06-01',
        'content-type'      => 'application/json',
      ],
      'body'    => wp_json_encode( [
        'model'      => $model,
        'max_tokens' => 400,
        'messages'   => [
          [
            'role'    => 'user',
            'content' => [
              [
                'type'   => 'image',
                'source' => [
                  'type'       => 'base64',
                  'media_type' => $mime,
                  'data'       => $b64,
                ],
              ],
              [ 'type' => 'text', 'text' => $prompt ],
            ],
          ],
        ],
      ] ),
      'timeout' => self::AI_CALL_TIMEOUT_SECONDS,
    ] );
    if ( is_wp_error( $response ) ) {
      return $response;
    }
    $code    = (int) wp_remote_retrieve_response_code( $response );
    $body    = (string) wp_remote_retrieve_body( $response );
    $decoded = json_decode( $body, true );
    if ( $code < 200 || $code >= 300 ) {
      $msg = is_array( $decoded ) ? (string) ( $decoded['error']['message'] ?? "Anthropic HTTP {$code}" ) : "Anthropic HTTP {$code}";
      return new WP_Error( 'anthropic_http_error', $msg );
    }
    $text = is_array( $decoded ) ? (string) ( $decoded['content'][0]['text'] ?? '' ) : '';
    if ( '' === $text ) {
      return new WP_Error( 'anthropic_empty', 'Anthropic returned an empty response.' );
    }
    $usage = is_array( $decoded['usage'] ?? null ) ? $decoded['usage'] : [];
    return [
      'text'          => $text,
      'model'         => $model,
      'input_tokens'  => (int) ( $usage['input_tokens'] ?? 0 ),
      'output_tokens' => (int) ( $usage['output_tokens'] ?? 0 ),
    ];
  }

  private static function parse_ai_product_json( string $raw_text ): ?array {
    $cleaned = trim( $raw_text );
    $cleaned = (string) preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $cleaned );
    $decoded = json_decode( $cleaned, true );
    if ( ! is_array( $decoded ) && preg_match( '/\{[\s\S]*\}/', $cleaned, $json_match ) ) {
      $decoded = json_decode( $json_match[0], true );
    }
    if ( ! is_array( $decoded ) ) {
      return null;
    }
    $title = self::parse_title( $decoded['title'] ?? '' );
    if ( '' === $title ) {
      return null;
    }
    $description = isset( $decoded['description'] ) && is_scalar( $decoded['description'] )
      ? trim( sanitize_textarea_field( (string) $decoded['description'] ) )
      : '';
    if ( strlen( $description ) > 400 ) {
      $description = function_exists( 'mb_substr' ) ? mb_substr( $description, 0, 400 ) : substr( $description, 0, 400 );
    }
    $msrp_val = self::parse_price( $decoded['msrp'] ?? null );
    $msrp     = null !== $msrp_val ? (float) self::price_out( $msrp_val ) : null;
    $category = isset( $decoded['category'] ) && is_scalar( $decoded['category'] )
      ? trim( sanitize_text_field( (string) $decoded['category'] ) )
      : '';
    $ai_weight     = Xophz_Compass_Bazaar_Barcode_Weight::parse_user_weight( $decoded['weight_lbs'] ?? null );
    $weight_lbs    = '';
    $weight_source = '';
    if ( null !== $ai_weight ) {
      $weight_lbs    = Xophz_Compass_Bazaar_Barcode_Weight::shipping_weight_from_gross( (float) $ai_weight );
      $weight_source = '' !== $weight_lbs ? 'ai' : '';
    }
    if ( '' === $weight_lbs ) {
      $from_text     = Xophz_Compass_Bazaar_Barcode_Weight::from_text( $title, $description );
      $weight_lbs    = $from_text['weight_lbs'];
      $weight_source = $from_text['weight_source'];
    }
    return [
      'title'         => $title,
      'description'   => $description,
      'msrp'          => $msrp,
      'category'      => $category,
      'weight_lbs'    => $weight_lbs,
      'weight_source' => $weight_source,
      'source'        => 'ai',
    ];
  }

  /* ------------------------------------------------------------------ */
  /* Input                                                               */
  /* ------------------------------------------------------------------ */

  /** A price from 0.01 to 100000 with at most 2 decimals, else null. */
  public static function parse_price( $value ): ?float {
    if ( is_int( $value ) || is_float( $value ) ) {
      $value = (string) $value;
    }
    if ( ! is_string( $value ) ) {
      return null;
    }
    $value = trim( str_replace( [ '$', ',' ], '', $value ) );
    if ( ! preg_match( '/^\d{1,6}(\.\d{1,2})?$/', $value ) && ! preg_match( '/^\d{0,6}\.\d{1,2}$/', $value ) ) {
      return null;
    }
    $price = round( (float) $value, 2 );
    return ( $price >= self::PRICE_MIN && $price <= self::PRICE_MAX ) ? $price : null;
  }

  /** A whole number from $min to $max, else null. */
  public static function parse_quantity( $value, int $min, int $max ): ?float {
    if ( is_string( $value ) && preg_match( '/^\s*\d+\s*$/', $value ) ) {
      $value = (int) trim( $value );
    }
    if ( is_float( $value ) && floor( $value ) === $value ) {
      $value = (int) $value;
    }
    if ( ! is_int( $value ) || $value < $min || $value > $max ) {
      return null;
    }
    return (float) $value;
  }

  private static function parse_title( $value ): string {
    if ( ! is_scalar( $value ) ) {
      return '';
    }
    $title = trim( sanitize_text_field( (string) $value ) );
    return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, self::TITLE_MAX ) : substr( $title, 0, self::TITLE_MAX );
  }

  private static function confirmed( $args ): bool {
    $value = $args->price_confirmed ?? false;
    return true === $value || 'true' === $value || '1' === $value || 1 === $value;
  }

  private static function same_price( string $current, float $price ): bool {
    return is_numeric( $current ) && abs( (float) $current - $price ) < 0.005;
  }

  private static function price_out( float $price ): string {
    return number_format( $price, 2, '.', '' );
  }

  /** An int when whole, else the float. */
  private static function number_out( float $value ) {
    return abs( $value - round( $value ) ) < 0.00005 ? (int) round( $value ) : $value;
  }

  /* ------------------------------------------------------------------ */
  /* Guard, lock, output                                                 */
  /* ------------------------------------------------------------------ */

  /**
   * The action's Bazaar caps from policy() and the wp_rest nonce. Ends the
   * request on a refusal. No WooCommerce cap is asked for: LEGACY already
   * gives manage_woocommerce and edit_products these caps, and asking would
   * refuse the bazaar_stock_clerk role the policy allows.
   */
  private function authorize( string $action ): void {
    $bazaar_caps = self::policy()[ $action ] ?? [];
    if ( [] === $bazaar_caps ) {
      wp_send_json( self::failure( 'forbidden', 'You do not have permission to do this.' ), 403 );
    }
    Xophz_Compass_Security::enforce_spa_ajax( ...$bazaar_caps );
  }

  /** @throws Xophz_Compass_Bazaar_Core_Http_Error 403 forbidden */
  private static function require_cap( string $cap ): void {
    if ( ! Xophz_Compass_Bazaar_Security_Guard::can_any( $cap ) ) {
      throw new Xophz_Compass_Bazaar_Core_Http_Error( 'forbidden', 'You do not have permission to do this.', 403 );
    }
  }

  /** The key one save (user + client_uuid) is stored and locked under; also a pile row's claim_key. */
  public static function save_hash( int $user_id, string $uuid ): string {
    return md5( $user_id . '|' . $uuid );
  }

  /**
   * What is known about the save with this hash: running (its lock row is
   * still there, so it may still write stock) and the product it saved
   * (from its stored success; 0 when there is none).
   *
   * @return array{running:bool,product_id:int}
   */
  public static function save_state( string $hash ): array {
    global $wpdb;
    $lock    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_PREFIX . $hash ) );
    $stored  = get_transient( self::IDEM_PREFIX . $hash );
    $product = 0;
    if ( is_array( $stored ) && ! empty( $stored['success'] ) && in_array( $stored['action'] ?? '', [ 'created', 'stock_added' ], true ) ) {
      $product = (int) ( $stored['product']['product_id'] ?? 0 );
    }
    return [ 'running' => null !== $lock, 'product_id' => $product ];
  }

  /**
   * A stored answer read past this request's option cache. WordPress remembers
   * a transient miss for the rest of the request, so a plain get_transient
   * after the first miss would not see what a twin request stored since.
   *
   * @return mixed The stored value, false when there is none.
   */
  public static function stored_answer( string $key ) {
    wp_cache_delete( '_transient_' . $key, 'options' );
    wp_cache_delete( '_transient_timeout_' . $key, 'options' );
    wp_cache_delete( 'notoptions', 'options' );
    return get_transient( $key );
  }

  /**
   * A short-lived lock row in wp_options (INSERT IGNORE is atomic on the
   * unique option_name). A lock older than LOCK_STALE_AFTER seconds is
   * taken over (its request died).
   */
  public static function acquire_lock( string $name ): bool {
    global $wpdb;
    $insert = function () use ( $wpdb, $name ) {
      return (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
    };
    if ( $insert() > 0 ) {
      return true;
    }
    $since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
    if ( $since > 0 && time() - $since < self::LOCK_STALE_AFTER ) {
      return false;
    }
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $since ) );
    return $insert() > 0;
  }

  public static function release_lock( string $name ): void {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
    wp_cache_delete( $name, 'options' );
  }

  public static function failure( string $code, string $message ): array {
    return [ 'success' => false, 'code' => $code, 'message' => $message ];
  }

  /** Clean output buffers and send the JSON body (ends the request). */
  public static function respond( array $payload ): void {
    while ( ob_get_level() > 0 ) {
      @ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
    }
    Xophz_Compass::output_json( $payload );
  }
}
