<?php
/**
 * A candidate's single application carries what their list row does, and says if it can be withdrawn (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-application-candidate-view.php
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
$undo = require __DIR__ . '/rollback.php';
register_shutdown_function( static fn() => $wpdb->query( 'ROLLBACK' ) );

require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'wcb_application_form_fields_groups', '__return_empty_array', PHP_INT_MAX );
$wcb_setting = static function ( bool $on ): void {
	update_option( 'wcb_settings', array_merge( (array) get_option( 'wcb_settings', array() ), array( 'allow_withdraw' => $on, 'apply_resume_required' => false ) ) );
};
$wcb_setting( true );

$wcb_emp    = $wcb_user( 'wcb_employer' );
$wcb_cand   = $wcb_user( 'wcb_candidate' );
$wcb_job    = $wcb_post( 'wcb_job', 'publish', $wcb_emp, array( '_wcb_company_name' => 'Probe Co' ) );
$wcb_resume = $wcb_post( 'wcb_resume', 'publish', $wcb_cand );
$wcb_answer = array( 'cover_letter' => 'Hello', 'resume_id' => $wcb_resume );

wp_set_current_user( $wcb_cand );
$wcb_res = $wcb_do( 'POST', "/jobs/{$wcb_job}/apply", $wcb_answer );
$wcb_app = (int) ( $wcb_res->get_data()['id'] ?? 0 );
$wcb_chk( $wcb_app > 0, 'the candidate applies (' . $wcb_res->get_status() . ' ' . wp_json_encode( $wcb_res->get_data()['code'] ?? '' ) . ')' );

$wcb_one  = static fn( int $id = 0 ): array => (array) $wcb_do( 'GET', '/applications/' . ( $id ? $id : $wcb_app ) )->get_data();
$wcb_row  = static fn(): array => (array) ( array_column( (array) $wcb_do( 'GET', "/candidates/{$wcb_cand}/applications" )->get_data()['applications'], null, 'id' )[ $wcb_app ] ?? array() );
$wcb_view = $wcb_one();
$wcb_list = $wcb_row();
foreach ( array( 'jobTitle', 'jobPermalink', 'company', 'jobRemoved', 'company_logo', 'canWithdraw', 'timeline', 'created_at', 'job_title', 'can_withdraw' ) as $wcb_key ) {
	$wcb_chk( array_key_exists( $wcb_key, $wcb_view ) && $wcb_view[ $wcb_key ] === $wcb_list[ $wcb_key ], "single and list agree on {$wcb_key}" );
}
$wcb_chk( true === ( $wcb_view['can_withdraw'] ?? null ) && '' !== ( $wcb_view['withdraw_confirm']['message'] ?? '' ), 'can be withdrawn, with the words to ask' );
$wcb_chk( 'Hello' === ( $wcb_view['cover_letter'] ?? '' ), 'the candidate still sees their own cover letter' );

$wcb_chk( $wcb_app === ( $wcb_do( 'GET', "/jobs/{$wcb_job}" )->get_data()['application_id'] ?? null ), 'the job names the application, so its page can open it' );

$wcb_setting( false );
$wcb_chk( false === ( $wcb_one()['can_withdraw'] ?? null ) && false === ( $wcb_row()['can_withdraw'] ?? null ), 'Allow Withdraw off: neither offers it' );
$wcb_chk( 403 === $wcb_do( 'DELETE', "/applications/{$wcb_app}" )->get_status(), 'Allow Withdraw off: the route refuses, as the answer said' );
$wcb_setting( true );

foreach ( array( 'employer' => $wcb_emp, 'admin' => $wcb_user( 'administrator' ) ) as $wcb_who => $wcb_id ) {
	wp_set_current_user( $wcb_id );
	$wcb_other = $wcb_one();
	$wcb_chk( ! empty( $wcb_other['id'] ) && ! array_intersect_key( $wcb_other, array_flip( array( 'withdraw_confirm', 'can_withdraw', 'canWithdraw', 'timeline' ) ) ), "the {$wcb_who} view gains nothing" );
}

// Withdraw, then apply again: what the confirm text promises.
wp_set_current_user( $wcb_cand );
$wcb_chk( true === ( $wcb_do( 'DELETE', "/applications/{$wcb_app}" )->get_data()['withdrawn'] ?? null ), 'the candidate withdraws' );
$wcb_view = $wcb_one();
$wcb_chk( 'withdrawn' === ( $wcb_view['status'] ?? '' ) && false === ( $wcb_view['can_withdraw'] ?? null ) && null === $wcb_view['withdraw_confirm'], 'withdrawn: no longer offered' );
$wcb_res   = $wcb_do( 'POST', "/jobs/{$wcb_job}/apply", $wcb_answer );
$wcb_again = (int) ( $wcb_res->get_data()['id'] ?? 0 );
$wcb_chk( $wcb_again > 0 && $wcb_again !== $wcb_app, 'applying again to the open job is accepted (' . $wcb_res->get_status() . ')' );
$wcb_chk( 409 === $wcb_do( 'POST', "/jobs/{$wcb_job}/apply", $wcb_answer )->get_status(), 'a third try, with one running, is refused' );

// The job is gone: nothing to open.
$wcb_gone = $wcb_post( 'wcb_application', 'publish', $wcb_cand, array( '_wcb_job_id' => 999999999, '_wcb_candidate_id' => $wcb_cand, '_wcb_status' => 'submitted', '_wcb_job_title_snapshot' => 'Old job' ) );
$wcb_view = $wcb_one( $wcb_gone );
$wcb_chk( 0 === ( $wcb_view['job_id'] ?? null ) && 0 === ( $wcb_view['jobId'] ?? null ) && 'Old job' === ( $wcb_view['job_title'] ?? '' ) && true === ( $wcb_view['job_removed'] ?? null ), 'a deleted job: job_id 0 and the title kept' );

$undo();
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'The single application matches the list row; withdraw then apply again works.' );
