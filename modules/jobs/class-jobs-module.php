<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Jobs module — registers wcb_job CPT and all job taxonomies.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Jobs module class.
 *
 * @since 1.0.0
 */
final class JobsModule {

	/**
	 * Job taxonomies that get a term archive showing the scoped listing.
	 *
	 * @var string[]
	 */
	public const TAXONOMIES = array( 'wcb_category', 'wcb_job_type', 'wcb_tag', 'wcb_location', 'wcb_experience' );

	/**
	 * One-minute cookie set on logout; its value is the site (blog) ID whose
	 * job form drafts the next page removes from the browser.
	 *
	 * @var string
	 */
	public const CLEAR_DRAFTS_COOKIE = 'wcb_clear_drafts';

	/**
	 * Boot the module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'register_taxonomies' ) );
		add_filter( 'template_include', array( $this, 'single_job_template' ) );
		add_filter( 'template_include', array( $this, 'taxonomy_archive_template' ) );
		add_filter( 'the_content_feed', array( $this, 'append_job_meta_to_feed' ) );
		add_filter( 'the_content', array( $this, 'inject_job_single' ) );
		add_filter( 'body_class', array( $this, 'add_job_body_class' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'literal_description' ), 10, 3 );
		add_action( 'delete_user', array( self::class, 'on_author_deleted' ), 10, 2 );
		add_action(
			'remove_user_from_blog',
			static function ( $user_id, $blog_id, $reassign ): void {
				self::on_author_deleted( (int) $user_id, $reassign );
			},
			10,
			3
		);
		JobSearch::boot();
		// Any job save (REST, wp-admin, cron, CLI) invalidates the cached REST
		// job lists. Registered here, not with the REST routes, which only
		// load on REST requests.
		$bump_jobs_cache = static function (): void {
			update_option( 'wcb_jobs_cache_v', (int) get_option( 'wcb_jobs_cache_v', 0 ) + 1, false );
		};
		add_action( 'save_post_wcb_job', $bump_jobs_cache );
		// A permanent delete fires no save_post, so a deleted job would linger in cached lists.
		add_action(
			'deleted_post',
			static function ( $post_id, $post ) use ( $bump_jobs_cache ): void {
				if ( $post instanceof \WP_Post && 'wcb_job' === $post->post_type ) {
					$bump_jobs_cache();
				}
			},
			10,
			2
		);
		// Member blocking on the SSR frontend. REST already excludes blocked
		// authors (class-jobs-endpoint.php author__not_in / is_hidden); mirror it
		// on the server-rendered listings + single job so a blocked employer's
		// jobs don't leak on the pretty permalink or archive.
		add_filter( 'wcb_job_listings_query_args', array( $this, 'exclude_blocked_authors' ) );
		add_action( 'template_redirect', array( $this, 'guard_hidden_single' ) );
		add_action( 'wp_logout', array( self::class, 'flag_draft_cleanup' ) );
		add_action( 'login_enqueue_scripts', array( self::class, 'enqueue_draft_cleanup' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_draft_cleanup' ) );
	}

	/**
	 * `wp_insert_post_data`: keep "[" as a character in a job's description,
	 * unless both the job's author and the person changing the text may use
	 * unfiltered HTML.
	 *
	 * A save that leaves the text alone (a status change by cron) keeps it. That
	 * is read from the unsanitized data, because kses may rewrite the text.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be saved.
	 * @param array<string, mixed> $postarr Sanitized data passed to wp_insert_post().
	 * @param array<string, mixed> $raw     The same data before sanitizing.
	 * @return array<string, mixed>
	 */
	public static function literal_description( array $data, array $postarr, array $raw = array() ): array {
		if ( 'wcb_job' !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		$old     = get_post( (int) ( $postarr['ID'] ?? 0 ) ? (int) $postarr['ID'] : -1 );
		$same    = $old && wp_unslash( (string) ( $raw['post_content'] ?? '' ) ) === $old->post_content;
		$trusted = ! $old || user_can( (int) $old->post_author, 'unfiltered_html' ); // phpcs:ignore WordPress.WP.Capabilities -- a property of the author, not a permission gate.
		if ( ! $trusted || ( ! $same && ! current_user_can( 'unfiltered_html' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities -- the core capability that decides who may save raw HTML.
			$data['post_content'] = \WCB\Core\Text::literal_brackets( (string) $data['post_content'] );
		}
		return $data;
	}

	/**
	 * Before WordPress gives a deleted member's jobs to another user, keep "["
	 * in their descriptions as a character. WordPress moves them in one query,
	 * so no post filter runs.
	 *
	 * @since 1.8.7
	 *
	 * @param int      $user_id  User being deleted.
	 * @param int|null $reassign User receiving the content, or null.
	 * @return void
	 */
	public static function on_author_deleted( int $user_id, $reassign ): void {
		if ( ! $reassign || user_can( $user_id, 'unfiltered_html' ) ) { // phpcs:ignore WordPress.WP.Capabilities -- a property of the author, not a permission gate.
			return;
		}
		global $wpdb;
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every status, in batches; the author index covers it.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_author = %d AND post_type = 'wcb_job' AND ID > %d AND post_content LIKE %s ORDER BY ID LIMIT 200", $user_id, $last, '%[%' ) );
			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				$text = \WCB\Core\Text::literal_brackets( $row->post_content );
				if ( $text !== $row->post_content ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $text ), array( 'ID' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- wp_update_post() would mail and re-date every job.
					clean_post_cache( $last );
				}
			}
		} while ( $rows );
	}

	/**
	 * Ask the next page to remove this site's job form drafts.
	 *
	 * The drafts live in the browser's localStorage, which only page script
	 * can clear, so an explicit logout leaves a one-minute cookie the next
	 * page (normally the sign-in screen) acts on. A session that simply
	 * expires keeps its draft for when the employer signs back in.
	 *
	 * @since 1.8.4
	 * @return void
	 */
	public static function flag_draft_cleanup(): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::CLEAR_DRAFTS_COOKIE,
			(string) get_current_blog_id(),
			array(
				'expires'  => time() + MINUTE_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false, // The page script reads and expires it.
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Load the draft cleanup script on the page after a logout.
	 *
	 * @since 1.8.4
	 * @return void
	 */
	public static function enqueue_draft_cleanup(): void {
		if ( ! isset( $_COOKIE[ self::CLEAR_DRAFTS_COOKIE ] ) ) {
			return;
		}
		wp_enqueue_script( 'wcb-clear-drafts', WCB_URL . 'assets/js/wcb-clear-drafts.js', array(), WCB_VERSION, array( 'strategy' => 'defer' ) );
	}

	/**
	 * Drop authors the current viewer has blocked (or who blocked them) from the
	 * server-rendered job listings. Mirrors the REST list filter so member
	 * blocking is enforced on the Find Jobs block + CPT archive, not just the
	 * REST-driven pagination. No-op for guests / viewers with no blocks.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $args WP_Query args for the listings query.
	 * @return array<string, mixed>
	 */
	public function exclude_blocked_authors( array $args ): array {
		return \WCB\Core\Blocks::exclude( $args, get_current_user_id() );
	}

	/**
	 * 404 a single job or company whose owner is hidden from the current viewer,
	 * so a blocked employer's pages are not reachable via their permalinks.
	 * Mirrors the REST 404s of GET /jobs/{id} and GET /employers/{id}.
	 *
	 * @since 1.7.0
	 * @since 1.8.7 Companies too.
	 * @return void
	 */
	public function guard_hidden_single(): void {
		if ( ! is_singular( array( 'wcb_job', 'wcb_company' ) ) ) {
			return;
		}
		$wcb_post   = get_queried_object();
		$wcb_viewer = get_current_user_id();
		$wcb_hidden = 'wcb_company' === $wcb_post->post_type
			? \WCB\Modules\Employers\EmployersModule::is_hidden_company( $wcb_post, $wcb_viewer )
			: \WCB\Core\Blocks::is_hidden( $wcb_viewer, (int) $wcb_post->post_author );
		if ( $wcb_hidden ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * Replace default post content with the job-single block on single wcb_job pages.
	 *
	 * Mirrors `Employers_Module::inject_company_profile()` and Pro's
	 * `Resume_Module::inject_resume_block()`. With this filter in place the
	 * single-wcb_job template can render via the standard WP loop +
	 * `the_content()`, which keeps theme typography (`.entry-content` wrappers)
	 * applied — eliminating the font/size divergence between `/find-jobs/`
	 * (page, runs `the_content`) and `/jobs/{slug}/` (single, was bypassing
	 * it when the template emitted `do_blocks( '<!-- wp:... /-->' )` directly).
	 *
	 * Guarded to the main loop on the singular wcb_job query so block calls
	 * elsewhere (REST, search excerpts, oEmbed previews) keep the post body
	 * verbatim.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed  $content Original post content.
	 * @return mixed Block-rendered output or original content.
	 */
	public function inject_job_single( $content ) {
		if ( ! is_string( $content ) ) {
			return $content; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_singular( 'wcb_job' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		return render_block(
			array(
				'blockName'    => 'wp-career-board/job-single',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * Add wcb-job-page body class on wcb_job single pages.
	 *
	 * Enables the block stylesheet to suppress any active theme's sidebar and
	 * duplicate post title so the layout works consistently across all themes.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $classes Existing body classes.
	 * @return string[]
	 */
	public function add_job_body_class( array $classes ): array {
		if ( is_singular( 'wcb_job' ) ) {
			$classes[] = 'wcb-job-page';
		}
		return $classes;
	}

	/**
	 * Append salary, location, and company metadata to job feed items.
	 *
	 * Only fires when the current post is a wcb_job and we're in a feed context.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $content Post content being sent to the feed.
	 * @return mixed
	 */
	public function append_job_meta_to_feed( $content ) {
		if ( ! is_string( $content ) ) {
			return $content; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_feed() || get_post_type() !== 'wcb_job' ) {
			return $content;
		}

		$id   = get_the_ID();
		$meta = array();

		$company = \WCB\Core\CompanyMetaShape::name_for_job( get_post() );
		if ( $company ) {
			$meta[] = esc_html__( 'Company', 'wp-career-board' ) . ': ' . esc_html( $company );
		}

		$location_terms = \WCB\Core\Locations::place_names( wp_get_object_terms( (int) $id, 'wcb_location' ) );
		if ( $location_terms ) {
			$meta[] = esc_html__( 'Location', 'wp-career-board' ) . ': ' . esc_html( implode( ', ', $location_terms ) );
		}

		$type_terms = wp_get_object_terms( (int) $id, 'wcb_job_type', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $type_terms ) && $type_terms ) {
			$meta[] = esc_html__( 'Type', 'wp-career-board' ) . ': ' . esc_html( implode( ', ', $type_terms ) );
		}

		$sal_min  = (string) get_post_meta( $id, '_wcb_salary_min', true );
		$sal_max  = (string) get_post_meta( $id, '_wcb_salary_max', true );
		$currency = (string) get_post_meta( $id, '_wcb_salary_currency', true );
		if ( $sal_min && $sal_max ) {
			$meta[] = esc_html__( 'Salary', 'wp-career-board' ) . ': ' . esc_html( $currency . ' ' . number_format( (int) $sal_min ) . ' – ' . number_format( (int) $sal_max ) );
		}

		$deadline = \WCB\Core\JobDeadline::label( $id );
		if ( $deadline ) {
			$meta[] = esc_html__( 'Apply by', 'wp-career-board' ) . ': ' . esc_html( $deadline );
		}

		if ( ! $meta ) {
			return $content;
		}

		$header = '<ul>' . implode( '', array_map( fn( $line ) => '<li>' . $line . '</li>', $meta ) ) . '</ul>';
		return $header . $content;
	}

	/**
	 * Render single wcb_job pages using the wcb/job-single block.
	 *
	 * Ensures every theme displays the full job detail view (apply button,
	 * sidebar, company card) instead of the raw post content.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $template Current template path.
	 * @return mixed
	 */
	public function single_job_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_singular( 'wcb_job' ) ) {
			return $template;
		}
		// A theme's own single-wcb_job.php wins, as do the bundled Reign /
		// BuddyX Pro integration templates. See TemplateOverride: the old check
		// was a plugin-path sniff, so a theme template was silently replaced.
		if ( \WCB\Core\TemplateOverride::keep( $template, 'single-wcb_job.php' ) ) {
			return $template;
		}
		$override = plugin_dir_path( __FILE__ ) . 'templates/single-wcb_job.php';
		return file_exists( $override ) ? $override : $template;
	}

	/**
	 * Serve the job-listings block for all WCB taxonomy archive pages.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $template Current template path.
	 * @return mixed
	 */
	public function taxonomy_archive_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_tax( array( 'wcb_category', 'wcb_job_type', 'wcb_tag', 'wcb_location', 'wcb_experience' ) ) || \WCB\Core\TemplateOverride::block_theme() ) {
			return $template;
		}
		$override = plugin_dir_path( __FILE__ ) . 'templates/archive-tax.php';
		return file_exists( $override ) ? $override : $template;
	}

	/**
	 * Register the wcb_job post type.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			'wcb_job',
			array(
				'labels'          => array(
					'name'                  => __( 'Jobs', 'wp-career-board' ),
					'singular_name'         => __( 'Job', 'wp-career-board' ),
					'add_new_item'          => __( 'Add New Job', 'wp-career-board' ),
					'edit_item'             => __( 'Edit Job', 'wp-career-board' ),
					'view_item'             => __( 'View job', 'wp-career-board' ),
					'search_items'          => __( 'Search jobs', 'wp-career-board' ),
					'not_found'             => __( 'No jobs found.', 'wp-career-board' ),
					'not_found_in_trash'    => __( 'No jobs found in Trash.', 'wp-career-board' ),
					// Listings and the job page show the company logo; a job's own
					// image is only the preview when the job is shared (og:image).
					'featured_image'        => __( 'Share image', 'wp-career-board' ),
					'set_featured_image'    => __( 'Set share image', 'wp-career-board' ),
					'remove_featured_image' => __( 'Remove share image', 'wp-career-board' ),
					'use_featured_image'    => __( 'Use as share image', 'wp-career-board' ),
				),
				'public'          => true,
				'show_in_rest'    => true,
				'show_in_menu'    => false,
				'supports'        => array( 'title', 'editor', 'thumbnail', 'custom-fields' ),
				'rewrite'         => array(
					'slug'       => 'jobs',
					'with_front' => false,
				),
				'has_archive'     => 'jobs',
				'menu_icon'       => 'dashicons-portfolio',
				'capability_type' => array( 'wcb_job', 'wcb_jobs' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Register all job-related taxonomies.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_taxonomies(): void {
		register_taxonomy(
			'wcb_category',
			'wcb_job',
			array(
				'label'             => _x( 'Job Categories', 'taxonomy general name', 'wp-career-board' ),
				'labels'            => self::taxonomy_labels( _x( 'Job Categories', 'taxonomy general name', 'wp-career-board' ), __( 'Job Category', 'wp-career-board' ), true ),
				'hierarchical'      => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'job-category' ),
				'show_admin_column' => true,
				'show_in_nav_menus' => true,
			)
		);

		register_taxonomy(
			'wcb_job_type',
			'wcb_job',
			array(
				'label'             => __( 'Job Types', 'wp-career-board' ),
				'labels'            => self::taxonomy_labels( __( 'Job Types', 'wp-career-board' ), _x( 'Job Type', 'taxonomy singular name', 'wp-career-board' ), false ),
				'hierarchical'      => false,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'job-type' ),
				'show_admin_column' => true,
				'show_in_nav_menus' => true,
			)
		);

		register_taxonomy(
			'wcb_tag',
			'wcb_job',
			array(
				'label'        => __( 'Job Tags', 'wp-career-board' ),
				'labels'       => self::taxonomy_labels( __( 'Job Tags', 'wp-career-board' ), __( 'Job Tag', 'wp-career-board' ), false ),
				'hierarchical' => false,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'job-tag' ),
			)
		);

		register_taxonomy(
			'wcb_location',
			'wcb_job',
			array(
				'label'             => __( 'Locations', 'wp-career-board' ),
				'labels'            => self::taxonomy_labels( __( 'Locations', 'wp-career-board' ), __( 'Location', 'wp-career-board' ), true ),
				'hierarchical'      => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'job-location' ),
				'show_admin_column' => true,
				'show_in_nav_menus' => true,
			)
		);

		register_taxonomy(
			'wcb_experience',
			'wcb_job',
			array(
				'label'        => __( 'Experience Levels', 'wp-career-board' ),
				'labels'       => self::taxonomy_labels( __( 'Experience Levels', 'wp-career-board' ), __( 'Experience Level', 'wp-career-board' ), false ),
				'hierarchical' => false,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'job-experience' ),
			)
		);
	}

	/**
	 * The full label set for a job taxonomy. Passing only `label` leaves every
	 * other label at WordPress's generic "Category" / "Tag" text (Edit Category,
	 * Add New Tag) on all five screens.
	 *
	 * @since 1.8.0
	 *
	 * @param string $plural       Plural name, e.g. "Job Types".
	 * @param string $singular     Singular name, e.g. "Job Type".
	 * @param bool   $hierarchical Whether terms have parents.
	 * @return array<string, string>
	 */
	private static function taxonomy_labels( string $plural, string $singular, bool $hierarchical ): array {
		$labels = array(
			'name'                  => $plural,
			'singular_name'         => $singular,
			'menu_name'             => $plural,
			/* translators: %s: plural name, e.g. "Job Types". */
			'search_items'          => sprintf( __( 'Search %s', 'wp-career-board' ), $plural ),
			/* translators: %s: plural name, e.g. "Job Types". */
			'all_items'             => sprintf( __( 'All %s', 'wp-career-board' ), $plural ),
			/* translators: %s: singular name, e.g. "Job Type". */
			'edit_item'             => sprintf( __( 'Edit %s', 'wp-career-board' ), $singular ),
			/* translators: %s: singular name, e.g. "Job Type". */
			'view_item'             => sprintf( __( 'View %s', 'wp-career-board' ), $singular ),
			/* translators: %s: singular name, e.g. "Job Type". */
			'update_item'           => sprintf( __( 'Update %s', 'wp-career-board' ), $singular ),
			/* translators: %s: singular name, e.g. "Job Type". */
			'add_new_item'          => sprintf( __( 'Add New %s', 'wp-career-board' ), $singular ),
			/* translators: %s: singular name, e.g. "Job Type". */
			'new_item_name'         => sprintf( __( 'New %s Name', 'wp-career-board' ), $singular ),
			/* translators: %s: plural name, lower case, e.g. "job types". */
			'not_found'             => sprintf( __( 'No %s found.', 'wp-career-board' ), mb_strtolower( $plural ) ),
			/* translators: %s: plural name, lower case, e.g. "job types". */
			'no_terms'              => sprintf( __( 'No %s', 'wp-career-board' ), mb_strtolower( $plural ) ),
			/* translators: %s: plural name, e.g. "Job Types". */
			'back_to_items'         => sprintf( __( '&larr; Go to %s', 'wp-career-board' ), $plural ),
			/* translators: %s: plural name, e.g. "Job Types". */
			'items_list'            => sprintf( __( '%s list', 'wp-career-board' ), $plural ),
			/* translators: %s: plural name, e.g. "Job Types". */
			'items_list_navigation' => sprintf( __( '%s list navigation', 'wp-career-board' ), $plural ),
		);
		if ( $hierarchical ) {
			/* translators: %s: singular name, e.g. "Job Category". */
			$labels['parent_item'] = sprintf( __( 'Parent %s', 'wp-career-board' ), $singular );
			/* translators: %s: singular name, e.g. "Job Category". */
			$labels['parent_item_colon'] = sprintf( __( 'Parent %s:', 'wp-career-board' ), $singular );
		} else {
			/* translators: %s: plural name, lower case, e.g. "job tags". */
			$labels['popular_items'] = sprintf( __( 'Popular %s', 'wp-career-board' ), $plural );
			/* translators: %s: plural name, lower case, e.g. "job tags". */
			$labels['separate_items_with_commas'] = sprintf( __( 'Separate %s with commas', 'wp-career-board' ), mb_strtolower( $plural ) );
			/* translators: %s: plural name, lower case, e.g. "job tags". */
			$labels['add_or_remove_items'] = sprintf( __( 'Add or remove %s', 'wp-career-board' ), mb_strtolower( $plural ) );
			/* translators: %s: plural name, lower case, e.g. "job tags". */
			$labels['choose_from_most_used'] = sprintf( __( 'Choose from the most used %s', 'wp-career-board' ), mb_strtolower( $plural ) );
		}
		return $labels;
	}
}
