<?php
/**
 * /buy/...: Stripe test mode is for administrators and local installs only (#8148).
 * Anyone else asking for it is refused, never sent to a live checkout by surprise.
 */
require_once __DIR__ . '/../support/harness.php';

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
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return in_array( $capability, $GLOBALS['bzt_caps'] ?? array(), true );
	}
}
// Stripe and connector stubs, and the checkout classes, come from the billing terms test.
require_once __DIR__ . '/checkout-billing-terms-test.php';

$bzt_prev_environment        = $GLOBALS['test_environment'];
$GLOBALS['test_environment'] = 'production';

/** Outcome of a request: the error code, or the env Stripe metadata records ('live' when unmarked). */
$mode = static function ( array $query, array $caps = array() ): string {
	$GLOBALS['bzt_caps']        = $caps;
	$GLOBALS['bzt_stripe_body'] = array();
	$result                     = Xophz_Bazaar_Checkout_Service::process_buy_request( array( 'card-vault', 'team-annual' ), $query, 'POST' );
	if ( is_wp_error( $result ) ) {
		return $result->code . ( array() === $GLOBALS['bzt_stripe_body'] ? '' : ' after calling Stripe' );
	}
	return $GLOBALS['bzt_stripe_body']['metadata']['env'] ?? 'live';
};
$admin = array( 'manage_options' );

foreach ( array( 'test', 'test_mode', 'sandbox' ) as $flag ) {
	check( "test mode: a visitor sending $flag is refused", $mode( array( $flag => '1' ) ), 'test_mode_forbidden' );
	check( "test mode: an administrator sending $flag gets the sandbox", $mode( array( $flag => '1' ), $admin ), 'sandbox' );
}
check( 'test mode: a signed-in customer is refused', $mode( array( 'test' => '1' ), array( 'read' ) ), 'test_mode_forbidden' );
check( 'test mode: an administrator without the flag buys for real', $mode( array(), $admin ), 'production' );
check( 'test mode: a visitor returning to localhost pays for real', $mode( array( 'return_url' => 'http://localhost:3000/' ) ), 'production' );
check( 'test mode: an administrator returning to localhost gets the sandbox', $mode( array( 'return_url' => 'http://localhost:3000/' ), $admin ), 'sandbox' );
check( 'test mode: localhost elsewhere in the URL means nothing', $mode( array( 'return_url' => 'https://x.test/?a=localhost' ), $admin ), 'production' );

$GLOBALS['test_environment'] = 'local';
check( 'test mode: a local install allows it without signing in', $mode( array( 'test' => '1' ) ), 'sandbox' );
$GLOBALS['test_environment'] = 'production';

foreach ( array( 'http://mycompass' => 'sandbox', 'http://localhost:8080' => 'sandbox', 'http://shop.localhost' => 'sandbox', 'https://localhost.example.com' => 'test_mode_forbidden' ) as $home => $expected ) {
	$GLOBALS['bzt_home'] = $home;
	check( "test mode: a signed-out request on $home", $mode( array( 'test' => '1' ) ), $expected );
}
unset( $GLOBALS['bzt_home'] );

// The Host header is the visitor's to send, so it never selects the test key.
$GLOBALS['bzt_connector_keys'] = array( 'stripe_secret_key' => 'sk_live_unit', 'stripe_test_secret_key' => 'sk_test_unit' );
$_SERVER['HTTP_HOST']          = 'localhost';
check( 'stripe key: a forged Host header does not select the test key', Xophz_Bazaar_Stripe_Key::resolve( false ), 'sk_live_unit' );
unset( $_SERVER['HTTP_HOST'] );
check( 'stripe key: test mode uses the test key', Xophz_Bazaar_Stripe_Key::resolve( true ), 'sk_test_unit' );

$GLOBALS['bzt_connector_keys'] = array( 'stripe_secret_key' => 'sk_live_unit' );
check( 'stripe key: test mode never falls back to a live key', Xophz_Bazaar_Stripe_Key::resolve( true ), '' );
$GLOBALS['bzt_connector_keys'] = array( 'stripe_secret_key' => 'sk_test_only' );
check( 'stripe key: a test key saved in the main slot still serves test mode', Xophz_Bazaar_Stripe_Key::resolve( true ), 'sk_test_only' );
unset( $GLOBALS['bzt_connector_keys'] );

$GLOBALS['test_environment'] = $bzt_prev_environment;
$GLOBALS['bzt_caps']         = array();

bazaar_test_standalone( __FILE__ );
