<?php
/**
 * The first-run redirect to the setup wizard never ends a WP-CLI command
 * (`wp plugin install` stopped silently), and keeps its flag for the admin screen.
 *
 * Usage: wp eval-file tests/test-setup-redirect.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

// A redirect must not end this script as well: an early exit would look like a pass.
$stop = static function ( string $url ): string {
	throw new RuntimeException( esc_url_raw( $url ) );
};
add_filter( 'wp_redirect', $stop );
// A site before setup: Free only redirects while its pages are missing.
$fresh = static fn( bool $done ) => add_filter( 'pre_option_wcb_setup_complete', $done ? '__return_true' : '__return_zero' );
$fresh( false );
add_filter( 'pre_option_wcb_settings', '__return_empty_array' );
\WCB\Admin\Settings::flush_cache();
if ( \WCB\Admin\SetupWizard::is_setup_complete() ) {
	WP_CLI::error( 'Cannot simulate a site before setup.' );
}
wp_set_current_user( 1 );
$had = get_option( 'wcbp_activation_redirect' );
$bad = array();

set_transient( 'wcb_activation_redirect', true, 30 );
try {
	( new \WCB\Admin\SetupWizard() )->maybe_redirect();
} catch ( RuntimeException $e ) {
	$bad[] = 'Free redirected a WP-CLI command to ' . $e->getMessage();
}
if ( ! get_transient( 'wcb_activation_redirect' ) ) {
	$bad[] = 'Free lost the flag, so the admin never sees the wizard';
}
delete_transient( 'wcb_activation_redirect' );

if ( class_exists( \WCB\Pro\Admin\ProAdmin::class ) ) {
	remove_filter( 'pre_option_wcb_setup_complete', '__return_zero' );
	$fresh( true ); // Pro redirects once Free is set up.
	update_option( 'wcbp_activation_redirect', true, false );
	try {
		( new ReflectionClass( \WCB\Pro\Admin\ProAdmin::class ) )->newInstanceWithoutConstructor()->maybe_redirect_after_activation();
	} catch ( RuntimeException $e ) {
		$bad[] = 'Pro redirected a WP-CLI command to ' . $e->getMessage();
	}
	if ( ! get_option( 'wcbp_activation_redirect' ) ) {
		$bad[] = 'Pro lost the flag';
	}
	$had ? update_option( 'wcbp_activation_redirect', $had, false ) : delete_option( 'wcbp_activation_redirect' );
}
remove_filter( 'wp_redirect', $stop );

if ( $bad ) {
	WP_CLI::error( 'FAIL: ' . implode( '; ', $bad ) );
}
WP_CLI::success( 'The first-run redirect leaves WP-CLI alone.' );
