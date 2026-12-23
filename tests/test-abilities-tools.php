<?php
/**
 * Abilities for emails, privacy, the WP Job Manager import and companion plugins,
 * run for real over the REST run route. No email leaves and no store is asked.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-tools.php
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
if ( ! function_exists( 'wp_get_abilities' ) ) {
	echo "SKIP  no Abilities API\n";
	return;
}
$undo = require __DIR__ . '/rollback.php';
global $wpdb;
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$tag = 'wcbtl' . wp_rand();

$run = static function ( string $name, array $input = array() ) {
	$name   = "career-board/{$name}";
	$a      = wp_get_ability( $name )->get_meta_item( 'annotations' );
	$method = $a['readonly'] ? 'GET' : ( $a['destructive'] && $a['idempotent'] ? 'DELETE' : 'POST' );
	$r      = new WP_REST_Request( $method, "/wp-abilities/v1/abilities/{$name}/run" );
	if ( 'POST' === $method ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
	} elseif ( $input ) {
		$r->set_query_params( array( 'input' => array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? 'true' : 'false' ) : ( is_array( $v ) ? $v : (string) $v ), $input ) ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};
$see  = static fn( $d ): string => ' ' . substr( (string) wp_json_encode( $d ), 0, 400 );
$ids  = static fn( $d, string $key ): array => array_column( $d[ $key ] ?? array(), 'id' );
$yes  = array( 'confirm' => true );

$mails = array();
add_filter( 'pre_wp_mail', static function ( $n, $m ) use ( &$mails ) { $mails[] = $m; return true; }, 10, 2 );

// Emails.
list( $c, $d ) = $run( 'list-emails' );
$ok( 200 === $c && count( $d['emails'] ) > 5, "list-emails {$c}" . $see( $d ) );
$email = $d['emails'][0]['id'];
list( $c, $d ) = $run( 'preview-email', array( 'email_id' => $email, 'subject' => "{$tag} subject", 'body' => "<p>{$tag} body</p>" ) );
$ok( 200 === $c && "{$tag} subject" === $d['subject'] && str_contains( $d['html'], "{$tag} body" ) && ! $mails, "preview-email sends nothing {$c}" . $see( $d ) );
list( $c ) = $run( 'send-test-email', array( 'email_id' => $email ) );
$ok( 400 === $c && ! $mails, "send-test-email needs confirm, got {$c}" );
list( $c, $d ) = $run( 'send-test-email', array( 'email_id' => $email ) + $yes );
$ok( 200 === $c && $d['sent'] && 1 === count( $mails ) && wp_get_current_user()->user_email === $d['to'], "send-test-email {$c}" . $see( $d ) );
list( $c ) = $run( 'send-test-email', array( 'email_id' => 'nope' ) + $yes );
$ok( 400 === $c, "an unknown email is refused, got {$c}" );
list( $c, $d ) = $run( 'list-email-log', array( 'event_type' => $email, 'status' => 'sent_test', 'per_page' => 1 ) );
$ok( 200 === $c && 1 === count( $d['items'] ) && 'sent_test' === $d['items'][0]['status'] && wp_get_current_user()->user_email === $d['items'][0]['recipient'], "list-email-log shows it {$c}" . $see( $d ) );
list( $c ) = $run( 'list-email-log', array( 'status' => 'lost' ) );
$ok( 400 === $c, "an unknown result is refused, got {$c}" );

// Privacy.
$user = wp_insert_user( array( 'user_login' => $tag, 'user_pass' => wp_generate_password(), 'user_email' => "{$tag}@example.test", 'role' => 'wcb_candidate' ) );
$late = wp_insert_user( array( 'user_login' => "{$tag}b", 'user_pass' => wp_generate_password(), 'user_email' => "{$tag}b@example.test", 'role' => 'wcb_candidate' ) );
( new \WCB\Modules\Gdpr\GdprModule() )->export_user_data( "{$tag}@example.test", count( \WCB\Modules\Gdpr\GdprModule::providers() ) );
list( $c, $d ) = $run( 'list-privacy-requests', array( 'per_page' => 1 ) );
$ok( 200 === $c && 1 === count( $d['requests'] ) && $user === $d['requests'][0]['user_id'] && 'export' === $d['requests'][0]['request'] && $tag === $d['requests'][0]['member'] && 12 >= strlen( $d['requests'][0]['origin'] ), "list-privacy-requests {$c}" . $see( $d ) );
$key = \WCB\Modules\Account\AccountDeletionService::META_SCHEDULED;
update_user_meta( $late, $key, 200 );
update_user_meta( $user, $key, 100 );
update_user_meta( $user, \WCB\Modules\Account\AccountDeletionService::META_LOCKED, 1 );
list( $c, $d ) = $run( 'list-account-deletions', array( 'per_page' => 1 ) );
$ok( 200 === $c && array( $user ) === $ids( $d, 'members' ) && $d['total'] >= 2 && $d['has_more'] && '1970-01-01T00:01:40+00:00' === $d['members'][0]['deletes_at'], "list-account-deletions, soonest first {$c}" . $see( $d ) );
list( $c ) = $run( 'cancel-account-deletion', array( 'id' => $user ) );
$ok( 400 === $c && get_user_meta( $user, $key, true ), "cancel needs confirm, got {$c}" );
$mails = array();
list( $c, $d ) = $run( 'cancel-account-deletion', array( 'id' => $user ) + $yes );
$ok( 200 === $c && 'active' === $d['status'] && ! get_user_meta( $user, $key, true ) && get_user_meta( $late, $key, true ), "cancel-account-deletion, only this one {$c}" . $see( $d ) );
list( $c ) = $run( 'cancel-account-deletion', array( 'id' => $user ) + $yes );
$ok( 404 === $c, "nothing left to cancel, got {$c}" );

// WP Job Manager import, on records made here.
list( $c ) = $run( 'run-import', array( 'type' => 'wpjm-jobs' ) + $yes );
$ok( post_type_exists( 'job_listing' ) || 400 === $c, "without WP Job Manager it is refused, got {$c}" );
register_post_type( 'job_listing', array( 'public' => true ) );
for ( $i = 1; $i <= 3; $i++ ) {
	wp_insert_post( array( 'post_type' => 'job_listing', 'post_status' => 'publish', 'post_title' => "{$tag} job {$i}" ) );
}
list( $c, $d ) = $run( 'get-import-state' );
$ok( 200 === $c && $d['jobs']['source_active'] && $d['jobs']['total'] >= 3, "get-import-state {$c}" . $see( $d ) );
list( $c ) = $run( 'run-import', array( 'type' => 'wpjm-jobs' ) );
$ok( 400 === $c, "run-import needs confirm, got {$c}" );
$next = 0;
$got  = 0;
for ( $i = 0; $i < 20; $i++ ) {
	list( $c, $d ) = $run( 'run-import', array( 'type' => 'wpjm-jobs', 'offset' => $next, 'limit' => 2 ) + $yes );
	$got += (int) ( $d['imported'] ?? 0 );
	$next = (int) ( $d['next'] ?? 0 );
	if ( 200 !== $c || $d['done'] ) {
		break;
	}
}
$ok( 200 === $c && $d['done'] && $got >= 3 && 3 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='wcb_job' AND post_title LIKE %s", "{$tag} job%" ) ), "run-import in parts, {$got} jobs {$c}" . $see( $d ) );
list( , $d ) = $run( 'run-import', array( 'type' => 'wpjm-jobs', 'limit' => 50 ) + $yes );
$ok( 0 === ( $d['imported'] ?? -1 ), 'a second run adds nothing' . $see( $d ) );

// Companion plugins: the store and its download are answered here.
$slug = "{$tag}-friend";
$dir  = WP_PLUGIN_DIR . "/{$slug}";
$zip  = get_temp_dir() . "{$slug}.zip";
add_filter( 'wcb_companions', static fn( array $all ): array => $all + array( $slug => array( 'label' => 'Friend', 'detect' => static fn() => defined( 'WCB_TEST_FRIEND' ), 'free' => array( 'item_id' => 1, 'key' => 'k', 'basename' => "{$slug}/{$slug}.php" ) ) ) );
$store = 'valid';
add_filter( 'pre_http_request', static function ( $n, $args, $url ) use ( &$store, $zip ) {
	if ( str_ends_with( $url, 'friend.zip' ) ) {
		copy( $zip, $args['filename'] );
		return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '', 'cookies' => array(), 'filename' => $args['filename'] );
	}
	if ( str_contains( $url, 'wordpress.org' ) ) {
		return new WP_Error( 'off', 'off' );
	}
	$say = str_contains( $url, 'get_version' ) ? array( 'download_link' => 'https://store.example.test/friend.zip' ) : array( 'license' => $store, 'success' => 'valid' === $store, 'error' => 'expired' );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $say ), 'cookies' => array() );
}, 10, 3 );
$z = new ZipArchive();
$z->open( $zip, ZipArchive::CREATE );
$z->addFromString( "{$slug}/{$slug}.php", "<?php\n/* Plugin Name: Friend */\ndefine( 'WCB_TEST_FRIEND', 1 );\n" );
$z->close();
list( $c, $d ) = $run( 'list-integrations' );
$ok( 200 === $c && 'not_installed' === array_column( $d['integrations'], 'status', 'slug' )[ $slug ] && ! str_contains( wp_json_encode( $d ), '"key"' ), "list-integrations, no store keys {$c}" . $see( $d ) );
list( $c ) = $run( 'install-integration', array( 'slug' => $slug ) );
$ok( 400 === $c && ! is_dir( $dir ), "install needs confirm, got {$c}" );
list( $c ) = $run( 'install-integration', array( 'slug' => 'hello-dolly' ) + $yes );
$ok( 404 === $c, "only plugins of the list, got {$c}" );
$store = 'invalid';
list( $c, $d ) = $run( 'install-integration', array( 'slug' => $slug ) + $yes );
$ok( 502 === $c && ! is_dir( $dir ), "a refusal of the store is told {$c}" . $see( $d ) );
$store = 'valid';
list( $c, $d ) = $run( 'install-integration', array( 'slug' => $slug ) + $yes );
$ok( 200 === $c && 'active' === $d['status'] && is_plugin_active( "{$slug}/{$slug}.php" ), "install-integration {$c}" . $see( $d ) );
foreach ( array( "{$dir}/{$slug}.php", $zip ) as $f ) {
	is_file( $f ) && unlink( $f );
}
is_dir( $dir ) && rmdir( $dir );

// Members are refused.
wp_set_current_user( $user );
foreach ( array( 'list-email-log', 'list-account-deletions', 'list-privacy-requests', 'get-import-state' ) as $name ) {
	$ok( 403 === $run( $name )[0], "a candidate is refused {$name}" );
}

$undo();
echo "test-abilities-tools: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
