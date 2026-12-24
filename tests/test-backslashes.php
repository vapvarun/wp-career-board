<?php
/**
 * A typed backslash (C:\temp, DOMAIN\user) comes back as typed, after two saves too:
 * account, bio, company, job, cover letter, answers, note, reports, rejection.
 *
 * Usage: wp eval-file tests/test-backslashes.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$call = static function ( string $method, string $route, array $params = array() ): array {
	$request = new WP_REST_Request( $method, $route );
	'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
	return (array) rest_do_request( $request )->get_data();
};

$s     = strtolower( wp_generate_password( 8, false, false ) );
$typed = "C:\\temp\\new {$s} \\\\srv\\R&D 'x'";
$user  = static function ( string $role ) use ( $s ): int {
	$id = wp_insert_user( array( 'user_login' => "bs-{$role}-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "bs-{$role}-{$s}@example.test", 'role' => $role ) );
	return is_wp_error( $id ) ? WP_CLI::error( $id->get_error_message() ) : $id;
};
$boss  = $user( 'wcb_employer' );
$cand  = $user( 'wcb_candidate' );
$admin = $user( 'administrator' );
$posts = array();
$terms = array();

$groups = array( array( 'id' => 'g', 'label' => 'G', 'fields' => array( array( 'key' => 'bs_text', 'label' => 'Text', 'type' => 'textarea' ) ) ) );
add_filter( 'wcb_application_form_fields_groups', static fn() => $groups );

// Company: created, then its own values saved back.
wp_set_current_user( $boss );
$made    = $call( 'POST', '/wcb/v1/employers', array( 'name' => $typed, 'description' => "<p>{$typed}</p>", 'tagline' => $typed, 'hq' => $typed ) );
$firm    = (int) ( $made['id'] ?? 0 );
$posts[] = $firm;
$call( 'PUT', "/wcb/v1/employers/{$firm}", array( 'name' => $typed, 'description' => "<p>{$typed}</p>", 'tagline' => $typed, 'industry' => $typed ) );
clean_post_cache( $firm );
$ok( $firm > 0 && $typed === html_entity_decode( (string) get_post_field( 'post_title', $firm, 'raw' ), ENT_QUOTES ), 'company name' );
$ok( str_contains( (string) get_post_field( 'post_content', $firm, 'raw' ), 'C:\\temp\\new' ), 'company description' );
$ok( $typed === \WCB\Core\Text::title( (string) get_post_meta( $firm, '_wcb_tagline', true ) ), 'company tagline' );
$ok( $typed === get_post_meta( $firm, '_wcb_hq_location', true ), 'company headquarters' );
foreach ( wp_get_object_terms( $firm, 'wcb_location' ) as $term ) {
	$terms[] = $term->term_id;
	$ok( str_contains( $term->name, 'C:\\temp\\new' ), 'headquarters in the locations list' );
}

// Job, saved twice.
$job     = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "Backslash {$s}", 'post_content' => 'Text', 'post_author' => $boss, 'meta_input' => array( '_wcb_company_id' => $firm ) ) );
$posts[] = $job;
wp_set_current_user( $admin );
foreach ( array( 1, 2 ) as $round ) {
	$call( 'PUT', "/wcb/v1/jobs/{$job}", array( 'title' => $typed, 'description' => "<p>{$typed}</p>", 'location_custom' => $typed, 'company_id' => $firm ) );
	clean_post_cache( $job );
	$ok( $typed === html_entity_decode( (string) get_post_field( 'post_title', $job, 'raw' ), ENT_QUOTES ), "job title, save {$round}" );
	$ok( str_contains( (string) get_post_field( 'post_content', $job, 'raw' ), 'C:\\temp\\new' ), "job description, save {$round}" );
}
$ok( $typed === get_post_meta( $job, '_wcb_location_custom', true ), 'job location' );
$ok( str_contains( (string) get_post_meta( $job, '_wcb_company_name', true ), 'C:\\temp\\new' ), 'company name on the job' );
$terms = array_merge( $terms, wp_get_object_terms( $job, 'wcb_location', array( 'fields' => 'ids' ) ) );

// Account name, bio and profile, saved twice.
wp_set_current_user( $cand );
foreach ( array( 1, 2 ) as $round ) {
	$call( 'POST', '/wcb/v1/account', array( 'display_name' => 'ACME\\user' ) );
	$call( 'PUT', "/wcb/v1/candidates/{$cand}", array( 'bio' => $typed, 'resume_data' => array( 'location' => $typed ) ) );
	clean_user_cache( $cand );
	$me = $call( 'GET', "/wcb/v1/candidates/{$cand}" );
	$ok( 'ACME\\user' === get_userdata( $cand )->display_name, "account name, save {$round}" );
	$ok( $typed === ( $me['bio'] ?? '' ), "bio, save {$round}" );
	$ok( $typed === ( $me['resume_data']['location'] ?? '' ), "profile location, save {$round}" );
}

// Application, note, status note and rejection.
$cv      = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "Backslash {$s}", 'post_author' => $cand ) );
$posts[] = $cv;
$sent    = $call( 'POST', "/wcb/v1/jobs/{$job}/apply", array( 'cover_letter' => $typed, 'resume_id' => $cv, 'custom_fields' => array( 'bs_text' => $typed ) ) );
$app     = (int) ( $sent['id'] ?? $sent['application_id'] ?? 0 );
$posts[] = $app;
wp_set_current_user( $boss );
$view = $call( 'GET', "/wcb/v1/applications/{$app}" );
$ok( $typed === ( $view['cover_letter'] ?? '' ), 'cover letter' );
$ok( $typed === ( array_column( $view['custom_fields'] ?? array(), 'value', 'key' )['bs_text'] ?? '' ), 'application answer' );
$ok( str_contains( (string) get_post_meta( $app, '_wcb_job_title_snapshot', true ), 'C:\\temp\\new' ), 'job title kept with the application' );
$call( 'POST', "/wcb/v1/applications/{$app}/notes", array( 'text' => $typed ) );
$ok( $typed === ( $call( 'GET', "/wcb/v1/applications/{$app}/notes" )[0]['text'] ?? '' ), 'hiring note' );
foreach ( array( 'reviewing', 'shortlisted' ) as $status ) {
	\WCB\Modules\Applications\ApplicationLifecycle::transition( $app, $status, 'employer_update', $boss, \WCB\Core\Text::lines_to_save( $typed ), false );
}
$ok( array( $typed, $typed ) === array_values( array_filter( array_column( \WCB\Modules\Applications\ApplicationLifecycle::log( $app ), 'note' ) ) ), 'status notes, also after the next one' );
wp_set_current_user( $admin );
$call( 'POST', "/wcb/v1/jobs/{$job}/reject", array( 'reason' => $typed ) );
$ok( $typed === \WCB\Core\Text::title( (string) get_post_meta( $job, '_wcb_rejection_reason', true ) ), 'rejection reason' );

foreach ( array_filter( $posts ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( array_unique( $terms ) as $id ) {
	wp_delete_term( (int) $id, 'wcb_location' );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array( $boss, $cand, $admin ) as $id ) {
	wp_delete_user( $id );
}
WP_CLI::log( "  Total: {$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'Backslash tests passed.' );
