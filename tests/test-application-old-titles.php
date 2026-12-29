<?php
/**
 * Applications titled with ids before 1.9.0 show names; the stored title stays (1.9.1).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-application-old-titles.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};

require_once ABSPATH . 'wp-admin/includes/user.php';
$slug = 'old-title-' . strtolower( wp_generate_password( 6, false, false ) );
$user = (int) wp_insert_user( array( 'user_login' => $slug, 'user_pass' => wp_generate_password(), 'user_email' => $slug . '@example.test', 'display_name' => 'Mina Park', 'role' => 'wcb_candidate' ) );
$job  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => 'Mender & rigger <3' ) );
$apps = array();
$app  = static function ( string $title, int $candidate, string $guest = '' ) use ( $job, &$apps ): int {
	$id     = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => $title, 'post_author' => $candidate ) );
	$apps[] = $id;
	update_post_meta( $id, '_wcb_job_id', $job );
	update_post_meta( $id, '_wcb_candidate_id', $candidate );
	update_post_meta( $id, '_wcb_guest_name', $guest );
	return $id;
};
$box   = static fn( int $id ): string => html_entity_decode( get_post( $id, OBJECT, 'edit' )->post_title, ENT_QUOTES ); // What the wp-admin title box shows.
$shown = static fn( int $id ): string => html_entity_decode( get_the_title( $id ), ENT_QUOTES );

$member = $app( "Application: User {$user} → Job {$job}", $user );
$guest  = $app( "Application: Corin Ashby → Job {$job}", 0, 'Corin Ashby' );
$german = $app( "Bewerbung: Benutzer {$user} → Job {$job}", $user );
$new    = $app( 'Application: Mina Park for Mender', $user );
$own    = $app( 'Reviewed → keep', $user );

$ok( 'Application: Mina Park for Mender & rigger <3' === $box( $member ), 'title box, member: ' . $box( $member ) );
$ok( 'Application: Corin Ashby for Mender & rigger <3' === $box( $guest ), 'title box, guest: ' . $box( $guest ) );
$ok( 'Application: Mina Park for Mender & rigger <3' === $shown( $member ) && ! str_contains( get_the_title( $member ), '<' ), 'printed title, escaped: ' . get_the_title( $member ) );
$ok( 'Application: Mina Park for Mender & rigger <3' === $box( $german ), 'an old title in another language too' );
$ok( 'Application: Mina Park for Mender' === $box( $new ) && 'Reviewed → keep' === $box( $own ) && 'Reviewed → keep' === $shown( $own ), 'a new title and one an owner typed read as stored' );
$ok( "Application: User {$user} → Job {$job}" === get_post( $member )->post_title, 'the stored title is untouched' );
$ok( 'Application → Job 1' === apply_filters( 'the_title', 'Application → Job 1' ), 'a title filtered without a post is left alone' );

wp_delete_post( $job, true );
delete_post_meta( $guest, '_wcb_job_title_snapshot' );
$ok( "Application: Corin Ashby → Job {$job}" === $box( $guest ), 'a deleted job that left no name: the title as stored' );
update_post_meta( $guest, '_wcb_job_title_snapshot', 'Mender' );
$ok( 'Application: Corin Ashby for Mender' === $box( $guest ), 'a deleted job reads by the name it had' );

foreach ( $apps as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_user( $user );

WP_CLI::log( "{$pass} passed, {$fail} failed" );
exit( $fail ? 1 : 0 );
