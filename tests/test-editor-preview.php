<?php
/**
 * List blocks show the real block in the editor: the preview script is a declared
 * dependency, and the block renders over the route that preview uses.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-editor-preview.php
 *
 * @package WP_Career_Board
 */

// phpcs:disable
$fail = 0;
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
foreach ( array( 'featured-jobs', 'recent-jobs', 'job-listings', 'job-stats', 'job-search-hero', 'company-archive' ) as $block ) {
	$asset = require WCB_DIR . "blocks/{$block}/index.asset.php";
	$r     = new WP_REST_Request( 'GET', "/wp/v2/block-renderer/wp-career-board/{$block}" );
	$r->set_query_params( array( 'context' => 'edit' ) );
	$res  = rest_do_request( $r );
	$good = in_array( 'wp-server-side-render', $asset['dependencies'], true ) && 200 === $res->get_status() && '' !== trim( (string) ( $res->get_data()['rendered'] ?? '' ) );
	$fail += $good ? 0 : 1;
	echo $good ? "PASS  {$block}\n" : "FAIL  {$block}\n";
}
if ( $fail ) {
	exit( 1 );
}
