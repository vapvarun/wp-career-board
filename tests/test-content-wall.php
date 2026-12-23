<?php
/**
 * Login wall for a private community (1.8.7, card 10628765764).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-content-wall.php
 *
 * Asks every registered route as a guest, so a new public route that forgets
 * the wall fails here. Creates its own members, job, company and resume and
 * deletes them. Page redirects need a web request and are checked with curl.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
add_filter( 'pre_wp_mail', '__return_true' );

$s     = strtolower( wp_generate_password( 6, false ) );
$word  = 'wq' . $s;
$user  = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => "cw-{$n}-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "cw-{$n}-{$s}@example.test", 'role' => $role ) );
$emp   = $user( 'emp', 'wcb_employer' );
$cand  = $user( 'cand', 'wcb_candidate' );
$held  = $user( 'held', 'wcb_candidate' );
$post  = static fn( string $type, string $title, int $author ): int => (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_author' => $author ) );
$job   = $post( 'wcb_job', "Welder {$word}", $emp );
$firm  = $post( 'wcb_company', "Forge {$word}", $emp );
$cv    = $post( 'wcb_resume', "Resume {$word}", $cand );
$heldj = $post( 'wcb_resume', "Held {$word}", $held );
$term  = wp_insert_term( "Trade {$word}", 'wcb_category' );
update_post_meta( $job, '_wcb_company_id', $firm );
update_user_meta( $emp, '_wcb_company_id', $firm );
wp_set_object_terms( $job, array( (int) $term['term_id'] ), 'wcb_category' );
update_post_meta( $cv, '_wcb_resume_public', '1' );
$other = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => "News {$word}" ) );

$up = false;
add_filter( 'wcb_require_login_for_content', static function () use ( &$up ): bool { return $up; } );
add_filter( 'wcb_content_can_access', static fn( bool $allowed, int $id ): bool => $allowed && $id !== $held, 10, 2 );
$memo = new ReflectionProperty( \WCB\Core\ContentWall::class, 'walled' );
$as   = static function ( int $id, bool $wall ) use ( &$up, $memo ): void {
	$up = $wall;
	$memo->setValue( null, array() );
	wp_set_current_user( $id );
};
$get  = static function ( string $route, array $query = array(), string $method = 'GET' ): WP_REST_Response {
	$r = new WP_REST_Request( $method, $route );
	$r->set_query_params( $query );
	return apply_filters( 'rest_post_dispatch', rest_do_request( $r ), rest_get_server(), $r );
};
$has  = static fn( $data ): bool => str_contains( (string) wp_json_encode( $data ), $word );

WP_CLI::log( '=== Every route, asked as a guest ===' );
// What a signed-out visitor still needs: the app's start, sign-in, sign-up, and links from emails.
$stay = '#^/wcb/v1($|/settings/app-config$|/auth/|/geocode$|/alerts/\d+/unsubscribe/)#';
$ids  = array( 'jobs' => $job, 'employers' => $firm, 'candidates' => $cand, 'resumes' => $cv );
$open = array();
$seen = 0;
$off  = array();
$on   = array();
foreach ( array( false, true ) as $wall ) {
	$as( 0, $wall );
	foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
		if ( ! preg_match( '#^/(wcb/v1|wp/v2/(wcb_|job|compan|resume))#', $route ) || ! array_filter( $handlers, static fn( $h ) => ! empty( $h['methods']['GET'] ) ) ) {
			continue;
		}
		$first = explode( '/', $route )[3] ?? '';
		$path  = preg_replace( '#\(\?P<token>[^)]*\)#', str_repeat( 'a', 32 ), $route );
		$path  = preg_replace( '#\(\?P<\w+>(?:[^()]|\([^()]*\))*\)#', (string) ( str_starts_with( $route, '/wp/v2' ) ? ( array( 'wcb_job' => $job, 'wcb_company' => $firm, 'wcb_resume' => $cv )[ $first ] ?? $term['term_id'] ) : ( $ids[ $first ] ?? 1 ) ), $path );
		if ( str_contains( $path, 'unsubscribe' ) ) {
			continue;
		}
		$r = $get( $path );
		if ( $wall ) {
			++$seen;
			$on[ $path ] = $r->get_status();
			if ( ( $r->get_status() < 400 && ! preg_match( $stay, $route ) ) || $has( $r->get_data() ) ) {
				$open[] = $path . ' ' . $r->get_status();
			}
		} else {
			$off[ $path ] = $r->get_status();
		}
	}
}
$ok( $seen > 40, "asked {$seen} routes" );
$ok( ! $open, 'wall up: none answers a guest with content (' . implode( ', ', $open ) . ')' );
foreach ( array( "/wcb/v1/jobs/{$job}", '/wcb/v1/jobs', '/wcb/v1/search', '/wcb/v1/companies', "/wcb/v1/employers/{$firm}", "/wp/v2/wcb_job/{$job}", '/wp/v2/wcb_company', '/wp/v2/wcb_category' ) as $path ) {
	$ok( 200 === ( $off[ $path ] ?? 0 ) && 401 === ( $on[ $path ] ?? 0 ), "{$path}: 200 without the wall, 401 with it" );
}
$ok( 200 === ( $on['/wcb/v1/settings/app-config'] ?? 0 ), 'the app can still start' );
$ok( 401 === $get( '/WCB/V1/JOBS' )->get_status(), 'upper case does not walk around it' );
$ok( 401 === $get( "/wcb/v1/jobs/{$job}/apply", array(), 'POST' )->get_status(), 'a guest cannot apply' );
$ok( 'no-store' === ( $get( '/wcb/v1/jobs' )->get_headers()['Cache-Control'] ?? '' ), 'the refusal is not stored by a cache' );

WP_CLI::log( '=== Search, link previews, sitemap, blocks ===' );
$search = array( 'search' => $word );
$ok( ! str_contains( (string) wp_json_encode( $get( '/wp/v2/search', $search )->get_data() ), 'Welder' ) && $has( $get( '/wp/v2/search', $search )->get_data() ), 'REST search finds the news post and no job' );
$ok( ! $get( '/wp/v2/search', $search + array( 'subtype' => 'wcb_job' ) )->get_data(), 'REST search for jobs only finds nothing' );
$ok( ! $has( $get( '/wp/v2/search', $search + array( 'type' => 'term', 'subtype' => 'wcb_category' ) )->get_data() ), 'nor for their categories' );
$r = $get( '/oembed/1.0/embed', array( 'url' => get_permalink( $job ) ) );
$ok( 404 === $r->get_status() && ! $has( $r->get_data() ), 'no link preview for a job (' . $r->get_status() . ')' );
$ok( ! array_intersect( array( 'wcb_job', 'wcb_company', 'wcb_resume' ), array_keys( apply_filters( 'wp_sitemaps_post_types', get_post_types( array( 'public' => true ), 'objects' ) ) ) ), 'no job, company or resume sitemap' );
$ok( ! isset( apply_filters( 'wp_sitemaps_taxonomies', get_taxonomies( array( 'public' => true ), 'objects' ) )['wcb_category'] ), 'no job category sitemap' );
$html = do_blocks( '<!-- wp:wp-career-board/job-search /--><!-- wp:wp-career-board/job-listings /-->' );
$ok( ! str_contains( $html, $word ) && 1 === substr_count( $html, 'wcb-db-gate"' ) && str_contains( $html, 'Sign in' ), 'the job list shows one sign-in card' );
$ok( wp_style_is( 'wcb-ui' ), 'with the stylesheet its button needs' );
$loop = do_blocks( '<!-- wp:query {"query":{"postType":"wcb_job","perPage":50}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->' );
$ok( ! str_contains( $loop, $word ), 'a core Query Loop lists no job' );
// The REST calls above leave a post behind; a page always has its own.
$GLOBALS['post'] = null;
$closed   = array_keys( apply_filters( 'wcb_walled_blocks', ( new ReflectionClassConstant( \WCB\Core\ContentWall::class, 'BLOCKS' ) )->getValue() ) );
$own      = array( 'candidate-dashboard', 'employer-dashboard', 'employer-registration', 'job-form', 'job-form-simple', 'application-kanban', 'credit-balance', 'job-alerts', 'my-applications', 'resume-builder', 'resume-form', 'resume-form-simple' );
$leaks    = array();
$unlisted = array();
foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
	if ( preg_match( '#^(wcb|wp-career-board)/(.+)$#', $name, $m ) ) {
		if ( ! in_array( $name, $closed, true ) && ! in_array( $m[2], $own, true ) ) {
			$unlisted[] = $name;
		}
		if ( str_contains( render_block( array( 'blockName' => $name, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ), $word ) ) {
			$leaks[] = $name;
		}
	}
}
$ok( ! $leaks && ! $unlisted, 'every block is either behind the wall or a member\'s own screen (' . implode( ', ', array_merge( $leaks, $unlisted ) ) . ')' );

WP_CLI::log( '=== Names in addresses, and attached images ===' );
$pics = array();
foreach ( array( $job, $firm, $cv, $other ) as $id ) {
	$pics[ $id ] = (int) wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => "Pic {$word}", 'post_status' => 'inherit' ), "cw-{$s}-{$id}.png", $id );
}
// Where a page request ends: the address it is sent to, the refusal, or '' when the page is let through.
$page = static function ( array $query ): string {
	global $wp_query;
	$before   = $wp_query;
	$wp_query = new WP_Query( $query ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a page request, put back below.
	$sent     = static function ( $to ) {
		throw new RuntimeException( (string) $to );
	};
	$died     = static fn() => static function ( $message, $title, $args ) {
		throw new RuntimeException( 'refused ' . $args['response'] );
	};
	add_filter( 'wp_redirect', $sent );
	add_filter( 'wp_die_handler', $died );
	add_filter( 'wp_die_xml_handler', $died );
	try {
		\WCB\Core\ContentWall::guard_page();
		$end = '';
	} catch ( RuntimeException $e ) {
		$end = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $sent );
	remove_filter( 'wp_die_handler', $died );
	remove_filter( 'wp_die_xml_handler', $died );
	$wp_query = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as it was.
	return $end;
};
$found = static fn(): array => wp_list_pluck( $get( '/wp/v2/media', array( 'include' => array_values( $pics ), 'per_page' => 100 ) )->get_data(), 'id' );
foreach ( array( 'job' => $job, 'company' => $firm, 'resume' => $cv ) as $what => $id ) {
	foreach ( array( 'p' => $id, 'page_id' => $id, 'attachment_id' => $pics[ $id ] ) as $var => $number ) {
		$ok( str_contains( $page( array( $var => $number ) ), 'wp-login.php' ), "a {$what} by ?{$var}= asks for a login" );
	}
	$ok( false === \WCB\Core\ContentWall::guard_canonical( get_permalink( $id ) ), "a guessed name is not completed into the {$what}'s address" );
	$ok( 404 === $get( "/wp/v2/media/{$pics[ $id ]}" )->get_status(), "the {$what}'s image is not found over REST" );
	$ok( 404 === $get( '/oembed/1.0/embed', array( 'url' => home_url( "/?p={$pics[ $id ]}" ) ) )->get_status(), 'and has no link preview' );
}
$ok( array( $pics[ $other ] ) === $found(), 'the media list has the news image only' );
$ok( '' === $page( array( 'p' => $other ) ) && get_permalink( $other ) === \WCB\Core\ContentWall::guard_canonical( get_permalink( $other ) ) && 200 === $get( "/wp/v2/media/{$pics[ $other ]}" )->get_status(), 'an ordinary post and its image stay open' );
$as( $held, true );
$ok( 'refused 403' === $page( array( 'p' => $job ) ) && 404 === $get( "/wp/v2/media/{$pics[ $job ]}" )->get_status(), 'a member the site refuses gets no name either' );
foreach ( array( 'a member' => array( $cand, true ), 'a guest without the wall' => array( 0, false ) ) as $who => $state ) {
	$as( ...$state );
	$ok( '' === $page( array( 'p' => $job ) ) && get_permalink( $job ) === \WCB\Core\ContentWall::guard_canonical( get_permalink( $job ) ) && 200 === $get( "/wp/v2/media/{$pics[ $job ]}" )->get_status() && 4 === count( $found() ), "{$who} sees everything as before" );
}

WP_CLI::log( '=== Search with a list of types, and the page that clears a hold ===' );
$types = static function ( array $vars, ?array $named = null ): array {
	global $wp_the_query;
	$before       = $wp_the_query;
	$wp_the_query = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the main query, put back below.
	$name         = static function ( $query ) use ( $named ) {
		if ( null !== $named ) {
			$query->set( 'post_type', $named );
		}
	};
	add_action( 'pre_get_posts', $name, 20 );
	$wp_the_query->query( $vars );
	$found = (array) $wp_the_query->get( 'post_type' );
	remove_action( 'pre_get_posts', $name, 20 );
	$wp_the_query = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as it was.
	return $found;
};
$as( 0, true );
$ok( array( 'post', 'page' ) === $types( array( 's' => $word ), array( 'post', 'page', 'wcb_job', 'wcb_company' ) ), 'a search whose types another plugin named keeps the others only' );
$ok( array( 'post' ) === $types( array( 'post_type' => array( 'post', 'wcb_job' ) ) ), 'so does an address that names two types' );
$ok( ! array_intersect( array( 'wcb_job', 'wcb_company', 'wcb_resume' ), $types( array( 's' => $word ) ) ) && in_array( 'post', $types( array( 's' => $word ) ), true ), 'a plain search lists no jobs' );
$ok( array( 'wcb_job' ) === $types( array( 's' => $word, 'post_type' => 'wcb_job' ) ), 'a search of jobs only is left as it is, and asks for a login' );
$as( 0, false );
$ok( array( 'post', 'wcb_job' ) === $types( array( 's' => $word ), array( 'post', 'wcb_job' ) ), 'nothing changes without the wall' );

$hold = '';
$clear = static function () use ( &$hold ) {
	return $hold;
};
add_filter( 'wcb_hold_page_url', $clear, 99 );
$as( $held, true );
$card = static fn(): string => (string) \WCB\Core\ContentWall::guard_block( null, array( 'blockName' => 'wp-career-board/job-listings' ) );
$ok( 'refused 403' === $page( array( 'p' => $job ) ), 'nothing to clear: still 403, no redirect' );
$hold = 'https://elsewhere.example/verify/';
$ok( 'refused 403' === $page( array( 'p' => $job ) ), 'a page on another site is not used' );
$hold = home_url( '/login/verify/' );
$ok( $hold === $page( array( 'p' => $job ) ), 'a member who can clear it is sent there from a job link' );
$ok( 'refused 403' === $page( array( 'p' => $job, 'feed' => 'rss2' ) ), 'a feed is not redirected' );
$ok( str_contains( $card(), esc_url( $hold ) ) && ! str_contains( $card(), 'Contact the site owner' ), 'the card in place of a block leads there too' );
$as( 0, true );
$ok( str_contains( $page( array( 'p' => $job ) ), 'wp-login.php' ), 'a guest still goes to the login page' );
$as( $cand, true );
$ok( '' === $page( array( 'p' => $job ) ), 'a member with access is not sent anywhere' );
remove_filter( 'wcb_hold_page_url', $clear, 99 );

WP_CLI::log( '=== Members ===' );
$as( $cand, true );
$r = $get( "/wcb/v1/jobs/{$job}" );
$ok( 200 === $r->get_status() && $has( $r->get_data() ), 'a member reads the job' );
$ok( 'private, no-cache' === ( $r->get_headers()['Cache-Control'] ?? '' ), 'and their answer stays out of shared caches' );
$ok( str_contains( (string) wp_json_encode( $get( '/wp/v2/search', $search )->get_data() ), 'Welder' ), 'and finds it in search' );
$as( $held, true );
$ok( 403 === $get( "/wcb/v1/jobs/{$job}" )->get_status(), 'a member the site refuses gets 403, not 401' );
$ok( 200 === $get( "/wcb/v1/candidates/{$held}" )->get_status(), 'but still reads their own profile' );
$ok( ! str_contains( do_blocks( '<!-- wp:wp-career-board/job-listings /-->' ), 'Sign in' ), 'and is not told to sign in again' );
foreach ( array( 'bookmarks', 'saved-companies', 'saved-resumes', 'matches' ) as $list ) {
	$status = $get( "/wcb/v1/candidates/{$held}/{$list}" )->get_status();
	$ok( 403 === $status || ( 'matches' === $list && 404 === $status ), "nor reads jobs or companies through {$list}" );
}
$ok( 403 === $get( "/wcb/v1/jobs/{$job}/bookmark", array(), 'POST' )->get_status() && ! get_user_meta( $held, '_wcb_bookmark' ), 'nor saves a job' );
$ok( 'wcb_login_required' === ( $get( "/wcb/v1/jobs/{$job}/ai-cover-letter", array(), 'POST' )->get_data()['code'] ?? '' ), 'nor has a cover letter written from a job' );
$as( $emp, true );
$hold = static fn( bool $allowed, int $id ): bool => $allowed && $id !== $emp;
add_filter( 'wcb_content_can_access', $hold, 11, 2 );
$as( $emp, true );
$ok( 200 === $get( "/wcb/v1/employers/{$firm}" )->get_status() && 200 === $get( "/wcb/v1/jobs/{$job}" )->get_status() && 403 === $get( '/wcb/v1/jobs' )->get_status(), 'an employer the site refuses keeps their own company and job, not the list' );
remove_filter( 'wcb_content_can_access', $hold, 11 );
$as( $emp, true );
$r = $get( "/wcb/v1/employers/{$firm}/jobs" );
$ok( 200 === $r->get_status() && $has( $r->get_data() ), 'an employer still reads their jobs (' . $r->get_status() . ')' );

WP_CLI::log( '=== Owner reopens, and background jobs ===' );
$as( 0, true );
add_filter( 'wcb_require_login_for_content', '__return_false', 99 );
$as( 0, true );
$r = $get( "/wcb/v1/jobs/{$job}" );
$ok( 200 === $r->get_status() && str_starts_with( (string) $r->get_headers()['Cache-Control'], 'public' ), 'returning false from the first filter opens the board again' );
remove_filter( 'wcb_require_login_for_content', '__return_false', 99 );
$as( 0, true );
$found = \WCB\Modules\Jobs\JobSearch::run( \WCB\Modules\Jobs\JobSearch::query_args( array( 'search' => $word ) ) )->posts;
$ok( 1 === count( $found ), 'the shared job search still works for background jobs with the wall up' );
update_post_meta( $job, '_wcb_deadline', gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) );
do_action( 'wcb_check_job_expiry' );
clean_post_cache( $job );
$ok( 'publish' !== get_post_status( $job ), 'the hourly expiry run still ends a job (' . get_post_status( $job ) . ')' );

foreach ( array( ...array_values( $pics ), $job, $firm, $cv, $heldj, $other ) as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_term( (int) $term['term_id'], 'wcb_category' );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array( $emp, $cand, $held ) as $id ) {
	wp_delete_user( $id );
}

WP_CLI::log( "{$pass} passed, {$fail} failed" );
exit( $fail ? 1 : 0 );
