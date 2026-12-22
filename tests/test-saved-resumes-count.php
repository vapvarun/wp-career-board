<?php
/**
 * The saved resumes badge and the saved resumes list hold the same resumes, at a flat cost.
 *
 * Run: wp eval-file tests/test-saved-resumes-count.php (needs Pro, which registers wcb_resume)
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! post_type_exists( 'wcb_resume' ) ) {
	return;
}

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};

$wcb_posts = array();
$wcb_users = array();
$wcb_user  = static function ( string $role ) use ( &$wcb_users ): int {
	$id          = (int) wp_insert_user( array( 'user_login' => 'qa_saved_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	$wcb_users[] = $id;
	return $id;
};
$wcb_post  = static function ( string $type, int $author, array $meta = array() ) use ( &$wcb_posts ): int {
	$id          = (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_author' => $author, 'post_title' => 'Saved probe ' . wp_rand(), 'meta_input' => $meta ) );
	$wcb_posts[] = $id;
	return $id;
};

$wcb_boss = $wcb_user( 'wcb_employer' );
$wcb_job  = $wcb_post( 'wcb_job', $wcb_boss );
$wcb_save = static function ( string $public = '1' ) use ( $wcb_user, $wcb_post, $wcb_boss ): array {
	$person = $wcb_user( 'wcb_candidate' );
	$resume = $wcb_post( 'wcb_resume', $person, array( '_wcb_resume_public' => $public ) );
	add_user_meta( $wcb_boss, '_wcb_resume_bookmark', $resume );
	return array( $person, $resume );
};
$wcb_block = static function ( int $by, int $whom, bool $on ): void {
	$on ? add_user_meta( $by, '_wcb_blocked', $whom ) : delete_user_meta( $by, '_wcb_blocked', $whom );
	$cache = new ReflectionProperty( \WCB\Core\Blocks::class, 'cache' );
	$cache->setValue( null, array() );
};
$wcb_list  = static fn (): array => array_map( 'intval', array_column( rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/candidates/' . $wcb_boss . '/saved-resumes' ) )->get_data()['items'], 'id' ) );
$wcb_badge = static function (): int {
	do_blocks( '<!-- wp:wp-career-board/employer-dashboard /-->' );
	return (int) wp_interactivity_state( 'wcb-employer-dashboard' )['savedResumesCount'];
};
$wcb_same  = static function ( int $want, string $label ) use ( $wcb_list, $wcb_badge, $wcb_chk ): void {
	$list  = count( $wcb_list() );
	$badge = $wcb_badge();
	$wcb_chk( $want === $list && $want === $badge, "{$label}: badge {$badge}, list {$list}, expected {$want}" );
};
wp_set_current_user( $wcb_boss );

list( , $wcb_first )         = $wcb_save();
list( $wcb_ann, $wcb_annr )  = $wcb_save();
list( $wcb_bob, $wcb_bobr )  = $wcb_save();
list( , $wcb_last )          = $wcb_save();
$wcb_same( 4, 'four public resumes' );
$wcb_chk( array( $wcb_first, $wcb_annr, $wcb_bobr, $wcb_last ) === $wcb_list(), 'the order they were saved in is kept' );
add_user_meta( $wcb_boss, '_wcb_resume_bookmark', $wcb_job );
$wcb_same( 4, 'a saved entry that is not a resume' );

wp_trash_post( $wcb_last );
$wcb_same( 3, 'one in the bin' );
$wcb_block( $wcb_boss, $wcb_ann, true );
$wcb_same( 2, 'the employer blocked one' );
$wcb_block( $wcb_boss, $wcb_ann, false );
$wcb_block( $wcb_ann, $wcb_boss, true );
$wcb_same( 2, 'one blocked the employer' );
$wcb_block( $wcb_ann, $wcb_boss, false );
update_post_meta( $wcb_annr, \WCB\Modules\Moderation\HiddenContent::META_BY, 'suspended' );
$wcb_same( 2, 'one taken down by moderation' );
delete_post_meta( $wcb_annr, \WCB\Modules\Moderation\HiddenContent::META_BY );

update_post_meta( $wcb_bobr, '_wcb_resume_public', '0' );
$wcb_same( 2, 'one made private' );
$wcb_app = $wcb_post( 'wcb_application', $wcb_bob, array( '_wcb_job_id' => $wcb_job, '_wcb_candidate_id' => $wcb_bob, '_wcb_status' => 'submitted' ) );
$wcb_same( 3, 'private, but they applied to this employer' );
update_post_meta( $wcb_app, '_wcb_status', 'withdrawn' );
$wcb_same( 2, 'they withdrew' );
update_post_meta( $wcb_bobr, '_wcb_resume_public', '1' );
$wcb_same( 3, 'public again' );

/* Private saves only: the costly path. Every run starts with an empty cache. */
$wcb_cost = static function () use ( $wpdb, $wcb_boss ): int {
	wp_cache_flush();
	wp_get_current_user()->has_cap( 'read' );
	get_user_meta( $wcb_boss, '_wcb_blocked' );
	$before = $wpdb->num_queries;
	\WCB\Core\Blocks::saved_ids( $wcb_boss, 'wcb_resume' );
	return $wpdb->num_queries - $before;
};
for ( $i = 0; $i < 5; $i++ ) {
	$wcb_save( '0' );
}
$wcb_few = $wcb_cost();
for ( $i = 0; $i < 45; $i++ ) {
	$wcb_save( '0' );
}
$wcb_many = $wcb_cost();
$wcb_chk( $wcb_few > 0 && $wcb_many === $wcb_few, "same number of queries for 5 and 50 private saves ({$wcb_few}, {$wcb_many})" );

wp_set_current_user( 0 );
foreach ( $wcb_posts as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $wcb_users as $id ) {
	wp_delete_user( $id );
}

WP_CLI::log( "  Total: {$wcb_pass}+{$wcb_fail}  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Badge and list agree.' );
