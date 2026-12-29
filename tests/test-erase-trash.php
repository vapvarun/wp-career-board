<?php
/**
 * Erasing a person covers the Trash and every other status (1.8.7, card 10598126032).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-erase-trash.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/user.php';
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'q' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role = 'wcb_candidate' ): int => (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'display_name' => "{$tag} {$n}", 'user_pass' => wp_generate_password(), 'role' => $role ) );

use WCB\Modules\Gdpr\GdprModule;

register_post_status( 'qhidden', array( 'exclude_from_search' => true, 'internal' => false ) );
$pro    = class_exists( '\WCB\Pro\Modules\Privacy\PrivacyModule' );
$module = new GdprModule();
$pages  = static function ( string $method, string $email ) use ( $module ): array {
	$all = array();
	for ( $i = 1; $i < 20; $i++ ) {
		$all[] = $module->$method( $email, $i );
		if ( end( $all )['done'] ) {
			break;
		}
	}
	return $all;
};
$file   = static function ( int $author, int $parent = 0 ): int {
	$id = (int) wp_insert_attachment( array( 'post_title' => 'CV', 'post_author' => $author, 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), false, $parent );
	update_post_meta( $id, '_wcb_private_file', 1 );
	return $id;
};
$app    = static function ( int $who, string $email, string $status ) use ( $tag, $file ): array {
	$id = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'trash' === $status ? 'publish' : $status, 'post_title' => "Application: {$tag} Person", 'post_author' => $who, 'meta_input' => array( '_wcb_candidate_id' => $who, '_wcb_status' => 'submitted', '_wcb_cover_letter' => "Letter {$tag}" ) + ( $who ? array() : array( '_wcb_guest_email' => $email, '_wcb_guest_name' => "{$tag} Guest" ) ) ) );
	$cv = $file( $who, $id );
	update_post_meta( $id, '_wcb_resume_attachment_id', $cv );
	'trash' === $status && wp_trash_post( $id );
	return array( $id, $cv );
};
$clean  = static function ( array $made ) use ( $tag ): bool {
	list( $id, $cv ) = $made;
	clean_post_cache( $id );
	$left = wp_json_encode( array( get_post( $id ), get_post_meta( $id ) ) );
	return get_post( $id ) && ! str_contains( $left, $tag ) && ! get_post( $cv );
};

$other      = $user( 'other' );
$other_mail = get_userdata( $other )->user_email;
$others     = $app( $other, $other_mail, 'trash' );
// Since 1.9.1 a deleted account's data is cleared by a background job; run it to the end, as Action Scheduler would.
if ( ! function_exists( 'wcb_test_drain_erase' ) ) {
	function wcb_test_drain_erase( int $user_id ): void { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
		for ( $i = 0; $i < 100 && false !== get_option( 'wcb_erase_' . $user_id ); $i++ ) {
			do_action( \WCB\Modules\Account\AccountDeletionService::ERASE_HOOK, $user_id, get_current_blog_id() );
		}
	}
}
foreach ( array( 'erase request', 'account deletion' ) as $how ) {
	$who   = $user( str_replace( ' ', '', $how ) );
	$email = get_userdata( $who )->user_email;
	$made  = array( 'live' => $app( $who, $email, 'publish' ), 'trashed' => $app( $who, $email, 'trash' ), 'in a hidden status' => $app( $who, $email, 'qhidden' ), 'a trashed guest one' => $app( 0, $email, 'trash' ) );
	$resumes = array();
	if ( $pro ) {
		foreach ( array( 'publish', 'trash', 'qhidden' ) as $status ) {
			$id = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'trash' === $status ? 'publish' : $status, 'post_title' => "{$tag} {$status} resume", 'post_author' => $who ) );
			$photo = $file( $who, $id );
			update_post_meta( $id, '_wcb_resume_photo_id', $photo );
			'trash' === $status && wp_trash_post( $id );
			$resumes[] = $id;
			$resumes[] = $photo;
		}
	}
	$export = wp_json_encode( $pages( 'export_user_data', $email ) );
	$ok( 4 === substr_count( $export, "Letter {$tag}" ) && ( ! $pro || str_contains( $export, "{$tag} trash resume" ) ), "{$how}: the export has every application and resume" );
	if ( 'erase request' === $how ) {
		$pages( 'erase_user_data', $email );
	} else {
		wp_delete_user( $who );
		wcb_test_drain_erase( (int) $who );
	}
	foreach ( $made as $label => $one ) {
		if ( 'account deletion' === $how && 'a trashed guest one' === $label ) {
			// Never claimed by the account, so deleting the user leaves it; an erase request by email clears it.
			$ok( $email === get_post_meta( $one[0], '_wcb_guest_email', true ), "{$how}: an unclaimed guest application is unchanged" );
			wp_delete_attachment( $one[1], true );
			continue;
		}
		$ok( $clean( $one ), "{$how}: an application {$label} keeps no name, letter or file" );
	}
	$trashed = $made['trashed'][0];
	$ok( 'trash' === get_post_status( $trashed ) && '' !== (string) get_post_meta( $trashed, '_wp_trash_meta_time', true ), "{$how}: it stays in the Trash, and WordPress still empties it on time" );
	wp_untrash_post( $trashed );
	$ok( 'publish' === get_post_status( $trashed ) && str_contains( get_the_title( $trashed ), 'Deleted candidate' ) && ! str_contains( (string) get_post( $trashed )->post_name, $tag ), "{$how}: restored, it is back in its place as Deleted candidate" );
	$pro && $ok( array() === array_filter( array_map( 'get_post', $resumes ) ), "{$how}: resumes in every status and their photos are gone" );
	foreach ( $made as $one ) {
		wp_delete_post( $one[0], true );
	}
	wp_delete_user( $who );
}
$ok( "Letter {$tag}" === get_post_meta( $others[0], '_wcb_cover_letter', true ) && get_post( $others[1] ) instanceof WP_Post, 'another person\'s trashed application is untouched' );

if ( $pro ) {
	$keeper = $user( 'keeper' );
	$held   = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "{$tag} held", 'post_author' => $keeper ) );
	for ( $i = 0; $i < 105; $i++ ) {
		wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "{$tag} many {$i}", 'post_author' => $keeper ) );
	}
	$refuse = static fn( $check, WP_Post $post ) => $post->ID === $held ? false : $check;
	add_filter( 'pre_delete_post', $refuse, 10, 2 );
	$result = \WCB\Pro\Modules\Privacy\PrivacyModule::erase_resumes( array( 'user_id' => $keeper, 'email' => '' ) );
	remove_filter( 'pre_delete_post', $refuse, 10 );
	$ok( 105 === $result['removed'] && 1 === ( $result['retained'] ?? 0 ) && ! empty( $result['messages'] ), 'more than 100 resumes go in one request, and one another plugin protects is reported as kept' );
	wp_delete_post( $held, true );
	wp_delete_user( $keeper );
}
wp_delete_post( $others[0], true );
wp_delete_attachment( $others[1], true );
wp_delete_user( $other );

WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Nothing personal is left in the Trash.' );
