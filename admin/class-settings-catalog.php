<?php
/**
 * What every setting is called, what it does and what it accepts.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The words and limits of each setting, shared by the Settings screen and the
 * AI tools (get-settings, update-settings), and the one way both read and
 * save a value outside a form.
 *
 * Defaults and cleaning rules stay in SettingsSchema, which is read before
 * translations are ready; this class is read only after `init`.
 *
 * @since 1.8.7
 */
final class SettingsCatalog {

	/**
	 * Shown in place of a saved secret. Sent back, it changes nothing.
	 */
	public const MASK = '********';

	/**
	 * Every setting, keyed by id.
	 *
	 * @since 1.8.7
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields(): array {
		$fields = array(
			'auto_publish_jobs'          => array(
				'confirm' => true,
				'section' => 'listings',
				'type'    => 'boolean',
				'label'   => __( 'Auto-Publish Jobs', 'wp-career-board' ),
				'toggle'  => __( 'Publish jobs immediately without admin review', 'wp-career-board' ),
				'help'    => __( 'When unchecked, new jobs are held as "Pending" until approved under Career Board > Jobs.', 'wp-career-board' ),
			),
			'report_auto_hide_threshold' => array(
				'section' => 'listings',
				'type'    => 'integer',
				'label'   => __( 'Hide a job after this many reports', 'wp-career-board' ),
				'help'    => __( 'When this many different members report a job, it is taken off the site as "Pending" until you review it under Career Board > Jobs > Flagged. Only members with standing count toward this: an account at least a week old, or one that has applied to or published a job. The Flags column shows every report. Dismissing the reports puts it back. 0 never hides a job automatically. You are emailed on the first report and when a job is hidden.', 'wp-career-board' ),
				'min'     => 0,
				'max'     => 50,
			),
			'jobs_expire_days'           => array(
				'section' => 'listings',
				'type'    => 'integer',
				'label'   => __( 'Default listing length (days)', 'wp-career-board' ),
				'help'    => __( 'How long a job stays open when the employer sets no deadline. Default 30. A board can set its own length, which wins over this one.', 'wp-career-board' ),
				'more'    => __( 'At its deadline a job stops taking applications and leaves the listings, feeds and sitemap within the hour. Its page stays up as an expired page with similar open jobs, so shared links keep working. Employers can reopen it from their dashboard with a new deadline.', 'wp-career-board' ),
				'min'     => 1,
				'max'     => 365,
			),
			'jobs_per_page'              => array(
				'section' => 'listings',
				'type'    => 'integer',
				'label'   => __( 'Jobs Per Page', 'wp-career-board' ),
				'help'    => __( 'Number of job listings shown per page in the job board block. Maximum 100. A multiple of 12 fills the 2, 3 and 4 column grids evenly.', 'wp-career-board' ),
				'min'     => 1,
				'max'     => 100,
			),
			'jobs_default_sort'          => array(
				'section' => 'listings',
				'type'    => 'choice',
				'label'   => __( 'Default order', 'wp-career-board' ),
				'help'    => __( 'How job lists are ordered before a visitor picks a sort. Newest first lists featured jobs at the top. A keyword search always shows the best matches first.', 'wp-career-board' ),
				'choices' => array(
					'newest'  => __( 'Newest first', 'wp-career-board' ),
					'closing' => __( 'Closing soonest', 'wp-career-board' ),
					'salary'  => __( 'Highest salary', 'wp-career-board' ),
					'oldest'  => __( 'Oldest first', 'wp-career-board' ),
				),
			),
			'salary_currency'            => array(
				'section' => 'listings',
				'type'    => 'choice',
				'label'   => __( 'Default Salary Currency', 'wp-career-board' ),
				'help'    => __( 'Site-wide default for new job postings. Employers can override it per job.', 'wp-career-board' ),
				'choices' => array_map( static fn( array $c ): string => (string) $c['name'], AdminSettings::get_currency_catalog() ),
			),
			'apply_featured_days'        => array(
				'section' => 'listings',
				'type'    => 'integer',
				'label'   => __( 'Featured Duration (days)', 'wp-career-board' ),
				'help'    => __( 'How many days a job stays in the Featured spotlight before reverting automatically. Daily cron clears expired flags.', 'wp-career-board' ),
				'min'     => 1,
				'max'     => 365,
			),
			'job_schema_enabled'         => array(
				'section' => 'listings',
				'type'    => 'boolean',
				'label'   => __( 'Google for Jobs', 'wp-career-board' ),
				'toggle'  => __( 'Add job and company details for search engines', 'wp-career-board' ),
				'help'    => __( 'Adds JobPosting markup to open jobs and Organization markup to company pages, so jobs can appear in Google for Jobs. Stays on alongside Yoast SEO and Rank Math, which do not add job markup. Turn off only if another plugin already adds it.', 'wp-career-board' ),
			),
			'default_country'            => array(
				'section' => 'listings',
				'type'    => 'string',
				'label'   => __( 'Default country', 'wp-career-board' ),
				'help'    => __( 'Country name or 2-letter code for job addresses, and where remote applicants may live. Empty uses the country of your site language. For boards in several countries, set a country on each location under Career Board > Job Locations.', 'wp-career-board' ),
			),
			'social_tags_enabled'        => array(
				'section' => 'listings',
				'type'    => 'boolean',
				'label'   => __( 'Social sharing tags', 'wp-career-board' ),
				'toggle'  => __( 'Add title, description and image when a job or company is shared', 'wp-career-board' ),
				'help'    => __( 'Uses the job image or the company logo. Skipped automatically when Yoast SEO, Rank Math, All in One SEO or SEOPress is active, since they add their own.', 'wp-career-board' ),
			),
			'apply_resume_required'      => array(
				'section' => 'applications',
				'type'    => 'boolean',
				'label'   => __( 'Resume Required', 'wp-career-board' ),
				'toggle'  => __( 'Require applicants to attach a resume', 'wp-career-board' ),
				'help'    => __( 'On by default. Turn off only for boards where applicants can apply with a cover letter alone (e.g. internal job boards, walk-in roles).', 'wp-career-board' ),
			),
			'apply_resume_max_mb'        => array(
				'section' => 'applications',
				'type'    => 'integer',
				'label'   => __( 'Application Resume File Size (MB)', 'wp-career-board' ),
				'help'    => __( 'Maximum size of a resume file a candidate uploads when applying to a job (1-20 MB). Accepted formats: PDF, DOC, DOCX. The resume profile builder lives under Settings > Resumes.', 'wp-career-board' ),
				'min'     => 1,
				'max'     => 20,
			),
			'allow_withdraw'             => array(
				'section' => 'applications',
				'type'    => 'boolean',
				'label'   => __( 'Allow Withdraw', 'wp-career-board' ),
				'toggle'  => __( 'Let candidates withdraw their own applications', 'wp-career-board' ),
				'help'    => __( 'On by default. A withdrawn application stays on the employer\'s applicant list with the status Withdrawn, and the employer can no longer change it. Turn off for boards that want apply-once-final flows (compliance, regulated hiring).', 'wp-career-board' ),
			),
			'require_email_verification' => array(
				'confirm' => true,
				'section' => 'signups',
				'type'    => 'boolean',
				'label'   => __( 'Email Verification', 'wp-career-board' ),
				'toggle'  => __( 'New candidates and employers confirm their email before they can sign in', 'wp-career-board' ),
				'help'    => __( 'Stops fake sign-ups using addresses the person does not own. Uses the "Confirm Your Email" message under Emails; if that message is turned off, sign-ups are not held. New sites start with this on; sites set up earlier keep their previous setting.', 'wp-career-board' ),
			),
			'candidate_requires_role'    => array(
				'section' => 'signups',
				'type'    => 'boolean',
				'label'   => __( 'Require Candidate Role', 'wp-career-board' ),
				'toggle'  => __( 'Only the Candidate role can apply, bookmark, and use the candidate dashboard', 'wp-career-board' ),
				'help'    => __( 'Off by default: any logged-in member can apply and manage a resume (ideal when the job board is part of a community site). Turn on to reserve the candidate experience for users with the Candidate role.', 'wp-career-board' ),
			),
			'apply_require_login'        => array(
				'confirm' => true,
				'section' => 'signups',
				'type'    => 'boolean',
				'label'   => __( 'Require login to apply', 'wp-career-board' ),
				'toggle'  => __( 'Only signed-in members can apply', 'wp-career-board' ),
				'help'    => __( 'Off by default: visitors can apply with their name and email. Guest applications are limited to 10 an hour from one connection.', 'wp-career-board' ),
			),
			'container_max_width'        => array(
				'section' => 'advanced',
				'type'    => 'integer',
				'label'   => __( 'Content Width (px)', 'wp-career-board' ),
				'help'    => __( 'How wide Career Board pages run. 0 follows your theme, which most sites should keep. Otherwise 720 to 1920; a smaller number is raised to 720, a larger one lowered to 1920.', 'wp-career-board' ),
				'min'     => 0,
				'max'     => 1920,
			),
			'log_retention_days'         => array(
				'section' => 'advanced',
				'type'    => 'integer',
				'label'   => __( 'Keep Email History (days)', 'wp-career-board' ),
				'help'    => __( 'How long the email log and notification history are kept before they are deleted automatically. 0 keeps them forever.', 'wp-career-board' ),
				'min'     => 0,
				'max'     => 3650,
			),
			'client_ip_header'           => array(
				'confirm' => true,
				'section' => 'advanced',
				'type'    => 'choice',
				'label'   => __( 'Visitor IP address', 'wp-career-board' ),
				'help'    => __( 'Sign-ups, guest applications and sign-ins are limited per visitor IP address. Behind a proxy or CDN every visitor arrives from the proxy\'s address, so tell the plugin where the real address is. Choose a proxy only if your site really is behind it: anyone can send these headers, so on a direct connection they would let a visitor dodge the limits.', 'wp-career-board' ),
				'more'    => __( 'Behind two layers, such as a CDN in front of a load balancer, pick the CDN\'s own header: Cloudflare for CF-Connecting-IP. X-Forwarded-For would read the CDN\'s address and every visitor would share one limit. A CDN without its own header needs X-Forwarded-For plus the wcb_client_ip_trusted_hops filter set to 2.', 'wp-career-board' ),
				'choices' => array(
					''                      => __( 'Direct connection (no proxy or CDN)', 'wp-career-board' ),
					'HTTP_CF_CONNECTING_IP' => __( 'Cloudflare (CF-Connecting-IP)', 'wp-career-board' ),
					'HTTP_X_FORWARDED_FOR'  => __( 'Load balancer or proxy (X-Forwarded-For)', 'wp-career-board' ),
					'HTTP_X_REAL_IP'        => __( 'Nginx proxy (X-Real-IP)', 'wp-career-board' ),
				),
			),
			'remove_data_on_uninstall'   => array(
				'confirm' => true,
				'section' => 'advanced',
				'type'    => 'boolean',
				'label'   => __( 'Remove Data on Delete', 'wp-career-board' ),
				'toggle'  => __( 'Delete all Career Board data when the plugin is deleted', 'wp-career-board' ),
				'help'    => __( 'Off by default, so deleting and reinstalling the plugin keeps your jobs, applications, companies, resumes and credit balances. Turn on only when you are removing Career Board for good: deleting the plugin then erases all of it, including uploaded resumes, and cannot be undone. Deactivating never deletes anything.', 'wp-career-board' ),
			),
			'accent_color'               => array(
				'section' => 'brand',
				'type'    => 'color',
				'label'   => __( 'Brand Colour', 'wp-career-board' ),
				'help'    => __( 'Email header, app buttons and the browser bar of the installable app. Pick a colour white text reads well on.', 'wp-career-board' ),
			),
			'logo_id'                    => array(
				'section' => 'brand',
				'type'    => 'image',
				'label'   => __( 'Logo', 'wp-career-board' ),
				'help'    => __( 'Shown at the top of every email and in the app. A wide image around 400 x 120 px works best.', 'wp-career-board' ),
			),
			'from_name'                  => array(
				'section' => 'emails',
				'type'    => 'string',
				'label'   => __( 'From Name', 'wp-career-board' ),
				'help'    => __( 'Sender name shown on every Career Board email. Defaults to your site name.', 'wp-career-board' ),
			),
			'from_email'                 => array(
				'confirm' => true,
				'section' => 'emails',
				'type'    => 'email',
				'label'   => __( 'From Email', 'wp-career-board' ),
				'help'    => __( 'Sender address for every Career Board email. Defaults to the site admin email.', 'wp-career-board' ),
			),
			'notification_email'         => array(
				'confirm' => true,
				'section' => 'emails',
				'type'    => 'email',
				'label'   => __( 'Admin Notification Email', 'wp-career-board' ),
				'help'    => __( 'Where admin alerts (new jobs, flagged content) are sent. Defaults to the site admin email.', 'wp-career-board' ),
			),
			'login_bg_url'               => array(
				'section' => 'mobile-app',
				'type'    => 'url',
				'label'   => __( 'Sign-in background URL', 'wp-career-board' ),
			),
			'dark_mode_default'          => array(
				'section' => 'mobile-app',
				'type'    => 'boolean',
				'label'   => __( 'Dark mode', 'wp-career-board' ),
				'toggle'  => __( 'Open the app in dark mode by default', 'wp-career-board' ),
			),
			'terms_url'                  => array(
				'section' => 'mobile-app',
				'type'    => 'url',
				'label'   => __( 'Terms of service URL', 'wp-career-board' ),
			),
			'eula_url'                   => array(
				'section' => 'mobile-app',
				'type'    => 'url',
				'label'   => __( 'EULA URL', 'wp-career-board' ),
			),
			'guidelines_url'             => array(
				'section' => 'mobile-app',
				'type'    => 'url',
				'label'   => __( 'Community guidelines URL', 'wp-career-board' ),
			),
			'abuse_contact_email'        => array(
				'section' => 'mobile-app',
				'type'    => 'email',
				'label'   => __( 'Abuse contact email', 'wp-career-board' ),
				'help'    => __( 'Shown in the app so members can email you about abuse. It is public, so use a support address. Leave blank to show your privacy page instead.', 'wp-career-board' ),
			),
			'app_password_login'         => array(
				'confirm' => true,
				'section' => 'mobile-app',
				'type'    => 'boolean',
				'label'   => __( 'App Password Sign-In', 'wp-career-board' ),
				'toggle'  => __( 'Let members sign in to the mobile app by typing their website password', 'wp-career-board' ),
				'help'    => __( 'On by default, so the app signs members in the same way as every other Wbcom app. Administrators and editors, and members with two-factor authentication (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, AIOS or Shield; for any other two-factor plugin use the wcb_app_password_requires_interactive filter or turn this off), are sent to your normal login page instead, where two-factor and your security plugins apply and no password reaches the app. The route accepts real account passwords, limits tries and needs https; turn this off if you do not use the app or prefer the browser sign-in only.', 'wp-career-board' ),
			),
			'deadline_auto_close'        => array(
				'section' => 'listings',
				'type'    => 'boolean',
				'label'   => __( 'End jobs at their deadline', 'wp-career-board' ),
				'help'    => __( 'New sites end every job at its deadline. Sites set up before 1.8 list jobs past their deadline until this is on.', 'wp-career-board' ),
			),
			'users_can_register'         => array(
				'confirm' => true,
				'section' => 'signups',
				'type'    => 'boolean',
				'label'   => __( 'Open Sign-Up', 'wp-career-board' ),
				'help'    => __( 'WordPress\'s own "Anyone can register" setting: candidates and employers can create their own accounts.', 'wp-career-board' ),
				'option'  => 'users_can_register',
			),
		);

		foreach ( Pages::definitions() as $key => $page ) {
			$fields[ $key ] = array(
				'section' => 'pages',
				'type'    => 'page',
				'label'   => $page['label'],
				'help'    => $page['desc'],
			);
		}
		$fields += EmailSettings::catalog();

		/**
		 * Filter the settings an administrator can read and change through AI tools.
		 *
		 * Each entry: `section` (a settings tab), `type` (boolean, integer, string,
		 * html, email, url, color, choice, page, image), `label`, and optionally
		 * `toggle` and `help` text, `min`, `max`, `choices` (value => label).
		 * A setting kept outside `wcb_settings` names its `option` (with `path`
		 * when it sits inside an array), its `default` and its `sanitize`
		 * callback. `secret` masks the value. `locked` is the reason it cannot be
		 * changed now. `confirm` marks one that opens the site or redirects mail or
		 * money: a client must send `confirm: true` to change it.
		 *
		 * @since 1.8.7
		 *
		 * @param array<string, array<string, mixed>> $fields Settings keyed by id.
		 */
		return (array) apply_filters( 'wcb_settings_catalog', $fields );
	}

	/**
	 * One text of a setting, for the Settings screen.
	 *
	 * @since 1.8.7
	 *
	 * @param string $id   Setting id.
	 * @param string $part label, toggle, help or more.
	 * @return string
	 */
	public static function text( string $id, string $part ): string {
		static $fields = null;
		$fields      ??= self::fields();
		return (string) ( $fields[ $id ][ $part ] ?? '' );
	}

	/**
	 * The settings with their current values.
	 *
	 * @since 1.8.7
	 *
	 * @param string $section Only this section; '' for all.
	 * @param string $search  Only settings whose id or text contains every word.
	 * @return array<int, array<string, mixed>>
	 */
	public static function read( string $section = '', string $search = '' ): array {
		$tabs  = AdminSettings::get_tabs();
		$words = array_filter( explode( ' ', strtolower( $search ) ) );
		$out   = array();
		foreach ( self::fields() as $id => $field ) {
			if ( '' !== $section && $section !== $field['section'] ) {
				continue;
			}
			$tab = (string) ( $tabs[ $field['section'] ] ?? $field['section'] );
			$row = array(
				'id'          => (string) $id,
				'label'       => (string) $field['label'],
				'description' => trim( implode( ' ', array_filter( array( $field['toggle'] ?? '', $field['help'] ?? '', $field['more'] ?? '', $field['locked'] ?? '' ) ) ) ),
				'section'     => (string) $field['section'],
				/* translators: %s: settings tab name. */
				'where'       => sprintf( __( 'Career Board > Settings > %s', 'wp-career-board' ), $tab ),
				'type'        => (string) $field['type'],
				'value'       => self::shown( $field, self::value( (string) $id, $field ) ),
				'default'     => self::cast( $field, self::default_value( (string) $id, $field ) ),
				'confirm'     => ! empty( $field['confirm'] ),
			);
			$text = strtolower( implode( ' ', array( $row['id'], $row['label'], $row['description'], $tab ) ) );
			foreach ( $words as $word ) {
				if ( ! str_contains( $text, $word ) ) {
					continue 2;
				}
			}
			foreach ( array( 'min', 'max' ) as $limit ) {
				if ( isset( $field[ $limit ] ) ) {
					$row[ $limit ] = (int) $field[ $limit ];
				}
			}
			foreach ( (array) ( $field['choices'] ?? array() ) as $value => $label ) {
				$row['choices'][] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Change settings: all of them, or none when one value is refused.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $changes Setting id => new value.
	 * @param bool                 $dry_run   Check and compare only.
	 * @param bool                 $confirmed The caller confirmed settings marked `confirm`.
	 * @return array<int, array{id: string, old: mixed, new: mixed}>|\WP_Error What changed.
	 */
	public static function save( array $changes, bool $dry_run = false, bool $confirmed = false ): array|\WP_Error {
		$fields  = self::fields();
		$write   = array();
		$changed = array();
		$refused = array();
		foreach ( $changes as $id => $value ) {
			$id = (string) $id;
			if ( ! isset( $fields[ $id ] ) ) {
				/* translators: %s: setting id. */
				$refused[ $id ] = sprintf( __( 'There is no setting called "%s".', 'wp-career-board' ), $id );
				continue;
			}
			$field = $fields[ $id ];
			if ( ! empty( $field['secret'] ) && self::MASK === $value ) {
				continue;
			}
			$new = self::clean( $id, $field, $value );
			if ( is_wp_error( $new ) ) {
				$refused[ $id ] = $new->get_error_message();
				continue;
			}
			$old = self::value( $id, $field );
			if ( $old !== $new && ! empty( $field['locked'] ) ) {
				$refused[ $id ] = $field['label'] . ': ' . $field['locked'];
				continue;
			}
			if ( $old !== $new && ! empty( $field['confirm'] ) && ! $confirmed && ! $dry_run ) {
				/* translators: %s: setting name. */
				$refused[ $id ] = sprintf( __( '%s decides who gets in, where email or money goes, or what is deleted. Ask the administrator, then send confirm: true.', 'wp-career-board' ), $field['label'] );
				continue;
			}
			if ( $old !== $new ) {
				$write[ $id ] = $new;
				$changed[]    = array(
					'id'  => $id,
					'old' => self::shown( $field, $old ),
					'new' => self::shown( $field, $new ),
				);
			}
		}
		if ( $refused ) {
			return new \WP_Error(
				'wcb_invalid_setting',
				__( 'Nothing was changed.', 'wp-career-board' ) . ' ' . implode( ' ', $refused ),
				array(
					'status'   => 400,
					'settings' => $refused,
				)
			);
		}
		if ( ! $dry_run ) {
			self::store( $fields, $write );
		}
		return $changed;
	}

	/**
	 * Write clean values, one update per option.
	 *
	 * @param array<string, array<string, mixed>> $fields All settings.
	 * @param array<string, mixed>                $write  Setting id => clean value.
	 * @return void
	 */
	private static function store( array $fields, array $write ): void {
		$options = array();
		foreach ( $write as $id => $value ) {
			$option             = (string) ( $fields[ $id ]['option'] ?? 'wcb_settings' );
			$path               = self::path( $id, $fields[ $id ] );
			$options[ $option ] = $options[ $option ] ?? get_option( $option, $path ? array() : null );
			if ( ! $path ) {
				$options[ $option ] = is_bool( $value ) ? (int) $value : $value;
				continue;
			}
			$options[ $option ] = (array) $options[ $option ];
			_wp_array_set( $options[ $option ], $path, $value );
		}
		foreach ( $options as $option => $value ) {
			update_option( $option, 'wcb_settings' === $option ? ( new AdminSettings() )->sanitize( $value ) : $value );
		}
		if ( $write ) {
			/**
			 * Fires after settings changed outside a settings form.
			 *
			 * @since 1.8.7
			 *
			 * @param array<string, mixed> $write Setting id => new value.
			 */
			do_action( 'wcb_settings_changed', $write );
		}
	}

	/**
	 * A value ready to store, or why it is refused.
	 *
	 * @param string               $id    Setting id.
	 * @param array<string, mixed> $field Setting.
	 * @param mixed                $value Value sent.
	 * @return mixed|\WP_Error
	 */
	private static function clean( string $id, array $field, mixed $value ): mixed {
		$label  = (string) $field['label'];
		$schema = array(
			'type' => array(
				'boolean' => 'boolean',
				'integer' => 'integer',
				'page'    => 'integer',
				'image'   => 'integer',
			)[ $field['type'] ] ?? 'string',
		);
		if ( is_wp_error( rest_validate_value_from_schema( $value, $schema, $id ) ) ) {
			/* translators: 1: setting name, 2: kind of value, e.g. integer. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%1$s needs a value of the type %2$s.', 'wp-career-board' ), $label, $schema['type'] ) );
		}
		$value = rest_sanitize_value_from_schema( $value, $schema, $id );
		if ( isset( $field['min'], $field['max'] ) && ( $value < $field['min'] || $value > $field['max'] ) ) {
			/* translators: 1: setting name, 2: lowest value, 3: highest value. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%1$s must be a number from %2$d to %3$d.', 'wp-career-board' ), $label, $field['min'], $field['max'] ) );
		}

		if ( isset( $field['choices'] ) && ! array_key_exists( $value, $field['choices'] ) ) {
			/* translators: 1: setting name, 2: comma-separated values. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%1$s must be one of: %2$s.', 'wp-career-board' ), $label, implode( ', ', array_map( static fn( $v ): string => '"' . $v . '"', array_keys( $field['choices'] ) ) ) ) );
		}
		if ( 'page' === $field['type'] && 0 !== $value && ( 'page' !== get_post_type( $value ) || 'publish' !== get_post_status( $value ) ) ) {
			/* translators: %s: setting name. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%s must be the id of a published page, or 0 for none.', 'wp-career-board' ), $label ) );
		}
		if ( 'image' === $field['type'] && 0 !== $value && ! wp_attachment_is_image( $value ) ) {
			/* translators: %s: setting name. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%s must be the id of an image in the media library, or 0 for none.', 'wp-career-board' ), $label ) );
		}

		$clean = isset( $field['sanitize'] ) ? call_user_func( $field['sanitize'], $value ) : ( isset( $field['option'] ) ? $value : SettingsSchema::sanitize( $id, $value ) );
		$clean = self::cast( $field, $clean );
		// Anything but free text that cleaning had to change was not a valid value.
		if ( ! in_array( $field['type'], array( 'string', 'html' ), true ) && 0 !== strcasecmp( (string) $clean, trim( (string) $value ) ) ) {
			if ( isset( $field['min'], $field['max'] ) ) {
				/* translators: 1: setting name, 2: value sent, 3: nearest value that is accepted. */
				return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%1$s cannot be %2$s. The nearest value it takes is %3$s.', 'wp-career-board' ), $label, $value, $clean ) );
			}
			/* translators: 1: setting name, 2: kind of value: email, url or color. */
			return new \WP_Error( 'wcb_invalid_setting', sprintf( __( '%1$s is not a valid %2$s.', 'wp-career-board' ), $label, $field['type'] ) );
		}
		return $clean;
	}

	/**
	 * The stored value, or the default.
	 *
	 * @param string               $id    Setting id.
	 * @param array<string, mixed> $field Setting.
	 * @return mixed
	 */
	private static function value( string $id, array $field ): mixed {
		$default = self::default_value( $id, $field );
		$path    = self::path( $id, $field );
		$stored  = get_option( (string) ( $field['option'] ?? 'wcb_settings' ), $path ? array() : $default );
		return self::cast( $field, $path ? _wp_array_get( (array) $stored, $path, $default ) : $stored );
	}

	/**
	 * Default of a setting.
	 *
	 * @param string               $id    Setting id.
	 * @param array<string, mixed> $field Setting.
	 * @return mixed
	 */
	private static function default_value( string $id, array $field ): mixed {
		return $field['default'] ?? SettingsSchema::default_for( $id ) ?? '';
	}

	/**
	 * Where the value sits inside its option; empty when it is the whole option.
	 *
	 * @param string               $id    Setting id.
	 * @param array<string, mixed> $field Setting.
	 * @return string[]
	 */
	private static function path( string $id, array $field ): array {
		return $field['path'] ?? ( isset( $field['option'] ) ? array() : array( $id ) );
	}

	/**
	 * A value in its setting's own type.
	 *
	 * @param array<string, mixed> $field Setting.
	 * @param mixed                $value Value.
	 * @return bool|int|string
	 */
	private static function cast( array $field, mixed $value ): bool|int|string {
		return match ( $field['type'] ) {
			'boolean'                  => ! empty( $value ),
			'integer', 'page', 'image' => (int) $value,
			default                    => is_scalar( $value ) ? (string) $value : '',
		};
	}

	/**
	 * A value as shown to the administrator: a secret is masked.
	 *
	 * @param array<string, mixed> $field Setting.
	 * @param mixed                $value Value.
	 * @return mixed
	 */
	private static function shown( array $field, mixed $value ): mixed {
		return ! empty( $field['secret'] ) && '' !== $value ? self::MASK : $value;
	}
}
