<?php
/**
 * Stripe secret key resolution for Bazaar checkout, through the WordPress Connectors API.
 *
 * The key is never read from an option, constant or environment variable by a name this
 * plugin chooses. It comes from the `stripe_secret_key` connector (live) or its
 * `stripe_test_secret_key` sibling (sandbox), both managed at Settings > Connectors.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/includes
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPINC' ) ) {
	die;
}

class Xophz_Bazaar_Stripe_Key {

	/**
	 * Credential VALUE of a connector registered with the WordPress core Connectors API.
	 *
	 * Core exposes no public getter, so this follows core's precedence (environment variable,
	 * PHP constant, then the option) using the names from the connector's own `authentication`
	 * definition. Server-side use only; '' when the connector is unregistered or unset.
	 *
	 * @param string $connector_id Connector id, e.g. 'stripe_secret_key'.
	 * @return string
	 */
	private static function get_connector_key( string $connector_id ): string {
		if ( ! function_exists( 'wp_get_connector' ) || ! wp_is_connector_registered( $connector_id ) ) {
			return '';
		}

		$auth       = (array) ( wp_get_connector( $connector_id )['authentication'] ?? array() );
		$candidates = array(
			! empty( $auth['env_var_name'] ) ? getenv( (string) $auth['env_var_name'] ) : '',
			! empty( $auth['constant_name'] ) && defined( (string) $auth['constant_name'] ) ? constant( (string) $auth['constant_name'] ) : '',
			! empty( $auth['setting_name'] ) ? get_option( (string) $auth['setting_name'], '' ) : '',
		);

		foreach ( $candidates as $candidate ) {
			$value = is_scalar( $candidate ) ? trim( (string) $candidate ) : '';
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Whether this site is a local development install.
	 *
	 * Reads the site's own configuration, never the Host header, which the visitor controls.
	 *
	 * @return bool
	 */
	private static function is_local(): bool {
		if ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		// A name without a dot (http://mycompass) only resolves on a private network.
		return self::is_loopback_host( $host ) || 1 === preg_match( '/^[a-z0-9-]+$|\.(localhost|local)$/', $host );
	}

	/**
	 * Whether a host name is this machine.
	 *
	 * @param string $host Host without scheme or port.
	 * @return bool
	 */
	public static function is_loopback_host( string $host ): bool {
		return in_array( strtolower( $host ), array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * Whether the current user may run a checkout in Stripe test mode.
	 *
	 * @return bool
	 */
	public static function may_use_test_mode(): bool {
		return self::is_local() || current_user_can( 'manage_options' );
	}

	/**
	 * Retrieve the active Stripe secret key.
	 *
	 * Live checkouts use the `stripe_secret_key` connector. Sandbox checkouts (forced, or on a
	 * local host) use `stripe_test_secret_key` so a test request can never charge the live
	 * account: with no test key saved, a forced sandbox checkout gets '' rather than the live key.
	 * With no live key configured the test key is used.
	 *
	 * @param bool $force_test Whether to force selection of the Stripe Test Key.
	 * @return string
	 */
	public static function resolve( bool $force_test = false ): string {
		$test_key = self::get_connector_key( 'stripe_test_secret_key' );

		if ( ( $force_test || self::is_local() ) && '' !== $test_key ) {
			return $test_key;
		}

		$live_key = self::get_connector_key( 'stripe_secret_key' );

		if ( $force_test && 1 !== preg_match( '/^(sk|rk)_test_/', $live_key ) ) {
			return '';
		}

		return '' !== $live_key ? $live_key : $test_key;
	}
}
