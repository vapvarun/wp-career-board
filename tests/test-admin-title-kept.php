<?php
/**
 * A "<" in a job, company or resume title survives a save in wp-admin, also for
 * an administrator without unfiltered_html (multisite, DISALLOW_UNFILTERED_HTML).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-admin-title-kept.php
 *
 * @package WP_Career_Board
 */

// phpcs:disable
$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	if ( ! $good ) {
		echo "FAIL  {$what}\n";
	}
};
$undo  = require __DIR__ . '/rollback.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$deny  = static fn( array $caps, string $cap ): array => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;

foreach ( array( 'trusted', 'filtered' ) as $who ) {
	'filtered' === $who && add_filter( 'map_meta_cap', $deny, 10, 2 );
	wp_set_current_user( 0 );
	wp_set_current_user( $admin );
	kses_init();
	foreach ( array( 'wcb_job', 'wcb_company', 'wcb_resume' ) as $type ) {
		if ( ! post_type_exists( $type ) ) {
			continue;
		}
		$typed = "C++ <dev> it's \\ 5 < 9";
		$id    = wp_insert_post( wp_slash( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $typed ) ) );
		$first = get_post( $id )->post_title;
		$ok( $typed === \WCB\Core\Text::title( $first ) && ! str_contains( $first, '<' ), "{$who} {$type} new: {$first}" );
		// What the title box shows goes back unchanged, as after changing something else.
		$box = get_post_field( 'post_title', $id, 'edit' );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => html_entity_decode( $box, ENT_QUOTES ) ) ) );
		$ok( $first === get_post( $id )->post_title, "{$who} {$type} saved again: " . get_post( $id )->post_title );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'x' ) );
		$ok( $first === get_post( $id )->post_title, "{$who} {$type} title not sent" );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => '<script>alert(1)</script> & more' ) ) );
		$ok( ! str_contains( get_post( $id )->post_title, '<' ), "{$who} {$type} no tag is stored: " . get_post( $id )->post_title );
	}
	$page = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'A <dev> B' ) );
	$ok( 'filtered' !== $who || 'A  B' === get_post( $page )->post_title, "{$who} other post types are left to WordPress: " . get_post( $page )->post_title );
}
remove_filter( 'map_meta_cap', $deny );
kses_init();
$undo();
echo "test-admin-title-kept: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
