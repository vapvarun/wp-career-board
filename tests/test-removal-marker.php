<?php
/**
 * The "remove data" marker of an earlier removal must not outlive a new activation: a later Pro delete would
 * otherwise erase credit balances and tables the owner chose to keep.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-removal-marker.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

update_option( 'wcb_remove_data_pending', 1, false );
\WCB\Core\Install::activate();
delete_transient( 'wcb_activation_redirect' );
$left = get_option( 'wcb_remove_data_pending' );
delete_option( 'wcb_remove_data_pending' );
if ( $left ) {
	WP_CLI::error( 'the marker of an earlier removal survives activation' );
}
WP_CLI::success( 'activation clears the marker of an earlier removal' );
