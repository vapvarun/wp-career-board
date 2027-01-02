<?php
/**
 * Plugin singleton — boots all modules, REST routes, blocks, admin, integrations.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * Every frontend block's shortcode tag => block name.
	 *
	 * @since 1.8.3 A constant, so integrations can tell which pages hold a block.
	 */
	public const SHORTCODES = array(
		'wcb_job_listings'          => 'wp-career-board/job-listings',
		'wcb_job_search'            => 'wp-career-board/job-search',
		'wcb_job_search_hero'       => 'wp-career-board/job-search-hero',
		'wcb_job_filters'           => 'wp-career-board/job-filters',
		'wcb_job_form'              => 'wp-career-board/job-form',
		'wcb_job_form_simple'       => 'wp-career-board/job-form-simple',
		'wcb_job_single'            => 'wp-career-board/job-single',
		'wcb_employer_dashboard'    => 'wp-career-board/employer-dashboard',
		'wcb_candidate_dashboard'   => 'wp-career-board/candidate-dashboard',
		'wcb_registration'          => 'wp-career-board/employer-registration',
		'wcb_company_archive'       => 'wp-career-board/company-archive',
		'wcb_company_profile'       => 'wp-career-board/company-profile',
		'wcb_job_stats'             => 'wp-career-board/job-stats',
		'wcb_recent_jobs'           => 'wp-career-board/recent-jobs',
		'wcb_featured_jobs'         => 'wp-career-board/featured-jobs',
		'wcb_similar_companies'     => 'wp-career-board/similar-companies-card',
		'wcb_job_alert_card'        => 'wp-career-board/job-alert-card',
		// Canonical alias for the existing wcb_registration tag. Matches the
		// block name (employer-registration) and the docs. wcb_registration
		// stays registered above as a back-compat tag for sites that already
		// embedded it.
		'wcb_employer_registration' => 'wp-career-board/employer-registration',
	);

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Private constructor — use instance() instead.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {}

	/**
	 * Get or create the singleton instance.
	 *
	 * @since 1.0.0
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Boot the plugin.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function init(): void {
		// Load translations on `init`, not here on `plugins_loaded`. WP 6.7+
		// emits a _doing_it_wrong notice when a textdomain is loaded before the
		// init action; hooking at priority 1 keeps us first without tripping it.
		add_action( 'init', array( $this, 'load_textdomain' ), 1 );

		// WCB\Admin\Settings cache invalidation (U9). The class is resolved by
		// the autoloader (admin/class-settings.php matches the WCB\Admin\*
		// convention); cache flush is wired here because add_action requires
		// WP core to be loaded. deleted_option covers uninstall / reset / any
		// debug tooling that calls delete_option('wcb_settings').
		add_action(
			'updated_option',
			static function ( string $option ): void {
				if ( 'wcb_settings' === $option ) {
					\WCB\Admin\Settings::flush_cache();
				}
			}
		);
		add_action(
			'added_option',
			static function ( string $option ): void {
				if ( 'wcb_settings' === $option ) {
					\WCB\Admin\Settings::flush_cache();
				}
			}
		);
		add_action(
			'deleted_option',
			static function ( string $option ): void {
				if ( 'wcb_settings' === $option ) {
					\WCB\Admin\Settings::flush_cache();
				}
			}
		);

		if ( class_exists( \WCB\Core\Roles::class ) ) {
			add_action( 'init', array( new \WCB\Core\Roles(), 'register' ), 5 );
			add_action( 'admin_bar_menu', array( \WCB\Core\Roles::class, 'moderation_bar_node' ), 80 );
			add_action( \WCB\Core\Roles::REPAIR_HOOK, array( \WCB\Core\Roles::class, 'restore_default_role' ) );
			add_action( 'edit_user_profile', array( \WCB\Core\Roles::class, 'render_member_roles' ) );
			add_action( 'profile_update', array( \WCB\Core\Roles::class, 'save_member_roles' ) );
		}

		// Reserved location terms ('remote', 'other') — runs after the
		// Jobs module registers `wcb_location` on init@10. Idempotent: every
		// pageload re-asserts the terms exist, but `term_exists` short-circuits
		// the insert when they do.
		if ( class_exists( \WCB\Core\Locations::class ) ) {
			add_action( 'init', array( \WCB\Core\Locations::class, 'seed_reserved_terms' ), 20 );
			add_filter( 'map_meta_cap', array( \WCB\Core\Locations::class, 'protect_reserved_terms' ), 10, 4 );
			add_filter( 'wp_update_term_data', array( \WCB\Core\Locations::class, 'keep_reserved_slug' ), 10, 3 );
			add_action( 'set_object_terms', array( \WCB\Core\Locations::class, 'flag_remote_on_terms' ), 10, 4 );
			add_action( 'before_delete_post', array( \WCB\Core\Locations::class, 'forget_company_hq' ) );
			add_filter( 'update_post_metadata', array( \WCB\Core\Locations::class, 'keep_remote_flag' ), 10, 4 );
			add_filter( 'add_post_metadata', array( \WCB\Core\Locations::class, 'keep_remote_flag' ), 10, 4 );
		}

		\WCB\Core\Taxonomy::boot();

		if ( class_exists( \WCB\Core\Abilities::class ) ) {
			$abilities = new \WCB\Core\Abilities();
			add_action( 'wp_abilities_api_categories_init', array( $abilities, 'register_category' ) );
			add_action( 'wp_abilities_api_init', array( $abilities, 'register_abilities' ) );
		}

		$this->boot_modules();

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		// A request signed in with an application password never gets website cookies, not even the one core's
		// wp_update_user() re-issues after a password change: an app key must not become a browser session.
		add_action( 'application_password_did_authenticate', array( \WCB\Auth\AppCredentials::class, 'no_cookies_for_app_keys' ) );
		// Every stored UTC time in a wcb/v1 response goes out as ISO 8601 with offset (Time Standard rule 7).
		add_filter( 'wp_insert_post_data', array( Text::class, 'encode_post_title' ), 10, 3 );
		add_filter( 'pre_get_avatar_data', array( \WCB\Demo\SampleData::class, 'picture' ), 10, 2 );
		add_filter( 'edit_post_title', array( Text::class, 'edit_box_title' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( Text::class, 'quick_edit_title' ) );
		add_filter( 'rest_request_after_callbacks', array( Time::class, 'iso_response_dates' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( ConditionalGet::class, 'after_callbacks' ), 20, 3 );
		Cors::register();
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_action( 'init', array( $this, 'register_shortcodes' ) );
		add_action( 'init', array( $this, 'register_block_templates' ) );
		add_action( 'init', array( $this, 'register_patterns' ) );

		( new \WCB\Core\Widgets\WidgetShortcode() )->boot();

		// Site Health test: registered on every request, not only in wp-admin, so
		// WordPress's weekly background check (WP-Cron) counts it too.
		( new \WCB\Core\TemplateVersionCheck() )->boot();

		// Enum guard for `_wcb_industry`, registered where every write path
		// converges rather than repeated at each of the six call sites.
		\WCB\Core\Industries::boot();

		// Jobs, companies, resumes and boards go live only with a title, from
		// every editor and import, not only the plugin's own forms.
		\WCB\Core\RequiredTitle::boot();

		// A private community (BuddyNext) can put jobs, companies and resumes behind a login.
		\WCB\Core\ContentWall::boot();

		// Candidate files (resumes, generated CVs) live in private storage and
		// download only through the gated handler.
		\WCB\Core\PrivateFiles::boot();
		\WCB\Core\CronRegistry::boot();

		// Generated -rtl stylesheets: on RTL sites, each style of ours switches to
		// its build-generated twin when one exists.
		\WCB\Core\Rtl::boot();

		// A page whose blocks are gone (Pro deactivated) says so instead of rendering blank.
		\WCB\Core\MissingBlockNotice::boot();

		// Text in our blocks is printed as typed.
		\WCB\Core\BlockOutput::boot();
		\WCB\Core\MemberText::boot();

		// Mobile-app credential acquisition (Wbcom App Auth standard).
		// AppAuthorizeAccess keeps core's authorize screen usable — the app's
		// deep-link scheme survives esc_url() there, and a WooCommerce-style
		// wp-admin block is exempted for that one screen. AppConnect wires the
		// one-door-per-site seams (BuddyNext bridge join, reconnect-replaces
		// pruner). Both are harmless no-ops when nothing uses them, and both
		// register unconditionally so plugin activation ORDER cannot matter.
		if ( class_exists( \WCB\Auth\AppAuthorizeAccess::class ) ) {
			( new \WCB\Auth\AppAuthorizeAccess() )->boot();
			( new \WCB\Auth\AppConnect() )->boot();
		}
		add_filter( 'body_class', array( $this, 'add_page_class' ) );
		add_filter( 'template_include', array( $this, 'use_wcb_archive_template' ), 99 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_styles' ) );
		add_action( 'wp_head', array( $this, 'print_container_width_css_var' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_admin_shared_assets' ) );
		add_filter( 'wp_theme_json_data_default', array( $this, 'register_theme_json_defaults' ) );

		// Theme accent auto-bridge — for non-bundle themes only.
		// Reign / BuddyX / BuddyX Pro skip via the bridge's internal allow-list
		// because their dedicated compat CSS files in integrations/ already
		// own the bidirectional token bridge.
		if ( class_exists( \WCB\Core\ThemeAccentBridge::class ) ) {
			( new \WCB\Core\ThemeAccentBridge() )->boot();
		}

		if ( class_exists( \WCB\Admin\SetupWizard::class ) ) {
			( new \WCB\Admin\SetupWizard() )->boot();
		}

		if ( is_admin() ) {
			if ( class_exists( \WCB\Admin\Admin::class ) ) {
				( new \WCB\Admin\Admin() )->boot();
			}
		}

		$this->load_integrations();
		$this->register_cli_commands();
	}

	/**
	 * Boot all feature modules.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function boot_modules(): void {
		$module_classes = array(
			\WCB\Modules\Boards\BoardsModule::class,
			\WCB\Modules\Jobs\JobsModule::class,
			\WCB\Modules\Jobs\JobsMeta::class,
			\WCB\Modules\Jobs\JobsExpiry::class,
			\WCB\Modules\Jobs\DeadlineReminders::class,
			\WCB\Modules\Jobs\FeaturedExpiry::class,
			\WCB\Modules\Jobs\JobViewsRetention::class,
			\WCB\Modules\Employers\EmployersModule::class,
			\WCB\Modules\Candidates\CandidatesModule::class,
			\WCB\Modules\Applications\ApplicationsModule::class,
			\WCB\Modules\Applications\ApplicationsMeta::class,
			\WCB\Modules\Search\SearchModule::class,
			\WCB\Modules\Notifications\NotificationsModule::class,
			\WCB\Modules\Moderation\ModerationModule::class,
			\WCB\Modules\AntiSpam\AntiSpamModule::class,
			\WCB\Modules\Seo\SeoModule::class,
			\WCB\Modules\Seo\RssFeedEnrichment::class,
			\WCB\Modules\Gdpr\GdprModule::class,
			\WCB\Modules\Account\AccountDeletionService::class,
			\WCB\Modules\Account\EmailVerification::class,
			\WCB\Modules\Account\CredentialGuard::class,
		);

		foreach ( $module_classes as $class ) {
			if ( class_exists( $class ) ) {
				( new $class() )->boot();
			}
		}
	}

	/**
	 * Register REST API endpoints.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_rest_routes(): void {
		$endpoint_classes = array(
			\WCB\Api\Endpoints\JobsEndpoint::class,
			\WCB\Api\Endpoints\ApplicationsEndpoint::class,
			\WCB\Api\Endpoints\CandidatesEndpoint::class,
			\WCB\Api\Endpoints\EmployersEndpoint::class,
			\WCB\Api\Endpoints\SearchEndpoint::class,
			\WCB\Api\Endpoints\CompaniesEndpoint::class,
			\WCB\Api\Endpoints\ImportEndpoint::class,
			\WCB\Api\Endpoints\AdminEndpoint::class,
			\WCB\Api\Endpoints\SettingsEndpoint::class,
			\WCB\Api\Endpoints\AccountEndpoint::class,
			\WCB\Api\Endpoints\AccountDeletionEndpoint::class,
			\WCB\Api\Endpoints\MembersEndpoint::class,
			// POST /auth/app-password — the mobile app's first credential.
			// Public by necessity; every guard lives in Auth\AppCredentials.
			\WCB\Api\Endpoints\AuthEndpoint::class,
		);

		foreach ( $endpoint_classes as $class ) {
			if ( class_exists( $class ) ) {
				( new $class() )->register_routes();
			}
		}
	}

	/**
	 * Load the plugin text domain.
	 *
	 * Hooked on `init` (priority 1) rather than called on `plugins_loaded` so
	 * WP 6.7+ does not flag early translation loading.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'wp-career-board', false, dirname( WCB_BASENAME ) . '/languages' );
	}

	/**
	 * Register Gutenberg blocks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_blocks(): void {
		// Shared fetch helper (AbortController timeout) imported uniformly by
		// every Free AND Pro block view module via `import { wcbFetch } from
		// '@wcb/fetch'`. Registered here on init so it joins the script-module
		// import map; each block declares it in its view.asset.php dependencies.
		// Pro consumes this same id — Free is always active, so no duplicate.
		if ( function_exists( 'wp_register_script_module' ) ) {
			wp_register_script_module(
				'@wcb/fetch',
				WCB_URL . 'assets/js/modules/wcb-fetch.js',
				array(),
				WCB_VERSION
			);
			// wcbFetch renews an expired REST nonce through core's rest-nonce
			// admin-ajax action, so it needs that URL on every page it loads on.
			add_filter(
				'script_module_data_@wcb/fetch',
				static fn ( array $data ): array => $data + array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) )
			);
			wp_register_script_module(
				'@wcb/fields',
				WCB_URL . 'assets/js/modules/wcb-fields.js',
				array(),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/hero-search',
				WCB_URL . 'assets/js/modules/wcb-hero-search.js',
				array(),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/ui',
				WCB_URL . 'assets/js/modules/wcb-ui.js',
				array(),
				WCB_VERSION
			);
			// Scripts show stored UTC times in the display timezone, never the browser's.
			add_filter(
				'script_module_data_@wcb/ui',
				static fn ( array $data ): array => $data + array( 'timeZone' => \WCB\Core\Time::js_timezone() )
			);
			wp_register_script_module(
				'@wcb/category-picker',
				WCB_URL . 'assets/js/modules/wcb-category-picker.js',
				array(
					array( 'id' => '@wordpress/interactivity' ),
					array( 'id' => '@wcb/ui' ),
				),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/email-prefs',
				WCB_URL . 'assets/js/modules/wcb-email-prefs.js',
				array(
					array( 'id' => '@wordpress/interactivity' ),
					array( 'id' => '@wcb/fetch' ),
				),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/privacy',
				WCB_URL . 'assets/js/modules/wcb-privacy.js',
				array(
					array( 'id' => '@wordpress/interactivity' ),
					array( 'id' => '@wcb/fetch' ),
					array( 'id' => '@wcb/ui' ),
				),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/job-category-field',
				WCB_URL . 'assets/js/modules/wcb-job-category-field.js',
				array(
					array( 'id' => '@wordpress/interactivity' ),
					array( 'id' => '@wcb/ui' ),
				),
				WCB_VERSION
			);
			wp_register_script_module(
				'@wcb/job-tag-field',
				WCB_URL . 'assets/js/modules/wcb-job-tag-field.js',
				array(
					array( 'id' => '@wordpress/interactivity' ),
					array( 'id' => '@wcb/fetch' ),
				),
				WCB_VERSION
			);
		}

		$blocks = array(
			'job-listings',
			'job-search',
			'job-filters',
			'job-single',
			'job-form',
			'job-form-simple',
			'employer-dashboard',
			'employer-registration',
			'candidate-dashboard',
			'company-profile',
			'company-archive',
			'featured-jobs',
			'recent-jobs',
			'job-stats',
			'job-search-hero',
			'similar-companies-card',
			'job-alert-card',
		);

		// Register tokens stylesheet so blocks can declare it as a dependency.
		// Block style.css references --wcb-* variables that live here; without
		// this, the variables are undefined when WP loads a block's style.css
		// independently (FSE templates, widgets, lazy block-asset loading).
		wp_register_style(
			'wcb-frontend-tokens',
			WCB_URL . 'assets/css/frontend-tokens.css',
			array(),
			WCB_VERSION
		);

		// Same-family UI primitives. Every plugin-rendered customer page uses
		// `.wcb-page`, `.wcb-card`, `.wcb-btn`, `.wcb-input`, `.wcb-badge`,
		// `.wcb-empty-state` — one shared vocabulary so the dashboard, public
		// archives, and Pro forms read as one product. Listed as a dependency
		// when each block's style array is enqueued (see
		// `enqueue_block_style_array()`) so the primitives load before block
		// overrides.
		wp_register_style(
			'wcb-ui',
			WCB_URL . 'assets/css/wcb-ui.css',
			array( 'wcb-frontend-tokens' ),
			WCB_VERSION
		);

		// Job Single and Company Profile in the editor: a picker and the real block.
		wp_register_script( 'wcb-record-block', WCB_URL . 'assets/js/record-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-compose', 'wp-core-data', 'wp-data', 'wp-html-entities', 'wp-server-side-render' ), WCB_VERSION, true );

		wp_register_style( 'wcb-frontend', WCB_URL . 'assets/css/frontend.css', array(), WCB_VERSION );
		wp_register_style( 'wcb-frontend-components', WCB_URL . 'assets/css/frontend-components.css', array( 'wcb-frontend-tokens' ), WCB_VERSION );

		self::register_block_set( 'wp-career-board', WCB_DIR, WCB_URL, 'wcb-', WCB_VERSION, $blocks );
	}

	/**
	 * Register a plugin's blocks with the shared token and UI stylesheets.
	 *
	 * Free and Pro both call this, so a block registers the same way whichever
	 * plugin ships it. Block assets carry the plugin version so every release
	 * busts browser and CDN caches; asset.php files hold dependencies only.
	 *
	 * @since 1.8.2
	 * @param string   $block_namespace Block namespace, e.g. 'wp-career-board' or 'wcb'.
	 * @param string   $dir             Plugin directory with a trailing slash.
	 * @param string   $url             Plugin URL with a trailing slash.
	 * @param string   $handle_prefix   Prefix for the per-file style handles.
	 * @param string   $version         Plugin version stamped on block assets.
	 * @param string[] $blocks          Block folder names under blocks/.
	 * @return void
	 */
	public static function register_block_set( string $block_namespace, string $dir, string $url, string $handle_prefix, string $version, array $blocks ): void {
		add_filter(
			'block_type_metadata',
			static function ( array $metadata ) use ( $block_namespace, $version ): array {
				if ( str_starts_with( (string) ( $metadata['name'] ?? '' ), $block_namespace . '/' ) ) {
					$metadata['version'] = $version;
				}
				return $metadata;
			}
		);

		foreach ( $blocks as $block ) {
			$block_dir = $dir . 'blocks/' . $block;
			if ( ! is_dir( $block_dir ) ) {
				continue;
			}
			register_block_type_from_metadata( $block_dir );
			$block_name = $block_namespace . '/' . $block;
			wp_enqueue_block_style( $block_name, array( 'handle' => 'wcb-frontend-tokens' ) );
			wp_enqueue_block_style( $block_name, array( 'handle' => 'wcb-ui' ) );
			if ( is_admin() ) { // The editor shows the real block: it needs the page styles enqueue_frontend_styles() adds on the site.
				wp_enqueue_block_style( $block_name, array( 'handle' => 'wcb-frontend' ) );
				wp_enqueue_block_style( $block_name, array( 'handle' => 'wcb-frontend-components' ) );
			}
			self::enqueue_block_style_array( $block_name, $block_dir, $url . 'blocks/' . $block . '/', $handle_prefix . $block . '-style-', $version );
		}
	}

	/**
	 * Enqueue every entry of a block.json `style[]` array as its own block-style handle.
	 *
	 * WP's lazy block-asset loader only auto-enqueues the first entry of a
	 * multi-file `style[]` array reliably; subsequent entries register but
	 * never reach the page when the block renders (observed on WP 6.9 with
	 * the dashboard blocks that ship `style.css` + four `styles/*.css`
	 * partials). Explicitly registering and attaching each file via
	 * `wp_enqueue_block_style` makes every declared stylesheet land
	 * whenever the block appears in a post. An entry without `file:` is a
	 * registered handle, such as another block's stylesheet this one builds
	 * on, and is attached as it is.
	 *
	 * @since 1.2.0
	 * @since 1.8.2 Static, shared with Pro; accepts handle entries.
	 * @param string $block_name    Fully-qualified block name (namespace/slug).
	 * @param string $block_dir     Absolute path to the block directory.
	 * @param string $block_url     Block directory URL with a trailing slash.
	 * @param string $handle_stem   Handle prefix; the entry index is appended.
	 * @param string $version       Version for the registered files.
	 * @return void
	 */
	private static function enqueue_block_style_array( string $block_name, string $block_dir, string $block_url, string $handle_stem, string $version ): void {
		$data = wp_json_file_decode( $block_dir . '/block.json', array( 'associative' => true ) );
		if ( ! is_array( $data ) || empty( $data['style'] ) || ! is_array( $data['style'] ) ) {
			return;
		}
		foreach ( $data['style'] as $index => $entry ) {
			$entry = (string) $entry;
			if ( ! str_starts_with( $entry, 'file:' ) ) {
				wp_enqueue_block_style( $block_name, array( 'handle' => $entry ) );
				continue;
			}
			$relative = ltrim( (string) preg_replace( '#^file:\./?#', '', $entry ), '/' );
			if ( '' === $relative ) {
				continue;
			}
			$handle = $handle_stem . (int) $index;
			wp_register_style( $handle, $block_url . $relative, array( 'wcb-frontend-tokens', 'wcb-ui' ), $version );
			wp_enqueue_block_style( $block_name, array( 'handle' => $handle ) );
		}
	}

	/**
	 * Archive templates for block themes.
	 *
	 * On a classic or hybrid theme the jobs and companies archives use the PHP
	 * templates in templates/. A block theme renders its own canvas instead, and
	 * its generic archive.html printed a blog-style loop of full job posts under
	 * "Archives: Jobs" (Basecamp 10348287376). A theme file with the same slug
	 * (archive-wcb_job.html) still takes priority over these.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function register_block_templates(): void {
		if ( ! function_exists( 'register_block_template' ) || ! \WCB\Core\TemplateOverride::block_theme() ) {
			return;
		}

		// Start from the theme's own page.html so the archive gets exactly the
		// spacing and chrome of the Find Jobs / Companies pages on that theme.
		// Its post title and featured image go: on an archive they would print
		// the first job's.
		$page   = get_block_template( get_stylesheet() . '//page' );
		$canvas = $page && str_contains( $page->content, '<!-- wp:post-content' )
			? (string) preg_replace( '#<!-- wp:post-(?:title|featured-image)\b[^>]*/-->#', '', $page->content )
			: '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
				. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group"><!-- wp:post-content /--></main><!-- /wp:group -->'
				. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';

		$archives = array(
			'archive-wcb_job'     => array( __( 'Job Archive', 'wp-career-board' ), '<!-- wp:wp-career-board/job-listings {"showHeading":true} /-->' ),
			'archive-wcb_company' => array( __( 'Company Archive', 'wp-career-board' ), '<!-- wp:wp-career-board/company-archive /-->' ),
		);

		// Job taxonomy archives show the listing scoped to the term; the scoping
		// itself is JobSearch::from_url(), which runs on any theme.
		$taxonomy_titles = array(
			'wcb_category'   => __( 'Job Category Archive', 'wp-career-board' ),
			'wcb_job_type'   => __( 'Job Type Archive', 'wp-career-board' ),
			'wcb_tag'        => __( 'Job Tag Archive', 'wp-career-board' ),
			'wcb_location'   => __( 'Job Location Archive', 'wp-career-board' ),
			'wcb_experience' => __( 'Experience Level Archive', 'wp-career-board' ),
		);
		foreach ( $taxonomy_titles as $taxonomy => $title ) {
			$archives[ 'taxonomy-' . $taxonomy ] = array( $title, '<!-- wp:wp-career-board/job-listings {"showHeading":true} /-->' );
		}

		// The block goes where post-content was, inside a group with the same
		// attributes and classes, so it keeps that wrapper's padding and width.
		preg_match( '#<!-- wp:post-content\b\s*(\{.*?\})?\s*/-->#', $canvas, $match );
		$attrs              = isset( $match[1] ) ? (array) json_decode( $match[1], true ) : array();
		$attrs['className'] = 'entry-content wp-block-post-content';
		$classes            = 'wp-block-group entry-content wp-block-post-content' . ( empty( $attrs['align'] ) ? '' : ' align' . $attrs['align'] );

		foreach ( $archives as $slug => list( $title, $block ) ) {
			$wrapped = '<!-- wp:group ' . wp_json_encode( $attrs ) . ' --><div class="' . esc_attr( $classes ) . '">' . $block . '</div><!-- /wp:group -->';
			register_block_template(
				'wp-career-board//' . $slug,
				array(
					'title'   => $title,
					'content' => (string) preg_replace( '#<!-- wp:post-content\b[^>]*/-->#', $wrapped, $canvas, 1 ),
				)
			);
		}
	}

	/**
	 * Register shortcodes that render Gutenberg blocks.
	 *
	 * Provides fallback for sites with the classic editor or page builders
	 * that cannot insert blocks directly.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_shortcodes(): void {
		/*
		 * Every frontend block also ships as a shortcode so site owners can
		 * drop it into Elementor / Beaver / Bricks / Divi / Visual Composer /
		 * classic editor without leaving the page-builder surface they
		 * already know. Attributes pass through verbatim with numeric +
		 * boolean string-coercion so block.json type checks still validate.
		 * Example:
		 *   [wcb_job_listings boardId="42" perPage="20" showFilters="true"]
		 */
		$shortcodes = self::SHORTCODES;

		// WordPress's shortcode parser lowercases attribute keys (jobId →
		// jobid), but block.json schemas use camelCase. Without remapping,
		// the block sees no value and renders the empty-state branch. This
		// table covers every camelCase attr the bundled blocks declare so
		// site owners can write [wcb_job_single jobId="123"] and get the
		// same render as the Gutenberg block. Addons can extend it via
		// the `wcb_shortcode_attr_aliases` filter.
		$camel_aliases = array(
			'jobid'              => 'jobId',
			'boardid'            => 'boardId',
			'companyid'          => 'companyId',
			'resumeid'           => 'resumeId',
			'authorid'           => 'authorId',
			'savedby'            => 'savedBy',
			'perpage'            => 'perPage',
			'orderby'            => 'orderBy',
			'showfilters'        => 'showFilters',
			'showlocation'       => 'showLocation',
			'showtype'           => 'showType',
			'showcategory'       => 'showCategory',
			'showjobcount'       => 'showJobCount',
			'showskills'         => 'showSkills',
			'showjobs'           => 'showJobs',
			'showcandidates'     => 'showCandidates',
			'showcompanies'      => 'showCompanies',
			'showcategoryfilter' => 'showCategoryFilter',
			'showjobtypefilter'  => 'showJobTypeFilter',
			'showlocationfilter' => 'showLocationFilter',
			'showviewall'        => 'showViewAll',
			'viewallurl'         => 'viewAllUrl',
			'buttonlabel'        => 'buttonLabel',
			'metafilter'         => 'metaFilter',
			'submitlabel'        => 'submitLabel',
			'successmessage'     => 'successMessage',
			'bgimage'            => 'bgImage',
			'subheadline'        => 'subHeadline',
			'centerlat'          => 'centerLat',
			'centerlng'          => 'centerLng',
		);
		/**
		 * Filter the snake/lowercase → camelCase attribute alias map used
		 * by every Free shortcode wrapper.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string,string> $camel_aliases Lowercase → camelCase map.
		 */
		$camel_aliases = (array) apply_filters( 'wcb_shortcode_attr_aliases', $camel_aliases );

		foreach ( $shortcodes as $tag => $block_name ) {
			add_shortcode(
				$tag,
				static function ( $atts ) use ( $block_name, $camel_aliases ): string {
					/*
					 * Forward shortcode attributes to the block as JSON.
					 * Lets page builders / classic editors / any shortcode
					 * host scope a block via attributes. Example:
					 *   [wcb_job_listings boardId="42" perPage="20" showFilters="true"]
					 * metaFilter="key:value" is an integrator extension point:
					 * the key must be registered via the wcb_jobs_allowed_meta_filters
					 * filter, otherwise it is dropped. Empty by default to block
					 * arbitrary-meta probes.
					 */
					$attrs_json = '';
					if ( ! empty( $atts ) ) {
						// Shortcode attribute names arrive lowercased; map each to the
						// block's own camelCase attribute, so a new block attribute
						// works in its shortcode without a hand-kept alias.
						$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $block_name );
						$by_lower   = array();
						foreach ( array_keys( (array) ( $block_type->attributes ?? array() ) ) as $attr ) {
							$by_lower[ strtolower( (string) $attr ) ] = (string) $attr;
						}
						$cast = array();
						foreach ( (array) $atts as $key => $value ) {
							if ( ! is_string( $key ) ) {
								continue;
							}
							$key = $camel_aliases[ $key ] ?? $by_lower[ $key ] ?? $key;
							// Auto-cast numeric and boolean strings so block.json type checks pass.
							if ( is_numeric( $value ) && (string) (int) $value === (string) $value ) {
								$cast[ $key ] = (int) $value;
							} elseif ( 'true' === $value || 'false' === $value ) {
								$cast[ $key ] = ( 'true' === $value );
							} else {
								$cast[ $key ] = (string) $value;
							}
						}
						if ( ! empty( $cast ) ) {
							$attrs_json = ' ' . wp_json_encode( $cast );
						}
					}
					return do_blocks( '<!-- wp:' . $block_name . $attrs_json . ' /-->' );
				}
			);
		}
	}

	/**
	 * Register Gutenberg block patterns for the inserter.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_patterns(): void {
		register_block_pattern_category(
			'wp-career-board',
			array( 'label' => __( 'WP Career Board', 'wp-career-board' ) )
		);

		$patterns = array(
			array(
				'name'        => 'wp-career-board/job-board',
				'title'       => __( 'Full Job Board', 'wp-career-board' ),
				'description' => __( 'Search bar, filters, and job listings grid  -  the complete job board page.', 'wp-career-board' ),
				'categories'  => array( 'wp-career-board' ),
				// job-filters is deliberately not provisioned alongside job-listings.
				// job-listings renders its own filter panel (showFilters defaults true)
				// covering the same taxonomies plus job board and a salary range, client
				// side and without a page reload. Stacking both gave every new site two
				// sets of the same controls backed by two mechanisms that never synced:
				// the top bar navigates by query string, the panel keeps Interactivity
				// state, so each showed filters the other did not have applied.
				// job-filters stays available for pages that place job-listings with
				// showFilters off.
				'content'     => '<!-- wp:heading {"level":1,"className":"wcb-page-heading"} --><h1 class="wp-block-heading wcb-page-heading">' . esc_html__( 'Find Jobs', 'wp-career-board' ) . '</h1><!-- /wp:heading --><!-- wp:wp-career-board/job-search /--><!-- wp:wp-career-board/job-listings /-->',
			),
			array(
				'name'        => 'wp-career-board/post-a-job',
				'title'       => __( 'Post a Job Form', 'wp-career-board' ),
				'description' => __( 'Multi-step job posting form for employers.', 'wp-career-board' ),
				'categories'  => array( 'wp-career-board' ),
				'content'     => '<!-- wp:wp-career-board/job-form /-->',
			),
			array(
				'name'        => 'wp-career-board/employer-dashboard',
				'title'       => __( 'Employer dashboard', 'wp-career-board' ),
				'description' => __( 'Tabbed dashboard for employers to manage jobs and applications.', 'wp-career-board' ),
				'categories'  => array( 'wp-career-board' ),
				'content'     => '<!-- wp:wp-career-board/employer-dashboard /-->',
			),
			array(
				'name'        => 'wp-career-board/candidate-dashboard',
				'title'       => __( 'Candidate Dashboard', 'wp-career-board' ),
				'description' => __( 'Tabbed dashboard for candidates to track applications and saved jobs.', 'wp-career-board' ),
				'categories'  => array( 'wp-career-board' ),
				'content'     => '<!-- wp:wp-career-board/candidate-dashboard /-->',
			),
			array(
				'name'        => 'wp-career-board/company-directory',
				'title'       => __( 'Company Directory', 'wp-career-board' ),
				'description' => __( 'Interactive grid of employer company profiles with industry and size filters.', 'wp-career-board' ),
				'categories'  => array( 'wp-career-board' ),
				'content'     => '<!-- wp:wp-career-board/company-archive /-->',
			),
		);

		foreach ( $patterns as $pattern ) {
			register_block_pattern( $pattern['name'], $pattern );
		}
	}

	/**
	 * Add WCB body classes on every page the plugin owns the layout of.
	 *
	 * Adds `wcb-page` (signal: this page is plugin-controlled) and
	 * `wcb-page-fullwidth` (signal: theme content-area constraints should
	 * be ignored in favour of the canonical `.wcb-archive-shell`). Both
	 * decisions flow from the single shared {@see resolve_page_context()}
	 * helper so this method, the template router, and any future consumer
	 * stay in sync.
	 *
	 * @since 1.0.0
	 * @param string[] $classes Existing body classes.
	 * @return string[]
	 */
	public function add_page_class( array $classes ): array {
		$context = $this->resolve_page_context();
		if ( ! $context['is_wcb_page'] ) {
			return $classes;
		}

		$classes[] = 'wcb-page';
		if ( $context['fullwidth'] ) {
			$classes[] = 'wcb-page-fullwidth';
		}
		return $classes;
	}

	/**
	 * Resolve the WCB context for the current request.
	 *
	 * Single source of truth shared by `add_page_class()` and
	 * `use_wcb_archive_template()`. Returns:
	 *
	 *   - `is_wcb_page` (bool) — whether the page is plugin-controlled
	 *   - `fullwidth`   (bool) — whether the canonical container should apply
	 *   - `mode`        (string) — 'archive' | 'page' | 'embed'
	 *   - `post_type`   (string) — for archive mode, the queried post type
	 *
	 * The `wcb_apply_page_class` filter still fires here so existing opt-out
	 * customisations keep working.
	 *
	 * @since 1.1.0
	 * @return array{is_wcb_page: bool, fullwidth: bool, mode: string, post_type: string}
	 */
	private function resolve_page_context(): array {
		$default = array(
			'is_wcb_page' => false,
			'fullwidth'   => false,
			'mode'        => 'embed',
			'post_type'   => '',
		);

		// Post-type archives — always WCB-controlled and full-width.
		if ( is_post_type_archive( array( 'wcb_company', 'wcb_job', 'wcb_resume' ) ) ) {
			$pt = '';
			foreach ( array( 'wcb_company', 'wcb_job', 'wcb_resume' ) as $candidate ) {
				if ( is_post_type_archive( $candidate ) ) {
					$pt = $candidate;
					break;
				}
			}
			return array(
				'is_wcb_page' => true,
				'fullwidth'   => true,
				'mode'        => 'archive',
				'post_type'   => $pt,
			);
		}

		// Singular pages — three detection paths in order of cost.
		if ( ! is_singular( 'page' ) ) {
			return $default;
		}
		global $post;
		if ( ! ( $post instanceof \WP_Post ) ) {
			return $default;
		}

		$is_wcb_page = false;

		// Path 1 — explicit Settings mapping (cheapest).
		$mapped_keys = \WCB\Admin\Pages::known_keys();
		$mapped_ids  = array();
		foreach ( $mapped_keys as $key ) {
			$id = \WCB\Admin\Settings::int( $key, 0 );
			if ( $id > 0 ) {
				$mapped_ids[] = $id;
			}
		}
		$mapped_ids = (array) apply_filters( 'wcb_app_page_ids', $mapped_ids );
		if ( in_array( $post->ID, $mapped_ids, true ) ) {
			$is_wcb_page = true;
		}

		// Path 2 — block detection.
		if ( ! $is_wcb_page ) {
			foreach ( $this->wcb_block_names() as $block_name ) {
				if ( has_block( $block_name, $post ) ) {
					$is_wcb_page = true;
					break;
				}
			}
		}

		// Path 3 — the same app blocks placed as shortcodes. Free tags come
		// from SHORTCODES (aliases included); Pro's wcb/<slug> blocks ship as
		// wcbp_<slug>. A display-block shortcode keeps the theme template.
		if ( ! $is_wcb_page ) {
			$app_blocks = $this->wcb_block_names();
			$tags       = array_keys( array_intersect( self::SHORTCODES, $app_blocks ) );
			foreach ( $app_blocks as $block_name ) {
				if ( str_starts_with( $block_name, 'wcb/' ) ) {
					$tags[] = 'wcbp_' . str_replace( '-', '_', substr( $block_name, 4 ) );
				}
			}
			foreach ( $tags as $tag ) {
				if ( has_shortcode( (string) $post->post_content, $tag ) ) {
					$is_wcb_page = true;
					break;
				}
			}
		}

		/**
		 * Opt-out filter — returning false skips both the wcb-page body class
		 * AND the plugin page template, returning theme-default rendering.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $is_wcb_page Whether the page is plugin-controlled.
		 * @param int  $page_id     Current queried page ID.
		 */
		$is_wcb_page = (bool) apply_filters( 'wcb_apply_page_class', $is_wcb_page, $post->ID );

		return array(
			'is_wcb_page' => $is_wcb_page,
			'fullwidth'   => $is_wcb_page,
			'mode'        => $is_wcb_page ? 'page' : 'embed',
			'post_type'   => '',
		);
	}

	/**
	 * App blocks that give a page the plugin's full-width template — Free + Pro.
	 *
	 * Only app surfaces: dashboards, forms, registration, job listings, the
	 * company archive / profile and the resume archive. Display blocks
	 * (recent / featured jobs, job search, search hero, featured candidates
	 * and companies) are left out on purpose so a page that only shows one
	 * keeps the theme's template and layout. Filterable via
	 * `wcb_fullwidth_block_names`.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	private function wcb_block_names(): array {
		/**
		 * Filter the list of WCB block names that trigger the plugin's
		 * full-width page template + body class.
		 *
		 * Pro adds its app blocks (resume forms, maps, application kanban,
		 * My Applications, job alerts) through this filter. Add a display
		 * block here to opt it into the plugin template.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $blocks Block names (namespace/slug).
		 */
		return (array) apply_filters(
			'wcb_fullwidth_block_names',
			array(
				'wp-career-board/employer-dashboard',
				'wp-career-board/candidate-dashboard',
				'wp-career-board/job-form',
				'wp-career-board/job-form-simple',
				'wp-career-board/employer-registration',
				'wp-career-board/job-listings',
				'wp-career-board/company-archive',
				'wp-career-board/company-profile',
				'wcb/resume-archive',
				'wcb/employer-dashboard',
				'wcb/candidate-dashboard',
				'wcb/job-listings',
				'wcb/company-archive',
				'wcb/company-profile',
			)
		);
	}

	/**
	 * Inject WCB color/typography/spacing tokens into the WordPress defaults layer.
	 *
	 * Block themes can override any wcb-* slug in their own theme.json; classic
	 * themes can override --wcb-* custom properties in :root. The hardcoded
	 * fallbacks in frontend.css bridge layer mean the plugin always renders
	 * correctly even when theme.json merging hasn't run (e.g. classic themes).
	 *
	 * @since 1.0.0
	 * @param \WP_Theme_JSON_Data $theme_json Defaults-layer JSON data object.
	 * @return \WP_Theme_JSON_Data
	 */
	public function register_theme_json_defaults( \WP_Theme_JSON_Data $theme_json ): \WP_Theme_JSON_Data {
		$data = wp_json_file_decode( WCB_DIR . 'theme.json', array( 'associative' => true ) );
		if ( is_array( $data ) ) {
			$theme_json->update_with( $data );
		}
		return $theme_json;
	}

	/**
	 * Print the canonical container width as a CSS custom property in <head>.
	 *
	 * The frontend stylesheet reads `--wcb-container-max-width` everywhere it
	 * needs the canonical container width (archive shells, full-width
	 * dashboard / form pages, etc.). Surfacing the value as a CSS variable
	 * means a site owner / Pro / theme integration can override the entire
	 * layout system in one place — either through:
	 *
	 *   - Settings > Career Board > Advanced > Content Width (px), stored as
	 *     `wcb_settings.container_max_width`,
	 *   - the `wcb_container_max_width` PHP filter (this method), or
	 *   - a `<style>` block in the active theme that overrides the variable.
	 *
	 * Default: 0, meaning the theme's own content width, or 1280 px when the
	 * theme publishes none. Min: 720, max: 1920 (clamped to keep layouts sane).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function print_container_width_css_var(): void {
		// Resolution order:
		//   1. `wcb_container_max_width` filter (developer override)
		//   2. wcb_settings.container_max_width (admin UI)
		//   3. Theme `theme.json` wideSize / contentSize (if a px / rem
		//      value is declared by the active theme)
		//   4. Default: 1280 px
		//
		// The theme value is consulted before the default so block themes
		// that already publish a content-width contract (Twenty Twenty-Four,
		// Twenty Twenty-Three, etc.) see their value honoured. Plugin
		// settings + filter sit ABOVE the theme value because customers may
		// have explicitly tuned the WCB layout.
		$setting_value   = \WCB\Admin\Settings::int( 'container_max_width', 0 );
		$theme_value     = $this->resolve_theme_content_width();
		$default_pixels  = 1280;
		$resolved_pixels = $setting_value > 0
			? $setting_value
			: ( $theme_value > 0 ? $theme_value : $default_pixels );

		/**
		 * Filter the canonical WCB container max-width (in pixels).
		 *
		 * Developers can wrap this filter to set a per-site, per-theme, or
		 * per-page width — the value flows down into every WCB block via
		 * `--wcb-container-max-width` so the entire layout system shifts in
		 * one filter call.
		 *
		 * @since 1.1.0
		 *
		 * @param int $width Canonical container width in pixels.
		 */
		$width = (int) apply_filters( 'wcb_container_max_width', $resolved_pixels );
		$width = max( 720, min( 1920, $width ) );

		printf(
			'<style id="wcb-container-width">:root{--wcb-container-max-width:%dpx;}</style>',
			(int) $width
		);
	}

	/**
	 * Read the active theme's content-width contract from theme.json.
	 *
	 * Returns the wideSize value (preferred) or falls back to contentSize.
	 * Px values are returned as integers; rem values are converted at 16 px
	 * per rem. Returns 0 when the theme doesn't publish a layout contract.
	 *
	 * @since 1.1.0
	 * @return int Content width in pixels, or 0 if not declared.
	 */
	private function resolve_theme_content_width(): int {
		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return 0;
		}
		$layout = wp_get_global_settings( array( 'layout' ) );
		if ( ! is_array( $layout ) ) {
			return 0;
		}
		$candidate = '';
		if ( ! empty( $layout['wideSize'] ) && is_string( $layout['wideSize'] ) ) {
			$candidate = $layout['wideSize'];
		} elseif ( ! empty( $layout['contentSize'] ) && is_string( $layout['contentSize'] ) ) {
			$candidate = $layout['contentSize'];
		}
		if ( '' === $candidate ) {
			return 0;
		}
		if ( preg_match( '/^(\d+(?:\.\d+)?)px$/i', $candidate, $m ) ) {
			return (int) round( (float) $m[1] );
		}
		if ( preg_match( '/^(\d+(?:\.\d+)?)rem$/i', $candidate, $m ) ) {
			return (int) round( (float) $m[1] * 16.0 );
		}
		return 0;
	}

	/**
	 * Override the theme's archive template for our post types.
	 *
	 * Most themes ship `archive.php` that assumes the page has a sidebar
	 * widget area, which collapses our Companies / Jobs grid to a ~600 px
	 * column on otherwise wide viewports (Astra, Storefront, OceanWP, T23,
	 * etc.). Routing those archives through our plugin-shipped templates
	 * lets us render the block at full content width while still wrapping
	 * the page in the theme's `get_header()` / `get_footer()` so brand /
	 * navigation / footer remain consistent.
	 *
	 * Filter priority 99 so theme overrides via lower priorities still win.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed  $template Theme-resolved template path.
	 * @return mixed Plugin-shipped template path or original.
	 */
	public function use_wcb_archive_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		// A block theme renders its own template; see TemplateOverride::block_theme().
		if ( \WCB\Core\TemplateOverride::block_theme() ) {
			return $template;
		}

		$context = $this->resolve_page_context();
		if ( ! $context['is_wcb_page'] ) {
			return $template;
		}

		if ( 'archive' === $context['mode'] && '' !== $context['post_type'] ) {
			$candidate = WCB_DIR . 'templates/archive-' . $context['post_type'] . '.php';
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		if ( 'page' === $context['mode'] ) {
			$candidate = WCB_DIR . 'templates/page-wcb-fullwidth.php';
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return $template;
	}

	/**
	 * Enqueue global frontend stylesheet — only on pages that contain a WCB block.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function enqueue_frontend_styles(): void {
		if ( ! $this->current_page_has_wcb_block() ) {
			return;
		}
		// Registered in register_blocks().
		wp_enqueue_style( 'wcb-frontend' );
		wp_enqueue_style( 'wcb-frontend-tokens' );
		wp_enqueue_style( 'wcb-frontend-components' );

		self::enqueue_editor_assets();

		$this->register_confirm_modal_assets();

		wp_enqueue_script(
			'lucide',
			WCB_URL . 'assets/js/vendor/lucide.min.js',
			array(),
			'0.460.0',
			true
		);

		wp_enqueue_script(
			'wcb-frontend-icons',
			WCB_URL . 'assets/js/admin/icons.js',
			array( 'lucide' ),
			WCB_VERSION,
			true
		);
	}

	/**
	 * Translations for Editor.js's own UI (block menu, tool names, popovers).
	 *
	 * Editor.js ships English and only translates what it is handed through
	 * its i18n option; keys mirror its 2.30 dictionary and the bundled tools.
	 *
	 * @since 1.8.2
	 * @return array<string, mixed>
	 */
	public static function editor_i18n(): array {
		return array(
			'ui'         => array(
				'blockTunes'    => array(
					'toggler' => array(
						'Click to tune'   => __( 'Click to tune', 'wp-career-board' ),
						'or drag to move' => __( 'or drag to move', 'wp-career-board' ),
					),
				),
				'inlineToolbar' => array(
					'converter' => array(
						'Convert to' => __( 'Convert to', 'wp-career-board' ),
					),
				),
				'toolbar'       => array(
					'toolbox' => array(
						'Add' => __( 'Add', 'wp-career-board' ),
					),
				),
				'popover'       => array(
					'Filter'        => __( 'Filter', 'wp-career-board' ),
					'Nothing found' => __( 'Nothing found', 'wp-career-board' ),
					'Convert to'    => __( 'Convert to', 'wp-career-board' ),
				),
			),
			'toolNames'  => array(
				'Text'       => __( 'Text', 'wp-career-board' ),
				'Heading'    => __( 'Heading', 'wp-career-board' ),
				'List'       => __( 'List', 'wp-career-board' ),
				'Quote'      => __( 'Quote', 'wp-career-board' ),
				'Delimiter'  => __( 'Delimiter', 'wp-career-board' ),
				'Marker'     => __( 'Marker', 'wp-career-board' ),
				'InlineCode' => __( 'Inline code', 'wp-career-board' ),
				'Link'       => __( 'Link', 'wp-career-board' ),
				'Bold'       => __( 'Bold', 'wp-career-board' ),
				'Italic'     => __( 'Italic', 'wp-career-board' ),
			),
			'tools'      => array(
				'link' => array(
					'Add a link' => __( 'Add a link', 'wp-career-board' ),
				),
				'list' => array(
					'Ordered'   => __( 'Numbered', 'wp-career-board' ),
					'Unordered' => __( 'Bulleted', 'wp-career-board' ),
				),
				'stub' => array(
					'The block can not be displayed correctly.' => __( 'This block cannot be displayed correctly.', 'wp-career-board' ),
				),
			),
			'blockTunes' => array(
				'delete'   => array(
					'Delete'          => __( 'Delete', 'wp-career-board' ),
					'Click to delete' => __( 'Click to delete', 'wp-career-board' ),
				),
				'moveUp'   => array(
					'Move up' => __( 'Move up', 'wp-career-board' ),
				),
				'moveDown' => array(
					'Move down' => __( 'Move down', 'wp-career-board' ),
				),
			),
		);
	}

	/**
	 * Enqueue the rich-text editor stack — Editor.js core, the supported tool
	 * bundles, our editor CSS, and the WCB bootstrap that initialises them on
	 * any `.wcb-editor` element.
	 *
	 * Vendor bundles are pinned to the same versions used in Learnomy
	 * (assets/js/vendor/editorjs/) so the rich-text experience is identical
	 * across the Wbcom plugin family. Only the tool subset relevant to a job
	 * description is shipped — header, list, quote, marker, inline-code,
	 * delimiter — to keep the page weight under ~290KB.
	 *
	 * Public so the wcb_job admin edit screen loads the same stack.
	 *
	 * @since 1.1.0
	 * @since 1.8.2 Public static, shared with the admin job editor.
	 * @return void
	 */
	public static function enqueue_editor_assets(): void {
		$vendor = WCB_URL . 'assets/js/vendor/editorjs/';

		wp_enqueue_script( 'editorjs', $vendor . 'editor.umd.js', array(), '2.30.8', true );

		$tools = array(
			'editorjs-header'      => 'header.umd.js',
			'editorjs-list'        => 'list.umd.js',
			'editorjs-quote'       => 'quote.umd.js',
			'editorjs-marker'      => 'marker.umd.js',
			'editorjs-inline-code' => 'inline-code.umd.js',
			'editorjs-delimiter'   => 'delimiter.umd.js',
		);
		foreach ( $tools as $handle => $file ) {
			wp_enqueue_script( $handle, $vendor . $file, array( 'editorjs' ), WCB_VERSION, true );
		}

		wp_enqueue_style(
			'wcb-editor',
			WCB_URL . 'assets/css/wcb-editor.css',
			array( 'wcb-frontend-tokens' ),
			WCB_VERSION
		);

		wp_enqueue_script(
			'wcb-editor',
			WCB_URL . 'assets/js/wcb-editor.js',
			array_merge( array( 'editorjs' ), array_keys( $tools ) ),
			WCB_VERSION,
			true
		);
		wp_localize_script( 'wcb-editor', 'wcbEditorI18n', self::editor_i18n() );
	}

	/**
	 * Register the shared confirm-modal style and script.
	 *
	 * Idempotent. The style depends on wcb-frontend-tokens when those are
	 * registered (frontend); on admin pages where tokens are absent, the
	 * dependency is dropped and the CSS falls back to its built-in defaults.
	 * The Pro field-builder enqueues this on admin_enqueue_scripts, which is
	 * why the registration must run on both hooks.
	 *
	 * @since 1.1.1
	 * @return void
	 */
	public function register_confirm_modal_assets(): void {
		if ( wp_script_is( 'wcb-confirm-modal', 'registered' ) ) {
			return;
		}

		$style_deps = wp_style_is( 'wcb-frontend-tokens', 'registered' )
			? array( 'wcb-frontend-tokens' )
			: array();

		wp_register_style(
			'wcb-confirm-modal',
			WCB_URL . 'assets/css/wcb-confirm-modal.css',
			$style_deps,
			WCB_VERSION
		);

		wp_register_script(
			'wcb-confirm-modal',
			WCB_URL . 'assets/js/wcb-confirm-modal.js',
			array(),
			WCB_VERSION,
			true
		);

		wp_localize_script(
			'wcb-confirm-modal',
			'wcbConfirmI18n',
			array(
				'confirm' => __( 'Confirm', 'wp-career-board' ),
				'cancel'  => __( 'Cancel', 'wp-career-board' ),
			)
		);
	}

	/**
	 * Register shared assets that admin-side modules may depend on.
	 *
	 * Hooked early so consumers (e.g. the Pro field-builder) can declare
	 * wcb-confirm-modal as a dependency without WP printing a "doing it
	 * wrong" notice.
	 *
	 * @since 1.1.1
	 * @return void
	 */
	public function register_admin_shared_assets(): void {
		$this->register_confirm_modal_assets();
	}

	/**
	 * Return true when the current request needs WCB frontend assets.
	 *
	 * Matches: pages containing a WCB block, WCB CPT archives, and WCB CPT singles.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	private function current_page_has_wcb_block(): bool {
		// WCB post-type archives and singles always need styles.
		$wcb_types = array( 'wcb_job', 'wcb_application', 'wcb_company', 'wcb_resume' );
		if ( is_post_type_archive( $wcb_types ) || is_singular( $wcb_types ) ) {
			return true;
		}

		// WCB taxonomy archives.
		$wcb_taxes = array( 'wcb_category', 'wcb_job_type', 'wcb_tag', 'wcb_location', 'wcb_experience' );
		if ( is_tax( $wcb_taxes ) ) {
			return true;
		}

		// Page-level detection - block markup OR shortcode form. The shortcode
		// path matters because page builders, classic editors, Elementor, and
		// Bricks emit `[wcb_*]` rather than block comments; without it those
		// pages render without frontend-components.css and the load-more
		// button, empty states, and sort selects fall back to browser default.
		global $post;
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$content = (string) $post->post_content;
		if ( has_block( 'wp-career-board/', $post )
			|| str_contains( $content, '<!-- wp:wp-career-board/' )
			|| str_contains( $content, '<!-- wp:wcb/' ) ) {
			return true;
		}
		// Mirrors resolve_page_context() shortcode-prefix path so the two
		// detectors stay in lockstep. Filter is the documented extension hook.
		$shortcode_prefixes = (array) apply_filters( 'wcb_search_active_shortcodes', array( 'wcb_', 'wcbp_' ) );
		foreach ( $shortcode_prefixes as $prefix ) {
			if ( str_contains( $content, '[' . $prefix ) ) {
				return true;
			}
		}

		/**
		 * Filter whether the current request needs the shared WCB frontend
		 * stylesheets (frontend.css, frontend-tokens.css, frontend-components.css).
		 *
		 * Contexts that render WCB blocks outside the page's post_content -
		 * e.g. Pro's BuddyPress profile tabs, which call render_block() inside
		 * bp_template_content after wp_head has already run - have no block
		 * markup for the detectors above to match. Without opting in here those
		 * pages load the per-block style.css but not the shared components
		 * sheet, so primitives like the load-more wrapper (default display:none),
		 * empty states, and sort selects fall back to browser defaults.
		 *
		 * @since 1.1.1
		 *
		 * @param bool $needs_assets Whether the shared frontend styles should load.
		 */
		return (bool) apply_filters( 'wcb_page_needs_frontend_assets', false );
	}

	/**
	 * Register WP-CLI command groups when running under WP-CLI.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function register_cli_commands(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'wcb', \WCB\Cli\Cli::class );
		\WP_CLI::add_command( 'wcb job', \WCB\Cli\JobCommands::class );
		\WP_CLI::add_command( 'wcb application', \WCB\Cli\ApplicationCommands::class );
		\WP_CLI::add_command( 'wcb company', \WCB\Cli\CompanyCommands::class );
		\WP_CLI::add_command( 'wcb demo', \WCB\Cli\DemoCommands::class );
		\WP_CLI::add_command( 'wcb migrate', \WCB\Cli\MigrateCommands::class );
		// The seed and benchmark tool stays in the repo and out of the release zip.
		if ( class_exists( \WCB\Cli\ScaleCommand::class ) ) {
			\WP_CLI::add_command( 'wcb scale', \WCB\Cli\ScaleCommand::class );
		}
	}

	/**
	 * Load optional third-party integrations.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function load_integrations(): void {
		if ( function_exists( 'buddypress' ) && class_exists( \WCB\Integrations\Buddypress\BpIntegration::class ) ) {
			( new \WCB\Integrations\Buddypress\BpIntegration() )->boot();
		}

		add_action(
			'after_setup_theme',
			function (): void {
				$theme = wp_get_theme()->get_template();

				// Reign's directory name is not stable: its text domain and the
				// usual install folder are `reign`, some distributions unzip to
				// `reign-theme`, and either can be renamed on any install. Testing
				// the folder slug alone silently disabled every Reign integration -
				// templates, customizer section, nav items and the compat
				// stylesheet - on a stock `reign` install. REIGN_THEME_VERSION is
				// defined by the theme's own functions.php, which runs before
				// after_setup_theme fires, so it identifies Reign whatever the
				// directory is called, and covers child themes too.
				$wcb_is_reign = defined( 'REIGN_THEME_VERSION' )
					|| in_array( $theme, array( 'reign', 'reign-theme' ), true );

				if ( $wcb_is_reign && class_exists( \WCB\Integrations\Reign\ReignIntegration::class ) ) {
					( new \WCB\Integrations\Reign\ReignIntegration() )->boot();
				}

				// Same compat shim covers both BuddyX (free) and BuddyX Pro — content
				// width and layout tokens are identical between the two.
				if ( in_array( $theme, array( 'buddyx', 'buddyx-pro' ), true ) && class_exists( \WCB\Integrations\BuddyxPro\BuddyxProIntegration::class ) ) {
					( new \WCB\Integrations\BuddyxPro\BuddyxProIntegration() )->boot();
				}
			}
		);
	}
}
