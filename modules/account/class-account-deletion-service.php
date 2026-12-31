<?php
/**
 * A member deleting their own account (Account Deletion Standard, owner 2026-12-28).
 *
 * @package WP_Career_Board
 * @since   1.7.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Account;

use WCB\Modules\Gdpr\GdprModule;
use WCB\Modules\Moderation\HiddenContent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Delete my account", and the clean-up that runs whenever any account is deleted.
 *
 * The member asks (password checked by the route); WordPress's own erasure request emails the link. Once they open it
 * the account is paused for the wait (filter `wcb_account_delete_wait`, a week): it can't apply or post, and its jobs,
 * company pages, resumes and profile are hidden. Cancel deletion during the wait puts everything back. After the wait a
 * background job deletes everything the member posted, a small page per run, then the account, and completes the
 * request.
 *
 * Whoever deletes a user (wp-admin, WP-CLI, another plugin, this flow), the same job clears what Career Board stored for
 * that user id, through the personal-data providers (GdprModule). Money records are never deleted: the credit ledger
 * loses its link to the member and is kept for accounting.
 *
 * @since 1.7.0
 * @since 1.9.1 Core request, a paused wait, and the deleting in background steps.
 */
class AccountDeletionService {

	/** Background job that clears one member's data, a page per run. Args: user id, blog id. */
	public const ERASE_HOOK = 'wcb_erase_user';

	/** Marks an erasure request the member filed with "Delete my account". */
	public const APP_DELETE_FLAG = 'wcb_delete_account';

	/** Request data key holding the member's user id: a request is matched by id, never by an email that can change. */
	public const REQUEST_USER_KEY = 'wcb_user_id';

	/** Request data key: the status a request someone else filed had before the member took it over (Cancel restores it). */
	public const ADOPTED_KEY = 'wcb_adopted_from';

	/** Request data key: true only when the member confirmed through the emailed link, which proves the mailbox. */
	public const EMAIL_PROVEN_KEY = 'wcb_email_proven';

	/** Per-site user option: UTC time the paused account starts being deleted. */
	public const PAUSE_OPTION = 'wcb_delete_after';

	/** HiddenContent reason for the posts a pause takes off the site. */
	public const HIDDEN_BY = 'deletion';

	/** Before 1.9.1: when a scheduled deletion ran. Read once, by migrate_legacy(). */
	public const META_SCHEDULED = '_wcb_deletion_scheduled_at';

	/** Before 1.9.1: the lock of a scheduled deletion. Read once, by migrate_legacy(). */
	public const META_LOCKED = '_wcb_deletion_locked';

	/** Before 1.9.1: the daily job that ran due deletions. Unscheduled by migrate_legacy(). */
	public const CRON_HOOK = 'wcb_process_account_deletions';

	/** Option prefix of a member's erase state. */
	private const STATE_PREFIX = 'wcb_erase_';

	/** Action Scheduler group. */
	private const GROUP = 'wp-career-board';

	/** Tries per page before the job stops and logs; a killed or failed page runs again after 5, 10, then 20 minutes. */
	private const STEP_TRIES = 3;

	/** Seconds before the first retry of a page; doubles per try. */
	private const RETRY_AFTER = 300;

	/**
	 * The user a network delete is removing, so each per-site removal closes the account.
	 *
	 * @var int
	 */
	private static int $network_delete = 0;

	/** Whether the confirmation now running came from the member's password, not the emailed link. */
	private static bool $by_password = false;

	/**
	 * Hook the flow.
	 *
	 * @since 1.7.0
	 * @return void
	 */
	public function boot(): void {
		// Any account removed, by anyone: queue the job that clears what Career Board stored for that user id.
		// `delete_user` runs before core reassigns or deletes the member's posts. On multisite a member removed from
		// one site fires `remove_user_from_blog`; a network delete fires `wpmu_delete_user`, then that for each site.
		add_action( 'delete_user', array( self::class, 'queue_user_erase' ) );
		add_action( 'remove_user_from_blog', array( self::class, 'on_removed_from_site' ), 10, 2 );
		add_action( 'wpmu_delete_user', array( self::class, 'on_network_delete' ) );
		add_action( self::ERASE_HOOK, array( self::class, 'run_erase_job' ), 10, 2 );

		// Proof of the request: the email link counts only when opened signed in as that member (priority 5, before core's 10).
		add_action( 'user_request_action_confirmed', array( self::class, 'confirm_needs_member' ), 5 );
		add_action( 'user_request_action_confirmed', array( self::class, 'start_wait' ), 20 );
		add_action( 'profile_update', array( self::class, 'drop_pending_on_email_change' ), 10, 2 );
		add_filter( 'user_request_action_email_content', array( self::class, 'request_email_note' ), 10, 2 );
		add_filter( 'user_request_action_confirmed_message', array( self::class, 'confirmed_message' ), 10, 2 );

		// A site with no dashboard page: the member cancels on their wp-admin profile, where the email's link goes.
		add_action( 'show_user_profile', array( self::class, 'render_profile_cancel' ) );
		add_action( 'admin_post_wcb_cancel_own_deletion', array( self::class, 'cancel_from_profile' ) );

		// Every Career Board REST write from a paused member is refused, whatever its permission callback.
		add_filter( 'rest_request_before_callbacks', array( self::class, 'refuse_paused_writes' ), 10, 3 );
	}

	/**
	 * File (or reuse) the WordPress erasure request for a member deleting their own account. With the password proven
	 * the request is confirmed and the wait starts now; without it WordPress emails the confirmation link ("I don't
	 * know my password") and opening it starts the wait.
	 *
	 * @since 1.9.1
	 *
	 * @param \WP_User $user   The member.
	 * @param bool     $proven The caller checked the member's password.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool}|\WP_Error 403 for an administrator;
	 *     core's `privacy_email_error` when only the email failed (the request is kept, so trying again resends it).
	 */
	public static function request_account_deletion( \WP_User $user, bool $proven = false ) {
		if ( user_can( $user, 'manage_options' ) ) {
			return new \WP_Error(
				'wcb_delete_forbidden',
				__( 'Site administrators can\'t delete their own account here. Use the Users screen in wp-admin instead.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}
		$request_id = self::open_request_id( $user );
		$open       = $request_id ? wp_get_user_request( $request_id ) : null;
		if ( $open && 'request-pending' === $open->status && strtolower( (string) $open->email ) !== strtolower( (string) $user->user_email ) ) {
			// An unconfirmed request for an address the member no longer uses: its link went there.
			wp_delete_post( $request_id, true );
			$request_id = 0;
		}

		if ( ! $request_id ) {
			$request_id = wp_create_user_request(
				(string) $user->user_email,
				'remove_personal_data',
				array(
					self::APP_DELETE_FLAG  => true,
					self::REQUEST_USER_KEY => (int) $user->ID,
				)
			);
			if ( is_wp_error( $request_id ) ) {
				return $request_id;
			}
		} else {
			// A request the site owner filed for this member becomes the member's own. open_request_id() never returns
			// one that names another member. The owner's yes is not the member's: it goes back to pending for the
			// member's password (confirmed below) or link, and Cancel gives it back as it was.
			$request = wp_get_user_request( $request_id );
			$data    = (array) $request->request_data;
			if ( empty( $data[ self::APP_DELETE_FLAG ] ) || empty( $data[ self::REQUEST_USER_KEY ] ) ) {
				if ( ! $proven && 'request-confirmed' === $request->status ) {
					// No link can be sent for a request already confirmed for another purpose.
					return new \WP_Error( 'wcb_delete_request_confirmed', __( 'An erasure request is already open for your account. Use your password, or ask the site admin.', 'wp-career-board' ), array( 'status' => 409 ) );
				}
				if ( empty( $data[ self::APP_DELETE_FLAG ] ) ) {
					$data[ self::ADOPTED_KEY ] = (string) $request->status;
				}
				$data[ self::APP_DELETE_FLAG ]  = true;
				$data[ self::REQUEST_USER_KEY ] = (int) $user->ID;
				wp_update_post(
					array(
						'ID'           => $request_id,
						'post_status'  => 'request-pending',
						'post_content' => wp_slash( wp_json_encode( $data ) ),
					)
				);
			}
			if ( 'request-confirmed' === get_post_status( $request_id ) ) {
				self::start_wait( $request_id );
				return self::deletion_status( (int) $user->ID );
			}
		}

		if ( $proven ) {
			// The password is the member's yes: core marks the request confirmed (Tools > Erase Personal Data shows it),
			// then start_wait() pauses the account and the one email goes out with the date and Cancel link.
			self::$by_password = true;
			do_action( 'user_request_action_confirmed', (int) $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own confirm hook.
			self::$by_password = false;
			return self::deletion_status( (int) $user->ID );
		}

		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return self::deletion_status( (int) $user->ID );
	}

	/**
	 * Where a member's own deletion stands.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool} status: none, pending (email not
	 *     opened yet), scheduled (paused, deleting starts at delete_after, UTC) or deleting (no way back).
	 */
	public static function deletion_status( int $user_id ): array {
		$user       = get_userdata( $user_id );
		$stored     = (int) ( self::state( $user_id )['request'] ?? 0 );
		$request_id = $stored && self::member_to_delete( $stored, $user_id ) ? $stored : ( $user ? self::open_request_id( $user, true ) : 0 );
		$after      = self::delete_after( $user_id );
		$status     = 'none';
		if ( $after ) {
			$status = time() < $after ? 'scheduled' : 'deleting';
		} elseif ( $request_id && 'request-pending' === get_post_status( $request_id ) ) {
			$status = 'pending';
		}
		return array(
			'status'       => $status,
			'request_id'   => $request_id,
			'delete_after' => $after,
			'can_cancel'   => in_array( $status, array( 'pending', 'scheduled' ), true ),
		);
	}

	/**
	 * The member-facing shape of a deletion status, in the site's words: the REST routes and the dashboard panel.
	 *
	 * @since 1.9.1
	 *
	 * @param array{status:string,request_id:int,delete_after:int,can_cancel:bool} $state Status.
	 * @return array<string, mixed>
	 */
	public static function status_payload( array $state ): array {
		$after   = (int) $state['delete_after'];
		$message = '';
		if ( 'pending' === $state['status'] ) {
			$message = __( 'We sent a confirmation link to your email address. Open it to confirm. Nothing is deleted until then.', 'wp-career-board' ) . ' ' . self::wait_notice( 0 );
		} elseif ( 'scheduled' === $state['status'] ) {
			$message = self::wait_notice( $after );
		} elseif ( 'deleting' === $state['status'] ) {
			$message = __( 'Your account and everything you posted are being deleted. This can take a few minutes.', 'wp-career-board' );
		}
		return array(
			'status'             => $state['status'],
			'requested'          => 'none' !== $state['status'],
			'deleted'            => false,
			'request_id'         => (int) $state['request_id'],
			'delete_after'       => $after ? gmdate( 'Y-m-d\TH:i:s\Z', $after ) : null,
			'delete_after_label' => $after ? \WCB\Core\Time::date_label( $after, '' ) : '',
			'can_cancel'         => (bool) $state['can_cancel'],
			'message'            => $message,
		);
	}

	/**
	 * Cancel a member's own deletion before it starts: unpause, put their posts back, stop the job, withdraw the
	 * request. Nothing was deleted during the wait.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return true|\WP_Error 409 once deleting has started, or when there is nothing to cancel.
	 */
	public static function cancel_account_deletion( int $user_id ) {
		$state = self::deletion_status( $user_id );
		if ( ! $state['can_cancel'] ) {
			return new \WP_Error(
				'wcb_delete_not_cancellable',
				'deleting' === $state['status'] ? __( 'Your account is already being deleted, so it can no longer be cancelled.', 'wp-career-board' ) : __( 'There is no account deletion to cancel.', 'wp-career-board' ),
				array( 'status' => 409 )
			);
		}
		self::unschedule( array( $user_id, get_current_blog_id() ) );
		if ( ! empty( self::state( $user_id )['request'] ) ) {
			delete_option( self::STATE_PREFIX . $user_id );
		}
		// Puts back the first page now; a member with more has the rest put back by the job.
		self::unpause( $user_id );
		$request = $state['request_id'] ? wp_get_user_request( $state['request_id'] ) : null;
		if ( $request && isset( $request->request_data[ self::ADOPTED_KEY ] ) ) {
			// The site owner filed it: give it back as it was, without the member's own deletion on it.
			$data = (array) $request->request_data;
			wp_update_post(
				array(
					'ID'           => (int) $request->ID,
					'post_content' => wp_slash( wp_json_encode( array_diff_key( $data, array_flip( array( self::APP_DELETE_FLAG, self::REQUEST_USER_KEY, self::ADOPTED_KEY, self::EMAIL_PROVEN_KEY ) ) ) ) ),
					'post_status'  => (string) $data[ self::ADOPTED_KEY ],
				)
			);
		} elseif ( $request ) {
			wp_delete_post( (int) $request->ID, true );
		}

		/**
		 * Fires when a member's deletion is cancelled, pending or paused, whoever cancelled it. The member gets one
		 * email saying so (EmailDeletionCancelled).
		 *
		 * @since 1.7.0
		 * @since 1.9.1 Also for a deletion whose link was not opened yet.
		 *
		 * @param int $user_id The member.
		 */
		do_action( 'wcb_account_deletion_cancelled', $user_id );
		return true;
	}

	/**
	 * Where a member cancels their deletion: their own dashboard page, else their wp-admin profile. Never the other
	 * dashboard, which can refuse them, nor the home page, which has no Cancel.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return string
	 */
	public static function cancel_url( int $user_id ): string {
		$user     = get_userdata( $user_id );
		$employer = $user && in_array( 'wcb_employer', (array) $user->roles, true );
		$page_id  = \WCB\Admin\Settings::int( $employer ? 'employer_dashboard_page' : 'candidate_dashboard_page', 0 );
		$url      = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : '';
		return $url ? $url . '#settings' : admin_url( 'profile.php#wcb-account-deletion' );
	}

	/**
	 * The member's own wp-admin profile: the deletion date and a Cancel deletion button while it can be cancelled.
	 *
	 * @since 1.9.1
	 *
	 * @param \WP_User $user The member whose profile this is (their own: show_user_profile).
	 * @return void
	 */
	public static function render_profile_cancel( $user ): void {
		$state = self::deletion_status( (int) $user->ID );
		if ( ! $state['can_cancel'] ) {
			return;
		}
		$payload = self::status_payload( $state );
		// The button sits inside the profile form; its own form is printed after that one (forms can't nest).
		add_action(
			'admin_footer',
			static function (): void {
				?>
				<form id="wcb-cancel-deletion" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wcb_cancel_own_deletion">
					<?php wp_nonce_field( 'wcb_cancel_own_deletion' ); ?>
				</form>
				<?php
			}
		);
		?>
		<h2 id="wcb-account-deletion"><?php esc_html_e( 'Account deletion', 'wp-career-board' ); ?></h2>
		<p><?php echo esc_html( $payload['message'] ); ?></p>
		<p><button type="submit" class="button" form="wcb-cancel-deletion"><?php esc_html_e( 'Cancel deletion', 'wp-career-board' ); ?></button></p>
		<?php
	}

	/**
	 * The profile's Cancel deletion button (a POST, so a link scanner never cancels).
	 *
	 * @since 1.9.1
	 * @return void
	 */
	public static function cancel_from_profile(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to a literal.
			wp_die( esc_html__( 'Choose Cancel deletion on your profile.', 'wp-career-board' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'wcb_cancel_own_deletion' );
		$done = self::cancel_account_deletion( get_current_user_id() );
		if ( is_wp_error( $done ) ) {
			wp_die( esc_html( $done->get_error_message() ), '', array( 'response' => 409 ) );
		}
		wp_safe_redirect( admin_url( 'profile.php#wcb-account-deletion' ) );
		exit;
	}

	/**
	 * The email link starts the wait only when opened signed in as the member who asked. Signed out, or signed in as
	 * someone else, it shows "Sign in to confirm" and stops before core marks the request confirmed, so the same link
	 * still works after sign-in. The password path fires this action while signed in as the member, so it passes.
	 *
	 * @since 1.9.1
	 *
	 * @param int $request_id The user_request post.
	 * @return void
	 */
	public static function confirm_needs_member( $request_id ): void {
		$request = wp_get_user_request( (int) $request_id );
		if ( ! $request || 'request-pending' !== $request->status || 'remove_personal_data' !== $request->action_name || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ! $user_id ) {
			$owner   = get_user_by( 'email', $request->email );
			$user_id = $owner ? (int) $owner->ID : 0;
		}
		if ( ! $user_id || get_current_user_id() === $user_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked the key before this action fired.
		$key  = isset( $_GET['confirm_key'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) ) : '';
		$back = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => (int) $request_id,
				'confirm_key' => $key,
			),
			wp_login_url()
		);
		wp_die(
			'<p>' . esc_html__( 'Sign in to the account that asked to be deleted, and this link opens again. Nothing changes until then.', 'wp-career-board' ) . '</p>'
			. '<p><a class="button button-primary button-large" href="' . esc_url( wp_login_url( $back ) ) . '">' . esc_html__( 'Sign in', 'wp-career-board' ) . '</a></p>',
			esc_html__( 'Sign in to confirm', 'wp-career-board' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * When the member confirms a "Delete my account" request: pause the account and queue the job for the end of the
	 * wait. A request filed any other way, and any administrator, is left to the site owner.
	 *
	 * @since 1.9.1
	 *
	 * @param int $request_id The user_request post.
	 * @return void
	 */
	public static function start_wait( $request_id ): void {
		$request_id = (int) $request_id;
		// At confirmation the request's email must still be the member's own: the link went to that address.
		$user = self::member_to_delete( $request_id, 0, true );
		if ( ! $user || self::delete_after( (int) $user->ID ) ) {
			return;
		}
		$user_id = (int) $user->ID;
		$after   = time() + self::wait( $user_id );
		// Only the emailed link proves the mailbox; a password proves the account. Saved on the request, so the
		// privacy eraser that finishes the deletion later reads the same answer.
		$data                           = (array) wp_get_user_request( $request_id )->request_data;
		$data[ self::EMAIL_PROVEN_KEY ] = doing_action( 'user_request_action_confirmed' ) && ! self::$by_password; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own confirm hook.
		wp_update_post(
			array(
				'ID'           => $request_id,
				'post_content' => wp_slash( wp_json_encode( $data ) ),
			)
		);
		if ( ! self::pause( $user, $request_id, $after ) ) {
			self::log_unfinished( $user_id, 'the delete job could not be queued' );
		}

		/**
		 * Fires when a member's account is paused for deletion (emails the date; Pro forgets the push devices).
		 *
		 * @since 1.7.0
		 *
		 * @param int $user_id The member.
		 * @param int $after   UTC time the deleting starts.
		 */
		do_action( 'wcb_account_deletion_requested', $user_id, $after );
	}

	/**
	 * Seconds between the member confirming and the start of the deleting.
	 *
	 * @param int $user_id The member, or 0 for the wording.
	 * @return int
	 */
	private static function wait( int $user_id ): int {
		/**
		 * Seconds between the member confirming "Delete my account" and the start of the deleting. The account is
		 * paused and Cancel deletion restores it during this time.
		 *
		 * @since 1.9.1
		 *
		 * @param int $wait    Seconds. Default one week.
		 * @param int $user_id The member, 0 when the wording asks.
		 */
		return max( 0, (int) apply_filters( 'wcb_account_delete_wait', WEEK_IN_SECONDS, $user_id ) );
	}

	/**
	 * Days of the wait, for the wording and the app.
	 *
	 * @since 1.9.1
	 * @return int
	 */
	public static function wait_days(): int {
		return max( 1, (int) round( self::wait( 0 ) / DAY_IN_SECONDS ) );
	}

	/**
	 * UTC time a member's paused account starts being deleted; 0 when it is not paused.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return int
	 */
	public static function delete_after( int $user_id ): int {
		return $user_id > 0 ? (int) get_user_option( self::PAUSE_OPTION, $user_id ) : 0;
	}

	/**
	 * Whether a member's account is paused for deletion: it changes nothing, and others don't see it.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	public static function is_paused( int $user_id ): bool {
		return self::delete_after( $user_id ) > 0;
	}

	/**
	 * The refusal a paused member gets for any change.
	 *
	 * @since 1.9.1
	 * @return \WP_Error
	 */
	public static function paused_error(): \WP_Error {
		return new \WP_Error(
			'wcb_account_paused',
			__( 'Your account is waiting to be deleted, so it can\'t apply, post or change anything. Cancel the deletion in Settings to use it again.', 'wp-career-board' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Members waiting to be deleted on this site, the soonest first (Settings > Privacy, abilities).
	 *
	 * @since 1.9.0
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Members a page.
	 * @return array{total: int, members: array<int, \WP_User>}
	 */
	public static function pending( int $page, int $per_page ): array {
		global $wpdb;
		$query = new \WP_User_Query(
			array(
				'blog_id'     => 0,
				'meta_key'    => $wpdb->get_blog_prefix() . self::PAUSE_OPTION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin-only view, bounded by the number of leaving members.
				'orderby'     => array(
					'meta_value_num' => 'ASC',
					'ID'             => 'ASC',
				),
				'number'      => $per_page,
				'paged'       => $page,
				'count_total' => true,
			)
		);
		return array(
			'total'   => (int) $query->get_total(),
			'members' => $query->get_results(),
		);
	}

	/**
	 * Pause a member for a confirmed request: the date, the first page of their posts off the site, the job's state,
	 * and the job, which hides any further pages and then waits for the date.
	 *
	 * @param \WP_User $user       The member.
	 * @param int      $request_id Their confirmed request.
	 * @param int      $after      UTC time the deleting starts.
	 * @return bool Whether the job is queued.
	 */
	private static function pause( \WP_User $user, int $request_id, int $after ): bool {
		$user_id = (int) $user->ID;
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		$more = HiddenContent::hide_member( $user_id, self::HIDDEN_BY, self::batch() );
		update_option(
			self::STATE_PREFIX . $user_id,
			array(
				'request' => $request_id,
				'delete'  => true,
				'index'   => 0,
				'tries'   => 0,
				'files'   => self::linked_upload_ids( $user_id ),
			),
			false
		);
		return self::schedule( $more ? time() + self::gap() : max( time(), $after ), array( $user_id, get_current_blog_id() ) );
	}

	/**
	 * Clear a member's pause and put back what it hid: the first page now, the rest by the job.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function unpause( int $user_id ): void {
		delete_user_option( $user_id, self::PAUSE_OPTION );
		if ( HiddenContent::restore_member( $user_id, self::HIDDEN_BY, self::batch() ) ) {
			update_option( self::STATE_PREFIX . $user_id, array( 'restore' => true ), false );
			self::schedule( time() + self::gap(), array( $user_id, get_current_blog_id() ) );
		}
	}

	/**
	 * Rows one page of the delete job clears.
	 *
	 * @return int
	 */
	private static function batch(): int {
		/**
		 * Rows one page of the delete job clears.
		 *
		 * @since 1.9.1
		 *
		 * @param int $batch Rows. Default 100.
		 */
		return max( 1, (int) apply_filters( 'wcb_account_delete_batch', 100 ) );
	}

	/**
	 * Seconds between two pages of the delete job.
	 *
	 * @return int
	 */
	private static function gap(): int {
		/**
		 * Seconds between two pages of the delete job, so it shares the queue with the rest of the site.
		 *
		 * @since 1.9.1
		 *
		 * @param int $gap Seconds. Default 5.
		 */
		return max( 0, (int) apply_filters( 'wcb_account_delete_gap', 5 ) );
	}

	/**
	 * Second layer behind Access::can(): refuse every Career Board REST write from a paused member, whatever permission
	 * callback the route uses. A route a paused member must still reach (their deletion and its Cancel) says so with
	 * `allow_paused` in its endpoint args.
	 *
	 * @since 1.9.1
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Matched endpoint.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function refuse_paused_writes( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! empty( $handler['allow_paused'] ) || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $response;
		}
		// WordPress matches routes case-insensitively, so this does too.
		if ( ! str_starts_with( strtolower( '/' . ltrim( $request->get_route(), '/' ) ), '/wcb/' ) ) {
			return $response;
		}
		return self::is_paused( get_current_user_id() ) ? self::paused_error() : $response;
	}

	/**
	 * The core confirmation email of a "Delete my account" request says what confirming does.
	 *
	 * @since 1.9.1
	 *
	 * @param string $content    Email text with core's placeholders.
	 * @param array  $email_data Core's email data; `request` is the WP_User_Request.
	 * @return string
	 */
	public static function request_email_note( $content, $email_data ): string {
		$request = $email_data['request'] ?? null;
		if ( ! $request instanceof \WP_User_Request || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return (string) $content;
		}
		return str_replace( '###CONFIRM_URL###', "###CONFIRM_URL###\n\n" . self::wait_notice( 0 ), (string) $content );
	}

	/**
	 * The page the confirmation link opens says when the account will be deleted, and how to cancel.
	 *
	 * @since 1.9.1
	 *
	 * @param string $message    Core's message (HTML).
	 * @param int    $request_id The request.
	 * @return string
	 */
	public static function confirmed_message( $message, $request_id ): string {
		$user  = self::member_to_delete( (int) $request_id );
		$after = $user ? self::delete_after( (int) $user->ID ) : 0;
		return $after ? '<p class="message">' . esc_html( self::wait_notice( $after ) ) . '</p>' : (string) $message;
	}

	/**
	 * The words for the wait, shared by the email, the confirmation page, the dashboard and the app.
	 *
	 * @since 1.9.1
	 *
	 * @param int $after UTC time the deleting starts; 0 before the member confirmed.
	 * @return string
	 */
	public static function wait_notice( int $after ): string {
		// Resumes and job alerts exist only with Pro, and only while they are switched on.
		$items = array(
			apply_filters( 'wcb_pro_resumes_enabled', false ) ? __( 'your profile, resumes and files', 'wp-career-board' ) : __( 'your profile and files', 'wp-career-board' ),
			__( 'your applications and saved jobs', 'wp-career-board' ),
			__( 'the jobs and company pages you posted', 'wp-career-board' ),
		);
		if ( apply_filters( 'wcb_pro_alerts_enabled', false ) ) {
			array_splice( $items, 2, 0, array( __( 'your job alerts', 'wp-career-board' ) ) );
		}
		/* translators: %l: list of what is deleted, for example "your profile and files, your applications and saved jobs, and the jobs and company pages you posted". */
		$what = wp_sprintf( __( 'Everything you posted is deleted with it: %l. A job that already has applications from other people is closed instead, so those applicants keep their records. Payment and credit records are kept for accounting, without your name. Posts, pages or products you wrote for the site itself are kept and pass to the site administrator.', 'wp-career-board' ), $items );
		if ( $after ) {
			return sprintf(
				/* translators: 1: date, 2: what is deleted. */
				__( 'Your account will be deleted on %1$s. %2$s Until then it is paused: you can\'t apply or post, and others can\'t see your profile or jobs, and employers can\'t see your applications. Changed your mind? Choose Cancel deletion in Settings before that date.', 'wp-career-board' ),
				\WCB\Core\Time::date_label( $after, '', null, 0 ),
				$what
			);
		}
		$days = self::wait_days();
		return sprintf(
			/* translators: 1: number of days, 2: what is deleted. */
			_n( 'After you confirm, your account is paused and deleted %1$d day later. %2$s You can cancel any time before then in Settings.', 'After you confirm, your account is paused and deleted %1$d days later. %2$s You can cancel any time before then in Settings.', $days, 'wp-career-board' ),
			$days,
			$what
		);
	}

	/**
	 * The member's open erasure request (pending or confirmed): first one that names them by user id (found even after
	 * an email change), then one for their current email that names nobody (filed by the site owner). A request naming
	 * another member is never returned, so it is never rewritten for this one.
	 *
	 * @param \WP_User $user         The member.
	 * @param bool     $flagged_only Only one the member filed with "Delete my account".
	 * @return int Request id, or 0.
	 */
	private static function open_request_id( \WP_User $user, bool $flagged_only = false ): int {
		global $wpdb;
		$uid = (int) $user->ID;
		// Request data is JSON in post_content; open user_request posts are few, so the LIKE is a short scan. The match
		// is anchored on the character after the id (user 12 never matches 123), and the exact id is checked below.
		$key = $wpdb->esc_like( '"' . self::REQUEST_USER_KEY . '":' . $uid );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$own   = $uid ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'user_request' AND post_name = 'remove_personal_data' AND post_status IN ('request-pending','request-confirmed') AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID DESC", '%' . $key . ',%', '%' . $key . '}%' ) ) : array();
		$email = '' !== (string) $user->user_email ? get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		) : array();
		foreach ( array_merge( (array) $own, (array) $email ) as $id ) {
			$request = wp_get_user_request( (int) $id );
			if ( ! $request || ( $flagged_only && empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) ) {
				continue;
			}
			$named = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
			if ( $named === $uid || ( ! $named && strtolower( (string) $request->email ) === strtolower( (string) $user->user_email ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * When a member's email changes, drop their unconfirmed "Delete my account" requests: the link went to the old
	 * address. A confirmed one stays (the wait has started; it is matched by user id).
	 *
	 * @since 1.9.1
	 *
	 * @param int      $user_id  The member.
	 * @param \WP_User $old_data The user before the change.
	 * @return void
	 */
	public static function drop_pending_on_email_change( $user_id, $old_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_data instanceof \WP_User || strtolower( (string) $old_data->user_email ) === strtolower( (string) $user->user_email ) ) {
			return;
		}
		$old             = clone $user;
		$old->user_email = $old_data->user_email;
		for ( $i = 0; $i < 10; $i++ ) {
			$request_id = self::open_request_id( $old, true );
			if ( ! $request_id || 'request-pending' !== get_post_status( $request_id ) ) {
				return;
			}
			wp_delete_post( $request_id, true );
		}
	}

	/**
	 * The member a confirmed "Delete my account" request is about, or null when it must not finish on its own (not
	 * confirmed, filed by the site owner, no such member, or an administrator).
	 *
	 * @param int  $request_id  The user_request post.
	 * @param int  $expect_user When set, null unless the request is this member's.
	 * @param bool $same_email  At confirmation: null unless the request's email is still the member's own.
	 * @return \WP_User|null
	 */
	private static function member_to_delete( int $request_id, int $expect_user = 0, bool $same_email = false, bool $or_completed = false ): ?\WP_User {
		$request  = wp_get_user_request( $request_id );
		$statuses = $or_completed ? array( 'request-confirmed', 'request-completed' ) : array( 'request-confirmed' );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || ! in_array( $request->status, $statuses, true ) || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return null;
		}
		$stored = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		$user   = $stored ? get_userdata( $stored ) : false;
		if ( ! $user || ( $expect_user && (int) $user->ID !== $expect_user ) ) {
			return null;
		}
		if ( $same_email && strtolower( (string) $user->user_email ) !== strtolower( (string) $request->email ) ) {
			return null;
		}
		return user_can( $user, 'manage_options' ) ? null : $user;
	}

	/**
	 * Whether the member's own confirmed request asks for everything to be deleted rather than anonymised (the GDPR
	 * eraser asks, so an owner finishing a stuck deletion in Tools > Erase Personal Data deletes too).
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	public static function deletes_content( int $user_id ): bool {
		$after = self::delete_after( $user_id );
		if ( ! $after || time() < $after ) {
			return false; // During the wait the member can still cancel: an erase now anonymises, never deletes.
		}
		$stored = (int) ( self::state( $user_id )['request'] ?? 0 );
		if ( $stored && self::member_to_delete( $stored, $user_id, false, true ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		return $user && self::member_to_delete( self::open_request_id( $user, true ), $user_id, false, true );
	}

	/**
	 * The address a member proved is theirs when they confirmed the deletion through the emailed link, or ''.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id    The member.
	 * @param int $request_id Their deletion request; 0 finds it (erase state, then their open request).
	 * @return string
	 */
	public static function proven_email( int $user_id, int $request_id = 0 ): string {
		$user       = get_userdata( $user_id );
		$request_id = $request_id ? $request_id : (int) ( self::state( $user_id )['request'] ?? 0 );
		$request_id = $request_id || ! $user ? $request_id : self::open_request_id( $user, true );
		$request    = $request_id ? wp_get_user_request( $request_id ) : false;
		// The address the link went to, and only while it is still the member's own.
		if ( ! $request || ! $user || empty( $request->request_data[ self::EMAIL_PROVEN_KEY ] ) || (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 ) !== $user_id || 0 !== strcasecmp( (string) $request->email, (string) $user->user_email ) ) {
			return '';
		}
		return (string) $request->email;
	}

	/**
	 * Say in the log that a member's deletion stopped, and where the owner finishes it.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return void
	 */
	private static function log_unfinished( int $user_id, string $why ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( "[WP Career Board] Deleting the data of user {$user_id} stopped: {$why}. Finish it in Tools > Erase Personal Data, then delete the user in Users." );
	}

	/**
	 * A member's erase state on this site.
	 *
	 * @param int $user_id The member.
	 * @return array<string, mixed>
	 */
	private static function state( int $user_id ): array {
		$state = get_option( self::STATE_PREFIX . $user_id );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether Career Board holds anything for this user id on this site, so a member with nothing to clear queues no job.
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	private static function has_data( int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed lookup, LIMIT 1.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN ('wcb_job','wcb_company','wcb_application','wcb_resume') LIMIT 1", $user_id ) )
			|| self::private_file_ids( $user_id )
			|| GdprModule::has_data(
				array(
					'user_id' => $user_id,
					'email'   => '',
				)
			);

		/**
		 * Whether an add-on holds data for this member, so the clean-up job is queued for it. Pro answers for its
		 * tables. Match by the member's ID only.
		 *
		 * @since 1.9.1
		 *
		 * @param bool   $found   What Career Board found.
		 * @param int    $user_id The member.
		 */
		return (bool) apply_filters( 'wcb_member_has_data', $found, $user_id );
	}


	/**
	 * Whoever removes an account (wp-admin, WP-CLI, another plugin, this flow): queue the job that clears what Career
	 * Board stored for that user id. Nothing is queued for a member with nothing here; a member whose own deletion is
	 * waiting keeps that one job, brought forward to now, with its counters reset.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The departing user.
	 * @return void
	 */
	public static function queue_user_erase( $user_id ): void {
		$user_id = (int) $user_id;
		self::queue( $user_id, is_multisite() && ! self::closes_account( $user_id ) );
	}

	/**
	 * A member removed from one site of a network: clear that site's data. Their account and its user meta stay,
	 * unless the account is being deleted or this was its last site.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @param int $blog_id The site they leave.
	 * @return void
	 */
	public static function on_removed_from_site( $user_id, $blog_id ): void {
		$user_id = (int) $user_id;
		$switch  = (int) $blog_id > 0 && (int) $blog_id !== get_current_blog_id();
		if ( $switch ) {
			switch_to_blog( (int) $blog_id );
		}
		try {
			self::queue( $user_id, ! self::closes_account( $user_id ) );
			if ( self::$network_delete === $user_id ) {
				self::keep_from_network_sweep( $user_id );
			}
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * A network delete removes every post the user wrote on each site, whatever its type. A single-site delete keeps
	 * applications (the employer's record) and listings (closed or drafted), so do the same here: close the listings,
	 * then take what stays off the user before core's sweep. The queued job anonymises the applications as usual.
	 *
	 * @param int $user_id The member, on the current site.
	 * @return void
	 */
	private static function keep_from_network_sweep( int $user_id ): void {
		global $wpdb;
		\WCB\Modules\Employers\EmployersModule::retire_owned_listings( $user_id, null );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- post_author is indexed; caches cleaned below.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN ( 'wcb_application', 'wcb_job', 'wcb_company' )", $user_id ) );
		if ( $ids ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = 0 WHERE post_author = %d AND post_type IN ( 'wcb_application', 'wcb_job', 'wcb_company' )", $user_id ) );
		}
		// phpcs:enable
		array_map( 'clean_post_cache', array_map( 'intval', $ids ) );
	}

	/**
	 * A network delete: core then removes the member from each site, and each of those removals closes the account.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	public static function on_network_delete( $user_id ): void {
		self::$network_delete = (int) $user_id;
	}

	/**
	 * Whether this removal ends the account (not just its place on one site of a network).
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	private static function closes_account( int $user_id ): bool {
		return ! is_multisite() || self::$network_delete === $user_id || ! get_userdata( $user_id ) || count( get_blogs_of_user( $user_id ) ) <= 1;
	}

	/**
	 * Queue the clean-up job on this site. Runs before core reassigns or deletes the member's posts, so the ids of
	 * their private files (CVs) are kept now and deleted later whoever owns them by then.
	 *
	 * @param int  $user_id   The member.
	 * @param bool $site_only Only this site's data: the account lives on elsewhere in the network.
	 * @return void
	 */
	private static function queue( int $user_id, bool $site_only ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$state = self::state( $user_id );
		// The member's own uploads are noted now, before core's reassign makes them someone else's: whoever deletes the
		// account and whatever the keep/anonymise setting, they go unless kept content still uses them.
		$files = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $state['files'] ?? array() ) ), self::private_file_ids( $user_id ), self::linked_upload_ids( $user_id ) ) ) );
		// Their resumes too: a reassign would otherwise leave them public under the administrator's name.
		$resumes = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $state['resumes'] ?? array() ) ), self::resume_ids( $user_id ) ) ) );
		if ( empty( $state['request'] ) && ! isset( $state['index'] ) && ! $files && ! $resumes && ! self::has_data( $user_id ) ) {
			return;
		}
		$state = array_merge(
			array(
				'request' => 0,
				'delete'  => false,
			),
			$state,
			array(
				'index'     => 0,
				'tries'     => 0,
				'restore'   => false,
				'site_only' => $site_only && empty( $state['request'] ),
				'files'     => $files,
				'resumes'   => $resumes,
			)
		);
		update_option( self::STATE_PREFIX . $user_id, $state, false );
		$args = array( $user_id, get_current_blog_id() );
		self::unschedule( $args );
		self::schedule( time(), $args );
	}

	/**
	 * The member's own uploads linked to their Career Board posts (a company logo, a resume photo) or flagged at upload,
	 * noted when the account is paused or removed, while those posts are still theirs. The last step deletes the ones nothing kept still links to, so
	 * wp_delete_user()'s reassign never hands them to the administrator.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	private static function linked_upload_ids( int $user_id ): array {
		global $wpdb;
		$keys = \WCB\Modules\Gdpr\GdprModule::upload_link_keys();
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- post_author and post_parent are indexed; one member's posts.
		// Only the member's own uploads: a picture they picked from the library stays with its owner.
		$linked = $wpdb->get_col( $wpdb->prepare( "SELECT a.ID FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id INNER JOIN {$wpdb->posts} a ON a.ID = CAST( m.meta_value AS UNSIGNED ) AND a.post_type = 'attachment' AND a.post_author = p.post_author WHERE p.post_author = %d AND p.post_type IN ( 'wcb_job', 'wcb_company', 'wcb_resume', 'wcb_application' ) AND m.meta_key IN ( {$in} )", $user_id, ...$keys ) );
		$child  = $wpdb->get_col( $wpdb->prepare( "SELECT a.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent WHERE a.post_type = 'attachment' AND a.post_author = %d AND p.post_author = %d AND p.post_type IN ( 'wcb_job', 'wcb_company', 'wcb_resume', 'wcb_application' )", $user_id, $user_id ) );
		// Pictures uploaded through Career Board that nothing links any more (replaced, or never saved).
		$own = $wpdb->get_col( $wpdb->prepare( "SELECT a.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->postmeta} m ON m.post_id = a.ID AND m.meta_key = %s WHERE a.post_type = 'attachment' AND a.post_author = %d", \WCB\Core\ImageUpload::META, $user_id ) );
		// phpcs:enable
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $linked, $child, $own ) ) ) ) );
	}

	/**
	 * The member's resumes (Pro's eraser deletes them), noted while they are still theirs.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	private static function resume_ids( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- type_status_date index; a member has a handful of resumes.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wcb_resume' AND post_author = %d", $user_id ) ) );
	}

	/**
	 * The member's private files (CVs, generated PDFs): flagged attachments they own.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	private static function private_file_ids( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- post_author is indexed; a member has a handful of files.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_author = %d AND p.post_type = 'attachment'", \WCB\Core\PrivateFiles::META, $user_id ) ) );
	}


	/**
	 * One page of a member's erase; queues the next page when it ends, so a member never has more than one job waiting.
	 * Before the page it queues a retry of itself (5, 10, then 20 minutes out) that a finished page cancels: a page
	 * that fails or is killed runs again from the stored place, and after three tries the job stops and logs.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id The member (the account may already be gone).
	 * @param int $blog_id Site the data is on.
	 * @return void
	 */
	public static function run_erase_job( $user_id, $blog_id = 0 ): void {
		$user_id  = (int) $user_id;
		$blog_id  = (int) $blog_id;
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			self::run_erase_step( $user_id );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The body of run_erase_job(), on the right site.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function run_erase_step( int $user_id ): void {
		$key   = self::STATE_PREFIX . $user_id;
		$args  = array( $user_id, get_current_blog_id() );
		$state = self::state( $user_id );
		if ( ! empty( $state['restore'] ) ) {
			// A cancelled deletion puts the member's posts back a page per run. The next run is queued first, so a
			// killed run is picked up again.
			self::schedule( time() + self::gap(), $args );
			if ( ! HiddenContent::restore_member( $user_id, self::HIDDEN_BY, self::batch() ) ) {
				delete_option( $key );
				self::unschedule( $args );
			}
			return;
		}
		if ( ! isset( $state['index'] ) ) {
			return; // Finished or cancelled.
		}
		$request_id = (int) $state['request'];

		if ( $request_id && get_userdata( $user_id ) ) {
			$after = self::delete_after( $user_id );
			if ( ! $after ) {
				delete_option( $key ); // Cancelled.
				return;
			}
			// The owner may have marked it completed by hand during the wait: that still ends in the deletion.
			if ( ! self::member_to_delete( $request_id, $user_id, false, true ) ) {
				// Withdrawn, or no longer this member's own request: nothing is deleted, and the
				// account must not stay paused with no job to end it.
				delete_option( $key );
				self::unpause( $user_id );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "[WP Career Board] The account deletion of user {$user_id} was dropped: request {$request_id} is no longer their confirmed Delete my account request. The account is unpaused and nothing was deleted." );
				return;
			}
			if ( time() < $after ) {
				// During the wait: take the rest of the member's posts off the site a page per run, then wait for the date.
				self::unschedule( $args );
				self::schedule( time() + self::gap(), $args );
				if ( ! HiddenContent::hide_member( $user_id, self::HIDDEN_BY, self::batch() ) ) {
					self::unschedule( $args );
					self::schedule( $after, $args );
				}
				return;
			}
		}

		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			self::log_unfinished( $user_id, sprintf( 'step %d failed %d times', (int) $state['index'], (int) $state['tries'] ) );
			return;
		}
		++$state['tries'];
		update_option( $key, $state, false );
		// The retry replaces any pending copy: a run that was not claimed from the queue (WP-Cron, by hand) leaves one.
		self::unschedule( $args );
		self::schedule( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), $args );

		$batch = self::batch();
		if ( empty( $state['finishing'] ) ) {
			// A member's own deletion is site only while the account stays on another site of the network.
			$site_only = $request_id ? ! self::closes_account( $user_id ) : ! empty( $state['site_only'] );
			$step      = GdprModule::erase_step(
				array(
					'user_id'   => $user_id,
					'email'     => self::proven_email( $user_id, (int) $request_id ), // One answer, saved on the request.
					'closing'   => ! $site_only,
					'site_only' => $site_only,
					'delete'    => (bool) $state['delete'],
					'limit'     => $batch,
					'files'     => array_map( 'intval', (array) ( $state['files'] ?? array() ) ),
					'resumes'   => array_map( 'intval', (array) ( $state['resumes'] ?? array() ) ),
				),
				(int) $state['index']
			);
			if ( ! $step['done'] ) {
				self::unschedule( $args ); // This page finished: drop its retry.
				$state['index'] = $step['index'];
				$state['tries'] = 0;
				update_option( $key, $state, false );
				self::schedule( time() + self::gap(), $args );
				return;
			}
			$state['finishing'] = true;
			$state['site_only'] = $site_only;
		}

		$finished = $request_id ? self::finish_self_delete( $request_id, $user_id, $batch ) : 'done';
		self::unschedule( $args ); // Drops the retry, and the copy the account removal queued on this state.
		if ( 'done' === $finished ) {
			delete_option( $key );
			if ( $request_id ) {
				// What the last steps wrote (the goodbye email's log row). The account has left this site by now, so
				// the site-only answer comes from before.
				self::queue( $user_id, ! empty( $state['site_only'] ) );
			}
			return;
		}
		$state['tries'] = 0;
		update_option( $key, $state, false );
		if ( 'more' === $finished ) {
			self::schedule( time() + self::gap(), $args );
		}
		// 'failed': logged; the account stays paused, with its state, for the owner to finish.
	}

	/**
	 * The last steps of a member's own deletion: their posts are gone, so close what stays (a page per run), then
	 * delete the account on this site (never an administrator) and complete the request. The pause holds until the
	 * account is gone.
	 *
	 * @param int $request_id The user_request post.
	 * @param int $user_id    The member.
	 * @param int $batch      Posts of each kind a run closes.
	 * @return string 'done', 'more' (run again) or 'failed' (logged).
	 */
	private static function finish_self_delete( int $request_id, int $user_id, int $batch ): string {
		if ( get_userdata( $user_id ) ) {
			if ( user_can( $user_id, 'manage_options' ) ) {
				self::log_unfinished( $user_id, 'an administrator is never deleted this way' );
				return 'failed';
			}
			// The member's own WordPress posts, pages and products go to the first administrator, never deleted
			// (owner decision, 2026-12-28).
			$heir = self::first_admin_id( $user_id );
			if ( ! $heir ) {
				self::log_unfinished( $user_id, 'the site has no administrator to receive the member\'s posts' );
				return 'failed';
			}
			// What stays (a job with other people's applications) is put back and closed here, a page in the same
			// run: with a reassign, the usual account-removal rule leaves listings alone. Closing tells its applicants.
			$more = HiddenContent::restore_member( $user_id, self::HIDDEN_BY, $batch );
			$more = \WCB\Modules\Employers\EmployersModule::retire_owned_listings( $user_id, null, $batch ) || $more;
			if ( $more ) {
				return 'more';
			}
			/**
			 * Fires just before a member's own deletion removes the account (emails the member).
			 *
			 * @since 1.7.0
			 *
			 * @param int $user_id The member.
			 */
			do_action( 'wcb_account_deletion_executing', $user_id );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			// Single site: the account goes. Multisite: the member leaves this site only.
			if ( ! wp_delete_user( $user_id, $heir ) ) {
				self::log_unfinished( $user_id, 'WordPress did not delete the account' );
				return 'failed';
			}
			delete_user_option( $user_id, self::PAUSE_OPTION ); // Multisite: the account lives on elsewhere.
		}
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
			_wp_privacy_completed_request( $request_id );
		}
		return 'done';
	}

	/**
	 * The lowest-id administrator of this site, who receives a deleted member's posts.
	 *
	 * @param int $user_id The member being deleted (never their own heir).
	 * @return int 0 when the site has none.
	 */
	private static function first_admin_id( int $user_id ): int {
		$ids = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
				'exclude' => array( $user_id ),
				'fields'  => 'ID',
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Queue the job once: Action Scheduler when the site has it, WP-Cron otherwise.
	 *
	 * @param int        $timestamp When.
	 * @param array<int> $args      User id, blog id.
	 * @return bool Whether a copy is waiting.
	 */
	private static function schedule( int $timestamp, array $args ): bool {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			// Action Scheduler's unique insert also refuses while a copy RUNS, so a job queuing its next page from
			// inside its own run would get nothing; only a pending copy means the next run is already coming.
			if ( as_schedule_single_action( $timestamp, self::ERASE_HOOK, $args, self::GROUP, true ) ) {
				return true;
			}
			return self::as_pending( $args ) || (bool) as_schedule_single_action( $timestamp, self::ERASE_HOOK, $args, self::GROUP );
		}
		return false !== wp_next_scheduled( self::ERASE_HOOK, $args ) || true === wp_schedule_single_event( $timestamp, self::ERASE_HOOK, $args, true );
	}

	/**
	 * Whether Action Scheduler holds a pending copy of the job.
	 *
	 * @param array<int> $args User id, blog id.
	 * @return bool
	 */
	private static function as_pending( array $args ): bool {
		return function_exists( 'as_get_scheduled_actions' ) && (bool) as_get_scheduled_actions(
			array(
				'hook'     => self::ERASE_HOOK,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
	}

	/**
	 * Drop the pending copies of the job, in both schedulers.
	 *
	 * @param array<int> $args User id, blog id.
	 * @return void
	 */
	private static function unschedule( array $args ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ERASE_HOOK, $args, self::GROUP );
		}
		wp_clear_scheduled_hook( self::ERASE_HOOK, $args );
	}

	/**
	 * 1.9.1 upgrade: deletions scheduled the old way (no email confirmation, credentials revoked, a daily job) become
	 * paused requests on the new path, keeping their date. The member confirmed with their password, so the request
	 * is filed as confirmed. A ban the old flow set for its own lock (before 1.8.0) is lifted: the pause replaces it.
	 *
	 * @since 1.9.1
	 * @return void
	 */
	public static function migrate_legacy(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CRON_HOOK, array( 'next-batch' ) );
		// ponytail: in the request; scheduled deletions are a handful per site.
		$ids = get_users(
			array(
				'blog_id'  => 0,
				'meta_key' => self::META_SCHEDULED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'   => 'ID',
				'number'   => -1,
			)
		);
		foreach ( $ids as $user_id ) {
			$user_id = (int) $user_id;
			$when    = (int) get_user_meta( $user_id, self::META_SCHEDULED, true );
			$locked  = metadata_exists( 'user', $user_id, self::META_LOCKED );
			$user    = get_userdata( $user_id );
			if ( $user && $when > 0 && ! user_can( $user, 'manage_options' ) ) {
				$request_id = self::open_request_id( $user );
				if ( $request_id ) {
					// The member's own open request (or one the owner filed for them) carries the deletion on.
					$request    = wp_get_user_request( $request_id );
					$data       = array_merge(
						$request ? (array) $request->request_data : array(),
						array(
							self::APP_DELETE_FLAG  => true,
							self::REQUEST_USER_KEY => $user_id,
						)
					);
					$saved      = wp_update_post(
						array(
							'ID'           => $request_id,
							'post_status'  => 'request-confirmed',
							'post_content' => wp_slash( wp_json_encode( $data ) ),
						),
						true
					);
					$request_id = is_wp_error( $saved ) ? $saved : $request_id;
				} else {
					$request_id = wp_create_user_request(
						(string) $user->user_email,
						'remove_personal_data',
						array(
							self::APP_DELETE_FLAG  => true,
							self::REQUEST_USER_KEY => $user_id,
						),
						'confirmed'
					);
				}
				if ( is_wp_error( $request_id ) ) {
					// The old flags stay, so the account stays locked rather than quietly kept.
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( "[WP Career Board] The scheduled deletion of user {$user_id} could not move to the new flow: " . $request_id->get_error_message() . ' Delete the user in Users, or remove their _wcb_deletion_scheduled_at user meta to keep them.' );
					continue;
				}
				self::pause( $user, (int) $request_id, $when );
			}
			// Only now, with the pause and the job stored (or nothing to move), do the old flags go.
			delete_user_meta( $user_id, self::META_SCHEDULED );
			delete_user_meta( $user_id, self::META_LOCKED );
			if ( ! $locked ) {
				delete_user_meta( $user_id, '_wcb_employer_banned' );
			}
		}
	}
}
