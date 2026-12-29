<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated abstract name is intentional.
/**
 * Abstract base class for all WCB email notifications.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base email — subclasses implement get_id(), get_title(), get_recipient(),
 * get_default_subject(), and boot() (which adds action hooks).
 *
 * @since 1.0.0
 */
abstract class AbstractEmail {

	/**
	 * Whether the email being rendered goes to someone with no account here
	 * (a guest applicant). Read by the footer partial for its wording.
	 *
	 * @since 1.8.0
	 * @var bool
	 */
	private static bool $to_guest = false;

	/**
	 * Whether the email being rendered is addressed to a guest.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function is_to_guest(): bool {
		return self::$to_guest;
	}

	/**
	 * Returns the unique email ID (used as settings key and log event_type).
	 *
	 * @return string
	 */
	abstract public function get_id(): string;

	/**
	 * Returns the human-readable email title shown in settings.
	 *
	 * @return string
	 */
	abstract public function get_title(): string;

	/**
	 * Returns a description of who receives this email.
	 *
	 * @return string
	 */
	abstract public function get_recipient(): string;

	/**
	 * Returns the default subject line used when no override is saved.
	 *
	 * @return string
	 */
	abstract public function get_default_subject(): string;

	/**
	 * Returns the default HTML message body, used when no admin override is
	 * saved. Contains `{merge_tag}` placeholders substituted at send time and
	 * is wrapped in the branded header/footer — it must NOT include <html>,
	 * header, or footer markup. Written to be production-ready so a site can
	 * ship it untouched.
	 *
	 * Concrete (not abstract): Pro email classes extend this class, so any
	 * abstract method added after 1.5.0 fatals every install whose Pro copy
	 * lags behind Free (Free auto-updates; Pro updates via license). New
	 * contract methods MUST ship a safe default here — never `abstract`.
	 * Enforced by coding-rules Rule 9 (bin/coding-rules-check.sh).
	 *
	 * @return string
	 */
	public function get_default_body(): string {
		return '';
	}

	/**
	 * Returns the merge tags this email exposes, as `tag => human label`.
	 * Drives the clickable tag chips on the Emails settings page.
	 * Concrete with a safe default for the same cross-plugin contract
	 * reason as get_default_body().
	 *
	 * @return array<string, string>
	 */
	public function get_merge_tags(): array {
		return array();
	}

	/**
	 * Merge-tag keys whose substituted value is trusted HTML (e.g. a
	 * plugin-rendered list) and must NOT be HTML-escaped. All other scalar
	 * values are escaped before substitution into the body. Defaults to none.
	 *
	 * @return string[]
	 */
	public function get_html_merge_tags(): array {
		return array();
	}

	/**
	 * Registers action hooks that trigger this email.
	 *
	 * @return void
	 */
	abstract public function boot(): void;

	/**
	 * Whether this email is on until the owner saves the Emails screen. A
	 * chatty admin alert overrides this to stay off by default.
	 *
	 * @since 1.8.4
	 * @return bool
	 */
	public function default_enabled(): bool {
		return true;
	}

	/**
	 * Returns true when this email type is enabled in wcb_email_settings.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		$settings = wcb_get_email_settings();
		return isset( $settings[ $this->get_id() ]['enabled'] )
			? (bool) $settings[ $this->get_id() ]['enabled']
			: $this->default_enabled();
	}

	/**
	 * Whether members may turn this email off for themselves. Alerts and
	 * reminders are optional; transactional and security emails are not.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public function is_optional(): bool {
		return false;
	}

	/**
	 * IDs of the optional emails a member has turned off.
	 *
	 * @since 1.8.0
	 * @param int $user_id Member.
	 * @return string[]
	 */
	public static function opted_out( int $user_id ): array {
		return array_values( array_filter( (array) get_user_meta( $user_id, '_wcb_email_optout', true ), static fn( $id ): bool => is_string( $id ) && '' !== $id ) );
	}

	/**
	 * Optional emails, keyed by ID, for one recipient type or all of them.
	 *
	 * @since 1.8.0
	 * @param string $recipient 'candidate', 'employer', or '' for all.
	 * @return array<string, string> ID => title.
	 */
	public static function optional_emails( string $recipient = '' ): array {
		$list = array();
		foreach ( (array) apply_filters( 'wcb_registered_emails', array() ) as $email ) {
			if ( $email instanceof self && $email->is_optional() && $email->is_enabled() && ( '' === $recipient || $recipient === $email->get_recipient() ) ) {
				$list[ $email->get_id() ] = $email->get_title();
			}
		}
		return $list;
	}

	/**
	 * Returns the active subject line, falling back to get_default_subject().
	 *
	 * @return string
	 */
	public function get_subject(): string {
		$settings = wcb_get_email_settings();
		$saved    = $settings[ $this->get_id() ]['subject'] ?? '';
		return $saved ? (string) $saved : $this->get_default_subject();
	}

	/**
	 * Returns the active message body, falling back to get_default_body().
	 *
	 * @return string
	 */
	public function get_body(): string {
		$settings = wcb_get_email_settings();
		$saved    = $settings[ $this->get_id() ]['body'] ?? '';
		return '' !== trim( (string) $saved ) ? (string) $saved : $this->get_default_body();
	}

	/**
	 * Styled heading row for a default body. Shared so the 12 default bodies
	 * stay visually consistent.
	 *
	 * @param string $text Already-translated heading text.
	 * @return string
	 */
	protected static function heading( string $text ): string {
		return '<h2 style="margin:0 0 16px;font-size:18px;color:#111827;">' . esc_html( $text ) . '</h2>';
	}

	/**
	 * Styled call-to-action button for a default body.
	 *
	 * @param string $label Already-translated button label.
	 * @param string $href  URL or `{merge_tag}` placeholder for the link.
	 * @return string
	 */
	protected static function button( string $label, string $href ): string {
		return '<p style="margin-top:24px;"><a href="' . $href . '" style="display:inline-block;padding:10px 20px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;">' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * Sends the email and writes a row to wcb_notifications_log.
	 *
	 * With the email switched off, by the owner or the member, nothing is mailed
	 * or logged, but an event for the member's bell is still announced: the
	 * switch is for the email (Basecamp 10552308996). A member whose account is
	 * paused for deletion gets neither, except the deletion emails.
	 *
	 * @param string                                   $to      Recipient email address.
	 * @param array<string, mixed>|\Closure            $vars    Template variables passed to render_template(). Pass a closure
	 *                                                          to build values that depend on the language (dates, labels,
	 *                                                          numbers): it runs after the switch to the recipient's locale.
	 * @param int                                      $user_id Optional WP user ID for the log row.
	 * @param array<string, mixed>                     $context Optional community-notification context
	 *                                      (object_type, object_id, actor_id, group_key).
	 *                                      Omit for a transactional or admin-only email —
	 *                                      no `object_type` means no bell row.
	 * @param string                                   $locale  Language for an address with no account, such as the
	 *                                                          one a guest used when applying. Empty means the site language.
	 * @return void
	 */
	protected function send( string $to, array|\Closure $vars, int $user_id = 0, array $context = array(), string $locale = '' ): void {
		$mail = $this->is_enabled() && ! ( $user_id > 0 && $this->is_optional() && in_array( $this->get_id(), self::opted_out( $user_id ), true ) );
		if ( ! $mail && ( $user_id <= 0 || empty( $context['object_type'] ) ) ) {
			return;
		}
		// A member gets the email in their own language, not the language of
		// whoever triggered it (an admin, a cron run). So does an account
		// behind a bare address (the notification address); a guest gets the
		// language they used, and anyone else the site language.
		$owner   = $user_id > 0 ? false : get_user_by( 'email', $to );
		$account = $owner instanceof \WP_User ? (int) $owner->ID : $user_id;
		// A member whose account waits to be deleted gets no email or bell, only the ones about the deletion itself.
		if ( $account > 0 && ! str_starts_with( $this->get_id(), 'account-deletion-' ) && \WCB\Modules\Account\AccountDeletionService::is_paused( $account ) ) {
			return;
		}
		$switched = $account > 0 ? switch_to_user_locale( $account ) : switch_to_locale( '' !== $locale ? $locale : get_locale() );
		$vars     = $vars instanceof \Closure ? $vars() : $vars;
		if ( $mail ) {
			$this->dispatch( $to, $vars, $user_id );
		}
		$this->announce( $vars, $user_id, $context );
		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/**
	 * Public bridge for the admin "Send Test Email" button.
	 *
	 * Bypasses is_enabled() so an admin can preview the rendered template even
	 * when its toggle is off in settings, and always writes a log row marked
	 * 'sent_test' / 'failed_test' so the endpoint's row-count delta detects
	 * the dispatch and reports {sent: true}.
	 *
	 * @since 1.1.1
	 *
	 * @param string               $to      Recipient email address.
	 * @param array<string, mixed> $vars    Template variables passed to render_template().
	 * @param int                  $user_id Optional WP user ID for the log row.
	 * @return bool True when wp_mail() reported a successful handoff.
	 */
	public function test_send( string $to, array $vars, int $user_id = 0 ): bool {
		return $this->dispatch( $to, $vars, $user_id, true );
	}

	/**
	 * Render the email without sending it, for the editor's preview. Unsaved
	 * subject/body edits win over the saved ones so the admin sees what they typed.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $vars    Sample merge values.
	 * @param string               $subject Unsaved subject, '' for the saved one.
	 * @param string               $body    Unsaved body, '' for the saved one.
	 * @return array{subject: string, html: string}
	 */
	public function preview( array $vars, string $subject = '', string $body = '' ): array {
		return array(
			'subject' => $this->subject_line( $vars, $subject ),
			'html'    => '' !== trim( $body )
				? self::wrap_body( self::render_string( wp_kses_post( $body ), $this->body_vars( $vars ) ) )
				: $this->render_body( $vars ),
		);
	}

	/**
	 * Headers for every Career Board email, including the owner's sender.
	 *
	 * The From Name / From Email settings used to be applied by wp_mail_from and
	 * wp_mail_from_name filters registered in AdminSettings::boot(). That class
	 * only boots when is_admin(), so the filters existed during wp-admin requests
	 * and nowhere else. Applications arrive over the REST API and alerts,
	 * reminders and expiries run on WP-Cron - none of them is_admin() - so almost
	 * every notification went out as "WordPress <wordpress@site>" whatever the
	 * owner had saved. On the requests where the filters did exist, they rewrote
	 * EVERY email the site sent, including other plugins' mail and core password
	 * resets, which the setting never promised to touch.
	 *
	 * Setting the header here fixes both: it applies wherever the email is sent,
	 * and only to email this plugin sends. Either field may be left empty, in
	 * which case WordPress's own default for that half stands.
	 *
	 * @since 1.7.2
	 *
	 * @return string[]
	 */
	private static function headers(): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$email   = sanitize_email( (string) \WCB\Admin\Settings::get( 'from_email', '' ) );

		if ( '' === $email || ! is_email( $email ) ) {
			return $headers;
		}

		// Strip anything that could break out of the header or the display-name
		// quoting. sanitize_text_field() on save already removes newlines; this
		// guards a value written some other way.
		$name = trim( str_replace( array( "\r", "\n", '"', '<', '>' ), '', (string) \WCB\Admin\Settings::get( 'from_name', '' ) ) );

		$headers[] = '' !== $name
			? sprintf( 'From: "%s" <%s>', $name, $email )
			: sprintf( 'From: %s', $email );

		return $headers;
	}

	/**
	 * Subject substitution + body render + wp_mail + log-row insert. Shared
	 * by send() and test_send().
	 *
	 * @param string               $to       Recipient email address.
	 * @param array<string, mixed> $vars     Template variables.
	 * @param int                  $user_id  Optional WP user ID for the log row.
	 * @param bool                 $is_test  True when called via test_send() —
	 *                                       writes a *_test status so admin
	 *                                       previews don't pollute production
	 *                                       delivery metrics.
	 * @return bool True when wp_mail() reported a successful handoff.
	 */
	private function dispatch( string $to, array $vars, int $user_id, bool $is_test = false ): bool {
		// Subject placeholders (both {key} and {{key}} forms) get substituted
		// from $vars here. The body template already runs through
		// render_template() which extracts $vars into PHP scope and the
		// template echoes them via $candidate_name etc. — different mechanism,
		// same result. Without this line, subjects like "Application deadline
		// approaching for {job_title}" reach recipients verbatim, both in
		// production and via AdminEndpoint::test_send_email (same code path).
		$subject        = $this->subject_line( $vars );
		$member         = get_user_by( 'email', $to );
		self::$to_guest = ! $is_test && false === $member;
		// A row for a member's address carries their id, so finding it again needs no search of the payload.
		if ( $user_id <= 0 && $member instanceof \WP_User ) {
			$user_id = (int) $member->ID;
		}
		$body           = $this->render_body( $vars );
		self::$to_guest = false;
		$sent           = wp_mail( $to, $subject, $body, self::headers() );

		$status = $sent ? 'sent' : 'failed';
		if ( $is_test ) {
			$status .= '_test';
		}

		global $wpdb;
		self::ensure_log_table();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'wcb_notifications_log',
			array(
				'user_id'    => $user_id,
				'event_type' => $this->get_id(),
				'channel'    => 'email',
				'payload'    => (string) wp_json_encode(
					array(
						'to'      => $to,
						'subject' => $subject,
						'is_test' => $is_test,
					)
				),
				'status'     => $status,
				'sent_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return (bool) $sent;
	}

	/**
	 * Fire the centralised notification signal, for real events only (never an
	 * admin test preview). Free has no in-app bell, so the point where the email
	 * is due is the notification-worthy moment: this gives BuddyNext parity with
	 * Pro's bell hook on Free-only sites.
	 *
	 * One domain event must announce once: when something else (Pro's bell)
	 * records this event and fires the signal itself, it returns false here,
	 * otherwise push and BuddyNext received every such event twice.
	 *
	 * @param array<string, mixed> $vars    Template variables.
	 * @param int                  $user_id Recipient, 0 for an address with no account.
	 * @param array<string, mixed> $context Community-notification context, see send().
	 * @return void
	 */
	private function announce( array $vars, int $user_id, array $context ): void {
		/**
		 * Filter whether this email announces `wcb_notification_created`.
		 *
		 * @since 1.8.0
		 *
		 * @param bool   $announce Whether the email fires the signal.
		 * @param string $email_id Email ID (e.g. application-status-changed).
		 * @param int    $user_id  Recipient user ID.
		 */
		if ( apply_filters( 'wcb_email_announces_notification', true, $this->get_id(), $user_id ) ) {
			$subject = $this->subject_line( $vars );
			$link    = '';
			foreach ( array( 'dashboard_url', 'job_url', 'approve_url', 'repost_url', 'link' ) as $wcb_link_key ) {
				if ( ! empty( $vars[ $wcb_link_key ] ) && is_scalar( $vars[ $wcb_link_key ] ) ) {
					$link = (string) $vars[ $wcb_link_key ];
					break;
				}
			}

			/**
			 * Fires once per notification-worthy event: from the email on Free,
			 * from the bell insert when Pro's bell records the same event.
			 *
			 * The second argument is the community notification contract payload
			 * (recipient_id, type, actor_id, object_type, object_id, message, url,
			 * group_key, notification_id) for a centralised notification center —
			 * null when $context carries no object_type (a transactional or
			 * admin-only email). Existing listeners registered with
			 * accepted_args = 1 never receive it.
			 *
			 * @since 1.4.3
			 * @since 1.8.0 Added the contract payload as a second argument.
			 *
			 * @param array{user_id:int,event_type:string,message:string,link:string,id:int} $notification Notification payload.
			 * @param array<string, mixed>|null                                              $contract     Community notification contract payload, or null.
			 */
			do_action(
				'wcb_notification_created',
				array(
					'user_id'    => $user_id,
					'event_type' => $this->get_id(),
					'message'    => $subject,
					'link'       => $link,
					'id'         => 0,
				),
				CommunityNotificationContract::build( $user_id, $this->get_id(), $subject, $link, $context )
			);
		}
	}

	/**
	 * Self-heal wp_wcb_notifications_log when it does not exist.
	 *
	 * The activation hook in Install::activate() creates this table via
	 * dbDelta, but a customer who installed Free pre-1.0.x and upgraded
	 * past the install routine, or whose host nuked a custom table during
	 * a migration, can end up missing it. The dispatch path used to insert
	 * silently and email-activity-log row counts stayed at zero. Re-running
	 * dbDelta is idempotent and creates the table when needed.
	 *
	 * @return void
	 */
	private static function ensure_log_table(): void {
		global $wpdb;
		static $checked = false;
		if ( $checked ) {
			return;
		}
		$checked = true;
		$table   = $wpdb->prefix . 'wcb_notifications_log';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		// One schema: the installer's definition, indexes included.
		\WCB\Core\Install::create_tables();
	}

	/**
	 * Substitute `{key}` and `{{key}}` placeholders in a string.
	 *
	 * Used for subject lines and any other plain-string template fragment
	 * that needs merge-tag substitution. The body templates (PHP files
	 * loaded via render_template) use the older `extract($vars)` mechanism
	 * with `<?php echo $candidate_name; ?>` style — different mechanism,
	 * same outcome.
	 *
	 * Both `{job_title}` (single brace, used by deadline-reminder default)
	 * and `{{job_title}}` (double brace, used by other templates) are
	 * handled to keep the existing template authoring conventions working.
	 *
	 * @since 1.1.1
	 *
	 * @param string               $template Template string with placeholders.
	 * @param array<string, mixed> $vars     Map of merge-tag keys to values.
	 * @return string The string with placeholders replaced. Non-scalar
	 *                values are skipped (left as the literal placeholder
	 *                so the renderer can inspect what didn't substitute).
	 */
	public static function render_string( string $template, array $vars ): string {
		foreach ( $vars as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$replacement = (string) $value;
			$template    = str_replace(
				array( '{{' . $key . '}}', '{' . $key . '}' ),
				$replacement,
				$template
			);
		}
		return $template;
	}

	/**
	 * The subject with its merge tags filled in, as plain text (the body escapes its own values).
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $vars    Merge-tag values.
	 * @param string               $subject Unsaved subject from the preview, '' for the saved one.
	 * @return string
	 */
	private function subject_line( array $vars, string $subject = '' ): string {
		$plain = array_map( static fn( $value ) => is_string( $value ) ? \WCB\Core\Text::title( $value ) : $value, $vars );
		return self::render_string( '' !== trim( $subject ) ? $subject : $this->get_subject(), $plain );
	}

	/**
	 * Resolves and renders the message body, wrapped in the branded header/footer.
	 *
	 * Precedence:
	 *   1. Admin-saved body (Emails settings) — the primary configuration surface.
	 *   2. A template file: the theme override ({theme}/wp-career-board/emails/{id}.php)
	 *      or one in a folder added with the wcb_email_template_dirs filter.
	 *   3. get_default_body() — the shipped, production-ready default.
	 *
	 * Cases 1 and 3 are merge-tag strings run through render_string(); scalar
	 * values are HTML-escaped first (except get_html_merge_tags() keys, which
	 * carry trusted plugin-rendered HTML such as the job-alert list).
	 *
	 * @param array<string, mixed> $vars Merge-tag values.
	 * @return string Full HTML email.
	 */
	private function render_body( array $vars ): string {
		$settings = wcb_get_email_settings();
		$saved    = isset( $settings[ $this->get_id() ]['body'] ) ? (string) $settings[ $this->get_id() ]['body'] : '';

		if ( '' !== trim( $saved ) ) {
			return self::wrap_body( self::render_string( $saved, $this->body_vars( $vars ) ) );
		}

		if ( '' !== self::template_file( $this->get_id() ) ) {
			return self::render_template( $this->get_id(), $vars );
		}

		return self::wrap_body( self::render_string( $this->get_default_body(), $this->body_vars( $vars ) ) );
	}

	/**
	 * Escapes scalar merge values for safe substitution into the HTML body.
	 * Keys listed in get_html_merge_tags() pass through unescaped (trusted HTML).
	 *
	 * @param array<string, mixed> $vars Raw merge-tag values.
	 * @return array<string, string>
	 */
	private function body_vars( array $vars ): array {
		$html_keys = $this->get_html_merge_tags();
		$out       = array();
		foreach ( $vars as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$out[ $key ] = in_array( $key, $html_keys, true ) ? (string) $value : esc_html( (string) $value );
		}
		return $out;
	}

	/**
	 * Wraps a pre-rendered inner body with the branded header and footer partials.
	 *
	 * @param string $inner Pre-escaped/sanitized inner body HTML.
	 * @return string
	 */
	private static function wrap_body( string $inner ): string {
		$header = WCB_DIR . 'modules/notifications/templates/emails/email-header.php';
		$footer = WCB_DIR . 'modules/notifications/templates/emails/email-footer.php';
		ob_start();
		if ( file_exists( $header ) ) {
			include $header;
		}
		echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- inner body is wp_kses_post-sanitized on save (admin) or plugin-authored (default), merge values escaped in body_vars().
		if ( file_exists( $footer ) ) {
			include $footer;
		}
		return (string) ob_get_clean();
	}

	/**
	 * The template file for an email, or '' when there is none.
	 *
	 * The theme override wins, then each folder added with the
	 * wcb_email_template_dirs filter in order. The plugins ship no body
	 * templates of their own: their bodies are get_default_body().
	 *
	 * @since 1.8.2
	 *
	 * @param string $slug Template slug (the email ID).
	 * @return string Absolute path, or ''.
	 */
	private static function template_file( string $slug ): string {
		$dirs = array_merge(
			array( get_stylesheet_directory() . '/wp-career-board/emails/' ),
			(array) apply_filters( 'wcb_email_template_dirs', array() )
		);
		foreach ( $dirs as $dir ) {
			$candidate = trailingslashit( (string) $dir ) . $slug . '.php';
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Renders an email template by slug, wrapping it with header and footer partials.
	 *
	 * The render path for a theme override or a filter-added template (see
	 * render_body()), and for any theme calling it directly.
	 *
	 * @param string               $slug Template slug (filename without .php extension).
	 * @param array<string, mixed> $vars Variables extracted into template scope.
	 * @return string Rendered HTML.
	 */
	public static function render_template( string $slug, array $vars ): string {
		$template_file = self::template_file( $slug );

		$header = WCB_DIR . 'modules/notifications/templates/emails/email-header.php';
		$footer = WCB_DIR . 'modules/notifications/templates/emails/email-footer.php';

		ob_start();
		if ( file_exists( $header ) ) {
			include $header;
		}
		if ( $template_file ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- intentional template pattern.
			extract( $vars, EXTR_SKIP );
			include $template_file;
		}
		if ( file_exists( $footer ) ) {
			include $footer;
		}
		return (string) ob_get_clean();
	}
}
