<?php
/**
 * Abilities for what an administrator does in the Jobs, Companies, Applications,
 * Employers and Candidates lists. Run for real over the REST run route, on
 * records this test makes and removes.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-admin-lists.php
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
	echo "SKIP  no Abilities API on this WordPress\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_true' );
$notices = array();
add_action( 'doing_it_wrong_run', static function ( $f, $m ) use ( &$notices ) { $notices[] = "$f: $m"; }, 10, 2 );

$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$tag   = 'wcbal' . wp_rand();
$user  = static fn( string $role, string $n ) => wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'display_name' => "{$tag} {$n}", 'user_pass' => wp_generate_password(), 'user_email' => "{$tag}{$n}@example.test", 'role' => $role ) );
$emp   = $user( 'wcb_employer', 'emp' );
$emp2  = $user( 'wcb_employer', 'emptwo' );
$cand  = $user( 'wcb_candidate', 'cand' );
wp_set_current_user( $admin );

$run = static function ( string $name, array $input = array() ) {
	$name   = "career-board/{$name}";
	$a      = wp_get_ability( $name )->get_meta_item( 'annotations' );
	$method = $a['readonly'] ? 'GET' : ( $a['destructive'] && $a['idempotent'] ? 'DELETE' : 'POST' );
	$r      = new WP_REST_Request( $method, "/wp-abilities/v1/abilities/{$name}/run" );
	if ( 'POST' === $method ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
	} elseif ( $input ) {
		$r->set_query_params( array( 'input' => array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? 'true' : 'false' ) : ( is_array( $v ) ? $v : (string) $v ), $input ) ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};
$see  = static fn( $d ): string => ' ' . substr( (string) wp_json_encode( $d ), 0, 400 );
$ids  = static fn( $d, string $key ): array => array_column( $d[ $key ] ?? array(), 'id' );
$yes  = array( 'confirm' => true );

// Companies: created for an employer, changed one field at a time.
list( $c, $d ) = $run( 'create-company', array( 'name' => "{$tag} Works", 'owner_id' => $emp, 'tagline' => 'We build' ) );
$co = (int) ( $d['id'] ?? 0 );
$ok( $co > 0 && $emp === (int) get_post_field( 'post_author', $co ) && $co === (int) get_user_meta( $emp, '_wcb_company_id', true ), "create-company {$c}" . $see( $d ) );
$ok( $co !== (int) get_user_meta( $admin, '_wcb_company_id', true ), 'the administrator does not get the company' );
list( $c ) = $run( 'create-company', array( 'name' => 'Nobody', 'owner_id' => $cand ) );
$ok( 400 === $c, "a candidate cannot own a company, got {$c}" );
list( $c, $d ) = $run( 'update-company', array( 'id' => $co, 'featured' => true ) + $yes );
$ok( 200 === $c && '1' === get_post_meta( $co, '_wcb_featured', true ) && false === ( $d['previous']['featured'] ?? null ), "feature a company {$c}" . $see( $d ) );
$ok( 'We build' === get_post_meta( $co, '_wcb_tagline', true ), 'the fields left out stay' );
$img = wp_insert_attachment( array( 'post_title' => 'logo', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), 'logo.png' );
$txt = wp_insert_attachment( array( 'post_title' => 'notes', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), 'notes.txt' );
list( $c, $d ) = $run( 'update-company', array( 'id' => $co, 'logo_id' => $img ) + $yes );
$ok( 200 === $c && $img === (int) get_post_thumbnail_id( $co ) && '1' === get_post_meta( $co, '_wcb_featured', true ), "logo from the media library {$c}" . $see( $d ) );
list( $c ) = $run( 'update-company', array( 'id' => $co, 'logo_id' => $txt, 'tagline' => 'Changed' ) + $yes );
$ok( 400 === $c && $img === (int) get_post_thumbnail_id( $co ) && 'We build' === get_post_meta( $co, '_wcb_tagline', true ), "a file that is no image: 400 and nothing saved, got {$c}" );
list( $c ) = $run( 'update-company', array( 'id' => $co, 'logo_id' => 0 ) + $yes );
$ok( 200 === $c && ! has_post_thumbnail( $co ), "logo taken away {$c}" );

// Co-owners.
list( $c, $d ) = $run( 'add-company-owner', array( 'id' => $co, 'user_id' => $emp2 ) );
$ok( 200 === $c && in_array( $emp2, $ids( $d, 'owners' ), true ), "add-company-owner {$c}" . $see( $d ) );
list( $c, $d ) = $run( 'list-company-owners', array( 'id' => $co ) );
$ok( 200 === $c && 2 === count( $d['owners'] ?? array() ), "list-company-owners {$c}" );
list( $c, $d ) = $run( 'remove-company-owner', array( 'id' => $co, 'user_id' => $emp2 ) + $yes );
$ok( 200 === $c && array( $emp ) === $ids( $d, 'owners' ), "remove-company-owner {$c}" . $see( $d ) );

// Jobs: every list of the Jobs screen.
$mk = static fn( string $status, array $meta = array() ): int => wp_insert_post( array( 'post_type' => 'wcb_job', 'post_title' => "{$tag} {$status}", 'post_status' => $status, 'post_author' => $emp, 'meta_input' => $meta ) );
$j  = array(
	'publish'          => $mk( 'publish' ),
	'pending'          => $mk( 'pending' ),
	'draft'            => $mk( 'draft' ),
	'closed'           => $mk( 'wcb_closed' ),
	'expired'          => $mk( 'wcb_expired' ),
	'rejected'         => $mk( 'draft', array( '_wcb_rejection_reason' => '' ) ),
	'reported'         => $mk( 'publish', array( '_wcb_flag_status' => 'open' ) ),
	'awaiting_payment' => $mk( 'pending', array( '_wcb_awaiting_payment' => '1' ) ),
	'trash'            => $mk( 'trash' ),
);
foreach ( $j as $status => $id ) {
	list( $c, $d ) = $run( 'list-jobs', array( 'status' => $status, 'employer_id' => $emp ) );
	$got = $ids( $d, 'jobs' );
	$ok( 200 === $c && in_array( $id, $got, true ), "list-jobs {$status} {$c}" . $see( $d ) );
	$ok( 'trash' === $status || ! in_array( $j['trash'], $got, true ), "{$status} leaves the trash out" );
}
list( , $d ) = $run( 'list-jobs', array( 'status' => 'awaiting_payment', 'employer_id' => $emp ) );
$ok( array( $j['awaiting_payment'] ) === $ids( $d, 'jobs' ), 'awaiting_payment lists only those' );
list( , $d ) = $run( 'list-jobs', array( 'employer_id' => $emp ) );
$ok( ! array_diff( $ids( $d, 'jobs' ), array( $j['publish'], $j['reported'] ) ), 'without a status only published jobs' );
list( , $d ) = $run( 'list-jobs', array( 'employer_id' => $emp2, 'status' => 'any' ) );
$ok( array() === $d['jobs'], 'employer_id narrows the list' );
foreach ( array( 0, $cand, $emp ) as $uid ) {
	wp_set_current_user( $uid );
	foreach ( array( '/wcb/v1/jobs' => 'pending', '/wcb/v1/companies' => 'draft', '/wcb/v1/applications' => 'submitted', '/wcb/v1/search' => 'pending' ) as $route => $status ) {
		$r = new WP_REST_Request( 'GET', $route );
		$r->set_query_params( array( 'status' => $status ) );
		$res  = rest_do_request( $r );
		$leak = in_array( $j['pending'], $ids( $res->get_data(), 'jobs' ), true );
		$ok( in_array( $res->get_status(), array( 401, 403 ), true ) || ( '/wcb/v1/search' === $route && ! $leak ), "{$route}?status={$status} refuses user {$uid}, got " . $res->get_status() );
	}
}
// What only an administrator may send is ignored from an employer.
wp_set_current_user( $emp );
$r = new WP_REST_Request( 'PUT', "/wcb/v1/employers/{$co}" );
$r->set_body_params( array( 'featured' => false, 'logo_id' => $img, 'tagline' => 'By the employer' ) );
rest_do_request( $r );
$ok( '1' === get_post_meta( $co, '_wcb_featured', true ) && ! has_post_thumbnail( $co ), 'an employer cannot feature a company or pick any image' );
$r = new WP_REST_Request( 'PUT', "/wcb/v1/jobs/{$j['draft']}" );
$r->set_body_params( array( 'employer_id' => $emp2, 'title' => "{$tag} draft" ) );
rest_do_request( $r );
$ok( $emp === (int) get_post_field( 'post_author', $j['draft'] ), 'an employer cannot hand a job to someone else' );
// The answer must not tell a visitor who is an employer: the same for both ids.
wp_set_current_user( 0 );
$codes = array();
foreach ( array( $emp, $cand ) as $who ) {
	$r = new WP_REST_Request( 'PUT', "/wcb/v1/jobs/{$j['draft']}" );
	$r->set_body_params( array( 'employer_id' => $who ) );
	$codes[] = rest_do_request( $r )->get_status();
}
$ok( array( 401, 401 ) === $codes, 'a visitor cannot tell employers from others' . $see( $codes ) );
wp_set_current_user( $admin );

// Job fields the edit screen has.
$one = $j['publish'];
update_post_meta( $one, '_wcb_deadline', gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) );
update_post_meta( $one, '_wcb_salary_min', '40000' );
list( $c, $d ) = $run( 'update-job', array( 'id' => $one, 'employer_id' => $emp2 ) + $yes );
$ok( 200 === $c && $emp2 === (int) get_post_field( 'post_author', $one ) && $emp === ( $d['previous']['employer_id'] ?? 0 ), "hand a job to another employer {$c}" . $see( $d ) );
$ok( '40000' === (string) get_post_meta( $one, '_wcb_salary_min', true ) && '' !== get_post_meta( $one, '_wcb_deadline', true ), 'salary and closing date stay' );
list( $c ) = $run( 'update-job', array( 'id' => $one, 'employer_id' => $cand ) + $yes );
$ok( 400 === $c && $emp2 === (int) get_post_field( 'post_author', $one ), "a candidate cannot get a job, got {$c}" );
list( $c, $d ) = $run( 'update-job', array( 'id' => $one, 'featured' => true, 'tags' => array( "{$tag}tag" ) ) + $yes );
$ok( 200 === $c && '1' === get_post_meta( $one, '_wcb_featured', true ) && has_term( "{$tag}tag", 'wcb_tag', $one ), "featured and tags {$c}" . $see( $d ) );
list( $c ) = $run( 'update-job', array( 'id' => $one, 'deadline' => '' ) + $yes );
$ok( 200 === $c && '' === (string) get_post_meta( $one, '_wcb_deadline', true ) && 'publish' === get_post_status( $one ), "no closing date {$c}" );

// Extra job fields: the ones left out keep their answer.
add_filter( 'wcb_job_form_fields', static fn( $g ) => array_merge( (array) $g, array( array( 'label' => 'Extra', 'fields' => array( array( 'key' => 'wcbt_shift', 'label' => 'Shift', 'type' => 'text' ), array( 'key' => 'wcbt_team', 'label' => 'Team', 'type' => 'text' ) ) ) ) ) );
update_post_meta( $one, 'wcbt_shift', 'Morning' );
update_post_meta( $one, 'wcbt_team', 'Bakery' );
list( $c, $d ) = $run( 'update-job', array( 'id' => $one, 'custom_fields' => array( 'wcbt_shift' => 'Night' ) ) + $yes );
$ok( 200 === $c && 'Night' === get_post_meta( $one, 'wcbt_shift', true ) && 'Bakery' === get_post_meta( $one, 'wcbt_team', true ) && array( 'wcbt_shift' => 'Morning' ) === ( $d['previous']['custom_fields'] ?? null ), "one extra field changed {$c}" . $see( $d ) );

// Applications.
$mkapp = static function ( int $job, int $who, string $status ) use ( $tag ): int {
	return wp_insert_post( array( 'post_type' => 'wcb_application', 'post_title' => "{$tag} app", 'post_status' => 'publish', 'post_author' => $who, 'meta_input' => array( '_wcb_job_id' => $job, '_wcb_candidate_id' => $who, '_wcb_status' => $status, '_wcb_cover_letter' => "{$tag} letter" ) ) );
};
$a1 = $mkapp( $j['publish'], $cand, 'submitted' );
$a2 = $mkapp( $j['closed'], $cand, 'hired' );
list( $c, $d ) = $run( 'list-applications', array( 'candidate_id' => $cand ) );
$got = $ids( $d, 'applications' );
$ok( 200 === $c && ! array_diff( array( $a1, $a2 ), $got ) && 2 === $d['total'] && ! array_key_exists( 'resume_url', $d['applications'][0] ), "applications on every job {$c}" . $see( $d ) );
list( , $d ) = $run( 'list-applications', array( 'id' => $j['publish'] ) );
$ok( array( $a1 ) === $ids( $d, 'applications' ) && 1 === ( $d['counts']['by_status']['submitted'] ?? 0 ), 'one job, with counts' . $see( $d['counts'] ?? null ) );
list( , $d ) = $run( 'list-applications', array( 'search' => "{$tag}cand@", 'status' => 'hired' ) );
$ok( array( $a2 ) === $ids( $d, 'applications' ), 'search and status together' . $see( $d ) );
list( , $d ) = $run( 'list-applications', array( 'search' => "{$tag}none" ) );
$ok( 0 === $d['total'], 'a search that finds nothing' );
list( $c, $d ) = $run( 'export-applications', array( 'candidate_id' => $cand ) );
$rows = array_filter( explode( "\n", trim( $d['csv'] ?? '' ) ) );
$ok( 200 === $c && 3 === count( $rows ) && false === $d['has_more'], "export-applications {$c}: " . count( $rows ) . ' lines' );
list( $c, $d ) = $run( 'export-applications', array( 'candidate_id' => $cand, 'page' => 2 ) );
$ok( 200 === $c && 1 === count( array_filter( explode( "\n", trim( $d['csv'] ) ) ) ), 'a page past the end holds the heading only' );

// Trash.
list( $c ) = $run( 'delete-application', array( 'id' => $a1 ) );
$ok( 400 === $c && 'publish' === get_post_status( $a1 ), "delete-application needs confirm, got {$c}" );
list( $c ) = $run( 'delete-application', array( 'id' => $one ) + $yes );
$ok( 404 === $c && 'publish' === get_post_status( $one ), "delete-application on a job: 404, got {$c}" );
list( $c ) = $run( 'delete-from-trash', array( 'type' => 'application', 'id' => $a1 ) + $yes );
$ok( 409 === $c && get_post( $a1 ), "what is not in the trash is not deleted for good, got {$c}" );
list( $c, $d ) = $run( 'delete-application', array( 'id' => $a1 ) + $yes );
$ok( 200 === $c && 'trash' === $d['status'], "delete-application {$c}" . $see( $d ) );
list( , $d ) = $run( 'list-applications', array( 'candidate_id' => $cand, 'trash' => true ) );
$ok( array( $a1 ) === $ids( $d, 'applications' ), 'the trash can be listed' );
list( $c, $d ) = $run( 'restore-from-trash', array( 'type' => 'application', 'id' => $a1 ) );
$ok( 200 === $c && 'publish' === $d['status'] && 'submitted' === get_post_meta( $a1, '_wcb_status', true ), "restore-from-trash {$c}" . $see( $d ) );
list( $c ) = $run( 'delete-from-trash', array( 'type' => 'company', 'id' => $j['trash'] ) + $yes );
$ok( 404 === $c && get_post( $j['trash'] ), "a job named as a company is left alone, got {$c}" );
list( $c, $d ) = $run( 'delete-from-trash', array( 'type' => 'job', 'id' => $j['trash'] ) + $yes );
$ok( 200 === $c && null === get_post( $j['trash'] ), "delete-from-trash {$c}" . $see( $d ) );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => $tag, 'post_status' => 'trash' ) );
list( $c ) = $run( 'delete-from-trash', array( 'type' => 'job', 'id' => $page ) + $yes );
$ok( 404 === $c && get_post( $page ), "a page is never deleted, got {$c}" );

// Members.
$fired = array();
foreach ( array( 'wcb_employer_banned', 'wcb_member_suspended', 'wcb_employer_unbanned', 'wcb_member_unsuspended' ) as $hook ) {
	add_action( $hook, static function ( $id ) use ( $hook, &$fired ) { $fired[] = "{$hook}:{$id}"; } );
}
list( $c, $d ) = $run( 'list-members', array( 'kind' => 'employer', 'search' => $tag ) );
$ok( 200 === $c && 2 === $d['total'] && ! array_diff( array( $emp, $emp2 ), $ids( $d, 'members' ) ), "list-members {$c}" . $see( $d ) );
add_filter( 'wcb_member_row', static fn( $row, $user ) => $row + array( 'login' => $user->user_login ), 10, 2 );
list( , $d ) = $run( 'list-members', array( 'kind' => 'employer', 'search' => "{$tag} Works" ) );
$ok( "{$tag}emp" === ( $d['members'][0]['login'] ?? '' ), 'wcb_member_row adds a field' );
$ok( array( $emp ) === $ids( $d, 'members' ), 'an employer is found by company name' . $see( $d ) );
list( , $d ) = $run( 'list-members', array( 'kind' => 'employer', 'search' => "{$tag}none" ) );
$ok( 0 === $d['total'], 'an employer search that finds nothing lists nobody' );
list( $c ) = $run( 'suspend-member', array( 'id' => $emp ) );
$ok( 400 === $c && ! WCB\Core\Access::is_banned( $emp ), "suspend-member needs confirm, got {$c}" );
foreach ( array( 'employer' => $emp, 'candidate' => $cand ) as $kind => $id ) {
	list( $c, $d ) = $run( 'suspend-member', array( 'id' => $id ) + $yes );
	$ok( 200 === $c && true === $d['suspended'] && WCB\Core\Access::is_banned( $id ), "suspend {$kind} {$c}" . $see( $d ) );
	list( , $d ) = $run( 'list-members', array( 'kind' => $kind, 'view' => 'suspended', 'search' => $tag ) );
	$ok( array( $id ) === $ids( $d, 'members' ), "suspended {$kind} view" );
	list( $c, $d ) = $run( 'restore-member', array( 'id' => $id ) );
	$ok( 200 === $c && false === $d['suspended'] && ! WCB\Core\Access::is_banned( $id ), "restore {$kind} {$c}" );
}
$ok( array( "wcb_employer_banned:{$emp}", "wcb_employer_unbanned:{$emp}", "wcb_member_suspended:{$cand}", "wcb_member_unsuspended:{$cand}" ) === $fired, 'each kind fires its own hook' . $see( $fired ) );
list( $c ) = $run( 'suspend-member', array( 'id' => $admin ) + $yes );
$ok( in_array( $c, array( 404, 409 ), true ) && ! WCB\Core\Access::is_banned( $admin ), "an administrator is not suspended, got {$c}" );
get_userdata( $admin )->add_role( 'wcb_employer' );
list( $c ) = $run( 'suspend-member', array( 'id' => $admin ) + $yes );
$ok( 409 === $c && ! WCB\Core\Access::is_banned( $admin ), "nobody suspends their own account, got {$c}" );
get_userdata( $admin )->remove_role( 'wcb_employer' );
update_user_meta( $cand, '_wcb_member_flag_status', 'open' );
list( , $d ) = $run( 'list-members', array( 'kind' => 'candidate', 'view' => 'reported', 'search' => $tag ) );
$ok( array( $cand ) === $ids( $d, 'members' ), 'reported view' );
list( $c, $d ) = $run( 'dismiss-member-reports', array( 'id' => $cand ) + $yes );
$ok( 200 === $c && 'open' !== get_user_meta( $cand, '_wcb_member_flag_status', true ), "dismiss-member-reports {$c}" . $see( $d ) );

$ok( array() === $notices, 'no WordPress notice: ' . implode( ' | ', array_unique( $notices ) ) );

foreach ( array_merge( array( $a1, $a2, $co, $img, $txt, $page ), array_values( $j ) ) as $id ) {
	wp_delete_post( (int) $id, true );
}
if ( $t = get_term_by( 'name', "{$tag}tag", 'wcb_tag' ) ) {
	wp_delete_term( $t->term_id, 'wcb_tag' );
}
array_map( 'wp_delete_user', array( $emp, $emp2, $cand ) );
echo "{$pass} passed, {$fail} failed\n";
if ( $fail ) {
	exit( 1 );
}
