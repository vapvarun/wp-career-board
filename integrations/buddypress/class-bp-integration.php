<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated name matches WP convention for multi-word classes.
/**
 * BuddyPress integration for WP Career Board.
 *
 * Activated automatically when BuddyPress is active (buddypress() function exists).
 * Provides:
 *  - BP member types: 'employer' and 'candidate' (synced from WCB roles)
 *  - Activity stream entries when a job is posted or an application is submitted
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Integrations\Buddypress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BuddyPress integration.
 *
 * @since 1.0.0
 */
class BpIntegration {

	/**
	 * Career Board role => BuddyPress member type.
	 *
	 * @since 1.8.3
	 */
	private const MEMBER_TYPES = array(
		'wcb_employer'  => 'employer',
		'wcb_candidate' => 'candidate',
	);

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'bp_init', array( $this, 'register_member_types' ) );
		add_action( 'wcb_job_created', array( $this, 'activity_job_posted' ) );
		// Priority 20: Pro's group-aware entry (wcb_job_approved, fired at 10)
		// goes first and this one then finds it instead of posting a twin.
		add_action( 'transition_post_status', array( $this, 'activity_job_first_published' ), 20, 3 );
	}

	/**
	 * Announce a job published by any path other than the job form.
	 *
	 * The job form announces through wcb_job_created once the price is
	 * collected, so a job inserted already published ('new') is left to it;
	 * imports skip the stream on purpose. Reopening an ended job is not a new
	 * job, so it never posts again.
	 *
	 * @since 1.8.2
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Previous status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public function activity_job_first_published( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'wcb_job' !== $post->post_type || 'publish' !== $new_status || in_array( $old_status, array( 'new', 'publish', 'wcb_expired', 'wcb_closed', 'trash' ), true ) ) {
			return;
		}
		$this->activity_job_posted( $post->ID );
	}

	/**
	 * Register 'employer' and 'candidate' BuddyPress member types and sync them
	 * from WCB roles whenever a user's role is changed.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_member_types(): void {
		bp_register_member_type(
			'employer',
			array(
				'labels' => array(
					'name'          => __( 'Employers', 'wp-career-board' ),
					'singular_name' => __( 'Employer', 'wp-career-board' ),
				),
			)
		);

		bp_register_member_type(
			'candidate',
			array(
				'labels' => array(
					'name'          => __( 'Candidates', 'wp-career-board' ),
					'singular_name' => __( 'Candidate', 'wp-career-board' ),
				),
			)
		);

		// Sync WCB role → BP member type on user save.
		add_action(
			'set_user_role',
			function ( int $user_id, string $role ): void {
				if ( 'wcb_employer' === $role ) {
					bp_set_member_type( $user_id, 'employer' );
				}
				if ( 'wcb_candidate' === $role ) {
					bp_set_member_type( $user_id, 'candidate' );
				}
			},
			10,
			2
		);
		// Members now get our roles added (1.8.3), which fires add_user_role,
		// not set_user_role. Append so an employer who applies keeps both types.
		add_action(
			'add_user_role',
			function ( int $user_id, string $role ): void {
				$types = self::MEMBER_TYPES;
				if ( isset( $types[ $role ] ) ) {
					bp_set_member_type( $user_id, $types[ $role ], true );
				}
			},
			10,
			2
		);
		// An owner unticking Employer or Candidate takes the member type away too.
		add_action(
			'remove_user_role',
			function ( int $user_id, string $role ): void {
				$types = self::MEMBER_TYPES;
				if ( isset( $types[ $role ] ) ) {
					bp_remove_member_type( $user_id, $types[ $role ] );
				}
			},
			10,
			2
		);
	}

	/**
	 * Post a BuddyPress activity entry when a WCB job is published.
	 *
	 * @since 1.0.0
	 *
	 * @param int $job_id Post ID of the newly created job.
	 * @return void
	 */
	public function activity_job_posted( int $job_id ): void {
		if ( ! function_exists( 'bp_activity_add' ) ) {
			return;
		}
		$job = get_post( $job_id );
		if ( ! $job instanceof \WP_Post || 'publish' !== $job->post_status || self::job_activity_exists( $job_id ) ) {
			return;
		}

		bp_activity_add(
			array(
				'user_id'       => (int) $job->post_author,
				'action'        => sprintf(
					/* translators: 1: linked author name, 2: linked job title */
					__( '%1$s posted a new job: %2$s', 'wp-career-board' ),
					bp_core_get_userlink( (int) $job->post_author ),
					'<a href="' . esc_url( (string) get_permalink( $job_id ) ) . '">' . esc_html( $job->post_title ) . '</a>'
				),
				'component'     => 'wp-career-board',
				'type'          => 'wcb_job_posted',
				'item_id'       => $job_id,
				'hide_sitewide' => false,
			)
		);
	}

	/**
	 * Whether the stream already announces this job, from Free or from Pro
	 * (component 'wcb', or 'groups' with the job as the secondary item).
	 *
	 * @since 1.8.2
	 *
	 * @param int $job_id Job post ID.
	 * @return bool
	 */
	public static function job_activity_exists( int $job_id ): bool {
		global $wpdb;
		$table = buddypress()->activity->table_name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BP table name; one indexed lookup per publish.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE type = 'wcb_job_posted' AND ( ( component IN ( 'wp-career-board', 'wcb' ) AND item_id = %d ) OR ( component = 'groups' AND secondary_item_id = %d ) ) LIMIT 1", $job_id, $job_id ) );
	}
}
