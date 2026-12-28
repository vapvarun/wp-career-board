<?php
/**
 * The app's web build can send the headers the app sends and read the ones Career Board adds.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-rest-cors-headers.php
 *
 * Pins: the preflight allows Idempotency-Key (the kit outbox sends it on every write) and If-None-Match
 * (ConditionalGet), and exposes ETag and the older X-WCB paging pair. Without them a site without BuddyNext
 * refused every outbox write from the web app at the preflight.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};

$core    = array( 'Authorization', 'X-WP-Nonce', 'Content-Disposition', 'Content-MD5', 'Content-Type' );
$allowed = array_map( 'strtolower', (array) apply_filters( 'rest_allowed_cors_headers', $core, new WP_REST_Request( 'POST', '/wcb/v1/jobs' ) ) );
$ok( in_array( 'idempotency-key', $allowed, true ), 'the preflight allows Idempotency-Key' );
$ok( in_array( 'if-none-match', $allowed, true ), 'the preflight allows If-None-Match' );
$ok( in_array( 'authorization', $allowed, true ), "core's list is kept" );

$exposed = array_map( 'strtolower', (array) apply_filters( 'rest_exposed_cors_headers', array( 'X-WP-Total', 'X-WP-TotalPages', 'Link' ), new WP_REST_Request( 'GET', '/wcb/v1/jobs' ) ) );
$ok( in_array( 'etag', $exposed, true ), 'ETag is exposed' );
$ok( in_array( 'x-wcb-total', $exposed, true ) && in_array( 'x-wcb-totalpages', $exposed, true ), 'the X-WCB paging pair is exposed' );

$twice = (array) apply_filters( 'rest_allowed_cors_headers', array_merge( $core, array( 'idempotency-key' ) ), new WP_REST_Request( 'GET', '/' ) );
$ok( 1 === count( array_filter( $twice, static fn( $h ) => 'idempotency-key' === strtolower( (string) $h ) ) ), 'a name already listed is not doubled' );

WP_CLI::log( '  Total: ' . ( $pass + $fail ) . "  Pass: {$pass}  Fail: {$fail}" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'REST cross-origin header tests passed.' );
