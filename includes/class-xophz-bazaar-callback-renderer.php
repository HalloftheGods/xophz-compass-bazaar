<?php
/**
 * Bazaar Stripe Callback Renderer & Trusted Return URL Resolver.
 *
 * Renders the HTTP 200 Stripe Checkout success/cancel landing page when
 * Event Horizon is not active on the current multisite blog, returning
 * buyers to their originating site or page instead of hardcoding YouMeOS.
 *
 * @package Xophz_Compass_Bazaar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Bazaar_Callback_Renderer {

	/**
	 * Validate a return_to or HTTP_REFERER URL against the trusted multisite host allowlist.
	 */
	public static function resolve_trusted_return_url( string $candidate ): string {
		$trimmed = trim( $candidate );
		if ( '' === $trimmed ) {
			return '';
		}

		$parts = wp_parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		if ( strpos( $path, '/callback/stripe' ) === 0 ) {
			return '';
		}

		$host          = strtolower( $parts['host'] );
		$home_host     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$trusted_hosts = array_filter( array_unique( array(
			$home_host,
			'blackboxwhiteglove.com',
			'www.blackboxwhiteglove.com',
			'mycompassconsulting.com',
			'www.mycompassconsulting.com',
			'hallofthegods.com',
			'www.hallofthegods.com',
			'worldwidewebwork.com',
			'www.worldwidewebwork.com',
			'cardvault.worldwidewebwork.com',
			'proposals.worldwidewebwork.com',
			'mycompass.tempurl.host',
		) ) );

		if ( ! in_array( $host, $trusted_hosts, true ) ) {
			return '';
		}

		return esc_url_raw( $trimmed );
	}

	/**
	 * Resolve a human-readable brand label for the originating site URL.
	 */
	public static function resolve_site_label( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( strpos( $path, '/os' ) === 0 ) {
			return 'YouMeOS';
		}

		$host_map = array(
			'blackboxwhiteglove.com'        => 'BlackBOX WhiteGLOVE',
			'www.blackboxwhiteglove.com'    => 'BlackBOX WhiteGLOVE',
			'mycompassconsulting.com'       => 'My Compass Consulting',
			'www.mycompassconsulting.com'   => 'My Compass Consulting',
			'hallofthegods.com'             => 'Hall of the Gods',
			'www.hallofthegods.com'         => 'Hall of the Gods',
			'cardvault.worldwidewebwork.com' => 'CardVault',
			'proposals.worldwidewebwork.com' => 'Worldwide Webwork Proposals',
			'worldwidewebwork.com'          => 'Worldwide Webwork',
			'www.worldwidewebwork.com'      => 'Worldwide Webwork',
		);

		if ( isset( $host_map[ $host ] ) ) {
			return $host_map[ $host ];
		}

		$blog_name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '' !== $blog_name ? $blog_name : 'Home';
	}

	/**
	 * Sanitize a Stripe redirect URL while preserving the {CHECKOUT_SESSION_ID} template token.
	 */
	public static function preserve_session_placeholder( string $url ): string {
		$placeholder = '__XOPHZ_STRIPE_SESSION_ID__';
		$prepared    = str_replace( '{CHECKOUT_SESSION_ID}', $placeholder, $url );
		$sanitized   = esc_url_raw( $prepared );
		return str_replace( $placeholder, '{CHECKOUT_SESSION_ID}', $sanitized );
	}

	/**
	 * Render the Stripe Checkout success/cancel HTML page with HTTP 200.
	 */
	public static function render( string $default_status = '' ): void {
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		$raw_status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : $default_status;
		if ( '' === $raw_status ) {
			$uri        = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			$raw_status = strpos( $uri, 'cancel' ) !== false ? 'cancel' : 'success';
		}
		$status     = 'cancel' === strtolower( $raw_status ) || 'cancelled' === strtolower( $raw_status ) ? 'cancel' : 'success';
		$tier_id    = isset( $_GET['tier'] ) ? sanitize_text_field( wp_unslash( $_GET['tier'] ) ) : 'checkout';
		$session_id = isset( $_GET['session_id'] ) ? sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) : '';

		$raw_return = isset( $_GET['return_to'] )
			? sanitize_text_field( wp_unslash( $_GET['return_to'] ) )
			: ( isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
		$safe_return  = self::resolve_trusted_return_url( $raw_return );
		$fallback_url = '' !== $safe_return ? $safe_return : esc_url_raw( home_url( '/' ) );
		$site_label   = self::resolve_site_label( $fallback_url );
		$page_title   = ( 'success' === $status ? 'Checkout Successful' : 'Checkout Cancelled' ) . ' | ' . $site_label;
		?>
		<!DOCTYPE html>
		<html lang="en">
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php echo esc_html( $page_title ); ?></title>
			<style>
				* { box-sizing: border-box; margin: 0; padding: 0; }
				body {
					min-height: 100vh;
					display: flex;
					align-items: center;
					justify-content: center;
					padding: 24px;
					background: radial-gradient(circle at top, #0f172a 0%, #020617 70%);
					color: #e2e8f0;
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
				}
				.card {
					width: 100%;
					max-width: 480px;
					padding: 36px 32px;
					border-radius: 16px;
					background: rgba(15, 23, 42, 0.85);
					border: 1px solid rgba(98, 201, 255, 0.22);
					box-shadow: 0 24px 64px rgba(0, 0, 0, 0.55);
					text-align: center;
				}
				.badge {
					display: inline-block;
					padding: 6px 14px;
					border-radius: 999px;
					font-size: 12px;
					font-weight: 700;
					letter-spacing: 0.08em;
					text-transform: uppercase;
					margin-bottom: 18px;
				}
				.badge-success { background: rgba(16, 185, 129, 0.16); color: #34d399; border: 1px solid rgba(52, 211, 153, 0.35); }
				.badge-cancel { background: rgba(239, 68, 68, 0.16); color: #f87171; border: 1px solid rgba(248, 113, 113, 0.35); }
				h1 { font-size: 26px; font-weight: 700; color: #f8fafc; margin-bottom: 12px; }
				p { font-size: 15px; line-height: 1.6; color: #94a3b8; margin-bottom: 24px; }
				.btn-return {
					display: inline-block;
					padding: 12px 24px;
					border-radius: 10px;
					border: 1px solid rgba(98, 201, 255, 0.45);
					background: rgba(98, 201, 255, 0.14);
					color: #62c9ff;
					font-size: 14px;
					font-weight: 600;
					cursor: pointer;
					text-decoration: none;
				}
				.btn-return:hover { background: rgba(98, 201, 255, 0.24); }
			</style>
		</head>
		<body>
			<main class="card">
				<?php if ( 'success' === $status ) : ?>
					<div class="badge badge-success">&#10003; Transaction Confirmed</div>
					<h1>Payment Confirmed</h1>
					<p>Thank you. Your order has been confirmed. You can return to <?php echo esc_html( $site_label ); ?> anytime.</p>
				<?php else : ?>
					<div class="badge badge-cancel">&#10007; Checkout Cancelled</div>
					<h1>Checkout Cancelled</h1>
					<p>No charge was made. You can return to <?php echo esc_html( $site_label ); ?> anytime.</p>
				<?php endif; ?>
				<button type="button" class="btn-return" id="return-btn" onclick="closeOrReturn();">Return to <?php echo esc_html( $site_label ); ?></button>
			</main>
			<script>
				const status = '<?php echo esc_js( $status ); ?>';
				const tierId = '<?php echo esc_js( $tier_id ); ?>';
				const sessionId = '<?php echo esc_js( $session_id ); ?>';
				const fallbackUrl = '<?php echo esc_url( $fallback_url ); ?>';

				if (window.opener) {
					window.opener.postMessage(
						status === 'success'
							? { type: 'STRIPE_CHECKOUT_SUCCESS', tier_id: tierId, session_id: sessionId }
							: { type: 'STRIPE_CHECKOUT_CANCEL', tier_id: tierId },
						'*'
					);
				}

				function closeOrReturn() {
					if (window.opener) {
						window.close();
					} else {
						window.location.href = fallbackUrl;
					}
				}
			</script>
		</body>
		</html>
		<?php
	}
}
