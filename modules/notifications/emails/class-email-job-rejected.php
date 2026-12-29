<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated email class name is intentional.
/**
 * Email: employer's job was rejected.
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
 * Notifies employer when their job listing was not approved.
 *
 * @since 1.0.0
 */
class EmailJobRejected extends AbstractEmail {

	/**
	 * Unique email ID used as settings key and template slug.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'job-rejected';
	}

	/**
	 * Human-readable title shown in the Emails settings page.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Job Rejected', 'wp-career-board' );
	}

	/**
	 * Recipient type: 'employer', 'candidate', 'admin', or 'guest'.
	 *
	 * @return string
	 */
	public function get_recipient(): string {
		return 'employer';
	}

	/**
	 * Default subject line used when no admin override is saved.
	 *
	 * @return string
	 */
	public function get_default_subject(): string {
		return __( 'Your job was not approved', 'wp-career-board' );
	}

	/**
	 * Default message body. Production-ready — ships usable without edits.
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return self::heading( __( 'Your job was not approved', 'wp-career-board' ) )
			. '<p>' . sprintf(
				/* translators: %s: job title (bold) */
				esc_html__( 'Unfortunately, your job listing %s was not approved and has not been published.', 'wp-career-board' ),
				'<strong>{job_title}</strong>'
			) . '</p>'
			. '<p>' . sprintf(
				/* translators: %s: rejection reason provided by admin */
				esc_html__( 'Reason: %s', 'wp-career-board' ),
				'{reason}'
			) . '</p>';
	}

	/**
	 * Merge tags available to this email's subject and body.
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array(
			'job_title' => __( 'Job title', 'wp-career-board' ),
			'reason'    => __( 'Rejection reason', 'wp-career-board' ),
		);
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'wcb_job_rejected', array( $this, 'handle' ), 10, 2 );
	}

	/**
	 * Sends the job-rejected notification to the employer.
	 *
	 * @param int    $job_id Job post ID.
	 * @param string $reason Admin-supplied rejection reason.
	 * @return void
	 */
	public function handle( int $job_id, string $reason ): void {
		$job      = get_post( $job_id );
		$employer = $job instanceof \WP_Post ? get_user_by( 'ID', \WCB\Modules\Employers\EmployersModule::job_contact( $job ) ) : false;
		if ( ! $job instanceof \WP_Post || ! $employer instanceof \WP_User ) {
			return;
		}
		$this->send(
			$employer->user_email,
			array(
				'job_title' => $job->post_title,
				'reason'    => $reason,
			),
			$employer->ID,
			array(
				'object_type' => 'job',
				'object_id'   => $job_id,
			)
		);
	}
}
