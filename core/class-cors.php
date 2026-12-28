<?php
/**
 * Cross-origin headers for WP Career Board's REST routes.
 *
 * @package WP_Career_Board
 */

declare( strict_types=1 );

namespace WCB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A browser client on another origin (the app's web build, a headless site) may only send the request headers
 * the preflight allows and read the response headers the site exposes. WordPress core lists neither of
 * Career Board's own, so without this a site without BuddyNext refused every write sent with an Idempotency-Key.
 */
final class Cors {

	/** Request headers the app sends: the outbox retry key, and the ETag sent back on a re-read (ConditionalGet). */
	public const ALLOWED = array( 'Idempotency-Key', 'If-None-Match' );

	/** Response headers a client must read: the ETag and the older paging pair. */
	public const EXPOSED = array( 'ETag', 'X-WCB-Total', 'X-WCB-TotalPages' );

	/**
	 * Hook both lists.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_allowed_cors_headers', array( self::class, 'allow_request_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( self::class, 'expose_response_headers' ) );
	}

	/**
	 * Add Career Board's request headers to the preflight's Access-Control-Allow-Headers.
	 *
	 * @param mixed $headers Allowed request headers.
	 * @return array<int, string>
	 */
	public static function allow_request_headers( $headers ): array {
		return self::add( $headers, self::ALLOWED );
	}

	/**
	 * Add Career Board's response headers to Access-Control-Expose-Headers.
	 *
	 * @param mixed $headers Exposed response headers.
	 * @return array<int, string>
	 */
	public static function expose_response_headers( $headers ): array {
		return self::add( $headers, self::EXPOSED );
	}

	/**
	 * Append names not already present (case-insensitive), so another plugin's copy of a name is not doubled.
	 *
	 * @param mixed              $headers Current list.
	 * @param array<int, string> $names   Names to add.
	 * @return array<int, string>
	 */
	private static function add( $headers, array $names ): array {
		$headers = is_array( $headers ) ? $headers : array();
		$have    = array_map( 'strtolower', $headers );
		foreach ( $names as $name ) {
			if ( ! in_array( strtolower( $name ), $have, true ) ) {
				$headers[] = $name;
				$have[]    = strtolower( $name );
			}
		}
		return $headers;
	}
}
