<?php
/**
 * Every ability row: complete, administrators only, and true to its schema.
 * Then each job, company and application action is run for real, over the REST
 * run route, on records this test makes and removes.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities.php
 *
 * @package WP_Career_Board
 */

// phpcs:disable
use WCB\Core\Abilities;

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
add_filter( 'pre_wp_mail', '__return_true' );
$notices = array();
add_action( 'doing_it_wrong_run', static function ( $f, $m ) use ( &$notices ) { $notices[] = "$f: $m"; }, 10, 2 );

$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$sub   = wp_insert_user( array( 'user_login' => 'wcb_ab_' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'ab' . wp_rand() . '@example.test', 'role' => 'subscriber' ) );
$emp   = wp_insert_user( array( 'user_login' => 'wcb_ae_' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'ae' . wp_rand() . '@example.test', 'role' => 'wcb_employer' ) );
wp_set_current_user( $admin );

// How a client calls an ability: the run route, with the method its annotations give.
$run = static function ( string $name, array $input = array() ) {
	$a      = wp_get_ability( $name )->get_meta_item( 'annotations' );
	$method = $a['readonly'] ? 'GET' : ( $a['destructive'] && $a['idempotent'] ? 'DELETE' : 'POST' );
	$r      = new WP_REST_Request( $method, "/wp-abilities/v1/abilities/{$name}/run" );
	if ( 'POST' === $method ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
	} elseif ( $input ) {
		// A query string carries text only.
		$r->set_query_params( array( 'input' => array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? 'true' : 'false' ) : ( is_array( $v ) ? $v : (string) $v ), $input ) ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};

// 1. The table.
$ours = array_filter( wp_get_abilities(), static fn( $a ) => str_starts_with( $a->get_name(), 'career-board/' ) );
$ok( count( $ours ) === count( Abilities::rows() ) && count( $ours ) >= 16, 'every row is registered' );
$ok( ! array_filter( wp_get_abilities(), static fn( $a ) => str_starts_with( $a->get_name(), 'wcb/' ) ), 'no permission is registered as an ability' );
foreach ( $ours as $name => $a ) {
	$an = (array) $a->get_meta_item( 'annotations' );
	foreach ( array( 'readonly', 'destructive', 'idempotent', 'open_world' ) as $k ) {
		$ok( isset( $an[ $k ] ) && is_bool( $an[ $k ] ), "{$name} states {$k}" );
	}
	$ok( true === $a->get_meta_item( 'public' ), "{$name} is public" );
	$in = $a->get_input_schema();
	$ok( 'object' === $in['type'] && false === $in['additionalProperties'], "{$name} refuses unknown input" );
	$ok( ! empty( $in['required'] ) || array() === $in['default'], "{$name} runs without input when none is required" );
	$ok( ! empty( $a->get_output_schema()['properties'] ), "{$name} describes its output" );
	$ok( ! $an['destructive'] || in_array( 'confirm', $in['required'] ?? array(), true ) || isset( $in['properties']['dry_run'] ), "{$name} asks for confirm" );
	$ok( 'career-board' === $a->get_category(), "{$name} is in our category" );
	foreach ( array( 0, $sub, $emp ) as $uid ) {
		wp_set_current_user( $uid );
		$ok( true !== $a->check_permissions( array() ), "{$name} refuses user {$uid}" );
	}
	wp_set_current_user( $admin );
	$ok( true === $a->check_permissions( array() ), "{$name} allows an administrator" );
	list( $code ) = $run( $name, array( 'nonsense' => 1 ) + array( 'confirm' => true ) );
	$ok( 400 === $code, "{$name} answers 400 to unknown input, got {$code}" );
}

// 2. Real runs on records made here.
$co = wp_insert_post( array( 'post_type' => 'wcb_company', 'post_title' => 'Harbour Street Bakery', 'post_status' => 'publish', 'post_author' => $emp ) );
list( $c, $d ) = $run( 'career-board/create-job', array( 'title' => 'Pastry Chef', 'description' => '<p>Laminate dough.</p>', 'status' => 'publish', 'company_id' => $co, 'salary_min' => 30000, 'salary_max' => 36000, 'salary_currency' => 'EUR', 'salary_type' => 'yearly' ) );
$ok( in_array( $c, array( 200, 201 ), true ), "create-job {$c} " . wp_json_encode( $d ) );
$job = (int) ( $d['id'] ?? 0 );
list( $c, $d ) = $run( 'career-board/list-jobs', array( 'search' => 'Pastry Chef', 'per_page' => 5 ) );
$ok( 200 === $c && in_array( $job, array_column( $d['jobs'] ?? array(), 'id' ), true ), "list-jobs finds it {$c}" );
list( $c, $d ) = $run( 'career-board/get-job', array( 'id' => $job ) );
$ok( 200 === $c && 'Pastry Chef' === $d['title'], "get-job {$c}" );
list( $c ) = $run( 'career-board/get-job', array( 'id' => 999999999 ) );
$ok( 404 === $c, "get-job on a missing job is 404, got {$c}" );
list( $c, $d ) = $run( 'career-board/update-job', array( 'id' => $job, 'title' => 'Head Pastry Chef' ) );
$ok( 400 === $c && 'Pastry Chef' === get_the_title( $job ), "update-job without confirm changes nothing, got {$c}" );
list( $c, $d ) = $run( 'career-board/update-job', array( 'id' => $job, 'title' => 'Head Pastry Chef', 'remote' => false, 'confirm' => true ) );
$ok( 200 === $c && 'Head Pastry Chef' === get_the_title( $job ) && 'Pastry Chef' === ( $d['previous']['title'] ?? '' ), "update-job {$c} " . wp_json_encode( $d['previous'] ?? $d ) );
list( $c, $d ) = $run( 'career-board/reject-job', array( 'id' => $job, 'reason' => 'Add the shift times.', 'confirm' => true ) );
$ok( 200 === $c && 'publish' !== get_post_status( $job ), "reject-job {$c}" );
list( $c, $d ) = $run( 'career-board/approve-job', array( 'id' => $job ) );
$ok( 200 === $c && 'publish' === get_post_status( $job ), "approve-job {$c} " . wp_json_encode( $d ) );
list( $c, $d ) = $run( 'career-board/resolve-job-flag', array( 'id' => $job, 'action' => 'dismiss', 'confirm' => true ) );
$ok( 200 === $c, "resolve-job-flag {$c} " . wp_json_encode( $d ) );

$app = wp_insert_post( array( 'post_type' => 'wcb_application', 'post_title' => 'Application', 'post_status' => 'publish', 'post_author' => $sub ) );
foreach ( array( '_wcb_job_id' => $job, '_wcb_candidate_id' => $sub, '_wcb_status' => 'submitted' ) as $k => $v ) {
	update_post_meta( $app, $k, $v );
}
list( $c, $d ) = $run( 'career-board/list-applications', array( 'id' => $job ) );
$ok( 200 === $c && 1 === $d['total'] && ! array_key_exists( 'resume_url', $d['applications'][0] ), "list-applications {$c} " . wp_json_encode( $d ) );
list( $c, $d ) = $run( 'career-board/get-application', array( 'id' => $app ) );
$ok( 200 === $c && ! array_key_exists( 'resume_file_url', $d ), "get-application {$c} " . wp_json_encode( $d ) );
list( $c, $d ) = $run( 'career-board/update-application-status', array( 'id' => $app, 'status' => 'shortlisted', 'note' => 'Good portfolio', 'confirm' => true ) );
$ok( 200 === $c && true === $d['changed'] && 'submitted' === ( $d['previous']['status'] ?? '' ), "update-application-status {$c} " . wp_json_encode( $d ) );

list( $c, $d ) = $run( 'career-board/list-companies', array( 'search' => 'Harbour Street' ) );
$ok( 200 === $c, "list-companies {$c} " . wp_json_encode( $d['message'] ?? '' ) );
list( $c, $d ) = $run( 'career-board/get-company', array( 'id' => $co ) );
$ok( 200 === $c && 'Harbour Street Bakery' === $d['name'], "get-company {$c}" );
list( $c, $d ) = $run( 'career-board/update-company', array( 'id' => $co, 'tagline' => 'Bread by seven', 'confirm' => true ) );
$ok( 200 === $c && 'Bread by seven' === get_post_meta( $co, '_wcb_tagline', true ) && '' === ( $d['previous']['tagline'] ?? null ), "update-company {$c} " . wp_json_encode( $d ) );
list( $c, $d ) = $run( 'career-board/set-company-trust', array( 'id' => $co, 'trust_level' => 'verified', 'confirm' => true ) );
$ok( 200 === $c && 'verified' === get_post_meta( $co, '_wcb_trust_level', true ) && 'new' === ( $d['previous']['trust_level'] ?? null ), "set-company-trust {$c} " . wp_json_encode( $d ) );
list( $c ) = $run( 'career-board/set-company-trust', array( 'id' => $co, 'trust_level' => 'gold', 'confirm' => true ) );
$ok( 400 === $c && 'verified' === get_post_meta( $co, '_wcb_trust_level', true ), "a made-up trust level is refused, got {$c}" );
list( $c, $d ) = $run( 'career-board/delete-job', array( 'id' => $job, 'confirm' => true ) );
$ok( 200 === $c && 'trash' === get_post_status( $job ), "delete-job {$c} " . wp_json_encode( $d ) );
list( $c, $d ) = $run( 'career-board/delete-company', array( 'id' => $co, 'confirm' => true ) );
$ok( 200 === $c && 'trash' === get_post_status( $co ), "delete-company {$c} " . wp_json_encode( $d ) );

$ok( array() === $notices, 'no WordPress notice: ' . implode( ' | ', array_unique( $notices ) ) );
list( , $d ) = $run( 'career-board/get-application', array( 'id' => $app ) );
$ok( str_contains( wp_json_encode( $d['status_history'] ?? array() ), 'Good portfolio' ), 'the note can be read back' );
list( $c ) = $run( 'career-board/list-applications', array( 'id' => 999999999 ) );
$ok( 404 === $c, "applications of a missing job: 404, got {$c}" );

// A job is created with the status that was asked for.
$made = array();
foreach ( array( 'draft' => 'draft', 'closed' => 'wcb_closed', 'publish' => 'publish' ) as $asked => $stored ) {
	list( $c, $d ) = $run( 'career-board/create-job', array( 'title' => "Status {$asked}", 'description' => 'x', 'status' => $asked ) );
	$made[] = (int) ( $d['id'] ?? 0 );
	$ok( $asked === ( $d['status'] ?? '' ) && get_post_status( end( $made ) ) === $stored, "create-job {$asked}: {$c} answers " . ( $d['status'] ?? '' ) . ', stored ' . get_post_status( end( $made ) ) );
}
wp_set_current_user( $emp );
$r = new WP_REST_Request( 'POST', '/wcb/v1/jobs' );
$r->set_body_params( array( 'title' => 'Employer draft', 'status' => 'draft' ) );
$ok( 403 === rest_do_request( $r )->get_status(), 'an employer asking for a draft is told no, not published' );
wp_set_current_user( $admin );
array_map( static fn( $id ) => wp_delete_post( $id, true ), array_filter( $made ) );
list( $c ) = $run( 'career-board/update-company', array( 'id' => $co, 'size' => 'huge', 'confirm' => true ) );
$ok( 400 === $c, "a company size that does not exist is refused, got {$c}" );

// Every input says what it is.
foreach ( $ours as $name => $a ) {
	foreach ( $a->get_input_schema()['properties'] as $key => $schema ) {
		$ok( ! empty( $schema['description'] ), "{$name} describes {$key}" );
	}
}

// 3. Settings. The stored option is put back at the end.
$saved = get_option( 'wcb_settings' );
list( $s, $d ) = $run( 'career-board/get-settings', array( 'search' => 'jobs per page' ) );
$ok( 200 === $s && 'jobs_per_page' === ( $d['settings'][0]['id'] ?? '' ), "get-settings finds one ({$s})" );
list( $s, $d ) = $run( 'career-board/get-settings' );
$ok( 200 === $s && $d['total'] > 100, "get-settings lists all ({$s})" );
$ok( ! array_diff( array_keys( WCB\Admin\SettingsSchema::fields() ), array_column( $d['settings'], 'id' ), array( 'emails' ) ), 'no stored setting is missing from the list' );
$now = $d['settings'][ array_search( 'jobs_per_page', array_column( $d['settings'], 'id' ), true ) ]['value'];
$new = 24 === $now ? 36 : 24;
list( $s, $d ) = $run( 'career-board/update-settings', array( 'settings' => array( 'jobs_per_page' => $new ), 'dry_run' => true ) );
$ok( 200 === $s && $new === $d['changed'][0]['new'] && $saved === get_option( 'wcb_settings' ), 'a dry run saves nothing' );
list( $s ) = $run( 'career-board/update-settings', array( 'settings' => array( 'jobs_per_page' => $new, 'salary_currency' => 'ZZZ' ) ) );
$ok( 400 === $s && $saved === get_option( 'wcb_settings' ), "one bad value: 400 and nothing saved ({$s})" );
list( $s, $d ) = $run( 'career-board/update-settings', array( 'settings' => array( 'jobs_per_page' => $new ) ) );
$ok( 200 === $s && $now === $d['changed'][0]['old'] && $new === WCB\Admin\Settings::int( 'jobs_per_page' ), "update-settings saves and returns the old value ({$s})" );
list( $s, $d ) = $run( 'career-board/update-settings', array( 'settings' => array( 'jobs_per_page' => $new ) ) );
$ok( 200 === $s && array() === $d['changed'], 'the same value again changes nothing' );
$was  = WCB\Admin\Settings::bool( 'auto_publish_jobs' );
$open = array( 'settings' => array( 'auto_publish_jobs' => ! $was ) );
list( $s, $d ) = $run( 'career-board/update-settings', $open );
$ok( 400 === $s && $was === WCB\Admin\Settings::bool( 'auto_publish_jobs' ), "a setting that opens the site needs confirm ({$s})" );
list( $s ) = $run( 'career-board/update-settings', $open + array( 'dry_run' => true ) );
$ok( 200 === $s && $was === WCB\Admin\Settings::bool( 'auto_publish_jobs' ), "its dry run does not ({$s})" );
list( $s ) = $run( 'career-board/update-settings', $open + array( 'confirm' => true ) );
$ok( 200 === $s && $was !== WCB\Admin\Settings::bool( 'auto_publish_jobs' ), "with confirm it is saved ({$s})" );
list( $s ) = $run( 'career-board/update-settings', array( 'settings' => array() ) );
$ok( 400 === $s, "no settings: 400 ({$s})" );
foreach ( array_filter( WCB\Admin\SettingsCatalog::fields(), static fn( $f ) => isset( $f['min'], $f['max'] ) ) as $id => $f ) {
	foreach ( array( $f['min'] - 1, $f['max'] + 1 ) as $bad ) {
		list( $s ) = $run( 'career-board/update-settings', array( 'settings' => array( $id => $bad ), 'confirm' => true ) );
		$ok( 400 === $s, "{$id} refuses {$bad} ({$s})" );
	}
}
false === $saved ? delete_option( 'wcb_settings' ) : update_option( 'wcb_settings', $saved );

foreach ( array_filter( array( $app, $job, $co ) ) as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $sub );
wp_delete_user( $emp );
echo "{$pass} passed, {$fail} failed\n";
if ( $fail ) {
	exit( 1 );
}
