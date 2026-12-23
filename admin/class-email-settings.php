<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Emails settings admin page.
 *
 * Renders brand settings and per-email enable/subject controls.
 * Populated by wcb_registered_emails filter — Pro emails appear automatically.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email Notifications settings page — brand config and per-email subject/enable controls.
 *
 * @since 1.0.0
 */
class EmailSettings {


	/**
	 * Register admin_init save handler + asset enqueue for the Emails tab.
	 *
	 * @since 1.0.0
	 */
	public function boot(): void {
		add_action( 'admin_init', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue the dedicated Emails-tab CSS + JS only on the Career Board settings page
	 * with tab=emails. Keeps inline asset blobs out of the PHP render path.
	 *
	 * @since 1.1.1
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		// Enqueue on the Career Board settings page. The settings UI uses
		// hash-based client-side tabs (#emails), so the server can't see which
		// tab is active — a `?tab=emails` gate (the old check) never matched and
		// left emails.js unloaded, so the Send-test button and the activity log
		// silently did nothing. All tab panels render in the DOM, so the script
		// must be present whenever the settings page loads.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page discriminator.
		$current_page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
		if ( 'wcb-settings' !== $current_page ) {
			return;
		}

		wp_enqueue_style(
			'wcb-admin-emails',
			WCB_URL . 'assets/css/admin/emails.css',
			array(),
			WCB_VERSION
		);

		wp_enqueue_script(
			'wcb-admin-emails',
			WCB_URL . 'assets/js/admin/emails.js',
			array( 'wp-api-fetch' ),
			WCB_VERSION,
			true
		);

		$templates = array();
		foreach ( self::emails() as $email ) {
			$templates[ $email->get_id() ] = $email->get_title();
		}

		wp_localize_script(
			'wcb-admin-emails',
			'wcbAdminEmails',
			array(
				'restBase'  => esc_url_raw( untrailingslashit( rest_url( 'wcb/v1' ) ) ),
				'templates' => $templates,
				'i18n'      => array(
					'sending'          => __( 'Sending…', 'wp-career-board' ),
					'sent'             => __( 'Sent', 'wp-career-board' ),
					'failed'           => __( 'Failed', 'wp-career-board' ),
					'empty'            => __( 'No emails logged for the current filters.', 'wp-career-board' ),
					'fail'             => __( 'Failed to load activity log.', 'wp-career-board' ),
					/* translators: 1: current page, 2: total pages, 3: total number of log entries. */
					'pageInfo'         => __( 'Page %1$s of %2$s (total: %3$s)', 'wp-career-board' ),
					'statusSent'       => _x( 'Sent', 'email-log status pill', 'wp-career-board' ),
					'statusFailed'     => _x( 'Failed', 'email-log status pill', 'wp-career-board' ),
					'statusSentTest'   => _x( 'Sent (test)', 'email-log status pill for admin Send Test rows', 'wp-career-board' ),
					'statusFailedTest' => _x( 'Failed (test)', 'email-log status pill for admin Send Test rows', 'wp-career-board' ),
				),
			)
		);
	}

	/**
	 * Render the email look and template fields inside the Emails tab's form.
	 *
	 * @since 1.0.0
	 */
	public function render_form(): void {
		$settings = wcb_get_email_settings();
		$brand    = isset( $settings['brand'] ) ? (array) $settings['brand'] : array();
		$emails   = self::emails();
		?>
		<div class="wcb-settings-card">
			<div class="wcb-settings-card-header">
				<h2 class="wcb-settings-card-title"><?php esc_html_e( 'Email look', 'wp-career-board' ); ?></h2>
			</div>
		<?php wp_nonce_field( 'wcb_email_settings_save', 'wcb_email_nonce' ); ?>
				<div class="wcb-settings-row">
					<div class="wcb-settings-row-label"><?php esc_html_e( 'Colour and Logo', 'wp-career-board' ); ?></div>
					<div class="wcb-settings-row-control">
						<span class="description">
							<?php
							printf(
								/* translators: %s: link to the Brand tab. */
								esc_html__( 'Emails use your Brand colour and logo, set once for emails and the mobile app under %s.', 'wp-career-board' ),
								'<a href="#brand" data-wcb-goto-section="brand">' . esc_html__( 'Brand', 'wp-career-board' ) . '</a>'
							);
							?>
						</span>
					</div>
				</div>
				<div class="wcb-settings-row">
					<div class="wcb-settings-row-label">
						<label for="wcb-email-footer-text"><?php esc_html_e( 'Footer Text', 'wp-career-board' ); ?></label>
					</div>
					<div class="wcb-settings-row-control">
						<textarea id="wcb-email-footer-text" name="wcb_email[brand][footer_text]" rows="2" class="wcb-email-footer-textarea"><?php echo esc_textarea( isset( $brand['footer_text'] ) ? $brand['footer_text'] : '' ); ?></textarea>
					</div>
				</div>
		</div>

		<div class="wcb-settings-card">
			<div class="wcb-settings-card-header">
				<h2 class="wcb-settings-card-title"><?php esc_html_e( 'Email templates', 'wp-career-board' ); ?></h2>
			</div>
			<div class="wcb-email-templates-body">
				<div class="wcb-email-templates-wrap">
				<table class="widefat striped wcb-email-templates">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Email', 'wp-career-board' ); ?></th>
							<th><?php esc_html_e( 'Subject', 'wp-career-board' ); ?></th>
							<th><?php esc_html_e( 'Message', 'wp-career-board' ); ?></th>
							<th><?php esc_html_e( 'Enabled', 'wp-career-board' ); ?></th>
							<th><?php esc_html_e( 'Test', 'wp-career-board' ); ?></th>
						</tr>
					</thead>
					<tbody>
		<?php
		$recipients = array(
			'admin'     => __( 'Admin', 'wp-career-board' ),
			'candidate' => __( 'Candidate', 'wp-career-board' ),
			'employer'  => __( 'Employer', 'wp-career-board' ),
			'guest'     => __( 'Guest', 'wp-career-board' ),
			'member'    => __( 'Member', 'wp-career-board' ),
		);
		foreach ( $emails as $email ) :
			$id      = $email->get_id();
			$saved   = isset( $settings[ $id ] ) ? (array) $settings[ $id ] : array();
			$enabled = isset( $saved['enabled'] ) ? (bool) $saved['enabled'] : $email->default_enabled();
			$subject = isset( $saved['subject'] ) ? $saved['subject'] : '';
			?>
						<tr>
							<td>
								<strong><?php echo esc_html( $email->get_title() ); ?></strong>
								<span class="wcb-email-recipient">
								<?php
								/* translators: %s: who receives the email, e.g. Candidate. */
								echo esc_html( sprintf( __( 'Recipient: %s', 'wp-career-board' ), $recipients[ $email->get_recipient() ] ?? ucfirst( $email->get_recipient() ) ) );
								?>
								</span>
							</td>
							<td>
								<input type="text" aria-label="<?php esc_attr_e( 'Email subject', 'wp-career-board' ); ?>" name="wcb_email[<?php echo esc_attr( $id ); ?>][subject]" value="<?php echo esc_attr( $subject ); ?>" placeholder="<?php echo esc_attr( $email->get_default_subject() ); ?>" class="wcb-email-subject">
							</td>
							<td>
								<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost wcb-email-body-toggle" data-target="wcb-email-body-<?php echo esc_attr( $id ); ?>" aria-expanded="false" aria-controls="wcb-email-body-<?php echo esc_attr( $id ); ?>">
									<i data-lucide="pencil" class="wcb-icon--xs" aria-hidden="true"></i>
									<span><?php esc_html_e( 'Edit', 'wp-career-board' ); ?></span>
								</button>
							</td>
							<td>
								<label class="wcb-email-enabled">
									<input type="checkbox" aria-label="<?php esc_attr_e( 'Enable this email notification', 'wp-career-board' ); ?>" name="wcb_email[<?php echo esc_attr( $id ); ?>][enabled]" value="1" <?php checked( $enabled ); ?>>
									<span class="wcb-email-enabled__text"><?php esc_html_e( 'Enabled', 'wp-career-board' ); ?></span>
								</label>
							</td>
							<td>
								<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost wcb-email-test-btn" data-email-id="<?php echo esc_attr( $id ); ?>" aria-label="
								<?php
								/* translators: %s: email title */
								echo esc_attr( sprintf( __( 'Send test of %s to me', 'wp-career-board' ), $email->get_title() ) );
								?>
								">
									<i data-lucide="send" class="wcb-icon--xs" aria-hidden="true"></i>
									<span><?php esc_html_e( 'Send test', 'wp-career-board' ); ?></span>
								</button>
							</td>
						</tr>
						<tr class="wcb-email-body-row" id="wcb-email-body-<?php echo esc_attr( $id ); ?>" hidden>
							<td colspan="5">
								<label class="wcb-email-body-label" for="wcb-email-body-field-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Message body (HTML)', 'wp-career-board' ); ?></label>
								<textarea id="wcb-email-body-field-<?php echo esc_attr( $id ); ?>" class="wcb-email-body-textarea" name="wcb_email[<?php echo esc_attr( $id ); ?>][body]" rows="8" placeholder="<?php esc_attr_e( 'Leave blank to send the ready-made default message. Click Load default to start from it.', 'wp-career-board' ); ?>"><?php echo esc_textarea( isset( $saved['body'] ) ? (string) $saved['body'] : '' ); ?></textarea>
								<div class="wcb-email-tags">
									<span class="wcb-email-tags__label"><?php esc_html_e( 'Insert tag:', 'wp-career-board' ); ?></span>
			<?php foreach ( $email->get_merge_tags() as $wcb_tag => $wcb_tag_label ) : ?>
									<button type="button" class="wcb-email-tag-chip" data-target="wcb-email-body-field-<?php echo esc_attr( $id ); ?>" data-tag="{<?php echo esc_attr( $wcb_tag ); ?>}" title="<?php echo esc_attr( $wcb_tag_label ); ?>"><?php echo esc_html( '{' . $wcb_tag . '}' ); ?></button>
			<?php endforeach; ?>
									<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost wcb-email-load-default" data-target="wcb-email-body-field-<?php echo esc_attr( $id ); ?>" data-default="<?php echo esc_attr( $email->get_default_body() ); ?>"><?php esc_html_e( 'Load default', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost wcb-email-preview-btn" data-email-id="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Preview', 'wp-career-board' ); ?></button>
								</div>
								<p class="description"><?php esc_html_e( 'Leave blank to use the ready-made default. The branded header and footer are added automatically; enter only the message body.', 'wp-career-board' ); ?></p>
								<div class="wcb-email-preview" hidden>
									<p class="wcb-email-preview__subject"></p>
									<iframe class="wcb-email-preview__frame" sandbox="" title="<?php esc_attr_e( 'Email preview', 'wp-career-board' ); ?>"></iframe>
								</div>
							</td>
						</tr>
		<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<p class="description wcb-email-templates-note">
		<?php
		/* translators: %s: current admin email address */
		echo esc_html( sprintf( __( 'Test sends are dispatched to your admin email (%s) and recorded in the activity log below.', 'wp-career-board' ), wp_get_current_user()->user_email ) );
		?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the activity log section beneath the settings form.
	 *
	 * Lists recent rows from wp_wcb_notifications_log via the REST API, filterable
	 * by event type and status. Surfaces "did the email actually send?" without
	 * requiring DB access.
	 *
	 * @since 1.1.1
	 */
	public function render_activity_log(): void {
		$emails = self::emails();
		?>
		<div class="wcb-settings-card wcb-email-log-card" id="wcb-email-activity-log">
			<div class="wcb-settings-card-header">
				<h2 class="wcb-settings-card-title"><?php esc_html_e( 'Email activity log', 'wp-career-board' ); ?></h2>
				<p class="wcb-settings-card-desc">
		<?php esc_html_e( 'Recent transactional emails dispatched by Career Board. Helps verify whether emails are firing under live conditions and which recipients received them.', 'wp-career-board' ); ?>
				</p>
			</div>
			<div class="wcb-email-log-body">
				<div class="wcb-email-log-toolbar">
					<label class="wcb-email-log-filter">
						<span class="wcb-email-log-filter__label"><?php esc_html_e( 'Template', 'wp-career-board' ); ?></span>
						<select id="wcb-log-filter-event" class="wcb-email-log-filter__select">
							<option value=""><?php esc_html_e( 'All templates', 'wp-career-board' ); ?></option>
		<?php foreach ( $emails as $email ) : ?>
								<option value="<?php echo esc_attr( $email->get_id() ); ?>"><?php echo esc_html( $email->get_title() ); ?></option>
		<?php endforeach; ?>
						</select>
					</label>
					<label class="wcb-email-log-filter">
						<span class="wcb-email-log-filter__label"><?php esc_html_e( 'Status', 'wp-career-board' ); ?></span>
						<select id="wcb-log-filter-status" class="wcb-email-log-filter__select">
							<option value=""><?php esc_html_e( 'All statuses', 'wp-career-board' ); ?></option>
							<option value="sent"><?php esc_html_e( 'Sent', 'wp-career-board' ); ?></option>
							<option value="failed"><?php esc_html_e( 'Failed', 'wp-career-board' ); ?></option>
							<option value="sent_test"><?php esc_html_e( 'Sent (test)', 'wp-career-board' ); ?></option>
							<option value="failed_test"><?php esc_html_e( 'Failed (test)', 'wp-career-board' ); ?></option>
						</select>
					</label>
					<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost" id="wcb-log-refresh">
						<i data-lucide="refresh-cw" class="wcb-icon--xs" aria-hidden="true"></i>
						<span><?php esc_html_e( 'Refresh', 'wp-career-board' ); ?></span>
					</button>
				</div>
				<div class="wcb-email-log-table-wrap">
					<table class="wcb-email-log-table" id="wcb-email-log-table">
						<thead>
							<tr>
								<th class="wcb-email-log-col-when"><?php esc_html_e( 'When', 'wp-career-board' ); ?></th>
								<th class="wcb-email-log-col-template"><?php esc_html_e( 'Template', 'wp-career-board' ); ?></th>
								<th class="wcb-email-log-col-recipient"><?php esc_html_e( 'Recipient', 'wp-career-board' ); ?></th>
								<th class="wcb-email-log-col-subject"><?php esc_html_e( 'Subject', 'wp-career-board' ); ?></th>
								<th class="wcb-email-log-col-status"><?php esc_html_e( 'Status', 'wp-career-board' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<tr><td colspan="5" class="wcb-email-log-empty"><?php esc_html_e( 'Loading…', 'wp-career-board' ); ?></td></tr>
						</tbody>
					</table>
				</div>
				<div class="wcb-email-log-pagination">
					<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost" id="wcb-log-prev" disabled>
						<i data-lucide="chevron-left" class="wcb-icon--xs" aria-hidden="true"></i>
						<span><?php esc_html_e( 'Previous', 'wp-career-board' ); ?></span>
					</button>
					<span class="wcb-email-log-pageinfo" id="wcb-log-pageinfo">—</span>
					<button type="button" class="wcb-btn wcb-btn--sm wcb-btn--ghost" id="wcb-log-next" disabled>
						<span><?php esc_html_e( 'Next', 'wp-career-board' ); ?></span>
						<i data-lucide="chevron-right" class="wcb-icon--xs" aria-hidden="true"></i>
					</button>
				</div>
			</div>
		</div>
		<?php
		// Note: CSS + JS for this section live in assets/css/admin/emails.css and
		// assets/js/admin/emails.js — enqueued from EmailSettings::enqueue_assets().
	}

	/**
	 * Save posted email settings.
	 *
	 * @since 1.0.0
	 */
	public function save(): void {
		if ( ! isset( $_POST['wcb_email_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcb_email_nonce'] ) ), 'wcb_email_settings_save' ) ) {
			return;
		}
		// Single Abilities gate. `wcb/manage-settings` resolves to
		// `manage_options` internally; the dual-check was a static-
		// analyzer compromise that the coding-rules gate now blocks.
		if ( ! \WCB\Core\Access::can( 'wcb/manage-settings' ) ) {
			return;
		}

		$raw      = isset( $_POST['wcb_email'] ) ? (array) wp_unslash( $_POST['wcb_email'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$settings = array();

		// Brand settings.
		if ( isset( $raw['brand'] ) ) {
			// Colour and logo are the site Brand (Settings > Brand); only the
			// footer text is email-specific.
			$settings['brand'] = array(
				'footer_text' => wp_kses_post( (string) ( $raw['brand']['footer_text'] ?? '' ) ),
			);
		}

		// Per-email settings — only save keys that match registered emails.
		$emails = self::emails();
		foreach ( $emails as $email ) {
			$id              = $email->get_id();
			$settings[ $id ] = array(
				'enabled' => ! empty( $raw[ $id ]['enabled'] ),
				'subject' => sanitize_text_field( isset( $raw[ $id ]['subject'] ) ? $raw[ $id ]['subject'] : '' ),
				'body'    => isset( $raw[ $id ]['body'] ) ? wp_kses_post( (string) $raw[ $id ]['body'] ) : '',
			);
		}

		// F-5 — write through wcb_settings so sanitization stays in one
		// path. Settings API sanitize fires too because we still pass through
		// its filter on read; the legacy row is left alone here and dropped
		// by the install migration so existing reads stay correct until that
		// upgrade pass runs.
		$aggregate           = Settings::all();
		$aggregate['emails'] = $settings;
		// Posted with the Emails tab's options.php form; options.php then merges
		// its own fields over this row and shows "Settings saved."
		update_option( 'wcb_settings', $aggregate );
	}

	/**
	 * The email settings for SettingsCatalog: the footer, and each email's
	 * switch, subject and message.
	 *
	 * @since 1.8.7
	 * @return array<string, array<string, mixed>>
	 */
	public static function catalog(): array {
		$fields = array(
			'emails.brand.footer_text' => array(
				'section'  => 'emails',
				'type'     => 'html',
				'label'    => __( 'Footer Text', 'wp-career-board' ),
				'path'     => array( 'emails', 'brand', 'footer_text' ),
				'sanitize' => 'wp_kses_post',
			),
		);
		foreach ( self::emails() as $email ) {
			$id    = $email->get_id();
			$parts = array(
				'enabled' => array( 'boolean', __( 'Enabled', 'wp-career-board' ), $email->default_enabled(), 'rest_sanitize_boolean' ),
				'subject' => array( 'string', __( 'Subject', 'wp-career-board' ), '', 'sanitize_text_field' ),
				'body'    => array( 'html', __( 'Message', 'wp-career-board' ), '', 'wp_kses_post' ),
			);
			foreach ( $parts as $part => list( $type, $label, $default, $sanitize ) ) {
				$fields[ "emails.{$id}.{$part}" ] = array(
					'section'  => 'emails',
					'type'     => $type,
					'label'    => $email->get_title() . ': ' . $label,
					'help'     => 'enabled' === $part ? '' : __( 'Leave blank to use the ready-made default.', 'wp-career-board' ),
					'path'     => array( 'emails', $id, $part ),
					'default'  => $default,
					'sanitize' => $sanitize,
				);
			}
		}
		return $fields;
	}

	/**
	 * The registered emails, Free's and any an add-on adds through the filter.
	 *
	 * @since 1.8.2
	 *
	 * @return array<int, \WCB\Modules\Notifications\AbstractEmail>
	 */
	private static function emails(): array {
		return array_filter(
			(array) apply_filters( 'wcb_registered_emails', array() ),
			static fn( $email ): bool => $email instanceof \WCB\Modules\Notifications\AbstractEmail
		);
	}
}
