<?php
/**
 * Block render: wp-career-board/job-form-simple — single-page job posting form.
 *
 * Sibling of wcb/job-form (the multi-step wizard) for embeds where every
 * field on one screen is the right UX: sidebars, modals, partner pages,
 * single-page sites, classic themes without much vertical real estate.
 *
 * Submits to the same POST /wcb/v1/jobs endpoint and honours the same
 * extensibility hooks as the wizard:
 *   Filter: wcb_job_form_fields( array $groups, int $board_id )
 *   Filter: wcb_job_form_simple_initial_state( array $state, array $attributes )
 *   Action: wcb_job_form_simple_extra_fields( array $attributes )
 *
 * Does NOT support edit mode by design — single-page form is for posting,
 * not editing. Editing routes through the wizard.
 *
 * @package WP_Career_Board
 * @since   1.1.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$wcb_can_post_job = \WCB\Core\Access::can( 'wcb/post-jobs' );

if ( ! is_user_logged_in() || ! $wcb_can_post_job ) {
	require WCB_DIR . 'templates/parts/post-job-gate.php';
	return;
}

$wcb_board_id_attr = isset( $attributes['boardId'] ) ? (int) $attributes['boardId'] : 0;
// A board picked in the editor that was since trashed or deleted takes no jobs
// (sanitize_board_id() is the one check), so the form opens like an unscoped one.
if ( $wcb_board_id_attr > 0 && \WCB\Modules\Jobs\JobsMeta::sanitize_board_id( $wcb_board_id_attr ) !== $wcb_board_id_attr ) {
	$wcb_board_id_attr = 0;
}
$wcb_compact_attr  = ! empty( $attributes['compact'] );

// ── Board picker options — mirrors blocks/job-form/render.php so multi-board
// sites (Pro) get a dropdown and the employer can target the post at a
// specific board. Single-board sites skip the picker entirely; the REST
// callback falls back to the default board when state.boardId stays 0.
// Per-board credit cost + currency maps let view.js update state.creditCost
// and state.currencyCode when the employer switches boards. Pro fulfils both
// overrides via the wcb_board_credit_cost and wcb_board_currency filters.
$wcb_board_credit_costs = array();
$wcb_board_currencies   = array();
$wcb_board_options      = \WCB\Modules\Boards\BoardsModule::options_for_employer( get_current_user_id() );
foreach ( $wcb_board_options as $wcb_b ) {
	$wcb_board_credit_costs[ (int) $wcb_b['id'] ] = (int) apply_filters( 'wcb_board_credit_cost', 0, (int) $wcb_b['id'] );
	$wcb_board_currencies[ (int) $wcb_b['id'] ]   = (string) apply_filters( 'wcb_board_currency', '', (int) $wcb_b['id'] );
}

// Resolve effective board id: explicit attribute → site-wide default option → first option.
$wcb_resolved_board_id = $wcb_board_id_attr;
if ( 0 === $wcb_resolved_board_id && ! empty( $wcb_board_options ) ) {
	$wcb_resolved_board_id = \WCB\Modules\Boards\BoardsModule::default_for( $wcb_board_options );
}

// Open on a board the employer can afford, not on a paid default that greets a
// 0-credit employer with "This board requires 3 credits" (site admins post free).
$wcb_credit_balance = (int) apply_filters( 'wcb_employer_credit_balance', 0, get_current_user_id() );
if ( 0 === $wcb_board_id_attr && ( $wcb_board_credit_costs[ $wcb_resolved_board_id ] ?? 0 ) > $wcb_credit_balance && ! \WCB\Modules\Jobs\JobPayment::is_exempt() ) {
	foreach ( $wcb_board_options as $wcb_opt ) {
		if ( ( $wcb_board_credit_costs[ (int) $wcb_opt['id'] ] ?? 0 ) <= $wcb_credit_balance ) {
			$wcb_resolved_board_id = (int) $wcb_opt['id'];
			break;
		}
	}
}

// ── Taxonomy terms ─────────────────────────────────────────────────────────
$wcb_categories = \WCB\Core\Taxonomy::options( 'wcb_category' );
$wcb_job_types  = \WCB\Core\Taxonomy::options( 'wcb_job_type' );
// Location dropdown is scoped to the employer's company HQ + reserved
// 'remote' / 'other' terms. Admins (wcb/manage-settings) still get every term.
$wcb_locations   = \WCB\Core\Locations::get_dropdown_terms( get_current_user_id() );
$wcb_experiences = \WCB\Core\Taxonomy::options( 'wcb_experience' );

// ── Currency: site-wide admin setting → USD. One source of truth across every
// employer; the dropdown still lets them override per job.
$wcb_user_id      = get_current_user_id();
$wcb_company_id   = \WCB\Core\CompanyMetaShape::resolve_company_id( $wcb_user_id );
$wcb_company_post = $wcb_company_id ? get_post( $wcb_company_id ) : null;
$wcb_company_name = ( $wcb_company_post instanceof \WP_Post ) ? \WCB\Core\Text::title( $wcb_company_post->post_title ) : '';
// Company picker: the companies this employer runs.
$wcb_companies = \WCB\Modules\Employers\EmployersModule::owned_companies( $wcb_user_id, true );

$wcb_currency_catalog = \WCB\Admin\AdminSettings::get_currency_catalog();

$wcb_preferred        = \WCB\Modules\Jobs\JobsMeta::default_currency();
$wcb_default_currency = array_key_exists( $wcb_preferred, $wcb_currency_catalog )
	? $wcb_preferred
	: ( array_key_exists( 'USD', $wcb_currency_catalog ) ? 'USD' : (string) array_key_first( $wcb_currency_catalog ) );

// Pro returns a per-board currency override when boardId is set — same wiring
// as the wizard so the form pre-fills the right currency when targeting a
// board that doesn't accept the site default (e.g. a JPY-only partner board).
$wcb_board_currency   = $wcb_resolved_board_id > 0
	? (string) apply_filters( 'wcb_board_currency', '', $wcb_resolved_board_id )
	: '';
$wcb_initial_currency = $wcb_board_currency && array_key_exists( $wcb_board_currency, $wcb_currency_catalog )
	? $wcb_board_currency
	: $wcb_default_currency;

// ── Credits ────────────────────────────────────────────────────────────────
// Credit cost for the board the form opens on, plus a per-board map so view.js
// can swap the banner when the employer switches boards.
$wcb_credit_cost = (int) apply_filters( 'wcb_board_credit_cost', 0, $wcb_resolved_board_id );
// A paid board's price includes one featured period (Pro), so the form offers
// it as included, not for sale. Read before admins' free posting zeroes the prices.
$wcb_board_feature_included = array_map( static fn( int $cost ): bool => $cost > 0, $wcb_board_credit_costs + array( $wcb_resolved_board_id => $wcb_credit_cost ) );
// Site admins post for free (JobPayment::is_exempt()).
if ( \WCB\Modules\Jobs\JobPayment::is_exempt() ) {
	$wcb_credit_cost        = 0;
	$wcb_board_credit_costs = array_map( '__return_zero', $wcb_board_credit_costs );
}

/**
 * Pre-resolve the pluralised credit noun ("1 credit" / "5 credits") server-side.
 *
 * The count is always known at render time (site default board + every board in
 * the picker), so PHP picks the correct plural form for the active locale. Never
 * seed a fixed "one" + "many" pair and branch on `count === 1` in JS: that is
 * only correct in 2-form locales and silently breaks Polish (2/5/22), Russian
 * (1/2/5) and Arabic (six forms).
 *
 * @param int $cost Number of credits.
 * @return string Localised noun phrase, number already run through number_format_i18n().
 */
$wcb_credit_noun = static function ( int $cost ): string {
	return sprintf(
		/* translators: %s: number of credits, already formatted for the locale. */
		_n( '%s credit', '%s credits', $cost, 'wp-career-board' ),
		number_format_i18n( $cost )
	);
};

$wcb_board_credit_nouns = array();
foreach ( $wcb_board_credit_costs as $wcb_bid => $wcb_bcost ) {
	$wcb_board_credit_nouns[ (int) $wcb_bid ] = $wcb_credit_noun( (int) $wcb_bcost );
}

// ── Deadline ───────────────────────────────────────────────────────────────
// Default from the board's listing length; the employer may pick any date up to
// it (owner decision, 1.8.1) and REST caps it at the same maximum.
$wcb_deadline     = \WCB\Core\Time::date_input( \WCB\Core\JobDeadline::default_end_for_board( $wcb_resolved_board_id ) );
$wcb_deadline_max = \WCB\Core\JobDeadline::max_days( array_merge( array( $wcb_resolved_board_id ), wp_list_pluck( $wcb_board_options, 'id' ) ) );

// ── Initial Interactivity state ────────────────────────────────────────────
/**
 * Filter the initial state for the single-page job form.
 *
 * @since 1.1.0
 *
 * @param array $state      Default initial state.
 * @param array $attributes Block attributes.
 */
$wcb_state = apply_filters(
	'wcb_job_form_simple_initial_state',
	array(
		'title'             => '',
		'description'       => '',
		'salaryMin'         => '',
		'salaryMax'         => '',
		'currencyCode'      => $wcb_initial_currency,
		'defaultCurrency'   => $wcb_default_currency,
		'salaryType'        => 'yearly',
		'remote'            => false,
		'deadline'          => $wcb_deadline,
		// The picker clamps to the same per-board maximum JobDeadline::cap()
		// applies on save (empty for moderators), so a date is never cut silently.
		'deadlineMax'       => $wcb_deadline_max[ $wcb_resolved_board_id ],
		'boardDeadlineMax'  => (object) $wcb_deadline_max,
		'deadlineClamped'   => false,
		'deadlineMin'       => ( new \DateTimeImmutable( \WCB\Core\Time::today() ) )->modify( '+1 day' )->format( 'Y-m-d' ),
		// Site locale as a BCP-47 tag ("de-DE"). Sibling of 'i18n', not inside it:
		// it is a locale tag, not a translatable string. view.js hands it to
		// Intl.NumberFormat so numbers group per the SITE locale.
		'locale'            => \WCB\Core\SalaryFormat::locale(),
		'applyUrl'          => '',
		'applyEmail'        => '',
		'locationSlug'      => '',
		'locationCustom'    => '',
		'typeSlug'          => '',
		'categorySlugs'     => array(),
		'expSlug'           => '',
		'tags'              => '',
		// Board picker state mirrors the wizard so future board-related changes
		// flow through both forms. The dropdown's visibility is gated by an inline
		// PHP `count( $wcb_board_options ) > 1` check in the markup below; single-board
		// sites suppress it and the REST callback falls back to the default board id
		// when boardId stays 0.
		'boardId'           => $wcb_resolved_board_id,
		'boardOptions'      => $wcb_board_options,
		'companyId'         => $wcb_company_id,
		'companyName'       => $wcb_company_name,
		'companyNames'      => (object) $wcb_companies,
		'submitting'        => false,
		'submitted'         => false,
		'_aiGenerating'     => false,
		'jobUrl'            => '',
		'jobStatus'         => '',
		'error'             => '',
		'apiBase'           => untrailingslashit( rest_url( 'wcb/v1' ) ),
		'nonce'             => wp_create_nonce( 'wp_rest' ),
		// Browser draft of the job, one per site and member.
		'draftKey'          => 'wcb-job-draft-simple-' . get_current_blog_id() . '-' . $wcb_user_id,
		'draftRestored'     => false,
		'creditCost'        => $wcb_credit_cost,
		// Pre-resolved pluralised noun for the ACTIVE board's credit cost. PHP
		// owns the plural form; JS only interpolates it into a sentence.
		'creditNoun'        => $wcb_credit_noun( $wcb_credit_cost ),
		// Per-board cost lookup so view.js can recompute creditCost when the
		// employer switches boards in the picker. Object keyed by board ID.
		'boardCreditCosts'  => array_map( 'intval', $wcb_board_credit_costs ),
		// Matching per-board map of pre-resolved plural nouns, so a board switch
		// swaps the whole noun instead of asking JS to guess the plural form.
		'boardCreditNouns'  => $wcb_board_credit_nouns,
		// Per-board currency override map so view.js can update currencyCode
		// on board switch. Empty string means no override - keep current.
		'boardCurrencies'   => array_map( 'strval', $wcb_board_currencies ),
		'creditBalance'     => $wcb_credit_balance,
		'creditPurchaseUrl' => (string) apply_filters( 'wcb_credit_purchase_url', '' ),
		'buyUrl'            => '',
		'featured'          => false,
		// Boards whose price includes featuring; view.js `featureIncluded` reads the picked one.
		'featureBoards'     => (object) $wcb_board_feature_included,
		'featureIncluded'   => static fn (): bool => ! empty( $wcb_board_feature_included[ $wcb_resolved_board_id ] ),
		'featureError'      => '',
		// Server half of view.js `isGroupOnBoard` (custom-field groups per board).
		'isGroupOnBoard'    => static fn (): bool => \WCB\Core\FormCustomFields::group_on_board( $wcb_resolved_board_id ),
		'customFields'      => (object) array(),

		/*
		 * ── Translated strings for view.js ─────────────────────────────────
		 * view.js is a script MODULE (block.json: viewScriptModule). Script
		 * modules cannot load JED translation files — wp_set_script_module_translations()
		 * only lands in WP 7.0 and core does not register @wordpress/i18n as a
		 * module. Seeding here is therefore the ONLY way view.js can render a
		 * translated string, and it keeps every literal in the .pot file.
		 *
		 * Contract: every key below is read in view.js via t( 'key', 'English fallback' ).
		 * Adding a t() read without adding the key here silently ships English.
		 */
		'i18n'              => array(
			// Credit banner. JS interpolates the pre-resolved credit noun and the
			// live balance (formatted with Intl.NumberFormat against state.locale).
			/* translators: 1: pluralised credit cost ("1 credit" / "5 credits"), 2: employer's current balance. */
			'creditInsufficient'       => __( 'This board requires %1$s. Your balance: %2$s. Please purchase more credits.', 'wp-career-board' ),
			/* translators: 1: pluralised credit cost ("1 credit" / "5 credits"), 2: employer's current balance. */
			'creditInsufficientNoBuy'  => __( 'This board requires %1$s. Your balance: %2$s. Contact the site owner to add credits.', 'wp-career-board' ),
			/* translators: 1: pluralised credit cost ("1 credit" / "5 credits"), 2: balance after deduction, 3: current balance. */
			'creditDeduction'          => __( 'Posting deducts %1$s. Balance after: %2$s (currently %3$s).', 'wp-career-board' ),

			// Listing window notice.
			/* translators: %1$s: localised expiry date, e.g. "June 12, 2026". */
			'listingWindow'            => __( 'Your listing stays live until %1$s. After that you can reopen it from your dashboard.', 'wp-career-board' ),
			/* translators: %s: latest allowed deadline date. */
			'deadlineHelp'             => __( 'Pick a date from tomorrow up to %s, the longest this board allows.', 'wp-career-board' ),

			// AI description generator.
			'errorAiNoTitle'           => __( 'Enter a job title first so AI can generate a description.', 'wp-career-board' ),
			'errorAiFailed'            => __( 'Failed to generate description. Please try again.', 'wp-career-board' ),

			// Submit-time validation + transport errors.
			'errorTitleRequired'       => __( 'Job title is required.', 'wp-career-board' ),
			'errorSalaryRange'         => __( 'The minimum salary is more than the maximum.', 'wp-career-board' ),
			'errorApplyUrl'            => \WCB\Core\Text::web_url_error( true ),
			'errorApplyEmail'          => __( 'Apply email is not a valid email address.', 'wp-career-board' ),
			'errorSalaryAmount'        => sprintf( /* translators: %s: the largest salary accepted, e.g. 1,000,000,000 */ __( 'Enter a salary from 0 to %s.', 'wp-career-board' ), number_format_i18n( \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ) ),
			'errorDescriptionRequired' => __( 'Job description is required.', 'wp-career-board' ),
			'errorSessionExpired'      => __( 'You have been signed out. Sign in again in a new tab, then submit again here. Your job details are still on this page.', 'wp-career-board' ),
			/* translators: 1: pluralised credit cost ("1 credit" / "5 credits"), 2: employer's current balance. */
			'errorInsufficientCredits' => __( 'Insufficient credits. This board requires %1$s but your balance is %2$s.', 'wp-career-board' ),
			'errorConnection'          => __( 'Connection error. Please check your network and try again.', 'wp-career-board' ),
			'errorGeneric'             => __( 'Job could not be posted. Please try again.', 'wp-career-board' ),
		),
	),
	$attributes
);

// Paid Featured upgrade (Pro prices it; 0 means not offered).
$wcb_featured_cost = (int) apply_filters( 'wcb_featured_upgrade_cost', 0 );
$wcb_featured_days = \WCB\Admin\Settings::int( 'apply_featured_days', 30 );

wp_interactivity_state( 'wcb-job-form-simple', $wcb_state );

$wcb_wrapper_class = 'wcb-form-simple' . ( $wcb_compact_attr ? ' wcb-form-simple--compact' : '' );
?>
<div
	<?php echo get_block_wrapper_attributes( array( 'class' => $wcb_wrapper_class ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	data-wp-interactive="wcb-job-form-simple"
	data-wp-init="callbacks.restoreDraft"
	data-wp-watch="callbacks.saveDraft"
>

	<?php if ( ! \WCB\Core\ArchiveHeading::page_has_h1() ) : ?>
		<div class="wcb-page-header">
			<h1 class="wcb-page-title"><?php echo esc_html( _x( 'Post a Job', 'page title', 'wp-career-board' ) ); ?></h1>
		</div>
	<?php endif; ?>

	<?php require WCB_DIR . 'templates/parts/company-reminder.php'; ?>

	<div class="wcb-draft-notice" role="status" hidden data-wp-bind--hidden="!state.draftRestored">
		<p class="wcb-draft-notice__text"><?php esc_html_e( 'We kept the job you were writing on this device.', 'wp-career-board' ); ?></p>
		<button type="button" class="wcb-btn wcb-btn--ghost wcb-btn--sm" data-wp-on--click="actions.resetForm"><?php esc_html_e( 'Start over', 'wp-career-board' ); ?></button>
	</div>

	<!-- Honeypot — bots filling all fields trigger a fake success. -->
	<label class="wcb-hp" aria-hidden="true">
		<span><?php esc_html_e( 'Leave this field blank', 'wp-career-board' ); ?></span>
		<input type="text" id="wcb-hp-simple" name="wcb_hp" tabindex="-1" autocomplete="off" />
	</label>

	<!-- Success state: the multi-step form's panel (blocks/job-form/render.php), styles shared in wcb-ui.css. -->
	<?php
	$wcb_my_jobs_url = \WCB\Admin\Pages::url( 'employer_dashboard_page' );
	$wcb_my_jobs_url = '' !== $wcb_my_jobs_url ? $wcb_my_jobs_url . '#jobs' : '';
	?>
	<div class="wcb-form-success" data-wp-class--wcb-form-success--show="state.submitted">
		<span class="wcb-form-success__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
		<div>
			<p class="wcb-form-success__title">
				<span data-wp-class--wcb-hidden="state.jobPending"><?php esc_html_e( 'Job posted successfully!', 'wp-career-board' ); ?></span>
				<span data-wp-class--wcb-hidden="!state.jobPending">
					<?php esc_html_e( 'Job submitted for review. You\'ll be notified once it\'s approved.', 'wp-career-board' ); ?>
				</span>
			</p>
			<p
				class="wcb-form-success__meta"
				data-wp-class--wcb-hidden="!state.hasListingWindow"
				data-wp-text="state.listingWindowMessage"
			></p>
			<p class="wcb-form-success__meta" hidden data-wp-bind--hidden="!state.featureError" data-wp-text="state.featureError"></p>
			<a class="wcb-form-success__link" data-wp-bind--href="state.jobUrl" data-wp-class--wcb-hidden="!state.showJobLink">
				<?php esc_html_e( 'View your job listing →', 'wp-career-board' ); ?>
			</a>
			<div class="wcb-form-success__actions">
				<?php if ( $wcb_my_jobs_url ) : ?>
					<a class="wcb-btn wcb-btn--primary" href="<?php echo esc_url( $wcb_my_jobs_url ); ?>"><?php esc_html_e( 'View my jobs', 'wp-career-board' ); ?></a>
				<?php endif; ?>
				<button type="button" class="wcb-form-success__reset" data-wp-on--click="actions.resetForm">
					<?php esc_html_e( 'Post another job', 'wp-career-board' ); ?>
				</button>
			</div>
		</div>
	</div>

	<!-- Form -->
	<div class="wcb-form-simple__body" data-wp-class--wcb-hidden="state.submitted">

		<!-- Error banner -->
		<p class="wcb-form-simple__error" role="alert" data-wp-class--wcb-shown="state.error" data-wp-text="state.error"></p>
		<p class="wcb-form-buy" hidden data-wp-bind--hidden="!state.buyUrl"><a class="wcb-btn wcb-btn--secondary" data-wp-bind--href="state.buyUrl"><?php esc_html_e( 'Buy credits', 'wp-career-board' ); ?></a></p>

		<!-- Credit banner -->
		<p
			class="wcb-form-simple__credit"
			data-wp-class--wcb-shown="state.hasCreditBanner"
			data-wp-class--wcb-form-simple__credit--warn="state.hasInsufficientCredits"
			data-wp-text="state.creditMessage"
		></p>

		<!-- ── Section 1: Basics ───────────────────────────────────── -->
		<section class="wcb-form-simple__section">
			<p class="wcb-form-simple__eyebrow"><?php esc_html_e( 'About the role', 'wp-career-board' ); ?></p>

			<?php if ( count( $wcb_board_options ) > 1 ) : ?>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-simple-board-id">
					<?php esc_html_e( 'Post to Board', 'wp-career-board' ); ?>
				</label>
				<select
					id="wcb-simple-board-id"
					class="wcb-field"
					data-wcb-field="boardId"
					data-wp-bind--value="state.boardId"
					data-wp-on--change="actions.updateField"
				>
					<?php foreach ( $wcb_board_options as $wcb_b ) : ?>
						<option value="<?php echo (int) $wcb_b['id']; ?>" <?php selected( $wcb_resolved_board_id, (int) $wcb_b['id'] ); ?>>
							<?php echo esc_html( $wcb_b['title'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php endif; ?>

			<?php if ( count( $wcb_companies ) > 1 ) : ?>
			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-simple-company-id">
					<?php esc_html_e( 'Company', 'wp-career-board' ); ?>
				</label>
				<select
					id="wcb-simple-company-id"
					class="wcb-field"
					data-wcb-field="companyId"
					data-wp-bind--value="state.companyId"
					data-wp-on--change="actions.updateField"
				>
					<?php foreach ( $wcb_companies as $wcb_cid => $wcb_cname ) : ?>
						<option value="<?php echo (int) $wcb_cid; ?>" <?php selected( $wcb_company_id, (int) $wcb_cid ); ?>>
							<?php echo esc_html( $wcb_cname ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php endif; ?>

			<div class="wcb-form-field">
				<label class="wcb-form-label" for="wcb-simple-title">
					<?php esc_html_e( 'Job title', 'wp-career-board' ); ?>
					<span class="wcb-required" aria-hidden="true">*</span>
				</label>
				<input
					id="wcb-simple-title"
					type="text"
					class="wcb-field"
					placeholder="<?php esc_attr_e( 'e.g. Senior PHP Developer', 'wp-career-board' ); ?>"
					data-wcb-field="title"
					data-wp-bind--value="state.title"
					data-wp-on--input="actions.updateField"
					required
				/>
			</div>

			<div class="wcb-form-field">
				<div class="wcb-form-label-row">
					<label class="wcb-form-label" for="wcb-simple-desc">
						<?php esc_html_e( 'Job description', 'wp-career-board' ); ?>
						<span class="wcb-required" aria-hidden="true">*</span>
					</label>
					<?php if ( apply_filters( 'wcb_ai_description_enabled', false ) ) : ?>
					<button type="button" class="wcb-ai-btn"
						data-wp-on--click="actions.generateDescription"
						data-wp-bind--disabled="state._aiGenerating"
					>
						<span data-wp-class--wcb-hidden="state._aiGenerating">&#10024; <?php esc_html_e( 'Generate with AI', 'wp-career-board' ); ?></span>
						<span data-wp-class--wcb-hidden="!state._aiGenerating"><?php esc_html_e( 'Generating…', 'wp-career-board' ); ?></span>
					</button>
					<?php endif; ?>
				</div>
				<div class="wcb-editor" data-placeholder="<?php esc_attr_e( 'Describe the role, responsibilities and requirements…', 'wp-career-board' ); ?>">
					<?php require dirname( __DIR__ ) . '/job-form/editor-toolbar.php'; ?>
					<div class="wcb-editor-holder" id="wcb-editor-job-desc-simple"></div>
					<textarea
						id="wcb-simple-desc"
						class="wcb-editor-source"
						rows="1"
						tabindex="-1"
						aria-label="<?php esc_attr_e( 'Job description', 'wp-career-board' ); ?>"
						data-wcb-field="description"
						data-wp-bind--value="state.description"
						data-wp-on--input="actions.updateField"
						required
					></textarea>
				</div>
			</div>
		</section>

		<!-- ── Section 2: Classification ───────────────────────────── -->
		<section class="wcb-form-simple__section">
			<p class="wcb-form-simple__eyebrow"><?php esc_html_e( 'Classification', 'wp-career-board' ); ?></p>

			<div class="wcb-form-simple__tax-grid">
				<?php
				$wcb_jobcat_form  = 'wcb-job-form-simple';
				$wcb_jobcat_id    = 'wcb-simple-category';
				$wcb_jobcat_terms = $wcb_categories;
				require WCB_DIR . 'templates/parts/job-category-field.php';
				?>
				<div class="wcb-form-field">
					<label class="wcb-form-label" for="wcb-simple-type"><?php esc_html_e( 'Job type', 'wp-career-board' ); ?></label>
					<select id="wcb-simple-type" class="wcb-field" data-wcb-field="typeSlug" data-wp-bind--value="state.typeSlug" data-wp-on--change="actions.updateField">
						<option value=""><?php esc_html_e( 'Select a job type', 'wp-career-board' ); ?></option>
						<?php foreach ( $wcb_job_types as $wcb_t ) : ?>
							<option value="<?php echo esc_attr( $wcb_t->slug ); ?>"><?php echo esc_html( $wcb_t->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="wcb-form-field">
					<label class="wcb-form-label" for="wcb-simple-location"><?php esc_html_e( 'Location', 'wp-career-board' ); ?></label>
					<select id="wcb-simple-location" class="wcb-field" data-wcb-field="locationSlug" data-wp-bind--value="state.locationSlug" data-wp-on--change="actions.updateField">
						<option value=""><?php esc_html_e( 'Select a location', 'wp-career-board' ); ?></option>
						<?php foreach ( $wcb_locations as $wcb_t ) : ?>
							<option value="<?php echo esc_attr( $wcb_t->slug ); ?>"><?php echo esc_html( $wcb_t->name ); ?></option>
						<?php endforeach; ?>
						<option value="__custom__"><?php esc_html_e( 'Other (enter manually)…', 'wp-career-board' ); ?></option>
					</select>
					<input
						type="text"
						id="wcb-simple-location-custom"
						class="wcb-field wcb-field--mt"
						data-wcb-field="locationCustom"
						data-wp-bind--value="state.locationCustom"
						data-wp-on--input="actions.updateField"
						data-wp-class--wcb-hidden="!state.locationIsCustom"
						aria-label="<?php esc_attr_e( 'Custom location', 'wp-career-board' ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. Berlin, DE or Remote - Europe', 'wp-career-board' ); ?>"
						maxlength="120"
					/>
				</div>
				<div class="wcb-form-field">
					<label class="wcb-form-label" for="wcb-simple-exp"><?php esc_html_e( 'Experience', 'wp-career-board' ); ?></label>
					<select id="wcb-simple-exp" class="wcb-field" data-wcb-field="expSlug" data-wp-bind--value="state.expSlug" data-wp-on--change="actions.updateField">
						<option value=""><?php esc_html_e( 'Select experience level', 'wp-career-board' ); ?></option>
						<?php foreach ( $wcb_experiences as $wcb_t ) : ?>
							<option value="<?php echo esc_attr( $wcb_t->slug ); ?>"><?php echo esc_html( $wcb_t->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>

			<?php
			$wcb_tagfield_form = 'wcb-job-form-simple';
			$wcb_tagfield_id   = 'wcb-simple-tags';
			$wcb_tagfield_hint = __( 'Comma-separated.', 'wp-career-board' );
			require WCB_DIR . 'templates/parts/job-tag-field.php';
			?>
		</section>

		<!-- ── Section 3: Compensation & Schedule ──────────────────── -->
		<section class="wcb-form-simple__section">
			<p class="wcb-form-simple__eyebrow"><?php esc_html_e( 'Compensation & schedule', 'wp-career-board' ); ?></p>

			<div class="wcb-form-field">
				<span class="wcb-form-label"><?php esc_html_e( 'Salary Range', 'wp-career-board' ); ?></span>
				<div class="wcb-salary-row">
					<select class="wcb-field" data-wcb-field="currencyCode" data-wp-bind--value="state.currencyCode" data-wp-on--change="actions.updateField" aria-label="<?php esc_attr_e( 'Currency', 'wp-career-board' ); ?>">
						<?php foreach ( $wcb_currency_catalog as $wcb_code => $wcb_meta ) : ?>
							<option value="<?php echo esc_attr( $wcb_code ); ?>">
								<?php
								printf(
									/* translators: 1: code (USD), 2: name (US Dollar), 3: symbol ($). */
									esc_html__( '%1$s  -  %2$s (%3$s)', 'wp-career-board' ),
									esc_html( (string) $wcb_code ),
									esc_html( (string) $wcb_meta['name'] ),
									esc_html( (string) $wcb_meta['symbol'] )
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
					<input type="number" class="wcb-field" placeholder="<?php esc_attr_e( 'Min', 'wp-career-board' ); ?>" min="0" max="<?php echo esc_attr( (string) \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ); ?>" data-wcb-field="salaryMin" data-wp-bind--value="state.salaryMin" data-wp-on--input="actions.updateField" aria-label="<?php esc_attr_e( 'Minimum salary', 'wp-career-board' ); ?>" />
					<input type="number" class="wcb-field" placeholder="<?php esc_attr_e( 'Max', 'wp-career-board' ); ?>" min="0" max="<?php echo esc_attr( (string) \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ); ?>" data-wcb-field="salaryMax" data-wp-bind--value="state.salaryMax" data-wp-on--input="actions.updateField" aria-label="<?php esc_attr_e( 'Maximum salary', 'wp-career-board' ); ?>" />
					<select class="wcb-field" data-wcb-field="salaryType" data-wp-bind--value="state.salaryType" data-wp-on--change="actions.updateField" aria-label="<?php esc_attr_e( 'Period', 'wp-career-board' ); ?>">
						<option value="yearly"><?php esc_html_e( 'Year', 'wp-career-board' ); ?></option>
						<option value="monthly"><?php esc_html_e( 'Month', 'wp-career-board' ); ?></option>
						<option value="hourly"><?php esc_html_e( 'Hour', 'wp-career-board' ); ?></option>
					</select>
				</div>
				<span class="wcb-form-hint"><?php esc_html_e( 'Leave blank to hide salary from candidates.', 'wp-career-board' ); ?></span>
			</div>

			<div class="wcb-form-field">
				<label class="wcb-checkbox-label">
					<input type="checkbox" data-wp-bind--checked="state.remote" data-wp-on--change="actions.toggleRemote" />
					<span><?php esc_html_e( 'Remote-friendly position', 'wp-career-board' ); ?></span>
				</label>
			</div>
			<div class="wcb-form-field wcb-form-field--deadline">
				<label class="wcb-form-label" for="wcb-simple-deadline"><?php esc_html_e( 'Application Deadline', 'wp-career-board' ); ?></label>
				<input id="wcb-simple-deadline" type="date" aria-describedby="wcb-simple-deadline-help" class="wcb-field" data-wp-bind--value="state.deadline" data-wp-bind--min="state.deadlineMin" data-wp-bind--max="state.deadlineMax" data-wp-on--change="actions.setDeadline" />
				<span id="wcb-simple-deadline-help" class="wcb-form-hint" data-wp-class--wcb-hidden="!state.deadlineMax" data-wp-text="state.deadlineHelp"></span>
				<span class="wcb-sr-only" role="status" data-wp-text="state.deadlineNotice"></span>
				<?php // Beside the date it describes (Basecamp 10439851754). ?>
				<span class="wcb-form-hint" data-wp-class--wcb-hidden="!state.hasListingWindow" data-wp-text="state.listingWindowMessage"></span>
			</div>
		</section>

		<!-- ── Section 4: How candidates apply ─────────────────────── -->
		<section class="wcb-form-simple__section">
			<p class="wcb-form-simple__eyebrow"><?php esc_html_e( 'How candidates apply', 'wp-career-board' ); ?></p>

			<div class="wcb-form-grid">
				<div class="wcb-form-field">
					<label class="wcb-form-label" for="wcb-simple-apply-url"><?php esc_html_e( 'Apply URL', 'wp-career-board' ); ?></label>
					<input id="wcb-simple-apply-url" type="text" inputmode="url" class="wcb-field" placeholder="<?php esc_attr_e( 'https://yourcompany.com/careers/apply', 'wp-career-board' ); ?>" data-wcb-field="applyUrl" data-wp-bind--value="state.applyUrl" data-wp-on--input="actions.updateField" />
					<p class="wcb-field-error wcb-field-error--url" id="wcb-simple-apply-url-error"><?php echo esc_html( \WCB\Core\Text::web_url_error( true ) ); ?></p>
				</div>
				<div class="wcb-form-field">
					<label class="wcb-form-label" for="wcb-simple-apply-email"><?php esc_html_e( 'Apply Email', 'wp-career-board' ); ?></label>
					<input id="wcb-simple-apply-email" type="email" class="wcb-field" placeholder="<?php esc_attr_e( 'jobs@yourcompany.com', 'wp-career-board' ); ?>" data-wcb-field="applyEmail" data-wp-bind--value="state.applyEmail" data-wp-on--input="actions.updateField" />
					<p class="wcb-field-error wcb-field-error--url" id="wcb-simple-apply-email-error"><?php esc_html_e( 'Apply email is not a valid email address.', 'wp-career-board' ); ?></p>
				</div>
			</div>

			<?php
			/**
			 * Action: render extra fields inside the single-page form, after the
			 * default field set and before the submit button.
			 *
			 * Mirrors wcb_job_form_step*_fields on the wizard so integrators
			 * that target the wizard via those actions can opt into the
			 * simple form too.
			 *
			 * @since 1.1.0
			 *
			 * @param array $attributes Block attributes.
			 */
			do_action( 'wcb_job_form_simple_extra_fields', $attributes );
			?>
		</section>

		<?php
		// Custom-field groups injected via wcb_job_form_fields (Pro Field
		// Builder and add-ons), for every board in the picker; each shows only
		// on its boards, and the section only on a board that has any.
		ob_start();
		$wcb_simple_group_boards = \WCB\Core\FormCustomFields::render_job_groups_by_board( array_merge( array( $wcb_resolved_board_id ), wp_list_pluck( $wcb_board_options, 'id' ) ), 'updateCustomField', 'wcb-simple-custom' );
		$wcb_simple_groups_html  = (string) ob_get_clean();
		if ( $wcb_simple_group_boards ) :
			?>
			<section class="wcb-form-simple__section" data-wp-context="<?php echo esc_attr( (string) wp_json_encode( array( 'groupBoards' => $wcb_simple_group_boards ) ) ); ?>" data-wp-bind--hidden="!state.isGroupOnBoard">
				<p class="wcb-form-simple__eyebrow"><?php esc_html_e( 'Additional details', 'wp-career-board' ); ?></p>
				<?php echo $wcb_simple_groups_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by FormCustomFields::render_groups(). ?>
			</section>
			<?php
		endif;
		?>

<?php if ( in_array( true, $wcb_board_feature_included, true ) ) : ?>
		<p class="wcb-form-feature wcb-form-feature--included" data-wp-bind--hidden="!state.featureIncluded">
			<?php
			printf(
				/* translators: %d: number of days */
				esc_html( _n( 'Featured is included with this board: it lists first for %d day.', 'Featured is included with this board: it lists first for %d days.', $wcb_featured_days, 'wp-career-board' ) ),
				(int) $wcb_featured_days
			);
			?>
		</p>
		<?php endif; ?>
<?php if ( $wcb_featured_cost > 0 ) : ?>
		<label class="wcb-form-feature" data-wp-bind--hidden="state.featureIncluded">
			<input type="checkbox" data-wp-on--change="actions.toggleFeatured" />
			<span>
			<?php
			printf(
				/* translators: 1: number of days, 2: number of credits */
				esc_html( _n( 'Feature this job: it lists first for %1$d days (%2$s credit).', 'Feature this job: it lists first for %1$d days (%2$s credits).', $wcb_featured_cost, 'wp-career-board' ) ),
				(int) $wcb_featured_days,
				esc_html( number_format_i18n( $wcb_featured_cost ) )
			);
			?>
			</span>
		</label>
		<?php endif; ?>

		<!-- Submit -->
		<div class="wcb-form-simple__nav">
			<button
				type="button"
				class="wcb-btn wcb-btn--primary"
				data-wp-on--click="actions.submitJob"
				data-wp-bind--disabled="state.submitting"
			>
				<span data-wp-class--wcb-hidden="state.submitting"><?php esc_html_e( 'Post Job', 'wp-career-board' ); ?></span>
				<span data-wp-class--wcb-hidden="!state.submitting"><?php esc_html_e( 'Posting…', 'wp-career-board' ); ?></span>
			</button>
		</div>
	</div>
</div>
