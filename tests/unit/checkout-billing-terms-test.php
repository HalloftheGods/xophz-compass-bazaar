<?php
/**
 * /buy/...: the billing interval and the free trial come from the server catalog or the
 * resolving plugin, never from the visitor's query string (#8137).
 *
 * Runs the real checkout service and captures the body it would send to Stripe.
 */
require_once __DIR__ . '/../support/harness.php';

// The included classes exit when WordPress is not loaded.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $key ) );
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return ( $GLOBALS['bzt_home'] ?? 'https://example.test' ) . $path;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['test_options'] ?? array() ) ? $GLOBALS['test_options'][ $name ] : $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value ) {
		return true;
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return preg_match( '#^https?://#i', $url ) ? $url : '';
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'wp_is_connector_registered' ) ) {
	function wp_is_connector_registered( $id ) {
		return true;
	}
	/** Reads $GLOBALS['bzt_connector_keys'][ $id ] through an environment variable; a test key by default. */
	function wp_get_connector( $id ) {
		$keys = $GLOBALS['bzt_connector_keys'] ?? array( $id => 'sk_test_unit' );
		putenv( 'BAZAAR_UNIT_STRIPE_KEY=' . ( $keys[ $id ] ?? '' ) );
		return array( 'authentication' => array( 'env_var_name' => 'BAZAAR_UNIT_STRIPE_KEY' ) );
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args ) {
		parse_str( $args['body'], $GLOBALS['bzt_stripe_body'] );
		return array();
	}
	function wp_remote_retrieve_response_code( $response ) {
		return 200;
	}
	function wp_remote_retrieve_body( $response ) {
		return '{"id":"cs_unit","url":"https://checkout.stripe.com/unit"}';
	}
}

$includes = dirname( __DIR__, 2 ) . '/includes';
require_once $includes . '/class-xophz-bazaar-stripe-key.php';
require_once $includes . '/class-xophz-bazaar-stripe-session-builder.php';
require_once $includes . '/class-xophz-bazaar-callback-renderer.php';
require_once $includes . '/class-xophz-bazaar-checkout-service.php';

/** The billing terms Stripe would receive: [ mode, interval, trial days ]. */
$terms = static function ( string $path, array $query ): array {
	$GLOBALS['bzt_stripe_body'] = array();
	Xophz_Bazaar_Checkout_Service::process_buy_request( explode( '/', $path ), $query, 'POST' );
	$body = $GLOBALS['bzt_stripe_body'];
	return array(
		$body['mode'] ?? null,
		$body['line_items'][0]['price_data']['recurring']['interval'] ?? null,
		$body['subscription_data']['trial_period_days'] ?? null,
	);
};

check( 'buy: a visitor cannot bill a monthly price once a year', $terms( 'bronze', array( 'plan' => 'diy', 'interval' => 'year' ) ), array( 'subscription', 'month', null ) );
check( 'buy: a visitor cannot add a free trial', $terms( 'bronze', array( 'plan' => 'diy', 'trial_days' => '700' ) ), array( 'subscription', 'month', null ) );
check( 'buy: session metadata carries the server trial', $GLOBALS['bzt_stripe_body']['metadata']['trial_days'] ?? null, '0' );

// Advertised Card Vault trials (apps/my-card-vault useCardVaultCheckout.ts): 3 days single, 7 days team.
check( 'buy: single dealer trial without a parameter', $terms( 'card-vault/single-annual', array() ), array( 'subscription', 'year', '3' ) );
check( 'buy: team trial without a parameter', $terms( 'card-vault/team-annual', array() ), array( 'subscription', 'year', '7' ) );
check( 'buy: a longer trial request keeps the catalog trial', $terms( 'card-vault/single-annual', array( 'trial_days' => '700' ) ), array( 'subscription', 'year', '3' ) );
check( 'buy: lifetime has no interval or trial', $terms( 'card-vault/single-lifetime', array( 'interval' => 'year', 'trial_days' => '700' ) ), array( 'payment', null, null ) );
check( 'buy: the monthly node has no trial to extend', $terms( 'card-vault/node-monthly', array( 'interval' => 'year', 'trial_days' => '700' ) ), array( 'subscription', 'month', null ) );

// A plugin that resolves the request itself owns the terms too.
$plugin_plan = array( 'handled' => true, 'product_name' => 'Unit Plan', 'price' => 10, 'mode' => 'subscription', 'interval' => 'month', 'is_diy' => true );
$GLOBALS['test_filters']['xophz_resolve_buy_request'] = $plugin_plan;
check( 'buy: a visitor cannot add a trial to a plugin plan', $terms( 'unit/plan', array( 'interval' => 'year', 'trial_days' => '700' ) ), array( 'subscription', 'month', null ) );
$GLOBALS['test_filters']['xophz_resolve_buy_request'] = $plugin_plan + array( 'trial_days' => 7 );
check( 'buy: a plugin plan keeps its own trial', $terms( 'unit/plan', array( 'trial_days' => '700' ) ), array( 'subscription', 'month', '7' ) );

// A plugin that refuses its own plan is final: no fallback to another catalog item (#8149).
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
	}
}
$refusal = new WP_Error( 'plan_not_sold', 'Unit refusal', array( 'status' => 404 ) );
$GLOBALS['test_filters']['xophz_resolve_buy_request'] = $refusal;
check( 'buy: a plan its plugin refuses is not sold from the catalog', $terms( 'card-vault/node-lifetime', array() ), array( null, null, null ) );
check( 'buy: the refusal reaches the buyer', Xophz_Bazaar_Checkout_Service::process_buy_request( array( 'card-vault' ), array(), 'POST' ), $refusal );
unset( $GLOBALS['test_filters']['xophz_resolve_buy_request'] );

bazaar_test_standalone( __FILE__ );
