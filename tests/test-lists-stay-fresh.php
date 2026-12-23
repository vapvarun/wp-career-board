<?php
/**
 * The job and company lists show a change on the next request.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-lists-stay-fresh.php
 *
 * @package WP_Career_Board
 */

$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	echo $good ? '' : "FAIL: {$what}\n";
};
$tag  = 'fresh' . wp_rand( 1000, 9999 );
$list = static function ( string $what ) use ( $tag ): array {
	wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'GET', "/wcb/v1/{$what}" );
	$request->set_query_params( array( 'search' => $tag, 'per_page' => 10 ) );
	return rest_do_request( $request )->get_data()[ $what ][0] ?? array();
};
$post = static fn( string $type, array $meta = array() ): int => (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $tag, 'post_author' => 1, 'meta_input' => $meta ) );

$company = $post( 'wcb_company' );
$job     = $post( 'wcb_job', array( '_wcb_company_id' => $company, '_wcb_company_name' => $tag, '_wcb_featured' => '1' ) );
$term    = (int) wp_insert_term( "{$tag} Berlin", 'wcb_location' )['term_id'];
wp_set_object_terms( $job, $term, 'wcb_location' );

$ok( 1 === ( $list( 'companies' )['job_count'] ?? null ), 'the company has one open job' );
$ok( true === ( $list( 'jobs' )['featured'] ?? null ), 'the job is featured' );

update_post_meta( $job, '_wcb_featured', '0' );
$ok( false === ( $list( 'jobs' )['featured'] ?? null ), 'a job that stops being featured' );

wp_update_term( $term, 'wcb_location', array( 'name' => "{$tag} Hamburg" ) );
$ok( "{$tag} Hamburg" === ( $list( 'jobs' )['location'] ?? null ), 'a renamed location' );

update_post_meta( $company, '_wcb_trust_level', 'verified' );
$ok( true === ( $list( 'companies' )['verified'] ?? null ), 'a verified company in the company list' );
$ok( true === ( $list( 'jobs' )['verified'] ?? null ), 'a verified company in the job list' );

wp_update_post( array( 'ID' => $job, 'post_status' => 'wcb_closed' ) );
$ok( 0 === ( $list( 'companies' )['job_count'] ?? null ), 'a closed job no longer counts as open' );
$ok( array() === $list( 'jobs' ), 'a closed job leaves the job list' );

// The same request, so an object cache would still answer with the old count.
$slug   = (string) array_key_first( \WCB\Core\Industries::registry() );
$before = \WCB\Core\Industries::usage_counts()[ $slug ] ?? 0;
update_post_meta( $company, '_wcb_industry', $slug );
$ok( $before + 1 === ( \WCB\Core\Industries::usage_counts()[ $slug ] ?? 0 ), 'the number of companies in an industry' );

$app    = $post( 'wcb_application', array( '_wcb_job_id' => $job, '_wcb_status' => 'submitted' ) );
$hired  = static fn(): int => \WCB\Modules\Applications\ApplicationStatus::counts()['by_status']['hired'] ?? 0;
$before = $hired();
update_post_meta( $app, '_wcb_status', 'hired' );
$ok( $before + 1 === $hired(), 'an application status written by an import or an update counts at once' );

foreach ( array( $app, $job, $company ) as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_term( $term, 'wcb_location' );

echo "{$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
