<?php
/**
 * Employers module — registers wcb_company CPT.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Employers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Employers module class.
 *
 * @since 1.0.0
 */
final class EmployersModule {

	/**
	 * Boot the module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_filter( 'the_content', array( $this, 'inject_company_profile' ) );
		add_filter( 'body_class', array( $this, 'add_company_body_class' ) );
		add_filter( 'template_include', array( $this, 'archive_template' ) );
		add_filter( 'template_include', array( $this, 'single_company_template' ) );
		add_filter( 'login_redirect', array( $this, 'employer_login_redirect' ), 10, 3 );

		// Distinct-industry lookup is cached for an hour on the Companies
		// archive (see blocks/company-archive/render.php). When an admin saves
		// a company - including industry meta changes through the editor or
		// REST - bust the cache so the filter dropdown reflects reality on
		// the next request. Same hook runs whether the post enters via wp-admin,
		// REST, or wp-cli, so we don't need to scatter cache resets per
		// surface.
		add_action(
			'save_post_wcb_company',
			static function (): void {
				wp_cache_delete( 'wcb_distinct_industries', 'wcb_companies' );
			}
		);
		add_action(
			'delete_post',
			static function ( $post_id ): void {
				if ( 'wcb_company' === get_post_type( $post_id ) ) {
					wp_cache_delete( 'wcb_distinct_industries', 'wcb_companies' );
				}
			}
		);

		add_action(
			'delete_user',
			static function ( $user_id, $reassign ): void {
				self::retire_owned_listings( (int) $user_id, $reassign ? (int) $reassign : null );
			},
			10,
			2
		);
		add_action( 'transition_post_status', array( self::class, 'on_status_change' ), 10, 3 );
		add_filter( 'wp_insert_post_data', array( self::class, 'plain_company_title' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'on_company_deleted' ), 10, 2 );
		add_action( 'post_updated', array( self::class, 'on_company_author_change' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'on_job_author_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_company_owner_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'on_company_owner_meta_change' ), 10, 3 );
		add_action( 'delete_user', array( self::class, 'on_company_author_deleted' ), 10, 2 );

		// Each time a hold on a new account may have ended. BuddyNext's two come after EmailVerification's own listener.
		add_action( 'wcb_email_verified', array( self::class, 'publish_held_company' ) );
		add_action( 'buddynext_user_verified', array( self::class, 'publish_held_company' ) );
		add_action( 'buddynext_member_approved', array( self::class, 'publish_held_company' ) );
		// Any other hold: a first sign-in shows that it is over.
		add_action(
			'wp_login',
			static function ( $login, $user = null ): void {
				if ( $user instanceof \WP_User ) {
					self::publish_held_company( $user->ID );
				}
			},
			10,
			2
		);
	}

	/**
	 * Publish the company of a new employer who was held back at sign-up, once they may sign in.
	 *
	 * Only a company that was never public: core leaves `post_date_gmt` empty on
	 * a draft until its first publish, so one an administrator hid stays hidden.
	 *
	 * @since 1.8.7
	 *
	 * @param mixed $user_id Account ID.
	 * @return void
	 */
	public static function publish_held_company( $user_id ): void {
		$user_id = (int) $user_id;
		$company = get_post( (int) get_user_meta( $user_id, '_wcb_company_id', true ) );
		if ( ! $company || 'wcb_company' !== $company->post_type || 'draft' !== $company->post_status
			|| (int) $company->post_author !== $user_id || '0000-00-00 00:00:00' !== $company->post_date_gmt ) {
			return;
		}
		if ( \WCB\Core\Access::is_banned( $user_id ) || \WCB\Modules\Account\AccountDeletionService::is_paused( $user_id ) || \WCB\Modules\Account\EmailVerification::sign_in_refusal( $user_id ) ) {
			return;
		}
		wp_update_post(
			array(
				'ID'          => $company->ID,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Meta key: why a job was closed for its owner ('company_removed').
	 *
	 * @since 1.8.1
	 * @var string
	 */
	public const CLOSED_REASON = '_wcb_closed_reason';

	/**
	 * Statuses in which a company has a public page, so jobs may name it.
	 *
	 * A draft or pending company is still the employer's (it shows in their
	 * Companies list) but has no public page: a job naming it would link to a 404.
	 *
	 * @since 1.8.1
	 * @var string[]
	 */
	public const LIVE_COMPANY = array( 'publish' );

	/**
	 * The companies owns_job() read last, under the user and data they belong to.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $owned = array();

	/**
	 * A company leaving the site closes its jobs; a job reopened loses its
	 * "closed because" note.
	 *
	 * Trashing a company closes every job carrying it, whoever posted it, the
	 * same way deleting an employer does: applicants are told and the history
	 * stays. Restoring the company does not reopen them; the employer does
	 * (owner decision, 1.8.1).
	 *
	 * @since 1.8.1
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function on_status_change( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'wcb_company' === $post->post_type && 'trash' === $new_status && 'trash' !== $old_status ) {
			self::close_company_jobs( $post->ID );
		} elseif ( 'wcb_job' === $post->post_type && in_array( $old_status, array( 'wcb_closed', 'draft' ), true ) && $old_status !== $new_status ) {
			delete_post_meta( $post->ID, self::CLOSED_REASON );
		}
	}

	/**
	 * Keep '&' in a company, job, resume or board title as '&'.
	 *
	 * For users without unfiltered_html, WordPress stores "Smith & Co" as
	 * "Smith &amp; Co". Themes print titles as HTML, but these titles are
	 * copied into meta, emails, CSV and REST and printed as text (cards, the
	 * picker, notifications), where the entity showed. Only the ampersand is
	 * restored, so no markup can come back.
	 *
	 * @since 1.8.1 Companies only; 1.8.4 jobs, resumes and boards too.
	 *
	 * @param array<string, mixed> $data Slashed post data.
	 * @return array<string, mixed>
	 */
	public static function plain_company_title( array $data ): array {
		if ( in_array( $data['post_type'] ?? '', array( 'wcb_company', 'wcb_job', 'wcb_resume', 'wcb_board' ), true ) && is_string( $data['post_title'] ?? null ) ) {
			$data['post_title'] = str_replace( array( '&amp;', '&#038;' ), '&', $data['post_title'] );
		}
		return $data;
	}

	/**
	 * A company deleted without going through the trash closes its jobs too.
	 *
	 * @since 1.8.1
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function on_company_deleted( int $post_id, $post ): void {
		if ( $post instanceof \WP_Post && 'wcb_company' === $post->post_type && 'trash' !== $post->post_status ) {
			self::close_company_jobs( $post_id );
		}
	}

	/**
	 * Jobs handed to another person in this request, and the company each one left.
	 *
	 * @var array<int, int>
	 */
	private static array $handed_over = array();

	/**
	 * A job handed to another employer goes with its company, or whoever runs the old company
	 * keeps the job and its applicants (owns_job()).
	 *
	 * The company stays when the new person runs it too, or is a site administrator, who posts for
	 * other companies. An employer with no company gets the job without one. Every way to change
	 * the author passes here: REST, the job screen, quick and bulk edit, the abilities.
	 *
	 * @since 1.9.0
	 *
	 * @param int      $job_id Job.
	 * @param \WP_Post $after  The job now.
	 * @param \WP_Post $before The job before.
	 * @return void
	 */
	public static function on_job_author_change( int $job_id, \WP_Post $after, \WP_Post $before ): void {
		$employer = (int) $after->post_author;
		$old      = (int) get_post_meta( $job_id, '_wcb_company_id', true );
		if ( 'wcb_job' !== $after->post_type || $employer === (int) $before->post_author || $old <= 0
			|| user_can( $employer, 'manage_options' ) || isset( self::owned_companies( $employer )[ $old ] ) ) {
			return;
		}
		self::$handed_over[ $job_id ] = $old;

		$company = \WCB\Core\CompanyMetaShape::resolve_company_id( $employer );
		if ( $company > 0 ) {
			update_post_meta( $job_id, '_wcb_company_id', $company );
			// Raw title: get_the_title() turns '&' into '&#038;', which the cards print as text.
			update_post_meta( $job_id, '_wcb_company_name', wp_slash( (string) get_post_field( 'post_title', $company ) ) );
		} else {
			delete_post_meta( $job_id, '_wcb_company_id' );
			delete_post_meta( $job_id, '_wcb_company_name' );
		}
	}

	/**
	 * The company a job left when it was handed over in this request, or 0.
	 *
	 * The job screen posts its company box unchanged with the new author, and must not put it back.
	 *
	 * @since 1.9.0
	 *
	 * @param int $job_id Job.
	 * @return int
	 */
	public static function company_left( int $job_id ): int {
		return self::$handed_over[ $job_id ] ?? 0;
	}

	/**
	 * A company handed to another author drops the old links to it.
	 *
	 * @since 1.8.2
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   Post after the update.
	 * @param \WP_Post $before  Post before the update.
	 * @return void
	 */
	public static function on_company_author_change( int $post_id, $after, $before ): void {
		if ( 'wcb_company' !== $after->post_type ) {
			return;
		}
		if ( (int) $after->post_author !== (int) $before->post_author ) {
			self::drop_stale_company_links( $post_id );
		}
		if ( $after->post_title !== $before->post_title ) {
			self::rename_company_jobs( $post_id, $after->post_title );
		}
	}

	/**
	 * Give every company's jobs its current name - the upgrade repair for jobs
	 * renamed before renames reached them.
	 *
	 * @since 1.8.2
	 * @return void
	 */
	public static function sync_company_names(): void {
		$page = 1;
		do {
			$companies = get_posts(
				array(
					'post_type'      => 'wcb_company',
					'post_status'    => 'any',
					'posts_per_page' => 200,
					'paged'          => $page++,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			foreach ( $companies as $company ) {
				self::rename_company_jobs( $company->ID, $company->post_title );
			}
			$batch_size = count( $companies );
		} while ( 200 === $batch_size );
	}

	/**
	 * Copy a company's new name onto its jobs.
	 *
	 * Each job keeps the name in `_wcb_company_name` for listings, search and
	 * feeds, so a rename that stops at the company leaves every job on the old
	 * name (Basecamp 10427543204).
	 *
	 * @since 1.8.2
	 *
	 * @param int    $company_id Company post ID.
	 * @param string $name       New company name.
	 * @return void
	 */
	private static function rename_company_jobs( int $company_id, string $name ): void {
		do {
			$jobs = get_posts(
				array(
					'post_type'      => 'wcb_job',
					'post_status'    => 'any',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded drain; every row fetched is renamed, so the set shrinks each pass.
					'posts_per_page' => 500,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one company's jobs, on rename only.
						array(
							'key'   => '_wcb_company_id',
							'value' => (string) $company_id,
						),
						array(
							'key'     => '_wcb_company_name',
							'value'   => $name,
							'compare' => '!=',
						),
					),
				)
			);
			foreach ( $jobs as $job_id ) {
				update_post_meta( (int) $job_id, '_wcb_company_name', $name );
			}
			$batch_size = count( $jobs );
		} while ( 500 === $batch_size );
	}

	/**
	 * A co-owner taken off a company drops their link to it.
	 *
	 * @since 1.8.2
	 *
	 * @param int|int[] $meta_ids Meta ID(s).
	 * @param int       $post_id  Post ID.
	 * @param string    $meta_key Meta key.
	 * @return void
	 */
	public static function on_company_owner_meta_change( $meta_ids, int $post_id, string $meta_key ): void {
		if ( '_wcb_company_owner' === $meta_key && 'wcb_company' === get_post_type( $post_id ) ) {
			self::drop_stale_company_links( $post_id );
		}
	}

	/**
	 * Most co-owners a company can have, so the panel and every ownership
	 * query stay small.
	 *
	 * @since 1.8.6
	 */
	public const MAX_COMPANY_OWNERS = 20;

	/**
	 * Everyone who runs a company: its creator first, then its co-owners.
	 *
	 * @since 1.8.6
	 *
	 * @param int $company_id Company post ID.
	 * @return array<int, array{id:int, name:string, avatar:string, creator:bool}>
	 */
	public static function company_owners( int $company_id ): array {
		$creator = (int) get_post_field( 'post_author', $company_id );
		$ids     = array_values( array_unique( array_filter( array_merge( array( $creator ), array_map( 'intval', (array) get_post_meta( $company_id, '_wcb_company_owner', false ) ) ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		cache_users( $ids );
		$owners = array();
		foreach ( $ids as $user_id ) {
			if ( ! get_userdata( $user_id ) ) {
				continue;
			}
			$owners[] = array(
				'id'      => $user_id,
				'name'    => \WCB\Modules\Candidates\CandidatesModule::public_name( $user_id ),
				'avatar'  => (string) get_avatar_url( $user_id, array( 'size' => 72 ) ),
				'creator' => $user_id === $creator,
			);
		}
		return $owners;
	}

	/**
	 * Accounts linked to a company: how an employer reaches one an administrator
	 * created for them. company_owners() does not list these.
	 *
	 * @since 1.9.1
	 *
	 * @param int $company_id Company post ID.
	 * @return int[]
	 */
	public static function linked_accounts( int $company_id ): array {
		return array_map(
			'intval',
			get_users(
				array(
					'meta_key'   => '_wcb_company_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => (string) $company_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'orderby'    => 'ID',
					'fields'     => 'ID',
					'number'     => 200,
				)
			)
		);
	}

	/**
	 * A member's companies that another active employer also runs, as a co-owner or through a linked account.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id Author of the companies.
	 * @return array<int, int[]> Company ID => the other people who run it, co-owners first.
	 */
	public static function shared_companies( int $user_id ): array {
		$companies = get_posts(
			array(
				'post_type'      => 'wcb_company',
				'post_status'    => 'any',
				'author'         => $user_id,
				'fields'         => 'ids',
				// Every one: a company left out here goes offline or changes hands wrongly when its author leaves.
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		$shared    = array();
		foreach ( wp_parse_id_list( $companies ) as $company_id ) {
			$people = array_filter(
				array_unique( array_merge( array_column( self::company_owners( $company_id ), 'id' ), self::linked_accounts( $company_id ) ) ),
				static fn ( int $id ): bool => $id !== $user_id
					&& user_can( $id, 'wcb_post_jobs' ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- plugin cap.
					&& ! \WCB\Core\Access::is_banned( $id )
					&& ! \WCB\Modules\Account\AccountDeletionService::is_paused( $id )
			);
			if ( $people ) {
				$shared[ $company_id ] = array_values( $people );
			}
		}
		return $shared;
	}

	/**
	 * Pass a leaving member's shared companies to the next person who runs each, so they stay online and managed.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id Member being deleted.
	 * @return void
	 */
	private static function hand_over_shared_companies( int $user_id ): void {
		foreach ( self::shared_companies( $user_id ) as $company_id => $people ) {
			$next   = array_shift( $people );
			$owners = array_map( 'intval', (array) get_post_meta( $company_id, '_wcb_company_owner', false ) );
			// A new author drops linked accounts that are not co-owners: these people keep the company.
			foreach ( array_diff( $people, $owners ) as $id ) {
				add_post_meta( $company_id, '_wcb_company_owner', (string) $id );
			}
			wp_update_post(
				array(
					'ID'          => $company_id,
					'post_author' => $next,
				)
			);
			delete_post_meta( $company_id, '_wcb_company_owner', (string) $next );
		}
	}

	/**
	 * Who is told about a job: every employer email, community notice and bell row.
	 *
	 * The author, if they are an employer who runs the job's company; else the first employer who
	 * does (an administrator posts for other companies); else the author.
	 *
	 * @since 1.9.1
	 *
	 * @param \WP_Post $job Job post.
	 * @return int User ID, 0 for a job with no author and no employer.
	 */
	public static function job_contact( \WP_Post $job ): int {
		$author     = (int) $job->post_author;
		$company_id = (int) get_post_meta( $job->ID, '_wcb_company_id', true );
		if ( $company_id <= 0 ) {
			return $author;
		}
		$employers = array_filter(
			array_merge( array_column( self::company_owners( $company_id ), 'id' ), self::linked_accounts( $company_id ) ),
			static fn ( int $id ): bool => user_can( $id, 'wcb_post_jobs' ) && ! user_can( $id, 'wcb_manage_settings' ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- plugin caps.
		);
		return ! $employers || in_array( $author, $employers, true ) ? $author : (int) reset( $employers );
	}

	/**
	 * Name an employer a co-owner of a company.
	 *
	 * The one writer of `_wcb_company_owner` (REST, the company edit screen,
	 * WP-CLI): only Employer accounts, never the creator, no duplicates, at
	 * most MAX_COMPANY_OWNERS. Who may call it is the caller's check.
	 *
	 * @since 1.8.6
	 *
	 * @param int $company_id Company post ID.
	 * @param int $user_id    User to add.
	 * @return true|\WP_Error True when added (never false).
	 */
	public static function add_company_owner( int $company_id, int $user_id ): bool|\WP_Error {
		if ( 'wcb_company' !== get_post_type( $company_id ) ) {
			return new \WP_Error( 'wcb_not_found', __( 'Company not found.', 'wp-career-board' ), array( 'status' => 404 ) );
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'wcb_owner_unknown', __( 'No account matches that person.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		$name = \WCB\Modules\Candidates\CandidatesModule::public_name( $user_id );
		if ( ! $user->has_cap( 'wcb_post_jobs' ) ) {
			return new \WP_Error(
				'wcb_owner_not_employer',
				/* translators: %s: person's name. */
				sprintf( __( '%s is not an Employer account. Only Employer accounts can be co-owners.', 'wp-career-board' ), $name ),
				array( 'status' => 400 )
			);
		}
		$owners = array_column( self::company_owners( $company_id ), 'id' );
		if ( in_array( $user_id, $owners, true ) ) {
			return new \WP_Error(
				'wcb_owner_exists',
				/* translators: %s: person's name. */
				sprintf( __( '%s already runs this company.', 'wp-career-board' ), $name ),
				array( 'status' => 409 )
			);
		}
		// The creator counts as one of the owners.
		if ( count( $owners ) > self::MAX_COMPANY_OWNERS ) {
			return new \WP_Error(
				'wcb_owner_limit',
				/* translators: %d: most co-owners a company can have. */
				sprintf( __( 'A company can have up to %d co-owners.', 'wp-career-board' ), self::MAX_COMPANY_OWNERS ),
				array( 'status' => 400 )
			);
		}
		add_post_meta( $company_id, '_wcb_company_owner', (string) $user_id );
		return true;
	}

	/**
	 * Take a co-owner off a company. The creator cannot be removed; their
	 * links to the company are cleared by on_company_owner_meta_change().
	 *
	 * @since 1.8.6
	 *
	 * @param int $company_id Company post ID.
	 * @param int $user_id    Co-owner to remove.
	 * @return bool Whether a co-owner was removed.
	 */
	public static function remove_company_owner( int $company_id, int $user_id ): bool {
		return 'wcb_company' === get_post_type( $company_id ) && delete_post_meta( $company_id, '_wcb_company_owner', (string) $user_id );
	}

	/**
	 * Employers a company's creator may add, matched by name or by exact email.
	 *
	 * A name search never returns emails, so it cannot be used to collect
	 * other employers' addresses; an email matches only in full. At most 10.
	 *
	 * @since 1.8.6
	 *
	 * @param int    $company_id Company post ID.
	 * @param string $search     Name, or a full email address.
	 * @return array<int, array{id:int, name:string, avatar:string}>
	 */
	public static function company_owner_candidates( int $company_id, string $search ): array {
		$search = trim( $search );
		if ( mb_strlen( $search ) < 2 ) {
			return array();
		}
		// Roles that post jobs, without staff roles: the search never lists administrators.
		$staff = array_keys( array_filter( wp_roles()->roles, static fn ( array $role ): bool => ! empty( $role['capabilities']['wcb_manage_settings'] ) ) );
		$roles = array_keys( array_filter( wp_roles()->roles, static fn ( array $role ): bool => ! empty( $role['capabilities']['wcb_post_jobs'] ) ) );
		$args  = array(
			'role__in'     => $roles,
			'role__not_in' => $staff,
			'exclude'      => array_column( self::company_owners( $company_id ), 'id' ),
			'number'       => 10,
			'fields'       => 'ID',
			'orderby'      => 'display_name',
		);
		if ( is_email( $search ) ) {
			$args['search']         = $search;
			$args['search_columns'] = array( 'user_email' );
		} else {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'display_name', 'user_nicename' );
		}
		$found = array();
		foreach ( get_users( $args ) as $user_id ) {
			$found[] = array(
				'id'     => (int) $user_id,
				'name'   => \WCB\Modules\Candidates\CandidatesModule::public_name( (int) $user_id ),
				'avatar' => (string) get_avatar_url( (int) $user_id, array( 'size' => 72 ) ),
			);
		}
		return $found;
	}

	/**
	 * Deleting a user with "attribute all content to" hands their companies over
	 * by a direct posts update, which fires no post_updated.
	 *
	 * @since 1.8.2
	 *
	 * @param int      $user_id  User being deleted.
	 * @param int|null $reassign User their content goes to, or null.
	 * @return void
	 */
	public static function on_company_author_deleted( int $user_id, $reassign ): void {
		if ( ! $reassign ) {
			return;
		}
		$companies = get_posts(
			array(
				'post_type'      => 'wcb_company',
				'post_status'    => 'any',
				'author'         => $user_id,
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		foreach ( $companies as $company_id ) {
			self::drop_stale_company_links( (int) $company_id, (int) $reassign );
		}
	}

	/**
	 * Clear `_wcb_company_id` for users linked to a company they no longer own.
	 *
	 * The link is how an employer reaches a company an admin created for them,
	 * so it counts as ownership; once the company has another owner, a link
	 * left behind would keep the old employer in its applicants (Basecamp
	 * 10401941306, owner decision: clear stale links).
	 *
	 * @since 1.8.2
	 *
	 * @param int $company_id Company post ID.
	 * @param int $author     Author the company is passing to, when not yet saved.
	 * @return void
	 */
	private static function drop_stale_company_links( int $company_id, int $author = 0 ): void {
		$owners   = array_map( 'intval', (array) get_post_meta( $company_id, '_wcb_company_owner', false ) );
		$owners[] = $author ? $author : (int) get_post_field( 'post_author', $company_id );
		foreach ( array_diff( self::linked_accounts( $company_id ), $owners ) as $user_id ) {
			delete_user_meta( $user_id, '_wcb_company_id' );
		}
	}

	/**
	 * Take a removed company's jobs off the site and note why.
	 *
	 * @since 1.8.1
	 *
	 * @param int $company_id Company post ID.
	 * @return void
	 */
	public static function close_company_jobs( int $company_id ): void {
		$of_company = array(
			'post_type'  => 'wcb_job',
			'meta_key'   => '_wcb_company_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => (string) $company_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);
		// Only reviewed jobs close: reopening a closed job skips moderation, so a
		// job still waiting for review goes back to draft and is reviewed as usual.
		self::move_posts(
			$of_company + array( 'post_status' => array( 'publish', 'wcb_expired' ) ),
			'wcb_closed',
			static fn ( int $job_id ) => update_post_meta( $job_id, self::CLOSED_REASON, 'company_removed' )
		);
		self::move_posts(
			$of_company + array( 'post_status' => array( 'pending', 'future' ) ),
			'draft',
			static fn ( int $job_id ) => update_post_meta( $job_id, self::CLOSED_REASON, 'company_removed' )
		);
	}

	/**
	 * Move every post a query matches to a new status, 100 at a time.
	 *
	 * @since 1.8.1
	 *
	 * @param array<string, mixed> $query      get_posts() args (must exclude $new_status).
	 * @param string               $new_status Status to set.
	 * @param callable|null        $before     Called with each post ID before it moves.
	 * @param int                  $limit      Move one page of this many and stop; 0 moves them all.
	 * @return bool Whether the last page was full, so more may be left.
	 */
	private static function move_posts( array $query, string $new_status, ?callable $before = null, int $limit = 0 ): bool {
		$page = $limit > 0 ? $limit : 100;
		// Each pass moves rows out of the query, so page 1 always holds the next batch.
		do {
			$ids = get_posts(
				$query + array(
					'fields'         => 'ids',
					'posts_per_page' => $page,
					'no_found_rows'  => true,
				)
			);
			foreach ( wp_parse_id_list( $ids ) as $id ) {
				if ( $before ) {
					$before( $id );
				}
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => $new_status,
					)
				);
			}
			$full = count( $ids ) === $page;
		} while ( $full && $limit <= 0 );
		return $full;
	}

	/**
	 * Take a deleted employer's jobs and companies off the site.
	 *
	 * WordPress moves them to the chosen user when the admin picks "Attribute
	 * all content to"; without that, neither post type is deleted with its
	 * author, so they stayed public with no owner. Jobs close (applicants are
	 * told, the history stays) and companies go back to draft: off the site
	 * but recoverable (owner decision, 1.8.1). A company someone else also
	 * runs passes to them instead and stays online.
	 *
	 * @since 1.8.1
	 *
	 * @param int      $user_id  User being deleted.
	 * @param int|null $reassign User receiving the content, or null.
	 * @param int      $limit    Posts of each kind this call moves; 0 for all. The account-deletion job pages with it.
	 * @return bool Whether a page was full, so more may be left.
	 */
	public static function retire_owned_listings( int $user_id, ?int $reassign, int $limit = 0 ): bool {
		if ( $reassign ) {
			return false;
		}
		self::hand_over_shared_companies( $user_id );
		$more = false;
		// Reviewed jobs close; unreviewed ones go to draft, because reopening a
		// closed job skips moderation and a colleague of the company could.
		$targets = array(
			array( 'wcb_job', 'wcb_closed', array( 'publish', 'wcb_expired' ) ),
			array( 'wcb_job', 'draft', array( 'pending', 'future' ) ),
			array( 'wcb_company', 'draft', array( 'publish', 'pending', 'future' ) ),
		);
		foreach ( $targets as list( $post_type, $new_status, $from ) ) {
			$more = self::move_posts(
				array(
					'post_type'   => $post_type,
					'post_status' => $from,
					'author'      => $user_id,
				),
				$new_status,
				null,
				$limit
			) || $more;
		}
		return $more;
	}

	/* Note: the `wcb-company-sidebar` widget area was retired in 1.2.x.
	 * The company-profile block now always renders its three default
	 * sidebar blocks (Similar Companies, Recent Jobs, Job Alert) so the
	 * sidebar shape stays product-coherent. Site admins frequently
	 * misassigned generic / footer widgets to the company sidebar, which
	 * produced white-on-white footer columns inside the company profile.
	 * If you need the widget-area pattern back, hook `register_sidebar()`
	 * yourself and call `dynamic_sidebar()` via a filter on the rendered
	 * block output - this plugin no longer exposes the slot. */

	/**
	 * Redirect employers to the employer dashboard after login.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $redirect_to           The redirect destination URL.
	 * @param mixed $requested_redirect_to The requested redirect destination URL passed as a parameter.
	 * @param mixed $user                  WP_User object if login was successful, WP_Error otherwise.
	 * @return mixed
	 */
	public function employer_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! is_string( $redirect_to ) || ! ( $user instanceof \WP_User ) || ! in_array( 'wcb_employer', (array) $user->roles, true ) ) {
			return $redirect_to;
		}
		$requested_redirect_to = is_string( $requested_redirect_to ) ? $requested_redirect_to : '';

		/**
		 * Filters whether employers are sent to the employer dashboard on login.
		 *
		 * Return false to leave the login destination entirely alone, for sites
		 * that route employers somewhere else.
		 *
		 * @since 1.7.1
		 *
		 * @param bool      $enabled               Whether to apply the dashboard redirect.
		 * @param \WP_User  $user                  The user logging in.
		 * @param string    $redirect_to           Destination chosen so far.
		 * @param string    $requested_redirect_to Explicitly requested destination, if any.
		 */
		if ( ! apply_filters( 'wcb_employer_login_redirect_enabled', true, $user, $redirect_to, $requested_redirect_to ) ) {
			return $redirect_to;
		}

		// An explicit redirect_to wins: the member, or the login form, asked to
		// land somewhere specific and this plugin is not entitled to overrule it.
		// wp-login.php always posts the plain admin address, which nobody asked for.
		// Nor is the home page a choice: a theme's Login link carries the page it was clicked on.
		$from_home = untrailingslashit( $requested_redirect_to ) === untrailingslashit( home_url() );
		if ( ! $from_home && ! $this->is_default_login_redirect( $requested_redirect_to ) ) {
			return $redirect_to;
		}

		// Another plugin's login_redirect filter - BuddyPress Redirect, or the
		// site's own login-redirect setting - may already have chosen a
		// destination. Only step in while $redirect_to is still WordPress's
		// untouched default, so this is a default rather than an override
		// (Basecamp 10299127872, Zoho #41525).
		if ( ! ( $from_home && $redirect_to === $requested_redirect_to ) && ! $this->is_default_login_redirect( $redirect_to ) ) {
			return $redirect_to;
		}

		$dashboard_id = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );

		if ( ! $dashboard_id ) {
			return $redirect_to;
		}

		$dashboard_url = get_permalink( $dashboard_id );
		return $dashboard_url ? (string) $dashboard_url : $redirect_to;
	}

	/**
	 * Whether $redirect_to is still WordPress's own default login destination.
	 *
	 * Anything else means somebody - another plugin, or the site owner's
	 * setting - has already expressed a preference worth deferring to.
	 *
	 * @since 1.7.1
	 *
	 * @param string $redirect_to Destination chosen so far.
	 * @return bool
	 */
	private function is_default_login_redirect( string $redirect_to ): bool {
		$redirect_to = trim( $redirect_to );

		if ( '' === $redirect_to ) {
			return true;
		}

		$strip = static function ( string $url ): string {
			$url = explode( '?', $url, 2 )[0];
			return untrailingslashit( $url );
		};

		return $strip( $redirect_to ) === $strip( admin_url() );
	}

	/**
	 * Add wcb-company-page body class on wcb_company single pages.
	 *
	 * Enables the block stylesheet to suppress any active theme's sidebar and
	 * duplicate post title so the layout works consistently across all themes.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $classes Existing body classes.
	 * @return string[]
	 */
	public function add_company_body_class( array $classes ): array {
		if ( is_singular( 'wcb_company' ) ) {
			$classes[] = 'wcb-company-page';
		}
		return $classes;
	}

	/**
	 * Replace default post content with the company-profile block on single company pages.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $content Original post content.
	 * @return mixed Block-rendered output or original content.
	 */
	public function inject_company_profile( $content ) {
		if ( ! is_string( $content ) ) {
			return $content; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_singular( 'wcb_company' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		return render_block(
			array(
				'blockName'    => 'wp-career-board/company-profile',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * Serve the company-archive block template on the wcb_company archive.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $template Path to the template file to include.
	 * @return mixed Overridden or original template path.
	 */
	public function archive_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_post_type_archive( 'wcb_company' ) || \WCB\Core\TemplateOverride::block_theme() ) {
			return $template;
		}

		$custom = WCB_DIR . 'modules/employers/templates/archive-wcb-company.php';
		if ( file_exists( $custom ) ) {
			return $custom;
		}

		return $template;
	}

	/**
	 * Serve the plugin-shipped single company template for `/companies/{slug}/`.
	 *
	 * Mirrors `Jobs_Module::single_job_template()` and Pro's
	 * `Resume_Module::single_resume_template()` so single company pages render
	 * with the same `get_header() + block + get_footer()` chrome as single
	 * jobs and single resumes — same width, same product family, same font
	 * (which is the active theme's body font; the plugin contributes zero
	 * font CSS of its own). Without this filter, `/companies/{slug}/` falls
	 * back to the theme's default `single.php` which uses different chrome
	 * (sidebar, narrower content column, theme single-page typography), so
	 * the archive and single visually drift apart.
	 *
	 * Theme integrations that ship their own `single-wcb_company.php` win via
	 * WP's template hierarchy — we only step in when the theme has not.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed  $template Template path WP would otherwise load.
	 * @return mixed
	 */
	public function single_company_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_singular( 'wcb_company' ) ) {
			return $template;
		}
		// Theme integrations (Reign, BuddyX Pro) set their own template via single_template.
		// See TemplateOverride - theme templates and the bundled integrations both win.
		if ( \WCB\Core\TemplateOverride::keep( $template, 'single-wcb_company.php' ) ) {
			return $template;
		}
		$override = WCB_DIR . 'modules/employers/templates/single-wcb_company.php';
		return file_exists( $override ) ? $override : $template;
	}

	/**
	 * Register the wcb_company post type.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			'wcb_company',
			array(
				'labels'          => array(
					'name'               => __( 'Companies', 'wp-career-board' ),
					'singular_name'      => __( 'Company', 'wp-career-board' ),
					'add_new_item'       => __( 'Add New Company', 'wp-career-board' ),
					'edit_item'          => __( 'Edit Company', 'wp-career-board' ),
					'view_item'          => __( 'View company', 'wp-career-board' ),
					'not_found'          => __( 'No companies found.', 'wp-career-board' ),
					'not_found_in_trash' => __( 'No companies found in Trash.', 'wp-career-board' ),
				),
				'public'          => true,
				'show_in_rest'    => true,
				'show_in_menu'    => false,
				'supports'        => array( 'title', 'editor', 'thumbnail' ),
				'rewrite'         => array(
					'slug'       => 'companies',
					'with_front' => false,
				),
				'has_archive'     => 'companies',
				'capability_type' => array( 'wcb_company', 'wcb_companies' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Companies an employer runs, as id => name, sorted by name.
	 *
	 * One employer can run many companies (agencies, recruiters): every company
	 * they created, every company naming them in `_wcb_company_owner`, and the
	 * company linked on their account.
	 *
	 * @since 1.8.1
	 *
	 * @param int  $user_id   Employer user ID.
	 * @param bool $live_only Only companies with a public page (what a job may name).
	 * @return array<int, string>
	 */
	public static function owned_companies( int $user_id, bool $live_only = false ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$statuses = $live_only ? array( 'publish' ) : array( 'publish', 'pending', 'draft' );
		// shortcut: capped at 200 companies per employer; raise it if an agency outgrows that.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one indexed lookup; the only interpolation is a %s placeholder per status.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title FROM {$wpdb->posts}
				 WHERE post_type = 'wcb_company' AND post_status IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . " )
				   AND ( post_author = %d
				         OR ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_company_owner' AND meta_value = %s ) )
				 ORDER BY post_title ASC
				 LIMIT 200",
				...array_merge( $statuses, array( $user_id, (string) $user_id ) )
			)
		);
		// phpcs:enable
		$companies = array();
		foreach ( (array) $rows as $row ) {
			$companies[ (int) $row->ID ] = \WCB\Core\Text::title( (string) $row->post_title );
		}
		$linked = \WCB\Core\CompanyMetaShape::resolve_company_id( $user_id );
		if ( $linked > 0 && ! isset( $companies[ $linked ] ) ) {
			$companies[ $linked ] = \WCB\Core\Text::title( (string) get_post_field( 'post_title', $linked ) );
		}
		return $companies;
	}

	/**
	 * Whether a member must not see a company: they blocked its owner, or its
	 * owner blocked them. A blocked team member does not hide it, and someone
	 * who helps run the company keeps access to it.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Post $company Company post.
	 * @param int      $viewer  Current user ID.
	 * @return bool
	 */
	public static function is_hidden_company( \WP_Post $company, int $viewer ): bool {
		return \WCB\Core\Blocks::is_hidden( $viewer, (int) $company->post_author ) && ! isset( self::owned_companies( $viewer )[ $company->ID ] );
	}

	/**
	 * The companies an employer runs, as dashboard cards: main first, then by
	 * name, each with its open jobs and applications (two grouped queries).
	 *
	 * @since 1.8.1
	 *
	 * @param int $user_id Employer user ID.
	 * @return array<int, array{id:int, name:string, logo:string, initials:string, isMain:bool, status:string, statusLabel:string, openJobs:int, applications:int, stats:string, permalink:string, canRemove:bool}>
	 */
	public static function company_cards( int $user_id ): array {
		$companies = self::owned_companies( $user_id );
		if ( ! $companies ) {
			return array();
		}
		$ids  = array_keys( $companies );
		$main = \WCB\Core\CompanyMetaShape::resolve_company_id( $user_id );
		$open = \WCB\Core\CompanyMetaShape::open_job_counts( $ids );
		\WCB\Core\CompanyMetaShape::prime_logos( $ids );

		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built from the ID count; COUNT only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT co.meta_value AS company_id, COUNT(*) AS c
				 FROM {$wpdb->postmeta} co
				 INNER JOIN {$wpdb->postmeta} aj ON aj.meta_key = '_wcb_job_id' AND aj.meta_value = CAST( co.post_id AS CHAR )
				 INNER JOIN {$wpdb->posts} app ON app.ID = aj.post_id AND app.post_type = 'wcb_application' AND app.post_status = 'publish'
				 WHERE co.meta_key = '_wcb_company_id' AND co.meta_value IN ( {$in} )
				 GROUP BY co.meta_value",
				...array_map( 'strval', $ids )
			)
		);
		// phpcs:enable
		$apps = array();
		foreach ( (array) $rows as $row ) {
			$apps[ (int) $row->company_id ] = (int) $row->c;
		}

		$status_labels = array(
			'pending' => __( 'Waiting for review', 'wp-career-board' ),
			'draft'   => __( 'Draft, not public', 'wp-career-board' ),
		);
		$cards         = array();
		foreach ( $companies as $id => $name ) {
			$status  = (string) get_post_status( $id );
			$n_open  = (int) ( $open[ $id ] ?? 0 );
			$n_apps  = (int) ( $apps[ $id ] ?? 0 );
			$cards[] = array(
				'id'           => (int) $id,
				'name'         => (string) $name,
				'logo'         => \WCB\Core\CompanyMetaShape::logo_url( (int) $id ),
				'initials'     => \WCB\Core\CompanyMetaShape::initials( (string) $name ),
				'isMain'       => (int) $id === $main,
				'status'       => $status,
				'statusLabel'  => $status_labels[ $status ] ?? '',
				'openJobs'     => $n_open,
				'applications' => $n_apps,
				'stats'        => sprintf(
					/* translators: 1: the open jobs count, 2: the applications count (each already a phrase). */
					_x( '%1$s · %2$s', 'company card stats', 'wp-career-board' ),
					/* translators: %s: number of open jobs. */
					sprintf( _n( '%s open job', '%s open jobs', $n_open, 'wp-career-board' ), number_format_i18n( $n_open ) ),
					/* translators: %s: number of applications. */
					sprintf( _n( '%s application', '%s applications', $n_apps, 'wp-career-board' ), number_format_i18n( $n_apps ) )
				),
				'permalink'    => 'publish' === $status ? (string) get_permalink( $id ) : '',
				// Only its creator removes a company; a colleague who runs it cannot close their jobs.
				'canRemove'    => (int) get_post_field( 'post_author', $id ) === $user_id,
			);
		}
		usort( $cards, static fn ( array $a, array $b ): int => array( ! $a['isMain'], strtolower( $a['name'] ) ) <=> array( ! $b['isMain'], strtolower( $b['name'] ) ) );
		return $cards;
	}

	/**
	 * Whether a job is in the employer's dashboard scope: they posted it, or it
	 * belongs to a company they run.
	 *
	 * @since 1.8.1
	 *
	 * @param int      $user_id Employer user ID.
	 * @param \WP_Post $job     Job post.
	 * @return bool
	 */
	public static function owns_job( int $user_id, \WP_Post $job ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( (int) $job->post_author === $user_id ) {
			return true;
		}
		// Asked once per job in a list: read once per request, and again after any post, meta or user change.
		$key = $user_id . '|' . wp_cache_get_last_changed( 'posts' ) . '|' . wp_cache_get_last_changed( 'users' );
		if ( ! isset( self::$owned[ $key ] ) ) {
			self::$owned = array( $key => self::owned_companies( $user_id ) );
		}
		return isset( self::$owned[ $key ][ (int) get_post_meta( $job->ID, '_wcb_company_id', true ) ] );
	}

	/**
	 * SQL condition selecting the jobs in an employer's dashboard scope.
	 *
	 * The single definition behind every employer-dashboard number and list:
	 * jobs the employer posted OR jobs whose `_wcb_company_id` is a company they
	 * run. Resolved in SQL (indexed `wcb_meta_key_value` lookup), so no job IDs
	 * are loaded into PHP.
	 *
	 * @since 1.8.1
	 *
	 * @param int    $user_id    Employer user ID.
	 * @param string $alias      Alias of the posts table holding the job rows.
	 * @param int    $company_id Narrow to one of the employer's companies, 0 for all.
	 *                           A company they do not run matches nothing.
	 * @return string Prepared SQL condition.
	 */
	public static function job_scope_sql( int $user_id, string $alias, int $company_id = 0 ): string {
		global $wpdb;
		$companies = array_keys( self::owned_companies( $user_id ) );
		if ( $company_id > 0 ) {
			$companies = in_array( $company_id, $companies, true ) ? array( $company_id ) : array();
		}
		$by_company = $companies
			? $wpdb->prepare(
				"%i.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_company_id' AND meta_value IN ( " . implode( ', ', array_fill( 0, count( $companies ), '%s' ) ) . ' ) )',
				array_merge( array( $alias ), array_map( 'strval', $companies ) )
			)
			: '';
		if ( $company_id > 0 ) {
			return '' !== $by_company ? $by_company : '1 = 0';
		}
		$by_author = $wpdb->prepare( '%i.post_author = %d', $alias, $user_id );
		return '' !== $by_company ? "( {$by_author} OR {$by_company} )" : $by_author;
	}

	/**
	 * FROM + WHERE for the applications on an employer's dashboard-scope jobs.
	 *
	 * Shared by GET /employers/me/applications and dashboard_counts() so the
	 * Applications list and the header numbers count the same rows.
	 *
	 * @since 1.8.1
	 *
	 * @param int $user_id    Employer user ID.
	 * @param int $company_id Narrow to one company, 0 for all.
	 * @return string Prepared SQL, aliases `app` and `job`.
	 */
	public static function applications_scope_sql( int $user_id, int $company_id = 0 ): string {
		global $wpdb;
		$statuses = \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built from the status count; the scope condition is already prepared.
		return $wpdb->prepare(
			"FROM {$wpdb->posts} app
			 INNER JOIN {$wpdb->postmeta} pm_job
			        ON pm_job.post_id = app.ID AND pm_job.meta_key = '_wcb_job_id'
			 INNER JOIN {$wpdb->posts} job
			        ON job.ID = CAST(pm_job.meta_value AS UNSIGNED) AND job.post_type = 'wcb_job'
			       AND job.post_status IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . " )
			 WHERE app.post_type = 'wcb_application'
			   AND app.post_status = 'publish'",
			...$statuses
		) . ' AND ' . self::job_scope_sql( $user_id, 'job', $company_id );
		// phpcs:enable
	}

	/**
	 * Applications each job shows its employer, in one query. Only published ones: a paused applicant's are drafts.
	 *
	 * @since 1.9.1
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int,int> Job ID => count; jobs without applications are left out.
	 */
	public static function application_counts( array $job_ids ): array {
		if ( ! $job_ids ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $job_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT aj.meta_value AS job_id, COUNT(*) AS cnt FROM {$wpdb->postmeta} aj
				 INNER JOIN {$wpdb->posts} app ON app.ID = aj.post_id AND app.post_type = 'wcb_application' AND app.post_status = 'publish'
				 WHERE aj.meta_key = '_wcb_job_id' AND aj.meta_value IN ( {$in} ) GROUP BY aj.meta_value",
				...array_map( 'strval', $job_ids )
			)
		);
		// phpcs:enable
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->job_id ] = (int) $row->cnt;
		}
		return $counts;
	}

	/**
	 * Header numbers for the employer dashboard, all over job_scope_sql().
	 *
	 * `jobs_with_apps` is keyed by company ID (0 = jobs with no company) so the
	 * Applications hint can follow the company filter; its sum is the total.
	 *
	 * @since 1.8.1
	 *
	 * @param int $user_id Employer user ID.
	 * @return array{total_jobs:int, live_jobs:int, total_apps:int, new_apps:int, awaiting_apps:int, jobs_with_apps:array<int,int>}
	 */
	public static function dashboard_counts( int $user_id ): array {
		global $wpdb;
		$statuses = \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- every fragment is prepared; COUNT(*) only.
		$jobs_where = $wpdb->prepare(
			"job.post_type = 'wcb_job' AND job.post_status IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )',
			...$statuses
		) . ' AND ' . self::job_scope_sql( $user_id, 'job' );

		$jobs = $wpdb->get_row( "SELECT COUNT(*) AS total, COALESCE( SUM( job.post_status = 'publish' ), 0 ) AS live FROM {$wpdb->posts} job WHERE {$jobs_where}" );
		$apps = $wpdb->get_row(
			$wpdb->prepare(
				// awaiting: not reviewed yet (no status counts as submitted, as on the Applications chips).
				"SELECT COUNT(*) AS total, COALESCE( SUM( app.post_date_gmt >= %s ), 0 ) AS recent,
				        COALESCE( SUM( COALESCE( NULLIF( ( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = app.ID AND meta_key = '_wcb_status' LIMIT 1 ), '' ), 'submitted' ) = 'submitted' ), 0 ) AS awaiting " . self::applications_scope_sql( $user_id ),
				gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS )
			)
		);
		// Same rule as each tile's appCount (application_counts()).
		$with_apps = $wpdb->get_results(
			"SELECT COALESCE( co.meta_value, '0' ) AS company_id, COUNT(*) AS cnt
			 FROM {$wpdb->posts} job
			 LEFT JOIN {$wpdb->postmeta} co ON co.post_id = job.ID AND co.meta_key = '_wcb_company_id'
			 WHERE {$jobs_where}
			   AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} aj INNER JOIN {$wpdb->posts} app ON app.ID = aj.post_id AND app.post_type = 'wcb_application' AND app.post_status = 'publish' WHERE aj.meta_key = '_wcb_job_id' AND aj.meta_value = CAST( job.ID AS CHAR ) )
			 GROUP BY company_id"
		);
		// phpcs:enable

		$by_company = array();
		foreach ( (array) $with_apps as $row ) {
			$by_company[ (int) $row->company_id ] = ( $by_company[ (int) $row->company_id ] ?? 0 ) + (int) $row->cnt;
		}

		return array(
			'total_jobs'     => (int) ( $jobs->total ?? 0 ),
			'live_jobs'      => (int) ( $jobs->live ?? 0 ),
			'total_apps'     => (int) ( $apps->total ?? 0 ),
			'new_apps'       => (int) ( $apps->recent ?? 0 ),
			'awaiting_apps'  => (int) ( $apps->awaiting ?? 0 ),
			'jobs_with_apps' => $by_company,
		);
	}

	/**
	 * Whether the employer dashboard shows Credits (nav item, Overview tile, panel).
	 *
	 * Only where credits mean something to this employer: credits are on and they
	 * hold some, just bought some, can buy some, or post to a board that charges.
	 *
	 * @since 1.8.4
	 *
	 * @param int $user_id    Employer user ID.
	 * @param int $just_added Credits the checkout return just added (0 if none).
	 * @return bool
	 */
	public static function shows_credits( int $user_id, int $just_added = 0 ): bool {
		if ( ! apply_filters( 'wcb_credits_enabled', false ) ) {
			return false;
		}
		if ( $just_added > 0
			|| (int) apply_filters( 'wcb_employer_credit_balance', 0, $user_id ) > 0
			|| '' !== (string) apply_filters( 'wcb_credit_purchase_url', '' ) ) {
			return true;
		}
		if ( \WCB\Modules\Jobs\JobPayment::is_exempt() ) {
			return false;
		}
		foreach ( \WCB\Modules\Boards\BoardsModule::options_for_employer( $user_id ) as $board ) {
			if ( (int) apply_filters( 'wcb_board_credit_cost', 0, (int) $board['id'] ) > 0 ) {
				return true;
			}
		}
		return false;
	}
}
