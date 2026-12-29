<?php
/**
 * Personal data: one registry for export, erase and account deletion.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Gdpr;

use WCB\Modules\Applications\ApplicationStatus;
use WCB\Core\PrivateFiles;
use WCB\Modules\Moderation\ModerationModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every piece of Career Board personal data has one owner here.
 *
 * Modules declare what they store through the `wcb_personal_data_providers`
 * filter; each provider exports and erases its own data for a person, found
 * by user ID and, for guest applicants, by email. The WordPress privacy tools
 * (Tools > Export / Erase Personal Data), a member deleting their account and
 * an admin deleting a user all run the same providers, so they can no longer
 * drift apart. Erasing runs in pages: each call clears at most `limit` rows
 * and says `done` only when none are left.
 *
 * Applications are anonymised, not deleted (owner decision D3): the job,
 * status and dates stay so the employer's history and counts stay right;
 * name, email, cover letter, answers and files go. A member who deletes their
 * own account has everything deleted instead (Account Deletion Standard).
 *
 * @since 1.0.0
 * @since 1.8.0 Provider registry; guests by email; applications anonymised.
 */
class GdprModule {

	/**
	 * Daily cron that deletes old email log rows (and Pro bell rows).
	 *
	 * @since 1.8.0
	 */
	public const PRUNE_HOOK = 'wcb_prune_logs';

	/**
	 * Application meta that survives anonymisation (not personal).
	 *
	 * @since 1.8.0
	 */
	private const KEEP_APPLICATION_META = array( '_wcb_job_id', '_wcb_status', '_wcb_status_log', '_wcb_stage_id', '_wcb_job_title_snapshot', '_wcb_company_name_snapshot', '_wp_trash_meta_status', '_wp_trash_meta_time' );

	/**
	 * User meta kept on erase: safety records, not profile data.
	 *
	 * @since 1.8.0
	 */
	private const KEEP_USER_META = array( '_wcb_employer_banned' );

	/**
	 * Account state, not personal data: a Tools > Erase request for an account that
	 * stays open must not unlink the company, mark an unverified email verified, or
	 * drop moderation reports (`_wcb_member_flag_*` holds other members' reports).
	 */
	private const KEEP_ACTIVE_META = array( '_wcb_company_id', '_wcb_email_unverified' );

	/**
	 * Boot the module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_filter( 'wcb_personal_data_providers', array( $this, 'free_providers' ), 5 );

		add_action( self::PRUNE_HOOK, array( self::class, 'prune_logs' ) );
		if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Register the one Career Board exporter.
	 *
	 * @since 1.0.0
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['wp-career-board'] = array(
			'exporter_friendly_name' => __( 'WP Career Board', 'wp-career-board' ),
			'callback'               => array( $this, 'export_user_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the one Career Board eraser.
	 *
	 * @since 1.0.0
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['wp-career-board'] = array(
			'eraser_friendly_name' => __( 'WP Career Board', 'wp-career-board' ),
			'callback'             => array( $this, 'erase_user_data' ),
		);
		return $erasers;
	}

	/**
	 * Every registered provider, in a stable order.
	 *
	 * @since 1.8.0
	 * @return array<string, array{label:string, export:callable, erase:callable}>
	 */
	public static function providers(): array {
		/**
		 * Filter the personal-data providers.
		 *
		 * Each entry: `label`, `export( array $subject ): array` (privacy
		 * exporter items) and `erase( array $subject ): array{removed:int,
		 * retained:int, messages:string[], done?:bool}`. `$subject` is
		 * `array{user_id:int, email:string, closing?:bool, delete?:bool, limit?:int, files?:int[], resumes?:int[]}`;
		 * user_id is 0 for a guest, `closing` is true only when the account itself
		 * is being deleted, `delete` is true when the member deleted it themselves
		 * (delete what they posted, never anonymise). Erase at most `limit` rows a
		 * call (0: no limit) and return `done` false while more are left. `files` and `resumes` are the member's own
		 * uploads and resumes, noted before a reassign could make them someone else's.
		 *
		 * @since 1.8.0
		 * @since 1.9.1 `delete`, `limit` and `done`.
		 *
		 * @param array $providers Providers keyed by ID.
		 */
		$providers = (array) apply_filters( 'wcb_personal_data_providers', array() );
		ksort( $providers );
		return $providers;
	}

	/**
	 * Privacy exporter: page N exports provider N.
	 *
	 * One person's data per provider is small (a candidate has tens of
	 * applications, not thousands), so each provider exports in one call.
	 *
	 * @since 1.0.0
	 * @param string $email_address Requester's email.
	 * @param int    $page          1-based page.
	 * @return array{data:array, done:bool}
	 */
	public function export_user_data( string $email_address, int $page = 1 ): array {
		$providers = array_values( self::providers() );
		$provider  = $providers[ max( 1, $page ) - 1 ] ?? null;
		$data      = $provider ? (array) call_user_func( $provider['export'], self::subject( $email_address ) ) : array();
		$done      = $page >= count( $providers );
		if ( $done ) {
			self::log_action( self::subject( $email_address )['user_id'], 'export' );
		}
		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Privacy eraser: one page of one provider per call, staying on a
	 * provider until it is done. Where it is between calls is kept in an
	 * option per request email; page 1 starts over.
	 *
	 * @since 1.0.0
	 * @since 1.9.1 In pages of 500 rows.
	 * @param string $email_address Requester's email.
	 * @param int    $page          1-based page.
	 * @return array{items_removed:bool, items_retained:bool, messages:array, done:bool}
	 */
	public function erase_user_data( string $email_address, int $page = 1 ): array {
		$key     = 'wcb_gdpr_erase_' . md5( strtolower( $email_address ) );
		$index   = $page > 1 ? (int) get_option( $key, 0 ) : 0;
		$subject = self::subject( $email_address );
		$after   = $subject['user_id'] > 0 ? \WCB\Modules\Account\AccountDeletionService::delete_after( $subject['user_id'] ) : 0;
		if ( $after && time() < $after ) {
			// Erase pressed during the member's own wait: they can still cancel, and the job deletes it all on the date.
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(
					sprintf(
						/* translators: %s: date the deletion runs. */
						__( 'This member asked to delete their account. WP Career Board deletes their data on %s; until then they can cancel, so nothing was erased now.', 'wp-career-board' ),
						\WCB\Core\Time::date_label( $after, '' )
					),
				),
				'done'           => true,
			);
		}
		if ( $subject['user_id'] > 0 ) {
			$subject['delete'] = \WCB\Modules\Account\AccountDeletionService::deletes_content( $subject['user_id'] );
			if ( $subject['delete'] ) {
				// Finishing a member's own deletion: guest data goes only when they proved the address, as in the job.
				$subject['email'] = \WCB\Modules\Account\AccountDeletionService::proven_email( $subject['user_id'] );
			}
		}
		$step = self::erase_step( $subject + array( 'limit' => 500 ), $index );
		if ( $step['done'] ) {
			delete_option( $key );
			self::log_action( $subject['user_id'], 'erase' );
		} else {
			update_option( $key, $step['index'], false );
		}
		return array(
			'items_removed'  => $step['removed'] > 0,
			'items_retained' => $step['retained'] > 0,
			'messages'       => $step['messages'],
			'done'           => $step['done'],
		);
	}

	/**
	 * One page of an erase: provider number `$index` clears at most
	 * `$subject['limit']` rows; the index moves on once that provider is done.
	 * Shared by the privacy eraser and the account-delete job.
	 *
	 * @since 1.9.1
	 *
	 * @param array $subject Person, with `limit` (see providers()).
	 * @param int   $index   Provider to run, from 0.
	 * @return array{index:int, done:bool, removed:int, retained:int, messages:array<int,string>} `done` once every provider is.
	 */
	public static function erase_step( array $subject, int $index ): array {
		$providers = array_values( self::providers() );
		$result    = isset( $providers[ $index ] ) ? self::erase_one( $providers[ $index ], $subject ) : array(
			'removed'  => 0,
			'retained' => 0,
			'messages' => array(),
			'done'     => true,
		);
		if ( $result['done'] ) {
			++$index;
		}
		if ( $index >= count( $providers ) && ! empty( $subject['closing'] ) ) {
			self::log_action( (int) $subject['user_id'], 'delete' );
		}
		return array(
			'index'    => $index,
			'done'     => $index >= count( $providers ),
			'removed'  => $result['removed'],
			'retained' => $result['retained'],
			'messages' => $result['messages'],
		);
	}

	/**
	 * Run one provider's eraser with a normalised result.
	 *
	 * @param array $provider Provider entry.
	 * @param array $subject  Person.
	 * @return array{removed:int, retained:int, messages:array<int,string>, done:bool}
	 */
	private static function erase_one( array $provider, array $subject ): array {
		$result = (array) call_user_func( $provider['erase'], $subject );
		return array(
			'removed'  => (int) ( $result['removed'] ?? 0 ),
			'retained' => (int) ( $result['retained'] ?? 0 ),
			'messages' => array_values( (array) ( $result['messages'] ?? array() ) ),
			'done'     => (bool) ( $result['done'] ?? true ),
		);
	}

	/**
	 * Rows a provider may touch in this call; -1 (no limit) when none was given.
	 *
	 * @since 1.9.1
	 *
	 * @param array $subject Person.
	 * @return int
	 */
	public static function limit( array $subject ): int {
		$limit = (int) ( $subject['limit'] ?? 0 );
		return $limit > 0 ? $limit : -1;
	}

	/**
	 * Whether the applications and email-log providers hold anything for this person, matched exactly as they
	 * erase it: by user id, and by email for what was saved as a guest.
	 *
	 * @since 1.9.1
	 *
	 * @param array{user_id:int, email:string, site_only?:bool} $subject Person.
	 * @return bool
	 */
	public static function has_data( array $subject ): bool {
		global $wpdb;
		if ( self::application_ids( $subject + array( 'limit' => 1 ) ) ) {
			return true;
		}
		if ( $subject['user_id'] <= 0 ) {
			return false;
		}
		if ( empty( $subject['site_only'] ) && self::reported_by( $subject['user_id'], 1 ) ) {
			return true;
		}
		// By the indexed user_id only: rows sent to a member's address carry their id when written, and a guest's
		// rows move to the account when its guest applications are claimed (claim_email_log()).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d LIMIT 1", $subject['user_id'] ) );
	}

	/**
	 * Give an account the email-log rows sent to its address while it was a guest, so they are found by user id.
	 *
	 * Runs with the guest-application claim, once the account has proven it owns the address.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public static function claim_email_log( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return;
		}
		global $wpdb;
		list( $where, $values ) = self::email_log_where(
			array(
				'user_id' => 0,
				'email'   => (string) $user->user_email,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- once per account; guest rows only, bounded by the log retention.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wcb_notifications_log SET user_id = %d WHERE {$where}", $user_id, ...$values ) );
	}

	/**
	 * The person an email belongs to: a member, or a guest (user_id 0).
	 *
	 * @param string $email Email address.
	 * @return array{user_id:int, email:string}
	 */
	private static function subject( string $email ): array {
		$user = get_user_by( 'email', $email );
		return array(
			'user_id' => $user instanceof \WP_User ? (int) $user->ID : 0,
			'email'   => $email,
		);
	}

	/**
	 * Free's providers: applications, profile and files, email log.
	 *
	 * @since 1.8.0
	 * @param array $providers Providers so far.
	 * @return array
	 */
	public function free_providers( array $providers ): array {
		$providers['applications'] = array(
			'label'  => __( 'Job applications', 'wp-career-board' ),
			'export' => array( self::class, 'export_applications' ),
			'erase'  => array( self::class, 'anonymise_applications' ),
		);
		$providers['profile']      = array(
			'label'  => __( 'Profile, saved items and files', 'wp-career-board' ),
			'export' => array( self::class, 'export_profile' ),
			'erase'  => array( self::class, 'erase_profile' ),
		);
		$providers['email-log']    = array(
			'label'  => __( 'Email history', 'wp-career-board' ),
			'export' => array( self::class, 'export_email_log' ),
			'erase'  => array( self::class, 'erase_email_log' ),
		);
		$providers['listings']     = array(
			'label'  => __( 'Jobs and company pages', 'wp-career-board' ),
			'export' => static fn(): array => array(),
			'erase'  => array( self::class, 'delete_listings' ),
		);
		return $providers;
	}

	/**
	 * Post meta keys whose value is an upload linked to a Career Board post.
	 *
	 * @since 1.9.1
	 *
	 * @return string[]
	 */
	public static function upload_link_keys(): array {
		/**
		 * Filter the post meta keys that link an upload to a Career Board post (Pro adds its resume photo and file).
		 *
		 * @since 1.9.1
		 *
		 * @param string[] $keys Meta keys whose value is an attachment ID.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'wcb_upload_link_keys', array( '_thumbnail_id' ) ) ) ) );
	}

	/**
	 * Whether a surviving post still uses an upload: it is attached to one, or one links it by a link key.
	 *
	 * @param \WP_Post $upload Attachment.
	 * @return bool
	 */
	private static function upload_in_use( \WP_Post $upload ): bool {
		global $wpdb;
		$parent = $upload->post_parent ? get_post_status( $upload->post_parent ) : false;
		if ( $parent && 'trash' !== $parent ) {
			return true;
		}
		$keys = self::upload_link_keys();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- wcb_meta_key_value index; placeholders only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status <> 'trash' WHERE m.meta_key IN ( " . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ' ) AND m.meta_value = %s LIMIT 1', ...array_merge( $keys, array( (string) $upload->ID ) ) ) );
	}

	/**
	 * Applications a person made: as a member (by candidate ID, or authored without one) and as a guest with this
	 * email, in every status. 'any' leaves out the Trash, whose items can be restored.
	 *
	 * @since 1.8.7 Trashed ones too, and no upper limit.
	 * @since 1.9.1 Authored ones without a candidate ID.
	 *
	 * @param array{user_id:int, email:string, delete?:bool, limit?:int} $subject Person.
	 * @return array<int>
	 */
	private static function application_ids( array $subject ): array {
		// A member's own deletion takes a guest application only while it has no owner.
		$unowned = ! empty( $subject['delete'] ) && $subject['user_id'] > 0;
		$clauses = array( 'relation' => 'OR' );
		if ( $subject['user_id'] > 0 ) {
			$clauses[] = array(
				'key'   => '_wcb_candidate_id',
				'value' => (string) $subject['user_id'],
			);
		}
		if ( '' !== $subject['email'] && ! $unowned ) {
			$clauses[] = array(
				'key'   => '_wcb_guest_email',
				'value' => $subject['email'],
			);
		}
		if ( count( $clauses ) < 2 ) {
			return array();
		}
		$args = array(
			'post_type'      => 'wcb_application',
			'post_status'    => array_values( get_post_stati() ),
			'posts_per_page' => self::limit( $subject ), // IDs only, a page when erasing.
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		$ids  = get_posts( $args + array( 'meta_query' => $clauses ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		// Authored but never given a candidate ID (an import, an old version): still theirs. post_author is indexed.
		if ( $subject['user_id'] > 0 ) {
			$ids = array_merge( $ids, get_posts( $args + array( 'author' => $subject['user_id'] ) ) );
		}
		if ( $unowned && '' !== $subject['email'] ) {
			$guest = array(
				'author__in' => array( 0 ),
				'meta_key'   => '_wcb_guest_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $subject['email'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			);
			$ids   = array_merge( $ids, get_posts( $args + $guest ) );
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return self::limit( $subject ) > 0 ? array_slice( $ids, 0, self::limit( $subject ) ) : $ids;
	}

	/**
	 * Export a person's applications with what they submitted.
	 *
	 * @param array{user_id:int, email:string} $subject Person.
	 * @return array
	 */
	public static function export_applications( array $subject ): array {
		$ids = self::application_ids( $subject );
		if ( $ids ) {
			update_postmeta_cache( $ids );
		}
		$items = array();
		foreach ( $ids as $id ) {
			$job_id = (int) get_post_meta( $id, '_wcb_job_id', true );
			$data   = array(
				array(
					'name'  => __( 'Job', 'wp-career-board' ),
					'value' => \WCB\Modules\Applications\ApplicationLifecycle::job_title( $id ),
				),
				array(
					'name'  => __( 'Status', 'wp-career-board' ),
					'value' => ApplicationStatus::label( (string) get_post_meta( $id, '_wcb_status', true ), ApplicationStatus::AUDIENCE_CANDIDATE ),
				),
				array(
					'name'  => __( 'Submitted', 'wp-career-board' ),
					'value' => (string) get_post_field( 'post_date', $id ),
				),
				array(
					'name'  => __( 'Cover letter', 'wp-career-board' ),
					'value' => wp_strip_all_tags( (string) get_post_meta( $id, '_wcb_cover_letter', true ) ),
				),
			);
			foreach ( array( '_wcb_guest_name', '_wcb_guest_email' ) as $key ) {
				$value = (string) get_post_meta( $id, $key, true );
				if ( '' !== $value ) {
					$data[] = array(
						'name'  => '_wcb_guest_name' === $key ? __( 'Name', 'wp-career-board' ) : __( 'Email', 'wp-career-board' ),
						'value' => $value,
					);
				}
			}
			$answers = \WCB\Core\FormCustomFields::labelled_values(
				(array) apply_filters( 'wcb_application_form_fields_groups', array(), $job_id ),
				$id,
				'post_meta',
				\WCB\Api\Endpoints\ApplicationsEndpoint::FIELD_META_PREFIX
			);
			foreach ( $answers as $answer ) {
				$data[] = array(
					'name'  => (string) ( $answer['label'] ?? '' ),
					'value' => esc_html( (string) $answer['value'] ),
				);
			}
			$file = (int) get_post_meta( $id, '_wcb_resume_attachment_id', true );
			if ( $file > 0 ) {
				$data[] = array(
					'name'  => __( 'Resume file', 'wp-career-board' ),
					'value' => wp_basename( (string) get_attached_file( $file ) ),
				);
			}
			$items[] = array(
				'group_id'    => 'wcb-applications',
				'group_label' => __( 'Job applications', 'wp-career-board' ),
				'item_id'     => 'application-' . $id,
				'data'        => $data,
			);
		}
		return $items;
	}

	/**
	 * Anonymise a person's applications (owner decision D3), or delete them
	 * when the member deleted their own account.
	 *
	 * Anonymising keeps the job, status, status history and dates so the
	 * employer's pipeline and counts stay true; removes name, email, cover
	 * letter, answers and every file. The employer sees "Deleted candidate".
	 *
	 * @param array{user_id:int, email:string, delete?:bool, limit?:int} $subject Person.
	 * @return array{removed:int, retained:int, messages:array<int,string>, done:bool}
	 */
	public static function anonymise_applications( array $subject ): array {
		global $wpdb;
		$ids     = self::application_ids( $subject );
		$delete  = ! empty( $subject['delete'] ) && $subject['user_id'] > 0;
		$deleted = 0;
		foreach ( $ids as $id ) {
			foreach ( get_children(
				array(
					'post_parent' => $id,
					'post_type'   => 'attachment',
					'fields'      => 'ids',
				)
			) as $child ) {
				wp_delete_attachment( (int) $child, true );
			}
			if ( $delete ) {
				wp_delete_attachment( (int) get_post_meta( $id, '_wcb_resume_attachment_id', true ), true );
				$deleted += wp_delete_post( $id, true ) ? 1 : 0;
				continue;
			}
			foreach ( array_keys( (array) get_post_meta( $id ) ) as $key ) {
				if ( in_array( $key, self::KEEP_APPLICATION_META, true ) ) {
					continue;
				}
				if ( '_wcb_resume_attachment_id' === $key ) {
					wp_delete_attachment( (int) get_post_meta( $id, $key, true ), true );
				}
				delete_post_meta( $id, $key );
			}
			update_post_meta( $id, '_wcb_guest_name', __( 'Deleted candidate', 'wp-career-board' ) );
			update_post_meta( $id, '_wcb_candidate_id', 0 );
			update_post_meta( $id, '_wcb_anonymised_at', time() );
			wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => 0,
					'post_title'  => __( 'Application: Deleted candidate', 'wp-career-board' ),
					// The old one holds the candidate's name. Not '': core would number "application-deleted-candidate"
					// by asking once per earlier one, so the 2,000th anonymised application ran 2,000 queries.
					'post_name'   => 'application-' . $id,
				)
			);
			delete_post_meta( $id, '_wp_old_slug' ); // Core just wrote the old name here.
			// A guest's name is in the guid too, and wp_update_post() never changes it.
			$wpdb->update( $wpdb->posts, array( 'guid' => home_url( '/?post_type=wcb_application&p=' . $id ) ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cache cleared below.
			clean_post_cache( $id );
			/**
			 * An application lost its personal details; drop any copy of the name kept elsewhere.
			 *
			 * @since 1.9.1
			 *
			 * @param int $id Application ID.
			 */
			do_action( 'wcb_application_anonymised', $id );
		}
		return array(
			'removed'  => count( $ids ),
			'retained' => $delete ? 0 : count( $ids ),
			'messages' => $ids && ! $delete ? array( __( 'Applications are kept without personal details (job, status and dates only) so employers\' hiring records stay accurate.', 'wp-career-board' ) ) : array(),
			// A post another plugin refused to delete would be found again: stop rather than loop.
			'done'     => -1 === self::limit( $subject ) || count( $ids ) < self::limit( $subject ) || ( $delete && $deleted < count( $ids ) ),
		);
	}

	/**
	 * Export profile fields and saved items.
	 *
	 * @param array{user_id:int, email:string} $subject Person.
	 * @return array
	 */
	public static function export_profile( array $subject ): array {
		if ( $subject['user_id'] <= 0 ) {
			return array();
		}
		$labels = array(
			'_wcb_job_title'          => __( 'Headline', 'wp-career-board' ),
			'_wcb_location'           => __( 'Location', 'wp-career-board' ),
			'_wcb_open_to_work'       => __( 'Open to Work', 'wp-career-board' ),
			'_wcb_profile_visibility' => __( 'Profile visibility', 'wp-career-board' ),
			'_wcb_resume_data'        => __( 'Profile resume', 'wp-career-board' ),
			'_wcb_bookmark'           => __( 'Saved jobs', 'wp-career-board' ),
			'_wcb_company_bookmark'   => __( 'Saved companies', 'wp-career-board' ),
			'_wcb_resume_bookmark'    => __( 'Saved resumes', 'wp-career-board' ),
		);
		$data   = array();
		foreach ( $labels as $key => $label ) {
			$values = get_user_meta( $subject['user_id'], $key, false );
			if ( ! $values ) {
				continue;
			}
			if ( in_array( $key, array( '_wcb_bookmark', '_wcb_company_bookmark', '_wcb_resume_bookmark' ), true ) ) {
				$values = array_filter( array_map( static fn( $post_id ) => get_the_title( (int) $post_id ), $values ) );
			}
			$data[] = array(
				'name'  => $label,
				'value' => implode(
					', ',
					array_map(
						static fn( $value ) => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ),
						$values
					)
				),
			);
		}
		return $data ? array(
			array(
				'group_id'    => 'wcb-profile',
				'group_label' => __( 'Career Board profile', 'wp-career-board' ),
				'item_id'     => 'profile-' . $subject['user_id'],
				'data'        => $data,
			),
		) : array();
	}

	/**
	 * Erase profile fields, saved items and the person's private files.
	 *
	 * Ban and pending-deletion flags are kept: they are safety records, and
	 * an erase must never lift a ban.
	 *
	 * @param array{user_id:int, email:string, closing?:bool, site_only?:bool, limit?:int, files?:array<int>} $subject Person.
	 * @return array{removed:int, retained:int, messages:array<int,string>, done:bool}
	 */
	public static function erase_profile( array $subject ): array {
		if ( $subject['user_id'] <= 0 ) {
			return array(
				'removed'  => 0,
				'retained' => 0,
				'messages' => array(),
				'done'     => true,
			);
		}
		$removed = 0;
		// Leaving one site of a network: the account and its user meta (shared by every site) stay.
		$meta = empty( $subject['site_only'] ) ? (array) get_user_meta( $subject['user_id'] ) : array();
		foreach ( array_keys( $meta ) as $key ) {
			$keep = in_array( $key, self::KEEP_USER_META, true )
				|| ( empty( $subject['closing'] ) && ( in_array( $key, self::KEEP_ACTIVE_META, true ) || str_starts_with( (string) $key, '_wcb_member_flag_' ) ) );
			if ( str_starts_with( (string) $key, '_wcb_' ) && ! $keep ) {
				delete_user_meta( $subject['user_id'], (string) $key );
				++$removed;
			}
		}
		// Files the account-deletion job noted as the member's own before core could reassign them to someone else:
		// private files always; the member's uploads (a company logo, a resume photo, a replaced picture) unless a kept
		// post still uses them, whatever the keep/anonymise setting. Run last, after the listings.
		foreach ( (array) ( $subject['files'] ?? array() ) as $file ) {
			$upload = get_post( (int) $file );
			if ( ! $upload instanceof \WP_Post || 'attachment' !== $upload->post_type ) {
				continue;
			}
			$private = (bool) get_post_meta( $upload->ID, PrivateFiles::META, true );
			if ( ( $private || ! self::upload_in_use( $upload ) ) && wp_delete_attachment( $upload->ID, true ) ) {
				++$removed;
			}
		}
		// Uploaded CVs and generated PDFs live in private storage as the
		// member's attachments.
		$limit = self::limit( $subject ) > 0 ? self::limit( $subject ) : 500;
		$files = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'author'         => $subject['user_id'],
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'no_found_rows'  => true,
				'meta_key'       => '_wcb_private_file', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		foreach ( $files as $file ) {
			wp_delete_attachment( (int) $file, true );
			++$removed;
		}
		// Reports sit in user meta shared by the whole network: leaving one site must not clear them for the others.
		$filed    = empty( $subject['site_only'] ) ? self::erase_reports_filed( $subject['user_id'], $limit ) : array(
			'removed' => 0,
			'done'    => true,
		);
		$removed += $filed['removed'];
		$retained = (bool) get_user_meta( $subject['user_id'], '_wcb_employer_banned', true );
		return array(
			'removed'  => $removed,
			'retained' => $retained ? 1 : 0,
			'messages' => $retained ? array( __( 'A ban on this account is kept as a safety record.', 'wp-career-board' ) ) : array(),
			'done'     => count( $files ) < $limit && $filed['done'],
		);
	}

	/**
	 * Members whose open reports were filed by this member (their id sits in the target's reporter list).
	 *
	 * Reports live in the reported member's own user meta, so only the reporter's id needs clearing when they go.
	 * Stops once `$limit` are confirmed; only reported members have the meta key.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id Reporter.
	 * @param int $limit   Most members to return.
	 * @return array<int,int> Reported member ids.
	 */
	public static function reported_by( int $user_id, int $limit ): array {
		global $wpdb;
		// Only reported members hold this key, so no SQL limit: the LIKE also matches array keys (`i:2;` as an index),
		// and a window could be all false positives. Candidates are confirmed one by one; stop at `$limit` real ones.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed meta_key, ids only.
		$rows  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_wcb_member_flag_reporters' AND meta_value LIKE %s ORDER BY umeta_id", '%i:' . $user_id . ';%' ) );
		$found = array();
		foreach ( $rows as $target ) {
			if ( in_array( $user_id, array_map( 'intval', (array) get_user_meta( (int) $target, '_wcb_member_flag_reporters', true ) ), true ) ) {
				$found[] = (int) $target;
				if ( count( $found ) >= $limit ) {
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Take a leaving member's id out of the reports they filed on other members.
	 *
	 * A report left with no reporter is dismissed, so nothing keeps pointing at an account that is gone.
	 *
	 * @since 1.9.1
	 *
	 * @param int $user_id Reporter.
	 * @param int $limit   Most reports to clear in this call.
	 * @return array{removed:int, done:bool}
	 */
	private static function erase_reports_filed( int $user_id, int $limit ): array {
		$targets = self::reported_by( $user_id, $limit );
		foreach ( $targets as $target ) {
			$left = array_values( array_diff( array_map( 'intval', (array) get_user_meta( $target, '_wcb_member_flag_reporters', true ) ), array( $user_id ) ) );
			// The reason tallies (_wcb_member_flag_reasons) keep this report's reason: who gave which reason is not stored, and they only describe the open reports to the moderator.
			if ( $left ) {
				update_user_meta( $target, '_wcb_member_flag_reporters', $left );
				update_user_meta( $target, '_wcb_member_flag_count', count( $left ) );
			} else {
				ModerationModule::resolve_member_flags( $target );
			}
		}
		return array(
			'removed' => count( $targets ),
			'done'    => count( $targets ) < $limit,
		);
	}

	/**
	 * Where a person's email-log rows are: by user ID, or a guest's address.
	 *
	 * @param array{user_id:int, email:string} $subject Person.
	 * @return array{0:string, 1:array<int, int|string>} SQL condition and values.
	 */
	private static function email_log_where( array $subject ): array {
		global $wpdb;
		if ( '' === $subject['email'] ) {
			return array( 'user_id = %d AND user_id > 0', array( $subject['user_id'] ) );
		}
		$like = '%' . $wpdb->esc_like( '"to":' . (string) wp_json_encode( $subject['email'] ) ) . '%';
		// A guest is user_id 0, which is every guest's rows: only the address tells them apart.
		return $subject['user_id'] > 0
			? array( '( user_id = %d OR ( user_id = 0 AND payload LIKE %s ) )', array( $subject['user_id'], $like ) )
			: array( '( user_id = 0 AND payload LIKE %s )', array( $like ) );
	}

	/**
	 * Export the person's email history.
	 *
	 * @param array{user_id:int, email:string} $subject Person.
	 * @return array
	 */
	public static function export_email_log( array $subject ): array {
		global $wpdb;
		list( $where, $values ) = self::email_log_where( $subject );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is a fixed fragment; values are prepared.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, event_type, status, sent_at FROM {$wpdb->prefix}wcb_notifications_log WHERE {$where} ORDER BY id ASC LIMIT 1000", ...$values ), ARRAY_A );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'wcb-email-log',
				'group_label' => __( 'Email history', 'wp-career-board' ),
				'item_id'     => 'email-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Email', 'wp-career-board' ),
						'value' => (string) $row['event_type'],
					),
					array(
						'name'  => __( 'Status', 'wp-career-board' ),
						'value' => (string) $row['status'],
					),
					array(
						'name'  => __( 'Sent', 'wp-career-board' ),
						'value' => (string) $row['sent_at'],
					),
				),
			);
		}
		return $items;
	}

	/**
	 * Delete the person's email history (members and guests).
	 *
	 * @param array{user_id:int, email:string} $subject Person.
	 * @return array{removed:int, retained:int, messages:array<int,string>}
	 */
	public static function erase_email_log( array $subject ): array {
		global $wpdb;
		list( $where, $values ) = self::email_log_where( $subject );
		$limit                  = self::limit( $subject ) > 0 ? self::limit( $subject ) : 5000;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is a fixed fragment; values are prepared.
		$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wcb_notifications_log WHERE {$where} LIMIT %d", ...array_merge( $values, array( $limit ) ) ) );
		return array(
			'removed'  => $removed,
			'retained' => 1,
			'messages' => array( __( 'The record that this privacy request was handled is kept for compliance.', 'wp-career-board' ) ),
			'done'     => $removed < $limit,
		);
	}

	/**
	 * Delete the jobs and company pages a member posted, when they deleted
	 * their own account. Anything else (an admin deleting a user, an erase
	 * request for an account that stays) leaves them to the usual rules
	 * (EmployersModule::retire_owned_listings()).
	 *
	 * Kept, for the usual rules to close: a job with applications from other
	 * people (theirs to keep), and a company someone else also runs or that
	 * such a job still names.
	 *
	 * @since 1.9.1
	 *
	 * @param array{user_id:int, email:string, closing?:bool, delete?:bool, limit?:int} $subject Person.
	 * @return array{removed:int, retained:int, messages:array<int,string>, done:bool}
	 */
	public static function delete_listings( array $subject ): array {
		$none = array(
			'removed'  => 0,
			'retained' => 0,
			'messages' => array(),
			'done'     => true,
		);
		// A member's own deletion, also when they leave just this site of a network.
		if ( empty( $subject['delete'] ) || $subject['user_id'] <= 0 ) {
			return $none;
		}
		global $wpdb;
		$limit = self::limit( $subject ) > 0 ? self::limit( $subject ) : 100;
		// Jobs no application points at, then (once none are left) companies nobody else runs and no job names. Each
		// NOT EXISTS is one lookup on the wcb_meta_key_value index (meta_key, meta_value) per candidate post.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a page of one member's posts.
		$ids  = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 WHERE p.post_type = 'wcb_job' AND p.post_author = %d
					 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} a WHERE a.meta_key = '_wcb_job_id' AND a.meta_value = CAST( p.ID AS CHAR ) )
					 ORDER BY p.ID ASC LIMIT %d",
					$subject['user_id'],
					$limit
				)
			)
		);
		$jobs = (bool) $ids;
		if ( ! $jobs ) {
			$ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p
						 WHERE p.post_type = 'wcb_company' AND p.post_author = %d
						 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} j WHERE j.meta_key = '_wcb_company_id' AND j.meta_value = CAST( p.ID AS CHAR ) )
						 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} o WHERE o.post_id = p.ID AND o.meta_key = '_wcb_company_owner' AND o.meta_value <> %s )
						 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->usermeta} u WHERE u.meta_key = '_wcb_company_id' AND u.meta_value = CAST( p.ID AS CHAR ) AND u.user_id <> %d )
						 ORDER BY p.ID ASC LIMIT %d",
						$subject['user_id'],
						(string) $subject['user_id'],
						$subject['user_id'],
						$limit
					)
				)
			);
		}
		// phpcs:enable
		$removed = 0;
		foreach ( $ids as $post_id ) {
			$removed += wp_delete_post( $post_id, true ) ? 1 : 0;
		}
		return array(
			'removed'  => $removed,
			'retained' => 0,
			'messages' => array(),
			// Done once no company is left; also when another plugin refused every delete, so the job never loops.
			'done'     => ( ! $jobs && count( $ids ) < $limit ) || ( $ids && 0 === $removed ),
		);
	}

	/**
	 * Delete email log rows older than the retention period, in batches.
	 *
	 * Settings > Advanced "Keep email and notification history for (days)",
	 * default 180; 0 keeps them. Fires `wcb_logs_pruned` so Pro prunes the
	 * notification bell with the same cutoff.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public static function prune_logs(): void {
		$days = \WCB\Admin\Settings::int( 'log_retention_days', 180 );
		if ( $days <= 0 ) {
			return;
		}
		global $wpdb;
		// Rows are stored in UTC (Time Standard, 1.8.3), so the cutoff is UTC too.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded retention delete.
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wcb_notifications_log WHERE sent_at < %s LIMIT 5000", $cutoff ) );

		/**
		 * Fires when Career Board prunes old history.
		 *
		 * @since 1.8.0
		 *
		 * @param string $cutoff Rows older than this (UTC since 1.8.3, Y-m-d H:i:s) are removed.
		 */
		do_action( 'wcb_logs_pruned', $cutoff );

		if ( 5000 === $deleted ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::PRUNE_HOOK );
		}
	}

	/**
	 * One page of the privacy request log, newest first.
	 *
	 * @since 1.9.0
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows a page.
	 * @return array{exists: bool, total: int, rows: array<int, object>}
	 */
	public static function requests( int $page, int $per_page ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'wcb_gdpr_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin-only audit view on a custom table.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array(
				'exists' => false,
				'total'  => 0,
				'rows'   => array(),
			);
		}
		return array(
			'exists' => true,
			'total'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
			'rows'   => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, action, ip_hash, created_at FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $table, $per_page, ( $page - 1 ) * $per_page ) ),
		);
	}

	/**
	 * Record a handled privacy request (retained as evidence).
	 *
	 * The client IP is stored only as a SHA-256 hash.
	 *
	 * @since 1.0.0
	 * @param int    $user_id User the request was for (0 for a guest).
	 * @param string $action  'export', 'erase', or 'delete' (account deleted).
	 * @return void
	 */
	private static function log_action( int $user_id, string $action ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into custom wcb_gdpr_log table; no caching needed for write-only audit log.
		$wpdb->insert(
			$wpdb->prefix . 'wcb_gdpr_log',
			array(
				'user_id'    => $user_id,
				'action'     => $action,
				'ip_hash'    => \WCB\Auth\AppCredentials::client_ip_hash(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s' )
		);
	}
}
