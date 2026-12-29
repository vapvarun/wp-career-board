<?php
/**
 * GET /jobs/{id} sends the description as the job page shows it (1.8.7, card 10629874884).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-description.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'd' . strtolower( wp_generate_password( 6, false, false ) );
$emp  = (int) wp_insert_user( array( 'user_login' => $tag, 'user_email' => "{$tag}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'wcb_employer' ) );
$get  = static fn( string $route, array $params = array() ): array => ( static function () use ( $route, $params ): array {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $params );
	return (array) rest_do_request( $request )->get_data();
} )();
$cases = array(
	'line breaks and dash lines'  => array( "One\ntwo\n\n- weld\n- cut", "<p>One<br>\ntwo</p>\n<ul>\n<li>weld</li>\n<li>cut</li>\n</ul>\n" ),
	'HTML'                        => array( '<h2>Role</h2><p>Hi <strong>you</strong></p>', "<h2>Role</h2>\n<p>Hi <strong>you</strong></p>\n" ),
	'block editor text'           => array( "<!-- wp:paragraph -->\n<p>Block</p>\n<!-- /wp:paragraph -->", "<p>Block</p>\n" ),
	'a script, a click handler'   => array( '<p onclick="x()">x</p><script src="https://example.test/x.js"></script>', "<p>x</p>\n<p></p>\n" ),
	'no description'              => array( '', '' ),
	'tags without text'           => array( '<p></p>', '' ),
	'an employer\'s shortcode'    => array( 'Before [wcb_job_single] after', "<p>Before &#91;wcb_job_single] after</p>\n" ),
);
foreach ( $cases as $label => list( $text, $want ) ) {
	$id  = (int) wp_insert_post( wp_slash( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_author' => $emp, 'post_content' => $text ) ) );
	$one = $get( "/wcb/v1/jobs/{$id}" );
	$got = $one['description_html'] ?? null;
	if ( str_contains( $label, 'click handler' ) ) {
		$ok( is_string( $got ) && ! preg_match( '/script|onclick/', $got ) && str_contains( $got, '<p>x</p>' ), "{$label}: removed" );
	} else {
		$ok( $want === $got, "{$label}: " . wp_json_encode( $got ) );
	}
	$ok( get_post( $id )->post_content === ( $one['description'] ?? null ), "{$label}: description is still the stored text" );
	$page = do_blocks( '<!-- wp:wp-career-board/job-single {"jobId":' . $id . '} /-->' );
	$ok( '' === (string) $got || str_contains( $page, (string) $got ), "{$label}: the job page prints the same HTML" );
	if ( 'HTML' === $label ) {
		$rows = $get( '/wcb/v1/jobs', array( 'search' => $tag ) )['jobs'] ?? array();
		$ok( 1 === count( $rows ) && ! array_key_exists( 'description_html', $rows[0] ), 'the list does not carry it' );
	}
	wp_delete_post( $id, true );
}
$id  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_author' => 1, 'post_content' => 'Mine [wcb_job_single] end' ) );
$got = $get( "/wcb/v1/jobs/{$id}" )['description_html'] ?? '';
$ok( str_contains( $got, 'Mine' ) && str_contains( $got, 'end' ), 'an administrator\'s nested job shortcode does not run for ever' );
wp_delete_post( $id, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $emp );

WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'The app and the job page show the same description.' );
