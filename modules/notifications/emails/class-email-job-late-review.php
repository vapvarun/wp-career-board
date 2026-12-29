<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated email class name is intentional.
/**
 * Email: a job's closing date passed before the job went live.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Modules\Notifications\Emails;

use WCB\Modules\Notifications\AbstractEmail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells the employer that a waiting job needs a new closing date, since it can
 * no longer go live with the old one.
 *
 * @since 1.8.7
 */
class EmailJobLateReview extends AbstractEmail {

	/**
	 * Unique email ID used as settings key and template slug.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'job-late-review';
	}

	/**
	 * Human-readable title shown in the Emails settings page.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Closing Date Passed Before Approval (Employer)', 'wp-career-board' );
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
		return __( 'Your job needs a new closing date', 'wp-career-board' );
	}

	/**
	 * Default message body. Production-ready — ships usable without edits.
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return self::heading( __( 'Your job needs a new closing date', 'wp-career-board' ) )
			. '<p>' . sprintf(
				/* translators: 1: job title (bold), 2: closing date (bold) */
				esc_html__( 'The closing date of %1$s was %2$s, and the job is not live yet. It cannot go live with a date that has passed.', 'wp-career-board' ),
				'<strong>{job_title}</strong>',
				'<strong>{deadline_date}</strong>'
			) . '</p>'
			. '<p>' . esc_html__( 'Still hiring? Edit the job and set a new closing date.', 'wp-career-board' ) . '</p>'
			. self::button( __( 'Set a new date', 'wp-career-board' ), '{edit_url}' );
	}

	/**
	 * Merge tags available to this email's subject and body.
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array(
			'job_title'     => __( 'Job title', 'wp-career-board' ),
			'deadline_date' => __( 'Closing date that passed', 'wp-career-board' ),
			'edit_url'      => __( 'Edit job URL (employer dashboard)', 'wp-career-board' ),
		);
	}

	/**
	 * Members may turn this email off.
	 *
	 * @return bool
	 */
	public function is_optional(): bool {
		return true;
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'wcb_job_deadline_passed_in_review', array( $this, 'handle' ) );
	}

	/**
	 * Sends the notice to the job's employer.
	 *
	 * @param int $job_id Job post ID.
	 * @return void
	 */
	public function handle( int $job_id ): void {
		$job      = get_post( $job_id );
		$employer = $job instanceof \WP_Post ? get_user_by( 'ID', \WCB\Modules\Employers\EmployersModule::job_contact( $job ) ) : false;
		if ( ! $job instanceof \WP_Post || ! $employer instanceof \WP_User ) {
			return;
		}

		$dashboard = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );
		$edit_url  = $dashboard > 0 ? add_query_arg( 'edit', $job_id, (string) get_permalink( $dashboard ) ) : home_url( '/' );
		$deadline  = \WCB\Core\JobDeadline::get( $job_id );

		$this->send(
			$employer->user_email,
			static fn(): array => array(
				'job_title'     => $job->post_title,
				'deadline_date' => \WCB\Core\Time::date_label( $deadline, '', null, (int) $employer->ID ),
				'edit_url'      => $edit_url,
			),
			$employer->ID,
			array(
				'object_type' => 'job',
				'object_id'   => $job_id,
			)
		);
	}
}
