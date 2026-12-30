<?php
/**
 * Block render: wp-career-board/employer-dashboard — sidebar layout employer interface.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// Opening it, not managing a company: an employer whose account waits to be deleted must reach Cancel deletion here.
$wcb_can_open = \WCB\Core\Access::can( 'wcb/access-employer-dashboard' ) || \WCB\Core\Access::can( 'wcb/manage-company' );
// The identity line names the user's real role (site admin, employer).
$wcb_role_labels = array(
	/* translators: 1: the user's role on the board, 2: company name. */
	'at'   => sprintf( _x( '%1$s · %2$s', 'member role at company', 'wp-career-board' ), \WCB\Core\Roles::current_member_label(), '%s' ),
	'role' => \WCB\Core\Roles::current_member_label(),
);

if ( ! is_user_logged_in() ) {
	$wcb_gate = array(
		'icon'    => 'briefcase',
		'title'   => __( 'Employer dashboard', 'wp-career-board' ),
		'signup'  => \WCB\Admin\Pages::get_id( 'employer_registration_page' ),
		'message' => __( 'Sign in to post jobs and review applicants.', 'wp-career-board' ),
		'actions' => array(
			array(
				'label'   => __( 'Sign in', 'wp-career-board' ),
				'url'     => wp_login_url( (string) get_permalink() ),
				'primary' => true,
			),
		),
	);
	require WCB_DIR . 'templates/parts/dashboard-gate.php';
	return;
}

if ( ! $wcb_can_open ) {
	$wcb_emp_reg_page   = \WCB\Admin\Pages::get_id( 'employer_registration_page' );
	$wcb_cand_dash_page = \WCB\Admin\Pages::get_id( 'candidate_dashboard_page' );
	// A candidate account can't become an employer (registration refuses it).
	$wcb_is_candidate = in_array( 'wcb_candidate', (array) wp_get_current_user()->roles, true );
	$wcb_resumes_on   = (bool) apply_filters( 'wcb_pro_resumes_enabled', false );
	$wcb_gate         = array(
		'icon'    => 'briefcase',
		'title'   => __( 'Employer dashboard', 'wp-career-board' ),
		'message' => match ( true ) {
			// Resumes are a Pro module: name them only when the site has it.
			$wcb_is_candidate && $wcb_resumes_on => __( 'The employer dashboard is for employers. This is a candidate account: manage your applications and resumes from your candidate dashboard, or sign in with an employer account to hire.', 'wp-career-board' ),
			$wcb_is_candidate => __( 'The employer dashboard is for employers. This is a candidate account: manage your applications from your candidate dashboard, or sign in with an employer account to hire.', 'wp-career-board' ),
			'' !== \WCB\Core\Roles::moderation_queue_url() => __( 'You review jobs on this board. The employer dashboard is for employers who post them.', 'wp-career-board' ),
			$wcb_resumes_on => __( 'The employer dashboard is for employers. If you are hiring, register as an employer. Otherwise, manage your applications and resumes from your candidate dashboard.', 'wp-career-board' ),
			default => __( 'The employer dashboard is for employers. If you are hiring, register as an employer. Otherwise, manage your applications from your candidate dashboard.', 'wp-career-board' ),
		},
		'actions' => array(),
	);
	if ( '' !== \WCB\Core\Roles::moderation_queue_url() ) {
		$wcb_gate['actions'][] = array(
			'label'   => __( 'Review jobs', 'wp-career-board' ),
			'url'     => \WCB\Core\Roles::moderation_queue_url(),
			'primary' => true,
		);
	}
	if ( $wcb_emp_reg_page > 0 && ! $wcb_is_candidate ) {
		$wcb_gate['actions'][] = array(
			'label'   => __( 'Register as an employer', 'wp-career-board' ),
			'url'     => (string) get_permalink( $wcb_emp_reg_page ),
			'primary' => '' === \WCB\Core\Roles::moderation_queue_url(), // One primary: Review jobs, when shown.
		);
	}
	// A moderator gets the queue and 'Register as an employer', not candidate links.
	if ( $wcb_cand_dash_page > 0 && '' === \WCB\Core\Roles::moderation_queue_url() ) {
		$wcb_gate['actions'][] = array(
			'label' => __( 'Go to Candidate Dashboard', 'wp-career-board' ),
			'url'   => (string) get_permalink( $wcb_cand_dash_page ),
		);
	}
	require WCB_DIR . 'templates/parts/dashboard-gate.php';
	return;
}

// Shared confirm-modal — used by closeJob() in view.js.
wp_enqueue_style( 'wcb-confirm-modal' );
wp_enqueue_script( 'wcb-confirm-modal' );

$wcb_employer_id = get_current_user_id();
$wcb_company_id  = \WCB\Core\CompanyMetaShape::resolve_company_id( $wcb_employer_id );
$wcb_company     = $wcb_company_id ? get_post( $wcb_company_id ) : null;
$wcb_companies   = \WCB\Modules\Employers\EmployersModule::owned_companies( $wcb_employer_id );
// Companies this employer runs but did not create (co-owner, 1.8.6), for the My Jobs hint.
_prime_post_caches( array_keys( $wcb_companies ), false, false );
$wcb_co_owned = array_filter( $wcb_companies, static fn ( $name, $id ): bool => (int) get_post_field( 'post_author', (int) $id ) !== $wcb_employer_id, ARRAY_FILTER_USE_BOTH );

// The main company stays in the sidebar, the Public Page link and Post a Job.
$wcb_main_company_id = $wcb_company_id;
$wcb_main_name       = $wcb_company instanceof \WP_Post ? \WCB\Core\Text::title( $wcb_company->post_title ) : '';
$wcb_main_logo       = $wcb_company_id ? (string) get_the_post_thumbnail_url( $wcb_company_id, 'medium' ) : '';

// Company Profile edits another company the employer runs (?company=<id>) or
// adds one (?company=new). Loaded from the server, so its custom fields and
// description are that company's, never the main one's.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only param, checked against owned_companies().
$wcb_company_param  = sanitize_key( wp_unslash( $_GET['company'] ?? '' ) );
$wcb_adding_company = 'new' === $wcb_company_param;
if ( $wcb_adding_company ) {
	$wcb_company_id = 0;
	$wcb_company    = null;
} elseif ( isset( $wcb_companies[ absint( $wcb_company_param ) ] ) ) {
	$wcb_company_id = absint( $wcb_company_param );
	$wcb_company    = get_post( $wcb_company_id );
}
$wcb_profile_view = '' !== $wcb_company_param;

$wcb_company_name    = $wcb_company instanceof \WP_Post ? \WCB\Core\Text::title( $wcb_company->post_title ) : '';
$wcb_company_desc    = $wcb_company instanceof \WP_Post ? $wcb_company->post_content : '';
$wcb_company_tagline = $wcb_company_id ? \WCB\Core\Text::title( (string) get_post_meta( $wcb_company_id, '_wcb_tagline', true ) ) : '';
$wcb_company_site    = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_website', true ) : '';
$wcb_company_ind     = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_industry', true ) : '';
$wcb_company_size    = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_company_size', true ) : '';
$wcb_company_hq      = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_hq_location', true ) : '';
$wcb_company_type    = $wcb_company_id ? \WCB\Core\CompanyMetaShape::type_slug( (string) get_post_meta( $wcb_company_id, '_wcb_company_type', true ) ) : '';

// Pro signals its notifications module through the wcb_module_renders slot; when
// present, the dashboard shows a Notifications item in the ACCOUNT nav whose panel
// renders that markup (trusted plugin Interactivity HTML — emitted as-is below,
// since wp_kses_post would strip the <template>/data-wp-each loop).
$wcb_module_renders = (array) apply_filters( 'wcb_module_renders', array(), 'employer-dashboard' );
$wcb_bell_enabled   = ! empty( $wcb_module_renders['notifications_bell'] );
// Pro's Credits tab (balance, buying, receipts, history).
$wcb_credits_panel   = (string) ( $wcb_module_renders['credits_panel'] ?? '' );
$wcb_company_founded = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_founded', true ) : '';
$wcb_company_li      = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_linkedin', true ) : '';
$wcb_company_tw      = $wcb_company_id ? (string) get_post_meta( $wcb_company_id, '_wcb_twitter', true ) : '';
$wcb_company_logo    = $wcb_company_id ? (string) get_the_post_thumbnail_url( $wcb_company_id, 'medium' ) : '';

$wcb_company_url = $wcb_main_company_id ? (string) get_permalink( $wcb_main_company_id ) : '';

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only param, no state mutation.
$wcb_apps_job_id = absint( wp_unslash( $_GET['job_apps'] ?? '0' ) );
// A bell link to a job deleted since opens the overview, not an empty Applications view.
if ( $wcb_apps_job_id && ( 'wcb_job' !== get_post_type( $wcb_apps_job_id ) || 'trash' === get_post_status( $wcb_apps_job_id ) ) ) {
	$wcb_apps_job_id = 0;
}
$wcb_dashboard_url = (string) get_permalink();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only param, no state mutation.
$wcb_edit_job_id = absint( wp_unslash( $_GET['edit'] ?? '0' ) );

// Every header number, list and the company filter share one scope: jobs the
// employer posted or that belong to a company they run (job_scope_sql()).
$wcb_counts = \WCB\Modules\Employers\EmployersModule::dashboard_counts( $wcb_employer_id );

/*
 * Jobs carrying at least one application, behind the Applications job-selector
 * hint. Each sentence MUST be pre-pluralised here: view.js is a script module and
 * cannot call _n(), and choosing between a seeded singular/plural pair with
 * `count === 1` is only correct in 2-form locales (pl needs 2/5/22, ru 1/2/5, ar
 * six). One pair per company filter value ('0' = all companies) so the hint
 * follows the filter; each counts matches FOUND, not the rows the client loaded.
 */
$wcb_apps_hint  = static fn ( int $n ): array => array(
	/* translators: %1$s: number of jobs that have applications, already localised. */
	'label'    => sprintf( _n( '%1$s job with applications', '%1$s jobs with applications', $n, 'wp-career-board' ), number_format_i18n( $n ) ),
	/* translators: 1: number of jobs matching the search (filled in client-side). 2: total number of jobs, already localised. */
	'filtered' => sprintf( _n( '%1$s of %2$s job', '%1$s of %2$s jobs', $n, 'wp-career-board' ), '%1$s', number_format_i18n( $n ) ),
);
$wcb_apps_hints = array( '0' => $wcb_apps_hint( (int) array_sum( $wcb_counts['jobs_with_apps'] ) ) );
foreach ( array_keys( $wcb_companies ) as $wcb_cid ) {
	$wcb_apps_hints[ (string) $wcb_cid ] = $wcb_apps_hint( $wcb_counts['jobs_with_apps'][ $wcb_cid ] ?? 0 );
}

// Credits — both figures are known at render time, so their plural sentences are
// resolved here with the real count instead of being guessed client-side.
$wcb_credit_balance = (int) apply_filters( 'wcb_employer_credit_balance', 0, $wcb_employer_id );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
$wcb_credits_added = isset( $_GET['wcb_credits_added'] ) ? max( 0, (int) $_GET['wcb_credits_added'] ) : 0;

// One check for the Credits nav item, Overview tile and panel; a hidden tab's hash opens Overview.
$wcb_show_credits = \WCB\Modules\Employers\EmployersModule::shows_credits( $wcb_employer_id, $wcb_credits_added );

// Company-size slug → translated label map. Defined once here so it can both seed
// the Interactivity state (for the Live Preview chip, which must show the label,
// never the raw slug) and populate the size <select> below without duplication.
$wcb_size_options = array(
	'1-10'      => __( '1-10 employees', 'wp-career-board' ),
	'11-50'     => __( '11-50 employees', 'wp-career-board' ),
	'51-200'    => __( '51-200 employees', 'wp-career-board' ),
	'201-500'   => __( '201-500 employees', 'wp-career-board' ),
	'501-1000'  => __( '501-1,000 employees', 'wp-career-board' ),
	'1001-5000' => __( '1,001-5,000 employees', 'wp-career-board' ),
	'5000+'     => __( '5,000+ employees', 'wp-career-board' ),
);

// Gated on the Pro filter, not post_type_exists(): Free registers wcb_resume
// itself, while resume bookmarks and their REST routes ship only in Pro.
$wcb_saved_resumes_enabled = (bool) apply_filters( 'wcb_pro_resumes_enabled', false );

wp_interactivity_state(
	'wcb-employer-dashboard',
	array(
		// Site locale as a BCP-47 tag. view.js feeds this to Intl.NumberFormat so
		// counts format against the SITE locale, never the visitor's browser locale.
		'locale'                => \WCB\Core\SalaryFormat::locale(),
		'currentView'           => $wcb_apps_job_id > 0 ? 'applications' : ( $wcb_edit_job_id > 0 ? 'post-job' : ( $wcb_profile_view ? 'company' : 'overview' ) ),
		'jobFilter'             => 'all',
		'jobSearch'             => '',
		'jobSort'               => 'date',
		'appsFilter'            => 'all',
		'selectedAppId'         => null,
		'allApplications'       => array(),
		'jobs'                  => array(),
		'ssrTotalJobs'          => $wcb_counts['total_jobs'],
		'ssrPublishedJobs'      => $wcb_counts['live_jobs'],
		'ssrTotalApps'          => $wcb_counts['total_apps'],
		'ssrNewThisWeek'        => $wcb_counts['new_apps'],
		'appsSinceDays'         => 0,
		// Needs attention: applications not reviewed yet, and live jobs whose
		// deadline (a site-calendar Y-m-d) falls within the next 7 days.
		'awaitingApps'          => $wcb_counts['awaiting_apps'],
		'awaitingAppsLabel'     => sprintf(
			/* translators: %s: number of applications, already localised. */
			_n( '%s application waiting for review', '%s applications waiting for review', $wcb_counts['awaiting_apps'], 'wp-career-board' ),
			number_format_i18n( $wcb_counts['awaiting_apps'] )
		),
		'siteToday'             => \WCB\Core\Time::today(),
		'siteSoon'              => ( new \DateTimeImmutable( \WCB\Core\Time::today() ) )->modify( '+7 days' )->format( 'Y-m-d' ),
		// Company filter for My Jobs + Applications (0 = all companies). The
		// select only renders when the employer runs more than one company.
		'companyFilter'         => 0,
		'appsHints'             => $wcb_apps_hints,
		'loading'               => true,
		'error'                 => '',
		// A co-owner with no company of their own still runs a company (1.8.6).
		'noCompany'             => ! $wcb_companies,
		'mainCompanyId'         => $wcb_main_company_id,
		'mainCompanyName'       => $wcb_main_name,
		'mainLogoUrl'           => $wcb_main_logo,
		'companies'             => \WCB\Modules\Employers\EmployersModule::company_cards( $wcb_employer_id ),
		'companyBusy'           => 0,
		'apiBase'               => untrailingslashit( rest_url( 'wcb/v1' ) ),
		'nonce'                 => wp_create_nonce( 'wp_rest' ),
		'employerId'            => get_current_user_id(),
		// My Saves state - any logged-in user can bookmark jobs / companies /
		// resumes; employer dashboard surfaces those three lists in the
		// MY SAVES sidebar group (mirrors the candidate-dashboard pattern).
		'savedJobs'             => array(),
		'savedJobsLoading'      => false,
		'savedJobsError'        => '',
		'savedJobsCount'        => count( \WCB\Core\Blocks::saved_ids( get_current_user_id(), 'wcb_job' ) ),
		'savedCompanies'        => array(),
		'savedCompaniesLoading' => false,
		'savedCompaniesError'   => '',
		'savedCompaniesCount'   => count( \WCB\Core\Blocks::saved_ids( get_current_user_id(), 'wcb_company' ) ),
		'savedResumes'          => array(),
		'savedResumesLoading'   => false,
		'savedResumesError'     => '',
		'savedResumesCount'     => $wcb_saved_resumes_enabled
			? count( \WCB\Core\Blocks::saved_ids( get_current_user_id(), 'wcb_resume' ) )
			: 0,
		'companyId'             => $wcb_company_id,
		// Co-owners (1.8.6): listed for everyone who runs the company; managed by its creator or an admin.
		'companyOwners'         => $wcb_company_id ? \WCB\Modules\Employers\EmployersModule::company_owners( $wcb_company_id ) : array(),
		'canManageOwners'       => $wcb_company instanceof \WP_Post && ( (int) $wcb_company->post_author === get_current_user_id() || \WCB\Core\Access::can( 'wcb/manage-settings' ) ),
		'ownerSearch'           => '',
		'ownerResults'          => array(),
		'ownerError'            => '',
		'ownerBusy'             => false,
		'companyName'           => $wcb_company_name,
		'companyDesc'           => $wcb_company_desc,
		'companyTagline'        => $wcb_company_tagline,
		'companySite'           => $wcb_company_site,
		'companyIndustry'       => $wcb_company_ind,
		'industryLabels'        => \WCB\Core\Industries::all(),
		'companySize'           => $wcb_company_size,
		'companySizeLabels'     => $wcb_size_options,
		'companyHq'             => $wcb_company_hq,
		'companyType'           => $wcb_company_type,
		'companyFounded'        => $wcb_company_founded,
		'companyLinkedin'       => $wcb_company_li,
		'companyTwitter'        => $wcb_company_tw,
		'companyLogoUrl'        => $wcb_company_logo,
		'logoUploading'         => false,
		'saving'                => false,
		'saved'                 => false,
		'dashboardUrl'          => $wcb_dashboard_url,
		'customFields'          => (object) (
			$wcb_company_id > 0
				? \WCB\Core\FormCustomFields::load_values(
					(array) apply_filters( 'wcb_company_form_fields', array(), $wcb_company_id ),
					$wcb_company_id
				)
				: array()
		),
		'appsJobId'             => $wcb_apps_job_id,
		'appsJobTitle'          => '',
		'appsLoaded'            => false,
		'appsJobSearch'         => '',
		// Applications tab layout — list (split panel) vs board (Kanban by
		// status). draggingAppId holds the app id mid drag-and-drop.
		'appsLayout'            => 'list',
		'appNotes'              => array(),
		'noteDraft'             => '',
		'ratingStars'           => array_map(
			static fn ( int $n ): array => array(
				'value' => $n,
				/* translators: %d: star rating 1-5. */
				'label' => sprintf( _n( '%d star', '%d stars', $n, 'wp-career-board' ), $n ),
			),
			range( 1, 5 )
		),
		'draggingAppId'         => 0,
		'applications'          => array(),
		'appsPage'              => 1,
		'appsHasMore'           => false,
		'appsLoadingMore'       => false,
		'appsCounts'            => array(
			'total'     => 0,
			'by_status' => new \stdClass(),
		),
		'appsLoading'           => false,
		// Statuses the employer can pick; anything else (withdrawn, job removed)
		// is shown as a read-only badge.
		'actionableStatuses'    => \WCB\Modules\Applications\ApplicationStatus::employer_actionable(),
		'appsError'             => '',
		'employerEmail'         => wp_get_current_user()->user_email,
		'displayName'           => \WCB\Core\Text::title( wp_get_current_user()->display_name ),
		// Account Settings panel — editable display name + email + password.
		'accountName'           => \WCB\Core\Text::title( wp_get_current_user()->display_name ),
		'accountEmail'          => wp_get_current_user()->user_email,
		'accountEmailSaved'     => wp_get_current_user()->user_email,
		'accountEmailPassword'  => '',
		'curPassword'           => '',
		'newPassword'           => '',
		'confPassword'          => '',
		'accountMsg'            => '',
		'accountMsgType'        => '',
		'accountSaving'         => false,
		// Inline confirmation shown after changing an applicant's status.
		'statusMsg'             => '',
		'statusMsgAppId'        => null,
		'pwMsg'                 => '',
		'pwMsgType'             => '',
		'pwSaving'              => false,
		'passwordResetUrl'      => wp_lostpassword_url( $wcb_dashboard_url ),
		'creditBalance'         => $wcb_credit_balance,
		'creditPurchaseUrl'     => (string) apply_filters( 'wcb_credit_purchase_url', '' ),
		'buyUrl'                => '',
		// Paid Featured upgrade (Pro prices it; 0 hides the Feature action).
		'featuredCost'          => (int) apply_filters( 'wcb_featured_upgrade_cost', 0 ),
		'creditsEnabled'        => $wcb_show_credits,
		// Low-balance threshold — Pro returns the admin-configured value, Free
		// defaults to 0 (no warning). When balance dips below the threshold
		// dashboard renders a subtle banner pointing at the Buy Credits page.
		'creditLowThreshold'    => (int) apply_filters( 'wcb_credit_low_threshold', 0 ),
		// A brand-new employer holds 0 credits without being low on anything, and may be
		// posting to free boards: warn only someone who has held credits before.
		'creditHasHistory'      => (bool) apply_filters( 'wcb_employer_credit_has_history', false, $wcb_employer_id ),
		// Post-purchase success — set when the checkout redirect lands the
		// employer back on the dashboard with ?wcb_credits_added=N. Banner
		// auto-dismisses on first interaction so the message doesn't linger.
		'creditsJustAdded'      => $wcb_credits_added,
		'bellNotifications'     => array(),
		'bellUnreadCount'       => 0,
		'bellLoading'           => false,
		'bellEnabled'           => $wcb_bell_enabled,
		// AI applicant ranking — Pro answers wcb_ai_ranking_available and serves
		// the /ai/ranked-applications/{id} route; Free only surfaces the button.
		'aiRanking'             => (bool) apply_filters( 'wcb_ai_ranking_available', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		'aiRanked'              => false,
		'aiRankLoading'         => false,
		// Every user-facing string view.js renders. view.js reads these through
		// its t( key, fallback ) helper — the view script is a script module and
		// cannot load JED translations, so PHP is the only translation seam.
		'i18n'                  => array(
			// Errors + connection failures.
			'errorLoadJobs'            => __( 'Could not load your jobs.', 'wp-career-board' ),
			'errorLoadApps'            => __( 'Could not load applications.', 'wp-career-board' ),
			'errorConnectionApps'      => __( 'Connection error loading applications.', 'wp-career-board' ),
			'errorCompanyNameRequired' => __( 'Company name is required.', 'wp-career-board' ),
			'errorWebAddress'          => __( 'Enter a full web address, like https://example.com', 'wp-career-board' ),
			'errorSaveProfile'         => __( 'Could not save profile. Please try again.', 'wp-career-board' ),
			'errorSaveLogo'            => __( 'Please save your company profile before uploading a logo.', 'wp-career-board' ),
			'errorConnection'          => __( 'Connection error. Please check your network and try again.', 'wp-career-board' ),
			'errorConnectionShort'     => __( 'Connection error.', 'wp-career-board' ),
			'errorConnectionRetry'     => __( 'Connection error. Please try again.', 'wp-career-board' ),
			'errorLoadSavedJobs'       => __( 'Could not load saved jobs.', 'wp-career-board' ),
			'errorLoadSavedCompanies'  => __( 'Could not load saved companies.', 'wp-career-board' ),
			'errorLoadSavedResumes'    => __( 'Could not load saved resumes.', 'wp-career-board' ),

			// Confirm dialogs.
			'confirmClearAllTitle'     => __( 'Clear all notifications?', 'wp-career-board' ),
			'confirmClearAllMsg'       => __( 'This permanently removes all of your notifications. This cannot be undone.', 'wp-career-board' ),
			'clearAll'                 => __( 'Clear all', 'wp-career-board' ),
			'confirmCloseTitle'        => __( 'Close this job?', 'wp-career-board' ),
			'confirmCloseJob'          => __( 'It leaves the job listings and stops taking applications. Applicants you have not hired or rejected are told the position is closed.', 'wp-career-board' ),
			/* translators: %s: company name */
			'employerAt'               => $wcb_role_labels['at'],
			'employerRole'             => $wcb_role_labels['role'],
			/* translators: %s: name of the item the menu acts on (a job, resume or company). */
			'moreActionsFor'           => __( 'More actions for %s', 'wp-career-board' ),
			'allJobs'                  => __( 'All jobs', 'wp-career-board' ),
			/* translators: %s: a date, already formatted for the site. */
			'closesOn'                 => __( 'Closes %s', 'wp-career-board' ),
			'noAppsStatus'             => __( 'No applications with this status.', 'wp-career-board' ),
			'noAppsThisWeek'           => __( 'No applications this week.', 'wp-career-board' ),
			'removeCompanyTitle'       => __( 'Remove this company?', 'wp-career-board' ),
			'removeCompanyText'        => __( 'Its page goes offline and its live jobs close; their applicants are told. Jobs waiting for review go back to draft. A site admin can restore the company, but closed jobs stay closed until you reopen them.', 'wp-career-board' ),
			'removeCompanyButton'      => __( 'Remove company', 'wp-career-board' ),
			'confirmCloseConfirm'      => __( 'Close job', 'wp-career-board' ),

			// Nav / tab labels.
			'overview'                 => __( 'Overview', 'wp-career-board' ),
			'myJobs'                   => __( 'My Jobs', 'wp-career-board' ),
			'applications'             => __( 'Applications', 'wp-career-board' ),
			'profile'                  => __( 'Profile', 'wp-career-board' ),
			'postAJob'                 => __( 'Post a job', 'wp-career-board' ),
			'dashboard'                => __( 'Dashboard', 'wp-career-board' ),
			'tabCompanies'             => __( 'Companies', 'wp-career-board' ),
			'tabSavedJobs'             => __( 'Saved jobs', 'wp-career-board' ),
			'tabSavedCompanies'        => __( 'Saved companies', 'wp-career-board' ),
			'tabSavedResumes'          => __( 'Saved resumes', 'wp-career-board' ),
			'tabSettings'              => __( 'Settings', 'wp-career-board' ),
			'tabNotifications'         => __( 'Notifications', 'wp-career-board' ),
			'tabCredits'               => __( 'Credits', 'wp-career-board' ),

			// Logo upload button.
			'logoUploading'            => __( 'Uploading…', 'wp-career-board' ),
			'logoChange'               => __( 'Change Logo', 'wp-career-board' ),
			'logoUpload'               => __( 'Upload Logo', 'wp-career-board' ),

			/* translators: %1$s: applicant name. */
			'viewApplicationFrom'      => __( 'View application from %1$s', 'wp-career-board' ),
			// Credits banners — both counts are known at render time, so their
			// plural forms are resolved here instead of guessed client-side.
			'creditsAddedMessage'      => sprintf(
				/* translators: %1$s: number of credits added to the employer's balance, already localised. */
				_n( '%1$s credit added to your balance.', '%1$s credits added to your balance.', $wcb_credits_added, 'wp-career-board' ),
				number_format_i18n( $wcb_credits_added )
			),
			'lowBalanceMessage'        => sprintf(
				/* translators: %1$s: number of credits left on the employer's balance, already localised. */
				_n( 'Low balance: %1$s credit left.', 'Low balance: %1$s credits left.', $wcb_credit_balance, 'wp-career-board' ),
				number_format_i18n( $wcb_credit_balance )
			),

			// AI ranking.
			'aiRankButton'             => __( 'Rank by AI fit', 'wp-career-board' ),
			'aiRankingLabel'           => __( 'Ranking…', 'wp-career-board' ),
			/* translators: %1$s: match score from 0 to 100, already localised. Move the percent sign, or add a space before it, as your locale requires. */
			'aiScorePercent'           => __( '%1$s%', 'wp-career-board' ),
			'aiNotScored'              => __( 'Not scored', 'wp-career-board' ),

			// Application status labels (board columns).
			'statusSubmitted'          => __( 'Submitted', 'wp-career-board' ),
			/* translators: %s: number of applications. */
			'boardNotShown'            => __( 'Not on the board (closed, withdrawn or removed): %s', 'wp-career-board' ),
			/* translators: %s: applicant's name. */
			'withdrawnTitle'           => __( '%s withdrew this application.', 'wp-career-board' ),
			/* translators: %s: applicant's name. */
			'confirmHiredTitle'        => __( 'Mark %s as Hired?', 'wp-career-board' ),
			/* translators: %s: applicant's name. */
			'confirmRejectedTitle'     => __( 'Mark %s as Rejected?', 'wp-career-board' ),
			/* translators: %s: applicant's name. */
			'confirmHiredMsg'          => __( '%s gets an email saying they were hired. You cannot undo this.', 'wp-career-board' ),
			/* translators: %s: applicant's name. */
			'confirmRejectedMsg'       => __( '%s gets an email saying they were not selected. You cannot undo this.', 'wp-career-board' ),
			'confirmHiredCta'          => __( 'Mark Hired', 'wp-career-board' ),
			'confirmRejectedCta'       => __( 'Mark Rejected', 'wp-career-board' ),
			'ownerCreator'             => __( 'Created the company', 'wp-career-board' ),
			'ownerCoOwner'             => __( 'Co-owner', 'wp-career-board' ),
			'ownerNoMatch'             => __( 'No Employer account matches that name or email.', 'wp-career-board' ),
			/* translators: %s: person's name. */
			'ownerRemoveLabel'         => __( 'Remove %s as co-owner', 'wp-career-board' ),
			/* translators: %s: person's name. */
			'ownerAddLabel'            => __( 'Add %s as co-owner', 'wp-career-board' ),
			'statusReviewing'          => __( 'Reviewing', 'wp-career-board' ),
			'statusShortlisted'        => __( 'Shortlisted', 'wp-career-board' ),
			'statusHired'              => __( 'Hired', 'wp-career-board' ),
			'statusRejected'           => __( 'Rejected', 'wp-career-board' ),

			// Job status labels used by the optimistic close/reopen updates.
			'jobStatusClosed'          => __( 'Closed', 'wp-career-board' ),
			'jobStatusScheduled'       => __( 'Scheduled', 'wp-career-board' ),
			'jobStatusPending'         => __( 'Pending', 'wp-career-board' ),
			'jobStatusPublished'       => __( 'Published', 'wp-career-board' ),
			'jobStatusDraft'           => __( 'Draft', 'wp-career-board' ),
			'jobStatusExpired'         => __( 'Expired', 'wp-career-board' ),
			'jobStatusRejected'        => __( 'Rejected', 'wp-career-board' ),
			'jobStatusAwaitingPayment' => __( 'Awaiting payment', 'wp-career-board' ),
			/* translators: %s: number of credits. Label form: the number is filled in on the page, so one string must fit every count. */
			'confirmFeatureMsg'        => __( 'Featured jobs list first. Credits this uses from your balance: %s.', 'wp-career-board' ),
			'confirmFeatureTitle'      => __( 'Feature this job?', 'wp-career-board' ),
			'confirmFeatureConfirm'    => __( 'Feature job', 'wp-career-board' ),

			// Applicant status-change confirmation.
			'statusSaved'              => __( 'Status updated. The candidate has been notified.', 'wp-career-board' ),
			'statusUnchanged'          => __( 'No change. The candidate was not notified.', 'wp-career-board' ),
			'statusSavedGuest'         => __( 'Status updated. This applicant left no email address, so they were not notified.', 'wp-career-board' ),
			'statusError'              => __( 'Could not update the status. Please try again.', 'wp-career-board' ),

			// Account settings + password change.
			'accountUpdated'           => __( 'Account updated.', 'wp-career-board' ),
			'errorSaveAccount'         => __( 'Could not save your account.', 'wp-career-board' ),
			'pwEnterBoth'              => __( 'Enter your current and new password.', 'wp-career-board' ),
			'pwMismatch'               => __( 'New password and confirmation do not match.', 'wp-career-board' ),
			'pwUpdated'                => __( 'Password updated.', 'wp-career-board' ),
			'errorUpdatePassword'      => __( 'Could not update your password.', 'wp-career-board' ),
		),
	)
);
// Tabs this employer can use; the guard and the view module's router share it.
// Saved Jobs/Companies follow the bookmark gate (the same one as the Save
// buttons and the REST route), so an employer never gets a tab it can't fill.
$wcb_can_bookmark = \WCB\Core\Access::can( 'wcb/bookmark-jobs' );
$wcb_views        = array_values(
	array_diff(
		array( 'overview', 'jobs', 'post-job', 'applications', 'companies', 'company', 'saved-jobs', 'saved-companies', 'saved-resumes', 'settings', 'notifications', 'credits' ),
		$wcb_can_bookmark ? array() : array( 'saved-jobs', 'saved-companies' ),
		$wcb_saved_resumes_enabled ? array() : array( 'saved-resumes' ),
		$wcb_show_credits && '' !== $wcb_credits_panel ? array() : array( 'credits' ),
		$wcb_bell_enabled ? array() : array( 'notifications' )
	)
);
wp_interactivity_config( 'wcb-employer-dashboard', array( 'views' => $wcb_views ) );
\WCB\Core\DashboardTabs::print_guard(
	$wcb_views,
	'wcb_employer_view',
	$wcb_apps_job_id > 0 ? 'applications' : ( $wcb_edit_job_id > 0 ? 'post-job' : ( $wcb_profile_view ? 'company' : 'overview' ) )
);
?>
<div
	<?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-dashboard' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	data-wp-interactive="wcb-employer-dashboard"
	data-wp-init="actions.init"
>

<div class="wcb-dashboard-shell">

	<!-- SIDEBAR -->
	<aside class="wcb-sidebar" data-wp-class--wcb-nav-open="state.navOpen">
		<button type="button" class="wcb-nav-toggle"
			aria-label="<?php esc_attr_e( 'Toggle navigation', 'wp-career-board' ); ?>"
			data-wp-on--click="actions.toggleNav"
			data-wp-bind--aria-expanded="state.navOpen">
			<span data-wp-text="state.activeTabLabel"><?php esc_html_e( 'Dashboard', 'wp-career-board' ); ?></span>
			<span class="wcb-nav-toggle-icon" aria-hidden="true"></span>
		</button>
		<button type="button" class="wcb-sidebar-identity" data-wp-on--click="actions.switchToCompany">
			<span class="wcb-avatar wcb-sidebar-avatar" aria-hidden="true">
				<img class="<?php echo '' === $wcb_main_logo ? 'wcb-hidden' : ''; ?>" data-wp-class--wcb-hidden="!state.mainLogoUrl" data-wp-bind--src="state.mainLogoUrl" alt="" />
				<span data-wp-class--wcb-hidden="state.mainLogoUrl" data-wp-text="state.mainInitials"></span>
			</span>
			<span class="wcb-sidebar-identity__text">
				<span class="wcb-sidebar-identity__name" data-wp-text="state.displayName"><?php echo esc_html( wp_get_current_user()->display_name ); ?></span>
				<span class="wcb-sidebar-identity__role" data-wp-text="state.mainRoleLabel">
				<?php
				echo esc_html(
					'' !== $wcb_main_name
						? sprintf( $wcb_role_labels['at'], $wcb_main_name )
						: $wcb_role_labels['role']
				);
				?>
				</span>
			</span>
		</button>

		<?php // A nav of labelled groups: it was a tablist, which may hold only tabs, so group names were never announced. ?>
		<nav class="wcb-sidebar-nav" aria-label="<?php esc_attr_e( 'Dashboard navigation', 'wp-career-board' ); ?>">
			<button type="button" class="wcb-nav-item" id="wcb-tab-overview" aria-controls="wcb-panel-overview"
				data-wp-bind--aria-current="state.isViewOverview"
				data-wp-class--wcb-nav-active="state.isViewOverview"
				data-wp-on--click="actions.switchToOverview">
				<?php esc_html_e( 'Overview', 'wp-career-board' ); ?>
			</button>

			<div class="wcb-nav-group" role="group" aria-labelledby="wcb-nav-g-jobs">
			<span id="wcb-nav-g-jobs" class="wcb-nav-section-label"><?php esc_html_e( 'Jobs', 'wp-career-board' ); ?></span>
			<button type="button" class="wcb-nav-item" id="wcb-tab-jobs" aria-controls="wcb-panel-jobs" data-wp-bind--aria-current="state.isViewJobs" data-wp-class--wcb-nav-active="state.isViewJobs" data-wp-on--click="actions.switchToJobs">
				<?php esc_html_e( 'My Jobs', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.ssrTotalJobs" data-wp-text="state.totalJobs"></span>
			</button>
			<button type="button" class="wcb-nav-item" id="wcb-tab-postjob" aria-controls="wcb-panel-postjob" data-wp-bind--aria-current="state.isViewPostJob" data-wp-class--wcb-nav-active="state.isViewPostJob" data-wp-on--click="actions.switchToPostJob">
				<?php esc_html_e( 'Post a job', 'wp-career-board' ); ?>
			</button>
			<button type="button" class="wcb-nav-item" id="wcb-tab-apps" aria-controls="wcb-panel-apps" data-wp-bind--aria-current="state.isViewApplications" data-wp-class--wcb-nav-active="state.isViewApplications" data-wp-on--click="actions.switchToApplications">
				<?php esc_html_e( 'Applications', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.ssrTotalApps" data-wp-text="state.totalApps"></span>
			</button>

			</div>

			<div class="wcb-nav-group" role="group" aria-labelledby="wcb-nav-g-company">
			<span id="wcb-nav-g-company" class="wcb-nav-section-label"><?php esc_html_e( 'Company', 'wp-career-board' ); ?></span>
			<?php // One door to company editing: each company in the list opens its profile form (#company). ?>
			<button type="button" class="wcb-nav-item" id="wcb-tab-companies" aria-controls="wcb-panel-companies" data-wp-bind--aria-current="state.isViewCompanyArea" data-wp-class--wcb-nav-active="state.isViewCompanyArea" data-wp-on--click="actions.switchToCompanies">
				<?php esc_html_e( 'Companies', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-text="state.companies.length"><?php echo esc_html( number_format_i18n( count( $wcb_companies ) ) ); ?></span>
			</button>
			<a class="wcb-nav-item wcb-nav-item--link" href="<?php echo esc_url( $wcb_company_url ); ?>" data-wp-bind--href="state.mainCompanyUrl" data-wp-bind--hidden="!state.mainCompanyUrl" target="_blank" rel="noopener noreferrer"<?php echo $wcb_main_company_id ? '' : ' hidden'; ?>>
				<?php esc_html_e( 'Public Page', 'wp-career-board' ); ?> &#8599;
			</a>

			</div>

			<?php // Credits is one item: a divider, not a heading that repeats it; screen readers still hear "Credits". ?>
			<?php if ( $wcb_show_credits ) : ?>
			<div class="wcb-nav-group wcb-nav-group--rule" role="group" aria-labelledby="wcb-nav-g-credits">
			<span id="wcb-nav-g-credits" class="wcb-nav-section-label screen-reader-text"><?php esc_html_e( 'Credits', 'wp-career-board' ); ?></span>
				<?php if ( '' !== $wcb_credits_panel ) : ?>
			<button type="button" class="wcb-nav-item" id="wcb-tab-credits" aria-controls="wcb-panel-credits" data-wp-bind--aria-current="state.isViewCredits" data-wp-class--wcb-nav-active="state.isViewCredits" data-wp-on--click="actions.switchToCredits">
					<?php esc_html_e( 'Credits', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-text="state.creditBalanceLabel">0</span>
			</button>
				<?php else : ?>
			<span class="wcb-nav-item wcb-nav-item--static">
					<?php esc_html_e( 'Balance', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-text="state.creditBalanceLabel">0</span>
			</span>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<?php
			/*
			My Saves - any logged-in user can bookmark jobs, companies,
					or resumes. Employers are most likely to save candidate
					resumes (Saved Resumes) but jobs + companies are kept here
					too so the surface is consistent with the candidate
					dashboard. Saved Resumes hides itself when Pro's
					Resumes module is off (Free-only sites). */
			?>
			<?php $wcb_saved_tabs = count( array_intersect( $wcb_views, array( 'saved-jobs', 'saved-companies', 'saved-resumes' ) ) ); ?>
			<?php if ( $wcb_saved_tabs ) : ?>
			<div class="wcb-nav-group" role="group" aria-labelledby="wcb-nav-g-saved">
				<?php // A visible heading only over 2+ items (sidebar rule); one item keeps it for screen readers. ?>
			<span id="wcb-nav-g-saved" class="wcb-nav-section-label<?php echo $wcb_saved_tabs < 2 ? ' screen-reader-text' : ''; ?>"><?php esc_html_e( 'Saved', 'wp-career-board' ); ?></span>
				<?php if ( $wcb_can_bookmark ) : ?>
			<button type="button" class="wcb-nav-item" id="wcb-tab-saved-jobs" data-wp-bind--aria-current="state.isViewSavedJobs" data-wp-class--wcb-nav-active="state.isViewSavedJobs" data-wp-on--click="actions.switchToSavedJobs">
					<?php echo esc_html_x( 'Jobs', 'saved items menu: saved jobs', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.savedJobsCount" data-wp-text="state.savedJobsCountLabel"></span>
			</button>
			<button type="button" class="wcb-nav-item" id="wcb-tab-saved-companies" data-wp-bind--aria-current="state.isViewSavedCompanies" data-wp-class--wcb-nav-active="state.isViewSavedCompanies" data-wp-on--click="actions.switchToSavedCompanies">
					<?php echo esc_html_x( 'Companies', 'saved items menu: saved companies', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.savedCompaniesCount" data-wp-text="state.savedCompaniesCountLabel"></span>
			</button>
			<?php endif; ?>
				<?php if ( $wcb_saved_resumes_enabled ) : ?>
			<button type="button" class="wcb-nav-item" id="wcb-tab-saved-resumes" data-wp-bind--aria-current="state.isViewSavedResumes" data-wp-class--wcb-nav-active="state.isViewSavedResumes" data-wp-on--click="actions.switchToSavedResumes">
					<?php echo $wcb_saved_tabs < 2 ? esc_html__( 'Saved resumes', 'wp-career-board' ) : esc_html_x( 'Resumes', 'saved items menu: saved resumes', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.savedResumesCount" data-wp-text="state.savedResumesCountLabel"></span>
			</button>
			<?php endif; ?>
			</div>
			<?php endif; ?>

			<div class="wcb-nav-group" role="group" aria-labelledby="wcb-nav-g-account">
			<span id="wcb-nav-g-account" class="wcb-nav-section-label"><?php esc_html_e( 'Account', 'wp-career-board' ); ?></span>
			<button type="button" class="wcb-nav-item" id="wcb-tab-settings"
				data-wp-bind--aria-current="state.isViewSettings"
				data-wp-class--wcb-nav-active="state.isViewSettings"
				data-wp-on--click="actions.switchToSettings">
				<?php esc_html_e( 'Settings', 'wp-career-board' ); ?>
			</button>
			<?php if ( $wcb_bell_enabled ) : ?>
			<button type="button" class="wcb-nav-item" id="wcb-tab-notifications"
				data-wp-bind--aria-current="state.isViewNotifications"
				data-wp-class--wcb-nav-active="state.isViewNotifications"
				data-wp-on--click="actions.switchToNotifications">
				<?php esc_html_e( 'Notifications', 'wp-career-board' ); ?>
				<span class="wcb-nav-badge" data-wp-class--wcb-hidden="!state.bellUnreadCount" data-wp-text="state.bellUnreadCountLabel"></span>
			</button>
			<?php endif; ?>
			</div>
		</nav>

		<button type="button" class="wcb-sidebar-cta wcb-btn wcb-btn--primary" data-wp-on--click="actions.switchToPostJob">
			+ <?php esc_html_e( 'Post a job', 'wp-career-board' ); ?>
		</button>
	</aside>

	<!-- MAIN CONTENT -->
	<div class="wcb-main">
		<?php require WCB_DIR . 'templates/parts/deletion-notice.php'; ?>

		<!-- VIEW: Overview -->
		<div class="wcb-view-panel" id="wcb-panel-overview" role="region" aria-labelledby="wcb-tab-overview" data-wp-class--wcb-view-active="state.isViewOverview">
			<div class="wcb-page-header">
				<h1 class="wcb-page-title"><?php esc_html_e( 'Overview', 'wp-career-board' ); ?></h1>
			</div>

			<div class="wcb-db-onboard" data-wp-class--wcb-shown="state.showCompanySetup">
				<div class="wcb-db-onboard__text">
					<p class="wcb-db-onboard__title"><?php esc_html_e( 'Welcome! Let\'s get you set up.', 'wp-career-board' ); ?></p>
					<p class="wcb-db-onboard__msg"><?php esc_html_e( 'Create your company profile to start posting jobs and receiving applications.', 'wp-career-board' ); ?></p>
				</div>
				<button type="button" class="wcb-btn wcb-btn--primary" data-wp-on--click="actions.switchToCompany"><?php esc_html_e( 'Set Up Company Profile', 'wp-career-board' ); ?></button>
			</div>

			<div class="wcb-db-onboard" data-wp-class--wcb-shown="state.showPostFirstJob">
				<div class="wcb-db-onboard__text">
					<p class="wcb-db-onboard__title"><?php esc_html_e( 'Your company is ready.', 'wp-career-board' ); ?></p>
					<p class="wcb-db-onboard__msg"><?php esc_html_e( 'Post your first job to start receiving applications.', 'wp-career-board' ); ?></p>
				</div>
				<button type="button" class="wcb-btn wcb-btn--primary" data-wp-on--click="actions.switchToPostJob"><?php esc_html_e( 'Post Your First Job', 'wp-career-board' ); ?></button>
			</div>

			<?php if ( $wcb_show_credits ) : ?>
			<!--
				Credits banners — only render when credits are enabled. The success
				banner appears once after a successful WooCommerce checkout
				redirected back here with ?wcb_credits_added=N. The low-balance
				banner shows when state.creditBalance dips below the threshold.
			-->
			<div class="wcb-credit-success-banner" data-wp-class--wcb-shown="state.justAddedCredits" role="status">
				<span class="wcb-credit-banner__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<span class="wcb-credit-banner__text" data-wp-text="state.justAddedCreditsMessage"></span>
				<button type="button" class="wcb-credit-banner__dismiss" data-wp-on--click="actions.dismissCreditSuccess" aria-label="<?php esc_attr_e( 'Dismiss', 'wp-career-board' ); ?>">&times;</button>
			</div>
			<div class="wcb-credit-low-banner" data-wp-class--wcb-shown="state.isCreditBalanceLow" role="status">
				<span class="wcb-credit-banner__icon" aria-hidden="true">&#9888;</span>
				<span class="wcb-credit-banner__text" data-wp-text="state.lowBalanceMessage"></span>
				<a class="wcb-credit-banner__link" data-wp-bind--href="state.creditPurchaseUrl" data-wp-class--wcb-hidden="!state.creditPurchaseUrl"><?php esc_html_e( 'Buy more', 'wp-career-board' ); ?></a>
			</div>
			<?php endif; ?>

			<div class="wcb-stats">
			<div class="wcb-stats-row">
				<?php // Each figure opens the list it counts. ?>
				<button type="button" class="wcb-stat-card wcb-stat-card--link" data-wcb-filter="all" data-wp-on--click="actions.openJobsFiltered">
					<span class="wcb-stat-value" data-wp-text="state.totalJobs">0</span>
					<span class="wcb-stat-label"><?php esc_html_e( 'Total Jobs', 'wp-career-board' ); ?></span>
				</button>
				<button type="button" class="wcb-stat-card wcb-stat-card--link" data-wcb-filter="live" data-wp-on--click="actions.openJobsFiltered">
					<span class="wcb-stat-value" data-wp-text="state.publishedJobs">0</span>
					<span class="wcb-stat-label"><?php esc_html_e( 'Live', 'wp-career-board' ); ?></span>
				</button>
				<button type="button" class="wcb-stat-card wcb-stat-card--link" data-wp-on--click="actions.openAllApps">
					<span class="wcb-stat-value" data-wp-text="state.totalApps">0</span>
					<span class="wcb-stat-label"><?php esc_html_e( 'Applications', 'wp-career-board' ); ?></span>
				</button>
				<button type="button" class="wcb-stat-card wcb-stat-card--link" data-wp-on--click="actions.openAppsThisWeek">
					<span class="wcb-stat-value" data-wp-text="state.newThisWeek">0</span>
					<span class="wcb-stat-label"><?php esc_html_e( 'New This Week', 'wp-career-board' ); ?></span>
				</button>
				<?php if ( $wcb_show_credits ) : ?>
				<button type="button" class="wcb-stat-card wcb-stat-card--link" data-wp-bind--hidden="!state.creditsEnabled" data-wp-on--click="actions.switchToCredits">
					<span class="wcb-stat-value" data-wp-text="state.creditBalanceLabel">0</span>
					<span class="wcb-stat-label"><?php esc_html_e( 'Credits', 'wp-career-board' ); ?></span>
				</button>
				<?php endif; ?>
			</div>
			</div>

			<?php // What an employer opens the Overview for: what needs doing now. ?>
			<section class="wcb-panel wcb-attention" aria-labelledby="wcb-attention-title">
				<div class="wcb-panel-header">
					<h2 class="wcb-panel-title" id="wcb-attention-title"><?php esc_html_e( 'Needs attention', 'wp-career-board' ); ?></h2>
				</div>
				<ul class="wcb-attention-list">
					<li class="wcb-attention-item" data-wp-bind--hidden="!state.awaitingApps">
						<span class="wcb-attention-item__text" data-wp-text="state.awaitingAppsLabel"></span>
						<button type="button" class="wcb-btn wcb-btn--secondary wcb-btn--sm" data-wp-on--click="actions.openAwaitingApps"><?php esc_html_e( 'Review', 'wp-career-board' ); ?></button>
					</li>
					<template data-wp-each--job="state.closingSoonJobs" data-wp-each-key="context.job.id">
						<li class="wcb-attention-item">
							<span class="wcb-attention-item__text"><strong data-wp-text="context.job.title"></strong> <span data-wp-text="context.job.closesLabel"></span></span>
							<button type="button" class="wcb-btn wcb-btn--secondary wcb-btn--sm" data-wp-on--click="actions.switchToJobs"><?php esc_html_e( 'Manage', 'wp-career-board' ); ?></button>
						</li>
					</template>
				</ul>
				<p class="wcb-attention-empty" data-wp-bind--hidden="!state.nothingNeedsAttention"><?php esc_html_e( 'Nothing needs your attention right now.', 'wp-career-board' ); ?></p>
			</section>

			<div class="wcb-two-col">
				<div class="wcb-panel">
					<div class="wcb-panel-header">
						<span class="wcb-panel-title"><?php esc_html_e( 'Recent Applications', 'wp-career-board' ); ?></span>
						<button type="button" class="wcb-panel-link" data-wp-on--click="actions.switchToApplications"><?php esc_html_e( 'View all →', 'wp-career-board' ); ?></button>
					</div>
					<div data-wp-class--wcb-shown="state.hasRecentApps">
						<template data-wp-each--app="state.overviewRecentApps" data-wp-each-key="context.app.id">
							<div class="wcb-overview-app-row">
								<span class="wcb-avatar wcb-avatar--round wcb-app-avatar" aria-hidden="true"><img alt="" loading="lazy" data-wp-class--wcb-hidden="!context.app.avatar_url" data-wp-bind--src="context.app.avatar_url" /><span data-wp-class--wcb-hidden="context.app.avatar_url" data-wp-text="context.app.initials"></span></span>
								<div class="wcb-app-info">
									<span class="wcb-app-name" data-wp-text="context.app.applicant_name"></span>
									<span class="wcb-app-job" data-wp-text="context.app.job_title"></span>
								</div>
								<span class="wcb-status-badge" role="status" data-wp-text="context.app.statusLabel" data-wp-bind--data-status="context.app.status"></span>
							</div>
						</template>
					</div>
					<p class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--compact wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noRecentApps"><?php esc_html_e( 'No applications yet', 'wp-career-board' ); ?></p>
				</div>

				<div class="wcb-panel">
					<div class="wcb-panel-header">
						<span class="wcb-panel-title"><?php esc_html_e( 'Active Jobs', 'wp-career-board' ); ?></span>
						<button type="button" class="wcb-panel-link" data-wp-on--click="actions.switchToJobs"><?php esc_html_e( 'Manage all →', 'wp-career-board' ); ?></button>
					</div>
					<div data-wp-class--wcb-shown="state.hasActiveJobs">
						<template data-wp-each--job="state.overviewActiveJobs" data-wp-each-key="context.job.id">
							<div class="wcb-overview-job-row">
								<div class="wcb-status-dot wcb-status-dot--green"></div>
								<div class="wcb-job-info">
									<span class="wcb-job-title" data-wp-text="context.job.title"></span>
									<span class="wcb-job-meta" data-wp-text="context.job.location"></span>
								</div>
								<span class="wcb-status-badge" data-wp-text="context.job.appLabel"></span>
							</div>
						</template>
					</div>
					<p class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--compact wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noActiveJobs"><?php esc_html_e( 'No active jobs.', 'wp-career-board' ); ?></p>
				</div>
			</div>
		</div>

		<?php
		// Company filter, shared by My Jobs and Applications; shown only to an
		// employer who runs more than one company.
		// One list for every company control: adding or removing a company updates it in place.
		$wcb_company_filter = static function () use ( $wcb_companies ): void {
			?>
			<select class="wcb-sort-select wcb-company-filter<?php echo count( $wcb_companies ) < 2 ? ' wcb-hidden' : ''; ?>" aria-label="<?php esc_attr_e( 'Filter by company', 'wp-career-board' ); ?>" data-wp-class--wcb-hidden="!state.hasManyCompanies" data-wp-bind--value="state.companyFilter" data-wp-on--change="actions.setCompanyFilter">
				<option value="0"><?php esc_html_e( 'All companies', 'wp-career-board' ); ?></option>
				<template data-wp-each--co="state.companies" data-wp-each-key="context.co.id">
					<option data-wp-bind--value="context.co.id" data-wp-text="context.co.name"></option>
				</template>
			</select>
			<?php
		};
		?>

		<!-- VIEW: My Jobs -->
		<div class="wcb-view-panel" id="wcb-panel-jobs" role="region" aria-labelledby="wcb-tab-jobs" data-wp-class--wcb-view-active="state.isViewJobs">
			<div class="wcb-page-header">
				<h1 class="wcb-page-title"><?php esc_html_e( 'My Jobs', 'wp-career-board' ); ?></h1>
			</div>

			<div class="wcb-filter-bar" data-wp-class--wcb-hidden="!state.hasAnyJobs">
				<div class="wcb-filter-pills" role="group" aria-label="<?php esc_attr_e( 'Filter by status', 'wp-career-board' ); ?>">
					<button type="button" class="wcb-filter-pill" data-wcb-filter="all" data-wp-class--wcb-filter-active="state.isFilterAll" data-wp-bind--aria-pressed="state.isFilterAll" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'All', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-filter-pill" data-wcb-filter="live" data-wp-class--wcb-filter-active="state.isFilterLive" data-wp-bind--aria-pressed="state.isFilterLive" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'Live', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-filter-pill" data-wcb-filter="draft" data-wp-class--wcb-filter-active="state.isFilterDraft" data-wp-bind--aria-pressed="state.isFilterDraft" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'Draft', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-filter-pill" data-wcb-filter="pending" data-wp-class--wcb-filter-active="state.isFilterPending" data-wp-bind--aria-pressed="state.isFilterPending" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'Pending', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-filter-pill" data-wcb-filter="closed" data-wp-class--wcb-filter-active="state.isFilterClosed" data-wp-bind--aria-pressed="state.isFilterClosed" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'Closed', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-filter-pill" data-wcb-filter="rejected" data-wp-class--wcb-filter-active="state.isFilterRejected" data-wp-bind--aria-pressed="state.isFilterRejected" data-wp-on--click="actions.setJobFilter"><?php esc_html_e( 'Rejected', 'wp-career-board' ); ?></button>
				</div>
				<?php // One toolbar row on desktop: status chips, then search and the company filter. ?>
				<input type="search" class="wcb-job-search" aria-label="<?php esc_attr_e( 'Search your jobs', 'wp-career-board' ); ?>" placeholder="<?php esc_attr_e( 'Search jobs…', 'wp-career-board' ); ?>" data-wp-bind--value="state.jobSearch" data-wp-on--input="actions.setJobSearch" />
				<label class="screen-reader-text" for="wcb-job-sort"><?php esc_html_e( 'Sort jobs', 'wp-career-board' ); ?></label>
				<select id="wcb-job-sort" class="wcb-sort-select wcb-job-sort" data-wp-bind--value="state.jobSort" data-wp-on--change="actions.setJobSort">
					<option value="date"><?php esc_html_e( 'Newest', 'wp-career-board' ); ?></option>
					<option value="applicants"><?php esc_html_e( 'Most applicants', 'wp-career-board' ); ?></option>
					<option value="deadline"><?php esc_html_e( 'Closing soon', 'wp-career-board' ); ?></option>
				</select>
				<?php $wcb_company_filter(); ?>
			</div>

			<div class="wcb-db-loading" role="status" aria-label="<?php esc_attr_e( 'Loading', 'wp-career-board' ); ?>" data-wp-class--wcb-shown="state.loading">
				<div class="wcb-skeleton-row"></div>
				<div class="wcb-skeleton-row"></div>
				<div class="wcb-skeleton-row"></div>
			</div>

			<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.showCompanySetup">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'building-2' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__title"><?php esc_html_e( 'Set up your company', 'wp-career-board' ); ?></p>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'Add your company profile before posting jobs.', 'wp-career-board' ); ?></p>
				<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.switchToCompany"><?php esc_html_e( 'Set Up Company Profile', 'wp-career-board' ); ?></button>
			</div>

			<p class="wcb-db-error" role="alert" data-wp-class--wcb-shown="state.error" data-wp-text="state.error"></p>
			<p class="wcb-form-buy" hidden data-wp-bind--hidden="!state.buyUrl"><a class="wcb-btn wcb-btn--secondary" data-wp-bind--href="state.buyUrl"><?php esc_html_e( 'Buy credits', 'wp-career-board' ); ?></a></p>

			<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.showPostFirstJob">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'briefcase' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__title"><?php esc_html_e( 'No jobs yet', 'wp-career-board' ); ?></p>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'Post your first job and it will appear here.', 'wp-career-board' ); ?></p>
				<?php if ( $wcb_co_owned ) : ?>
					<p class="wcb-empty-state__body">
						<?php
						/* translators: %s: company names, comma separated. */
						echo esc_html( sprintf( __( 'You co-own %s. Its jobs show here once their Company field names it; no job is linked yet.', 'wp-career-board' ), wp_sprintf( '%l', array_values( $wcb_co_owned ) ) ) );
						?>
					</p>
				<?php endif; ?>
				<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.switchToPostJob"><?php esc_html_e( 'Post Your First Job', 'wp-career-board' ); ?></button>
			</div>

			<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noFilteredJobs">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__title"><?php esc_html_e( 'No jobs match these filters', 'wp-career-board' ); ?></p>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'Try another status or clear the search.', 'wp-career-board' ); ?></p>
				<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.clearJobFilters"><?php esc_html_e( 'Clear filters', 'wp-career-board' ); ?></button>
			</div>

			<div class="wcb-jobs-list" aria-live="polite" data-wp-class--wcb-shown="state.hasJobs" data-wp-on-document--click="actions.closeRowMenusOutside">
				<template data-wp-each--job="state.filteredJobs" data-wp-each-key="context.job.id">
					<article class="wcb-job-row" data-wp-class--wcb-job-closed="context.job.isClosed" data-wp-class--wcb-job-expired="context.job.isExpired">
						<div class="wcb-job-info">
							<span class="wcb-job-title" data-wp-text="context.job.title"></span>
							<span class="wcb-job-meta" data-wp-text="context.job.location"></span>
							<span class="wcb-job-meta wcb-job-note" data-wp-class--wcb-hidden="!context.job.closedNote" data-wp-text="context.job.closedNote"></span>
						</div>
						<?php // Status first, at the same x on every row; views and applicants only once the job has been live, else what it waits for. ?>
						<div class="wcb-job-facts">
							<span class="wcb-status-badge" role="status" data-wp-text="context.job.statusLabel" data-wp-bind--data-status="context.job.status"></span>
							<span class="wcb-status-badge wcb-status-badge--featured" data-wp-class--wcb-hidden="!context.job.featured"><?php esc_html_e( 'Featured', 'wp-career-board' ); ?></span>
							<span class="wcb-job-meta wcb-job-views" data-wp-class--wcb-hidden="!context.job.showStats" data-wp-text="context.job.viewLabel"></span>
							<button type="button" class="wcb-apps-chip" data-wp-class--wcb-hidden="!context.job.appCount" data-wp-text="context.job.appLabel" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.switchAppsJob"></button>
							<span class="wcb-apps-chip wcb-apps-chip--empty" data-wp-class--wcb-hidden="!context.job.showNoApplicants" data-wp-text="context.job.appLabel"></span>
							<span class="wcb-job-meta wcb-job-status-note" data-wp-class--wcb-hidden="!context.job.statusNote" data-wp-text="context.job.statusNote"></span>
						</div>
						<?php // One main action (Pipeline with Pro, else Edit) and the rest in a menu (owner decision, 1.8.1). ?>
						<div class="wcb-job-actions">
							<a class="wcb-btn wcb-btn--secondary wcb-hidden" data-wp-bind--href="context.job.pipelineUrl" data-wp-class--wcb-hidden="!context.job.pipelineUrl"><?php esc_html_e( 'Pipeline', 'wp-career-board' ); ?></a>
							<a class="wcb-btn wcb-btn--secondary" data-wp-bind--href="context.job.editUrl" data-wp-class--wcb-hidden="context.job.pipelineUrl"><?php esc_html_e( 'Edit', 'wp-career-board' ); ?></a>
							<details class="wcb-row-menu" data-wp-on--toggle="actions.onRowMenuToggle" data-wp-on--keydown="actions.onRowMenuKeydown">
								<summary class="wcb-btn wcb-btn--secondary wcb-row-menu__toggle" data-wp-bind--aria-label="state.rowMenuLabel">
									<span aria-hidden="true">&#8943;</span>
								</summary>
								<div class="wcb-row-menu__list" data-wp-on--click="actions.closeRowMenu">
									<a class="wcb-row-menu__item" data-wp-class--wcb-hidden="!context.job.permalink" data-wp-bind--href="context.job.permalink" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View ↗', 'wp-career-board' ); ?></a>
									<a class="wcb-row-menu__item wcb-hidden" data-wp-bind--href="context.job.editUrl" data-wp-class--wcb-hidden="!context.job.pipelineUrl"><?php esc_html_e( 'Edit', 'wp-career-board' ); ?></a>
									<button type="button" class="wcb-row-menu__item" data-wp-class--wcb-hidden="!context.job.canFeature" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.featureJob"><?php esc_html_e( 'Feature', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-row-menu__item" data-wp-class--wcb-hidden="!context.job.isDraft" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.reopenJob" data-wp-text="context.job.publishLabel"><?php esc_html_e( 'Publish', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-row-menu__item" data-wp-class--wcb-hidden="!context.job.isRejected" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.reopenJob"><?php esc_html_e( 'Resubmit', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-row-menu__item" data-wp-class--wcb-hidden="!state.isJobInactive" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.reopenJob"><?php esc_html_e( 'Reopen', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-row-menu__item wcb-row-menu__item--danger" data-wp-class--wcb-hidden="state.isJobNotClosable" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.closeJob"><?php esc_html_e( 'Close', 'wp-career-board' ); ?></button>
								</div>
							</details>
						</div>
					</article>
				</template>
			</div>
		</div>

		<!-- VIEW: Applications -->
		<div class="wcb-view-panel" id="wcb-panel-apps" role="region" aria-labelledby="wcb-tab-apps" data-wp-class--wcb-view-active="state.isViewApplications">
			<div class="wcb-page-header">
				<h1 class="wcb-page-title"><?php esc_html_e( 'Applications', 'wp-career-board' ); ?></h1>
				<?php $wcb_company_filter(); ?>
			</div>

			<?php // One row until opened: the chosen job and its count; the search and list fold out. ?>
			<details class="wcb-apps-selector" data-wp-class--wcb-shown="state.hasJobsWithApps" data-wp-on--keydown="actions.onRowMenuKeydown">
				<summary class="wcb-apps-selector-summary">
					<span class="wcb-apps-selector-summary__label"><?php esc_html_e( 'Job', 'wp-career-board' ); ?></span>
					<span class="wcb-apps-selector-summary__value" data-wp-text="state.appsJobLabel"><?php esc_html_e( 'All jobs', 'wp-career-board' ); ?></span>
					<span class="wcb-apps-job-item-count" data-wp-text="state.appsJobCount"></span>
				</summary>
				<div class="wcb-apps-selector-header">
					<input type="search" class="wcb-apps-job-search" aria-label="<?php esc_attr_e( 'Search applications by job', 'wp-career-board' ); ?>" placeholder="<?php esc_attr_e( 'Search jobs…', 'wp-career-board' ); ?>" data-wp-on--input="actions.setAppsJobSearch" data-wp-on--search="actions.setAppsJobSearch" />
					<span class="wcb-apps-selector-hint" data-wp-text="state.appsJobSelectorHint"></span>
				</div>
				<div class="wcb-apps-job-list">
					<?php // Applications opens on every job's applications, newest first (owner decision, 1.8.1). ?>
					<button type="button" class="wcb-apps-job-item" data-wcb-job-id="0" data-wp-class--wcb-active="state.isAllApps" data-wp-on--click="actions.switchAppsJob">
						<span class="wcb-apps-job-item-title"><?php esc_html_e( 'All jobs', 'wp-career-board' ); ?></span>
						<span class="wcb-apps-job-item-count" data-wp-text="state.totalApps"></span>
					</button>
					<template data-wp-each--job="state.filteredJobsWithApps" data-wp-each-key="context.job.id">
						<button type="button" class="wcb-apps-job-item" data-wp-class--wcb-active="state.isSelectedAppsJob" data-wp-bind--data-wcb-job-id="context.job.id" data-wp-on--click="actions.switchAppsJob">
							<span class="wcb-apps-job-item-title" data-wp-text="context.job.title"></span>
							<span class="wcb-apps-job-item-count" data-wp-text="context.job.appCountLabel"></span>
						</button>
					</template>
					<p class="wcb-apps-no-match" data-wp-class--wcb-shown="state.appsJobNoMatch"><?php esc_html_e( 'No jobs match your search.', 'wp-career-board' ); ?></p>
				</div>
			</details>


			<div class="wcb-apps-layout-toggle" role="group" aria-label="<?php esc_attr_e( 'Layout', 'wp-career-board' ); ?>" data-wp-class--wcb-shown="state.oneJobHasApplications">
					<button type="button" class="wcb-layout-btn" data-layout="list" data-wp-bind--aria-pressed="state.isAppsListLayout" data-wp-class--wcb-layout-active="state.isAppsListLayout" data-wp-on--click="actions.setAppsLayout"><?php esc_html_e( 'List', 'wp-career-board' ); ?></button>
					<button type="button" class="wcb-layout-btn" data-layout="board" data-wp-bind--aria-pressed="state.isAppsBoardLayout" data-wp-class--wcb-layout-active="state.isAppsBoardLayout" data-wp-on--click="actions.setAppsLayout"><?php esc_html_e( 'Board', 'wp-career-board' ); ?></button>
				</div>
				<a class="wcb-btn wcb-btn--outline wcb-apps-export" data-wp-class--wcb-hidden="!state.oneJobHasApplications" data-wp-bind--href="state.appsExportUrl" download><?php esc_html_e( 'Export CSV', 'wp-career-board' ); ?></a>

				<div class="wcb-apps-filter-bar wcb-filter-bar" data-wp-class--wcb-shown="state.jobHasApplications">
				<button type="button" class="wcb-filter-pill" data-wcb-filter="all" data-wp-class--wcb-filter-active="state.isAppsFilterAll" data-wp-bind--aria-pressed="state.isAppsFilterAll" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'All', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountAll"></span>
				</button>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="submitted" data-wp-class--wcb-filter-active="state.isAppsFilterSubmitted" data-wp-bind--aria-pressed="state.isAppsFilterSubmitted" data-wp-on--click="actions.setAppsFilter">
					<?php echo esc_html( \WCB\Modules\Applications\ApplicationStatus::label( \WCB\Modules\Applications\ApplicationStatus::SUBMITTED ) ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountSubmitted"></span>
				</button>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="reviewing" data-wp-class--wcb-filter-active="state.isAppsFilterReviewing" data-wp-bind--aria-pressed="state.isAppsFilterReviewing" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'Reviewing', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountReviewing"></span>
				</button>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="shortlisted" data-wp-class--wcb-filter-active="state.isAppsFilterShortlisted" data-wp-bind--aria-pressed="state.isAppsFilterShortlisted" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'Shortlisted', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountShortlisted"></span>
				</button>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="rejected" data-wp-class--wcb-filter-active="state.isAppsFilterRejected" data-wp-bind--aria-pressed="state.isAppsFilterRejected" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'Rejected', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountRejected"></span>
				</button>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="hired" data-wp-class--wcb-filter-active="state.isAppsFilterHired" data-wp-bind--aria-pressed="state.isAppsFilterHired" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'Hired', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountHired"></span>
				</button>
				<?php // Withdrawn, position closed and job removed, so the tabs add up to All. ?>
				<button type="button" class="wcb-filter-pill" data-wcb-filter="<?php echo esc_attr( \WCB\Modules\Applications\ApplicationStatus::FILTER_CLOSED ); ?>" data-wp-class--wcb-filter-active="state.isAppsFilterClosed" data-wp-bind--aria-pressed="state.isAppsFilterClosed" data-wp-on--click="actions.setAppsFilter">
					<?php esc_html_e( 'Closed', 'wp-career-board' ); ?>
					<span class="wcb-pill-count" data-wp-text="state.appsCountClosed"></span>
				</button>
				<button type="button" class="wcb-filter-pill wcb-filter-active" hidden data-wp-bind--hidden="!state.appsSinceActive" data-wp-on--click="actions.clearAppsSince" aria-label="<?php esc_attr_e( 'Remove filter: this week', 'wp-career-board' ); ?>">
					<?php esc_html_e( 'This week', 'wp-career-board' ); ?> <span aria-hidden="true">&times;</span>
				</button>
			</div>

			<p class="wcb-db-error" role="alert" data-wp-class--wcb-shown="state.appsError" data-wp-text="state.appsError"></p>

			<div class="wcb-db-loading" role="status" aria-label="<?php esc_attr_e( 'Loading', 'wp-career-board' ); ?>" data-wp-class--wcb-shown="state.appsLoading">
				<div class="wcb-skeleton-row"></div>
				<div class="wcb-skeleton-row"></div>
			</div>

			<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noApplications">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'inbox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__title"><?php esc_html_e( 'No applications yet', 'wp-career-board' ); ?></p>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'Applications to your jobs arrive here, newest first.', 'wp-career-board' ); ?></p>
			</div>

			<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noFilteredApplications">
				<p class="wcb-empty-state__body" data-wp-text="state.noFilteredAppsLabel"><?php esc_html_e( 'No applications with this status.', 'wp-career-board' ); ?></p>
			</div>

			<?php // Side by side from 768px; narrower, the picked applicant replaces the list until Back. ?>
			<div class="wcb-split-panel" data-wp-class--wcb-shown="state.hasApplications" data-wp-class--wcb-hidden="!state.isAppsListLayout" data-wp-class--wcb-split-panel--detail="!state.noAppSelected">
				<div class="wcb-applicant-list" aria-live="polite">
					<button type="button" class="wcb-btn wcb-btn--ghost wcb-ai-rank-btn" data-wp-class--wcb-hidden="!state.showAiRankButton" data-wp-bind--disabled="state.aiRankLoading" data-wp-on--click="actions.rankByAi" data-wp-text="state.aiRankBtnLabel"></button>
					<template data-wp-each--app="state.filteredApps" data-wp-each-key="context.app.id">
						<div class="wcb-applicant-row" role="button" tabindex="0" data-wp-class--wcb-selected="state.isSelectedApp" data-wp-bind--data-wcb-app-id="context.app.id" data-wp-bind--aria-label="state.applicantRowLabel" data-wp-on--click="actions.selectApplicant" data-wp-on--keydown="actions.handleRowKeydown">
							<span class="wcb-avatar wcb-avatar--round wcb-app-avatar" aria-hidden="true"><img alt="" loading="lazy" data-wp-class--wcb-hidden="!context.app.avatar_url" data-wp-bind--src="context.app.avatar_url" /><span data-wp-class--wcb-hidden="context.app.avatar_url" data-wp-text="context.app.initials"></span></span>
							<div class="wcb-app-info">
								<span class="wcb-app-name"><span data-wp-text="context.app.applicant_name"></span><span class="wcb-unread-dot" data-wp-class--wcb-shown="state.isUnread"></span></span>
								<span class="wcb-app-job" data-wp-class--wcb-hidden="!state.isAllApps" data-wp-text="context.app.job_title"></span>
								<span class="wcb-ai-summary" data-wp-class--wcb-hidden="!context.app.aiSummary" data-wp-text="context.app.aiSummary"></span>
								<span class="wcb-app-date" data-wp-text="context.app.submitted_at_label"></span>
							</div>
							<span class="wcb-ai-score" data-wp-class--wcb-hidden="!context.app.aiScoreLabel" data-wp-text="context.app.aiScoreLabel"></span>
							<?php // The same status label as the control in the detail pane; stage names stay on the Pipeline board. ?>
							<span class="wcb-status-badge" data-wp-bind--data-status="context.app.status" data-wp-text="context.app.statusLabel"></span>
						</div>
					</template>
				</div>

				<div class="wcb-applicant-detail">
					<?php // Desktop opens the newest applicant; on tablet and phone this shows until one is tapped. ?>
					<div class="wcb-empty-state wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noAppSelected">
						<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'user' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
						<p class="wcb-empty-state__title"><?php esc_html_e( 'Pick an applicant', 'wp-career-board' ); ?></p>
						<p class="wcb-empty-state__body"><?php esc_html_e( 'Their answers, resume and your team notes open here.', 'wp-career-board' ); ?></p>
					</div>
					<div data-wp-class--wcb-hidden="state.noAppSelected">
						<button type="button" class="wcb-btn wcb-btn--ghost wcb-btn--sm wcb-detail-back" data-wp-on--click="actions.backToApplicants"><?php esc_html_e( '← All applicants', 'wp-career-board' ); ?></button>
						<div class="wcb-detail-header">
							<span class="wcb-avatar wcb-avatar--round wcb-avatar--sm wcb-detail-avatar" aria-hidden="true"><img alt="" loading="lazy" data-wp-class--wcb-hidden="!state.selectedAppAvatar" data-wp-bind--src="state.selectedAppAvatar" /><span data-wp-class--wcb-hidden="state.selectedAppAvatar" data-wp-text="state.selectedAppInitials"></span></span>
							<div>
								<h3 class="wcb-detail-name" data-wp-text="state.selectedAppName"></h3>
								<p class="wcb-detail-email" data-wp-text="state.selectedAppEmail"></p>
								<p class="wcb-detail-date" data-wp-text="state.selectedAppDate"></p>
							</div>
							<select class="wcb-status-select" aria-label="<?php esc_attr_e( 'Change application status', 'wp-career-board' ); ?>" data-wp-class--wcb-hidden="state.selectedAppClosed" data-wp-bind--value="state.selectedAppStatus" data-wp-bind--data-wcb-app-id="state.selectedAppId" data-wp-on--change="actions.updateAppStatus" data-wp-bind--data-status="state.selectedAppStatus">
								<?php foreach ( \WCB\Modules\Applications\ApplicationStatus::employer_actionable_options() as $wcb_status_option ) : ?>
									<option value="<?php echo esc_attr( $wcb_status_option['slug'] ); ?>"><?php echo esc_html( $wcb_status_option['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<span class="wcb-status-badge wcb-hidden" role="status" data-wp-class--wcb-hidden="!state.selectedAppClosed" data-wp-bind--data-status="state.selectedAppStatus" data-wp-text="state.selectedAppStatusLabel"></span>
							<p class="wcb-status-msg" role="status" data-wp-bind--hidden="!state.statusNotice" data-wp-text="state.statusNotice"></p>
						</div>
						<div class="wcb-withdrawn-notice" role="status" data-wp-class--wcb-hidden="!state.selectedAppWithdrawn">
							<span class="wcb-withdrawn-notice__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
							<div>
								<p class="wcb-withdrawn-notice__title" data-wp-text="state.selectedAppWithdrawnTitle"></p>
								<p class="wcb-withdrawn-notice__body"><?php esc_html_e( 'Their email, cover letter, answers and resume are no longer shared with you. Your team\'s rating and notes stay here.', 'wp-career-board' ); ?></p>
							</div>
						</div>
						<div class="wcb-detail-section wcb-ai-fit" data-wp-class--wcb-shown="state.selectedAppHasAiScore">
							<h4 class="wcb-detail-section-label"><?php esc_html_e( 'AI fit', 'wp-career-board' ); ?> <span class="wcb-ai-score" data-wp-text="state.selectedAppAiScoreLabel"></span></h4>
							<p class="wcb-ai-summary-detail" data-wp-class--wcb-hidden="!state.selectedAppAiSummary" data-wp-text="state.selectedAppAiSummary"></p>
							<p class="wcb-ai-reason" data-wp-text="state.selectedAppAiReason"></p>
						</div>
						<div class="wcb-detail-section wcb-app-notes" data-wp-watch="callbacks.loadNotes">
							<h4 class="wcb-detail-section-label"><?php esc_html_e( 'Rating and notes', 'wp-career-board' ); ?></h4>
							<p class="wcb-field-hint wcb-app-notes__hint"><?php esc_html_e( 'Only your hiring team sees these.', 'wp-career-board' ); ?></p>
							<div class="wcb-rating" role="group" aria-label="<?php esc_attr_e( 'Rating', 'wp-career-board' ); ?>">
								<template data-wp-each--star="state.ratingStars">
									<button type="button" class="wcb-rating__star" data-wp-on--click="actions.setRating" data-wp-bind--aria-pressed="state.isStarOn" data-wp-bind--aria-label="context.star.label" data-wp-class--wcb-rating__star--on="state.isStarOn">&#9733;</button>
								</template>
								<span class="wcb-rating__none" data-wp-bind--hidden="state.selectedAppRated"><?php esc_html_e( 'Not rated', 'wp-career-board' ); ?></span>
							</div>
							<ul class="wcb-notes-list">
								<template data-wp-each--note="state.appNotes" data-wp-each-key="context.note.id">
									<li class="wcb-note">
										<p class="wcb-note__text" data-wp-text="context.note.text"></p>
										<span class="wcb-note__meta" data-wp-text="context.note.author_name"></span>
										<button type="button" class="wcb-note__delete" data-wp-bind--hidden="!context.note.can_delete" data-wp-on--click="actions.deleteNote" aria-label="<?php esc_attr_e( 'Delete note', 'wp-career-board' ); ?>">&times;</button>
									</li>
								</template>
							</ul>
							<label class="screen-reader-text" for="wcb-note-draft"><?php esc_html_e( 'Add a note', 'wp-career-board' ); ?></label>
							<textarea id="wcb-note-draft" class="wcb-field-input" rows="2" placeholder="<?php esc_attr_e( 'Add a note for your team…', 'wp-career-board' ); ?>" data-wp-bind--value="state.noteDraft" data-wp-on--input="actions.setNoteDraft"></textarea>
							<button type="button" class="wcb-btn wcb-btn--outline" data-wp-on--click="actions.addNote" data-wp-bind--disabled="!state.noteDraft"><?php esc_html_e( 'Add note', 'wp-career-board' ); ?></button>
						</div>
						<div class="wcb-detail-section" data-wp-class--wcb-hidden="state.selectedAppWithdrawn">
							<h4 class="wcb-detail-section-label"><?php esc_html_e( 'Cover letter', 'wp-career-board' ); ?></h4>
							<div class="wcb-cover-letter" data-wp-bind--hidden="!state.selectedAppHasCoverLetter" data-wp-text="state.selectedAppCoverLetter"></div>
							<p class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--compact" data-wp-bind--hidden="state.selectedAppHasCoverLetter"><?php esc_html_e( 'No cover letter submitted.', 'wp-career-board' ); ?></p>
						</div>
						<div class="wcb-detail-section" data-wp-class--wcb-shown="state.selectedAppHasCustomFields">
							<h4 class="wcb-detail-section-label"><?php esc_html_e( 'Application answers', 'wp-career-board' ); ?></h4>
							<template data-wp-each--answer="state.selectedAppCustomFields" data-wp-each-key="context.answer.key">
								<div class="wcb-app-answer">
									<span class="wcb-app-answer__label" data-wp-text="context.answer.label"></span>
									<span class="wcb-app-answer__value" data-wp-text="context.answer.value" data-wp-bind--hidden="context.answer.url"></span>
									<span class="wcb-app-answer__value" data-wp-bind--hidden="!context.answer.url"><a data-wp-bind--href="context.answer.url" data-wp-text="context.answer.value" target="_blank" rel="nofollow noopener"></a></span>
								</div>
							</template>
						</div>
						<div class="wcb-detail-section" data-wp-class--wcb-shown="state.selectedAppHasResume">
							<h4 class="wcb-detail-section-label"><?php esc_html_e( 'Resume', 'wp-career-board' ); ?></h4>
							<div class="wcb-resume-actions">
								<a class="wcb-resume-chip" data-wp-bind--href="state.selectedAppResumePermalink" data-wp-class--wcb-hidden="!state.selectedAppResumePermalink" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View resume', 'wp-career-board' ); ?></a>
								<a class="wcb-resume-chip wcb-resume-chip--download" data-wp-bind--href="state.selectedAppResumeUrl" data-wp-class--wcb-hidden="!state.selectedAppResumeUrl" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download Resume', 'wp-career-board' ); ?></a>
							</div>
						</div>
					</div>
				</div>
			</div>

			<p class="wcb-apps-board-note" hidden data-wp-bind--hidden="!state.showBoardNote" data-wp-text="state.boardNoteLabel"></p>

			<!-- Board (Kanban) layout — columns by status; drag a card to re-status. -->
			<div class="wcb-apps-board" data-wp-class--wcb-shown="state.isAppsBoardLayout" data-wp-on--scroll="actions.syncBoardEdges" data-wp-on-window--resize="actions.syncBoardEdges">
				<template data-wp-each--column="state.appsBoardColumns" data-wp-each-key="context.column.key">
					<div class="wcb-board-col" data-wp-bind--data-status="context.column.key" data-wp-on--dragover="actions.onColumnDragOver" data-wp-on--drop="actions.onColumnDrop">
						<div class="wcb-board-col-head"><span data-wp-text="context.column.label"></span> <span class="wcb-pill-count" data-wp-text="context.column.count"></span></div>
						<div class="wcb-board-col-cards">
							<template data-wp-each--app="context.column.apps" data-wp-each-key="context.app.id">
								<div class="wcb-board-card" draggable="true" tabindex="0" role="button" data-wp-bind--data-wcb-app-id="context.app.id" data-wp-on--dragstart="actions.onCardDragStart" data-wp-on--click="actions.openFromBoard" data-wp-on--keydown="actions.openFromBoardKey">
									<div class="wcb-board-card-head">
										<span class="wcb-app-name" data-wp-text="context.app.applicant_name"></span>
									</div>
									<div class="wcb-board-card-foot">
										<span class="wcb-avatar wcb-avatar--round wcb-app-avatar" aria-hidden="true"><img alt="" loading="lazy" data-wp-class--wcb-hidden="!context.app.avatar_url" data-wp-bind--src="context.app.avatar_url" /><span data-wp-class--wcb-hidden="context.app.avatar_url" data-wp-text="context.app.initials"></span></span>
										<span class="wcb-app-date" data-wp-text="context.app.submitted_at_short"></span>
										<span class="wcb-ai-score" data-wp-class--wcb-hidden="!context.app.aiScoreLabel" data-wp-text="context.app.aiScoreLabel"></span>
										<?php // Keyboard and touch: move without dragging. ?>
										<span class="wcb-board-card-move-wrap"><select class="wcb-board-card-move" aria-label="<?php esc_attr_e( 'Move to', 'wp-career-board' ); ?>" data-wp-bind--data-wcb-app-id="context.app.id" data-wp-on--change="actions.updateAppStatus">
										<template data-wp-each--opt="state.appsBoardColumns" data-wp-each-key="context.opt.key">
											<option data-wp-bind--value="context.opt.key" data-wp-bind--selected="state.isBoardOptSelected" data-wp-text="context.opt.label"></option>
										</template>
									</select></span>
									</div>
								</div>
							</template>
						</div>
					</div>
				</template>
			</div>

			<div class="wcb-load-more-wrap" data-wp-class--wcb-shown="state.appsHasMore">
				<button type="button" class="wcb-btn wcb-btn--outline wcb-load-more-btn" data-wp-on--click="actions.loadMoreApps" data-wp-bind--disabled="state.appsLoadingMore">
					<span data-wp-class--wcb-hidden="state.appsLoadingMore"><?php esc_html_e( 'Load more applicants', 'wp-career-board' ); ?></span>
					<span class="wcb-load-more-loading" data-wp-class--wcb-shown="state.appsLoadingMore"><?php esc_html_e( 'Loading&hellip;', 'wp-career-board' ); ?></span>
				</button>
			</div>
		</div>

		<!-- VIEW: Company Profile -->
		<!-- VIEW: Companies -->
		<div class="wcb-view-panel" id="wcb-panel-companies" role="region" aria-labelledby="wcb-tab-companies" data-wp-class--wcb-view-active="state.isViewCompanies">
			<div class="wcb-page-header">
				<h1 class="wcb-page-title"><?php esc_html_e( 'Companies', 'wp-career-board' ); ?></h1>
				<a class="wcb-btn wcb-btn--primary" href="<?php echo esc_url( add_query_arg( 'company', 'new', $wcb_dashboard_url ) . '#company' ); ?>"><?php esc_html_e( 'Add company', 'wp-career-board' ); ?></a>
			</div>
			<p class="wcb-page-intro"><?php esc_html_e( 'Every company you hire for. Post a Job, My Jobs and Applications cover all of them; your main company is the one Post a Job picks first.', 'wp-career-board' ); ?></p>

			<div class="wcb-empty-state<?php echo $wcb_companies ? ' wcb-hidden' : ''; ?>" data-wp-class--wcb-hidden="state.companies.length">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'building-2' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__title"><?php esc_html_e( 'No company yet', 'wp-career-board' ); ?></p>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'Add the company you hire for. Candidates see its name, logo and profile on every job.', 'wp-career-board' ); ?></p>
				<a class="wcb-btn wcb-btn--primary" href="<?php echo esc_url( add_query_arg( 'company', 'new', $wcb_dashboard_url ) . '#company' ); ?>"><?php esc_html_e( 'Add company', 'wp-career-board' ); ?></a>
			</div>

			<ul class="wcb-company-list" aria-live="polite" data-wp-on-document--click="actions.closeRowMenusOutside">
				<template data-wp-each--co="state.companies" data-wp-each-key="context.co.id">
					<li class="wcb-company-card" data-wp-class--wcb-company-card--main="context.co.isMain">
						<span class="wcb-avatar wcb-company-card__logo" aria-hidden="true">
							<img alt="" data-wp-class--wcb-hidden="!context.co.logo" data-wp-bind--src="context.co.logo" />
							<span data-wp-class--wcb-hidden="context.co.logo" data-wp-text="context.co.initials"></span>
						</span>
						<div class="wcb-company-card__body">
							<span class="wcb-company-card__name">
								<span data-wp-text="context.co.name"></span>
								<span class="wcb-status-badge" data-status="publish" data-wp-class--wcb-hidden="!context.co.isMain"><?php esc_html_e( 'Main company', 'wp-career-board' ); ?></span>
								<span class="wcb-status-badge" data-wp-bind--data-status="context.co.status" data-wp-class--wcb-hidden="!context.co.statusLabel" data-wp-text="context.co.statusLabel"></span>
							</span>
							<span class="wcb-company-card__stats" data-wp-text="context.co.stats"></span>
						</div>
						<?php // One main action and the rest in a menu, like My Jobs. ?>
						<div class="wcb-company-card__actions">
							<a class="wcb-btn wcb-btn--secondary" data-wp-bind--href="state.companyEditUrl"><?php esc_html_e( 'Edit profile', 'wp-career-board' ); ?></a>
							<details class="wcb-row-menu" data-wp-on--toggle="actions.onRowMenuToggle" data-wp-on--keydown="actions.onRowMenuKeydown">
								<summary class="wcb-btn wcb-btn--secondary wcb-row-menu__toggle" data-wp-bind--aria-label="state.companyMenuLabel">
									<span aria-hidden="true">&#8943;</span>
								</summary>
								<div class="wcb-row-menu__list" data-wp-on--click="actions.closeRowMenu">
									<a class="wcb-row-menu__item" target="_blank" rel="noopener noreferrer" data-wp-class--wcb-hidden="!context.co.permalink" data-wp-bind--href="context.co.permalink"><?php esc_html_e( 'View ↗', 'wp-career-board' ); ?></a>
									<button type="button" class="wcb-row-menu__item" data-wp-class--wcb-hidden="!state.canMakeMain" data-wp-bind--disabled="state.isCompanyBusy" data-wp-on--click="actions.makeMainCompany"><?php esc_html_e( 'Make main', 'wp-career-board' ); ?></button>
									<button type="button" class="wcb-row-menu__item wcb-row-menu__item--danger" data-wp-class--wcb-hidden="!context.co.canRemove" data-wp-bind--disabled="state.isCompanyBusy" data-wp-on--click="actions.removeCompany"><?php esc_html_e( 'Remove', 'wp-career-board' ); ?></button>
								</div>
							</details>
						</div>
					</li>
				</template>
			</ul>
		</div>

		<div class="wcb-view-panel" id="wcb-panel-company" role="region" aria-labelledby="wcb-company-title" data-wp-class--wcb-view-active="state.isViewCompany">
			<div class="wcb-page-header">
				<h1 class="wcb-page-title" id="wcb-company-title"><?php echo $wcb_adding_company ? esc_html__( 'Add a company', 'wp-career-board' ) : esc_html__( 'Company Profile', 'wp-career-board' ); ?></h1>
				<?php // The form is reached from Companies, so the way back is always there. ?>
				<button type="button" class="wcb-btn wcb-btn--ghost" data-wp-on--click="actions.switchToCompanies"><?php esc_html_e( '← All companies', 'wp-career-board' ); ?></button>
			</div>
			<?php if ( ! $wcb_adding_company && count( $wcb_companies ) > 1 && $wcb_company instanceof \WP_Post ) : ?>
				<p class="wcb-page-intro">
					<?php
					echo esc_html(
						$wcb_company_id === $wcb_main_company_id
							/* translators: %s: company name */
							? sprintf( __( 'Editing %s, your main company.', 'wp-career-board' ), $wcb_company->post_title )
							/* translators: %s: company name */
							: sprintf( __( 'Editing %s.', 'wp-career-board' ), $wcb_company->post_title )
					);
					?>
				</p>
			<?php elseif ( $wcb_adding_company ) : ?>
				<p class="wcb-page-intro"><?php esc_html_e( 'Your main company stays the same. After saving you can add the logo.', 'wp-career-board' ); ?></p>
			<?php endif; ?>

			<div class="wcb-profile-grid">
				<div class="wcb-profile-form">
					<?php // No upload before the company exists: the hint below takes the logo's place (1.8.6). ?>
					<div class="wcb-field-group<?php echo $wcb_company_id ? '' : ' wcb-hidden'; ?>" data-wp-class--wcb-hidden="!state.companyId">
						<label class="wcb-field-label"><?php esc_html_e( 'Company Logo', 'wp-career-board' ); ?></label>
						<div class="wcb-logo-field">
							<img class="wcb-logo-current" data-wp-class--wcb-shown="state.companyLogoUrl" data-wp-bind--src="state.companyLogoUrl" alt="" width="64" height="64" />
							<?php // Visually hidden, not display:none, so Tab reaches it (Basecamp 10412904033). ?>
							<input id="wcb-company-logo" type="file" class="wcb-sr-only" accept="image/jpeg,image/png,image/gif,image/webp" data-wp-on--change="actions.uploadLogo" />
							<label class="wcb-logo-upload-label" for="wcb-company-logo">
								<span data-wp-text="state.logoUploadLabel"></span>
							</label>
						</div>
					</div>
					<?php // .wcb-field-hint is display:block, so it must be hidden, not "shown". ?>
					<p class="wcb-field-hint<?php echo $wcb_company_id ? ' wcb-hidden' : ''; ?>" data-wp-class--wcb-hidden="state.companyId"><?php esc_html_e( 'Save your company profile first to enable logo upload.', 'wp-career-board' ); ?></p>
					<div class="wcb-field-group">
						<label class="wcb-field-label" for="wcb-company-name"><?php esc_html_e( 'Company name', 'wp-career-board' ); ?></label>
						<input id="wcb-company-name" type="text" class="wcb-field-input" required aria-required="true" data-wcb-field="companyName" data-wp-bind--value="state.companyName" data-wp-on--input="actions.updateField" />
					</div>
					<div class="wcb-field-group">
						<label class="wcb-field-label" for="wcb-company-tagline">
							<?php esc_html_e( 'Tagline', 'wp-career-board' ); ?>
							<span class="wcb-field-hint"><?php esc_html_e( 'One-line description shown on listings', 'wp-career-board' ); ?></span>
						</label>
						<input id="wcb-company-tagline" type="text" class="wcb-field-input" data-wcb-field="companyTagline" data-wp-bind--value="state.companyTagline" data-wp-on--input="actions.updateField" />
					</div>
					<div class="wcb-field-group">
						<label class="wcb-field-label" for="wcb-company-desc"><?php esc_html_e( 'About the company', 'wp-career-board' ); ?></label>
						<div class="wcb-editor wcb-editor--short" data-placeholder="<?php esc_attr_e( 'What does your company do? Mission, products, culture…', 'wp-career-board' ); ?>">
							<div class="wcb-editor-holder" id="wcb-editor-company-desc"></div>
							<textarea
								id="wcb-company-desc"
								class="wcb-editor-source"
								rows="1"
								tabindex="-1"
								aria-label="<?php esc_attr_e( 'About the company', 'wp-career-board' ); ?>"
								data-wcb-field="companyDesc"
								data-wp-bind--value="state.companyDesc"
								data-wp-on--input="actions.updateField"
							></textarea>
						</div>
					</div>
					<div class="wcb-field-row">
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-ind"><?php esc_html_e( 'Industry', 'wp-career-board' ); ?></label>
							<select id="wcb-company-ind" class="wcb-field-input wcb-field-select" data-wcb-field="companyIndustry" data-wp-bind--value="state.companyIndustry" data-wp-on--change="actions.updateField">
								<?php foreach ( \WCB\Core\Industries::all() as $wcb_ind_val => $wcb_ind_label ) : ?>
									<option value="<?php echo esc_attr( $wcb_ind_val ); ?>"<?php selected( (string) $wcb_company_ind, (string) $wcb_ind_val ); ?>>
									<?php echo esc_html( $wcb_ind_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-size"><?php esc_html_e( 'Company size', 'wp-career-board' ); ?></label>
							<select id="wcb-company-size" class="wcb-field-input wcb-field-select" data-wcb-field="companySize" data-wp-on--change="actions.updateField">
								<option value=""><?php esc_html_e( ' -  Select size  - ', 'wp-career-board' ); ?></option>
								<?php
								// $wcb_size_options is defined once above (before the state seed)
								// so the <select> and the Live Preview chip share one source.
								foreach ( $wcb_size_options as $wcb_val => $wcb_label ) {
									printf(
										'<option value="%s"%s>%s</option>',
										esc_attr( $wcb_val ),
										selected( $wcb_company_size, $wcb_val, false ),
										esc_html( $wcb_label )
									);
								}
								?>
							</select>
						</div>
					</div>
					<div class="wcb-field-row">
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-hq"><?php esc_html_e( 'HQ Location', 'wp-career-board' ); ?></label>
							<input id="wcb-company-hq" type="text" class="wcb-field-input" placeholder="<?php esc_attr_e( 'e.g. San Francisco, CA', 'wp-career-board' ); ?>" data-wcb-field="companyHq" data-wp-bind--value="state.companyHq" data-wp-on--input="actions.updateField" />
						</div>
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-site"><?php esc_html_e( 'Website', 'wp-career-board' ); ?></label>
							<input id="wcb-company-site" type="text" inputmode="url" class="wcb-field-input" placeholder="https://" data-wcb-field="companySite" data-wp-bind--value="state.companySite" data-wp-on--input="actions.updateField" />
							<p class="wcb-field-error wcb-field-error--url" id="wcb-company-site-error"><?php esc_html_e( 'Enter a full web address, like https://example.com', 'wp-career-board' ); ?></p>
						</div>
					</div>
					<div class="wcb-field-row">
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-type"><?php esc_html_e( 'Company Type', 'wp-career-board' ); ?></label>
							<select id="wcb-company-type" class="wcb-field-input wcb-field-select" data-wcb-field="companyType" data-wp-on--change="actions.updateField">
								<option value=""><?php esc_html_e( ' -  Select type  - ', 'wp-career-board' ); ?></option>
								<?php
								foreach ( \WCB\Core\CompanyMetaShape::types() as $wcb_val => $wcb_label ) {
									printf(
										'<option value="%s"%s>%s</option>',
										esc_attr( $wcb_val ),
										selected( $wcb_company_type, $wcb_val, false ),
										esc_html( $wcb_label )
									);
								}
								?>
							</select>
						</div>
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-founded"><?php esc_html_e( 'Founded Year', 'wp-career-board' ); ?></label>
							<input id="wcb-company-founded" type="number" class="wcb-field-input" min="1800" max="<?php echo esc_attr( (string) \WCB\Core\CompanyMetaShape::founded_years()[1] ); ?>" placeholder="<?php esc_attr_e( 'e.g. 2012', 'wp-career-board' ); ?>" data-wcb-field="companyFounded" data-wp-bind--value="state.companyFounded" data-wp-on--input="actions.updateField" />
						</div>
					</div>
					<div class="wcb-field-row">
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-linkedin"><?php esc_html_e( 'LinkedIn', 'wp-career-board' ); ?></label>
							<input id="wcb-company-linkedin" type="text" inputmode="url" class="wcb-field-input" placeholder="https://linkedin.com/company/…" data-wcb-field="companyLinkedin" data-wp-bind--value="state.companyLinkedin" data-wp-on--input="actions.updateField" />
							<p class="wcb-field-error wcb-field-error--url" id="wcb-company-linkedin-error"><?php esc_html_e( 'Enter a full web address, like https://example.com', 'wp-career-board' ); ?></p>
						</div>
						<div class="wcb-field-group">
							<label class="wcb-field-label" for="wcb-company-twitter"><?php esc_html_e( 'X (Twitter)', 'wp-career-board' ); ?></label>
							<input id="wcb-company-twitter" type="text" inputmode="url" class="wcb-field-input" placeholder="https://x.com/…" data-wcb-field="companyTwitter" data-wp-bind--value="state.companyTwitter" data-wp-on--input="actions.updateField" />
							<p class="wcb-field-error wcb-field-error--url" id="wcb-company-twitter-error"><?php esc_html_e( 'Enter a full web address, like https://example.com', 'wp-career-board' ); ?></p>
						</div>
					</div>

					<?php
					// Custom-field groups from wcb_company_form_fields (Pro Field
					// Builder + add-ons). Rendered above the save button so they
					// participate in the same profile-save flow.
					$wcb_ed_company_custom = (array) apply_filters( 'wcb_company_form_fields', array(), $wcb_company_id );
					if ( ! empty( $wcb_ed_company_custom ) ) {
						\WCB\Core\FormCustomFields::render_groups( $wcb_ed_company_custom, 'updateCustomField', 'wcb-company-custom', (int) $wcb_company_id );
					}
					?>

					<div class="wcb-profile-actions">
						<p class="wcb-db-save-success wcb-icon-label" data-wp-class--wcb-shown="state.saved"><?php echo \WCB\Core\Icon::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?><?php esc_html_e( 'Profile saved successfully.', 'wp-career-board' ); ?></p>
						<p class="wcb-db-error" role="alert" data-wp-class--wcb-shown="state.error" data-wp-text="state.error"></p>
						<button type="button" class="wcb-btn wcb-btn--primary" data-wp-on--click="actions.saveProfile" data-wp-bind--disabled="state.saving">
							<span data-wp-class--wcb-hidden="state.saving"><?php esc_html_e( 'Save Profile', 'wp-career-board' ); ?></span>
							<span class="wcb-saving-label" data-wp-class--wcb-shown="state.saving"><?php esc_html_e( 'Saving…', 'wp-career-board' ); ?></span>
						</button>
					</div>
				</div>

				<div class="wcb-preview-card">
					<h3 class="wcb-preview-title"><?php esc_html_e( 'Live Preview', 'wp-career-board' ); ?></h3>
					<div class="wcb-preview-body">
						<img class="wcb-preview-logo-img" data-wp-class--wcb-shown="state.companyLogoUrl" data-wp-bind--src="state.companyLogoUrl" alt="" />
						<p class="wcb-preview-name" data-wp-text="state.companyName"></p>
						<p class="wcb-preview-tagline" data-wp-text="state.companyTagline"></p>
						<p class="wcb-preview-desc" data-wp-text="state.companyDescExcerpt"></p>
						<div class="wcb-preview-chips">
							<span class="wcb-preview-chip" data-wp-class--wcb-hidden="!state.companyIndustry" data-wp-text="state.companyIndustryLabel"></span>
							<span class="wcb-preview-chip" data-wp-class--wcb-hidden="!state.companySize" data-wp-text="state.companySizeLabel"></span>
							<span class="wcb-preview-chip" data-wp-class--wcb-hidden="!state.companyHq" data-wp-text="state.companyHq"></span>
						</div>
					</div>
				</div>
			</div>

			<?php if ( $wcb_company instanceof \WP_Post ) : ?>
				<section class="wcb-co-owners" aria-labelledby="wcb-co-owners-title">
					<h2 class="wcb-co-owners__title" id="wcb-co-owners-title"><?php esc_html_e( 'Co-owners', 'wp-career-board' ); ?></h2>
					<p class="wcb-co-owners__intro">
						<?php
						/* translators: %s: company name. */
						echo esc_html( sprintf( __( 'Co-owners manage this company with you: they see and edit every job linked to %s, review its applications and can feature its jobs.', 'wp-career-board' ), $wcb_company->post_title ) );
						?>
					</p>
					<ul class="wcb-co-owners__list">
						<template data-wp-each--owner="state.companyOwners" data-wp-each-key="context.owner.id">
							<li class="wcb-co-owners__row">
								<img class="wcb-avatar wcb-avatar--round wcb-avatar--sm" alt="" loading="lazy" data-wp-bind--src="context.owner.avatar" />
								<div class="wcb-co-owners__who">
									<span class="wcb-co-owners__name" data-wp-text="context.owner.name"></span>
									<span class="wcb-co-owners__role" data-wp-text="state.ownerRoleLabel"></span>
								</div>
								<button type="button" class="wcb-btn wcb-btn--outline wcb-btn--sm wcb-co-owners__remove" data-wp-bind--hidden="!state.canRemoveOwner" data-wp-bind--aria-label="state.ownerRemoveLabel" data-wp-bind--disabled="state.ownerBusy" data-wp-on--click="actions.removeOwner"><?php esc_html_e( 'Remove', 'wp-career-board' ); ?></button>
							</li>
						</template>
					</ul>
					<div class="wcb-co-owners__add" data-wp-bind--hidden="!state.canManageOwners">
						<label class="wcb-field-label" for="wcb-co-owner-search"><?php esc_html_e( 'Add a co-owner', 'wp-career-board' ); ?></label>
						<input type="search" id="wcb-co-owner-search" class="wcb-field-input" autocomplete="off" aria-describedby="wcb-co-owner-hint" data-wp-bind--value="state.ownerSearch" data-wp-on--input="actions.searchOwners" />
						<ul class="wcb-co-owners__results" aria-label="<?php esc_attr_e( 'Matching employers', 'wp-career-board' ); ?>" data-wp-bind--hidden="!state.hasOwnerResults">
							<template data-wp-each--match="state.ownerResults" data-wp-each-key="context.match.id">
								<li>
									<button type="button" class="wcb-co-owners__pick" data-wp-bind--aria-label="state.ownerAddLabel" data-wp-bind--disabled="state.ownerBusy" data-wp-on--click="actions.addOwner">
										<img class="wcb-avatar wcb-avatar--round wcb-avatar--sm" alt="" loading="lazy" data-wp-bind--src="context.match.avatar" />
										<span data-wp-text="context.match.name"></span>
									</button>
								</li>
							</template>
						</ul>
						<p class="wcb-field-hint" id="wcb-co-owner-hint"><?php esc_html_e( 'Search by name, or type a full email address. Only Employer accounts can be added. A co-owner sees the jobs linked to this company, so check each job\'s Company field is set.', 'wp-career-board' ); ?></p>
						<p class="wcb-db-error" role="alert" data-wp-class--wcb-shown="state.ownerError" data-wp-text="state.ownerError"></p>
					</div>
				</section>
			<?php endif; ?>
		</div>

		<!-- VIEW: Post a Job -->
		<div class="wcb-view-panel" id="wcb-panel-postjob" role="region" aria-labelledby="wcb-tab-postjob" data-wp-class--wcb-view-active="state.isViewPostJob">
			<?php
			// Logged-out visitors never reach this point (see the check at the top).
			echo do_blocks( '<!-- wp:wp-career-board/job-form /-->' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</div>

	<?php if ( $wcb_can_bookmark ) : ?>
	<!-- ── Saved Jobs panel ────────────────────────────────────────── -->
	<div class="wcb-view-panel" id="wcb-panel-saved-jobs" role="region" aria-labelledby="wcb-tab-saved-jobs" data-wp-class--wcb-view-active="state.isViewSavedJobs">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Saved jobs', 'wp-career-board' ); ?></h1>
		</div>
		<div class="wcb-cd-loading" role="status" data-wp-class--wcb-shown="state.savedJobsLoading">
			<span class="wcb-cd-spinner" aria-hidden="true"></span>
			<?php esc_html_e( 'Loading…', 'wp-career-board' ); ?>
		</div>
		<p class="wcb-cd-error" role="alert" data-wp-bind--hidden="!state.savedJobsError" data-wp-text="state.savedJobsError"></p>

		<div class="wcb-panel" aria-live="polite" data-wp-class--wcb-shown="state.hasSavedJobs">
			<template data-wp-each--job="state.savedJobs" data-wp-each-key="context.job.id">
				<div class="wcb-cd-bookmark-row">
					<div class="wcb-cd-bookmark-main">
						<h3 class="wcb-cd-bookmark-title">
							<a aria-label="<?php esc_attr_e( 'Bookmarked job', 'wp-career-board' ); ?>" data-wp-bind--aria-label="context.job.title" data-wp-bind--href="context.job.permalink" data-wp-text="context.job.title" target="_blank" rel="noopener noreferrer"></a>
						</h3>
						<div class="wcb-cd-bookmark-meta">
							<span data-wp-text="state.savedMeta"></span>
						</div>
					</div>
					<div class="wcb-cd-bookmark-actions">
						<details class="wcb-row-menu" data-wp-on--toggle="actions.onRowMenuToggle" data-wp-on--keydown="actions.onRowMenuKeydown" data-wp-on-document--click="actions.closeRowMenusOutside">
							<summary class="wcb-btn wcb-btn--outline wcb-btn--sm wcb-row-menu__toggle" data-wp-bind--aria-label="state.savedMenuLabel"><span aria-hidden="true">&#8943;</span></summary>
							<div class="wcb-row-menu__list" data-wp-on--click="actions.closeRowMenu">
								<a class="wcb-row-menu__item" data-wp-bind--href="context.job.permalink" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View ↗', 'wp-career-board' ); ?></a>
								<button type="button" class="wcb-row-menu__item wcb-row-menu__item--danger" data-wp-on--click="actions.unbookmarkJob"><?php esc_html_e( 'Remove', 'wp-career-board' ); ?></button>
							</div>
						</details>
					</div>
				</div>
			</template>
		</div>

		<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noSavedJobs">
			<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'bookmark' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
			<p class="wcb-empty-state__title"><?php esc_html_e( 'No saved jobs', 'wp-career-board' ); ?></p>
			<p class="wcb-empty-state__body"><?php esc_html_e( 'Bookmark a job to find it here.', 'wp-career-board' ); ?></p>
			<a href="<?php echo esc_url( home_url( '/find-jobs/' ) ); ?>" class="wcb-btn wcb-btn--primary"><?php esc_html_e( 'Browse jobs', 'wp-career-board' ); ?></a>
		</div>
	</div>

	<!-- ── Saved Companies panel ──────────────────────────────────── -->
	<div class="wcb-view-panel" id="wcb-panel-saved-companies" role="region" aria-labelledby="wcb-tab-saved-companies" data-wp-class--wcb-view-active="state.isViewSavedCompanies">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Saved companies', 'wp-career-board' ); ?></h1>
		</div>
		<div class="wcb-cd-loading" role="status" data-wp-class--wcb-shown="state.savedCompaniesLoading">
			<span class="wcb-cd-spinner" aria-hidden="true"></span>
			<?php esc_html_e( 'Loading…', 'wp-career-board' ); ?>
		</div>
		<p class="wcb-cd-error" role="alert" data-wp-bind--hidden="!state.savedCompaniesError" data-wp-text="state.savedCompaniesError"></p>

		<div class="wcb-panel" aria-live="polite" data-wp-class--wcb-shown="state.hasSavedCompanies">
			<template data-wp-each--company="state.savedCompanies" data-wp-each-key="context.company.id">
				<div class="wcb-cd-bookmark-row">
					<span class="wcb-avatar wcb-avatar--sm" aria-hidden="true" data-wp-class--wcb-avatar--logo="context.company.logo"><img alt="" loading="lazy" data-wp-bind--src="context.company.logo" data-wp-bind--hidden="!context.company.logo"><span data-wp-bind--hidden="context.company.logo" data-wp-text="context.company.initial"></span></span>
					<div class="wcb-cd-bookmark-main">
						<h3 class="wcb-cd-bookmark-title">
							<a aria-label="<?php esc_attr_e( 'Bookmarked company', 'wp-career-board' ); ?>" data-wp-bind--aria-label="context.company.title" data-wp-bind--href="context.company.permalink" data-wp-text="context.company.title" target="_blank" rel="noopener noreferrer"></a>
						</h3>
						<div class="wcb-cd-bookmark-meta">
							<span data-wp-text="state.savedMeta"></span>
						</div>
					</div>
					<div class="wcb-cd-bookmark-actions">
						<details class="wcb-row-menu" data-wp-on--toggle="actions.onRowMenuToggle" data-wp-on--keydown="actions.onRowMenuKeydown" data-wp-on-document--click="actions.closeRowMenusOutside">
							<summary class="wcb-btn wcb-btn--outline wcb-btn--sm wcb-row-menu__toggle" data-wp-bind--aria-label="state.savedMenuLabel"><span aria-hidden="true">&#8943;</span></summary>
							<div class="wcb-row-menu__list" data-wp-on--click="actions.closeRowMenu">
								<a class="wcb-row-menu__item" data-wp-bind--href="context.company.permalink" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View ↗', 'wp-career-board' ); ?></a>
								<button type="button" class="wcb-row-menu__item wcb-row-menu__item--danger" data-wp-on--click="actions.unbookmarkCompany"><?php esc_html_e( 'Remove', 'wp-career-board' ); ?></button>
							</div>
						</details>
					</div>
				</div>
			</template>
		</div>

		<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noSavedCompanies">
			<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'building' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
			<p class="wcb-empty-state__title"><?php esc_html_e( 'No saved companies', 'wp-career-board' ); ?></p>
			<p class="wcb-empty-state__body"><?php esc_html_e( 'Bookmark a company to find it here.', 'wp-career-board' ); ?></p>
			<a href="<?php echo esc_url( home_url( '/companies/' ) ); ?>" class="wcb-btn wcb-btn--primary"><?php esc_html_e( 'Browse Companies', 'wp-career-board' ); ?></a>
		</div>
	</div>

	<?php endif; ?>

	<?php if ( $wcb_saved_resumes_enabled ) : ?>
	<!-- ── Saved Resumes panel ────────────────────────────────────── -->
	<div class="wcb-view-panel" id="wcb-panel-saved-resumes" role="region" aria-labelledby="wcb-tab-saved-resumes" data-wp-class--wcb-view-active="state.isViewSavedResumes">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Saved resumes', 'wp-career-board' ); ?></h1>
		</div>
		<div class="wcb-cd-loading" role="status" data-wp-class--wcb-shown="state.savedResumesLoading">
			<span class="wcb-cd-spinner" aria-hidden="true"></span>
			<?php esc_html_e( 'Loading…', 'wp-career-board' ); ?>
		</div>
		<p class="wcb-cd-error" role="alert" data-wp-bind--hidden="!state.savedResumesError" data-wp-text="state.savedResumesError"></p>

		<div class="wcb-panel" aria-live="polite" data-wp-class--wcb-shown="state.hasSavedResumes">
			<template data-wp-each--resume="state.savedResumes" data-wp-each-key="context.resume.id">
				<div class="wcb-cd-bookmark-row">
					<span class="wcb-avatar wcb-avatar--round wcb-avatar--sm" aria-hidden="true"><img alt="" loading="lazy" data-wp-bind--src="context.resume.avatar"></span>
					<div class="wcb-cd-bookmark-main">
						<h3 class="wcb-cd-bookmark-title">
							<a aria-label="<?php esc_attr_e( 'Bookmarked resume', 'wp-career-board' ); ?>" data-wp-bind--aria-label="context.resume.title" data-wp-bind--href="context.resume.permalink" data-wp-text="context.resume.title" target="_blank" rel="noopener noreferrer"></a>
						</h3>
						<div class="wcb-cd-bookmark-meta">
							<span data-wp-text="state.savedMeta"></span>
						</div>
					</div>
					<div class="wcb-cd-bookmark-actions">
						<details class="wcb-row-menu" data-wp-on--toggle="actions.onRowMenuToggle" data-wp-on--keydown="actions.onRowMenuKeydown" data-wp-on-document--click="actions.closeRowMenusOutside">
							<summary class="wcb-btn wcb-btn--outline wcb-btn--sm wcb-row-menu__toggle" data-wp-bind--aria-label="state.savedMenuLabel"><span aria-hidden="true">&#8943;</span></summary>
							<div class="wcb-row-menu__list" data-wp-on--click="actions.closeRowMenu">
								<a class="wcb-row-menu__item" data-wp-bind--href="context.resume.permalink" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View ↗', 'wp-career-board' ); ?></a>
								<button type="button" class="wcb-row-menu__item wcb-row-menu__item--danger" data-wp-on--click="actions.unbookmarkResume"><?php esc_html_e( 'Remove', 'wp-career-board' ); ?></button>
							</div>
						</details>
					</div>
				</div>
			</template>
		</div>

		<div class="wcb-empty-state wcb-empty-state--plain wcb-empty-state--toggle" data-wp-class--wcb-shown="state.noSavedResumes">
			<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'users' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
			<p class="wcb-empty-state__title"><?php esc_html_e( 'No saved resumes', 'wp-career-board' ); ?></p>
			<p class="wcb-empty-state__body"><?php esc_html_e( 'Bookmark a candidate to find it here.', 'wp-career-board' ); ?></p>
			<?php if ( \WCB\Admin\Pages::url( 'resume_archive_page' ) ) : ?>
			<a href="<?php echo esc_url( \WCB\Admin\Pages::url( 'resume_archive_page' ) ); ?>" class="wcb-btn wcb-btn--primary"><?php esc_html_e( 'Browse Candidates', 'wp-career-board' ); ?></a>
			<?php endif; ?>
		</div>
	</div>
	<?php endif; ?>

	<!-- ── Settings panel ─────────────────────────────────────────── -->
	<div class="wcb-view-panel" id="wcb-panel-settings" role="region" aria-labelledby="wcb-tab-settings" data-wp-class--wcb-view-active="state.isViewSettings">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Account Settings', 'wp-career-board' ); ?></h1>
		</div>
		<form class="wcb-panel wcb-panel--form wcb-shown" data-wp-on--submit="actions.saveAccount">
			<?php // The account's sign-in name, hidden: password managers pair it with the fields below. ?>
			<input type="text" autocomplete="username" value="<?php echo esc_attr( wp_get_current_user()->user_login ); ?>" hidden>
			<p class="wcb-account-msg" role="status" data-wp-bind--hidden="!state.accountMsg" data-wp-bind--data-type="state.accountMsgType" data-wp-text="state.accountMsg"></p>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-emp-account-name"><?php esc_html_e( 'Display Name', 'wp-career-board' ); ?></label>
				<input type="text" id="wcb-emp-account-name" class="wcb-input" autocomplete="name" data-wp-bind--value="state.accountName" data-wp-on--input="actions.updateField" data-wcb-field="accountName" />
			</div>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-emp-account-email"><?php esc_html_e( 'Email', 'wp-career-board' ); ?></label>
				<input type="email" id="wcb-emp-account-email" class="wcb-input" autocomplete="email" data-wp-bind--value="state.accountEmail" data-wp-on--input="actions.updateField" data-wcb-field="accountEmail" />
			</div>
			<?php // Asked only once the email changes: the Change Password form below asks for it otherwise. ?>
			<div class="wcb-form-field" hidden data-wp-bind--hidden="!state.emailChanged">
				<label class="wcb-form-label" for="wcb-emp-account-emailpw"><?php esc_html_e( 'Current password', 'wp-career-board' ); ?></label>
				<input type="password" id="wcb-emp-account-emailpw" class="wcb-input" autocomplete="current-password" data-wp-bind--value="state.accountEmailPassword" data-wp-on--input="actions.updateField" data-wcb-field="accountEmailPassword" />
				<span class="wcb-field-hint"><?php esc_html_e( 'Needed only if you change your email.', 'wp-career-board' ); ?></span>
			</div>
			<div class="wcb-form-field">
				<button type="submit" class="wcb-btn wcb-btn--primary" data-wp-bind--disabled="state.accountSaving"><?php esc_html_e( 'Save changes', 'wp-career-board' ); ?></button>
			</div>
		</form>

		<div class="wcb-page-header wcb-page-header--section">
			<h2 class="wcb-page-subtitle"><?php esc_html_e( 'Change Password', 'wp-career-board' ); ?></h2>
		</div>
		<form class="wcb-panel wcb-panel--form wcb-shown" data-wp-on--submit="actions.changePassword">
			<?php // The account's sign-in name, hidden: password managers pair it with the fields below. ?>
			<input type="text" autocomplete="username" value="<?php echo esc_attr( wp_get_current_user()->user_login ); ?>" hidden>
			<p class="wcb-account-msg" role="status" data-wp-bind--hidden="!state.pwMsg" data-wp-bind--data-type="state.pwMsgType" data-wp-text="state.pwMsg"></p>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-emp-account-curpw"><?php esc_html_e( 'Current password', 'wp-career-board' ); ?></label>
				<input type="password" id="wcb-emp-account-curpw" class="wcb-input" autocomplete="current-password" data-wp-bind--value="state.curPassword" data-wp-on--input="actions.updateField" data-wcb-field="curPassword" />
			</div>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-emp-account-newpw"><?php esc_html_e( 'New Password', 'wp-career-board' ); ?></label>
				<input type="password" id="wcb-emp-account-newpw" class="wcb-input" autocomplete="new-password" data-wp-bind--value="state.newPassword" data-wp-on--input="actions.updateField" data-wcb-field="newPassword" />
			</div>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-emp-account-confpw"><?php esc_html_e( 'Confirm New Password', 'wp-career-board' ); ?></label>
				<input type="password" id="wcb-emp-account-confpw" class="wcb-input" autocomplete="new-password" data-wp-bind--value="state.confPassword" data-wp-on--input="actions.updateField" data-wcb-field="confPassword" />
			</div>
			<div class="wcb-form-field">
				<button type="submit" class="wcb-btn wcb-btn--secondary" data-wp-bind--disabled="state.pwSaving"><?php esc_html_e( 'Update password', 'wp-career-board' ); ?></button>
			</div>
		</form>
		<?php
		$wcb_email_prefs_for = 'employer';
		require WCB_DIR . 'templates/parts/email-preferences.php';
		require WCB_DIR . 'templates/parts/privacy-settings.php';
		?>
	</div>

	<?php if ( $wcb_show_credits && '' !== $wcb_credits_panel ) : ?>
	<!-- VIEW: Credits (Pro) -->
	<div class="wcb-view-panel" id="wcb-panel-credits" role="region" aria-labelledby="wcb-tab-credits" data-wp-class--wcb-view-active="state.isViewCredits">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Credits', 'wp-career-board' ); ?></h1>
		</div>
		<?php
		// Pro's credits panel (trusted Interactivity HTML; see note at top).
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted plugin Interactivity markup.
		echo $wcb_credits_panel;
		?>
	</div>
	<?php endif; ?>

	<?php if ( $wcb_bell_enabled ) : ?>
	<!-- VIEW: Notifications (Pro) -->
	<div class="wcb-view-panel" id="wcb-panel-notifications" role="region" aria-labelledby="wcb-tab-notifications" data-wp-class--wcb-view-active="state.isViewNotifications">
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php esc_html_e( 'Notifications', 'wp-career-board' ); ?></h1>
		</div>
		<?php
		// Pro's notifications-list markup (trusted Interactivity HTML; see note at top).
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted plugin Interactivity markup.
		echo $wcb_module_renders['notifications_bell'];
		?>
	</div>
	<?php endif; ?>

	</div>
</div>

</div>
