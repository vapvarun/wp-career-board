<?php
/**
 * A block between a member and an employer hides that employer's jobs and
 * companies everywhere, and keeps the member's saves (1.8.7, card 10629982956).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-blocked-employer.php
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
$tag  = 'b' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => wp_generate_password(), 'role' => $role ) );
$post = static fn( string $type, string $title, int $author, array $meta = array() ): int => (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => "{$tag} {$title}", 'post_content' => 'Text', 'post_author' => $author, 'meta_input' => $meta ) );
$get  = static function ( string $route, array $query = array() ): WP_REST_Response {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
// Blocks keeps one request's answer; every step here is a new request.
$as = static function ( int $id ): void {
	wp_set_current_user( $id );
	$memo = new ReflectionProperty( \WCB\Core\Blocks::class, 'cache' );
	$memo->setAccessible( true );
	$memo->setValue( null, array() );
};

$member = $user( 'm', 'wcb_candidate' );
$bad    = $user( 'x', 'wcb_employer' );
$good   = $user( 'g', 'wcb_employer' );
$mate   = $user( 't', 'wcb_employer' );
$bad_co = $post( 'wcb_company', 'Bad Co', $bad );
$others = array( $post( 'wcb_company', 'Good Co', $good ), $post( 'wcb_company', 'Fine Co', $good ) );
add_post_meta( $bad_co, '_wcb_company_owner', $mate );
add_post_meta( $others[0], '_wcb_company_owner', $bad );
$jobs = array( $post( 'wcb_job', 'one', $good, array( '_wcb_company_id' => $others[0], '_wcb_featured' => '1' ) ), $post( 'wcb_job', 'two', $bad, array( '_wcb_company_id' => $bad_co, '_wcb_featured' => '1' ) ), $post( 'wcb_job', 'three', $good, array( '_wcb_company_id' => $others[0] ) ), $post( 'wcb_job', 'by bad for good', $bad, array( '_wcb_company_id' => $others[0] ) ) );
foreach ( $jobs as $id ) {
	add_user_meta( $member, '_wcb_bookmark', $id );
}
foreach ( array( $others[0], $bad_co, $others[1] ) as $id ) {
	add_user_meta( $member, '_wcb_company_bookmark', $id );
}

$saved_jobs = static fn( array $q = array() ): array => $get( "/wcb/v1/candidates/{$member}/bookmarks", $q )->get_data();
$saved_cos  = static fn(): array => $get( "/wcb/v1/candidates/{$member}/saved-companies" )->get_data();
$companies  = static fn( array $q = array() ): array => $get( '/wcb/v1/companies', array( 'search' => $tag ) + $q )->get_data();
$ids        = static function ( array $rows ): array {
	$found = array_map( 'intval', array_column( $rows, 'id' ) );
	sort( $found );
	return $found;
};
$block      = static fn( string $name, string $attrs = '{}' ): string => do_blocks( "<!-- wp:{$name} {$attrs} /-->" );
$guard      = static function ( int $id, string $type ): bool {
	global $wp_query, $wp_the_query;
	$keep     = $wp_query;
	$wp_query = new WP_Query( array( 'p' => $id, 'post_type' => $type ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	( new \WCB\Modules\Jobs\JobsModule() )->guard_hidden_single();
	$is_404   = $wp_query->is_404();
	$wp_query = $keep; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	return $is_404;
};
$shows_all  = static function () use ( $saved_jobs, $saved_cos, $companies, $get, $bad_co ): bool {
	return 4 === $saved_jobs()['total'] && 3 === $saved_cos()['total'] && 3 === $companies()['total'] && 200 === $get( "/wcb/v1/employers/{$bad_co}" )->get_status();
};

$as( $member );
$ok( $shows_all(), 'before a block everything is listed' );

foreach ( array( 'the member blocked the employer' => array( $member, $bad ), 'the employer blocked the member' => array( $bad, $member ) ) as $how => list( $from, $to ) ) {
	add_user_meta( $from, '_wcb_blocked', $to );
	$as( $member );
	$left = $saved_jobs();
	$ok( 2 === $left['total'] && array( $jobs[0], $jobs[2] ) === $ids( $left['bookmarks'] ), "{$how}: saved jobs leave out that employer's, total 2" );
	$one = $saved_jobs( array( 'per_page' => 1, 'page' => 2 ) );
	$ok( 2 === $one['total'] && 2 === $one['pages'] && array( $jobs[2] ) === $ids( $one['bookmarks'] ) && ! $one['has_more'], "{$how}: page 2 of saved jobs holds the next shown job" );
	$ok( 2 === $saved_cos()['total'] && $others === $ids( $saved_cos()['items'] ), "{$how}: saved companies leave it out; a blocked team member hides nothing" );
	$list = $companies();
	$ok( 2 === $list['total'] && $others === $ids( $list['companies'] ) && str_contains( $list['results_label'], '2' ), "{$how}: the companies list and its count leave it out" );
	$ok( 1 === count( $companies( array( 'per_page' => 1, 'page' => 2 ) )['companies'] ) && 2 === $companies( array( 'per_page' => 1 ) )['pages'], "{$how}: companies fill page 2 and stop there" );
	$ok( 404 === $get( "/wcb/v1/employers/{$bad_co}" )->get_status() && 404 === $get( "/wcb/v1/employers/{$bad_co}/jobs" )->get_status(), "{$how}: the company and its jobs answer 404" );
	$ok( $ids( $get( "/wcb/v1/employers/{$others[0]}/jobs" )->get_data()['jobs'] ?? $get( "/wcb/v1/employers/{$others[0]}/jobs" )->get_data() ) === array( $jobs[0], $jobs[2] ), "{$how}: another company's jobs leave out the one that employer posted" );
	$ok( $guard( $bad_co, 'wcb_company' ) && ! $guard( $others[0], 'wcb_company' ) && $guard( $jobs[1], 'wcb_job' ) && ! $guard( $jobs[0], 'wcb_job' ), "{$how}: the company page and job page are not found, others open" );
	$ok( ! str_contains( $block( 'wp-career-board/company-archive', '{"perPage":100}' ), "{$tag} Bad Co" ) && str_contains( $block( 'wp-career-board/company-archive', '{"perPage":100}' ), "{$tag} Good Co" ) && '' === trim( $block( 'wp-career-board/company-profile', '{"companyId":' . $bad_co . '}' ) ), "{$how}: the companies page and the profile block leave it out" );
	$small = $block( 'wp-career-board/recent-jobs', '{"count":50}' ) . $block( 'wp-career-board/featured-jobs', '{"perPage":50}' );
	$ok( ! str_contains( $small, "{$tag} two" ) && str_contains( $small, "{$tag} one" ), "{$how}: Recent Jobs and Featured Jobs leave it out" );
	$ok( ! str_contains( $block( 'wp-career-board/similar-companies-card', '{"companyId":' . $others[0] . ',"count":10}' ), "{$tag} Bad Co" ), "{$how}: Similar Companies leaves it out" );
	$block( 'wp-career-board/candidate-dashboard' );
	$seed = wp_interactivity_state( 'wcb-candidate-dashboard' );
	$ok( 2 === $seed['savedJobsCount'] && 2 === $seed['savedCompaniesCountSeed'], "{$how}: the dashboard counts match the lists" );
	$as( 0 );
	$ok( 3 === $companies()['total'] && 200 === $get( "/wcb/v1/employers/{$bad_co}" )->get_status(), "{$how}: a visitor still sees every company" );
	delete_user_meta( $from, '_wcb_blocked', $to );
	$as( $member );
	$ok( $shows_all(), "{$how}: after the unblock every save is back" );
}

add_user_meta( $mate, '_wcb_blocked', $bad );
$as( $mate );
$ok( 200 === $get( "/wcb/v1/employers/{$bad_co}" )->get_status() && ! $guard( $bad_co, 'wcb_company' ), 'someone who helps run the company keeps access to it' );

$as( 1 );
foreach ( array_merge( $jobs, $others, array( $bad_co ) ) as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array( $member, $bad, $good, $mate ) as $id ) {
	wp_delete_user( $id );
}

WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'A block hides the employer everywhere and keeps the saves.' );
