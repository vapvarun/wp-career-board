<?php
/**
 * A job past its closing date is not approved (1.8.7, cards 10630640449 and 10630849535).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-late-approval.php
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
$tag  = 'la' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => $tag . $n, 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => wp_generate_password(), 'role' => $role ) );
$get  = static function ( int $as, string $route, string $method = 'GET' ): WP_REST_Response {
	wp_set_current_user( $as );
	return rest_do_request( new WP_REST_Request( $method, $route ) );
};
require_once ABSPATH . 'wp-admin/includes/user.php';

$emp   = $user( 'e', 'wcb_employer' );
$board = (int) wp_insert_post( array( 'post_type' => 'wcb_board', 'post_status' => 'publish', 'post_title' => $tag ) );
$made  = array( $board );
$job   = static function ( string $title, string $date ) use ( &$made, $emp, $board, $tag ): int {
	$made[] = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'pending', 'post_title' => "{$tag} {$title}", 'post_author' => $emp, 'meta_input' => array( '_wcb_board_id' => $board, '_wcb_deadline' => $date ) ) );
	return (int) end( $made );
};
$past  = gmdate( 'Y-m-d H:i:s', time() - 60 );
$dates = array(
	'late'  => array( $past, false ),
	'today' => array( \WCB\Core\Time::end_of_day_utc( \WCB\Core\Time::date_input( gmdate( 'Y-m-d H:i:s' ) ) ), true ),
	'next'  => array( gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ), true ),
	'none'  => array( '', true ),
);
foreach ( $dates as $name => list( $date, $good ) ) {
	$id = $job( $name, $date );
	$r  = $get( 1, "/wcb/v1/jobs/{$id}/approve", 'POST' );
	$ok( ( $good ? 200 : 409 ) === $r->get_status() && ( $good ? 'publish' : 'pending' ) === get_post_status( $id ), "button, {$name}: {$r->get_status()}, " . get_post_status( $id ) );
	if ( $good ) {
		$ok( true === $get( 0, "/wcb/v1/jobs/{$id}" )->get_data()['accepting_applications'], "button, {$name}: open to visitors" );
	} else {
		update_post_meta( $id, '_wcb_deadline', $dates['next'][0] );
		$ok( 200 === $get( 1, "/wcb/v1/jobs/{$id}/approve", 'POST' )->get_status(), 'the same job with a new date is approved' );
	}
}

// My Jobs tells the employer what a waiting job needs (card 10630849535).
$note = static function ( int $id ) use ( $get, $emp ): string {
	return (string) ( array_column( (array) ( $get( $emp, '/wcb/v1/employers/me/jobs' )->get_data()['jobs'] ?? array() ), 'statusNote', 'id' )[ $id ] ?? 'no row' );
};
foreach ( $dates as $name => list( $date, $good ) ) {
	$id = $job( "note {$name}", $date );
	$ok( str_contains( $note( $id ), $good ? 'Waiting for review' : 'Set a new date' ), "My Jobs, {$name}: " . $note( $id ) );
	if ( ! $good ) {
		update_post_meta( $id, '_wcb_deadline', $dates['next'][0] );
		$ok( str_contains( $note( $id ), 'Waiting for review' ), 'My Jobs, the same job with a new date waits for review again' );
	}
}

// The bulk action ends in a redirect and exit: stop at the redirect.
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'toplevel_page_wcb-jobs' );
$ids = array();
foreach ( $dates as $name => list( $date ) ) {
	$ids[ $name ] = $job( "bulk {$name} <b>", $date );
}
wp_set_current_user( 1 );
$_GET     = array( 'action' => 'approve', 'job' => array_values( $ids ), '_wpnonce' => wp_create_nonce( 'bulk-jobs' ) );
$_REQUEST = $_GET;
$stop     = static function ( string $to ): string {
	throw new RuntimeException( $to ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below.
};
add_filter( 'wp_redirect', $stop );
$list = new \WCB\Admin\AdminJobs();
$to   = '';
try {
	$list->process_bulk_action();
} catch ( RuntimeException $e ) {
	$to = $e->getMessage();
}
remove_filter( 'wp_redirect', $stop );
$states = array_map( 'get_post_status', $ids );
$ok( array( 'late' => 'pending', 'today' => 'publish', 'next' => 'publish', 'none' => 'publish' ) === $states, 'bulk: only the late one stays pending ' . wp_json_encode( $states ) );
wp_parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $_GET );
$notice = '';
if ( method_exists( $list, 'late_notice' ) ) {
	$show = new ReflectionMethod( $list, 'late_notice' );
	$show->setAccessible( true );
	ob_start();
	$show->invoke( $list );
	$notice = (string) ob_get_clean();
	$_GET['wcb_late'] = '1,999999999,x';
	ob_start();
	$show->invoke( $list );
	$ok( '' === trim( (string) ob_get_clean() ), 'ids that are not jobs show nothing' );
}
$ok( 1 === substr_count( $notice, '<li>' ) && str_contains( $notice, "{$tag} bulk late" ) && str_contains( $notice, 'post=' . $ids['late'] ) && ! str_contains( $notice, '<b>' ), 'the notice names and links the job left out' );

wp_set_current_user( 0 );
foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_user( $emp );
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Only jobs people can apply to go live.' );
