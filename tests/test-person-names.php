<?php
/**
 * A person's name with "&" or "<" is text everywhere it is sent as data, and escaped
 * wherever it is printed. WordPress stores a member's "&" as "&amp;".
 *
 * Usage: wp eval-file tests/test-person-names.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

use WCB\Modules\Candidates\CandidatesModule;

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
$s    = strtolower( wp_generate_password( 8, false, false ) );
$user = static function ( string $role ) use ( $s ): int {
	return (int) wp_insert_user( array( 'user_login' => "nm-{$role}-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "nm-{$role}-{$s}@example.test", 'role' => $role ) );
};
$boss = $user( 'wcb_employer' );
$cand = $user( 'wcb_candidate' );
$job  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "Names {$s}", 'post_content' => 'Text', 'post_author' => $boss ) );
$cv   = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "Names {$s}", 'post_author' => $cand ) );
$name = "Smith & Sons {$s}";

wp_set_current_user( $cand );
kses_init_filters();
foreach ( array( 1, 2 ) as $round ) {
	$saved = $call( 'POST', '/wcb/v1/account', array( 'display_name' => $name ) );
	clean_user_cache( $cand );
	$ok( $name === ( $saved['display_name'] ?? '' ), "saving answers with the name as typed, save {$round}" );
}
wp_set_current_user( 0 ); // The next request loads the member again.
wp_set_current_user( $cand );
$ok( str_contains( get_userdata( $cand )->display_name, '&amp;' ), 'control: WordPress stores it encoded' );
$ok( in_array( $name, $call( 'GET', '/wcb/v1/account' ), true ), 'the account' );
$ok( $name === ( $call( 'GET', "/wcb/v1/candidates/{$cand}" )['display_name'] ?? '' ), 'the own profile' );
$sent = $call( 'POST', "/wcb/v1/jobs/{$job}/apply", array( 'cover_letter' => 'Hi', 'resume_id' => $cv ) );
$app  = (int) ( $sent['id'] ?? $sent['application_id'] ?? 0 );
$page = do_blocks( '<!-- wp:wp-career-board/candidate-dashboard /-->' );
$ok( ! str_contains( $page, 'Smith &amp;amp; Sons' ), 'the dashboard prints it once escaped' );

wp_set_current_user( $boss );
$ok( $name === ( $call( 'GET', "/wcb/v1/applications/{$app}" )['applicant_name'] ?? '' ), 'the employer reads it on the application' );
$ok( $name === CandidatesModule::public_name( $cand ), 'the public name' );

// Markup in a stored name is text: nothing prints it as a tag.
global $wpdb;
$wpdb->update( $wpdb->users, array( 'display_name' => '&lt;b&gt;x&lt;/b&gt;' ), array( 'ID' => $cand ) );
clean_user_cache( $cand );
$ok( '<b>x</b>' === CandidatesModule::public_name( $cand ), 'a typed tag is data in the answer' );
$card = ( new \WCB\Modules\Applications\Widgets\ApplicantCard() )->render( array( 'application_id' => $app ) );
$ok( str_contains( $card, '&lt;b&gt;x' ) && ! str_contains( $card, '<b>x</b>' ), 'and is escaped where it is printed' );

foreach ( array( $app, $cv, $job ) as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $boss );
wp_delete_user( $cand );
WP_CLI::log( "  Total: {$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'Person name tests passed.' );
