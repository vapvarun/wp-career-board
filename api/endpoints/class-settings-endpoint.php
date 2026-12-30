<?php
/**
 * Settings REST endpoint — public bootstrap data for app clients.
 *
 * Routes:
 *   GET /wcb/v1/settings/app-config — non-sensitive startup config
 *
 * Mobile / SPA clients call this once on launch to learn the site's
 * pagination defaults, currency, moderation mode, feature flags, and
 * whether Pro is active. Public — no auth required.
 *
 * Skill §3.8 (wp-plugin-development): every plugin must expose an
 * app-config endpoint behind the `<prefix>_rest_app_config` filter.
 *
 * @package WP_Career_Board
 * @since   1.1.1
 */

declare( strict_types=1 );

namespace WCB\Api\Endpoints;

use WCB\Api\RestController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles /wcb/v1/settings/* REST routes.
 *
 * @since 1.1.1
 */
final class SettingsEndpoint extends RestController {

	/**
	 * Register settings routes.
	 *
	 * @since 1.1.1
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/settings/app-config',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_app_config' ),
				'permission_callback' => '__return_true',
				'wcb_etag'            => true,
			)
		);
	}

	/**
	 * A value => label map as a list, so its order survives JSON.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, string> $map Value => translated label.
	 * @return array<int, array{value:string,label:string}>
	 */
	private static function options( array $map ): array {
		return array_map(
			static fn( string $value, string $label ): array => array(
				'value' => $value,
				'label' => $label,
			),
			array_keys( $map ),
			$map
		);
	}

	/**
	 * The active theme's dark-mode logo, for the app's dark scheme.
	 *
	 * Reign keeps `reign_dark_mode_logo` (an attachment id or a URL); BuddyX and BuddyX Pro keep
	 * `dark_mode_logo` (a URL). Theme mods belong to the active theme, so only its key holds a value.
	 *
	 * @return string Absolute URL, or '' when the theme has none.
	 */
	private static function dark_logo_url(): string {
		$logo = get_theme_mod( 'reign_dark_mode_logo' ) ?: get_theme_mod( 'dark_mode_logo' );
		$url  = is_numeric( $logo ) ? (string) wp_get_attachment_image_url( (int) $logo, 'full' ) : (string) $logo;

		/**
		 * Filter the dark-mode logo the app shows, so a theme WP Career Board does not know can supply its own.
		 *
		 * @since 1.9.1
		 * @param string $url Dark logo URL, or ''.
		 */
		return esc_url_raw( (string) apply_filters( 'wcb_app_dark_logo_url', $url ) );
	}

	/**
	 * Return non-sensitive bootstrap config for app/SPA clients.
	 *
	 * @since 1.1.1
	 * @return \WP_REST_Response
	 */
	public function get_app_config(): \WP_REST_Response {
		// The response intentionally renames internal sanitizer keys to
		// stable client-facing field names (jobs_per_page → per_page,
		// salary_currency → currency, auto_publish_jobs → moderation_mode).
		// Reads use \WCB\Admin\Settings so internal callers and this endpoint
		// share one source of truth for canonical keys.
		$is_pro_active = (bool) apply_filters( 'wcb_pro_active', false );
		$can_manage    = \WCB\Core\Access::can( 'wcb/manage-settings' );

		// The site's own logo until the owner sets one for the job board.
		$theme_logo = (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' );
		$logo_url   = \WCB\Core\Brand::logo_url();
		if ( '' === $logo_url ) {
			$logo_url = $theme_logo;
		}

		$data = array(
			'site_name'             => (string) get_bloginfo( 'name' ),
			'site_url'              => (string) home_url( '/' ),
			// Exact versions only for the site's admins: this route is public, and
			// a version string tells an attacker which known bugs to try.
			'plugin_version'        => $can_manage && defined( 'WCB_VERSION' ) ? WCB_VERSION : '',
			'pro_version'           => $can_manage ? (string) apply_filters( 'wcb_pro_version', '' ) : '',
			'is_pro_active'         => $is_pro_active,
			// Shown on the app's apply screen, same text as the website ('' = none).
			'apply_ai_notice'       => (string) apply_filters( 'wcb_apply_ai_notice', '', 0 ),
			'is_pro_licensed'       => (bool) apply_filters( 'wcb_pro_licensed', false ),
			'per_page'              => \WCB\Admin\Settings::int( 'jobs_per_page' ),
			'currency'              => \WCB\Modules\Jobs\JobsMeta::default_currency(),
			'moderation_mode'       => \WCB\Admin\Settings::bool( 'auto_publish_jobs', false ) ? 'auto_publish' : 'pending_review',
			'allow_withdraw'        => \WCB\Admin\Settings::bool( 'allow_withdraw' ),
			// So the app can require a resume BEFORE the apply POST instead of
			// letting the candidate submit and hit a 400.
			'apply_resume_required' => \WCB\Admin\Settings::bool( 'apply_resume_required', true ),
			// Megabytes, so the app can refuse a large file before the upload.
			'apply_resume_max_mb'   => ApplicationsEndpoint::resume_max_mb(),
			'feature_toggles'       => array(
				// Mirrors the apply permission check: guests may apply unless
				// Settings > Applications requires an account.
				'guest_apply'          => ! \WCB\Admin\Settings::bool( 'apply_require_login' ),
				'bookmarks'            => true,
				'job_alerts'           => $is_pro_active,
				'application_pipeline' => $is_pro_active,
				'resume_archive'       => $is_pro_active,
				'credits'              => $is_pro_active,
				'ai_matching'          => $is_pro_active && (bool) apply_filters( 'wcb_pro_ai_enabled', false ),
				// Compliance surfaces the mobile app must know about before it
				// renders a control. These state what WORKS today: job reporting
				// ships in Free; member block + in-app account deletion do not
				// exist yet and stay false until their endpoints land, so the app
				// never shows a button that 403s on this version.
				'reporting'            => true,
				'blocking'             => true,
				// POST /users/{id}/report: a member can report another member.
				'report_members'       => true,
				'account_deletion'     => true,
			),
			// White-label branding. Free serves its own settings (with neutral
			// defaults); Pro overrides from its white-label option via the
			// wcb_rest_app_config filter. Never restate site name/icon here —
			// those come from the core /wp-json/ index.
			'accent_color'          => \WCB\Core\Brand::color(),
			'logo_url'              => $logo_url,
			'login_bg_url'          => \WCB\Admin\Settings::string( 'login_bg_url', '' ),
			'dark_mode_default'     => \WCB\Admin\Settings::bool( 'dark_mode_default', false ),
			// Per-site legal surface (Apple 1.2 / 5.1.1). Each site owns its own
			// policies; privacy defaults to WP core, abuse contact to the admin.
			// Unset values are null, never a placeholder URL the app would treat
			// as a live link.
			'legal'                 => array(
				'privacy_policy_url'       => get_privacy_policy_url() ?: null,
				'terms_url'                => \WCB\Admin\Settings::string( 'terms_url', '' ) ?: null,
				'eula_url'                 => \WCB\Admin\Settings::string( 'eula_url', '' ) ?: null,
				'community_guidelines_url' => \WCB\Admin\Settings::string( 'guidelines_url', '' ) ?: null,
				// Never the admin email: WordPress doesn't publish it anywhere, and
				// the app falls back to the privacy page when this is null.
				'abuse_contact_email'      => \WCB\Admin\Settings::string( 'abuse_contact_email', '' ) ?: null,
			),
			// The statuses an employer may set on an application, slug + label in
			// the site's locale. Published because a client that offers a status
			// picker otherwise has to carry its own copy of the list AND its own
			// English labels — the mobile app did exactly that. Derived from the
			// same set ApplicationsEndpoint validates against, so a status added
			// to one reaches clients without a second edit.
			'application_statuses'  => \WCB\Modules\Applications\ApplicationStatus::employer_actionable_options(),
			// The reasons the report routes accept, with the site's labels.
			'report_reasons'        => array(
				'job'    => self::options( \WCB\Modules\Moderation\ModerationModule::report_reasons() ),
				'member' => self::options( MembersEndpoint::report_reasons() ),
			),
			// What the app asks before a block, so it says how far the block reaches on this site.
			'block_message'         => \WCB\Core\Blocks::question(),
			// Version floor + contract version so a client can force-upgrade and
			// a strict parser can pin the shape. Additive-only: never rename or
			// retype an existing key above.
			'min_app_version'       => (string) apply_filters( 'wcb_min_app_version', '1.0.0' ),
			'contract_version'      => 1,
			// The mobile app is a Pro benefit gated on an active license. Free
			// only ships the flag; Pro filters it to `&& is licensed` (see
			// WCB\Pro\Core\FreeCoordination). Default requires Pro active so a
			// free-only site reports the app disabled. This gates the APP surface
			// only — the plugin's own web features stay license-independent.
			'app_enabled'           => \WCB\Auth\AppConnect::app_enabled(),
			// How this SITE signs a member into the app — the Wbcom App Auth
			// standard block, so ONE reader in the app serves every Wbcom
			// product. On sites where BuddyNext runs alongside Career Board,
			// `connect_url` is BuddyNext's connect bridge (it owns site auth
			// there); standalone it is empty and the app routes through core's
			// authorize screen or the credentials exchange below.
			'auth'                  => \WCB\Auth\AppConnect::auth_block(),
			// May a member sign in by typing their WordPress password
			// (POST /auth/app-password), or must they go through the
			// interactive approval flow? Owner switch, default on, and only while the app is on. The app
			// needs to know BEFORE it renders the control, so it never offers
			// a path this site will refuse.
			'password_login'        => \WCB\Auth\AppCredentials::sign_in_offered(),
			// "Delete my account": the wait and the site's own words for it.
			'account_deletion'      => array(
				'wait_days' => \WCB\Modules\Account\AccountDeletionService::wait_days(),
				'notice'    => \WCB\Modules\Account\AccountDeletionService::wait_notice( 0 ),
			),
			'timezone'              => (string) wp_timezone_string(),
			// The shape every Wbcom app reads; `timezone` stays for older clients.
			'time'                  => array(
				'site_timezone' => (string) get_option( 'timezone_string', '' ),
				'gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
				'server_utc'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			'locale'                => (string) get_locale(),
			'rest_namespace'        => 'wcb/v1',
		);

		/**
		 * Filter the app-config payload before returning to clients.
		 *
		 * Theme integrators and Pro modules hook here to add feature flags
		 * or override defaults for specific deployments.
		 *
		 * @since 1.1.1
		 *
		 * @param array $data App-config response array.
		 */
		$data = (array) apply_filters( 'wcb_rest_app_config', $data );

		// After the filter, so all of these follow what Pro and the site decided.
		$data['features'] = $data['feature_toggles'] ?? array();
		// The same answers again, where the shared app sign-in screen reads them.
		$data['auth']['password'] = ! empty( $data['password_login'] );
		// The owner's own logo (the job board Brand, or one Pro set) is the app's light logo, with no dark logo
		// so dark mode shows the same tile. The theme's logos are used only while logo_url is still the theme's.
		$own_logo         = (string) ( $data['logo_url'] ?? '' );
		$own_logo         = $own_logo !== $theme_logo ? $own_logo : '';
		$data['branding'] = array(
			'logo_url'       => (string) ( $data['logo_url'] ?? '' ),
			'accent_color'   => (string) ( $data['accent_color'] ?? '' ),
			// The site's own marks for the app header and sign-in, the same three fields every Wbcom app reads.
			'site_icon_url'  => (string) get_site_icon_url( 512 ),
			'logo_light_url' => '' !== $own_logo ? $own_logo : (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' ),
			'logo_dark_url'  => '' !== $own_logo ? '' : self::dark_logo_url(),
		);
		if ( empty( $data['app_enabled'] ) && ( empty( $data['is_pro_active'] ) || empty( $data['is_pro_licensed'] ) ) ) {
			$data['disabled'] = array(
				'code'    => empty( $data['is_pro_active'] ) ? 'pro_inactive' : 'licence_inactive',
				'message' => __( 'The app is not available for this site yet. You can use the website.', 'wp-career-board' ),
			);
		}

		return rest_ensure_response( $data );
	}
}
