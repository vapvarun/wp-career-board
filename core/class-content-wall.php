<?php
/**
 * Login wall for a private community.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps jobs, companies and resumes from visitors who may not see them.
 *
 * Off by default. A host plugin (BuddyNext's Private Community switch) turns it
 * on with `wcb_require_login_for_content` and says who gets through with
 * `wcb_content_can_access`, the two-filter contract Eventonomy, Learnomy and
 * MediaVerse share.
 *
 * It sits on requests only (a page, a block, a REST call, a feed), never in the
 * shared queries: expiry, reminders and member alerts run as user 0.
 *
 * @since 1.8.7
 */
final class ContentWall {

	/**
	 * Post types behind the wall; their taxonomies follow.
	 *
	 * @var string[]
	 */
	private const POST_TYPES = array( 'wcb_job', 'wcb_company', 'wcb_resume' );

	/**
	 * REST reads behind the wall (matched like WordPress matches routes: any case).
	 *
	 * @var string
	 */
	private const REST_READS = '#^/wcb/v1/(jobs(/\d+)?|search|companies|employers/\d+(/jobs)?|candidates/\d+|boards/\d+|resumes(/\d+(/pdf)?)?)$#i';

	/**
	 * REST writes a guest may otherwise make on a job.
	 *
	 * @var string
	 */
	private const REST_WRITES = '#^/wcb/v1/jobs/\d+/(view|apply)$#i';

	/**
	 * Blocks behind the wall. True shows the sign-in card in the block's place;
	 * false shows nothing, because the block sits beside one that does.
	 *
	 * @var array<string, bool>
	 */
	private const BLOCKS = array(
		'wp-career-board/job-listings'           => true,
		'wp-career-board/job-single'             => true,
		'wp-career-board/featured-jobs'          => true,
		'wp-career-board/recent-jobs'            => true,
		'wp-career-board/company-archive'        => true,
		'wp-career-board/company-profile'        => true,
		'wp-career-board/job-search'             => false,
		'wp-career-board/job-search-hero'        => false,
		'wp-career-board/job-filters'            => false,
		'wp-career-board/job-stats'              => false,
		'wp-career-board/job-alert-card'         => false,
		'wp-career-board/similar-companies-card' => false,
	);

	/**
	 * Answer per viewer, for this request.
	 *
	 * @var array<int, bool>
	 */
	private static array $walled = array();

	/**
	 * Hook every surface.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public static function boot(): void {
		// Before redirect_canonical(), whose redirect would name the job.
		add_action( 'template_redirect', array( self::class, 'guard_page' ), 0 );
		add_action( 'pre_get_posts', array( self::class, 'guard_search' ) );
		add_filter( 'pre_render_block', array( self::class, 'guard_block' ), 10, 2 );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'guard_query' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'guard_rest' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'rest_cache_rule' ), 10, 3 );
		add_filter( 'rest_post_search_query', array( self::class, 'guard_query' ) );
		add_filter( 'rest_term_search_query', array( self::class, 'guard_term_query' ) );
		add_filter( 'oembed_request_post_id', array( self::class, 'guard_oembed' ) );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'guard_sitemap' ) );
		add_filter( 'wp_sitemaps_taxonomies', array( self::class, 'guard_sitemap' ) );
	}

	/**
	 * Whether this visitor must be let in first.
	 *
	 * @since 1.8.7
	 *
	 * @param int|null $user_id Viewer; null for the current user, 0 for a guest.
	 * @return bool
	 */
	public static function walled( ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();
		if ( ! isset( self::$walled[ $user_id ] ) ) {
			/**
			 * Filter whether jobs, companies and resumes need a login.
			 *
			 * Return false at a late priority to keep a public job board on a
			 * private community.
			 *
			 * @since 1.8.7
			 *
			 * @param bool $required Default false: public.
			 */
			$required = (bool) apply_filters( 'wcb_require_login_for_content', false );

			/**
			 * Filter whether a viewer gets through the login wall.
			 *
			 * @since 1.8.7
			 *
			 * @param bool $allowed Default: signed in.
			 * @param int  $user_id Viewer, 0 for a guest.
			 */
			self::$walled[ $user_id ] = $required && ! (bool) apply_filters( 'wcb_content_can_access', $user_id > 0, $user_id );
		}
		return self::$walled[ $user_id ];
	}

	/**
	 * Why the content is not shown, in the visitor's terms.
	 *
	 * @return string
	 */
	private static function message(): string {
		return is_user_logged_in()
			? __( 'Your account does not have access to jobs on this site. Contact the site owner if you think this is a mistake.', 'wp-career-board' )
			: __( 'This job board is for members. Sign in to see it.', 'wp-career-board' );
	}

	/**
	 * Taxonomies of the post types behind the wall.
	 *
	 * @return string[]
	 */
	private static function taxonomies(): array {
		return array_values( array_unique( array_merge( ...array_map( 'get_object_taxonomies', self::POST_TYPES ) ) ) );
	}

	/**
	 * Job, company and resume pages, archives, embeds and feeds: a guest signs
	 * in and comes back; a member the site refused is told so.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public static function guard_page(): void {
		if ( ! is_singular( self::POST_TYPES ) && ! is_tax( self::taxonomies() ) && ! array_intersect( (array) get_query_var( 'post_type' ), self::POST_TYPES ) ) {
			return;
		}
		if ( self::walled() ) {
			self::refuse_page();
		}
	}

	/**
	 * End the page request: the sign-in page, or a 401/403 where a sign-in page
	 * cannot help (a feed, an embed, a signed-in member).
	 *
	 * @since 1.8.7
	 *
	 * @param bool $is_page False for a machine-read address, such as an XML feed.
	 * @return void
	 */
	public static function refuse_page( bool $is_page = true ): void {
		nocache_headers();
		if ( ! $is_page || is_user_logged_in() || is_feed() || is_embed() ) {
			wp_die( esc_html( self::message() ), '', array( 'response' => (int) rest_authorization_required_code() ) );
		}
		wp_safe_redirect( wp_login_url( home_url( add_query_arg( array() ) ) ) );
		exit;
	}

	/**
	 * The site search lists nothing from behind the wall.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public static function guard_search( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! self::walled() ) {
			return;
		}
		$any = array( '', 'any' );
		if ( in_array( 'any', (array) $query->get( 'post_type' ), true ) || ( $query->is_search() && in_array( $query->get( 'post_type' ), $any, true ) ) ) {
			$query->set( 'post_type', array_values( array_diff( get_post_types( array( 'exclude_from_search' => false ) ), self::POST_TYPES ) ) );
		}
	}

	/**
	 * Take the post types behind the wall out of a query (REST search, the core
	 * Query Loop block).
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $args WP_Query args.
	 * @return array<string, mixed>
	 */
	public static function guard_query( array $args ): array {
		$types = (array) ( $args['post_type'] ?? array() );
		$open  = array_values( array_diff( $types, self::POST_TYPES ) );
		if ( $open !== array_values( $types ) && self::walled() ) {
			$args['post_type'] = $open;
			if ( ! $open ) {
				$args['post__in'] = array( 0 );
			}
		}
		return $args;
	}

	/**
	 * The same for a REST search of terms.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $args WP_Term_Query args.
	 * @return array<string, mixed>
	 */
	public static function guard_term_query( array $args ): array {
		$taxonomies = (array) ( $args['taxonomy'] ?? array() );
		$open       = array_values( array_diff( $taxonomies, self::taxonomies() ) );
		if ( $open !== array_values( $taxonomies ) && self::walled() ) {
			$args['taxonomy'] = $open;
			if ( ! $open ) {
				$args['object_ids'] = array( 0 );
			}
		}
		return $args;
	}

	/**
	 * No link preview for a page behind the wall. Not 0: get_post( 0 ) is
	 * whichever post is loaded at the time.
	 *
	 * @since 1.8.7
	 *
	 * @param int $post_id Post the link points at.
	 * @return int
	 */
	public static function guard_oembed( $post_id ): int {
		return in_array( get_post_type( (int) $post_id ), self::POST_TYPES, true ) && self::walled() ? -1 : (int) $post_id;
	}

	/**
	 * No sitemap for what is behind the wall.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, object> $types Post types or taxonomies, by name.
	 * @return array<string, object>
	 */
	public static function guard_sitemap( array $types ): array {
		return self::walled() ? array_diff_key( $types, array_flip( self::POST_TYPES ), array_flip( self::taxonomies() ) ) : $types;
	}

	/**
	 * A block behind the wall, placed on any page.
	 *
	 * @since 1.8.7
	 *
	 * @param string|null          $html  Output so far; null renders the block.
	 * @param array<string, mixed> $block Parsed block.
	 * @return string|null
	 */
	public static function guard_block( $html, $block ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( null !== $html || ( ! str_starts_with( $name, 'wcb/' ) && ! str_starts_with( $name, 'wp-career-board/' ) ) || ! self::walled() ) {
			return $html;
		}

		/**
		 * Filter the blocks behind the login wall.
		 *
		 * Block name => true to show the sign-in card in its place, false to
		 * show nothing.
		 *
		 * @since 1.8.7
		 *
		 * @param array<string, bool> $blocks Blocks.
		 */
		$blocks = (array) apply_filters( 'wcb_walled_blocks', self::BLOCKS );
		if ( ! isset( $blocks[ $name ] ) ) {
			return $html;
		}
		if ( ! $blocks[ $name ] ) {
			return '';
		}

		$wcb_gate = array(
			'icon'    => 'briefcase',
			'message' => self::message(),
			'actions' => is_user_logged_in() ? array() : array(
				array(
					'label'   => __( 'Sign in', 'wp-career-board' ),
					'url'     => wp_login_url( home_url( add_query_arg( array() ) ) ),
					'primary' => true,
				),
			),
		);
		// The block never renders, so its own stylesheets do not load; the card's button is in this one.
		wp_enqueue_style( 'wcb-ui' );
		ob_start();
		require WCB_DIR . 'templates/parts/dashboard-gate.php';
		return (string) ob_get_clean();
	}

	/**
	 * Whether a REST request reads (or applies to) what is behind the wall.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function covers( \WP_REST_Request $request ): bool {
		$route = untrailingslashit( $request->get_route() );
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return 1 === preg_match( self::REST_WRITES, $route );
		}
		if ( preg_match( self::REST_READS, $route ) ) {
			return true;
		}
		if ( ! preg_match( '#^/wp/v2/([\w-]+)#i', $route, $match ) ) {
			return false;
		}
		foreach ( array_merge( array_map( 'get_post_type_object', self::POST_TYPES ), array_map( 'get_taxonomy', self::taxonomies() ) ) as $type ) {
			if ( $type && 0 === strcasecmp( (string) ( $type->rest_base ? $type->rest_base : $type->name ), $match[1] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a signed-in member asks for their own profile, company, job or resume,
	 * which stay theirs when the site refuses them everyone else's.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function is_own( \WP_REST_Request $request ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! preg_match( '#^/wcb/v1/(candidates|employers|jobs|resumes)/(\d+)(/jobs|/pdf)?/?$#i', $request->get_route(), $match ) ) {
			return false;
		}
		$id = (int) $match[2];
		// An employer route names a company; only a candidate route names a member.
		return $user_id === ( 'candidates' === strtolower( $match[1] ) ? $id : (int) get_post_field( 'post_author', $id ) );
	}

	/**
	 * Refuse a REST request for what is behind the wall: 401 to a guest (the app
	 * offers sign-in), 403 to a member the site refused (the app ends the
	 * session on a 401).
	 *
	 * @since 1.8.7
	 *
	 * @param mixed                $response Response so far.
	 * @param array<string, mixed> $handler  Route handler.
	 * @param \WP_REST_Request     $request  Request.
	 * @return mixed
	 */
	public static function guard_rest( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::covers( $request ) || ! self::walled() || self::is_own( $request ) ) {
			return $response;
		}
		return new \WP_Error( 'wcb_login_required', self::message(), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * While the wall is up, no shared cache keeps an answer about what is behind it.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_cache_rule( $response, $server, $request ) {
		if ( self::covers( $request ) && self::walled( 0 ) ) {
			$response->header( 'Cache-Control', $response->is_error() ? 'no-store' : 'private, no-cache' );
		}
		return $response;
	}
}
