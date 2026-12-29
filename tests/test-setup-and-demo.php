<?php
/**
 * Setup and demo content through the abilities run route: the owner's choices
 * stay, the demo is quiet, comes once, and leaves nothing behind.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-setup-and-demo.php
 *
 * Run it on a throwaway site: it removes the demo. It rolls back at the end, but
 * that is a second safety, not a reason to run it on a shared one.
 *
 * @package WP_Career_Board
 */

// phpcs:disable
use WCB\Admin\Settings;
use WCB\Demo\SampleData;

global $wpdb;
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
$run = static function ( string $name, array $input = array() ) {
	$name   = "career-board/{$name}";
	$a      = wp_get_ability( $name )->get_meta_item( 'annotations' );
	$method = $a['readonly'] ? 'GET' : ( $a['destructive'] && $a['idempotent'] ? 'DELETE' : 'POST' );
	$r      = new WP_REST_Request( $method, "/wp-abilities/v1/abilities/{$name}/run" );
	if ( 'POST' === $method ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
	} elseif ( $input ) {
		$r->set_query_params( array( 'input' => array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? 'true' : 'false' ) : (string) $v, $input ) ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};
$count = static function () use ( $wpdb ): array {
	$out = array();
	foreach ( array( 'wcb_job', 'wcb_company', 'wcb_application', 'wcb_resume', 'attachment', 'page' ) as $type ) {
		$out[ $type ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $type ) );
	}
	$out['terms'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE 'wcb_%'" );
	return $out;
};
$files = static fn(): int => count( (array) glob( wp_upload_dir()['path'] . '/*' ) );

$undo = require __DIR__ . '/rollback.php';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
wp_set_current_user( $admin );

$mails = 0;
add_filter( 'pre_wp_mail', static function ( $v ) use ( &$mails ) { if ( null === $v ) { ++$mails; } return true; }, PHP_INT_MAX - 1 );
$fired = array();
foreach ( array( 'wcb_job_created', 'wcb_application_submitted', 'wcb_job_approved', 'bp_activity_add', 'wcbp_resume_published' ) as $hook ) {
	add_action( $hook, static function () use ( &$fired, $hook ) { $fired[] = $hook; } );
}

// 1. Describe.
list( $code, $about ) = $run( 'describe' );
$ok( 200 === $code && array( 'hire' ) === $about['does'] && WCB_VERSION === $about['version'], 'describe answers, got ' . $code . wp_json_encode( $about ) );
$ok( array( 'companies', 'jobs', 'applications' ) === array_slice( array_column( $about['demo_kinds'], 'id' ), 0, 3 ), 'describe lists the demo kinds' );
$sections = array_unique( array_column( \WCB\Admin\SettingsCatalog::fields(), 'section' ) );
$ok( count( $sections ) === count( $about['settings_sections'] ) && ! array_filter( $about['settings_sections'], static fn( $s ) => $s['id'] === $s['label'] ), 'every settings section has a label: ' . wp_json_encode( $about['settings_sections'] ) );

// 2. Setup.
// Pages the site already has count as found, so put them away (rolled back at the end).
$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'trash' WHERE post_type = 'page'" );
wp_cache_flush();
$draft = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'My own jobs page' ) );
$s     = get_option( 'wcb_settings', array() );
$s['jobs_archive_page'] = $draft;
$s['company_archive_page'] = 0;
update_option( 'wcb_settings', $s );
delete_option( 'wcb_setup_complete' );
$before = $count();
list( $code, $state ) = $run( 'get-setup-state' );
$ok( 200 === $code && false === $state['complete'] && count( $state['steps'] ) >= 5, 'the state says setup is not complete' );
$pages = $state['steps'][ array_search( 'pages', array_column( $state['steps'], 'id' ), true ) ];
$ok( ! $pages['done'] && count( $pages['missing'] ) >= 2 && '' !== $pages['where'], 'the pages step names what is missing' );
list( $code, $r ) = $run( 'run-setup', array( 'dry_run' => true ) );
$ok( 200 === $code && $r['done'] && $before === $count() && ! get_option( 'wcb_setup_complete' ), 'a dry run changes nothing' );
list( $code, $r ) = $run( 'run-setup' );
$ok( 200 === $code && 'draft' === get_post_status( $draft ) && $draft === (int) ( get_option( 'wcb_settings' )['jobs_archive_page'] ?? 0 ), 'the page the owner chose stays, also as a draft' );
$ok( ! empty( $r['notes'] ) && str_contains( $r['notes'][0], 'My own jobs page' ), 'and the answer says so' );
$ok( isset( $r['pages']['company_archive_page'] ) && 'publish' === get_post_status( $r['pages']['company_archive_page'] ), 'the missing page is created: ' . wp_json_encode( $r['pages'] ) );
$ok( (bool) get_option( 'wcb_setup_complete' ), 'setup is marked finished' );
$after = $count();
list( , $r ) = $run( 'run-setup' );
$ok( array() === $r['done'] && $after === $count(), 'a second run does nothing' );

// 3. Demo. Clear what is here first (rolled back at the end).
SampleData::remove();
$clean = $count();
$disk  = $files();
$own   = wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => 'My real company', 'post_name' => 'roastworks', 'meta_input' => array( '_wcb_website' => 'https://real.example.com' ) ) );
$people = array();
for ( $i = 0; $i < 6; $i++ ) {
	$people[] = wp_insert_user( array( 'user_login' => 'wcb_demo_' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'demo' . wp_rand() . '@example.test', 'role' => 'wcb_candidate' ) );
}
$fired = array();
$mails = 0;

list( $code ) = $run( 'seed-demo', array( 'kinds' => array( 'boats' => 2 ) ) );
$ok( 400 === $code, 'an unknown kind is refused' );
list( , $r ) = $run( 'seed-demo', array( 'kinds' => array( 'applications' => 4 ) ) );
$ok( null === $r['next_step'] && ! SampleData::state()['present'], 'nothing to create does not count as installed' );
list( $code ) = $run( 'seed-demo', array( 'people' => array( 99999999 ) ) );
$ok( 400 === $code, 'an unknown person is refused' );
list( $code ) = $run( 'seed-demo', array( 'start_date' => 'tomorrow' ) );
$ok( 400 === $code, 'a date in words is refused' );
list( $code ) = $run( 'seed-demo', array( 'start_date' => '2026-13-45' ) );
$ok( 400 === $code, 'a day that does not exist is refused' );
foreach ( array( '99', '2', '20' ) as $step ) {
	list( $code ) = $run( 'seed-demo', array( 'kinds' => array( 'jobs' => 30 ), 'step' => $step ) );
	$ok( 400 === $code && ! SampleData::state()['present'] && ! get_option( 'wcb_sample_data_installed' ), "step {$step} without a running seed is refused, got {$code}" );
}
list( $code, $r ) = $run( 'seed-demo', array( 'dry_run' => true ) );
$ok( 200 === $code && array( 'companies' => 3, 'jobs' => 8, 'applications' => 12 ) === $r['counts'], 'the default is 3 companies, 8 jobs and 12 applications: ' . wp_json_encode( $r ) );

// Without people the demo makes its own members, and takes only those away.
$users = static fn(): int => (int) count_users()['total_users'];
$had   = $users();
SampleData::seed_all();
$own_people = (array) get_option( 'wcb_sample_data_ids' )['people'];
$ok( 6 === count( $own_people ) && $had + 6 === $users(), 'six members are made' );
$ok( ! array_filter( $own_people, static fn( $id ) => ! str_contains( (string) get_avatar_url( $id ), 'assets/demo/people/' ) ), 'each with a picture' );
$ok( 12 === SampleData::state()['counts']['applications'], 'they apply' );
$ok( ! array_filter( array_merge( ...array_values( array_intersect_key( (array) get_option( 'wcb_sample_data_ids' ), array_flip( array( 'companies', 'jobs', 'applications' ) ) ) ) ), static fn( $id ) => ! in_array( (int) get_post_field( 'post_author', $id ), $own_people, true ) ), 'and everything belongs to them' );
SampleData::remove();
$ok( $had === $users(), 'removing takes them away again' );

$input = array( 'kinds' => array( 'companies' => 6, 'jobs' => 30, 'applications' => 25 ), 'people' => $people, 'profile' => array( 'business' => 'software for hospitals' ) );
$steps = 0;
$ids   = array();
$slow  = 0;
$step  = '';
do {
	$t = microtime( true );
	list( $code, $r ) = $run( 'seed-demo', $input + array( 'step' => $step ) );
	$slow = max( $slow, microtime( true ) - $t );
	$ok( 200 === $code, "step '{$step}' answers 200, got {$code} " . ( 200 === $code ? '' : wp_json_encode( $r ) ) );
	$ids  = array_merge_recursive( $ids, $r['created'] ?? array() );
	$step = $r['next_step'] ?? null;
	if ( 1 === ++$steps ) {
		list( , $mid ) = $run( 'get-demo-state' );
		$ok( $mid['present'] && ! $mid['complete'], 'halfway the state is present, not complete' );
	}
} while ( null !== $step && $steps < 20 );
$ok( $steps > 1 && $slow < 15, "in {$steps} steps, the slowest " . round( $slow, 1 ) . ' s' );
$ok( 30 === count( $ids['jobs'] ) && 25 === count( $ids['applications'] ), 'the counts asked for are made: ' . wp_json_encode( array_map( 'count', $ids ) ) );
$ok( ! in_array( $own, $ids['companies'], true ) && ! SampleData::is_sample( $own ), "the owner's company with the same address is not adopted" );
$ok( ! array_filter( $ids['companies'], static fn( $id ) => ! has_post_thumbnail( $id ) ), 'every demo company has a logo' );
$ok( ! array_filter( array_merge( ...array_values( $ids ) ), static fn( $id ) => strtotime( get_post( $id )->post_date_gmt . ' UTC' ) > time() || 'publish' !== get_post_status( $id ) ), 'everything is published and nothing is dated ahead' );
$ok( ! array_filter( $ids['jobs'], static fn( $id ) => get_post_meta( $id, '_wcb_deadline', true ) <= gmdate( 'Y-m-d' ) || strtotime( get_post( $id )->post_date_gmt . ' UTC' ) < time() - 92 * DAY_IN_SECONDS ), 'jobs are from the last 90 days and still open' );
$ok( ! array_filter( $ids['jobs'], static fn( $id ) => ! get_post_meta( $id, '_wcb_company_id', true ) || is_wp_error( wp_get_post_terms( $id, 'wcb_category' ) ) || ! wp_get_post_terms( $id, 'wcb_category' ) ), 'every job has a company and a category' );
$pairs = array_map( static fn( $id ) => get_post_meta( $id, '_wcb_candidate_id', true ) . ':' . get_post_meta( $id, '_wcb_job_id', true ), $ids['applications'] );
$ok( $pairs === array_unique( $pairs ), 'nobody applies to a job twice' );
$ok( ! array_filter( $ids['applications'], static fn( $id ) => (int) get_post_field( 'post_author', $id ) === (int) get_post_field( 'post_author', (int) get_post_meta( $id, '_wcb_job_id', true ) ) ), 'nobody applies to their own job' );
$ok( ! array_filter( $ids['applications'], static fn( $id ) => str_contains( get_post_meta( $id, '_wcb_cover_letter', true ), '{' ) ), 'cover letters name the job' );
if ( class_exists( '\WCB\Pro\Modules\Pipeline\PipelineModule' ) ) {
	$ok( ! array_filter( $ids['applications'], static fn( $id ) => ! get_post_meta( $id, '_wcb_stage_id', true ) ), 'with Pro every application has a pipeline stage' );
}
$ok( 0 === $mails, "no email is sent, {$mails} were" );
$ok( array() === $fired, 'nothing is announced: ' . wp_json_encode( array_count_values( $fired ) ) );

$full = $count();
list( , $r ) = $run( 'seed-demo', $input );
$ok( $full === $count() && null === $r['next_step'] && ! empty( $r['notes'] ), 'a second run adds nothing and says so' );
list( , $state ) = $run( 'get-demo-state' );
$ok( $state['present'] && $state['complete'] && 30 === $state['counts']['jobs'] && '' !== $state['build_id'], 'the state counts the demo' );

list( $code ) = $run( 'remove-demo' );
$ok( 400 === $code && $full === $count(), 'removing needs confirm' );
list( $code, $r ) = $run( 'remove-demo', array( 'confirm' => true ) );
$ok( 200 === $code && 30 === $r['jobs'] && 25 === $r['applications'], 'removing answers with counts: ' . $code . wp_json_encode( $r ) );
$ok( 0 === $mails, "nobody is told a job is gone, {$mails} mails" );
$ok( 'publish' === get_post_status( $own ), "the owner's company is still there" );
wp_delete_post( $own, true );
$ok( $clean === $count(), 'the site is as it was: ' . wp_json_encode( $clean ) . ' now ' . wp_json_encode( $count() ) );
$ok( $disk === $files(), "no logo file is left, {$disk} before, " . $files() . ' after' );
$ok( ! array_filter( $people, static fn( $id ) => get_user_meta( $id, '_wcb_company_id', true ) ), 'no member is linked to a removed company' );
list( , $state ) = $run( 'get-demo-state' );
$ok( ! $state['present'] && '' === $state['build_id'], 'the state says it is gone' );

$undo();
wp_cache_flush();
echo "{$pass} passed, {$fail} failed\n";
if ( $fail && defined( 'WP_CLI' ) ) {
	WP_CLI::halt( 1 );
}
