<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated endpoint name follows project autoloader convention.
/**
 * Jobs REST endpoint — CRUD + bookmark + applications.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Api\Endpoints;

use WCB\Modules\Jobs\JobPayment;
use WCB\Api\RestController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles /wcb/v1/jobs REST routes.
 *
 * Provides full CRUD for job listings, bookmark toggling (non-unique usermeta
 * pattern to avoid race conditions), and per-job application listing.
 *
 * @since 1.0.0
 */
final class JobsEndpoint extends RestController {

	/**
	 * Register all /jobs routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/jobs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'wcb_etag'            => true,
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_write_params(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/jobs/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
					'wcb_etag'            => true,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->get_write_params(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);

		// The job page counts its own view from the browser, so a full-page
		// cache that never runs PHP still counts it. Public, like reading the job.
		register_rest_route(
			$this->namespace,
			'/jobs/(?P<id>\d+)/view',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_view' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$this->namespace,
			'/jobs/(?P<id>\d+)/bookmark',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'toggle_bookmark' ),
				'args'                => array(
					'bookmarked' => array(
						'type'        => 'boolean',
						'description' => 'The state to set. Omit to flip the current state.',
					),
				),
				// wcb/bookmark-jobs, not a bare login check: the ability was
				// declared, granted to wcb_candidate and listed by `wp wcb
				// abilities`, but enforced nowhere, so candidate_requires_role
				// was silently ignored here and a banned member could still
				// bookmark. Identical behaviour by default - candidate_gate()
				// allows any logged-in member unless the setting is on.
				'permission_callback' => static function (): bool {
					return \WCB\Core\Access::can( 'wcb/bookmark-jobs' );
				},
			)
		);

		register_rest_route(
			$this->namespace,
			'/jobs/(?P<id>\d+)/applications',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_applications' ),
				'permission_callback' => array( $this, 'view_applications_permissions_check' ),
				'args'                => array(
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'status'   => array(
						'type'              => 'string',
						'enum'              => array_merge( \WCB\Modules\Applications\ApplicationStatus::all(), array( \WCB\Modules\Applications\ApplicationStatus::FILTER_CLOSED ) ),
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * List published jobs with optional filters.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response|\WP_Error {
		$wcb_status = (string) ( $request->get_param( 'status' ) ?? 'publish' );
		if ( 'publish' !== $wcb_status && ! $this->check_ability( 'wcb/moderate-jobs' ) ) {
			return new \WP_Error( 'wcb_jobs_status_not_allowed', __( 'Only someone who approves jobs can list jobs that are not live.', 'wp-career-board' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! $request->has_param( 'per_page' ) ) {
			$wcb_per_page = \WCB\Admin\Settings::int( 'jobs_per_page' );
			$request->set_param( 'per_page', $wcb_per_page > 0 ? $wcb_per_page : 15 );
		}

		// The schema answers per_page above 100 with a 400, as WordPress's own
		// routes do; this clamp covers a schema widened through the
		// wcb_jobs_collection_params filter.
		$per_page = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?? 15 ) ) );
		$paged    = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );

		$args = array(
			'post_type'      => 'wcb_job',
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'paged'          => $paged,
			'tax_query'      => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'meta_query'     => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);

		// Filters, keyword and sort: the shared search, so the listing's first
		// paint, the archive and alerts mean the same thing by each filter.
		$args = \WCB\Modules\Jobs\JobSearch::query_args( $request->get_params(), $args );

		$author = $request->get_param( 'author' );
		if ( $author ) {
			$args['author'] = (int) $author;
		}
		if ( 'publish' !== $wcb_status ) {
			$args = self::status_args( $args, $wcb_status );
		}

		// Scope to a specific user's bookmarks when the caller passes
		// `saved_by=<user_id>`. Mirrors the Saved tab SSR scope so Load
		// More pages keep returning only bookmarked jobs instead of the
		// site-wide list. An empty bookmark set produces post__in=[0]
		// so WP_Query returns zero rows (not all rows).
		$saved_by = (int) $request->get_param( 'saved_by' );
		if ( $saved_by > 0 ) {
			// A member's bookmarks are theirs: anyone else (including a
			// logged-out visitor) gets an empty list, not someone's saved jobs.
			// Any narrowing a search filter already made (Pro's exact choice
			// match) is kept.
			$can_read         = $saved_by === get_current_user_id() || $this->check_ability( 'wcb/manage-settings' );
			$bookmark_ids     = $can_read ? array_map( 'intval', (array) get_user_meta( $saved_by, '_wcb_bookmark', false ) ) : array();
			$bookmark_ids     = isset( $args['post__in'] ) ? array_values( array_intersect( $bookmark_ids, array_map( 'intval', (array) $args['post__in'] ) ) ) : $bookmark_ids;
			$args['post__in'] = ! empty( $bookmark_ids ) ? $bookmark_ids : array( 0 );
		}

		// Post-meta filters via ?meta_<key>=<value>.
		// Any `_wcb_*` namespaced key is allowed by default (the plugin
		// owns that namespace, no probe risk). Custom or non-WCB meta
		// still needs opt-in via the `wcb_jobs_allowed_meta_filters`
		// filter.
		$allowed_meta = (array) apply_filters( 'wcb_jobs_allowed_meta_filters', array() );
		$seen_keys    = array();
		foreach ( $allowed_meta as $meta_key ) {
			if ( ! is_string( $meta_key ) || '' === $meta_key ) {
				continue;
			}
			$raw = $request->get_param( 'meta_' . $meta_key );
			if ( null === $raw || '' === $raw ) {
				continue;
			}
			$args['meta_query'][]   = array(
				'key'   => $meta_key,
				'value' => is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '',
			);
			$seen_keys[ $meta_key ] = true;
		}
		// Scan request params for the _wcb_* namespace default-allow path.
		foreach ( (array) $request->get_params() as $param_name => $raw ) {
			if ( ! is_string( $param_name ) || ! str_starts_with( $param_name, 'meta__wcb_' ) ) {
				continue;
			}
			$meta_key = substr( $param_name, 5 );
			if ( '' === $meta_key || isset( $seen_keys[ $meta_key ] ) ) {
				continue;
			}
			// Only keys already public in REST: filtering on a private one
			// (apply email, flag status) answered yes/no about its value.
			$registered = get_registered_meta_keys( 'post', 'wcb_job' );
			if ( empty( $registered[ $meta_key ]['show_in_rest'] ) ) {
				continue;
			}
			if ( null === $raw || '' === $raw ) {
				continue;
			}
			$args['meta_query'][] = array(
				'key'   => $meta_key,
				'value' => is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '',
			);
		}

		// Hide jobs from an employer this viewer has blocked (or who blocked them).
		// Added before the cache key so the transient fragments per blocklist and a
		// shared cache never leaks a blocked employer's jobs.
		$wcb_hidden_authors = \WCB\Core\Blocks::hidden_author_ids( $this->current_user_id() );
		if ( ! empty( $wcb_hidden_authors ) ) {
			$args['author__not_in'] = $wcb_hidden_authors;
		}

		$cache_key = $this->get_items_cache_key( $args );
		// A moderator's list is read fresh: approving a job must take it off the list at once.
		$cached_value = 'publish' === $wcb_status ? get_transient( $cache_key ) : false;

		if ( false !== $cached_value && is_array( $cached_value ) ) {
			return $this->build_jobs_response(
				(array) ( $cached_value['jobs'] ?? array() ),
				(int) ( $cached_value['total'] ?? 0 ),
				(int) ( $cached_value['pages'] ?? 0 ),
				$paged
			);
		}

		$query = \WCB\Modules\Jobs\JobSearch::run( $args );

		// Prime caches before the prepare loop so per-post get_post_meta() and
		// get_the_terms() inside prepare_item_for_response_array() hit the
		// object cache instead of round-tripping the DB N times.
		$wcb_post_ids = wp_list_pluck( $query->posts, 'ID' );
		if ( ! empty( $wcb_post_ids ) ) {
			update_meta_cache( 'post', $wcb_post_ids );
			update_object_term_cache(
				$wcb_post_ids,
				array( 'wcb_category', 'wcb_job_type', 'wcb_location', 'wcb_experience', 'wcb_tag' )
			);
		}

		\WCB\Core\CompanyMetaShape::prime_for_jobs( $query->posts );
		$jobs = array_map( fn( \WP_Post $post ): array => $this->prepare_item_for_response_array( $post, true ), $query->posts );

		/**
		 * Filter the job rows of a list page before they are stored.
		 *
		 * The stored rows are served to every visitor for up to 5 minutes, so
		 * add nothing here that only this viewer may see. Use
		 * wcb_jobs_viewer_rows for that.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $jobs    Prepared job rows.
		 * @param \WP_Query                        $query   The jobs query.
		 * @param \WP_REST_Request                 $request Full request object.
		 */
		$jobs = (array) apply_filters( 'wcb_jobs_post_filter', $jobs, $query, $request );

		if ( 'publish' === $wcb_status ) {
			set_transient(
				$cache_key,
				array(
					'jobs'  => $jobs,
					'total' => (int) $query->found_posts,
					'pages' => (int) $query->max_num_pages,
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		return $this->build_jobs_response( $jobs, (int) $query->found_posts, (int) $query->max_num_pages, $paged );
	}

	/**
	 * Statuses a moderator can list jobs by: the views of the Jobs screen.
	 *
	 * @since 1.9.0
	 */
	public const LIST_STATUSES = array( 'publish', 'pending', 'draft', 'closed', 'expired', 'rejected', 'reported', 'awaiting_payment', 'trash', 'any' );

	/**
	 * Narrow a job search to one of LIST_STATUSES.
	 *
	 * @param array<string, mixed> $args   WP_Query args.
	 * @param string               $status Status.
	 * @return array<string, mixed>
	 */
	private static function status_args( array $args, string $status ): array {
		$every               = array( 'publish', 'pending', 'draft', 'wcb_expired', 'wcb_closed' );
		$args['post_status'] = match ( $status ) {
			'closed'           => 'wcb_closed',
			'expired'          => 'wcb_expired',
			'rejected'         => 'draft',
			'awaiting_payment' => 'pending',
			'any'              => $every,
			'reported'         => array_merge( $every, array( 'trash' ) ),
			default            => $status,
		};
		$marks = array(
			'rejected'         => array(
				'key'     => '_wcb_rejection_reason',
				'compare' => 'EXISTS',
			),
			'reported'         => array(
				'key'   => '_wcb_flag_status',
				'value' => 'open',
			),
			'awaiting_payment' => array(
				'key'   => JobPayment::AWAITING,
				'value' => '1',
			),
		);
		if ( isset( $marks[ $status ] ) ) {
			$args['meta_query'][] = $marks[ $status ];
		}
		return $args;
	}

	/**
	 * Wrap a jobs list page in the standard {jobs, total, pages, has_more} envelope.
	 *
	 * The paging headers come from with_paging(): the WordPress-standard
	 * X-WP-Total / X-WP-TotalPages, plus the older X-WCB-* pair.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int, array<string, mixed>> $jobs  Prepared job rows.
	 * @param int                              $total Total matching posts.
	 * @param int                              $pages Total page count.
	 * @param int                              $paged Current page number.
	 * @return \WP_REST_Response
	 */
	private function build_jobs_response( array $jobs, int $total, int $pages, int $paged ): \WP_REST_Response {
		$jobs = $this->enrich_viewer_state( $jobs );

		/**
		 * Filter the job rows of a list page for the person asking.
		 *
		 * Runs on every request, after the shared rows are read, and its result
		 * is never stored: the place for anything only this viewer may see.
		 *
		 * @since 1.8.7
		 *
		 * @param array<int, array<string, mixed>> $jobs   Prepared job rows.
		 * @param int                              $viewer User asking, 0 for a guest.
		 */
		$jobs     = (array) apply_filters( 'wcb_jobs_viewer_rows', $jobs, $this->current_user_id() );
		$response = rest_ensure_response(
			array(
				'jobs'          => $jobs,
				'total'         => $total,
				'pages'         => $pages,
				'has_more'      => $paged < $pages,
				/*
				 * Additive since 1.5.1. The plural form MUST be resolved server-side:
				 * a script module cannot call _n(), and picking between a seeded
				 * singular/plural pair with `count === 1` is only correct in 2-form
				 * locales (Polish, Russian and Arabic need 3-6 forms).
				 * translators: %s: number of jobs, already localised.
				 */
				'results_label' => sprintf(
					/* translators: %s: number of jobs found, already localised. */
					_n( '%s job found', '%s jobs found', $total, 'wp-career-board' ),
					number_format_i18n( $total )
				),
			)
		);
		$this->with_paging( $response, $total, $pages );
		$response->header( 'Vary', 'Cookie, Authorization' );
		// The body now carries localised strings. A logged-in user may have a
		// different locale from the site, so a shared cache must not reuse their
		// response for anyone else.
		$response->header( 'Cache-Control', is_user_logged_in() ? 'private, max-age=300' : 'public, max-age=300' );
		return $response;
	}

	/**
	 * Add viewer-relative fields to a page of job cards.
	 *
	 * Runs after the query cache (the cached card set is per-query, not
	 * per-user), so this stays out of prepare_item_for_response_array to avoid
	 * poisoning that cache. Batch-fetched: one usermeta read for bookmarks and
	 * one query for this page's applications, never a lookup per row.
	 *
	 * @since 1.7.0
	 *
	 * @since 1.8.7 Public (saved jobs use it), and sends the status label and tone.
	 *
	 * @param array<int, array<string, mixed>> $jobs Prepared job cards; `id`, `author` and `accepting_applications` are read.
	 * @return array<int, array<string, mixed>>
	 */
	public function enrich_viewer_state( array $jobs ): array {
		$uid = $this->current_user_id();

		$job_ids = array();
		foreach ( $jobs as $job ) {
			if ( isset( $job['id'] ) ) {
				$job_ids[] = (int) $job['id'];
			}
		}

		if ( 0 === $uid || empty( $job_ids ) ) {
			$guest_can_apply = 0 === $uid && ! \WCB\Admin\Settings::bool( 'apply_require_login' );
			foreach ( $jobs as &$job ) {
				$job['is_bookmarked']      = false;
				$job['has_applied']        = false;
				$job['application_status'] = null;

				$job['application_status_label'] = null;
				$job['application_status_tone']  = null;
				// An ended job refuses everyone, the same answer POST /apply gives.
				$job['viewer_can_apply'] = $guest_can_apply && ! empty( $job['accepting_applications'] );
			}
			unset( $job );
			return $jobs;
		}

		$bookmarked  = array_fill_keys( array_map( 'intval', (array) get_user_meta( $uid, '_wcb_bookmark', false ) ), true );
		$application = $this->viewer_applications( $uid, $job_ids );
		$can_apply   = $this->check_ability( 'wcb/apply-jobs' );

		foreach ( $jobs as &$job ) {
			$id                        = (int) ( $job['id'] ?? 0 );
			$status                    = $application[ $id ] ?? null;
			$is_owner                  = isset( $job['author'] ) && (int) $job['author'] === $uid;
			$job['is_bookmarked']      = isset( $bookmarked[ $id ] );
			$job['has_applied']        = null !== $status;
			$job['application_status'] = $status;

			// The candidate's own words for it, so a client never makes up its own.
			$words                           = null === $status ? array() : \WCB\Modules\Applications\ApplicationStatus::payload( $status, \WCB\Modules\Applications\ApplicationStatus::AUDIENCE_CANDIDATE );
			$job['application_status_label'] = $words['status_label'] ?? null;
			$job['application_status_tone']  = $words['status_tone'] ?? null;
			$job['viewer_can_apply']         = $can_apply && ! $is_owner && null === $status && ! empty( $job['accepting_applications'] );
		}
		unset( $job );

		return $jobs;
	}

	/**
	 * Map of job ID => the viewer's application status, for a set of jobs.
	 *
	 * One query for the whole page.
	 *
	 * @since 1.7.0
	 *
	 * @param int        $uid     Candidate user ID.
	 * @param array<int> $job_ids Job IDs on the current page.
	 * @return array<int, string>
	 */
	private function viewer_applications( int $uid, array $job_ids ): array {
		$applications = get_posts(
			array(
				'post_type'      => 'wcb_application',
				'post_status'    => 'any',
				'author'         => $uid,
				'posts_per_page' => count( $job_ids ),
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						// String compare (no NUMERIC): _wcb_job_id is stored as a string, so
						// equality is exact and the wcb_meta_key_value index serves it. A
						// NUMERIC type forces CAST(meta_value AS UNSIGNED) and full-scans postmeta.
						'key'     => '_wcb_job_id',
						'value'   => $job_ids,
						'compare' => 'IN',
					),
					// A withdrawn application does not count as applied: the
					// candidate may apply again.
					array(
						'key'     => '_wcb_status',
						'value'   => \WCB\Modules\Applications\ApplicationStatus::WITHDRAWN,
						'compare' => '!=',
					),
				),
			)
		);

		if ( empty( $applications ) ) {
			return array();
		}

		update_postmeta_cache( $applications );

		$map = array();
		foreach ( $applications as $application_id ) {
			$job_id = (int) get_post_meta( (int) $application_id, '_wcb_job_id', true );
			if ( $job_id > 0 ) {
				$map[ $job_id ] = (string) get_post_meta( (int) $application_id, '_wcb_status', true );
			}
		}

		return $map;
	}

	/**
	 * Build a version-namespaced transient key for a job listing query.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args WP_Query args array.
	 * @return string
	 */
	private function get_items_cache_key( array $args ): string {
		$version = (int) get_option( 'wcb_jobs_cache_v', 0 );

		// The cached payload contains localised strings (salary_label, and any
		// other *_label added later), so the key MUST vary by locale. Before
		// 1.5.1 salary_label was hardcoded English and a locale-blind key was
		// harmless; now a de_DE request would serve German labels to the next
		// en_US request for the lifetime of the transient.
		$locale = determine_locale();

		// 'list': before 1.8.7 the stored rows could hold one viewer's private answers; those are never read again.
		return 'wcb_jobs_list_' . $version . '_' . $locale . '_' . md5( (string) wp_json_encode( $args ) );
	}

	/**
	 * Retrieve a single job by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_job' !== $post->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Job not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		// A job in moderation (pending) or a rejected draft is not public.
		// Expose it only to its owner (poster or company owner), a moderator, or
		// an admin — otherwise a guessed ID leaks unapproved content. A closed or
		// expired job stays readable, as its page does (1.8.7).
		if ( ! in_array( $post->post_status, \WCB\Modules\Jobs\JobsMeta::VIEWABLE_STATUSES, true ) ) {
			$is_owner = \WCB\Modules\Employers\EmployersModule::owns_job( $this->current_user_id(), $post );
			if ( ! $is_owner
				&& ! $this->check_ability( 'wcb/moderate-jobs' )
				&& ! $this->check_ability( 'wcb/manage-settings' ) ) {
				return new \WP_Error(
					'wcb_not_found',
					__( 'Job not found.', 'wp-career-board' ),
					array( 'status' => 404 )
				);
			}
		}

		// A blocked employer's job stays hidden even on a direct link — a block
		// the list hides but the detail exposes is not a block.
		if ( \WCB\Core\Blocks::is_hidden( $this->current_user_id(), (int) $post->post_author ) ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Job not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		// The job page counts views of live jobs only.
		if ( 'publish' === $post->post_status ) {
			$this->record_job_view( $post->ID );
		}
		$enriched = $this->enrich_viewer_state( array( $this->prepare_item_for_response_array( $post ) ) );
		// Single job only: `description` stays the text as stored, for editing.
		$single_response = rest_ensure_response( $enriched[0] + array( 'description_html' => \WCB\Core\Text::job_description( $post ) ) + $this->apply_questions( $post->ID ) );
		// Viewer state makes the body user-specific, so it can no longer be
		// shared. Public callers still get a cacheable response.
		$single_response->header( 'Vary', 'Cookie, Authorization' );
		$single_response->header( 'Cache-Control', is_user_logged_in() ? 'private, max-age=300' : 'public, max-age=3600' );
		return $single_response;
	}

	/**
	 * The job's application questions, the ones its web apply form shows.
	 *
	 * Read from the same groups POST /applications checks, so
	 * `apply_questions_required` is true exactly when an apply without
	 * answers would get 400 wcb_required_fields. Single job only: the list
	 * does not ask the filter once per row.
	 *
	 * @since 1.8.7
	 *
	 * @param int $job_id Job post ID.
	 * @return array{apply_questions_required:bool,apply_questions:array<int,array<string,mixed>>}
	 */
	private function apply_questions( int $job_id ): array {
		$groups    = (array) apply_filters( 'wcb_application_form_fields_groups', array(), $job_id );
		$questions = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( is_array( $group ) ? ( $group['fields'] ?? array() ) : array() ) as $field ) {
				$field = is_array( $field ) ? \WCB\Core\FormCustomFields::normalise_field( $field ) : null;
				if ( $field && '' !== $field['key'] && '' !== $field['type'] ) {
					$questions[] = $field;
				}
			}
		}
		return array(
			'apply_questions_required' => array() !== \WCB\Core\FormCustomFields::missing_required( $groups, array() ),
			'apply_questions'          => $questions,
		);
	}

	/**
	 * Create a new job listing.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		// Honeypot check — bots that fill all form fields will include this; real browsers leave it empty.
		if ( ! empty( $request->get_param( 'hp' ) ) ) {
			return new \WP_Error( 'wcb_spam', __( 'Spam detected.', 'wp-career-board' ), array( 'status' => 400 ) );
		}

		$wcb_spam = apply_filters( 'wcb_pre_job_submit', null, $request );
		if ( is_wp_error( $wcb_spam ) ) {
			return $wcb_spam;
		}

		$wcb_deadline_error = $this->deadline_error( $request );
		if ( $wcb_deadline_error ) {
			return $wcb_deadline_error;
		}

		$wcb_category_error = $this->category_limit_error( $request );
		if ( $wcb_category_error ) {
			return $wcb_category_error;
		}

		$wcb_company_error = $this->company_error( $request );
		if ( $wcb_company_error ) {
			return $wcb_company_error;
		}

		// Saved without going live. For whoever approves jobs: an employer's job starts in review or live, as the site is set.
		$wcb_unlisted = in_array( $request->get_param( 'status' ), array( 'draft', 'closed' ), true );
		if ( $wcb_unlisted && ! $this->check_ability( 'wcb/moderate-jobs' ) ) {
			return new \WP_Error( 'wcb_job_status_not_allowed', __( 'Only someone who approves jobs can create one as a draft or closed.', 'wp-career-board' ), array( 'status' => 403 ) );
		}

		$title = \WCB\Core\Text::line_to_save( (string) $request->get_param( 'title' ) );
		if ( empty( $title ) ) {
			return new \WP_Error(
				'wcb_missing_title',
				__( 'Job title is required.', 'wp-career-board' ),
				array( 'status' => 400 )
			);
		}

		// Resolve the board once, before pricing it: a request without board_id
		// used to be priced as "no board" (free) and then saved to the default
		// board, which may be paid.
		$wcb_board_id = \WCB\Modules\Jobs\JobsMeta::sanitize_board_id( $request->get_param( 'board_id' ) );
		$request->set_param( 'board_id', $wcb_board_id );

		$wcb_field_error = $this->salary_error( $request ) ?? \WCB\Core\FormCustomFields::required_error(
			(array) apply_filters( 'wcb_job_form_fields', array(), $wcb_board_id ),
			(array) ( $request->get_param( 'custom_fields' ) ?? array() )
		);
		if ( $wcb_field_error ) {
			return $wcb_field_error;
		}

		// Credit gate — if board has a credit cost, check employer balance.
		$wcb_credit_cost = (int) apply_filters( 'wcb_board_credit_cost', 0, $wcb_board_id );
		if ( $wcb_credit_cost > 0 && ! $wcb_unlisted && ! JobPayment::is_exempt() ) {
			$wcb_employer_balance = (int) apply_filters( 'wcb_employer_credit_balance', 0, get_current_user_id() );
			// Fast answer for the common case. The charge after insert is the
			// one that counts: it runs under the employer's credit lock.
			if ( $wcb_employer_balance < $wcb_credit_cost ) {
				return JobPayment::insufficient( $wcb_credit_cost, $wcb_employer_balance );
			}
		}

		// Active-job cap. Runs after the credit gate so a credit-priced board
		// answers on price, not quota — the cap only governs free posting.
		$wcb_limit_error = $wcb_unlisted ? null : $this->check_active_job_limit( get_current_user_id(), $request );
		if ( $wcb_limit_error instanceof \WP_Error ) {
			return $wcb_limit_error;
		}

		$status = self::default_status( $request );
		if ( $wcb_unlisted ) {
			$status = 'closed' === $request->get_param( 'status' ) ? 'wcb_closed' : 'draft';
		}

		$wcb_post_data = array(
			'post_type'    => 'wcb_job',
			'post_title'   => $title,
			'post_content' => wp_kses_post( (string) ( $request->get_param( 'description' ) ?? '' ) ),
			'post_status'  => $status,
			'post_author'  => get_current_user_id(),
		);

		/**
		 * Filter — abort or modify a job-create write before it happens.
		 *
		 * Return a WP_Error to abort. Return the (possibly modified) post-data
		 * array to continue. Skill §1.2 lifecycle pattern.
		 *
		 * @since 1.1.1
		 *
		 * @param array            $post_data wp_insert_post arg array.
		 * @param \WP_REST_Request $request   The originating REST request.
		 */
		$wcb_post_data = apply_filters( 'wcb_before_create_job', $wcb_post_data, $request );
		if ( is_wp_error( $wcb_post_data ) ) {
			return $wcb_post_data;
		}

		$job_id = wp_insert_post( $wcb_post_data, true );

		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}

		// Postmeta.
		$salary_type_raw  = $request->get_param( 'salary_type' );
		$wcb_deadline_raw = $request->get_param( 'deadline' );
		if ( empty( $wcb_deadline_raw ) ) {
			$wcb_deadline_raw = \WCB\Core\JobDeadline::default_end( $request );
		} else {
			$wcb_deadline_raw = \WCB\Core\JobDeadline::cap( (string) $wcb_deadline_raw, (int) $request->get_param( 'board_id' ) );
		}
		// Values are validated by the route args and normalised by the meta
		// sanitizers registered in JobsMeta.
		$meta = array(
			'_wcb_deadline'        => $wcb_deadline_raw,
			'_wcb_salary_min'      => $request->get_param( 'salary_min' ),
			'_wcb_salary_max'      => $request->get_param( 'salary_max' ),
			'_wcb_salary_currency' => $request->get_param( 'salary_currency' ) ?? '',
			'_wcb_salary_type'     => $salary_type_raw ?? 'yearly',
			'_wcb_remote'          => rest_sanitize_boolean( $request->get_param( 'remote' ) ) ? '1' : '0',
			'_wcb_board_id'        => $wcb_board_id,
		);
		foreach ( $meta as $key => $value ) {
			if ( null !== $value ) {
				update_post_meta( $job_id, $key, $value );
			}
		}

		// Apply destination.
		$wcb_apply_url = \WCB\Core\Text::web_url( (string) ( $request->get_param( 'apply_url' ) ?? '' ) );
		if ( $wcb_apply_url ) {
			update_post_meta( $job_id, '_wcb_apply_url', $wcb_apply_url );
		}
		$wcb_apply_email = sanitize_email( (string) ( $request->get_param( 'apply_email' ) ?? '' ) );
		if ( $wcb_apply_email ) {
			update_post_meta( $job_id, '_wcb_apply_email', $wcb_apply_email );
		}

		// Link the employer's company to the job so the single page can show its
		// description and website. Resolve it through CompanyMetaShape rather than
		// the company id stored on the user: an employer whose company came from
		// an import, an admin or a migration has only the link on the company
		// post, and reading the user's copy left the job orphaned. The dashboard later self-heals the
		// user meta, at which point My Jobs switches to the company-scoped query
		// and the orphaned job disappears from the employer's own list.
		// An employer running several companies picks one (validated above); the
		// rest get their linked company.
		$wcb_company_id = absint( $request->get_param( 'company_id' ) );
		if ( ! $wcb_company_id ) {
			$wcb_company_id = \WCB\Core\CompanyMetaShape::resolve_company_id( get_current_user_id() );
		}
		if ( $wcb_company_id ) {
			$wcb_company = get_post( $wcb_company_id );
			if ( $wcb_company instanceof \WP_Post && 'wcb_company' === $wcb_company->post_type ) {
				update_post_meta( $job_id, '_wcb_company_id', $wcb_company_id );
				update_post_meta( $job_id, '_wcb_company_name', $wcb_company->post_title );
			}
		}

		$this->set_job_terms( $job_id, $request );
		// Manual one-off location string from the form's "Other (enter
		// manually)" path. Insert/attach a matching wcb_location term so the
		// listings filter still indexes the job, and stash the raw label in
		// post meta for display fidelity (term names get sanitized).
		$wcb_loc_custom = sanitize_text_field( (string) ( $request->get_param( 'location_custom' ) ?? '' ) );
		if ( '' !== $wcb_loc_custom ) {
			$wcb_term = term_exists( $wcb_loc_custom, 'wcb_location' );
			if ( ! $wcb_term ) {
				$wcb_term = wp_insert_term( $wcb_loc_custom, 'wcb_location' );
			}
			if ( ! is_wp_error( $wcb_term ) && isset( $wcb_term['term_id'] ) ) {
				wp_set_object_terms( $job_id, array( (int) $wcb_term['term_id'] ), 'wcb_location', true );
				update_post_meta( $job_id, '_wcb_location_custom', $wcb_loc_custom );
			}
		}
		// Persist filter-injected custom fields (Pro Field Builder + add-ons
		// hook wcb_job_form_fields). Mirrors the company / resume custom-field
		// save flow shared via WCB\Core\FormCustomFields — without this the
		// job form posts custom_fields and the endpoint silently drops them.
		$this->save_job_custom_fields( $job_id, $request );

		// Collect the price before the job is announced (emails, activity,
		// alerts all hang off wcb_job_created). A parallel post that spent
		// the same credits first loses here and leaves nothing behind. A job that
		// is not going live is priced when it is published.
		$wcb_paid = $wcb_unlisted ? true : JobPayment::charge( (int) $job_id, 'create' );
		if ( is_wp_error( $wcb_paid ) ) {
			wp_delete_post( (int) $job_id, true );
			return $wcb_paid;
		}

		do_action( 'wcb_job_created', $job_id, $request );

		// Featuring is a separate upgrade: a job that can't be featured is
		// still posted, and the response says why the upgrade didn't happen.
		$wcb_feature_error = '';
		if ( true === rest_sanitize_boolean( $request->get_param( 'featured' ) ) ) {
			$wcb_featured = JobPayment::charge( (int) $job_id, 'feature' );
			if ( is_wp_error( $wcb_featured ) ) {
				$wcb_feature_error = $wcb_featured->get_error_message();
			}
		}

		$wcb_data = $this->prepare_item_for_response_array( get_post( $job_id ) );
		if ( '' !== $wcb_feature_error ) {
			$wcb_data['feature_error'] = $wcb_feature_error;
		}
		// The poster's balance after any charge, so the dashboard updates its
		// Credits badge without a reload (same key as POST /jobs/{id}/feature).
		if ( apply_filters( 'wcb_credits_enabled', false ) ) {
			$wcb_data['balance'] = (int) apply_filters( 'wcb_employer_credit_balance', 0, get_current_user_id() );
		}
		$wcb_response = rest_ensure_response( $wcb_data );
		$wcb_response->set_status( 201 );
		return $wcb_response;
	}

	/**
	 * Update an existing job listing.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_job' !== $post->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Job not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		$wcb_deadline_error = $this->deadline_error( $request, $post );
		if ( $wcb_deadline_error ) {
			return $wcb_deadline_error;
		}

		$wcb_category_error = $this->category_limit_error( $request, $post );
		if ( $wcb_category_error ) {
			return $wcb_category_error;
		}

		$wcb_company_error = $this->company_error( $request, $post );
		if ( $wcb_company_error ) {
			return $wcb_company_error;
		}

		// Every refusal before the first write: the board move below saves.
		if ( null !== $request->get_param( 'title' ) && '' === \WCB\Core\Text::line_to_save( (string) $request->get_param( 'title' ) ) ) {
			return new \WP_Error( 'wcb_missing_title', __( 'Job title is required.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		$wcb_field_error = $this->salary_error( $request, $post->ID );
		if ( ! $wcb_field_error && is_array( $request->get_param( 'custom_fields' ) ) ) {
			$wcb_field_error = \WCB\Core\FormCustomFields::required_error(
				(array) apply_filters( 'wcb_job_form_fields', array(), $request->has_param( 'board_id' ) ? (int) $request->get_param( 'board_id' ) : (int) get_post_meta( $post->ID, '_wcb_board_id', true ) ),
				$request->get_param( 'custom_fields' ),
				$post->ID
			);
		}
		if ( $wcb_field_error ) {
			return $wcb_field_error;
		}

		// A board move changes the price: collect the difference (or hand it
		// back) before anything else changes, and refuse the move if the
		// employer can't pay it.
		$wcb_new_board = $request->get_param( 'board_id' );
		if ( null !== $wcb_new_board ) {
			// One move per job at a time, with the old board read inside the
			// lock: a refused move restored the board it read before another
			// move landed, leaving the job on the dearer board at the cheaper
			// price (Basecamp 10401941213).
			global $wpdb;
			$wcb_move_lock = 'wcb_' . md5( DB_NAME . $wpdb->prefix . 'wcb_board_move_' . $post->ID );
			if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $wcb_move_lock ) ) ) {
				return new \WP_Error(
					'wcb_job_busy',
					__( 'This job is being updated. Please try again in a moment.', 'wp-career-board' ),
					array( 'status' => 409 )
				);
			}
			try {
				$wcb_old_board = (int) get_post_meta( $post->ID, '_wcb_board_id', true );
				// Compare resolved boards: a job with no board meta already lives on the default board.
				if ( \WCB\Modules\Jobs\JobsMeta::sanitize_board_id( $wcb_new_board ) !== \WCB\Modules\Jobs\JobsMeta::sanitize_board_id( $wcb_old_board ) ) {
					update_post_meta( $post->ID, '_wcb_board_id', (int) $wcb_new_board );
					$wcb_paid = JobPayment::charge( $post->ID, 'board_change' );
					if ( is_wp_error( $wcb_paid ) ) {
						update_post_meta( $post->ID, '_wcb_board_id', $wcb_old_board );
						return $wcb_paid;
					}
				}
			} finally {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wcb_move_lock ) );
			}
		}

		$wcb_charge = '';
		$data       = array();
		$title      = $request->get_param( 'title' );
		if ( null !== $title ) {
			$data['post_title'] = \WCB\Core\Text::title_to_save( (string) $title, $post->post_title );
		}
		$desc = $request->get_param( 'description' );
		if ( null !== $desc ) {
			$data['post_content'] = wp_kses_post( $desc );
		}
		$status = $request->get_param( 'status' );
		if ( null !== $status && in_array( $status, array( 'publish', 'draft', 'closed' ), true ) ) {
			// Map the public 'closed' value to the internal wcb_closed post
			// status — keeps the JS layer free of the wcb_ prefix while still
			// using the registered custom status under the hood.
			$data['post_status'] = 'closed' === $status ? 'wcb_closed' : $status;

			// Only moderators publish a listing that has not been approved yet.
			// Live, expired and closed jobs have been through review; anything
			// else (pending, draft, rejected, trash) has not. Closing is limited
			// to reviewed jobs too: a pending job closed and then reopened used
			// to count as a "republish" and went live past the moderation queue.
			$wcb_reviewed  = array( 'publish', 'wcb_expired', 'wcb_closed' );
			$wcb_moderator = $this->check_ability( 'wcb/moderate-jobs' );
			if ( 'closed' === $status && ! $wcb_moderator && ! in_array( $post->post_status, $wcb_reviewed, true ) ) {
				return new \WP_Error(
					'wcb_job_not_live',
					__( 'Only a live job can be closed. Save it as a draft instead.', 'wp-career-board' ),
					array( 'status' => 409 )
				);
			}

			// An employer asking to publish an unreviewed job gets the same
			// status a brand-new submission would (so auto-publish boards still
			// go live), and a rejected job always goes back to review.
			if (
				'publish' === $status
				&& ! in_array( $post->post_status, $wcb_reviewed, true )
				&& ! $wcb_moderator
			) {
				if ( EmployersEndpoint::is_rejected_job( $post ) ) {
					// Rejection refunded the job, so going back to review costs
					// it again (owner decision D2).
					$data['post_status'] = 'pending';
					$wcb_charge          = 'resubmit';
				} else {
					$data['post_status'] = self::default_status( $request, (int) get_post_meta( $post->ID, '_wcb_board_id', true ) );
				}
			}

			// Bringing an expired or closed listing back is a new listing period,
			// so paid boards charge again (Pro prices it, with the
			// wcb_job_republish_credit_cost filter for renewal discounts).
			if ( 'publish' === $status && in_array( $post->post_status, array( 'wcb_expired', 'wcb_closed' ), true ) ) {
				$wcb_charge = 'republish';
				// Its company was removed: going live would list it under a page that is gone.
				$wcb_cur_company = (int) get_post_meta( $post->ID, '_wcb_company_id', true );
				if ( $wcb_cur_company > 0 && ! absint( $request->get_param( 'company_id' ) ) && ! in_array( get_post_status( $wcb_cur_company ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ) {
					return new \WP_Error( 'wcb_company_removed', __( 'This job\'s company was removed. Edit the job to choose another company, then reopen it.', 'wp-career-board' ), array( 'status' => 409 ) );
				}
			}
			// Reopening an ended job starts a new listing period: without a future
			// deadline it would expire again at the next hourly sweep. Covers a
			// job the sweep has not moved yet (still published, deadline passed).
			if (
				'publish' === $status
				&& ( in_array( $post->post_status, array( 'wcb_expired', 'wcb_closed' ), true ) || \WCB\Core\JobDeadline::has_passed( $post->ID ) )
			) {
				$wcb_new_deadline = (string) $request->get_param( 'deadline' );
				if ( '' === $wcb_new_deadline || \WCB\Core\Time::end_of_day_utc( $wcb_new_deadline ) < current_time( 'mysql', true ) ) {
					if ( ! $request->has_param( 'board_id' ) ) {
						$request->set_param( 'board_id', (int) get_post_meta( $post->ID, '_wcb_board_id', true ) );
					}
					$request->set_param( 'deadline', \WCB\Core\JobDeadline::default_end( $request ) );
				}
			}

			// Bringing a listing back to publish occupies a slot, so the cap
			// applies here too. The job is excluded from its own count, so
			// reopening it while under the cap of OTHER live jobs is allowed.
			if ( 'publish' === $status && 'publish' !== $post->post_status ) {
				$wcb_limit_error = $this->check_active_job_limit( (int) $post->post_author, $request, $post->ID );
				if ( $wcb_limit_error instanceof \WP_Error ) {
					return $wcb_limit_error;
				}
			}
		}
		// The person the job belongs to, as the Author box of the job screen sets it.
		$wcb_employer = absint( $request->get_param( 'employer_id' ) );
		if ( $wcb_employer && $this->check_ability( 'wcb/manage-settings' ) ) {
			$data['post_author'] = $wcb_employer;
		}
		if ( ! empty( $data ) ) {
			$data['ID'] = $post->ID;

			/**
			 * Filter — abort or modify a job-update write before it happens.
			 *
			 * @since 1.1.1
			 *
			 * @param array            $data    wp_update_post arg array (with ID set).
			 * @param \WP_Post         $post    The existing job post.
			 * @param \WP_REST_Request $request The originating REST request.
			 */
			$data = apply_filters( 'wcb_before_update_job', $data, $post, $request );
			if ( is_wp_error( $data ) ) {
				return $data;
			}

			if ( '' !== $wcb_charge ) {
				$wcb_paid = JobPayment::charge( $post->ID, $wcb_charge );
				if ( is_wp_error( $wcb_paid ) ) {
					return $wcb_paid;
				}
				if ( 'resubmit' === $wcb_charge ) {
					delete_post_meta( $post->ID, '_wcb_rejection_reason' );
				}
			}

			wp_update_post( $data );

			// Notify when an expired or closed listing was just republished —
			// Pro hooks this to debit credits and refresh the listing window.
			// Free emits the signal; the actual ledger work lives in Pro.
			if (
				isset( $data['post_status'] )
				&& 'publish' === $data['post_status']
				&& in_array( $post->post_status, array( 'wcb_expired', 'wcb_closed' ), true )
			) {
				/**
				 * Fires after an expired or closed job is republished.
				 *
				 * @since 1.2.5
				 *
				 * @param int    $job_id   The republished job's post ID.
				 * @param string $previous The post status the job left.
				 */
				do_action( 'wcb_job_republished', $post->ID, $post->post_status );
			}
		}

		if ( null !== $request->get_param( 'deadline' ) ) {
			$request->set_param(
				'deadline',
				\WCB\Core\JobDeadline::cap(
					(string) $request->get_param( 'deadline' ),
					$request->has_param( 'board_id' ) ? (int) $request->get_param( 'board_id' ) : (int) get_post_meta( $post->ID, '_wcb_board_id', true ),
					(string) get_post_meta( $post->ID, '_wcb_deadline', true )
				)
			);
		}

		// Postmeta — only update keys present in the request.
		$meta_map = array(
			'deadline'        => '_wcb_deadline',
			'salary_min'      => '_wcb_salary_min',
			'salary_max'      => '_wcb_salary_max',
			'salary_currency' => '_wcb_salary_currency',
			'salary_type'     => '_wcb_salary_type',
			'board_id'        => '_wcb_board_id',
		);
		foreach ( $meta_map as $param => $meta_key ) {
			$value = $request->get_param( $param );
			if ( null !== $value ) {
				update_post_meta( $post->ID, $meta_key, $value );
			}
		}

		// Move the job to another company (validated above). 0 means no change.
		$wcb_company_id = absint( $request->get_param( 'company_id' ) );
		if ( $wcb_company_id ) {
			update_post_meta( $post->ID, '_wcb_company_id', $wcb_company_id );
			// Raw title: get_the_title() turns '&' into '&#038;', which the cards print as text.
			update_post_meta( $post->ID, '_wcb_company_name', (string) get_post_field( 'post_title', $wcb_company_id ) );
		}

		// Apply destination — sanitize identically to create_item().
		$apply_url = $request->get_param( 'apply_url' );
		if ( null !== $apply_url ) {
			update_post_meta( $post->ID, '_wcb_apply_url', \WCB\Core\Text::web_url( (string) $apply_url ) );
		}
		$apply_email = $request->get_param( 'apply_email' );
		if ( null !== $apply_email ) {
			update_post_meta( $post->ID, '_wcb_apply_email', sanitize_email( (string) $apply_email ) );
		}
		$remote = $request->get_param( 'remote' );
		if ( null !== $remote ) {
			update_post_meta( $post->ID, '_wcb_remote', rest_sanitize_boolean( $remote ) ? '1' : '0' );
		}

		// Moderators set Featured directly (the admin toggle). Employers buy it
		// through the paid upgrade (Pro), never by writing the flag.
		$wcb_featured = $request->get_param( 'featured' );
		if ( null !== $wcb_featured && $this->check_ability( 'wcb/moderate-jobs' ) ) {
			update_post_meta( $post->ID, '_wcb_featured', rest_sanitize_boolean( $wcb_featured ) ? '1' : '0' );
		}

		$this->set_job_terms( $post->ID, $request );

		// Manual location override — same flow as create_item().
		$wcb_loc_custom = $request->get_param( 'location_custom' );
		if ( null !== $wcb_loc_custom ) {
			$wcb_loc_custom = sanitize_text_field( (string) $wcb_loc_custom );
			if ( '' !== $wcb_loc_custom ) {
				$wcb_term = term_exists( $wcb_loc_custom, 'wcb_location' );
				if ( ! $wcb_term ) {
					$wcb_term = wp_insert_term( $wcb_loc_custom, 'wcb_location' );
				}
				if ( ! is_wp_error( $wcb_term ) && isset( $wcb_term['term_id'] ) ) {
					// Added to the request's own locations; on its own it replaces the job's.
					wp_set_object_terms( $post->ID, array( (int) $wcb_term['term_id'] ), 'wcb_location', $request->has_param( 'locations' ) );
					update_post_meta( $post->ID, '_wcb_location_custom', $wcb_loc_custom );
				}
			} else {
				delete_post_meta( $post->ID, '_wcb_location_custom' );
			}
		}

		// Persist filter-injected custom fields — same flow as create_item().
		// Only touched when the request actually carries custom_fields so a
		// partial PATCH doesn't wipe values the editor didn't resubmit.
		$this->save_job_custom_fields( $post->ID, $request );

		do_action( 'wcb_job_updated', $post->ID, $request );
		return rest_ensure_response( $this->prepare_item_for_response_array( get_post( $post->ID ) ) );
	}

	/**
	 * Attach the request's taxonomy terms to a job.
	 *
	 * The fixed vocabularies (category, type, location, experience) only accept
	 * terms that already exist. Passing slugs straight to wp_set_object_terms()
	 * let any employer create public filter terms on every listing page. Tags
	 * stay free-form: the form collects them as comma-separated text. The
	 * location form's "Other" path creates its term on purpose and is handled
	 * separately.
	 *
	 * @since 1.8.0
	 *
	 * @param int              $job_id  Job post ID.
	 * @param \WP_REST_Request $request Originating request; absent params are left untouched.
	 * @return void
	 */
	private function set_job_terms( int $job_id, \WP_REST_Request $request ): void {
		$taxonomy_map = array(
			'categories' => 'wcb_category',
			'job_types'  => 'wcb_job_type',
			'locations'  => 'wcb_location',
			'experience' => 'wcb_experience',
			'tags'       => 'wcb_tag',
		);

		/**
		 * Filter whether a job submission may create new taxonomy terms.
		 *
		 * @since 1.8.0
		 *
		 * @param bool             $allow   Default: only moderators may.
		 * @param \WP_REST_Request $request Originating request.
		 */
		$allow_new = (bool) apply_filters( 'wcb_job_allow_new_terms', $this->check_ability( 'wcb/moderate-jobs' ), $request );

		foreach ( $taxonomy_map as $param => $taxonomy ) {
			$values = $request->get_param( $param );
			if ( null === $values ) {
				continue;
			}
			if ( 'wcb_tag' === $taxonomy ) {
				wp_set_object_terms( $job_id, \WCB\Core\Taxonomy::ids_for_words( (array) $values, $taxonomy ), $taxonomy );
				continue;
			}
			$terms = array();
			foreach ( (array) $values as $value ) {
				$term = is_numeric( $value )
					? get_term( (int) $value, $taxonomy )
					: get_term_by( 'slug', sanitize_title( (string) $value ), $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$terms[] = $term->term_id;
				} elseif ( $allow_new && '' !== trim( (string) $value ) ) {
					$terms[] = sanitize_text_field( (string) $value );
				}
			}
			wp_set_object_terms( $job_id, $terms, $taxonomy );
		}
	}

	/**
	 * Status an employer's submission gets: published or held for review.
	 *
	 * Shared by create and by an employer publishing a pending/draft job, so
	 * resubmitting can never skip moderation that a new post would face.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request  Originating request.
	 * @param int              $board_id Board the job is on (update path), so the
	 *                                   per-board override sees it even when the
	 *                                   request itself carries no board_id.
	 * @return string 'publish', 'pending' or 'draft'.
	 */
	public static function default_status( \WP_REST_Request $request, int $board_id = 0 ): string {
		// Whoever approves jobs doesn't wait for their own approval.
		if ( \WCB\Core\Access::can( 'wcb/moderate-jobs' ) ) {
			return 'publish';
		}
		$auto_publish = \WCB\Admin\Settings::bool( 'auto_publish_jobs', false );
		$fallback     = $auto_publish ? 'publish' : 'pending';

		if ( $board_id > 0 && null === $request->get_param( 'board_id' ) ) {
			$request = clone $request;
			$request->set_param( 'board_id', $board_id );
		}

		/**
		 * Filter the default post status for a newly submitted job.
		 *
		 * Pro hooks this to honor the per-board <code>moderation</code>
		 * setting (auto / approval) so a board configured as
		 * approval-required forces pending even when the global default is
		 * auto-publish, and vice versa. Free is the source of truth for the
		 * global default; Pro adds the per-board override.
		 *
		 * Allowed return values: <code>publish</code>, <code>pending</code>,
		 * <code>draft</code>. Anything else is coerced back to the input.
		 *
		 * @since 1.2.5
		 *
		 * @param string           $status  Resolved default ('publish' | 'pending').
		 * @param \WP_REST_Request $request The originating REST request.
		 */
		$status = (string) apply_filters( 'wcb_job_default_status', $fallback, $request );
		return in_array( $status, array( 'publish', 'pending', 'draft' ), true ) ? $status : $fallback;
	}

	/**
	 * Reject the request when the employer is already at their active-job cap.
	 *
	 * Opt-in quota for sites that run a free board: `wcb_employer_active_job_limit`
	 * returns 0 (unlimited) unless a site filters it. The cap is skipped entirely
	 * when credits are enabled — paid posting already meters volume, and charging
	 * an employer for a credit and then refusing the post would be the worst of
	 * both models.
	 *
	 * Counted with `posts_per_page => 1` + `found_posts` so a 5,000-listing
	 * agency account costs one COUNT, not 5,000 hydrated posts.
	 *
	 * @since 1.7.1
	 *
	 * @param int              $user_id    Employer whose jobs are counted.
	 * @param \WP_REST_Request $request    Originating request, passed to the limit filter.
	 * @param int              $exclude_id Job being republished, excluded so reopening
	 *                                     an existing listing is not double-counted.
	 * @return \WP_Error|null Error when the cap is reached, null when the post may proceed.
	 */
	private function check_active_job_limit( int $user_id, \WP_REST_Request $request, int $exclude_id = 0 ): ?\WP_Error {
		if ( (bool) apply_filters( 'wcb_credits_enabled', false ) ) {
			return null;
		}

		/**
		 * Filter the maximum number of concurrently active jobs one employer may hold.
		 *
		 * Return 0 (the default) for unlimited. Sites running a free tier cap it
		 * and let Pro credits lift the cap:
		 *
		 *     add_filter( 'wcb_employer_active_job_limit', static fn(): int => 5 );
		 *
		 * @since 1.7.1
		 *
		 * @param int              $limit   Maximum active jobs; 0 = unlimited.
		 * @param int              $user_id Employer user ID.
		 * @param \WP_REST_Request $request Originating REST request.
		 */
		$limit = (int) apply_filters( 'wcb_employer_active_job_limit', 0, $user_id, $request );

		if ( $limit <= 0 ) {
			return null;
		}

		/**
		 * Filter the post statuses that count towards the active-job limit.
		 *
		 * Defaults to published jobs only — pending, draft, expired and closed
		 * listings are not occupying a slot.
		 *
		 * @since 1.7.1
		 *
		 * @param array<int, string> $statuses Post statuses that count.
		 * @param int                $user_id  Employer user ID.
		 */
		$statuses = (array) apply_filters( 'wcb_employer_active_job_statuses', array( 'publish' ), $user_id );

		$query_args = array(
			'post_type'              => 'wcb_job',
			'post_status'            => $statuses,
			'author'                 => $user_id,
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ( $exclude_id > 0 ) {
			$query_args['post__not_in'] = array( $exclude_id );
		}

		$count = (int) ( new \WP_Query( $query_args ) )->found_posts;

		if ( $count < $limit ) {
			return null;
		}

		$message = sprintf(
			/* translators: 1: maximum number of active jobs allowed, 2: number the employer currently has live. */
			_n( 'You can have %1$d active job at a time and currently have %2$d. Close or expire a listing to post a new one.', 'You can have %1$d active jobs at a time and currently have %2$d. Close or expire a listing to post a new one.', $limit, 'wp-career-board' ),
			$limit,
			$count
		);

		/**
		 * Filter the message shown when an employer hits the active-job limit.
		 *
		 * @since 1.7.1
		 *
		 * @param string $message Default copy.
		 * @param int    $limit   The configured cap.
		 * @param int    $count   How many active jobs the employer holds.
		 */
		$message = (string) apply_filters( 'wcb_employer_active_job_limit_message', $message, $limit, $count );

		return new \WP_Error(
			'wcb_active_job_limit',
			$message,
			array(
				'status' => 403,
				'limit'  => $limit,
				'count'  => $count,
			)
		);
	}

	/**
	 * Persist custom-field values posted alongside a job create/update.
	 *
	 * The job form posts `custom_fields` keyed by sanitized field key. The
	 * `wcb_job_form_fields` filter resolves the groups the job's board uses,
	 * the same set the form shows for that board, so only those keys are
	 * written (Basecamp 10439586892).
	 *
	 * @since 1.1.1
	 *
	 * @param int              $job_id  Job post ID.
	 * @param \WP_REST_Request $request Originating REST request.
	 * @return void
	 */
	private function save_job_custom_fields( int $job_id, \WP_REST_Request $request ): void {
		$custom_fields = $request->get_param( 'custom_fields' );
		if ( ! is_array( $custom_fields ) || ! class_exists( '\WCB\Core\FormCustomFields' ) ) {
			return;
		}

		$groups = (array) apply_filters( 'wcb_job_form_fields', array(), (int) get_post_meta( $job_id, '_wcb_board_id', true ) );
		\WCB\Core\FormCustomFields::save_values( $groups, $job_id, $custom_fields );
	}

	/**
	 * Trash a job listing.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_job' !== $post->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Job not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}
		/**
		 * Filter — abort a job-trash operation before it happens.
		 *
		 * Return WP_Error to abort. Default `true` to allow.
		 *
		 * @since 1.1.1
		 *
		 * @param bool|\WP_Error   $can     Whether to proceed.
		 * @param \WP_Post         $post    The job post.
		 * @param \WP_REST_Request $request The originating REST request.
		 */
		$wcb_can_delete = apply_filters( 'wcb_before_delete_job', true, $post, $request );
		if ( is_wp_error( $wcb_can_delete ) ) {
			return $wcb_can_delete;
		}

		wp_trash_post( $post->ID );
		// Allow add-ons to clean up when a job is trashed.
		do_action( 'wcb_job_deleted', $post->ID );
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $post->ID,
			)
		);
	}

	/**
	 * Count a view of a live job, sent by the job page once it loads.
	 *
	 * @since 1.8.2
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function record_view( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_job' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Job not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		$this->record_job_view( $post->ID );
		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Toggle bookmark using non-unique usermeta (one row per bookmarked job).
	 * Send `bookmarked` (true or false) to set the state instead of flipping it.
	 *
	 * Avoids race conditions from reading/writing a single array meta value.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle_bookmark( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user_id = get_current_user_id();
		$job_id  = (int) $request['id'];

		// Check if already bookmarked (non-unique key pattern).
		$existing = get_user_meta( $user_id, '_wcb_bookmark', false );
		$existing = array_map( 'intval', (array) $existing );

		// `bookmarked` is the state the caller wants; without it the call flips the
		// current state, as it always has. A client holding a stale heart cannot
		// then remove a save it meant to add.
		$saved      = in_array( $job_id, $existing, true );
		$bookmarked = null === $request->get_param( 'bookmarked' ) ? ! $saved : rest_sanitize_boolean( $request->get_param( 'bookmarked' ) );
		if ( $bookmarked && ! $saved ) {
			// Only a live item can be saved; removing a save always works, so a member can clear one that has since ended.
			$target = get_post( $job_id );
			if ( ! $target || 'wcb_job' !== $target->post_type || 'publish' !== $target->post_status ) {
				return new \WP_Error( 'wcb_not_found', __( 'Job not found.', 'wp-career-board' ), array( 'status' => 404 ) );
			}
			add_user_meta( $user_id, '_wcb_bookmark', $job_id, false );
		} elseif ( ! $bookmarked && $saved ) {
			delete_user_meta( $user_id, '_wcb_bookmark', $job_id );
		}

		return rest_ensure_response(
			array(
				'bookmarked' => $bookmarked,
				'job_id'     => $job_id,
			)
		);
	}

	/**
	 * List applications for a specific job.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_applications( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$job_id = (int) $request['id'];
		if ( 'wcb_job' !== get_post_type( $job_id ) ) {
			return new \WP_Error( 'wcb_not_found', __( 'Job not found.', 'wp-career-board' ), array( 'status' => 404 ) );
		}
		$per_page = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$paged    = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );
		$status   = (string) $request->get_param( 'status' );

		$query = new \WP_Query(
			array(
				'post_type'      => 'wcb_application',
				'post_status'    => 'any',
				'posts_per_page' => $per_page,
				'paged'          => $paged,
				'meta_query'     => array_filter( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						array(
							'key'   => '_wcb_job_id',
							'value' => $job_id,
						),
						$status ? array(
							'key'     => '_wcb_status',
							'value'   => \WCB\Modules\Applications\ApplicationStatus::filter_statuses( $status ),
							'compare' => 'IN',
						) : null,
					)
				),
			)
		);
		$posts = $query->posts;
		if ( $posts ) {
			// Prime meta cache once so the prepare loop's get_post_meta calls
			// don't issue a query each. Mirrors the job-listings render pattern.
			update_postmeta_cache( wp_list_pluck( $posts, 'ID' ) );

			// Batch-prime the candidate users so the per-row get_user_by() below
			// is a cache hit instead of one user query per application (N+1).
			$wcb_candidate_ids = array();
			foreach ( $posts as $wcb_app ) {
				$wcb_cid = (int) get_post_meta( $wcb_app->ID, '_wcb_candidate_id', true );
				if ( $wcb_cid > 0 ) {
					$wcb_candidate_ids[] = $wcb_cid;
				}
			}
			if ( $wcb_candidate_ids ) {
				cache_users( array_unique( $wcb_candidate_ids ) );
			}
		}

		$wcb_photos = \WCB\Modules\Candidates\CandidatesModule::application_photo_resumes( $posts );

		// The questions this job asked, looked up once for every row.
		$wcb_question_groups = (array) apply_filters( 'wcb_application_form_fields_groups', array(), $job_id );

		$items = array_map(
			static fn ( \WP_Post $p ): array => self::employer_application_item( $p, $wcb_question_groups, $wcb_photos ),
			$posts
		);

		$total    = (int) $query->found_posts;
		$pages    = (int) $query->max_num_pages;
		$has_more = ( $paged * $per_page ) < $total;

		return $this->with_paging(
			rest_ensure_response(
				array(
					'applications' => $items,
					'total'        => $total,
					'pages'        => $pages,
					'has_more'     => $has_more,
					// Per-status totals for the whole job, not just this page.
					'counts'       => \WCB\Modules\Applications\ApplicationStatus::counts( 'job', $job_id ),
				)
			),
			$total,
			$pages
		);
	}

	/**
	 * One application as the employer sees it: applicant, cover letter, answers
	 * to the job's questions, rating, AI fit, resume links and status.
	 *
	 * Shared by GET /jobs/{id}/applications and GET /employers/me/applications,
	 * so the applicant detail has the same fields whichever list it came from.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_Post             $p      Application post.
	 * @param array<int, mixed>    $groups The job's question groups (wcb_application_form_fields_groups).
	 * @param array<int, int>|null $photos Application ID => resume ID for the photo, batched by the caller (CandidatesModule::application_photo_resumes()); null looks up this one row.
	 * @return array<string, mixed>
	 */
	public static function employer_application_item( \WP_Post $p, array $groups, ?array $photos = null ): array {
		$candidate_id   = (int) get_post_meta( $p->ID, '_wcb_candidate_id', true );
		$candidate_user = $candidate_id > 0 ? get_user_by( 'ID', $candidate_id ) : null;
		$status_raw     = \WCB\Modules\Applications\ApplicationLifecycle::current_status( $p->ID );
		$photos       ??= \WCB\Modules\Candidates\CandidatesModule::application_photo_resumes( array( $p ) );

		$item = array(
			'id'                 => $p->ID,
			'candidate_id'       => $candidate_id,
			// Resume photo, else '' (the board shows initials; never the grey Gravatar silhouette).
			'avatar_url'         => isset( $photos[ $p->ID ] ) ? \WCB\Modules\Candidates\CandidatesModule::photo_url( $candidate_id, 48, $photos[ $p->ID ] ) : '',
			'applicant_name'     => $candidate_user
				? \WCB\Modules\Candidates\CandidatesModule::public_name( $candidate_id )
				: (string) get_post_meta( $p->ID, '_wcb_guest_name', true ),
			'applicant_email'    => $candidate_user
				? $candidate_user->user_email
				: (string) get_post_meta( $p->ID, '_wcb_guest_email', true ),
			'cover_letter'       => \WCB\Core\Text::title( (string) get_post_meta( $p->ID, '_wcb_cover_letter', true ) ),
			// Answers to the job's questions, labelled, for the applicant detail.
			'custom_fields'      => \WCB\Core\FormCustomFields::labelled_values( $groups, $p->ID, 'post_meta', \WCB\Api\Endpoints\ApplicationsEndpoint::FIELD_META_PREFIX ),
			'ai_score'           => '' !== (string) get_post_meta( $p->ID, '_wcbp_ai_scored_at', true ) ? (int) get_post_meta( $p->ID, '_wcbp_ai_fit_score', true ) : null,
			'rating'             => \WCB\Modules\Applications\ApplicationNotes::rating( $p->ID ),
			'ai_reason'          => (string) get_post_meta( $p->ID, '_wcbp_ai_fit_reason', true ),
			'ai_summary'         => (string) get_post_meta( $p->ID, '_wcbp_ai_summary', true ),
			// Raw ISO 8601 for any client-side date logic; localised sibling
			// for display. Never hand a translated date string to new Date().
			'submitted_at'       => $p->post_date_gmt,
			'submitted_at_label' => \WCB\Core\Time::date_label( $p->post_date_gmt ),
			// Short form for the narrow board card ("Oct 7, 2026"); same formatter and timezone.
			'submitted_at_short' => \WCB\Core\Time::date_label( $p->post_date_gmt, '—', 'M j, Y' ),
			'resume_url'         => ( static function () use ( $p ): ?string {
				$att_id = (int) get_post_meta( $p->ID, '_wcb_resume_attachment_id', true );
				if ( $att_id <= 0 ) {
					return null;
				}
				$url = \WCB\Core\PrivateFiles::url( $att_id );
				return '' !== $url ? $url : null;
			} )(),
			'resume_permalink'   => ( static function () use ( $p ): ?string {
				$url = \WCB\Modules\Candidates\CandidatesModule::public_resume_url( (int) get_post_meta( $p->ID, '_wcb_resume_id', true ) );
				return '' !== $url ? $url : null;
			} )(),
		) + \WCB\Modules\Applications\ApplicationStatus::payload( $status_raw, \WCB\Modules\Applications\ApplicationStatus::AUDIENCE_EMPLOYER );

		return \WCB\Modules\Candidates\CandidatesModule::hide_withdrawn_data( $item, $status_raw );
	}

	// --- Permission callbacks ---------------------------------------------------

	/**
	 * Check if the current user can create jobs.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function create_item_permissions_check( $request ): bool|\WP_Error {
		return $this->check_ability( 'wcb/post-jobs' ) ? true : $this->permission_error();
	}

	/**
	 * Check if the current user can update the given job.
	 *
	 * Allows an employer whose scope holds the job (EmployersModule::owns_job(),
	 * with wcb_post_jobs) or an admin (via wcb_manage_settings ability).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function update_item_permissions_check( $request ): bool|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post ) {
			return $this->permission_error();
		}
		$is_owner = \WCB\Modules\Employers\EmployersModule::owns_job( $this->current_user_id(), $post )
			&& $this->check_ability( 'wcb/post-jobs' );
		$is_admin = $this->check_ability( 'wcb/manage-settings' );
		return ( $is_owner || $is_admin ) ? true : $this->permission_error();
	}

	/**
	 * Check if the current user can delete the given job.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function delete_item_permissions_check( $request ): bool|\WP_Error {
		return $this->update_item_permissions_check( $request );
	}

	/**
	 * Check if the current user can view this job's applications.
	 *
	 * The ability says the role may view applications at all; it does not say
	 * which job's. Scope it to EmployersModule::owns_job(), or any employer could read
	 * every other employer's applicants (name, email, cover letter, resume) —
	 * the same IDOR the applications endpoint already guards against.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function view_applications_permissions_check( \WP_REST_Request $request ) {
		if ( ! $this->check_ability( 'wcb/view-applications' ) ) {
			return $this->permission_error();
		}

		if ( $this->check_ability( 'wcb/manage-settings' ) || $this->check_ability( 'wcb/moderate-jobs' ) ) {
			return true;
		}

		$job = get_post( (int) $request['id'] );
		if ( ! $job instanceof \WP_Post || 'wcb_job' !== $job->post_type ) {
			return $this->permission_error();
		}

		return \WCB\Modules\Employers\EmployersModule::owns_job( $this->current_user_id(), $job ) ? true : $this->permission_error();
	}

	// --- Helpers ----------------------------------------------------------------

	/**
	 * Refuse a new deadline that has already passed.
	 *
	 * Checked before anything is written, so a refused request leaves no job
	 * behind and no half-applied update. A job keeping the deadline it already
	 * has passes, so an ended job stays editable.
	 *
	 * @since 1.8.4
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param \WP_Post|null    $job     Job being updated, null on create.
	 * @return \WP_Error|null
	 */
	private function deadline_error( \WP_REST_Request $request, ?\WP_Post $job = null ): ?\WP_Error {
		$deadline = $request->get_param( 'deadline' );
		if ( empty( $deadline ) || ! \WCB\Core\JobDeadline::is_new_past( (string) $deadline, $job ? (string) get_post_meta( $job->ID, '_wcb_deadline', true ) : '' ) ) {
			return null;
		}
		return new \WP_Error( 'wcb_deadline_past', __( 'The deadline is in the past. Choose today or a later date.', 'wp-career-board' ), array( 'status' => 400 ) );
	}

	/**
	 * Refuse a company the employer does not run.
	 *
	 * Site admins may pick any company, as in wp-admin. A job keeping the
	 * company it already has always passes.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Request; no `company_id` param means no change.
	 * @param \WP_Post|null    $job     Job being updated, null on create.
	 * @return \WP_Error|null
	 */
	private function company_error( \WP_REST_Request $request, ?\WP_Post $job = null ): ?\WP_Error {
		$company_id = absint( $request->get_param( 'company_id' ) );
		if ( ! $company_id || ( $job && (int) get_post_meta( $job->ID, '_wcb_company_id', true ) === $company_id ) ) {
			return null;
		}
		// Only a published company has a page a job can link to (owner rule, 1.8.1), for every role.
		if ( ! in_array( get_post_status( $company_id ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ) {
			return new \WP_Error( 'wcb_company_offline', __( 'This company is not published, so jobs can\'t use it.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		if ( $this->check_ability( 'wcb/manage-settings' )
			|| isset( \WCB\Modules\Employers\EmployersModule::owned_companies( get_current_user_id(), true )[ $company_id ] ) ) {
			return null;
		}
		return new \WP_Error(
			'wcb_company_not_yours',
			__( 'You can only post jobs for a company you run.', 'wp-career-board' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Refuse a job with more categories than the site allows.
	 *
	 * A job already over the limit (categories set in wp-admin, or a higher
	 * limit since lowered) saves with the same categories or fewer, so an
	 * employer never has to drop ones they did not touch.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Request; no `categories` param means no change.
	 * @param \WP_Post|null    $job     Job being updated, null on create.
	 * @return \WP_Error|null
	 */
	private function category_limit_error( \WP_REST_Request $request, ?\WP_Post $job = null ): ?\WP_Error {
		$values = $request->get_param( 'categories' );
		// Site admins are never limited, as in wp-admin.
		if ( null === $values || $this->check_ability( 'wcb/manage-settings' ) ) {
			return null;
		}

		/**
		 * Filter how many categories an employer may give one job.
		 *
		 * Free allows one. Pro raises it through `wcbp_job_max_categories`.
		 * Site admins (REST or wp-admin) are not limited.
		 *
		 * @since 1.8.1
		 *
		 * @param int $limit Most categories per job. Default 1.
		 */
		$limit  = max( 1, (int) apply_filters( 'wcb_job_category_limit', 1 ) );
		$values = array_unique( array_filter( array_map( static fn ( $value ): string => sanitize_title( (string) $value ), (array) $values ) ) );
		if ( count( $values ) <= $limit ) {
			return null;
		}

		if ( $job ) {
			$current = wp_get_object_terms( $job->ID, 'wcb_category', array( 'fields' => 'id=>slug' ) );
			$current = is_array( $current ) ? array_merge( array_map( 'strval', array_keys( $current ) ), array_values( $current ) ) : array();
			if ( ! array_diff( $values, $current ) ) {
				return null;
			}
		}

		return new \WP_Error(
			'wcb_too_many_categories',
			sprintf(
				/* translators: %s: most categories one job may have. */
				_n( 'Choose up to %s category for this job.', 'Choose up to %s categories for this job.', $limit, 'wp-career-board' ),
				number_format_i18n( $limit )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Shape a WP_Post into the REST response array.
	 *
	 * Returns both slug-indexed taxonomy arrays (for filtering) and
	 * display-name strings (for card rendering) so the frontend never needs
	 * secondary lookups. Also the source of the JobPosting schema, so the
	 * page markup and the API never disagree about a job.
	 *
	 * @since 1.0.0
	 * @since 1.8.0 Public (SeoModule builds JobPosting from it).
	 * @since 1.8.7 Added $shared.
	 *
	 * @param \WP_Post $post   Job post object.
	 * @param bool     $shared Whether the row is stored and served to every visitor.
	 * @return array<string, mixed>
	 */
	public function prepare_item_for_response_array( \WP_Post $post, bool $shared = false ): array {
		$currency     = (string) get_post_meta( $post->ID, '_wcb_salary_currency', true );
		$currency     = '' !== $currency ? $currency : \WCB\Modules\Jobs\JobsMeta::default_currency();
		$salary_min   = (string) get_post_meta( $post->ID, '_wcb_salary_min', true );
		$salary_max   = (string) get_post_meta( $post->ID, '_wcb_salary_max', true );
		$salary_type  = (string) get_post_meta( $post->ID, '_wcb_salary_type', true );
		$salary_type  = in_array( $salary_type, array( 'yearly', 'monthly', 'hourly' ), true ) ? $salary_type : 'yearly';
		$company_name = \WCB\Core\Text::title( \WCB\Core\CompanyMetaShape::name_for_job( $post ) );
		$author_id    = (int) $post->post_author;
		$company_id   = \WCB\Core\CompanyMetaShape::for_job( $post );
		$trust        = $company_id ? sanitize_key( (string) get_post_meta( $company_id, '_wcb_trust_level', true ) ) : '';
		$trust_info   = $this->trust_badge_info( $trust );
		// Shared brand-meta shape (R2) — serialize(0) returns empty strings, so
		// this is safe when the job has no linked company.
		$company_meta = \WCB\Core\CompanyMetaShape::serialize( $company_id );

		// Human-readable taxonomy labels for card display.
		// get_the_terms() honours object_term_cache primed in get_items() before the loop.
		$loc_term_objs  = get_the_terms( $post->ID, 'wcb_location' );
		$type_term_objs = get_the_terms( $post->ID, 'wcb_job_type' );
		$exp_term_objs  = get_the_terms( $post->ID, 'wcb_experience' );
		$cat_term_objs  = get_the_terms( $post->ID, 'wcb_category' );
		$tag_term_objs  = get_the_terms( $post->ID, 'wcb_tag' );

		$loc_names  = \WCB\Core\Locations::place_names( $loc_term_objs );
		$type_names = \WCB\Core\Taxonomy::names( $type_term_objs );
		$exp_names  = \WCB\Core\Taxonomy::names( $exp_term_objs );
		$cat_names  = \WCB\Core\Taxonomy::names( $cat_term_objs );
		$cat_slugs  = is_array( $cat_term_objs ) ? wp_list_pluck( $cat_term_objs, 'slug' ) : array();
		$type_slugs = is_array( $type_term_objs ) ? wp_list_pluck( $type_term_objs, 'slug' ) : array();
		$loc_slugs  = is_array( $loc_term_objs ) ? wp_list_pluck( $loc_term_objs, 'slug' ) : array();
		$exp_slugs  = is_array( $exp_term_objs ) ? wp_list_pluck( $exp_term_objs, 'slug' ) : array();
		$tag_slugs  = is_array( $tag_term_objs ) ? wp_list_pluck( $tag_term_objs, 'slug' ) : array();

		$thumbnail_url = get_the_post_thumbnail_url( $post->ID, 'medium' );
		$board_id      = (int) apply_filters( 'wcb_job_board_id', (int) get_post_meta( $post->ID, '_wcb_board_id', true ), $post->ID );

		$rejection_reason = '';
		if ( 'draft' === $post->post_status || 'trash' === $post->post_status ) {
			$rejection_reason = \WCB\Core\Text::title( (string) get_post_meta( $post->ID, '_wcb_rejection_reason', true ) );
		}

		$wcb_created_gmt = \WCB\Core\Time::post_date_utc( $post );

		$data = array(
			'id'                     => $post->ID,
			'title'                  => \WCB\Core\Text::title( $post->post_title ),
			'description'            => $post->post_content,
			'excerpt'                => \WCB\Core\Text::excerpt( $post->post_content, 25, '…' ),
			// Map internal wcb_closed → public 'closed' so the dashboard JS
			// can keep its prefix-free status comparisons (mirrors the inverse
			// mapping in update_item()).
			'status'                 => 'wcb_closed' === $post->post_status ? 'closed' : $post->post_status,
			// A rejected job is kept as a draft carrying a rejection reason; expose
			// a flag so the dashboard labels/filters it as "Rejected", not "Draft".
			'rejected'               => EmployersEndpoint::is_rejected_job( $post ),
			// Sent back to Draft by the site after it was submitted (not rejected).
			'returned'               => 'draft' === $post->post_status && metadata_exists( 'post', $post->ID, \WCB\Modules\Moderation\ModerationModule::RETURNED ),
			// Approved by a moderator but not yet paid for (Pro credits): the job
			// stays pending until the employer's balance covers it.
			'awaiting_payment'       => JobPayment::is_awaiting( $post->ID ),
			'author'                 => $author_id,
			// WordPress leaves *_gmt as '0000-00-00 00:00:00' for non-published
			// posts (e.g. pending jobs, the default when auto-publish is off), and
			// mysql_to_rfc3339() turns that into the invalid "-0001-11-30T00:00:00".
			// Fall back to the site-local date converted to GMT so REST/mobile
			// clients always receive a valid time. Stored UTC; the wcb/v1
			// filter (Time::iso_response_dates) sends ISO 8601 with offset.
			'created_at'             => $wcb_created_gmt,
			'updated_at'             => \WCB\Core\Time::post_modified_utc( $post ),
			// Deprecated alias of `created_at` (UTC since 1.8.3; was site-local).
			'date'                   => \WCB\Core\Time::rest_datetime( $wcb_created_gmt ),
			'permalink'              => get_permalink( $post->ID ),
			'rejection_reason'       => $rejection_reason,
			// Company fields. `company_id` opens GET /employers/{id}; 0 when there
			// is no company page to open.
			'company_id'             => in_array( get_post_status( $company_id ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ? $company_id : 0,
			'company'                => $company_name,
			'initials'               => \WCB\Core\CompanyMetaShape::initials( $company_name, $post->post_title ),
			'company_logo'           => \WCB\Core\CompanyMetaShape::logo_url( $company_id ),
			'trust'                  => $trust,
			'trust_label'            => $trust_info['label'] ?? '',
			'trust_icon'             => $trust_info['icon'] ?? '',
			'verified'               => null !== $trust_info,
			'company_tagline'        => $company_meta['tagline'],
			'company_industry'       => $company_meta['industry'],
			'company_size'           => $company_meta['size'],
			'company_size_label'     => $company_meta['size_label'],
			'company_hq'             => $company_meta['hq'],
			// Job meta. `deadline` is the instant applications close (UTC, sent
			// as ISO 8601); `deadline_day` is that day in the site's timezone
			// for date pickers; `deadline_label` is the localised display form.
			'deadline'               => \WCB\Core\JobDeadline::get( $post->ID ),
			'deadline_day'           => \WCB\Core\JobDeadline::day( $post->ID ),
			'deadline_label'         => \WCB\Core\JobDeadline::label( $post->ID ),
			// Whether that date has passed, resolved server-side. The card needs
			// this to badge closed roles, and a client cannot decide it safely:
			// the browser clock is the visitor's, not the site's timezone.
			'deadline_passed'        => \WCB\Core\JobDeadline::has_passed( $post->ID ),
			// The one "is it open" answer (published and not past its deadline),
			// and when it stops taking applications. Clients use these instead
			// of comparing status and dates themselves.
			'accepting_applications' => \WCB\Core\JobDeadline::accepts_applications( $post->ID ),
			'closes_at'              => \WCB\Core\JobDeadline::get( $post->ID ),
			'salary_min'             => $salary_min,
			'salary_max'             => $salary_max,
			'salary_currency'        => $currency,
			'salary_type'            => $salary_type,
			'salary_label'           => $this->format_salary( $salary_min, $salary_max, $currency, $salary_type ),
			'remote'                 => '1' === get_post_meta( $post->ID, '_wcb_remote', true ),
			'featured'               => '1' === get_post_meta( $post->ID, '_wcb_featured', true ),
			'board_id'               => $board_id,
			'board_currency'         => (string) apply_filters( 'wcb_board_currency', \WCB\Modules\Jobs\JobsMeta::default_currency(), $board_id ),
			// Display-name strings for cards.
			'location'               => implode( ', ', $loc_names ),
			'type'                   => implode( ', ', $type_names ),
			'experience'             => implode( ', ', $exp_names ),
			'category'               => implode( ', ', $cat_names ),
			// Relative time. The " ago" wrapper must be translatable and able to
			// reposition the interval, so use the same %s-ago pattern WP core uses.
			'days_ago'               => sprintf(
				/* translators: %s: human-readable time difference, e.g. "3 days". */
				__( '%s ago', 'wp-career-board' ),
				// A pending or draft job has no GMT date yet (it reads as 1970).
				human_time_diff( (int) strtotime( \WCB\Core\Time::post_date_utc( $post ) . ' UTC' ), time() )
			),
			// Slug arrays for filter/API consumers.
			'categories'             => $cat_slugs,
			'job_types'              => $type_slugs,
			'locations'              => $loc_slugs,
			'experience_slugs'       => $exp_slugs,
			'tags'                   => $tag_slugs,
			'tag_names'              => \WCB\Core\Taxonomy::names( $tag_term_objs ),
			'thumbnail'              => false !== $thumbnail_url ? (string) $thumbnail_url : '',
			'apply_url'              => \WCB\Core\Text::web_url( (string) get_post_meta( $post->ID, '_wcb_apply_url', true ) ),
			// apply_email intentionally NOT exposed via REST. Anonymous scrapers
			// were harvesting recruiter inboxes in bulk (F-1 in
			// plan/role-data-baseline-2026-05-07.md). The apply submission
			// posts to /wcb/v1/jobs/{id}/apply which delivers email
			// server-side; no client needs the literal address. Postmeta
			// `_wcb_apply_email` remains for the apply handler + RSS feed.
			'lat'                    => (float) get_post_meta( $post->ID, '_wcb_lat', true ),
			'lng'                    => (float) get_post_meta( $post->ID, '_wcb_lng', true ),
		);

		/**
		 * Filter the job REST response array.
		 *
		 * Pro (and other extensions) hook here to append extra data such as
		 * custom field values without touching the Free codebase.
		 *
		 * @since 1.0.0
		 * @since 1.8.7 Added $shared.
		 *
		 * @param array    $data   Job response array.
		 * @param \WP_Post $post   The job post object.
		 * @param bool     $shared True for a row that is stored and served to every visitor: add public data only.
		 */
		$data = (array) apply_filters( 'wcb_job_response', $data, $post, $shared );

		/**
		 * Canonical wcb_rest_prepare_* filter — fires on every prepared resource.
		 *
		 * Customer-extension surface for theme integrators and add-ons. Mirrors
		 * the WP core `rest_prepare_<post_type>` pattern.
		 *
		 * @since 1.1.1
		 *
		 * @param array $data Job response array.
		 * @param \WP_Post $post The job post object.
		 * @param \WP_REST_Request|null $request The originating REST request, when available.
		 */
		return (array) apply_filters( 'wcb_rest_prepare_job', $data, $post, null );
	}

	/**
	 * Get trust badge info for a trust level.
	 *
	 * @since 1.0.0
	 *
	 * @param string $trust_level Trust level meta value.
	 * @return array{label:string,icon:string}|null
	 */
	private function trust_badge_info( string $trust_level ): ?array {
		$trust_level = sanitize_key( $trust_level );

		$map = array(
			'verified' => array(
				'label' => __( 'Verified', 'wp-career-board' ),
				'icon'  => '✓',
			),
			'trusted'  => array(
				'label' => __( 'Trusted', 'wp-career-board' ),
				'icon'  => '✓',
			),
			'premium'  => array(
				'label' => __( 'Premium', 'wp-career-board' ),
				'icon'  => '★',
			),
		);

		return $map[ $trust_level ] ?? null;
	}

	/**
	 * A minimum above the maximum, after this request, is refused.
	 *
	 * A value the request leaves out is read from the job, so a PATCH of one
	 * side is checked against the other.
	 *
	 * @since 1.8.2
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int              $job_id  Job being updated, 0 on create.
	 * @return \WP_Error|null
	 */
	private function salary_error( \WP_REST_Request $request, int $job_id = 0 ): ?\WP_Error {
		$min = $request->has_param( 'salary_min' ) ? (string) $request->get_param( 'salary_min' ) : (string) get_post_meta( $job_id, '_wcb_salary_min', true );
		$max = $request->has_param( 'salary_max' ) ? (string) $request->get_param( 'salary_max' ) : (string) get_post_meta( $job_id, '_wcb_salary_max', true );
		$min = (float) \WCB\Modules\Jobs\JobsMeta::sanitize_amount( $min );
		$max = (float) \WCB\Modules\Jobs\JobsMeta::sanitize_amount( $max );
		if ( $min > 0 && $max > 0 && $min > $max ) {
			return new \WP_Error( 'wcb_salary_range', __( 'Minimum salary cannot be more than the maximum.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Format a salary range as a human-readable label.
	 *
	 * @since 1.0.0
	 *
	 * @param string $min      Minimum salary.
	 * @param string $max      Maximum salary.
	 * @param string $currency Currency code.
	 * @param string $type     Salary type: yearly, monthly, or hourly.
	 * @return string
	 */
	private function format_salary( string $min, string $max, string $currency, string $type = 'yearly' ): string {
		// Delegates to the canonical formatter. This method previously emitted
		// hardcoded English ('/mo', '/hr', '/yr', 'Up to ', 'k'), prefixed the
		// currency symbol unconditionally, and never called number_format_i18n()
		// -- so salary_label rendered English on every locale, in the REST
		// payload the mobile app consumes as well as on the frontend.
		return \WCB\Core\SalaryFormat::format( $min, $max, $currency, $type );
	}

	/**
	 * Validation for the create and update routes.
	 *
	 * Invalid input is answered with a 400 naming the field instead of being
	 * stored; the JobsMeta sanitizers are the same rules, applied to every
	 * other writer. Empty values stay allowed (they mean "not set").
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_write_params(): array {
		$rule = static function ( callable $is_valid, string $message ): callable {
			return static function ( $value ) use ( $is_valid, $message ) {
				return ( null === $value || '' === ( is_string( $value ) ? trim( $value ) : $value ) || $is_valid( $value ) )
					? true
					: new \WP_Error( 'rest_invalid_param', $message, array( 'status' => 400 ) );
			};
		};

		return array(
			// Ask to feature the job (a paid upgrade in Pro; ignored without it).
			'featured'        => array(
				'type' => 'boolean',
			),
			'salary_min'      => array(
				'validate_callback' => $rule( static fn ( $v ): bool => '' !== \WCB\Modules\Jobs\JobsMeta::sanitize_amount( $v ), sprintf( /* translators: %s: the largest salary accepted, e.g. 1,000,000,000 */ __( 'Minimum salary must be a number from 0 to %s.', 'wp-career-board' ), number_format_i18n( \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ) ) ),
			),
			'salary_max'      => array(
				'validate_callback' => $rule( static fn ( $v ): bool => '' !== \WCB\Modules\Jobs\JobsMeta::sanitize_amount( $v ), sprintf( /* translators: %s: the largest salary accepted, e.g. 1,000,000,000 */ __( 'Maximum salary must be a number from 0 to %s.', 'wp-career-board' ), number_format_i18n( \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ) ) ),
			),
			// Refuse an address the server would drop, so the poster is told.
			'apply_url'       => array(
				'validate_callback' => $rule( static fn ( $v ): bool => '' !== \WCB\Core\Text::web_url( (string) $v ), \WCB\Core\Text::web_url_error( true ) ),
			),
			'salary_currency' => array(
				'validate_callback' => $rule( static fn ( $v ): bool => array_key_exists( strtoupper( (string) $v ), \WCB\Admin\AdminSettings::get_currency_catalog() ), __( 'Unknown salary currency.', 'wp-career-board' ) ),
			),
			'salary_type'     => array(
				'type' => 'string',
				'enum' => array( 'yearly', 'monthly', 'hourly' ),
			),
			'deadline'        => array(
				'validate_callback' => $rule( static fn ( $v ): bool => '' === (string) $v || '' !== \WCB\Modules\Jobs\JobsMeta::sanitize_deadline( $v ), __( 'Deadline must be a date in YYYY-MM-DD format.', 'wp-career-board' ) ),
			),
			'board_id'        => array(
				'validate_callback' => $rule( static fn ( $v ): bool => 0 === absint( $v ) || 'wcb_board' === get_post_type( absint( $v ) ), __( 'Unknown job board.', 'wp-career-board' ) ),
			),
			// Site administrators only; ignored from anyone else.
			'employer_id'     => array(
				'validate_callback' => $rule( static fn ( $v ): bool => 0 === absint( $v ) || user_can( absint( $v ), 'wcb_post_jobs' ), __( 'That person does not have an Employer account.', 'wp-career-board' ) ),
			),
			// One of the companies the employer runs; 0 or absent = their linked company (create) or no change (update).
			'company_id'      => array(
				'validate_callback' => $rule( static fn ( $v ): bool => 0 === absint( $v ) || ( 'wcb_company' === get_post_type( absint( $v ) ) && 'trash' !== get_post_status( absint( $v ) ) ), __( 'Unknown company.', 'wp-career-board' ) ),
			),
			'apply_email'     => array(
				'validate_callback' => $rule( static fn ( $v ): bool => (bool) is_email( (string) $v ), __( 'Apply email is not a valid email address.', 'wp-career-board' ) ),
			),
			'status'          => array(
				'type' => 'string',
				'enum' => array( 'publish', 'draft', 'closed' ),
			),
			// Category slugs or term IDs. How many is limited by wcb_job_category_limit.
			'categories'      => array(
				'type'  => 'array',
				'items' => array(
					'type' => array( 'string', 'integer' ),
				),
			),
		);
	}

	/**
	 * Define query parameters for the collection endpoint.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params(): array {
		return (array) apply_filters(
			'wcb_jobs_collection_params',
			array(
				'search'         => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				// wcb_* aliases: accepted when URL filter params are forwarded directly to the API.
				'wcb_search'     => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'category'       => array( 'type' => 'string' ),
				'wcb_category'   => array( 'type' => 'string' ),
				'type'           => array( 'type' => 'string' ),
				'wcb_job_type'   => array( 'type' => 'string' ),
				'location'       => array( 'type' => 'string' ),
				'wcb_location'   => array( 'type' => 'string' ),
				'experience'     => array( 'type' => 'string' ),
				'wcb_experience' => array( 'type' => 'string' ),
				'remote'         => array( 'type' => 'boolean' ),
				'salary_min'     => array( 'type' => 'integer' ),
				'salary_max'     => array( 'type' => 'integer' ),
				'author'         => array( 'type' => 'integer' ),
				'status'         => array(
					'type'        => 'string',
					'enum'        => self::LIST_STATUSES,
					'description' => __( 'publish, the default, is what visitors see. Any other value is for people who approve jobs.', 'wp-career-board' ),
				),
				'company'        => array( 'type' => 'integer' ),
				'open'           => array( 'type' => 'boolean' ),
				'sort'           => array(
					'type'              => 'string',
					'enum'              => \WCB\Modules\Jobs\JobSearch::SORTS,
					'description'       => __( 'relevance (keyword searches), newest (featured first), oldest, salary, closing. Default: relevance with a keyword, else the Settings default.', 'wp-career-board' ),
					'validate_callback' => 'rest_validate_request_arg',
				),
				'orderby'        => array(
					'description'       => __( 'Sort jobs by attribute.', 'wp-career-board' ),
					'type'              => 'string',
					'default'           => 'date',
					'enum'              => array( 'date' ),
					'sanitize_callback' => 'sanitize_key',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'order'          => array(
					'description'       => __( 'Order jobs ascending or descending.', 'wp-career-board' ),
					'type'              => 'string',
					'default'           => 'DESC',
					'enum'              => array( 'ASC', 'DESC' ),
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'page'           => array(
					'type'              => 'integer',
					'default'           => 1,
					'minimum'           => 1,
					'validate_callback' => 'rest_validate_request_arg',
				),
				// No schema default: an unset per_page is the owner's Jobs per page setting (see get_items).
				'per_page'       => array(
					'type'              => 'integer',
					'minimum'           => 1,
					'maximum'           => 100,
					'validate_callback' => 'rest_validate_request_arg',
				),
			)
		);
	}
}
