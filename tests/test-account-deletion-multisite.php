<?php
/**
 * Account deletion on a network: leaving one site erases only that site's Career Board data and keeps the
 * account; leaving the last site, or a network delete, closes it.
 *
 * Run on a multisite install: wp eval-file tests/test-account-deletion-multisite.php
 *
 * @package WP_Career_Board
 */

use WCB\Modules\Account\AccountDeletionService as Service;

if ( ! is_multisite() ) {
	WP_CLI::log( 'SKIP: not a multisite install.' );
	return;
}
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
add_filter( 'pre_wp_mail', '__return_true' );
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';

$tag   = 'ms' . strtolower( wp_generate_password( 6, false, false ) );
$sites = array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 2 ) ) );
if ( count( $sites ) < 2 ) {
	WP_CLI::error( 'Needs two sites on the network.' );
}
list( $one, $two ) = $sites;

// Runs the member's job on a site until its state is gone.
$drain = static function ( int $uid, int $blog ): void {
	switch_to_blog( $blog );
	for ( $i = 0; $i < 100 && false !== get_option( 'wcb_erase_' . $uid ); $i++ ) {
		do_action( Service::ERASE_HOOK, $uid, $blog );
	}
	restore_current_blog();
};
// One application of the member's on a site, with a job of someone else's.
$apply = static function ( int $uid, int $blog, int $boss ) use ( $tag ): int {
	switch_to_blog( $blog );
	$job = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_author' => $boss ) );
	$app = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} app", 'post_author' => $uid ) );
	update_post_meta( $app, '_wcb_candidate_id', $uid );
	update_post_meta( $app, '_wcb_job_id', $job );
	restore_current_blog();
	return $app;
};
$author_on = static function ( int $blog, int $post ): int {
	switch_to_blog( $blog );
	clean_post_cache( $post );
	$author = get_post( $post ) ? (int) get_post_field( 'post_author', $post ) : -1;
	restore_current_blog();
	return $author;
};

$boss = (int) wpmu_create_user( "{$tag}boss", 'pw-' . $tag, "{$tag}boss@example.test" );
$uid  = (int) wpmu_create_user( "{$tag}member", 'pw-' . $tag, "{$tag}member@example.test" );
foreach ( array( $one, $two ) as $blog ) {
	add_user_to_blog( $blog, $uid, 'subscriber' );
	add_user_to_blog( $blog, $boss, 'subscriber' );
}
update_user_meta( $uid, '_wcb_headline', 'kept while the account lives' );
$app1 = $apply( $uid, $one, $boss );
$app2 = $apply( $uid, $two, $boss );

// 1. Leaving one of two sites: only that site's data, the account and its shared meta stay.
WP_CLI::log( '--- removed from one site ---' );
remove_user_from_blog( $uid, $two );
switch_to_blog( $two );
$state = get_option( 'wcb_erase_' . $uid );
restore_current_blog();
$ok( is_array( $state ) && ! empty( $state['site_only'] ), 'site two queues a job marked site only' );
$drain( $uid, $two );
clean_user_cache( $uid );
$ok( 0 === $author_on( $two, $app2 ), "site two's application is anonymised" );
$ok( $uid === $author_on( $one, $app1 ), "site one's application is untouched" );
$ok( (bool) get_userdata( $uid ) && 'kept while the account lives' === get_user_meta( $uid, '_wcb_headline', true ), 'the account and its network-wide meta stay' );

// 2. Leaving the last site closes the account's data there, meta included.
WP_CLI::log( '--- removed from the last site ---' );
remove_user_from_blog( $uid, $one );
switch_to_blog( $one );
$state = get_option( 'wcb_erase_' . $uid );
restore_current_blog();
$ok( is_array( $state ) && empty( $state['site_only'] ), 'the last site queues a closing job' );
$drain( $uid, $one );
clean_user_cache( $uid );
$ok( 0 === $author_on( $one, $app1 ) && '' === (string) get_user_meta( $uid, '_wcb_headline', true ), "site one's application is anonymised and the member's Career Board meta is gone" );

// 3. A network delete closes on every site, even while the member is still on two.
WP_CLI::log( '--- network delete ---' );
$net = (int) wpmu_create_user( "{$tag}net", 'pw-' . $tag, "{$tag}net@example.test" );
foreach ( array( $one, $two ) as $blog ) {
	add_user_to_blog( $blog, $net, 'subscriber' );
}
$n1 = $apply( $net, $one, $boss );
$n2 = $apply( $net, $two, $boss );
wpmu_delete_user( $net );
$closing = true;
foreach ( array( $one, $two ) as $blog ) {
	switch_to_blog( $blog );
	$state   = get_option( 'wcb_erase_' . $net );
	$closing = $closing && is_array( $state ) && empty( $state['site_only'] );
	restore_current_blog();
	$drain( $net, $blog );
}
$ok( $closing, 'both sites queue a closing job' );
$ok( ! get_userdata( $net ) && 0 === $author_on( $one, $n1 ) && 0 === $author_on( $two, $n2 ), 'the account is gone and both applications are anonymised' );

// 4. Their own deletion on one of two sites: that site's posts go, the account and its network-wide data stay.
WP_CLI::log( '--- self-delete on one of two sites ---' );
$self = (int) wpmu_create_user( "{$tag}self", 'pw-' . $tag, "{$tag}self@example.test" );
foreach ( array( $one, $two ) as $blog ) {
	add_user_to_blog( $blog, $self, 'subscriber' );
}
update_user_meta( $self, '_wcb_headline', 'kept while the account lives' );
$s1 = $apply( $self, $one, $boss );
$s2 = $apply( $self, $two, $boss );
switch_to_blog( $two );
$sjob = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} own job", 'post_author' => $self ) );
$srid = (int) wp_create_user_request( "{$tag}self@example.test", 'remove_personal_data', array( Service::APP_DELETE_FLAG => true, Service::REQUEST_USER_KEY => $self ), 'confirmed' );
Service::start_wait( $srid );
update_user_option( $self, Service::PAUSE_OPTION, time() - 1 );
restore_current_blog();
$drain( $self, $two );
clean_user_cache( $self );
switch_to_blog( $two );
$gone_here = ! is_user_member_of_blog( $self, $two ) && ! get_post( $sjob ) && ! get_post( $s2 ) && 'request-completed' === get_post_status( $srid ) && ! Service::is_paused( $self );
wp_delete_post( $srid, true );
restore_current_blog();
$ok( $gone_here, 'site two: the member is removed, their job and application are deleted, the request is completed, nothing stays paused' );
$ok( (bool) get_userdata( $self ) && 'kept while the account lives' === get_user_meta( $self, '_wcb_headline', true ), 'the account and its network-wide Career Board meta stay' );
$ok( $self === $author_on( $one, $s1 ), "site one's application is untouched" );

// Clean up.
foreach ( array( $one, $two ) as $blog ) {
	switch_to_blog( $blog );
	foreach ( get_posts( array( 'post_type' => array( 'wcb_job', 'wcb_application' ), 'post_status' => 'any', 'posts_per_page' => -1, 's' => $tag, 'fields' => 'ids' ) ) as $id ) { // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
		wp_delete_post( (int) $id, true );
	}
	foreach ( array( $uid, $net, $boss, $self ) as $id ) {
		delete_option( 'wcb_erase_' . $id );
	}
	restore_current_blog();
}
foreach ( array( $uid, $boss, $self ) as $id ) {
	wpmu_delete_user( $id );
}

WP_CLI::log( "\n{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
