<?php
/**
 * Applications search by candidate, guest and job, with more matches than the
 * 500 the search once stopped at. The admin list, the CSV export and the REST
 * list give the same answer.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-applications-name-search.php
 *
 * @package WP_Career_Board
 */

// phpcs:disable
$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	if ( ! $good ) {
		echo "FAIL  {$what}\n";
	}
};
$undo = require __DIR__ . '/rollback.php';
global $wpdb;
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$tag  = 'Zq' . wp_rand();
$many = 510;

$job    = wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'wcb_closed', 'post_title' => "Pastry {$tag}t Chef" ) );
$people = array();
$apps   = array();
$meta   = array();
$user0  = 1 + (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" );
$post0  = 1 + (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
for ( $i = 0; $i < $many; $i++ ) {
	$people[] = $wpdb->prepare( '(%d,%s,%s,%s)', $user0 + $i, "u{$tag}{$i}", "{$tag} Person {$i}", "p{$i}@example.test" );
	$apps[]   = $wpdb->prepare( "(%d,'wcb_application','publish','x','2026-01-01 00:00:00','2026-01-01 00:00:00','','','','','')", $post0 + $i );
	$meta[]   = $wpdb->prepare( "(%d,'_wcb_candidate_id',%s),(%d,'_wcb_status',%s)", $post0 + $i, $user0 + $i, $post0 + $i, $i % 2 ? 'submitted' : 'reviewing' );
}
$wpdb->query( "INSERT INTO {$wpdb->users} (ID,user_login,display_name,user_email) VALUES " . implode( ',', $people ) );
$wpdb->query( "INSERT INTO {$wpdb->posts} (ID,post_type,post_status,post_title,post_date,post_date_gmt,post_content,post_excerpt,to_ping,pinged,post_content_filtered) VALUES " . implode( ',', $apps ) );
$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES " . implode( ',', $meta ) );
$guest = wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => 'x', 'meta_input' => array( '_wcb_job_id' => $job, '_wcb_candidate_id' => 0, '_wcb_guest_name' => "Guest 50% {$tag}g", '_wcb_guest_email' => "{$tag}@guest.test", '_wcb_status' => 'submitted' ) ) );

$find = static function ( string $search, array $more = array() ): int {
	$request = new WP_REST_Request( 'GET', '/wcb/v1/applications' );
	$request->set_query_params( array( 'search' => $search ) + $more );
	$response = rest_do_request( $request );
	return $response->is_error() ? -1 : (int) $response->get_headers()['X-WCB-Total'];
};
$n = $find( "{$tag} Person" );
$ok( $many === $n, "every person is found, got {$n} of {$many}" );
$n = $find( "{$tag} Person", array( 'status' => 'reviewing' ) );
$ok( $many / 2 === $n, "with a status, got {$n}" );
$ok( 1 === $find( "u{$tag}7 " ) || 1 === $find( "{$tag} Person 507" ), 'one person' );
$ok( 1 === $find( "{$tag}g" ), 'a guest by name' );
$ok( 1 === $find( "50% {$tag}g" ) && 0 === $find( "5%{$tag}g" ), 'a percent sign is only a percent sign' );
$ok( 1 === $find( "{$tag}@guest" ), 'a guest by email' );
$ok( 1 === $find( "chef {$tag}t" ), 'a closed job by two words of its title, in any order' );
$ok( $find( '   ' ) === $find( '' ) && '' === $wpdb->last_error, 'only spaces is no search' );
$ok( 1 === $find( " chef   {$tag}t " ), 'extra spaces do not matter' );
$ok( 0 === $find( "{$tag}none" ), 'nothing for a name nobody has' );
$ok( 0 === $find( "{$tag}' OR 1=1 -- " ), 'a quote is only a quote' );

$csv = \WCB\Core\ApplicationsCsv::text( \WCB\Modules\Applications\ApplicationSearch::query_args( array( 'search' => "{$tag}g" ) ), 1 );
$ok( str_contains( wp_json_encode( $csv ), "{$tag}g" ) && ! str_contains( wp_json_encode( $csv ), 'Person' ), 'the export holds the same row and no other' );

// 510 people share one date, as after an import: two pages hold each of them once.
$rows  = array();
$write = new ReflectionMethod( \WCB\Core\ApplicationsCsv::class, 'write' );
foreach ( array( array( 1, 2 ), array( 0 ) ) as $pages ) {
	$ids = array();
	foreach ( $pages as $page ) {
		$out = fopen( 'php://temp', 'w+' );
		$write->invoke( null, $out, \WCB\Modules\Applications\ApplicationSearch::query_args( array( 'search' => "{$tag} Person" ) ), null, $page, false );
		rewind( $out );
		fgetcsv( $out, null, ',', '"', '' );
		while ( $line = fgetcsv( $out, null, ',', '"', '' ) ) {
			$ids[] = (int) $line[0];
		}
	}
	$ok( range( $post0 + $many - 1, $post0 ) === $ids, 'the export holds everyone once, newest first, pages ' . implode( ' and ', $pages ) . ', got ' . count( array_unique( $ids ) ) . ' of ' . count( $ids ) );
}
$lists = array();
foreach ( array( 1, 2, 3, 4, 5, 6 ) as $page ) {
	$request = new WP_REST_Request( 'GET', '/wcb/v1/applications' );
	$request->set_query_params( array( 'search' => "{$tag} Person", 'per_page' => 100, 'page' => $page ) );
	$data  = rest_do_request( $request )->get_data();
	$lists = array_merge( $lists, array_column( $data['applications'] ?? $data, 'id' ) );
}
$ok( $many === count( array_unique( $lists ) ), 'the list pages hold everyone once, got ' . count( array_unique( $lists ) ) );

// A changed name is found at once, also with a persistent object cache.
$before = $find( "{$tag}renamed" );
$wpdb->update( $wpdb->users, array( 'display_name' => "{$tag}renamed" ), array( 'ID' => $user0 ) );
clean_user_cache( $user0 );
$ok( 0 === $before && 1 === $find( "{$tag}renamed" ), 'a changed name is found' );
$ok( count( get_posts( array( 'post_type' => 'wcb_application', 'suppress_filters' => false, 'posts_per_page' => 5 ) ) ) === 5, 'other lists are not narrowed' );

$undo();
echo "test-applications-name-search: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
