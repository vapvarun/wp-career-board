<?php
/**
 * "Not changed" (304) answers for repeat reads by the mobile app.
 *
 * A route opts in with `'wcb_etag' => true` in its GET handler.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * ETag and If-None-Match for opted-in wcb/v1 reads.
 *
 * @since 1.8.7
 */
final class ConditionalGet {

	/**
	 * Add the tag, or answer 304 when the client already holds this body.
	 *
	 * Hooked on rest_request_after_callbacks after Time::iso_response_dates, so
	 * the tag covers the final body. That body holds the viewer's own state
	 * (saved, applied), so two members never share a tag for different views.
	 *
	 * @since 1.8.7
	 *
	 * @param mixed            $response Response.
	 * @param array<mixed>     $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function after_callbacks( $response, $handler, $request ) {
		if ( empty( $handler['wcb_etag'] ) || 'GET' !== $request->get_method() || ! $response instanceof \WP_REST_Response || 200 !== $response->get_status() ) {
			return $response;
		}

		$body = $response->get_data();
		// The app config's clock changes every second; it is not a change.
		unset( $body['time']['server_utc'] );
		$etag = '"' . md5( (string) wp_json_encode( $body ) ) . '"';

		// A proxy that compresses weakens the tag to W/"...".
		$known = trim( (string) preg_replace( '/^\s*W\//i', '', (string) $request->get_header( 'If-None-Match' ) ) );
		if ( $known === $etag ) {
			$response->set_status( 304 );
			$response->set_data( null );
		}
		$response->header( 'ETag', $etag );
		// The job routes set their own cache rule; it stays.
		if ( ! isset( $response->get_headers()['Cache-Control'] ) ) {
			$response->header( 'Cache-Control', 'private, no-cache' );
		}

		return $response;
	}
}
