<?php
/**
 * Plugin install, activation, deactivation, and upgrade handling.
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
 * Handles plugin activation, deactivation, and database schema management.
 *
 * @since 1.0.0
 */
final class Install {

	/**
	 * Current database schema version.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const DB_VERSION = '1.5.1';

	/**
	 * Prevent instantiation — all methods are static.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {}

	/**
	 * Run on plugin activation.
	 *
	 * Checks requirements, creates database tables, registers roles,
	 * and stores version options.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function activate(): void {
		self::check_requirements();
		self::maybe_upgrade();
		delete_option( 'wcb_remove_data_pending' ); // An earlier removal's choice; the setting decides again.
		// Deactivation clears the file-migration job; re-arm it so a site that
		// was switched off mid-migration finishes. One pass is a no-op when done.
		if ( ! wp_next_scheduled( PrivateFiles::MIGRATE_HOOK ) ) {
			wp_schedule_single_event( time() + 30, PrivateFiles::MIGRATE_HOOK );
		}
		( new Roles() )->register();
		// DEFER the rewrite flush — do NOT call flush_rewrite_rules() here. The
		// wcb_job / wcb_company / wcb_resume CPTs register on `init`, which has
		// not run yet in the activation request, so an immediate flush writes a
		// rule set WITHOUT the CPT rules and /jobs/ 404s until a manual
		// Permalinks re-save (reproduced on any deactivate→reactivate cycle).
		// Set the flag the modules already consume on the next `init` (after the
		// CPTs are registered) — the established deferred-flush pattern.
		update_option( 'wcb_flush_rewrite_rules', 1 );
		// `wcb_db_version` is bumped inside maybe_upgrade() only when every
		// expected table actually exists. Setting it here unconditionally
		// (as we did pre-1.1.0) hid silent dbDelta failures: the version
		// bumped, the next activation skipped create_tables, and the missing
		// tables stayed missing forever. Closes the underlying class behind
		// the MariaDB 11.7+ `vector` collision.
		update_option( 'wcb_version', WCB_VERSION, true );
		set_transient( 'wcb_activation_redirect', true, 30 );
	}

	/**
	 * Idempotent runtime self-heal — runs from `init` priority 5 when the
	 * stored DB version is older than the file constant. Hosts that update
	 * via WP-CLI / managed-host auto-update skip register_activation_hook
	 * entirely, which left the 1.2 migration unrun on otherwise-current
	 * installs. The 1.2 block also reads the `wcb_pro_active` filter, which
	 * Pro registers from its `plugins_loaded@10` boot — `init@5` is the
	 * earliest hook guaranteed to fire after Pro's filter is registered.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function maybe_migrate(): void {
		$installed = (string) get_option( 'wcb_db_version', '0' );
		if ( version_compare( $installed, self::DB_VERSION, '<' ) ) {
			self::maybe_upgrade();
		}
		// The version stamp follows an in-place update too (WP-CLI and host
		// auto-updates skip the activation hook), as Pro's wcbp_version does.
		// Autoloaded, so this check costs no query.
		if ( WCB_VERSION !== get_option( 'wcb_version' ) ) {
			update_option( 'wcb_version', WCB_VERSION, true );
		}
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * Clears every plugin-owned cron event by iterating the canonical
	 * CronRegistry list. Adding a new wp_schedule_event() call requires
	 * adding the hook to CronRegistry::all() so this teardown stays
	 * coherent — the registry is the single source of truth.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function deactivate(): void {
		foreach ( CronRegistry::all() as $hook ) {
			// wp_unschedule_hook(), not wp_clear_scheduled_hook(): the latter only
			// matches events whose args are empty, so args-carrying single events
			// such as wcb_backfill_candidate_role survived deactivation.
			wp_unschedule_hook( $hook );
		}
		flush_rewrite_rules();
	}

	/**
	 * Check minimum PHP and WordPress version requirements.
	 *
	 * Deactivates the plugin and halts if requirements are not met.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function check_requirements(): void {
		global $wp_version;

		if ( version_compare( PHP_VERSION, '8.1', '<' ) || version_compare( $wp_version, '6.9', '<' ) ) {
			deactivate_plugins( WCB_BASENAME );
			wp_die(
				esc_html__( 'WP Career Board requires PHP 8.1+ and WordPress 6.9+.', 'wp-career-board' ),
				esc_html__( 'Plugin Activation Error', 'wp-career-board' ),
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Canonical list of plugin-owned tables that `create_tables()` must produce.
	 *
	 * Used by `verify_tables_exist()` to gate the `wcb_db_version` bump on
	 * actual schema state. Adding a new dbDelta call to `create_tables()`
	 * requires adding the bare table name (no `$wpdb->prefix`) here so the
	 * gate stays coherent.
	 *
	 * @since 1.1.0
	 * @return list<string>
	 */
	public static function expected_tables(): array {
		return array(
			'wcb_notifications_log',
			'wcb_job_views',
			'wcb_gdpr_log',
		);
	}

	/**
	 * Verify every expected table actually exists in the database.
	 *
	 * Returns false if even one expected table is missing — the caller (the
	 * version-bump in maybe_upgrade) must NOT advance `wcb_db_version` in
	 * that case so the next activation / upgrade-in-place gets to retry
	 * `create_tables()`. Pre-1.1.0 the version bumped unconditionally,
	 * which hid the MariaDB 11.7+ `vector`-column dbDelta failure.
	 *
	 * @since 1.1.0
	 * @return bool True when every expected table exists, false otherwise.
	 */
	private static function verify_tables_exist(): bool {
		global $wpdb;
		foreach ( self::expected_tables() as $table ) {
			$full = $wpdb->prefix . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from a static method-internal allowlist.
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full ) );
			if ( $exists !== $full ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Create custom database tables using dbDelta.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function create_tables(): void {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wcb_notifications_log (
				id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id      BIGINT UNSIGNED NOT NULL,
				event_type   VARCHAR(80)     NOT NULL,
				channel      VARCHAR(20)     NOT NULL DEFAULT 'email',
				payload      LONGTEXT,
				status       VARCHAR(20)     NOT NULL DEFAULT 'sent',
				sent_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY user_id  (user_id),
				KEY event_type  (event_type),
				KEY status  (status),
				KEY sent_at  (sent_at)
			) ENGINE=InnoDB {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wcb_job_views (
				id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				job_id     BIGINT UNSIGNED NOT NULL,
				viewed_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				ip_hash    VARCHAR(64),
				PRIMARY KEY  (id),
				KEY job_id  (job_id),
				KEY viewed_at  (viewed_at),
				KEY job_visitor  (job_id,ip_hash,viewed_at)
			) ENGINE=InnoDB {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wcb_gdpr_log (
				id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id    BIGINT UNSIGNED NOT NULL,
				action     VARCHAR(20)     NOT NULL,
				metadata   LONGTEXT,
				ip_hash    VARCHAR(64),
				created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY user_id  (user_id)
			) ENGINE=InnoDB {$charset};"
		);
	}

	/**
	 * Run upgrade routines when the DB version is outdated.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function maybe_upgrade(): void {
		$installed = get_option( 'wcb_db_version', '0' );

		if ( version_compare( (string) $installed, self::DB_VERSION, '<' ) ) {
			self::create_tables();
			self::seed_default_settings();

			// Safer defaults for brand-new sites only (owner decision, 1.8.0).
			// Existing sites keep their behaviour: the key stays absent there,
			// so Settings falls back to off.
			if ( '0' === (string) $installed ) {
				// New sites start on the 1.8.0 defaults and never see the
				// "safer defaults" notice existing sites get.
				update_option( 'wcb_defaults_version', '1.8.0', false );
				$settings = \WCB\Admin\Settings::all();
				// D4/D5: a job ends at its deadline.
				$new_site = array(
					'require_email_verification' => true,
					'deadline_auto_close'        => true,
				);
				if ( array_diff_key( $new_site, $settings ) ) {
					update_option( 'wcb_settings', $settings + $new_site );
				}
			}
			// Reserved location terms ('remote', 'other') are seeded by
			// Plugin::init on init@20 — taxonomy registration happens on
			// init@10 and is unavailable during activation. Idempotent.

			if ( version_compare( (string) $installed, '1.2', '<' ) ) {
				$settings = \WCB\Admin\Settings::all();

				// 1.2 — F-4: allow_withdraw setting → wcb_withdraw_application
				// ability. Default ability grant covers true; only the false case
				// needs explicit revocation so site-owner intent survives the
				// migration. Setting is left in place for one cycle as a
				// deprecated tombstone, removed in 1.3.0.
				if ( array_key_exists( 'allow_withdraw', $settings ) && false === (bool) $settings['allow_withdraw'] ) {
					$candidate_role = get_role( 'wcb_candidate' );
					if ( $candidate_role && $candidate_role->has_cap( 'wcb_withdraw_application' ) ) {
						$candidate_role->remove_cap( 'wcb_withdraw_application' );
					}
				}

				// 1.2 — F-5: consolidate wcb_email_settings + wcb_captcha_driver
				// under wcb_settings so the Settings API is the single write
				// path. After migration the legacy options are deleted; reads
				// go through the wcb_get_email_settings / wcb_get_captcha_driver
				// helpers that fall back to the legacy rows during the upgrade
				// window.
				$current = \WCB\Admin\Settings::all();
				$dirty   = false;

				$legacy_emails = get_option( 'wcb_email_settings', null );
				if ( null !== $legacy_emails && ! isset( $current['emails'] ) ) {
					$current['emails'] = (array) $legacy_emails;
					$dirty             = true;
				}

				$legacy_captcha = get_option( 'wcb_captcha_driver', null );
				if ( null !== $legacy_captcha && ! isset( $current['captcha']['driver'] ) ) {
					$current['captcha']           = isset( $current['captcha'] ) && is_array( $current['captcha'] ) ? $current['captcha'] : array();
					$current['captcha']['driver'] = (string) $legacy_captcha;
					$dirty                        = true;
				}

				if ( $dirty ) {
					update_option( 'wcb_settings', $current );
					delete_option( 'wcb_email_settings' );
					delete_option( 'wcb_captcha_driver' );
				}
			}

			// 1.2.1 — F-5: every wcb_resume must carry an explicit
			// `_wcb_resume_public` flag so the resume-single render gate
			// (Pro) can default to private when the meta is absent. Pre-1.2.1
			// installs may have unset rows because the meta was only written
			// when the user toggled the public flag in the editor. Default
			// to private on migration: candidates explicitly opt back in via
			// the resume editor toggle. Idempotent — only writes rows that
			// have NO existing meta value.
			if ( version_compare( (string) $installed, '1.2.1', '<' ) ) {
				self::migrate_resume_public_flag();
			}

			// 1.2.3 — Backfill `_wcb_hq_location` company meta into the
			// `wcb_location` taxonomy. Pre-1.2.3 the HQ value was stored as
			// post meta only, so the employer-scoped job-form dropdown found
			// no terms attached to the company and fell back to "no location".
			// Idempotent: companies that already have HQ terms attached are
			// left untouched. Runs on init@20 once the taxonomy is registered.
			if ( version_compare( (string) $installed, '1.2.3', '<' ) ) {
				add_action(
					'init',
					static function (): void {
						Locations::backfill_existing_company_hq_terms();
					},
					25
				);
			}

			// 1.2.4 — Backfill canonical page IDs into wcb_settings by slug.
			// Sites that ran the setup wizard before \WCB\Admin\Pages existed,
			// or that lost their wcb_settings page assignments without losing
			// the underlying pages, end up with empty Pages-tab dropdowns and
			// look broken on first admin visit. The resolver writes assigned
			// IDs only for keys that are missing or stale, so site-owner
			// edits survive the migration.
			if ( version_compare( (string) $installed, '1.2.4', '<' ) ) {
				\WCB\Admin\Pages::backfill_from_slugs();
			}

			// 1.2.2 — F-2: absorb Pro's wcbp_resume_settings into wcb_settings.
			// Pre-1.2.2 the legacy migration ran inside Pro's resume module and
			// wrote to Free's option, violating the dependency arrow (Pro → Free,
			// never Free → Pro). Free now owns the migration; Pro reads via the
			// \WCB\Admin\Settings accessor. Idempotent: the per-key existence
			// guard plus delete_option() of the legacy row mean re-runs no-op.
			if ( version_compare( (string) $installed, '1.2.2', '<' ) ) {
				$legacy_resume = get_option( 'wcbp_resume_settings', null );
				if ( is_array( $legacy_resume ) && ! empty( $legacy_resume ) ) {
					$settings = (array) get_option( 'wcb_settings', array() );
					foreach ( array( 'max_resumes', 'resume_archive_page' ) as $key ) {
						if ( ! isset( $settings[ $key ] ) && isset( $legacy_resume[ $key ] ) ) {
							$settings[ $key ] = $legacy_resume[ $key ];
						}
					}
					update_option( 'wcb_settings', $settings );
					delete_option( 'wcbp_resume_settings' );
				}
				delete_option( 'wcbp_resume_settings_migrated' );
			}

			// 1.2.5 — Decouple wcb_resume CPT from resume_archive_enabled.
			// The CPT now always registers as publicly_queryable with a
			// `/resume/{slug}/` permalink (Free `Candidates_Module`), so
			// every install needs one rewrite-rule flush after the new
			// args register. `wcb_flush_rewrite_rules` is consumed on the
			// next init by `Candidates_Module::maybe_flush_rewrites()`.
			// Idempotent: re-runs set the same flag the next request
			// clears in one shot.
			if ( version_compare( (string) $installed, '1.2.5', '<' ) ) {
				update_option( 'wcb_flush_rewrite_rules', 1 );
			}

			// 1.2.6 — FULLTEXT index on wp_posts(post_title) so the listings
			// search endpoint can switch from LIKE '%term%' (O(n) full scan
			// at 100k posts) to MATCH() AGAINST() at index speed. Idempotent
			// information_schema guard; non-blocking online ALTER on InnoDB.
			// See plan/SCALE-100K.md.
			if ( version_compare( (string) $installed, '1.2.6', '<' ) ) {
				self::migrate_add_fulltext_post_title();
			}

			// 1.2.7 — collapse duplicate auto-created "Main Board" posts left by
			// the pre-1.2.7 check-then-act race in BoardsModule::ensure_default_board.
			if ( version_compare( (string) $installed, '1.2.7', '<' ) ) {
				self::dedupe_default_boards();
			}

			// 1.2.8 — composite (meta_key, meta_value) index on wp_postmeta so
			// the applications-by-job / -candidate lookups (which filter on the
			// universal _wcb_job_id / _wcb_candidate_id / _wcb_status keys) are
			// sargable instead of scanning every row sharing the meta_key.
			// Confirmed under a 50k-application Docker+Redis benchmark:
			// applications.list_for_job was 122ms (>50ms budget) without it.
			// Idempotent information_schema guard; online ALTER on InnoDB.
			if ( version_compare( (string) $installed, '1.2.8', '<' ) ) {
				self::migrate_add_postmeta_key_value_index();
			}

			if ( version_compare( (string) $installed, '1.2.9', '<' ) ) {
				self::ensure_notifications_log_key( 'status' );
			}

			// 1.3.7 — the retention prune (`WHERE sent_at < cutoff`) scanned the whole email log.
			if ( version_compare( (string) $installed, '1.3.7', '<' ) ) {
				self::ensure_notifications_log_key( 'sent_at' );
			}

			// 1.3.0 — adopt jobs that were created while the poster's reciprocal
			// `_wcb_company_id` user meta was missing, so they stop disappearing
			// from the employer's company-scoped My Jobs list.
			if ( version_compare( (string) $installed, '1.3.0', '<' ) ) {
				self::migrate_orphan_job_company_links();
			}

			// 1.3.1 — repair company names that were stored entity-encoded.
			// backfill_orphan_jobs() used get_the_title(), which runs the
			// the_title filter chain, so a company called "Smith & Sons" was
			// written to _wcb_company_name as "Smith &#038; Sons" and rendered
			// literally on job cards and the job single, for every visitor
			// including anonymous ones (Basecamp 10300166572). The write path is
			// fixed; this repairs rows already persisted on live sites.
			if ( version_compare( (string) $installed, '1.3.1', '<' ) ) {
				self::migrate_repair_company_name_entities();
			}

			// 1.3.2 — free the provisioned company-archive page from the CPT's
			// archive slug. Both provisioning paths titled it "Companies", which
			// takes slug `companies`, which is what wcb_company registers as its
			// has_archive - so WP served the archive and the page, with its
			// company-archive block, was unreachable on every site.
			if ( version_compare( (string) $installed, '1.3.2', '<' ) ) {
				self::migrate_company_archive_page_slug();
			}

			// 1.3.3 — move existing candidate files (resumes, generated CVs)
			// into private storage. File moves are slow, so a cron job does
			// it in batches instead of this request.
			if ( version_compare( (string) $installed, '1.3.3', '<' ) && ! wp_next_scheduled( PrivateFiles::MIGRATE_HOOK ) ) {
				wp_schedule_single_event( time() + 30, PrivateFiles::MIGRATE_HOOK );
			}

			// 1.3.4 - one Brand (owner decision D14): the email header colour
			// and logo become the site Brand, so existing emails look the same
			// and the app and PWA follow them.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.4', '<' ) ) {
				self::migrate_email_brand();
			}

			// 1.3.5 - members banned before 1.8.0 still have live listings: hide
			// them now (a ban set from here on hides them as it is set).
			// ponytail: in the request; bans are a handful per site.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.5', '<' ) ) {
				$wcb_banned = get_users(
					array(
						'meta_key'   => '_wcb_employer_banned', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'fields'     => 'ID',
						'number'     => -1,
					)
				);
				foreach ( $wcb_banned as $wcb_banned_id ) {
					\WCB\Modules\Moderation\HiddenContent::on_ban_set( 0, (int) $wcb_banned_id, '_wcb_employer_banned', '1' );
				}
			}

			// 1.3.6 - keyword search matches a plain-text copy of each job (no block
			// markup); index the jobs saved before it existed, in the background.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.6', '<' ) && ! wp_next_scheduled( \WCB\Modules\Jobs\JobSearch::INDEX_HOOK ) ) {
				wp_schedule_single_event( time() + 30, \WCB\Modules\Jobs\JobSearch::INDEX_HOOK );
			}

			// 1.3.8 - a candidate is anyone who applied or has a resume; give
			// existing applicants the role in the background.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.8', '<' ) && ! wp_next_scheduled( \WCB\Modules\Candidates\CandidatesModule::BACKFILL_HOOK, array( 0 ) ) ) {
				wp_schedule_single_event( time() + 30, \WCB\Modules\Candidates\CandidatesModule::BACKFILL_HOOK, array( 0 ) );
			}
			// 1.3.8 - jobs and companies of users deleted before 1.8.1 stayed public.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.8', '<' ) ) {
				global $wpdb;
				$wcb_orphans = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off upgrade repair.
					"SELECT DISTINCT p.post_author FROM {$wpdb->posts} p LEFT JOIN {$wpdb->users} u ON u.ID = p.post_author
					WHERE p.post_type IN ( 'wcb_job', 'wcb_company' ) AND p.post_author > 0 AND u.ID IS NULL"
				);
				foreach ( $wcb_orphans as $wcb_orphan ) {
					\WCB\Modules\Employers\EmployersModule::retire_owned_listings( (int) $wcb_orphan, null );
				}

				// Jobs located Remote but saved as on-site; needs the taxonomy (init@10).
				add_action( 'init', array( Locations::class, 'backfill_remote_flags' ), 25 );
			}

			// 1.3.9 - jobs saved without a board (wp-admin, import) belong to the
			// default board but carried no meta, so the board filter and the
			// Boards counts missed them. One INSERT stores it; new saves stamp it.
			$wcb_default_board = (int) get_option( 'wcb_default_board_id', 0 );
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.3.9', '<' ) && $wcb_default_board > 0 ) {
				global $wpdb;
				// The jobs about to change, so their cached meta can be dropped after.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off upgrade repair.
				$wcb_board_jobs = $wpdb->get_col(
					"SELECT p.ID FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wcb_board_id'
					WHERE p.post_type = 'wcb_job' AND ( m.meta_id IS NULL OR m.meta_value IN ( '', '0' ) )"
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off upgrade repair, one statement at any size.
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value )
						SELECT p.ID, '_wcb_board_id', %s FROM {$wpdb->posts} p
						LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wcb_board_id'
						WHERE p.post_type = 'wcb_job' AND m.meta_id IS NULL",
						(string) $wcb_default_board
					)
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- same repair for a stored empty board.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'wcb_job'
						SET m.meta_value = %s WHERE m.meta_key = '_wcb_board_id' AND m.meta_value IN ( '', '0' )",
						(string) $wcb_default_board
					)
				);
				\WCB\Modules\Boards\BoardsModule::forget_job_meta( $wcb_board_jobs );
			}

			// 1.4.0 - saved industry labels that are just a shipped name, in the
			// saver's language, become "the default" so every reader sees their own.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.0', '<' ) ) {
				add_action( 'init', array( Industries::class, 'forget_default_labels' ), 25 );
			}

			// 1.4.1 - salary ranges saved high-low (the admin editor and imports
			// never compared them) are put low-high once.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.1', '<' ) ) {
				self::migrate_reversed_salaries();
			}

			// 1.4.2 - jobs still carrying a company's old name from before
			// renames reached them take its current name.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.2', '<' ) ) {
				\WCB\Modules\Employers\EmployersModule::sync_company_names();
			}

			// 1.4.3 - No expiry jobs the hourly sweep expired on MariaDB go
			// back up.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.3', '<' ) ) {
				self::restore_no_expiry_jobs();
			}

			// 1.4.4 - members who lost the site's default role when they became
			// an employer or candidate get it back. The first 200 now, so a
			// typical site is repaired without waiting on WP-Cron; each full
			// batch schedules the next in the background.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.4', '<' ) ) {
				Roles::restore_default_role( 1 );
			}
			// 1.4.4 - HQ location links left by companies deleted before 1.8.3.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.4', '<' ) ) {
				add_action( 'init', array( Locations::class, 'remove_orphan_hq_links' ), 25 );
			}

			// 1.4.5 - Time Standard: history rows written in site time move to
			// UTC, and job deadlines become the UTC instant their day ends.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.5', '<' ) ) {
				global $wpdb;
				$wcb_converted = true;
				foreach ( array(
					'wcb_notifications_log' => 'sent_at',
					'wcb_job_views'         => 'viewed_at',
					'wcb_gdpr_log'          => 'created_at',
				) as $wcb_table => $wcb_column ) {
					$wcb_converted = Time::local_column_to_utc( $wpdb->prefix . $wcb_table, $wcb_column ) && $wcb_converted;
				}
				self::migrate_deadlines_to_utc();
				// A failed conversion keeps 1.4.5 pending so the next load retries;
				// tables already converted are skipped (wcb_utc_converted).
				if ( ! $wcb_converted ) {
					return;
				}
			}

			// 1.4.6 - titles saved by members without unfiltered_html carry "&amp;"
			// for "&"; store the plain ampersand, as new saves now do.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.6', '<' ) ) {
				self::migrate_plain_ampersand_titles();
			}

			// 1.4.7 - the built-in CAPTCHA is gone: drop its provider choice and keys
			// (the secrets must not stay in the options table).
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.7', '<' ) ) {
				self::remove_captcha_settings();
			}

			// 1.4.8 - a job no longer needs a location, so the "Require a location"
			// setting is gone; drop the stale stored value.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.4.8', '<' ) ) {
				self::remove_location_requirement_setting();
				self::merge_duplicate_remote_terms();
			}

			// 1.4.9 - a board with no job types or experience levels (sample data
			// was the only source of them) gets a plain default set, fresh installs
			// included, so employers can classify a job and Find Jobs can filter.
			if ( version_compare( (string) $installed, '1.4.9', '<' ) ) {
				add_action( 'init', array( self::class, 'seed_default_terms' ), 25 );
			}

			// 1.5.0 - job views are de-duplicated in the views table; drop the
			// per-visitor transients 1.8.5 counted with (they only expire).
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.5.0', '<' ) ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup of expired-by-design transients.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wcb_job_view_' ) . '%', $wpdb->esc_like( '_transient_timeout_wcb_job_view_' ) . '%' ) );
			}

			// 1.5.1 - account deletion follows the Account Deletion Standard: deletions
			// scheduled the old way become paused requests with their date kept.
			if ( '0' !== (string) $installed && version_compare( (string) $installed, '1.5.1', '<' ) ) {
				add_action( 'init', array( \WCB\Modules\Account\AccountDeletionService::class, 'migrate_legacy' ), 30 );
			}

			// Only bump the stored DB version if every expected table now
			// exists. A silently-failed dbDelta (e.g. the MariaDB 11.7+
			// `vector` collision pre-fa3a337) used to bump the version
			// anyway, which masked the failure forever — subsequent
			// activations skipped `create_tables` because the version
			// looked current. The verification below makes the bump
			// dbDelta-success-conditional.
			if ( self::verify_tables_exist() ) {
				update_option( 'wcb_db_version', self::DB_VERSION, false );
			}
		}
	}

	/**
	 * Seed the default terms on the first load after activation.
	 *
	 * Activation runs the upgrade after init has fired, so the init hook it
	 * queues for seed_default_terms() never runs and a fresh site had no job
	 * types or experience levels (1.8.6). Activation also sets the deferred
	 * rewrite-flush flag, consumed at init 999; at init 25 the taxonomies exist.
	 *
	 * @since 1.8.6
	 * @return void
	 */
	public static function seed_terms_after_activation(): void {
		if ( get_option( 'wcb_flush_rewrite_rules' ) ) {
			self::seed_default_terms();
		}
	}

	/**
	 * Give an empty job-type or experience-level list its default terms.
	 *
	 * Only a taxonomy with no terms at all is filled, so an owner's own list is
	 * never touched and one they emptied on purpose is not refilled until the
	 * next upgrade or activation. Categories are left to the owner: they are specific to the
	 * board. Uses terms only: no table, no option.
	 *
	 * @since 1.8.5
	 * @return void
	 */
	public static function seed_default_terms(): void {
		$defaults = array(
			'wcb_job_type'   => array(
				__( 'Full-time', 'wp-career-board' ),
				__( 'Part-time', 'wp-career-board' ),
				__( 'Contract', 'wp-career-board' ),
				__( 'Freelance', 'wp-career-board' ),
				__( 'Internship', 'wp-career-board' ),
				__( 'Temporary', 'wp-career-board' ),
			),
			'wcb_experience' => array(
				__( 'Entry Level', 'wp-career-board' ),
				__( 'Mid Level', 'wp-career-board' ),
				__( 'Senior', 'wp-career-board' ),
				__( 'Lead', 'wp-career-board' ),
			),
		);
		foreach ( $defaults as $taxonomy => $names ) {
			if ( ! taxonomy_exists( $taxonomy ) || 0 !== (int) wp_count_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				)
			) ) {
				continue;
			}
			foreach ( $names as $name ) {
				wp_insert_term( $name, $taxonomy );
			}
		}
	}

	/**
	 * Fold a "Remote" place term the old setup wizard seeded into the built-in `remote` term.
	 *
	 * On a translated site the built-in term carries the translated name, so the
	 * wizard's English "Remote" landed on a second slug (remote-2) and showed in
	 * every location dropdown next to the real one, filtering a different set of jobs.
	 *
	 * @since 1.8.5
	 * @return void
	 */
	public static function merge_duplicate_remote_terms(): void {
		$keep = get_term_by( 'slug', 'remote', 'wcb_location' );
		if ( ! $keep instanceof \WP_Term ) {
			return;
		}
		$dupes = get_terms(
			array(
				'taxonomy'   => 'wcb_location',
				'hide_empty' => false,
				'name'       => 'Remote',
				'exclude'    => array( $keep->term_id ),
			)
		);
		foreach ( is_array( $dupes ) ? $dupes : array() as $dupe ) {
			foreach ( get_objects_in_term( $dupe->term_id, 'wcb_location' ) as $object_id ) {
				wp_set_object_terms( (int) $object_id, array( (int) $keep->term_id ), 'wcb_location', true );
			}
			wp_delete_term( $dupe->term_id, 'wcb_location' );
		}
	}

	/**
	 * Remove the CAPTCHA provider choice and keys the plugin used to store.
	 *
	 * @since 1.8.4
	 * @return void
	 */
	public static function remove_captcha_settings(): void {
		$settings = get_option( 'wcb_settings', array() );
		if ( ! is_array( $settings ) ) {
			return;
		}
		$gone = array( 'captcha', 'captcha_provider', 'turnstile_site_key', 'turnstile_secret_key', 'recaptcha_site_key', 'recaptcha_secret_key', 'recaptcha_threshold', 'recaptcha_v2_site_key', 'recaptcha_v2_secret_key' );
		if ( array_intersect_key( $settings, array_flip( $gone ) ) ) {
			update_option( 'wcb_settings', array_diff_key( $settings, array_flip( $gone ) ) );
		}
		delete_option( 'wcb_captcha_driver' );
	}

	/**
	 * Remove the stored "Require a location" setting; nothing reads it any more.
	 *
	 * @since 1.8.5
	 * @return void
	 */
	public static function remove_location_requirement_setting(): void {
		$settings = get_option( 'wcb_settings', array() );
		if ( is_array( $settings ) && array_key_exists( 'require_job_location', $settings ) ) {
			unset( $settings['require_job_location'] );
			update_option( 'wcb_settings', $settings );
		}
	}

	/**
	 * Store every date-only job deadline as the UTC instant its day ends.
	 *
	 * One UPDATE per distinct date (a site has at most a few hundred), each
	 * converted in PHP with the site's timezone so daylight saving is exact.
	 * The employer-warning flag holds a copy of the deadline and moves too.
	 * Idempotent: only `Y-m-d` values match.
	 *
	 * @since 1.8.3
	 * @return void
	 */
	private static function migrate_deadlines_to_utc(): void {
		global $wpdb;
		$utc = new \DateTimeZone( 'UTC' );
		foreach ( array( '_wcb_deadline', '_wcb_expiring_warned' ) as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade read.
			$days = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'", $key ) );
			foreach ( $days as $day ) {
				$end = date_create( $day . ' 23:59:59', wp_timezone() );
				if ( false === $end ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade write; meta cache retired below.
				$wpdb->update(
					$wpdb->postmeta,
					array( 'meta_value' => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) ),
					array(
						'meta_key'   => $key,
						'meta_value' => $day,
					)
				); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ids of the jobs just changed.
		\WCB\Modules\Boards\BoardsModule::forget_job_meta( array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_deadline'" ) ) );
	}

	/**
	 * Swap salary ranges stored with the minimum above the maximum.
	 *
	 * @since 1.8.2
	 * @return void
	 */
	private static function migrate_reversed_salaries(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade read.
		$ids = $wpdb->get_col(
			"SELECT a.post_id FROM {$wpdb->postmeta} a
			INNER JOIN {$wpdb->postmeta} b ON b.post_id = a.post_id AND b.meta_key = '_wcb_salary_max'
			INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_type = 'wcb_job'
			WHERE a.meta_key = '_wcb_salary_min'
			AND CAST( b.meta_value AS DECIMAL(20,2) ) > 0
			AND CAST( a.meta_value AS DECIMAL(20,2) ) > CAST( b.meta_value AS DECIMAL(20,2) )"
		);
		foreach ( array_map( 'intval', $ids ) as $id ) {
			\WCB\Modules\Jobs\JobsMeta::order_salary( $id );
		}
	}

	/**
	 * Republish jobs with an empty deadline that sit in Expired.
	 *
	 * MariaDB casts an empty deadline to a date before today, so the hourly
	 * sweep expired every No expiry job there; nothing else expires a job
	 * without a deadline. A status update, not wp_update_post(): these jobs
	 * were live all along, so they must not charge credits or send alerts again.
	 *
	 * @since 1.8.2
	 * @return void
	 */
	private static function restore_no_expiry_jobs(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade read.
		$ids = array_map(
			'intval',
			$wpdb->get_col(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wcb_deadline'
				WHERE p.post_type = 'wcb_job' AND p.post_status = 'wcb_expired' AND m.meta_value = ''"
			)
		);
		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade repair, cache cleared below.
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
	}

	/**
	 * Move the email header colour and logo into the site Brand
	 * (`accent_color`, `logo_id`), then drop them from the email settings.
	 * Idempotent: a second run finds nothing to move.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public static function migrate_email_brand(): void {
		$settings = (array) get_option( 'wcb_settings', array() );
		$brand    = (array) ( $settings['emails']['brand'] ?? array() );
		if ( ! array_key_exists( 'header_color', $brand ) && ! array_key_exists( 'logo_id', $brand ) ) {
			return;
		}

		$color = sanitize_hex_color( (string) ( $brand['header_color'] ?? '' ) );
		if ( $color ) {
			$settings['accent_color'] = strtoupper( $color );
		}
		if ( ! empty( $brand['logo_id'] ) ) {
			$settings['logo_id'] = (int) $brand['logo_id'];
		}
		unset( $settings['emails']['brand']['header_color'], $settings['emails']['brand']['logo_id'] );
		update_option( 'wcb_settings', $settings );
	}

	/**
	 * Repair `_wcb_company_name` values that were stored entity-encoded.
	 *
	 * The meta is a denormalised copy of the company post's title, so the
	 * company post is the source of truth and re-stamping from it is exact.
	 * Decoding the entities in place would not be: wptexturize turns " - " into
	 * an en dash before encoding it, so `&#8211;` cannot be told apart from an
	 * en dash the owner actually typed. Only rows whose job still points at a
	 * readable company can be restored that way; anything else falls back to
	 * decoding, which at least stops the raw entity showing on the page.
	 *
	 * Bounded drain by ascending post_id rather than by re-querying the same
	 * predicate: a row that cannot be improved stays matching the LIKE, so a
	 * predicate-only loop would never terminate. The cursor always advances.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	private static function migrate_repair_company_name_entities(): void {
		global $wpdb;

		$after = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade routine over a single meta_key.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_company_name' AND meta_value LIKE %s AND post_id > %d ORDER BY post_id ASC LIMIT %d", '%&#%', $after, 500 ) );

			$batch_size = is_array( $rows ) ? count( $rows ) : 0;

			foreach ( (array) $rows as $row ) {
				$job_id     = (int) $row->post_id;
				$after      = max( $after, $job_id );
				$company_id = (int) get_post_meta( $job_id, '_wcb_company_id', true );
				$repaired   = '';

				// The company post is the source of truth: the meta is only a
				// denormalised copy of its title.
				if ( $company_id > 0 ) {
					$repaired = (string) get_post_field( 'post_title', $company_id );
				}

				// No company to read back from, or it is gone: decode what is
				// stored so the visitor stops seeing "&#038;" on the page.
				if ( '' === $repaired ) {
					$repaired = html_entity_decode( (string) $row->meta_value, ENT_QUOTES, 'UTF-8' ); // decode-ok: a company name kept as text; every page escapes it.
				}

				if ( $repaired !== (string) $row->meta_value ) {
					update_post_meta( $job_id, '_wcb_company_name', $repaired );
				}
			}
		} while ( 500 === $batch_size );
	}

	/**
	 * Store "&" instead of "&amp;" in existing company, job, resume and board titles.
	 *
	 * Bounded drain by ascending post_id with an always-advancing cursor, so a
	 * row that is skipped can never loop. Only the ampersand entity is
	 * replaced, so no markup can appear.
	 *
	 * @since 1.8.4
	 * @return void
	 */
	private static function migrate_plain_ampersand_titles(): void {
		global $wpdb;

		$after = 0;
		$types = array( 'wcb_company', 'wcb_job', 'wcb_resume', 'wcb_board' );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-off upgrade routine; the placeholder list is built from a fixed array.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type IN ($in) AND (post_title LIKE %s OR post_title LIKE %s) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( '%&amp;%', '%&#038;%', $after, 500 ) ) ) );

			$batch_size = is_array( $rows ) ? count( $rows ) : 0;

			foreach ( (array) $rows as $row ) {
				$after = max( $after, (int) $row->ID );
				$clean = str_replace( array( '&amp;', '&#038;' ), '&', (string) $row->post_title );
				if ( $clean !== (string) $row->post_title ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- direct write keeps modified dates and revisions untouched.
					$wpdb->update( $wpdb->posts, array( 'post_title' => $clean ), array( 'ID' => (int) $row->ID ) );
					clean_post_cache( (int) $row->ID );
				}
			}
		} while ( 500 === $batch_size );
	}

	/**
	 * Collapse duplicate auto-created default boards into the canonical one.
	 *
	 * The pre-1.2.7 BoardsModule::ensure_default_board() used a non-atomic
	 * get_option-then-insert guard on a per-request `init` hook, so two
	 * concurrent post-activation requests could each insert a "Main Board".
	 * This keeps the board referenced by `wcb_default_board_id`, reassigns any
	 * jobs pointing at a duplicate to the canonical board, and trashes the
	 * leftovers. Only boards whose title matches the default board are touched,
	 * so legitimately-named Pro boards are never removed.
	 *
	 * @since 1.2.7
	 * @return void
	 */
	private static function dedupe_default_boards(): void {
		$default_id = (int) get_option( 'wcb_default_board_id', 0 );
		if ( ! $default_id ) {
			return;
		}

		$boards = get_posts(
			array(
				'post_type'      => 'wcb_board',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( count( $boards ) < 2 ) {
			return;
		}

		$default_title = (string) get_post_field( 'post_title', $default_id );

		foreach ( $boards as $board_id ) {
			$board_id = (int) $board_id;
			if ( $board_id === $default_id ) {
				continue;
			}
			// Only collapse exact duplicates of the auto-created default board;
			// leave distinctly-named (Pro) boards alone.
			if ( (string) get_post_field( 'post_title', $board_id ) !== $default_title ) {
				continue;
			}

			// Reassign jobs off the duplicate board in bounded batches — a board
			// can own thousands of jobs, so a single `-1` fetch + per-row update
			// could exhaust memory/time during the upgrade request. Each pass
			// rewrites the meta_value, shrinking the WHERE, so we loop until the
			// duplicate owns no more jobs. Mirrors the module batch idiom.
			do {
				$jobs           = get_posts(
					array(
						'post_type'      => 'wcb_job',
						'post_status'    => 'any',
						// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded drain; loops until empty (one-time 1.2.7 upgrade).
						'posts_per_page' => 500,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'meta_key'       => '_wcb_board_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time upgrade routine.
						'meta_value'     => (string) $board_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-time upgrade routine.
					)
				);
				$wcb_batch_size = count( $jobs );
				foreach ( $jobs as $job_id ) {
					update_post_meta( (int) $job_id, '_wcb_board_id', $default_id );
				}
			} while ( 500 === $wcb_batch_size );

			wp_delete_post( $board_id, true );
		}
	}

	/**
	 * Seed default `wcb_settings` keys that are absent.
	 *
	 * Runs from `maybe_upgrade()` on Free's own activation/upgrade and from
	 * Pro's activation hook. Idempotent: only writes keys that the existing
	 * option does not already have, so site-owner choices survive re-runs
	 * untouched. Pro contributes its own defaults through the
	 * `wcb_install_default_settings` filter — Pro registers the filter at
	 * plugins_loaded priority 10 and also calls this method directly from
	 * its own activation hook, so the filter contribution lands without a
	 * second pageload.
	 *
	 * The dependency arrow is preserved: Pro never writes wcb_settings on
	 * its own behalf — Free's installer reads Pro's filter contribution and
	 * performs the write.
	 *
	 * Public so Pro's activation/upgrade hook can invoke it; not part of any
	 * documented extension surface for third-party plugins (use the
	 * `wcb_install_default_settings` filter to contribute defaults).
	 *
	 * @since 1.2.2
	 * @return void
	 */
	public static function seed_default_settings(): void {
		$existing = (array) get_option( 'wcb_settings', array() );

		/**
		 * Filter the default wcb_settings values written on plugin install/upgrade.
		 *
		 * Add-ons hook this to seed their own defaults.
		 * Free's installer merges the filter output onto the existing option using
		 * key-absence as the gate, so user-configured values are never overwritten.
		 *
		 * Use this filter only for keys that have a sensible Pro-side default; do
		 * not overwrite Free-owned defaults from Pro.
		 *
		 * @since 1.2.2
		 *
		 * @param array<string,mixed> $defaults Default settings array.
		 */
		$defaults = (array) apply_filters( 'wcb_install_default_settings', array() );

		if ( empty( $defaults ) ) {
			return;
		}

		$dirty = false;
		foreach ( $defaults as $key => $value ) {
			if ( ! array_key_exists( $key, $existing ) ) {
				$existing[ $key ] = $value;
				$dirty            = true;
			}
		}

		if ( $dirty ) {
			update_option( 'wcb_settings', $existing );
		}
	}

	/**
	 * Backfill `_wcb_resume_public` on every wcb_resume that lacks the meta.
	 *
	 * Default: private (`'0'`). Candidates re-opt-in through the resume
	 * editor toggle which writes `'1'`. Idempotent — only touches rows
	 * with no existing value, so re-running the migration cannot flip an
	 * existing public resume back to private.
	 *
	 * Resumes whose author has been deleted are still defaulted to private —
	 * the orphaned resume cannot consent for itself.
	 *
	 * @since 1.2.1
	 * @return void
	 */
	private static function migrate_resume_public_flag(): void {
		// Pro might not be active when this runs from Free's activation hook;
		// the wcb_resume CPT is registered by Pro. The query stays safe — if
		// the post type isn't registered yet, `get_posts` returns an empty
		// array and we exit cleanly. The migration re-runs idempotently next
		// time it boots.
		// Bounded drain — backfill in batches so a large resume table can't
		// exhaust memory/time during the upgrade request. Each pass sets the
		// meta, shrinking the NOT EXISTS set, so we loop until empty. Matches
		// the bounded-batch idiom used by dedupe_default_boards().
		do {
			$resume_ids = get_posts(
				array(
					'post_type'      => 'wcb_resume',
					'post_status'    => 'any',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded drain; loops until empty (one-time migration).
					'posts_per_page' => 500,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time migration.
						array(
							'key'     => '_wcb_resume_public',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);

			$wcb_batch_size = count( $resume_ids );
			foreach ( $resume_ids as $resume_id ) {
				update_post_meta( (int) $resume_id, '_wcb_resume_public', '0' );
			}
		} while ( 500 === $wcb_batch_size );
	}

	/**
	 * Add a FULLTEXT index on `wp_posts(post_title)` so the WCB listings
	 * search endpoints can use MATCH() AGAINST() at index speed instead of
	 * LIKE '%term%' full scans.
	 *
	 * Touching a WP core table is unusual but justified here: the search
	 * surface is plugin-owned and the index is opt-in, non-destructive, and
	 * benefits every plugin that searches by title. The information_schema
	 * existence check makes re-runs no-ops. The ALTER itself runs online on
	 * InnoDB (MySQL 5.6+ / MariaDB 10.0.5+) so production sites see no
	 * write blocking during the migration.
	 *
	 * Engine guard: skipped on MyISAM or storage engines that don't support
	 * FULLTEXT on the underlying table. Callers fall back to LIKE in that
	 * case via `posts_search_uses_fulltext()`.
	 *
	 * @since  1.2.6
	 * @return void
	 */
	private static function migrate_add_fulltext_post_title(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$engine = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
				DB_NAME,
				$wpdb->posts
			)
		);
		if ( '' === $engine || 'InnoDB' !== $engine ) {
			// Persist the gate so the runtime LIKE-fallback knows to stay
			// on the LIKE path and doesn't speculatively issue MATCH().
			update_option( 'wcb_posts_fulltext_supported', false, false );
			return;
		}

		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(1) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$wpdb->posts,
				'wcb_post_title_ft'
			)
		);
		if ( 0 === $exists ) {
			$wpdb->query( "ALTER TABLE {$wpdb->posts} ADD FULLTEXT KEY wcb_post_title_ft (post_title)" );
		}
		// phpcs:enable

		update_option( 'wcb_posts_fulltext_supported', true, false );
	}

	/**
	 * Add a composite (meta_key, meta_value) index to wp_postmeta.
	 *
	 * Applications link to jobs/candidates only via the `_wcb_job_id` /
	 * `_wcb_candidate_id` postmeta and are filtered by the universal
	 * `_wcb_status` key. Core's `wp_postmeta` ships only `KEY meta_key(191)`,
	 * so `WHERE meta_key = '_wcb_job_id' AND meta_value = <id>` scans every row
	 * carrying that key (all applications). The prefixed composite index makes
	 * those equality lookups sargable — the fix for T10 (measured 122ms >50ms
	 * budget at 50k applications). Index name is namespaced and dropped on
	 * uninstall so it never orphans on a shared core table.
	 *
	 * `meta_value(20)` fully covers the numeric IDs / short status slugs these
	 * WCB keys hold; a wider prefix would bloat the index for no lookup gain.
	 *
	 * @since  1.2.8
	 * @return void
	 */
	private static function migrate_add_postmeta_key_value_index(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(1) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$wpdb->postmeta,
				'wcb_meta_key_value'
			)
		);
		if ( 0 === $exists ) {
			$wpdb->query( "ALTER TABLE {$wpdb->postmeta} ADD KEY wcb_meta_key_value (meta_key(191), meta_value(20))" );
		}
		// phpcs:enable
	}

	/**
	 * Add a single-column index to `wcb_notifications_log` on existing installs.
	 *
	 * The table grows one row per email sent, so every column it is filtered or
	 * pruned by needs a key: `status` (the admin email-log filter, 1.2.9) and
	 * `sent_at` (the retention prune, 1.3.7). Fresh installs get both from
	 * `create_tables()`. Guarded on `information_schema`, so re-runs are no-ops.
	 *
	 * @since  1.3.7
	 * @param  string $column Column to index; the key takes the same name.
	 * @return void
	 */
	private static function ensure_notifications_log_key( string $column ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wcb_notifications_log';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(1) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$table,
				$column
			)
		);
		if ( 0 === $exists ) {
			$wpdb->query( "ALTER TABLE {$table} ADD KEY {$column} ({$column})" );
		}
		// phpcs:enable
	}

	/**
	 * Stamp `_wcb_company_id` onto jobs that were created without it.
	 *
	 * Before 1.7.1 the job-create endpoint read the poster's `_wcb_company_id`
	 * user meta raw. Employers whose company came from an import, an admin or a
	 * migration only ever had the post-side link, so their jobs were saved
	 * unlinked — and the moment the dashboard self-healed the user meta, My Jobs
	 * switched to the company-scoped query and those jobs vanished.
	 *
	 * Paged rather than drained: jobs whose author resolves to no company
	 * (imports, deleted employers, admin-authored listings) are never stamped, so
	 * a NOT-EXISTS drain would re-fetch the same rows forever. The offset advances
	 * by the number of rows skipped — stamped rows leave the result set, so the
	 * skipped ones sit at the head of the next page. Capped at 200 passes; on a
	 * board past that size the tail is picked up by
	 * {@see \WCB\Api\Endpoints\EmployersEndpoint::backfill_orphan_jobs()} the next
	 * time the employer saves their company profile.
	 *
	 * @since  1.7.1
	 * @return void
	 */
	private static function migrate_orphan_job_company_links(): void {
		$author_memo  = array();
		$company_memo = array();
		$offset       = 0;

		for ( $pass = 0; $pass < 200; $pass++ ) {
			$job_ids = get_posts(
				array(
					'post_type'      => 'wcb_job',
					'post_status'    => 'any',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- paged batch; one-time migration.
					'posts_per_page' => 500,
					'offset'         => $offset,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time migration.
						'relation' => 'OR',
						array(
							'key'     => '_wcb_company_id',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_wcb_company_id',
							'value'   => array( '', '0' ),
							'compare' => 'IN',
						),
					),
				)
			);

			if ( ! $job_ids ) {
				return;
			}

			_prime_post_caches( $job_ids, false, false );

			$skipped = 0;
			foreach ( $job_ids as $job_id ) {
				if ( CompanyMetaShape::imported_from_wpjm( (int) $job_id ) ) {
					++$skipped;
					continue;
				}
				$author_id = (int) get_post_field( 'post_author', (int) $job_id );

				if ( ! isset( $author_memo[ $author_id ] ) ) {
					$author_memo[ $author_id ] = CompanyMetaShape::resolve_company_id( $author_id );
				}
				$company_id = $author_memo[ $author_id ];

				if ( $company_id <= 0 ) {
					++$skipped;
					continue;
				}

				if ( ! isset( $company_memo[ $company_id ] ) ) {
					// Raw post_title — see the note in AdminMetaBoxes::save_job_meta.
					// This backfill rewrites the meta for EVERY job on the site, so
					// using get_the_title() here corrupted names that were already
					// correct, on upgrade, for any company with & < > or quotes.
					$wcb_company_post            = get_post( $company_id );
					$company_memo[ $company_id ] = $wcb_company_post ? $wcb_company_post->post_title : '';
				}

				update_post_meta( (int) $job_id, '_wcb_company_id', $company_id );
				update_post_meta( (int) $job_id, '_wcb_company_name', $company_memo[ $company_id ] );
			}

			if ( count( $job_ids ) < 500 ) {
				return;
			}

			$offset += $skipped;
		}
	}

	/**
	 * Move the company-archive page off the slug the CPT archive owns.
	 *
	 * `wcb_company` registers `has_archive => 'companies'`, so a page whose slug
	 * is also `companies` loses: WordPress serves the post-type archive and the
	 * page never renders. Renaming it breaks no working link precisely because
	 * the page was never reachable at that URL - the archive answered instead,
	 * and it still will.
	 *
	 * Only the page the settings actually point at is touched, only when its
	 * slug is the colliding one, and only when the target slug is free.
	 * Pages::CANONICAL_SLUGS already expects `find-companies` for this key, so
	 * its resolver starts working rather than being permanently unreachable.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	private static function migrate_company_archive_page_slug(): void {
		$settings = get_option( 'wcb_settings', array() );
		$settings = is_string( $settings ) ? json_decode( $settings, true ) : $settings;
		$page_id  = is_array( $settings ) ? (int) ( $settings['company_archive_page'] ?? 0 ) : 0;

		if ( $page_id <= 0 ) {
			return;
		}

		$page = get_post( $page_id );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return;
		}

		$archive_slug = 'companies';
		$post_type    = get_post_type_object( 'wcb_company' );
		if ( $post_type && is_string( $post_type->has_archive ) && '' !== $post_type->has_archive ) {
			$archive_slug = $post_type->has_archive;
		}

		if ( $page->post_name !== $archive_slug ) {
			return;
		}

		if ( get_page_by_path( 'find-companies' ) ) {
			return;
		}

		wp_update_post(
			array(
				'ID'        => $page_id,
				'post_name' => 'find-companies',
			)
		);
	}
}
