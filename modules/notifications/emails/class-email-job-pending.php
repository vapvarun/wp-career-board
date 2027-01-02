<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated email class name is intentional.
/**
 * Email: new job pending admin review.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Notifications\Emails;

use WCB\Modules\Notifications\AbstractEmail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifies admin when a new job needs approval.
 *
 * @since 1.0.0
 */
class EmailJobPending extends AbstractEmail {

	/**
	 * Unique email ID used as settings key and template slug.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'job-pending-review';
	}

	/**
	 * Human-readable title shown in the Emails settings page.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'New Job Pending Review', 'wp-career-board' );
	}

	/**
	 * Recipient type: 'employer', 'candidate', 'admin', or 'guest'.
	 *
	 * @return string
	 */
	public function get_recipient(): string {
		return 'admin';
	}

	/**
	 * Default subject line used when no admin override is saved.
	 *
	 * @return string
	 */
	public function get_default_subject(): string {
		/* translators: %site_name% is replaced at send time */
		return __( '[Action Required] New job pending approval', 'wp-career-board' );
	}

	/**
	 * Default message body. Production-ready — ships usable without edits.
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return self::heading( __( 'A job is awaiting review', 'wp-career-board' ) )
			. '<p>' . sprintf(
				/* translators: %s: job title (bold) */
				esc_html__( 'A new job listing %s has been submitted and is waiting for approval before it goes live.', 'wp-career-board' ),
				'<strong>{job_title}</strong>'
			) . '</p>'
			. self::button( __( 'Review Job', 'wp-career-board' ), '{approve_url}' );
	}

	/**
	 * Merge tags available to this email's subject and body.
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array(
			'job_title'   => __( 'Job title', 'wp-career-board' ),
			'approve_url' => __( 'Review/approve job URL', 'wp-career-board' ),
		);
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'wcb_job_created', array( $this, 'handle' ), 10, 1 );
		add_action( 'wcb_job_sent_for_review', array( $this, 'handle' ), 10, 1 );
	}

	/**
	 * Sends the pending-review notification to the admin.
	 *
	 * @param int $job_id Job post ID, new or sent again.
	 * @return void
	 */
	public function handle( int $job_id ): void {
		$job = get_post( $job_id );
		if ( ! $job instanceof \WP_Post || 'pending' !== $job->post_status ) {
			return;
		}

		$notification_email = \WCB\Admin\Settings::string( 'notification_email', '' );
		$to                 = '' !== $notification_email ? $notification_email : (string) get_option( 'admin_email', '' );

		$this->send(
			$to,
			array(
				'job_title'   => $job->post_title,
				'approve_url' => admin_url( 'post.php?post=' . $job_id . '&action=edit' ),
			),
			0
		);
	}
}
