<?php
/**
 * A job names the company page it can open (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-company-id.php
 *
 * Runs in a transaction that is rolled back, with email off.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

add_filter( 'pre_wp_mail', '__return_false' );
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_do   = static function ( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/wcb/v1' . $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$wcb_user = static fn( string $role ): int => (int) wp_insert_user(
	array(
		'user_login' => 'qa_t_' . strtolower( wp_generate_password( 10, false ) ),
		'user_pass'  => wp_generate_password(),
		'role'       => $role,
	)
);
$wcb_post = static fn( string $type, string $status, int $author, array $meta = array() ): int => (int) wp_insert_post(
	array(
		'post_type'   => $type,
		'post_status' => $status,
		'post_title'  => "Probe {$type} {$status}",
		'post_author' => $author,
		'meta_input'  => $meta,
	)
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( static fn() => $wpdb->query( 'ROLLBACK' ) );

$wcb_emp  = $wcb_user( 'wcb_employer' );
$wcb_read = static function ( int $company ) use ( $wcb_do, $wcb_post, $wcb_emp ): array {
	$job = $wcb_post( 'wcb_job', 'publish', $wcb_emp, array( '_wcb_company_id' => $company, '_wcb_company_name' => 'Probe Co' ) );
	return (array) $wcb_do( 'GET', "/jobs/{$job}" )->get_data();
};
wp_set_current_user( 0 );
$wcb_live = $wcb_post( 'wcb_company', 'publish', $wcb_emp );
$wcb_id   = $wcb_read( $wcb_live )['company_id'] ?? null;
$wcb_chk( $wcb_live === $wcb_id, 'a live company: its id' );
$wcb_chk( 200 === $wcb_do( 'GET', '/employers/' . (int) $wcb_id )->get_status(), 'the id opens GET /employers/{id}' );
$wcb_chk( 0 === ( $wcb_read( $wcb_post( 'wcb_company', 'draft', $wcb_emp ) )['company_id'] ?? null ), 'a draft company: 0' );
$wcb_chk( 0 === ( $wcb_read( $wcb_post( 'wcb_company', 'trash', $wcb_emp ) )['company_id'] ?? null ), 'a company in the trash: 0' );
$wcb_chk( 0 === ( $wcb_read( 0 )['company_id'] ?? null ), 'a job with no company: 0, even as a guest' );

$wpdb->query( 'ROLLBACK' );
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'A job sends a company id only when its page opens.' );
