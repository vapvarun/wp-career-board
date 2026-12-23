<?php
/**
 * Abilities for the lists behind the forms: terms and company industries, run for
 * real over the REST run route on entries this test makes.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-form-lists.php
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
	echo "SKIP  no Abilities API on this WordPress\n";
	return;
}
$undo  = require __DIR__ . '/rollback.php';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$tag   = 'wcbfl' . wp_rand();
wp_set_current_user( $admin );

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

// Terms: every list, one field at a time.
foreach ( array_keys( \WCB\Core\Terms::KINDS ) as $kind ) {
	list( $c, $d ) = $run( 'create-term', array( 'kind' => $kind, 'name' => "{$tag} R&D {$kind}", 'description' => "It's ours", 'order' => 3 ) );
	$id = (int) ( $d['id'] ?? 0 );
	$ok( 200 === $c && "{$tag} R&D {$kind}" === $d['name'] && 3 === $d['order'], "create {$kind} {$c}" . $see( $d ) );
	list( $c ) = $run( 'create-term', array( 'kind' => $kind, 'name' => "{$tag} R&D {$kind}" ) );
	$ok( 409 === $c, "the same {$kind} again is 409, got {$c}" );
	list( $c ) = $run( 'update-term', array( 'kind' => $kind, 'id' => $id, 'name' => 'x' ) );
	$ok( 400 === $c, "changing needs confirm, got {$c}" );
	list( $c, $d ) = $run( 'update-term', array( 'kind' => $kind, 'id' => $id, 'name' => "{$tag} Labs {$kind}" ) + $yes );
	$ok( 200 === $c && "It's ours" === $d['description'] && 3 === $d['order'] && array( 'name' => "{$tag} R&D {$kind}" ) === $d['previous'], "rename keeps the rest {$c}" . $see( $d ) );
	list( $c, $d ) = $run( 'update-term', array( 'kind' => $kind, 'id' => $id, 'order' => -1 ) + $yes );
	$ok( 200 === $c && -1 === $d['order'] && '' === get_term_meta( $id, 'wcb_order', true ) && "{$tag} Labs {$kind}" === $d['name'], "order cleared {$c}" . $see( $d ) );
	list( $c, $d ) = $run( 'list-terms', array( 'kind' => $kind, 'search' => $tag ) );
	$ok( 200 === $c && 1 === $d['total'] && $id === $d['terms'][0]['id'], "list {$kind} {$c}" . $see( $d ) );
}
$cat = (int) $run( 'create-term', array( 'kind' => 'category', 'name' => "{$tag} Top" ) )[1]['id'];
list( $c, $d ) = $run( 'create-term', array( 'kind' => 'category', 'name' => "{$tag} Under", 'parent_id' => $cat ) );
$sub = (int) ( $d['id'] ?? 0 );
$ok( 200 === $c && $cat === $d['parent_id'], "a category under another {$c}" . $see( $d ) );
list( $c, $d ) = $run( 'update-term', array( 'kind' => 'category', 'id' => $sub, 'name' => "{$tag} Below" ) + $yes );
$ok( $cat === ( $d['parent_id'] ?? 0 ), 'a rename keeps the parent' );
foreach ( array( array( 'kind' => 'tag', 'name' => "{$tag} t", 'parent_id' => $cat ), array( 'kind' => 'category', 'name' => "{$tag} c", 'parent_id' => 99999999 ) ) as $bad ) {
	list( $c ) = $run( 'create-term', $bad );
	$ok( 400 === $c && ! term_exists( $bad['name'] ), "a parent that cannot be is 400 and nothing is made, got {$c}" );
}
list( $c ) = $run( 'update-term', array( 'kind' => 'tag', 'id' => $cat, 'name' => 'x' ) + $yes );
$ok( 404 === $c, "a category is not found among the tags, got {$c}" );
$job = wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => $tag ) );
wp_set_object_terms( $job, array( $cat ), 'wcb_category' );
list( $c, $d ) = $run( 'delete-term', array( 'kind' => 'category', 'id' => $cat ) + $yes );
$ok( 200 === $c && 1 === $d['jobs'] && ! term_exists( $cat ) && 'publish' === get_post_status( $job ) && 0 === get_term( $sub )->parent, "delete keeps the job and lifts the child {$c}" . $see( $d ) );
list( $c ) = $run( 'delete-term', array( 'kind' => 'category', 'id' => $cat ) + $yes );
$ok( 404 === $c, "deleting it again is 404, got {$c}" );

// Industries: one entry changes, the others stay.
$slugs = static fn( $d ): array => array_column( $d['industries'] ?? array(), 'slug' );
list( $c, $d ) = $run( 'list-industries' );
$was = $d['industries'] ?? array();
$ok( 200 === $c && $was && is_int( $was[0]['count'] ), "list-industries {$c}" );
list( $c, $d ) = $run( 'create-industry', array( 'label' => "{$tag} Space", 'position' => 2 ) );
$slug = $d['slug'] ?? '';
$ok( 200 === $c && $slug === $slugs( $d )[1] && count( $was ) + 1 === count( $d['industries'] ), "create-industry in second place {$c}" . $see( $d ) );
list( $c ) = $run( 'create-industry', array( 'label' => "{$tag} Space" ) );
$ok( 409 === $c, "the same industry again is 409, got {$c}" );
list( $c ) = $run( 'create-industry', array( 'label' => '!!!' ) );
$ok( 400 === $c, "a name without letters is 400, got {$c}" );
list( $c, $d ) = $run( 'update-industry', array( 'slug' => $slug, 'label' => "{$tag} Rockets" ) + $yes );
$ok( 200 === $c && array( 'label' => "{$tag} Space" ) === $d['previous'] && $slug === $slugs( $d )[1], "rename keeps the place {$c}" . $see( $d ) );
list( $c, $d ) = $run( 'update-industry', array( 'slug' => $slug, 'position' => 1 ) + $yes );
$ok( 200 === $c && $slug === $slugs( $d )[0] && "{$tag} Rockets" === $d['industries'][0]['label'] && array( 'position' => 2 ) === $d['previous'], "move keeps the name {$c}" . $see( $d ) );
$co = wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => $tag, 'meta_input' => array( '_wcb_industry' => $slug ) ) );
wp_cache_delete( 'wcb_industry_counts', \WCB\Core\Industries::CACHE_GROUP );
list( $c, $d ) = $run( 'delete-industry', array( 'slug' => $slug ) + $yes );
$ok( 400 === $c && isset( \WCB\Core\Industries::registry()[ $slug ] ), "one in use asks what to do, got {$c}" . $see( $d ) );
list( $c, $d ) = $run( 'delete-industry', array( 'slug' => $slug, 'move_to' => $was[0]['slug'] ) + $yes );
$ok( 200 === $c && 1 === $d['companies_moved'] && $was[0]['slug'] === get_post_meta( $co, '_wcb_industry', true ), "its company moves {$c}" . $see( $d ) );
$ok( array_column( $was, 'label', 'slug' ) === array_column( $d['industries'], 'label', 'slug' ), 'the list is as it was' );
list( $c ) = $run( 'delete-industry', array( 'slug' => $slug ) + $yes );
$ok( 404 === $c, "deleting it again is 404, got {$c}" );

wp_set_current_user( 0 );
foreach ( array( 'list-terms' => array( 'kind' => 'tag' ), 'delete-term' => array( 'kind' => 'category', 'id' => $sub ) + $yes, 'list-industries' => array() ) as $name => $input ) {
	list( $c ) = $run( $name, $input );
	$ok( in_array( $c, array( 401, 403 ), true ), "a visitor is refused {$name}, got {$c}" );
}
$undo();
echo "test-abilities-form-lists: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
