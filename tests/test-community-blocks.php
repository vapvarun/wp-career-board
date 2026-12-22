<?php
/**
 * A block in the community plugin counts in Career Board, and the other way
 * round (1.8.7, card 10630533942). A small stand-in plays BuddyNext.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-community-blocks.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Core\Blocks;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'cb' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => wp_generate_password(), 'role' => $role ) );
$m    = $user( 'm', 'wcb_candidate' );
$a    = $user( 'a', 'wcb_employer' );
$x    = $user( 'x', 'wcb_employer' );
$co   = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} co", 'post_author' => $a ) );
$job  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_content' => 'x', 'post_author' => $a, 'meta_input' => array( '_wcb_company_id' => $co ) ) );
add_user_meta( $m, '_wcb_bookmark', $job );
$call = static function ( int $as, string $method, string $route, array $query = array() ): WP_REST_Response {
	// Every call is a new request: forget the previous one's answer.
	$memo = new ReflectionProperty( Blocks::class, 'cache' );
	$memo->setAccessible( true );
	$memo->setValue( null, array() );
	wp_set_current_user( $as );
	$request = new WP_REST_Request( $method, $route );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
$seen = static fn(): array => array(
	'jobs'    => count( $call( $m, 'GET', '/wcb/v1/jobs', array( 'search' => $tag ) )->get_data()['jobs'] ),
	'job'     => $call( $m, 'GET', "/wcb/v1/jobs/{$job}" )->get_status(),
	'company' => $call( $m, 'GET', "/wcb/v1/employers/{$co}" )->get_status(),
	'saved'   => (int) ( $call( $m, 'GET', "/wcb/v1/candidates/{$m}/bookmarks" )->get_data()['total'] ?? -1 ),
);
$open = array( 'jobs' => 1, 'job' => 200, 'company' => 200, 'saved' => 1 );
$shut = array( 'jobs' => 0, 'job' => 404, 'company' => 404, 'saved' => 0 );
$list = static fn( int $who ): array => array_map( 'intval', array_column( $call( $who, 'GET', '/wcb/v1/me/blocked' )->get_data(), 'id' ) );

$ok( $open === $seen(), 'nobody blocked: M sees the job, the company and the saved job' );

// The community plugin: blocker => blocked, and what a bridge does with it.
$community = array();
$calls     = 0;
add_filter(
	'wcb_hidden_author_ids',
	static function ( array $lists ) use ( &$community, &$calls ): array {
		++$calls;
		foreach ( $community as list( $by, $of ) ) {
			foreach ( array( array( $by, $of ), array( $of, $by ) ) as list( $viewer, $other ) ) {
				if ( isset( $lists[ $viewer ] ) ) {
					$lists[ $viewer ][] = $other;
				}
			}
		}
		return $lists;
	}
);
add_filter(
	'wcb_blocked_member_ids',
	static function ( array $ids, int $by ) use ( &$community ): array {
		return array_merge( $ids, array_column( array_filter( $community, static fn( $b ) => $by === $b[0] ), 1 ) );
	},
	10,
	2
);
$start = static function ( int $by, int $of ) use ( &$community ): void {
	$community[ "{$by}-{$of}" ] = array( $by, $of );
};
$stop  = static function ( int $by, int $of ) use ( &$community ): void {
	// Announce only a block that was there, as BuddyNext does.
	if ( isset( $community[ "{$by}-{$of}" ] ) ) {
		unset( $community[ "{$by}-{$of}" ] );
		is_callable( array( Blocks::class, 'unblock' ) ) && Blocks::unblock( $by, $of );
	}
};
add_action( 'wcb_member_blocked', $start, 10, 2 );
add_action( 'wcb_member_unblocked', $stop, 10, 2 );

foreach ( array( 'M blocks A' => array( $m, $a ), 'A blocks M' => array( $a, $m ) ) as $name => list( $by, $of ) ) {
	$start( $by, $of );
	$ok( $shut === $seen(), "{$name} in the community: M sees none of it " . wp_json_encode( $seen() ) );
	$ok( array( $of ) === $list( $by ) && array() === $list( $of ), "{$name}: only the one who blocked has it in their Blocked list" );
	$stop( $by, $of );
	$ok( $open === $seen() && array() === $list( $by ), "{$name}: all is back after an unblock in the community" );

	$start( $by, $of );
	$ok( 200 === $call( $by, 'DELETE', "/wcb/v1/users/{$of}/block" )->get_status() && array() === $community && $open === $seen(), "{$name}: Unblock in the Career Board app ends the community block" );

	$call( $by, 'POST', "/wcb/v1/users/{$of}/block" );
	$ok( 1 === count( $community ) && $shut === $seen() && array( $of ) === $list( $by ), "{$name} in Career Board: blocked in both" );
	$stop( $by, $of );
	$ok( ! get_user_meta( $by, '_wcb_blocked', false ) && $open === $seen(), "{$name}: an unblock in the community ends Career Board's too" );
}

$start( $m, $a );
$calls = 0;
if ( is_callable( array( Blocks::class, 'prime' ) ) ) {
	$memo = new ReflectionProperty( Blocks::class, 'cache' );
	$memo->setAccessible( true );
	$memo->setValue( null, array() );
	Blocks::prime( array( $m, $a, $x ) );
	$ok( Blocks::is_hidden( $m, $a ) && Blocks::is_hidden( $a, $m ) && ! Blocks::is_hidden( $x, $a ) && 1 === $calls, "an alert batch of three asks once ({$calls})" );
}

$start( $m, 999999999 );
$ok( array( $a ) === $list( $m ), 'a deleted account is not in the Blocked list' );
$community = array();
foreach ( array( 'nothing' => null, 'text' => 'no', 'a list without the viewers' => array(), 'rubbish' => array( $m => array( 'x', null, 0, $m, array( 1 ) ) ) ) as $name => $value ) {
	$bad = static fn() => $value;
	add_filter( 'wcb_hidden_author_ids', $bad, 99 );
	add_filter( 'wcb_blocked_member_ids', 'nothing' === $name || 'text' === $name ? $bad : static fn() => $value[ $m ] ?? array(), 99 );
	$ok( $open === $seen() && array() === $list( $m ), "a wrong answer ({$name}) hides nobody and breaks nothing" );
	remove_all_filters( 'wcb_hidden_author_ids', 99 );
	remove_all_filters( 'wcb_blocked_member_ids', 99 );
}
$ask = $call( 0, 'GET', '/wcb/v1/settings/app-config' )->get_data()['block_message'] ?? '';
add_filter( 'wcb_block_member_message', static fn( string $text ): string => 'Whole community. ' . $text );
$ok( '' !== $ask && 'Whole community. ' . $ask === ( $call( 0, 'GET', '/wcb/v1/settings/app-config' )->get_data()['block_message'] ?? '' ), "the app gets the block question: {$ask}" );

wp_set_current_user( 0 );
wp_delete_post( $job, true );
wp_delete_post( $co, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
array_map( 'wp_delete_user', array( $m, $a, $x ) );
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'One block, everywhere.' );
