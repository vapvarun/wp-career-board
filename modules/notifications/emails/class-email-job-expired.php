<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated email class name is intentional.
/**
 * Email: employer's job listing has expired.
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
 * Notifies employer when their job listing has expired.
 *
 * @since 1.0.0
 */
class EmailJobExpired extends AbstractEmail {

	/**
	 * Unique email ID used as settings key and template slug.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'job-expired';
	}

	/**
	 * Human-readable title shown in the Emails settings page.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Job Expired', 'wp-career-board' );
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
		return __( 'Your job listing has expired', 'wp-career-board' );
	}

	/**
	 * Default message body. Production-ready — ships usable without edits.
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return self::heading( __( 'Your job listing has expired', 'wp-career-board' ) )
			. '<p>' . sprintf(
				/* translators: %s: job title (bold) */
				esc_html__( 'Your job listing %s has passed its deadline. It no longer takes applications and has left the job listings; its page stays up and tells visitors it has expired.', 'wp-career-board' ),
				'<strong>{job_title}</strong>'
			) . '</p>'
			. '<p>' . esc_html__( 'Still hiring? Reopen it from your dashboard for a new listing period.', 'wp-career-board' ) . '</p>'
			. self::button( __( 'Reopen Job', 'wp-career-board' ), '{repost_url}' );
	}

	/**
	 * Merge tags available to this email's subject and body.
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array(
			'job_title'  => __( 'Job title', 'wp-career-board' ),
			'repost_url' => __( 'Re-post job URL', 'wp-career-board' ),
		);
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'wcb_job_expired', array( $this, 'handle' ), 10, 1 );
	}

	/**
	 * Sends the job-expired notification to the employer.
	 *
	 * @param int $job_id Expired job post ID.
	 * @return void
	 */
	public function handle( int $job_id ): void {
		$job      = get_post( $job_id );
		$employer = $job instanceof \WP_Post ? get_user_by( 'ID', \WCB\Modules\Employers\EmployersModule::job_contact( $job ) ) : false;
		if ( ! $job instanceof \WP_Post || ! $employer instanceof \WP_User ) {
			return;
		}

		$dashboard  = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );
		$repost_url = $dashboard > 0 ? (string) get_permalink( $dashboard ) : home_url( '/' );

		$this->send(
			$employer->user_email,
			array(
				'job_title'  => $job->post_title,
				'repost_url' => $repost_url,
			),
			$employer->ID,
			array(
				'object_type' => 'job',
				'object_id'   => $job_id,
			)
		);
	}
}
