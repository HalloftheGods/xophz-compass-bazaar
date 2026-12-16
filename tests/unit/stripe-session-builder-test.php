<?php
require_once __DIR__ . '/../support/harness.php';

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $key ) );
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $default;
	}
}

require_once __DIR__ . '/../../includes/class-xophz-bazaar-stripe-session-builder.php';

check(
	'total_amount falls back when line_items missing',
	Xophz_Bazaar_Stripe_Session_Builder::total_amount( array(), 49.50 ),
	49.50
);

check(
	'total_amount sums amount * max(1, quantity) across valid line_items',
	Xophz_Bazaar_Stripe_Session_Builder::total_amount(
		array(
			'line_items' => array(
				array( 'name' => 'Setup', 'amount' => 1500, 'quantity' => 1 ),
				array( 'name' => 'Training Pack', 'amount' => 250, 'quantity' => 2 ),
				array( 'name' => 'Ignored Zero', 'amount' => 0, 'quantity' => 5 ),
			),
		),
		99.00
	),
	2000.00
);

$default_body = Xophz_Bazaar_Stripe_Session_Builder::build_body(
	array( 'product' => 'basic-plan' ),
	199.00,
	'Basic Plan',
	'payment',
	'https://example.test/ok',
	'https://example.test/cancel',
	true,
	array( 'tier' => 'basic' )
);

check( 'default single line item name', $default_body['line_items[0][price_data][product_data][name]'], 'Basic Plan' );
check( 'default single line item unit_amount', $default_body['line_items[0][price_data][unit_amount]'], 19900 );
check( 'default single line item tax_code', $default_body['line_items[0][price_data][product_data][tax_code]'], 'txcd_10103000' );
check( 'default allow_promotion_codes', $default_body['allow_promotion_codes'], 'true' );
check( 'default no invoice_creation', array_key_exists( 'invoice_creation[enabled]', $default_body ), false );
check( 'default metadata mapped', $default_body['metadata[tier]'], 'basic' );

$sub_body = Xophz_Bazaar_Stripe_Session_Builder::build_body(
	array(
		'interval'         => 'month',
		'trial_days'       => 14,
		'invoice_creation' => true,
	),
	299.00,
	'Tesseract White Glove',
	'subscription',
	'https://example.test/ok',
	'https://example.test/cancel',
	false,
	array( 'plan' => 'wg' )
);

check( 'subscription interval', $sub_body['line_items[0][price_data][recurring][interval]'], 'month' );
check( 'subscription trial days', $sub_body['subscription_data[trial_period_days]'], 14 );
check( 'subscription onboarding line item name', $sub_body['line_items[1][price_data][product_data][name]'], 'White Glove Setup & Onboarding Fee' );
check( 'subscription onboarding unit_amount', $sub_body['line_items[1][price_data][unit_amount]'], 74900 );
check( 'subscription skips invoice_creation', array_key_exists( 'invoice_creation[enabled]', $sub_body ), false );
check( 'subscription disclosure includes terms URL', strpos( $sub_body['custom_text[submit][message]'], 'https://example.test/terms/' ) !== false, true );

$proposal_body = Xophz_Bazaar_Stripe_Session_Builder::build_body(
	array(
		'line_items'            => array(
			array(
				'name'        => 'Option C: Complete Launch + Marketing',
				'description' => 'Travel, 4-5 days on site in Pocatello, up to 500 catalog items.',
				'amount'      => 2500.00,
				'quantity'    => 1,
			),
		),
		'tax_code'              => '',
		'allow_promotion_codes' => false,
		'invoice_creation'      => true,
		'invoice_description'   => 'Westwood Discount Online Store Launch Proposal (Option C)',
		'invoice_footer'        => 'Includes 30 days of post-launch remote support.',
		'customer_email'        => 'theron@example.com',
		'custom_submit_message' => 'Locked family proposal rate. Automatic Stripe invoice emailed upon confirmation.',
	),
	2500.00,
	'Option C',
	'payment',
	'https://proposals.worldwidewebwork.com/westwood-discount-7m4p/?payment=success',
	'https://proposals.worldwidewebwork.com/westwood-discount-7m4p/?payment=cancelled',
	true,
	array(
		'proposal_slug' => 'westwood-discount-7m4p',
		'tier'          => 'westwood-option-c',
	)
);

check( 'proposal line item name', $proposal_body['line_items[0][price_data][product_data][name]'], 'Option C: Complete Launch + Marketing' );
check( 'proposal line item description', $proposal_body['line_items[0][price_data][product_data][description]'], 'Travel, 4-5 days on site in Pocatello, up to 500 catalog items.' );
check( 'proposal line item omits tax_code when empty string', array_key_exists( 'line_items[0][price_data][product_data][tax_code]', $proposal_body ), false );
check( 'proposal unit_amount cents', $proposal_body['line_items[0][price_data][unit_amount]'], 250000 );
check( 'proposal disables promo codes', $proposal_body['allow_promotion_codes'], 'false' );
check( 'proposal enables invoice creation', $proposal_body['invoice_creation[enabled]'], 'true' );
check( 'proposal invoice description', $proposal_body['invoice_creation[invoice_data][description]'], 'Westwood Discount Online Store Launch Proposal (Option C)' );
check( 'proposal invoice footer', $proposal_body['invoice_creation[invoice_data][footer]'], 'Includes 30 days of post-launch remote support.' );
check( 'proposal invoice metadata slug', $proposal_body['invoice_creation[invoice_data][metadata][proposal_slug]'], 'westwood-discount-7m4p' );
check( 'proposal customer email passed', $proposal_body['customer_email'], 'theron@example.com' );
check( 'proposal custom submit message', $proposal_body['custom_text[submit][message]'], 'Locked family proposal rate. Automatic Stripe invoice emailed upon confirmation.' );

$invalid_email_body = Xophz_Bazaar_Stripe_Session_Builder::build_body(
	array( 'customer_email' => 'not-an-email' ),
	1000.00,
	'Option A',
	'payment',
	'https://example.test/ok',
	'https://example.test/cancel',
	true,
	array()
);
check( 'invalid customer_email omitted', array_key_exists( 'customer_email', $invalid_email_body ), false );

bazaar_test_standalone( __FILE__ );
