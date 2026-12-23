<?php
/**
 * A list ability answers short: 10 rows, only the fields of its schema, cut
 * texts, and a link to the admin screen with the same search. The REST route
 * behind it still sends everything, for the app and the website.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-short-lists.php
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
if ( ! function_exists( 'wp_get_abilities' ) ) {
	echo "SKIP  no Abilities API\n";
	return;
}
$undo = require __DIR__ . '/rollback.php';
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$tag  = 'Zs' . wp_rand();
$long = str_repeat( 'Größe zählt. ', 60 );
for ( $i = 1; $i <= 12; $i++ ) {
	$job = wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} & Co {$i}", 'post_content' => $long ) );
	wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => 'x', 'meta_input' => array( '_wcb_job_id' => $job, '_wcb_candidate_id' => 0, '_wcb_guest_name' => "{$tag} Guest", '_wcb_guest_email' => 'g@example.test', '_wcb_status' => 'submitted', '_wcb_cover_letter' => $long ) ) );
}
wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} GmbH" ) );
$run   = static fn( string $name, array $input = array() ) => wp_get_ability( "career-board/{$name}" )->execute( $input );
$query = static function ( string $url ): array {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	return $q;
};

$d = $run( 'list-jobs', array( 'search' => "{$tag} & Co" ) );
$ok( 10 === count( $d['jobs'] ) && 12 === $d['total'] && 2 === $d['pages'] && true === $d['has_more'], 'ten of twelve jobs' );
$ok( ! isset( $d['jobs'][0]['description'], $d['jobs'][0]['days_ago'] ) && ! isset( $d['results_label'] ), 'a field outside the schema is gone' );
$ok( 201 >= mb_strlen( $d['jobs'][0]['excerpt'] ) && str_ends_with( $d['jobs'][0]['excerpt'], '…' ), 'the text is an excerpt' );
$ok( array( 'page' => 'wcb-jobs', 'post_status' => 'publish', 's' => "{$tag} & Co" ) === $query( $d['more_url'] ), 'the link has the same search: ' . $d['more_url'] );
$d = $run( 'list-jobs', array( 'search' => $tag, 'page' => 2 ) );
$ok( 2 === count( $d['jobs'] ) && false === $d['has_more'], 'the second page has the rest' );
$ok( 12 === count( $run( 'list-jobs', array( 'search' => $tag, 'per_page' => 50 ) )['jobs'] ), 'more rows when asked' );
$ok( str_contains( $run( 'get-job', array( 'id' => $job ) )['description'], trim( $long ) ), 'get-job has the whole text' );
$request = new WP_REST_Request( 'GET', '/wcb/v1/jobs' );
$request->set_query_params( array( 'search' => $tag, 'per_page' => 12 ) );
$rest = rest_do_request( $request )->get_data();
$ok( 12 === count( $rest['jobs'] ) && isset( $rest['jobs'][0]['description'], $rest['results_label'] ), 'the REST route still sends all of it' );
foreach ( array( 'reported' => array( 'wcb_flag' => 'open' ), 'closed' => array( 'post_status' => 'wcb_closed' ), 'any' => array(), 'awaiting_payment' => array( 'wcb_payment' => 'awaiting' ) ) as $status => $show ) {
	$ok( array( 'page' => 'wcb-jobs' ) + $show === $query( $run( 'list-jobs', array( 'status' => $status ) )['more_url'] ), "link for {$status}" );
}

$d = $run( 'list-applications', array( 'search' => "{$tag} Guest", 'status' => 'submitted' ) );
$ok( 10 === count( $d['applications'] ) && 12 === $d['total'] && 201 >= mb_strlen( $d['applications'][0]['cover_letter'] ) && isset( $d['applications'][0]['job_title'] ) && ! isset( $d['applications'][0]['status_tone'] ), 'applications' );
$ok( array( 'page' => 'wcb-applications', 'app_status' => 'submitted', 's' => "{$tag} Guest" ) === $query( $d['more_url'] ), 'their link: ' . $d['more_url'] );
// No search: the title index does not see rows of an open transaction.
$d = $run( 'list-companies' );
$ok( in_array( "{$tag} GmbH", array_column( $d['companies'], 'name' ), true ), 'a company keeps its name' );

// Every paged list: ten by default, and an answer its schema allows, with a link into wp-admin.
$needs = array( 'list-members' => array( 'kind' => 'employer' ), 'list-terms' => array( 'kind' => 'category' ), 'get-employer-credits' => array( 'id' => get_current_user_id() ) );
$lists = 0;
foreach ( \WCB\Core\Abilities::rows() as $name => $row ) {
	if ( ! isset( $row['input']['properties']['per_page'] ) ) {
		continue;
	}
	++$lists;
	$short = substr( $name, strlen( 'career-board/' ) );
	$d     = $run( $short, $needs[ $short ] ?? array() );
	$ok( 10 === $row['input']['properties']['per_page']['default'], "{$short} says 10" );
	$ok( is_array( $d ) && isset( $d['total'], $d['has_more'] ) && str_starts_with( $d['more_url'] ?? '', admin_url() ), "{$short}: " . ( is_wp_error( $d ) ? $d->get_error_message() : wp_json_encode( array_keys( $d ) ) ) );
}
$ok( $lists >= 7, "{$lists} lists were checked" );

$undo();
echo "test-abilities-short-lists: {$pass} passed, {$fail} failed ({$lists} lists)\n";
exit( $fail ? 1 : 0 );
