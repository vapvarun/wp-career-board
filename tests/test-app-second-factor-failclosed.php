<?php
/**
 * A second-factor plugin whose class is here but whose expected method is not callable counts as yes.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-second-factor-failclosed.php
 *
 * Own file: a class cannot be undefined, so a stub without the method must not share a process with the
 * suite that signs members in. Exits non-zero on a failure.
 *
 * @package WP_Career_Board
 */

use WCB\Auth\AppCredentials;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

// phpcs:disable Squiz.PHP.Eval.Discouraged -- stubs of optional third-party plugins, each missing a method.
eval( 'final class Two_Factor_Core {}' );
eval( 'namespace WP2FA\\Admin\\Helpers; final class User_Helper { public static function is_user_using_two_factor( $id ): bool { return false; } }' );
eval( 'namespace WordfenceLS; final class Controller_Users { public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return false; } }' );
eval( 'namespace BuddyNext\\Auth; final class TwoFactorService { public static function is_enabled( int $id ): bool { return false; } }' );
// phpcs:enable Squiz.PHP.Eval.Discouraged

$wcb_user = get_user_by( 'ID', wp_insert_user( array( 'user_login' => 'wcb_fc_' . wp_generate_password( 5, false, false ), 'user_pass' => 'Fc!Pass12345', 'user_email' => 'wcb_fc_' . wp_generate_password( 5, false, false ) . '@example.test', 'role' => 'wcb_candidate' ) ) );
$wcb_m    = new ReflectionMethod( AppCredentials::class, 'has_second_factor' );
$wcb_m->setAccessible( true );
$wcb_fail = 0;

// Each class above is missing a method the check needs; with only the class present the answer must be yes.
$wcb_yes = $wcb_m->invoke( null, $wcb_user );
echo ( $wcb_yes ? '  PASS' : '  FAIL' ) . "  class present, method missing: fail closed\n";
$wcb_fail += $wcb_yes ? 0 : 1;

wp_delete_user( $wcb_user->ID );
exit( $wcb_fail > 0 ? 1 : 0 );
