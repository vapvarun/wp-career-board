<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated email class name is intentional.
/**
 * Email: employer receives a new application.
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
 * Notifies employer when a new application is submitted for their job.
 *
 * @since 1.0.0
 */
class EmailAppReceived extends AbstractEmail {

	/**
	 * Unique email ID used as settings key and template slug.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'application-received';
	}

	/**
	 * Human-readable title shown in the Emails settings page.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Application Received (Employer)', 'wp-career-board' );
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
		return __( 'New application for your job', 'wp-career-board' );
	}

	/**
	 * Default message body. Production-ready — ships usable without edits.
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return self::heading( __( 'New application received', 'wp-career-board' ) )
			. '<p>' . sprintf(
				/* translators: 1: candidate name (bold), 2: job title (bold) */
				esc_html__( '%1$s has applied for %2$s. Review their application and respond from your dashboard.', 'wp-career-board' ),
				'<strong>{candidate_name}</strong>',
				'<strong>{job_title}</strong>'
			) . '</p>'
			. self::button( __( 'View in Dashboard', 'wp-career-board' ), '{dashboard_url}' );
	}

	/**
	 * Merge tags available to this email's subject and body.
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array(
			'candidate_name' => __( 'Candidate name', 'wp-career-board' ),
			'job_title'      => __( 'Job title', 'wp-career-board' ),
			'dashboard_url'  => __( 'Employer dashboard URL', 'wp-career-board' ),
		);
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'wcb_application_submitted', array( $this, 'handle' ), 10, 3 );
	}

	/**
	 * Sends the new-application notification to the employer.
	 *
	 * @param int $app_id       Application post ID.
	 * @param int $job_id       Job post ID.
	 * @param int $candidate_id WP user ID of the candidate, or 0 for guests.
	 * @return void
	 */
	public function handle( int $app_id, int $job_id, int $candidate_id ): void {
		$job      = get_post( $job_id );
		$employer = $job instanceof \WP_Post ? get_user_by( 'ID', \WCB\Modules\Employers\EmployersModule::job_contact( $job ) ) : false;
		if ( ! $job instanceof \WP_Post || ! $employer instanceof \WP_User ) {
			return;
		}

		$dashboard     = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );
		$dashboard_url = $dashboard > 0 ? add_query_arg( 'job_apps', $job_id, (string) get_permalink( $dashboard ) ) : home_url( '/' );

		$userdata       = $candidate_id > 0 ? get_userdata( $candidate_id ) : false;
		$candidate_name = $userdata instanceof \WP_User ? $userdata->display_name : ( $candidate_id > 0 ? '' : (string) get_post_meta( $app_id, '_wcb_guest_name', true ) );

		$this->send(
			$employer->user_email,
			// "Guest" is translated after send() switches to the employer's language.
			static fn(): array => array(
				'job_title'      => $job->post_title,
				'candidate_name' => '' !== $candidate_name ? $candidate_name : __( 'Guest', 'wp-career-board' ),
				'dashboard_url'  => $dashboard_url,
			),
			$employer->ID,
			array(
				'object_type' => 'application',
				'object_id'   => $app_id,
				'actor_id'    => $candidate_id,
			)
		);
	}
}
