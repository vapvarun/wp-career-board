<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated file name is intentional.
/**
 * Admin setup wizard — auto-creates required pages on first activation.
 *
 * Wizard steps are powered by REST endpoints (no admin-ajax.php).
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Admin;

use WCB\Demo\SampleData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guides new site owners through first-run configuration via a REST-powered wizard.
 *
 * @since 1.0.0
 */
class SetupWizard extends \WCB\Api\RestController {

	/**
	 * Detect whether first-run setup has completed.
	 *
	 * Composes two signals so a desynced flag (DB restore, manual option
	 * deletion, partial wizard run that never persisted the flag) doesn't
	 * silently re-launch the wizard over a configured site:
	 *
	 *  1. The legacy `wcb_setup_complete` flag we explicitly write at the
	 *     end of the wizard.
	 *  2. Content fallback — if `wcb_settings` already maps any of the core
	 *     page IDs (employer dashboard, candidate dashboard, jobs archive)
	 *     to a real post, the wizard has run at some point in this site's
	 *     life and we should not restart it.
	 *
	 * @since 1.1.1
	 *
	 * @return bool
	 */
	public static function is_setup_complete(): bool {
		if ( (bool) get_option( 'wcb_setup_complete', false ) ) {
			return true;
		}
		foreach ( array( 'employer_dashboard_page', 'candidate_dashboard_page', 'jobs_archive_page' ) as $wcb_key ) {
			$wcb_id = Settings::int( $wcb_key, 0 );
			if ( $wcb_id > 0 && get_post( $wcb_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Boot the setup wizard.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_wizard_assets' ) );
		add_action( 'admin_post_wcb_install_demo', array( $this, 'handle_install_demo' ) );
		add_filter( 'admin_body_class', array( $this, 'focus_mode_class' ) );
	}

	/**
	 * Hide the admin menu while the wizard runs, so the owner finishes one
	 * task instead of wandering off half configured. "Exit setup" in the
	 * wizard header is the way out.
	 *
	 * @since 1.8.0
	 *
	 * @param mixed  $classes Space-separated body classes.
	 * @return mixed
	 */
	public function focus_mode_class( $classes ) {
		if ( ! is_string( $classes ) ) {
			return $classes; // Another filter handed back a non-string: pass it on untouched.
		}
		$screen = get_current_screen();
		return $screen && 'admin_page_wcb-setup' === $screen->id ? $classes . ' wcb-wizard-focus' : $classes;
	}

	/**
	 * Install sample data from the Settings page (server-side form action), so
	 * the demo content can be created without re-running the setup wizard.
	 *
	 * @since 1.3.1
	 * @return void
	 */
	public function handle_install_demo(): void {
		check_admin_referer( 'wcb_install_demo' );

		if ( ! \WCB\Core\Access::can( 'wcb/manage-settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wp-career-board' ) );
		}

		// With the Demo Installer active it owns the demo; never build a second set.
		if ( '' === self::demo_installer_url() ) {
			SampleData::seed_all();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'wcb-settings',
					'tab'      => 'listings',
					'wcb_demo' => 'installed',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Whether this request is an admin screen opened by someone who can run the wizard.
	 *
	 * `admin_init` also runs for AJAX and WP-CLI, where a redirect
	 * ends the request: `wp plugin install` stopped without installing anything.
	 *
	 * @since  1.8.7
	 * @return bool
	 */
	public static function can_redirect(): bool {
		return ! wp_doing_ajax()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& \WCB\Core\Access::can( 'wcb/manage-settings' );
	}

	/**
	 * Redirect to the wizard page on first activation.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function maybe_redirect(): void {
		if ( ! self::can_redirect() || ! get_transient( 'wcb_activation_redirect' ) ) {
			return;
		}

		if ( self::is_setup_complete() ) {
			return;
		}

		delete_transient( 'wcb_activation_redirect' );
		wp_safe_redirect( admin_url( 'admin.php?page=wcb-setup' ) );
		exit;
	}

	/**
	 * Register the hidden setup wizard submenu page.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function register_page(): void {
		// Parent slug 'options.php' keeps the page accessible at
		// admin.php?page=wcb-setup but registers it in the $submenu global
		// so get_admin_page_title() resolves the title without WordPress
		// tripping on PHP 8.1+ strip_tags(null) in admin-header.php.
		add_submenu_page(
			'options.php',
			__( 'Setup wizard', 'wp-career-board' ),
			__( 'Setup wizard', 'wp-career-board' ),
			'wcb_manage_settings', // phpcs:ignore WordPress.WP.Capabilities.Unknown -- wcb_manage_settings is a registered WCB custom capability.
			'wcb-setup',
			array( $this, 'render' )
		);
	}

	/**
	 * Get the wizard step definitions.
	 *
	 * @since  1.1.0
	 * @return array<string, array{title: string, template: string, button_text: string}>
	 */
	public function get_steps(): array {
		/**
		 * Filters the wizard step definitions.
		 *
		 * Each entry is keyed by a unique slug and contains 'title', 'template'
		 * (absolute path to the step partial), and 'button_text'. Pro (and other
		 * add-ons) use this filter to append their own steps.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, array{title: string, template: string, button_text: string}> $steps Steps to render.
		 */
		return apply_filters(
			'wcb_wizard_steps',
			array(
				'create-pages' => array(
					'title'       => __( 'Pages', 'wp-career-board' ),
					'template'    => WCB_DIR . 'admin/views/wizard-steps/create-pages.php',
					'button_text' => __( 'Create Pages & Continue', 'wp-career-board' ),
				),
				'registration' => array(
					'title'       => __( 'Sign-ups', 'wp-career-board' ),
					'template'    => WCB_DIR . 'admin/views/wizard-steps/registration.php',
					'button_text' => __( 'Save & Continue', 'wp-career-board' ),
				),
				'jobs'         => array(
					'title'       => __( 'Jobs', 'wp-career-board' ),
					'template'    => WCB_DIR . 'admin/views/wizard-steps/jobs.php',
					'button_text' => __( 'Save & Continue', 'wp-career-board' ),
				),
				'emails'       => array(
					'title'       => __( 'Emails', 'wp-career-board' ),
					'template'    => WCB_DIR . 'admin/views/wizard-steps/emails.php',
					'button_text' => __( 'Save & Continue', 'wp-career-board' ),
				),
				'sample-data'  => array(
					'title'       => __( 'Sample data', 'wp-career-board' ),
					'template'    => WCB_DIR . 'admin/views/wizard-steps/sample-data.php',
					'button_text' => __( 'Finish Setup', 'wp-career-board' ),
				),
			)
		);
	}

	/**
	 * Enqueue wizard assets only on the wizard admin page.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_wizard_assets( string $hook ): void {
		if ( 'admin_page_wcb-setup' !== $hook ) {
			return;
		}

		$steps = $this->get_steps();

		wp_enqueue_script(
			'wcb-wizard',
			WCB_URL . 'assets/js/wizard.js',
			array( 'wp-api-fetch' ),
			WCB_VERSION,
			true
		);

		wp_localize_script(
			'wcb-wizard',
			'wcbWizard',
			array(
				'restUrl'    => esc_url_raw( untrailingslashit( rest_url( 'wcb/v1/wizard' ) ) ),
				'steps'      => array_keys( $steps ),
				'totalSteps' => count( $steps ),
				'i18n'       => array(
					'saveFailed' => __( 'Could not save. Check your connection and try again.', 'wp-career-board' ),
				),
			)
		);
	}

	/**
	 * Register wizard REST routes.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/wizard/create-pages',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_pages_handler' ),
				'permission_callback' => array( $this, 'wizard_permission_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/wizard/settings',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'settings_handler' ),
				'permission_callback' => array( $this, 'wizard_permission_check' ),
				'args'                => array(
					'settings' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/wizard/sample-data',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sample_data_handler' ),
				'permission_callback' => array( $this, 'wizard_permission_check' ),
				'args'                => array(
					'install_sample' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'add_menu'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/wizard/complete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_handler' ),
				'permission_callback' => array( $this, 'wizard_permission_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/wizard/remove-sample-data',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'remove_sample_data_handler' ),
				'permission_callback' => array( $this, 'wizard_permission_check' ),
			)
		);
	}

	/**
	 * Permission check for all wizard REST routes.
	 *
	 * @since  1.0.0
	 * @return bool|\WP_Error
	 */
	public function wizard_permission_check(): bool|\WP_Error {
		if ( $this->check_ability( 'wcb/manage-settings' ) ) {
			return true;
		}
		return $this->permission_error();
	}

	/**
	 * REST handler — create required WordPress pages.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request REST request (unused — no params required).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_pages_handler( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {   // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass
		$created = Pages::create_missing();
		return rest_ensure_response( $created );
	}

	/**
	 * REST handler - save the answers of a settings step.
	 *
	 * Accepts any key in the settings schema plus WordPress's own
	 * `users_can_register`, and saves through the same sanitizer as the
	 * Settings screen, merged over what is stored.
	 *
	 * @since 1.8.0
	 *
	 * @param  \WP_REST_Request $request REST request; `settings` is key => value.
	 * @return \WP_REST_Response
	 */
	public function settings_handler( \WP_REST_Request $request ): \WP_REST_Response {
		$input = (array) $request->get_param( 'settings' );

		// On multisite core reads the network's setting, so a subsite value would only mislead.
		if ( array_key_exists( 'users_can_register', $input ) && ! is_multisite() ) {
			update_option( 'users_can_register', rest_sanitize_boolean( $input['users_can_register'] ) ? 1 : 0 );
		}

		$input = array_intersect_key( $input, SettingsSchema::fields() );
		if ( $input ) {
			$input['_wcb_form'] = 1;
			update_option( 'wcb_settings', ( new AdminSettings() )->sanitize( $input ) );
		}

		return rest_ensure_response( array( 'saved' => true ) );
	}

	/**
	 * REST handler — optionally install sample taxonomy terms, company, and job.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request REST request; reads `install_sample` param.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sample_data_handler( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( $request->get_param( 'install_sample' ) && '' === self::demo_installer_url() ) {
			SampleData::seed_all();
		}
		return rest_ensure_response(
			array(
				'installed' => (bool) $request->get_param( 'install_sample' ),
				'menu'      => $request->get_param( 'add_menu' ) ? self::create_jobs_menu() : 0,
			)
		);
	}

	/**
	 * REST handler — mark setup complete and return the dashboard redirect URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request REST request (unused — no params required).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_handler( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {   // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass
		Setup::finish();

		/**
		 * Filters the redirect URL shown after wizard completion.
		 *
		 * @since 1.1.0
		 *
		 * @param string $redirect Dashboard URL.
		 */
		$redirect = apply_filters( 'wcb_wizard_complete_redirect', admin_url( 'admin.php?page=wp-career-board' ) );

		return rest_ensure_response( array( 'redirect' => $redirect ) );
	}

	/**
	 * REST handler — remove all wizard sample data.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request REST request (unused).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_sample_data_handler( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {   // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass
		$removed = SampleData::remove();
		return rest_ensure_response( $removed );
	}

	/**
	 * Render the setup wizard view.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function render(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag, no state mutation.
		$rerun = isset( $_GET['wcb_rerun'] ) && '1' === $_GET['wcb_rerun'];

		/**
		 * Allows add-ons to force the wizard to render even when setup is complete.
		 *
		 * Pro uses this for the mini-wizard (wcbp_only=1) so Pro-specific steps
		 * can run after the Free wizard has already finished.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $force Whether to force-render the wizard.
		 */
		$force_render = apply_filters( 'wcb_wizard_force_render', $rerun );

		if ( self::is_setup_complete() && ! $force_render ) {
			include_once WCB_DIR . 'admin/views/setup-wizard-complete.php';
			return;
		}

		$steps = $this->get_steps(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- template variable, not a global.
		include_once WCB_DIR . 'admin/views/setup-wizard.php';
	}

	/**
	 * Moved to WCB\Demo\SampleData::terms().
	 *
	 * @deprecated 1.8.7
	 * @return array<string, string[]>
	 */
	public static function sample_terms(): array {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::terms()' );
		return SampleData::terms();
	}

	/**
	 * The Wbcom Demo Installer's wizard, when that plugin is active.
	 *
	 * It builds the full demo (people, applications, logos, menu) from one
	 * shared cast for every Wbcom product, so the wizard sends the owner there
	 * instead of creating a second set. Support, not a dependency: '' when the
	 * installer is absent.
	 *
	 * @since 1.8.3
	 * @return string Admin URL, or ''.
	 */
	public static function demo_installer_url(): string {
		return class_exists( '\\WbcomDemo\\Admin\\Page' ) ? (string) call_user_func( array( '\\WbcomDemo\\Admin\\Page', 'url' ) ) : '';
	}

	/**
	 * Create a "Jobs" menu with Find Jobs, Companies and Post a Job.
	 *
	 * Opt-in from the wizard. The menu goes to the theme's first menu location
	 * only when that location has no menu yet; an owner's existing menu is
	 * never replaced, they assign this one in Appearance > Menus.
	 *
	 * @since 1.8.3
	 * @return int Menu ID, or 0 when nothing was created.
	 */
	public static function create_jobs_menu(): int {
		$items = array_filter(
			array(
				\WCB\Admin\Pages::get_id( 'jobs_archive_page' ),
				\WCB\Admin\Pages::get_id( 'company_archive_page' ),
				\WCB\Admin\Pages::get_id( 'post_job_page' ),
			),
			static fn( int $id ): bool => $id > 0 && 'publish' === get_post_status( $id )
		);
		if ( array() === $items ) {
			return 0;
		}
		$name = __( 'Jobs', 'wp-career-board' );
		$menu = wp_get_nav_menu_object( $name ) ? 0 : wp_create_nav_menu( $name );
		if ( ! $menu || is_wp_error( $menu ) ) {
			return 0;
		}
		foreach ( array_values( $items ) as $i => $page_id ) {
			wp_update_nav_menu_item(
				(int) $menu,
				0,
				array(
					'menu-item-object'    => 'page',
					'menu-item-object-id' => $page_id,
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
					'menu-item-position'  => $i + 1,
				)
			);
		}
		$location = array_key_first( get_registered_nav_menus() );
		$assigned = (array) get_theme_mod( 'nav_menu_locations', array() );
		if ( null !== $location && empty( $assigned[ $location ] ) ) {
			$assigned[ $location ] = (int) $menu;
			set_theme_mod( 'nav_menu_locations', $assigned );
		}
		return (int) $menu;
	}

	/**
	 * Moved to WCB\Demo\SampleData::own_job_sql().
	 *
	 * @deprecated 1.8.7
	 * @return string
	 */
	public static function own_job_sql(): string {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::own_job_sql()' );
		return SampleData::own_job_sql();
	}

	/**
	 * Moved to WCB\Demo\SampleData::is_sample().
	 *
	 * @deprecated 1.8.7
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_sample_post( int $post_id ): bool {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::is_sample()' );
		return SampleData::is_sample( $post_id );
	}

	/**
	 * Moved to WCB\Demo\SampleData::count_own_published_jobs().
	 *
	 * @deprecated 1.8.7
	 * @return int
	 */
	public static function count_own_published_jobs(): int {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::count_own_published_jobs()' );
		return SampleData::count_own_published_jobs();
	}

	/**
	 * Moved to WCB\Demo\SampleData::present().
	 *
	 * @deprecated 1.8.7
	 * @return bool
	 */
	public static function has_sample_data(): bool {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::present()' );
		return SampleData::present();
	}

	/**
	 * Moved to WCB\Demo\SampleData::remove().
	 *
	 * @deprecated 1.8.7
	 * @return array<string, int|string>
	 */
	public function remove_sample_data(): array {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Demo\SampleData::remove()' );
		return SampleData::remove();
	}
}
