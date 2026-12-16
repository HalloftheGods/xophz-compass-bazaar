<?php
/**
 * Stripe Checkout session request body builder for Bazaar.
 *
 * Encapsulates multi-item pricing, automatic Stripe Invoice creation,
 * promotion-code controls, and legal/proposal checkout disclosures.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/includes
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPINC' ) && ! defined( 'BAZAAR_TEST_HARNESS' ) ) {
	die;
}

class Xophz_Bazaar_Stripe_Session_Builder {

	const DEFAULT_TAX_CODE = 'txcd_10103000';

	/**
	 * Calculate total checkout dollar amount from custom line items or fallback price.
	 *
	 * @param array $data           Checkout payload.
	 * @param float $fallback_price Scalar fallback price.
	 * @return float
	 */
	public static function total_amount( array $data, float $fallback_price ): float {
		if ( empty( $data['line_items'] ) || ! is_array( $data['line_items'] ) ) {
			return $fallback_price;
		}

		$sum   = 0.0;
		$count = 0;

		foreach ( $data['line_items'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$amount = (float) ( $item['amount'] ?? 0 );
			$qty    = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			if ( $amount <= 0 ) {
				continue;
			}
			$sum += ( $amount * $qty );
			$count++;
		}

		return $count > 0 ? round( $sum, 2 ) : $fallback_price;
	}

	/**
	 * Assemble the form-encoded POST body for Stripe Checkout Sessions.
	 *
	 * @param array  $data         Checkout resolution payload.
	 * @param float  $price        Resolved total dollar price.
	 * @param string $product_name Default single-item product title.
	 * @param string $mode         'payment' or 'subscription'.
	 * @param string $success_url  Success redirect URL with session placeholder.
	 * @param string $cancel_url   Cancel redirect URL.
	 * @param bool   $is_diy       Whether plan omits legacy onboarding fee.
	 * @param array  $metadata     Normalized key-value metadata.
	 * @return array
	 */
	public static function build_body(
		array $data,
		float $price,
		string $product_name,
		string $mode,
		string $success_url,
		string $cancel_url,
		bool $is_diy,
		array $metadata
	): array {
		$body = array();
		$next = self::append_line_items( $body, $data, $price, $product_name );

		$body['mode']                  = $mode;
		$body['success_url']           = $success_url;
		$body['cancel_url']            = $cancel_url;
		$body['allow_promotion_codes'] = self::resolve_allow_promo_codes( $data ) ? 'true' : 'false';

		$customer_email = isset( $data['customer_email'] ) ? trim( (string) $data['customer_email'] ) : '';
		if ( '' !== $customer_email && false !== filter_var( $customer_email, FILTER_VALIDATE_EMAIL ) ) {
			$body['customer_email'] = sanitize_text_field( $customer_email );
		}

		$has_onboarding = false;
		$interval       = 'month';
		if ( 'subscription' === $mode ) {
			$interval       = ! empty( $data['interval'] ) ? self::clean_key( (string) $data['interval'] ) : 'month';
			$has_onboarding = self::append_subscription_fields( $body, $data, $product_name, $is_diy, $interval, $next );
		} elseif ( ! empty( $data['invoice_creation'] ) ) {
			self::append_invoice_creation( $body, $data, $metadata );
		}

		self::append_submit_messages( $body, $data, $price, $product_name, $mode, $interval, $has_onboarding );

		if ( function_exists( 'get_option' ) && ! empty( get_option( 'xophz_stripe_tos_url_configured', false ) ) ) {
			$body['consent_collection[terms_of_service]'] = 'required';
		}

		self::append_metadata( $body, 'metadata', $metadata );
		return $body;
	}

	private static function append_line_items( array &$body, array $data, float $price, string $product_name ): int {
		$has_default_tax = array_key_exists( 'tax_code', $data );
		$default_tax     = $has_default_tax ? sanitize_text_field( (string) $data['tax_code'] ) : self::DEFAULT_TAX_CODE;
		$idx             = 0;

		if ( ! empty( $data['line_items'] ) && is_array( $data['line_items'] ) ) {
			foreach ( $data['line_items'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$name        = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
				$unit_amount = (int) round( (float) ( $item['amount'] ?? 0 ) * 100 );
				if ( '' === $name || $unit_amount <= 0 ) {
					continue;
				}
				$tax = array_key_exists( 'tax_code', $item )
					? sanitize_text_field( (string) $item['tax_code'] )
					: $default_tax;
				self::set_line_item(
					$body,
					$idx,
					$name,
					$unit_amount,
					max( 1, (int) ( $item['quantity'] ?? 1 ) ),
					$tax,
					sanitize_text_field( (string) ( $item['description'] ?? '' ) )
				);
				$idx++;
			}
		}

		if ( 0 === $idx ) {
			self::set_line_item( $body, 0, $product_name, (int) round( $price * 100 ), 1, $default_tax, '' );
			$idx = 1;
		}

		return $idx;
	}

	private static function set_line_item(
		array &$body,
		int $idx,
		string $name,
		int $unit_amount,
		int $quantity,
		string $tax_code,
		string $description
	): void {
		$body[ "line_items[{$idx}][price_data][currency]" ]           = 'usd';
		$body[ "line_items[{$idx}][price_data][product_data][name]" ] = $name;
		if ( '' !== $description ) {
			$body[ "line_items[{$idx}][price_data][product_data][description]" ] = $description;
		}
		if ( '' !== $tax_code ) {
			$body[ "line_items[{$idx}][price_data][product_data][tax_code]" ] = $tax_code;
		}
		$body[ "line_items[{$idx}][price_data][unit_amount]" ] = $unit_amount;
		$body[ "line_items[{$idx}][quantity]" ]                = $quantity;
	}

	private static function resolve_allow_promo_codes( array $data ): bool {
		if ( ! array_key_exists( 'allow_promotion_codes', $data ) ) {
			return true;
		}
		return ! empty( $data['allow_promotion_codes'] ) && 'false' !== $data['allow_promotion_codes'];
	}

	private static function append_subscription_fields(
		array &$body,
		array $data,
		string $product_name,
		bool $is_diy,
		string $interval,
		int $next_idx
	): bool {
		$body['line_items[0][price_data][recurring][interval]'] = $interval;

		$trial_days = isset( $data['trial_days'] ) ? intval( $data['trial_days'] ) : 0;
		if ( $trial_days > 0 ) {
			$body['subscription_data[trial_period_days]'] = $trial_days;
		}

		$lower_name     = strtolower( $product_name );
		$is_white_glove = strpos( $lower_name, 'tesseract' ) !== false || strpos( $lower_name, 'white glove' ) !== false;
		$has_onboarding = ! $is_diy && $is_white_glove;

		if ( $has_onboarding ) {
			self::set_line_item(
				$body,
				$next_idx,
				'White Glove Setup & Onboarding Fee',
				74900,
				1,
				self::DEFAULT_TAX_CODE,
				''
			);
		}

		return $has_onboarding;
	}

	private static function append_invoice_creation( array &$body, array $data, array $metadata ): void {
		$body['invoice_creation[enabled]'] = 'true';

		if ( ! empty( $data['invoice_description'] ) ) {
			$body['invoice_creation[invoice_data][description]'] = sanitize_text_field( (string) $data['invoice_description'] );
		}
		if ( ! empty( $data['invoice_footer'] ) ) {
			$body['invoice_creation[invoice_data][footer]'] = sanitize_text_field( (string) $data['invoice_footer'] );
		}

		self::append_metadata( $body, 'invoice_creation[invoice_data][metadata]', $metadata );
	}

	private static function append_submit_messages(
		array &$body,
		array $data,
		float $price,
		string $product_name,
		string $mode,
		string $interval,
		bool $has_onboarding
	): void {
		if ( ! empty( $data['custom_submit_message'] ) ) {
			$body['custom_text[submit][message]'] = sanitize_text_field( (string) $data['custom_submit_message'] );
			return;
		}

		if ( 'subscription' === $mode ) {
			$plan_amount  = '$' . number_format( $price, 2 );
			$today_amount = $has_onboarding ? $plan_amount . ' plus the one-time $749.00 onboarding fee' : $plan_amount;
			$body['custom_text[submit][message]'] = sprintf(
				'You are charged %1$s today. Your plan then renews automatically at %2$s per %3$s until you cancel. Cancel any time by emailing x@mycompassconsulting.com with the subject "Cancel my plan", at least 1 day before your next billing date. By subscribing you agree to the Terms (%4$s) and Refund Policy (%5$s).',
				$today_amount,
				$plan_amount,
				$interval,
				self::site_url( '/terms/' ),
				self::site_url( '/refund-policy/' )
			);
			$body['custom_text[after_submit][message]'] = 'Cancel any time by emailing x@mycompassconsulting.com with the subject "Cancel my plan" at least 1 day before your next billing date.';
			return;
		}

		$is_consulting = 'consulting' === self::clean_key( (string) ( $data['product'] ?? '' ) )
			|| strpos( strtolower( $product_name ), 'consulting' ) !== false;
		if ( $is_consulting ) {
			$body['custom_text[submit][message]'] = 'One-time payment. After checkout, book your live session at https://calendar.app.google/Y732Ak5gxuCMVoHo8 or email x@mycompassconsulting.com. Subject to Terms (' . self::site_url( '/terms-of-service/' ) . ') and Refund Policy (' . self::site_url( '/refund-policy/' ) . ').';
		}
	}

	private static function append_metadata( array &$body, string $prefix, array $metadata ): void {
		foreach ( $metadata as $m_key => $m_val ) {
			$safe_key = preg_replace( '/[^a-zA-Z0-9_.-]/', '', (string) $m_key );
			if ( '' !== $safe_key ) {
				$body[ "{$prefix}[{$safe_key}]" ] = sanitize_text_field( (string) $m_val );
			}
		}
	}

	private static function clean_key( string $raw ): string {
		if ( function_exists( 'sanitize_key' ) ) {
			return sanitize_key( $raw );
		}
		return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $raw ) );
	}

	private static function site_url( string $path ): string {
		return function_exists( 'home_url' ) ? home_url( $path ) : 'https://example.com' . $path;
	}
}
