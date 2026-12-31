/**
 * WP Career Board — job-form block Interactivity API store.
 *
 * Actions:
 *   updateField  — generic field updater via data-wcb-field attribute.
 *   toggleRemote — flip the remote boolean.
 *   setDeadline  — employer-picked deadline, clamped to the board maximum REST keeps.
 *   nextStep     — advance step; validates title on step 1.
 *   prevStep     — go back one step.
 *   submitJob    — POST job data to /wcb/v1/jobs.
 *   resetForm    — Clear success state and return to step 1.
 *
 * State getters:
 *   isStep1 … isStep4          — drive wcb-form-step--show CSS class on each step panel.
 *   step1Active … step4Active  — drive wcb-step--active CSS class on the step indicator.
 *   step1AriaCurrent … step4AriaCurrent — drive aria-current on the step indicator.
 *   step1Done   … step3Done    — drive wcb-step--done CSS class on the step indicator.
 *   salaryDisplay              — formatted salary string for preview.
 *   hasCompany, isRemote, hasType, hasExp, hasLocation, hasCategory — preview card conditionals.
 *   hasSalary, hasDeadline, hasApplyUrl, hasApplyEmail              — preview meta conditionals.
 *   hasError, titleInvalid, descriptionInvalid      — error banner / per-field error conditionals.
 *
 * @package WP_Career_Board
 */
import { store, getContext } from '@wordpress/interactivity';
import { wcbFetch } from '@wcb/fetch';
import { customFieldValue, fitDeadline, groupOnBoard, isEmailAddress, isWebAddress, jobLocation, jobLocationLabel, restErrorMessage, salaryInverted, salaryOutOfRange } from '@wcb/fields';
import { flushEditors, formatSiteDate, formDraft } from '@wcb/ui';

/**
 * Translation reader.
 *
 * view.js ships as a script module (viewScriptModule) and script modules cannot
 * load JED translation files on this plugin's WP floor, so every user-facing
 * string is translated in render.php and seeded under state.i18n via
 * wp_interactivity_state(). The fallback is the identical English source.
 *
 * @param {string} key      Key seeded in render.php's `i18n` array.
 * @param {string} fallback English source string (must match the PHP __() text).
 * @return {string} Translated string, or the English fallback.
 */
const t = ( key, fallback ) => ( state.i18n && state.i18n[ key ] ) || fallback;

/**
 * Fill a numbered/anonymous gettext placeholder.
 *
 * Uses a replacer function so a `$` inside the injected value is never treated
 * as a `$&`/`$1` replacement pattern.
 *
 * @param {string} template Format string containing the placeholder.
 * @param {string} token    Placeholder to fill, e.g. '%1$s'.
 * @param {string} value    Replacement value.
 * @return {string} Filled string.
 */
const fill = ( template, token, value ) => template.replace( token, () => String( value ) );

/**
 * The site locale (seeded at state root as a BCP-47 tag by
 * \WCB\Core\SalaryFormat::locale()), validated once and memoised.
 *
 * Returns `undefined` — the runtime default — only when the tag is missing or
 * Intl rejects it, so an exotic WP locale can never throw inside a getter.
 *
 * @return {string|undefined} Locale tag for Intl, or undefined.
 */
let wcbLocale;
const locale = () => {
	if ( undefined === wcbLocale ) {
		wcbLocale = null;
		const tag = state.locale || '';
		if ( tag ) {
			try {
				new Intl.NumberFormat( tag );
				wcbLocale = tag;
			} catch ( _e ) {
				wcbLocale = null;
			}
		}
	}
	return wcbLocale || undefined;
};

/**
 * Localised number, formatted against the SITE locale, never the browser
 * locale — a de_DE site viewed from an en-US browser must render "1.000".
 *
 * @param {number} value   Number to format.
 * @param {Object} options Intl.NumberFormat options.
 * @return {string} Localised number.
 */
const num = ( value, options ) => new Intl.NumberFormat( locale(), options ).format( value );

/**
 * Attach a validation message to one field ('' clears it).
 *
 * @param {Object} state   Store state.
 * @param {string} field   title | description | salary | location, or '' to clear.
 * @param {string} message Message shown under that field.
 */
const setValidation = ( state, field, message ) => {
	state.validationField = field;
	state.validationError = message;
};

/**
 * Move focus to the offending field. Focusing scrolls it into view; the field's
 * scroll-margin-top keeps a theme's sticky header from covering it.
 *
 * @param {string} id Element id, or the id of a wrapper holding a focusable editor.
 */
const focusField = ( id ) => {
	const el = document.getElementById( id );
	const target = el?.matches( 'input, select, textarea' ) ? el : el?.querySelector( '[contenteditable], input, textarea' ) ?? el;
	target?.focus( { preventScroll: false } );
};

/**
 * Abbreviate a figure, mirroring \WCB\Core\SalaryFormat::abbreviate().
 *
 * @param {number} value Raw amount.
 * @return {string} Abbreviated, localised amount.
 */
const abbreviate = ( value ) => {
	// Exact at one decimal only (1.5M); 1,250,000 falls through to the thousands rule.
	if ( value >= 1000000 && value % 100000 === 0 ) {
		const n = Math.round( ( value / 1000000 ) * 10 ) / 10;
		const amount = Number.isInteger( n )
			? num( n )
			: num( n, { minimumFractionDigits: 1, maximumFractionDigits: 1 } );
		return fill( t( 'salaryMillion', '%sM' ), '%s', amount );
	}
	if ( value >= 1000 ) {
		// Match PHP: abbreviate only when exact at one decimal (4,500 -> 4.5k), else the full figure.
		if ( value % 100 !== 0 ) {
			return num( value );
		}
		return fill( t( 'salaryThousand', '%sk' ), '%s', num( value / 1000, { maximumFractionDigits: 1 } ) );
	}
	return num( value );
};

/**
 * Combine a currency symbol with an already-localised amount, mirroring
 * \WCB\Core\SalaryFormat::money(). The placeholders are numbered so translators
 * can move the symbol after the amount (fr_FR / de_DE / sv_SE).
 *
 * @param {string} symbol Currency symbol.
 * @param {string} amount Localised amount.
 * @return {string} Money string.
 */
const money = ( symbol, amount ) =>
	fill( fill( t( 'moneyFormat', '%1$s%2$s' ), '%1$s', symbol ), '%2$s', amount );

/**
 * Currency symbol for a code, mirroring \WCB\Core\SalaryFormat::symbol()'s
 * fallback (uppercased code plus a trailing space).
 *
 * @param {string} code ISO 4217 code.
 * @return {string} Display symbol.
 */
const symbolFor = ( code ) =>
	( state.currencySymbols && state.currencySymbols[ code ] ) || code + ' ';

/**
 * Put a value into the job description's rich editor.
 *
 * The editor only repaints from its source textarea on `wcb:editor:hydrate`
 * (assets/js/wcb-editor.js), so setting state.description alone leaves the
 * old text visible. Targets this form's own textarea by id: on the employer
 * dashboard the Company Profile editor comes first in the page, and a
 * page-wide lookup wiped the company description instead of the job's.
 *
 * @param {string} value HTML to show; '' clears the editor.
 */
const showDescription = ( value ) => {
	const source = document.getElementById( 'wcb-job-desc' );
	if ( source ) {
		source.value = value;
		source.dispatchEvent( new Event( 'wcb:editor:hydrate', { bubbles: true } ) );
	}
};

/**
 * Fields kept in the browser draft of a new job (never an edit).
 */
const DRAFT_FIELDS = [
	'step', 'title', 'description', 'salaryMin', 'salaryMax', 'salaryType', 'currencyCode',
	'deadline', 'applyUrl', 'applyEmail', 'locationSlug', 'locationCustom', 'typeSlug',
	'categorySlugs', 'expSlug', 'tags', 'remote', 'featured', 'customFields', 'boardId', 'companyId',
];

const draft = () => formDraft( state.draftKey );

const { state } = store(
	'wcb-job-form',
	{
		state: {
			// ── Step panel visibility ─────────────────────────────────────────
			get isStep1() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 1;
			},
			get isStep2() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 2;
			},
			get isStep3() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 3;
			},
			get isStep4() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 4;
			},

			// ── Step indicator: active state ──────────────────────────────────
			get step1Active() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 1;
			},
			get step2Active() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 2;
			},
			get step3Active() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 3;
			},
			get step4Active() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 4;
			},

			// ── Step indicator: aria-current (a11y) ───────────────
			// Drives data-wp-bind--aria-current on each step. Returns the
			// token 'step' for the active step and false otherwise, so WP
			// Interactivity sets aria-current="step" on the current step and
			// removes it from the rest, keeping the announced position in
			// sync as the user moves between steps.
			get step1AriaCurrent() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 1 ? 'step' : false;
			},
			get step2AriaCurrent() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 2 ? 'step' : false;
			},
			get step3AriaCurrent() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 3 ? 'step' : false;
			},
			get step4AriaCurrent() {
				const { state } = store( 'wcb-job-form' );
				return state.step === 4 ? 'step' : false;
			},

			// ── Step indicator: done (completed) state ────────────────────────
			get step1Done() {
				const { state } = store( 'wcb-job-form' );
				return state.step > 1;
			},
			get step2Done() {
				const { state } = store( 'wcb-job-form' );
				return state.step > 2;
			},
			get step3Done() {
				const { state } = store( 'wcb-job-form' );
				return state.step > 3;
			},

			// ── Preview computed ──────────────────────────────────────────────
			// Mirrors \WCB\Core\SalaryFormat::format() so the preview card reads
			// exactly like the published job card. Formatted client-side (and
			// only here) because the figures change on every keystroke with no
			// server round-trip; everywhere the value is server-known we use the
			// preformatted `salary_label` from REST instead.
			get salaryDisplay() {
				const { state } = store( 'wcb-job-form' );
				const min       = state.salaryMin ? Number( state.salaryMin ) : 0;
				const max       = state.salaryMax ? Number( state.salaryMax ) : 0;
				if ( ! min && ! max ) {
					return '';
				}
				const symbol = symbolFor( state.currencyCode || state.defaultCurrency );
				const suffix = state.salaryType === 'monthly'
					? t( 'salaryPerMonth', '/mo' )
					: state.salaryType === 'hourly'
						? t( 'salaryPerHour', '/hr' )
						: t( 'salaryPerYear', '/yr' );
				const fmt = ( v ) => money( symbol, abbreviate( v ) );
				if ( min && max && min === max ) {
					return fmt( min ) + suffix;
				}
				if ( min && max ) {
					const range = fill(
						fill( t( 'salaryRange', '%1$s–%2$s' ), '%1$s', fmt( min ) ),
						'%2$s',
						fmt( max )
					);
					return range + suffix;
				}
				if ( min ) {
					return fill( t( 'salaryOpenMin', '%s+' ), '%s', fmt( min ) ) + suffix;
				}
				return fill( t( 'salaryUpTo', 'Up to %s' ), '%s', fmt( max ) ) + suffix;
			},

			// ── Preview card conditionals (all use data-wp-class) ─────────────
			get hasCompany() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.companyName;
			},
			get isRemote() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.remote;
			},
			get hasType() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.typeSlug;
			},
			get hasExp() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.expSlug;
			},
			get hasLocation() {
				const { state } = store( 'wcb-job-form' );
				// A remote job already shows the Remote badge; the built-in Remote place would repeat it.
				if ( state.remote && state.locationSlug === 'remote' ) {
					return false;
				}
				return state.locationSlug === '__custom__'
					? !! ( state.locationCustom || '' ).trim()
					: !! state.locationSlug;
			},
			get locationIsCustom() {
				const { state } = store( 'wcb-job-form' );
				return state.locationSlug === '__custom__';
			},
			get tagList() {
				const { state } = store( 'wcb-job-form' );
				return ( state.tags || '' ).split( ',' ).map( ( tag ) => tag.trim() ).filter( Boolean );
			},
			get hasTags() {
				const { state } = store( 'wcb-job-form' );
				return state.tagList.length > 0;
			},
			get hasCategory() {
				const { state } = store( 'wcb-job-form' );
				return state.categorySlugs.length > 0;
			},
			get hasSalary() {
				const { state } = store( 'wcb-job-form' );
				const min       = state.salaryMin ? Number( state.salaryMin ) : 0;
				const max       = state.salaryMax ? Number( state.salaryMax ) : 0;
				return ! ! ( min || max );
			},
			get hasDeadline() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.deadline;
			},
			get hasApplyUrl() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.applyUrl;
			},
			get hasApplyEmail() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.applyEmail;
			},
			get hasError() {
				const { state } = store( 'wcb-job-form' );
				return ! ! state.error;
			},
			// A validation message belongs to one field: shown under it, flagged on it.
			get titleInvalid() {
				const { state } = store( 'wcb-job-form' );
				return 'title' === state.validationField && ! ! state.validationError;
			},
			get descriptionInvalid() {
				const { state } = store( 'wcb-job-form' );
				return 'description' === state.validationField && ! ! state.validationError;
			},
			// Step 4 shows the description as text: parsed, never run or injected,
			// with paragraph and list breaks kept (Basecamp 10430670040).
			get descriptionPreview() {
				const { state } = store( 'wcb-job-form' );
				const doc = new DOMParser().parseFromString( state.description || '', 'text/html' );
				doc.querySelectorAll( 'br' ).forEach( ( el ) => el.replaceWith( '\n' ) );
				doc.querySelectorAll( 'li' ).forEach( ( el ) => el.prepend( '• ' ) );
				doc.querySelectorAll( 'p, li, h1, h2, h3, h4, h5, h6, blockquote, div' ).forEach( ( el ) => el.append( '\n' ) );
				return doc.body.textContent.replace( /\n{3,}/g, '\n\n' ).trim();
			},
			get salaryInvalid() {
				const { state } = store( 'wcb-job-form' );
				return 'salary' === state.validationField && ! ! state.validationError;
			},

			// More than one company to post for: show the Company picker.
			// The dashboard adds a new company to the list without a reload, so the reminder goes away.
			get hasCompany() {
				const { state } = store( 'wcb-job-form' );
				return ( state.companyList || [] ).length > 0;
			},
			get hasCompanyChoice() {
				const { state } = store( 'wcb-job-form' );
				return ( state.companyList || [] ).length > 1;
			},

			// ── Edit mode ─────────────────────────────────────────────────────────
			get isEditing() {
				const { state } = store( 'wcb-job-form' );
				return state.editJobId > 0;
			},
			get submitLabel() {
				const { state } = store( 'wcb-job-form' );
				return state.editJobId > 0
					? t( 'submitLabelUpdate', 'Update Job' )
					: t( 'submitLabelPost', 'Post Job' );
			},
			get jobPending() {
				const { state } = store( 'wcb-job-form' );
				return state.jobStatus === 'pending';
			},
			// An edited job that is a draft, closed or expired: saved, but not on the board.
			get jobOffline() {
				const { state } = store( 'wcb-job-form' );
				return !! state.jobStatus && state.jobStatus !== 'publish' && ! state.jobPending;
			},
			get jobOfflineMessage() {
				const { state } = store( 'wcb-job-form' );
				return state.jobRejected
					? t( 'jobRejectedSaved', 'Changes saved. This job was rejected, so it is not on the board. Resubmit it to send it back for review.' )
					: t( 'jobOfflineSaved', 'Changes saved. This job is not on the board.' );
			},
			get hasJobPage() {
				const { state } = store( 'wcb-job-form' );
				return ! state.jobPending && ! state.jobOffline;
			},

			// A custom-field group shows only on the boards that use it.
			get isGroupOnBoard() {
				const { state } = store( 'wcb-job-form' );
				return groupOnBoard( getContext().groupBoards, state.boardId );
			},

			// ── Credit getters ────────────────────────────────────────────────
			// Posting is priced; editing a job is free unless it moves board
			// (the server prices that move and answers wcb_insufficient_credits).
			get creditApplies() {
				const { state } = store( 'wcb-job-form' );
				return ! state.editJobId || Number( state.boardId ) !== Number( state.editBoardId );
			},
			get hasCreditCost() {
				const { state } = store( 'wcb-job-form' );
				return state.creditCost > 0;
			},
			// A paid board's price includes one featured period (Pro).
			get featureIncluded() {
				const { state } = store( 'wcb-job-form' );
				return !! ( state.featureBoards || {} )[ String( state.boardId || 0 ) ];
			},
			// Only a board that charges gets the banner; a free board shows nothing.
			get hasCreditBanner() {
				const { state } = store( 'wcb-job-form' );
				return ! state.submitted && state.creditApplies && state.creditCost > 0;
			},
			get insufficientCredits() {
				const { state } = store( 'wcb-job-form' );
				return state.creditApplies && state.creditCost > 0 && state.creditBalance < state.creditCost;
			},
			// The banner sentence is chosen server-side, per board, in render.php:
			// free / insufficient / deduction, each already run through _n() with
			// the REAL credit count and through number_format_i18n(). Both inputs
			// (per-board cost, employer balance) are known at render time and
			// cannot change without a page load, so nothing is re-pluralised here
			// — a `count === 1` pick in JS is only correct in two-form locales.
			get creditMessage() {
				const { state } = store( 'wcb-job-form' );
				const messages  = state.creditMessages || {};
				return messages[ String( state.boardId || 0 ) ] || '';
			},

			// Pre-publish: tell the employer when their listing will expire so
			// the deadline isn't a surprise.
			get listingWindowMessage() {
				const { state } = store( 'wcb-job-form' );
				if ( ! state.deadline ) {
					return '';
				}
				return fill(
					t(
						'listingWindow',
						'Your listing stays live until %1$s. You can renew it from your dashboard.'
					),
					'%1$s',
					formatSiteDate( state.deadline, state.locale )
				);
			},

			get deadlineHelp() {
				const { state } = store( 'wcb-job-form' );
				if ( ! state.deadlineMax ) {
					return '';
				}
				return fill(
					t( 'deadlineHelp', 'Pick a date from tomorrow up to %s, the longest this board allows.' ),
					'%s',
					formatSiteDate( state.deadlineMax, state.locale )
				);
			},

			// Announced when a picked date was moved into range.
			get deadlineNotice() {
				const { state } = store( 'wcb-job-form' );
				return state.deadlineClamped ? state.deadlineHelp : '';
			},

			get hasListingWindow() {
				const { state } = store( 'wcb-job-form' );
				// A job waiting for review is not live yet, so promise no date.
				return ! ! state.deadline && ! state.jobPending && ! state.jobOffline;
			},

			// One format string, not "Apply by" + a value node — the date must be
			// able to precede the label in locales that need it.
			get applyByLabel() {
				const { state } = store( 'wcb-job-form' );
				if ( ! state.deadline ) {
					return '';
				}
				return fill( t( 'applyBy', 'Apply by %s' ), '%s', formatSiteDate( state.deadline, state.locale ) );
			},

			// ── AI generation ─────────────────────────────────────────────
			get aiGenerating() {
				const { state } = store( 'wcb-job-form' );
				return !! state._aiGenerating;
			},

			// ── Preview badge display names (slug → term name via PHP-injected map) ──
			get typeDisplay() {
				const { state } = store( 'wcb-job-form' );
				return state.typeSlug ? ( state.typeNames[ state.typeSlug ] || state.typeSlug ) : '';
			},
			get expDisplay() {
				const { state } = store( 'wcb-job-form' );
				return state.expSlug ? ( state.expNames[ state.expSlug ] || state.expSlug ) : '';
			},
			get locationDisplay() {
				const { state } = store( 'wcb-job-form' );
				if ( state.locationSlug === '__custom__' ) {
					return ( state.locationCustom || '' ).trim();
				}
				return state.locationSlug ? ( state.locationNames[ state.locationSlug ] || state.locationSlug ) : '';
			},
			get categoryDisplay() {
				const { state } = store( 'wcb-job-form' );
				return state.categorySlugs.map( ( slug ) => state.categoryNames[ slug ] || slug ).join( t( 'listSeparator', ', ' ) );
			},
		},

		actions: {
			setDeadline( event ) {
				const { state } = store( 'wcb-job-form' );
				// Write back too: an unchanged state value would not re-render the field.
				event.target.value = fitDeadline( state, event.target.value );
			},

			updateField( event ) {
				const { state } = store( 'wcb-job-form' );
				const field     = event.target.dataset.wcbField;
				if ( field ) {
					state[ field ] = event.target.value;
					if ( field === 'companyId' ) {
						state.companyName = ( state.companyNames || {} )[ event.target.value ] || '';
					}
					if ( field === state.validationField && state.validationError ) {
						setValidation( state, '', '' );
					}
					// When the employer switches boards, re-derive the
					// credit cost AND currency from the seeded per-board
					// maps so the banner ("Posting deducts X credits") and
					// the salary currency dropdown update without a REST
					// round-trip. Maps are keyed by stringified ID.
					if ( field === 'boardId' ) {
						const costMap = state.boardCreditCosts || {};
						const curMap  = state.boardCurrencies || {};
						const key     = String( state.boardId || 0 );
						const cost    = costMap[ key ];
						const cur     = curMap[ key ];
						state.creditCost = Number.isFinite( cost ) ? cost : 0;
						if ( cur ) {
							state.currencyCode = cur;
						}
						fitDeadline( state );
					}
				}
			},

			updateCustomField( event ) {
				const { state } = store( 'wcb-job-form' );
				const key       = event.target.getAttribute( 'data-wcb-field' );
				if ( ! key ) {
					return;
				}
				const target = event.target;
				const value = customFieldValue( target );
				state.customFields = { ...state.customFields, [ key ]: value };
			},

			toggleFeatured( event ) {
				state.featured = !! event.target.checked;
			},

			toggleRemote() {
				const { state } = store( 'wcb-job-form' );
				state.remote    = ! state.remote;
			},

			* generateDescription() {
				const { state } = store( 'wcb-job-form' );
				if ( state._aiGenerating || ! state.title ) {
					if ( ! state.title ) {
						setValidation( state, 'title', t( 'errorAiNoTitle', 'Enter a job title first so AI can generate a description.' ) );
						focusField( 'wcb-job-title' );
					}
					return;
				}
				state._aiGenerating = true;
				try {
					const response = yield wcbFetch( state.apiBase + '/jobs/ai-description', {
						method: 'POST',
						// LLM generation legitimately takes 10-30s; the 15s wcbFetch
						// default (meant for quick REST calls) aborts mid-generation.
						timeout: 60000,
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': state.nonce,
						},
						body: JSON.stringify( {
							title: state.title,
							company_type: state.companyName || '',
							location: jobLocationLabel( state.locationSlug, state.locationCustom ),
						} ),
					} );
					const data = yield response.json();
					if ( data.description ) {
						state.description = data.description;
						showDescription( data.description );
					} else if ( data.message ) {
						state.error = data.message;
					}
				} catch {
					state.error = t( 'errorAiFailed', 'Failed to generate description. Please try again.' );
				} finally {
					state._aiGenerating = false;
				}
			},

			* nextStep() {
				const { state } = store( 'wcb-job-form' );

				// Guards a real gap now: flushEditors() below yields, so a
				// second click in the same tick used to re-enter before this ran
				// (Basecamp 10348706675).
				if ( state.stepping ) {
					return;
				}
				state.stepping = true;

				try {
					if ( state.step === 1 ) {
						yield flushEditors();
						if ( ! state.title.trim() ) {
							setValidation( state, 'title', t( 'errorTitleRequired', 'Job title is required before you can continue.' ) );
							focusField( 'wcb-job-title' );
							return;
						}
						if ( ! state.description.trim() ) {
							setValidation( state, 'description', t( 'errorDescriptionRequired', 'Job description is required before you can continue.' ) );
							focusField( 'wcb-editor-job-desc' );
							return;
						}
					}
					if ( state.step === 2 && salaryOutOfRange( state.salaryMin, state.salaryMax ) ) {
						setValidation( state, 'salary', t( 'errorSalaryAmount', 'Enter a salary from 0 to 1,000,000,000.' ) );
						focusField( 'wcb-salary-min' );
						return;
					}
					if ( state.step === 2 && salaryInverted( state.salaryMin, state.salaryMax ) ) {
						setValidation( state, 'salary', t( 'errorSalaryRange', 'The minimum salary is more than the maximum.' ) );
						focusField( 'wcb-salary-max' );
						return;
					}
					if ( state.step === 2 && ! isWebAddress( state.applyUrl ) ) {
						const field = document.getElementById( 'wcb-apply-url' );
						field?.setAttribute( 'aria-invalid', 'true' );
						field?.setAttribute( 'aria-describedby', 'wcb-apply-url-error' );
						field?.focus();
						return;
					}
					if ( state.step === 2 && ! isEmailAddress( state.applyEmail ) ) {
						const field = document.getElementById( 'wcb-apply-email' );
						field?.setAttribute( 'aria-invalid', 'true' );
						field?.setAttribute( 'aria-describedby', 'wcb-apply-email-error' );
						field?.focus();
						return;
					}

					setValidation( state, '', '' );
					if ( state.step < 4 ) {
						state.step++;
					}
				} finally {
					// Every step but 1 has no yield above, so this generator would
					// otherwise run start-to-finish inside one synchronous click
					// dispatch and clear the guard before a second, same-tick
					// click is even processed (Basecamp 10348706675 follow-up:
					// two clicks at step 2 skipped straight to Preview). Defer
					// the release past the current script/microtask queue so it
					// still catches that case.
					requestAnimationFrame( () => {
						state.stepping = false;
					} );
				}
			},

			prevStep() {
				const { state } = store( 'wcb-job-form' );

				// Same guard + deferred release as nextStep(): no yield here, so
				// this runs start-to-finish inside one synchronous click dispatch
				// and would otherwise clear before a second same-tick click is
				// processed (Basecamp 10350213909).
				if ( state.stepping ) {
					return;
				}
				state.stepping = true;

				try {
					setValidation( state, '', '' );
					if ( state.step > 1 ) {
						state.step--;
					}
				} finally {
					requestAnimationFrame( () => {
						state.stepping = false;
					} );
				}
			},

			* submitJob() {
				const { state } = store( 'wcb-job-form' );

				// Set before the first yield: flushEditors() below yields, so a
				// second click in the same tick used to re-enter before this ran
				// (Basecamp 10348706675).
				if ( state.submitting ) {
					return;
				}
				state.submitting = true;

				try {

				yield flushEditors();

				// Honeypot check — bots filling all fields get a fake success response.
				const hpEl = document.getElementById( 'wcb-hp' );
				if ( hpEl && hpEl.value ) {
					state.submitted = true;
					return;
				}

				// Credit gate — block submission if balance is insufficient. The
				// sentence (with its plural-correct credit noun and localised
				// numbers) is resolved per board in render.php; JS only selects.
				if ( state.insufficientCredits && ! state.editJobId ) {
					const errors = state.creditErrors || {};
					state.error  = errors[ String( state.boardId || 0 ) ]
						|| t( 'errorInsufficientCredits', 'Insufficient credits to post on this board.' );
					return;
				}

				state.error = '';

				try {
					// Parse comma-separated tags into a slug array.
					const tagSlugs = state.tags
					? state.tags.split( ',' ).map( ( t ) => t.trim() ).filter( Boolean )
					: [];

					const body = {
						// Edits leave Featured alone: a moderator's save must not clear it.
						...( state.editJobId > 0 ? {} : { featured: state.featured } ),
						title:           state.title,
						description:     state.description,
						salary_min:      state.salaryMin,
						salary_max:      state.salaryMax,
						salary_currency: state.currencyCode || state.defaultCurrency,
						salary_type:     state.salaryType || 'yearly',
						remote:          state.remote,
						deadline:        state.deadline,
						apply_url:       state.applyUrl,
						apply_email:     state.applyEmail,
						categories:      state.categorySlugs,
						job_types:       state.typeSlug ? [ state.typeSlug ] : [],
						...jobLocation( state.locationSlug, state.locationCustom ),
						experience:      state.expSlug ? [ state.expSlug ] : [],
						tags:              tagSlugs,
						board_id:          state.boardId ? Number( state.boardId ) : 0,
						company_id:        Number( state.companyId ) || 0,
						custom_fields:     state.customFields || {},
						hp:                hpEl ? hpEl.value : '',
					};

					const isEdit   = state.editJobId > 0;
				const response = yield wcbFetch(
						isEdit
							? state.apiBase + '/jobs/' + String( state.editJobId )
							: state.apiBase + '/jobs',
						{
							method:  isEdit ? 'PATCH' : 'POST',
							headers: {
								'X-WP-Nonce':   state.nonce,
								'Content-Type': 'application/json',
							},
							body: JSON.stringify( body ),
						}
					);

					if ( ! response.ok ) {
						const err = yield response.json().catch( () => null );
						if ( err && err.code === 'rest_cookie_invalid_nonce' ) {
							state.error = t( 'errorSessionExpired', 'You have been signed out. Sign in again in a new tab, then submit again here. Your job details are still on this page.' );
						} else {
							state.error = restErrorMessage( err, t( 'errorSubmitFailed', 'Job could not be posted. Please try again.' ) );
						}
						// Not enough credits: offer the Credits tab right there.
						state.buyUrl = ( err && err.code === 'wcb_insufficient_credits' && err.data && err.data.purchase_url ) || '';
						return;
					}

					const data      = yield response.json();
					state.jobUrl    = data.permalink || '';
					// Show the day the server saved, not the one typed.
					state.deadline  = data.deadline_day || state.deadline;
					state.featureError = data.feature_error || '';
					state.jobStatus = data.status    || 'publish';
					state.jobRejected = !! data.rejected;
					state.submitted = true;
					// The job is saved: drop the draft and its notice together.
					state.draftRestored = false;
					draft().clear();

					// Refresh the embedded employer dashboard (if present) right away:
					// badges, Overview and My Jobs. try/catch: the form also runs
					// standalone (shortcode) where that store is absent.
					try {
						const dash = store( 'wcb-employer-dashboard' );
						if ( dash?.actions?.afterJobPosted ) {
							dash.actions.afterJobPosted( data.balance );
						}
					} catch {}

					// Auto-reset the success state after 8 seconds so a returning
					// user sees a fresh form instead of a stuck success banner —
					// matches the spec on Basecamp card 9817915492. A job that is
					// not live keeps its message, which says so.
					setTimeout( () => {
						const live = store( 'wcb-job-form' );
						if ( live && live.state && live.state.submitted && ! live.state.jobPending && ! live.state.jobOffline ) {
							if ( typeof live.actions?.resetForm === 'function' ) {
								live.actions.resetForm();
							} else {
								live.state.submitted = false;
							}
						}
					}, 8000 );
				} catch {
					state.error = t( 'errorConnection', 'Connection error. Please check your network and try again.' );
				}
				} finally {
					state.submitting = false;
				}
			},

			// Send a rejected job back for review, from the message its save gave.
			*resubmitJob() {
				const { state } = store( 'wcb-job-form' );
				if ( state.submitting ) {
					return;
				}
				state.submitting = true;
				state.error      = '';
				state.buyUrl     = '';
				try {
					const response = yield wcbFetch(
						state.apiBase + '/jobs/' + String( state.editJobId ),
						{
							method:  'PATCH',
							headers: {
								'X-WP-Nonce':   state.nonce,
								'Content-Type': 'application/json',
							},
							body: JSON.stringify( { status: 'publish' } ),
						}
					);
					const data = yield response.json().catch( () => null );
					if ( ! response.ok ) {
						state.error  = restErrorMessage( data, t( 'errorConnection', 'Connection error. Please check your network and try again.' ) );
						state.buyUrl = ( data && data.code === 'wcb_insufficient_credits' && data.data && data.data.purchase_url ) || '';
						return;
					}
					state.jobStatus   = data?.status || 'pending';
					state.jobRejected = !! data?.rejected;
					try {
						store( 'wcb-employer-dashboard' )?.actions?.afterJobPosted?.( data?.balance );
					} catch {}
				} catch {
					state.error = t( 'errorConnection', 'Connection error. Please check your network and try again.' );
				} finally {
					state.submitting = false;
				}
			},

			resetForm() {
				// Clear success-state flags AND all volatile form values so the
				// user is not editing a copy of their last submission.
				const { state } = store( 'wcb-job-form' );
				state.submitted        = false;
				state.step             = 1;
				state.error            = '';
				setValidation( state, '', '' );
				state.jobUrl           = '';
				state.jobStatus        = '';
				state.jobRejected      = false;
				state.buyUrl           = '';
				state.editJobId        = 0;
				state.title            = '';
				state.description      = '';
				state.salaryMin        = '';
				state.salaryMax        = '';
				state.deadline         = '';
				state.applyUrl         = '';
				state.applyEmail       = '';
				state.locationSlug     = '';
				state.locationCustom   = '';
				state.typeSlug         = '';
				state.categorySlugs    = [];
				state.expSlug          = '';
				state.tags             = '';
				state.remote           = false;
				state.customFields     = {};

				showDescription( '' );
				state.draftRestored    = false;
				draft().clear();
			},
		},

		callbacks: {
			// data-wp-init: bring back a job that a refresh or an ended login
			// interrupted. Never over an edit or a form the server pre-filled.
			restoreDraft() {
				const { state } = store( 'wcb-job-form' );
				const saved     = draft().load();
				if ( ! saved || state.editJobId > 0 || state.title ) {
					return;
				}
				DRAFT_FIELDS.forEach( ( field ) => {
					if ( field in saved ) {
						state[ field ] = saved[ field ];
					}
				} );
				state.companyName   = ( state.companyNames || {} )[ state.companyId ] || '';
				fitDeadline( state );
				state.draftRestored = true;
				showDescription( state.description || '' );
			},

			// data-wp-watch: re-runs whenever a draft field changes.
			saveDraft() {
				const { state } = store( 'wcb-job-form' );
				const values    = {};
				DRAFT_FIELDS.forEach( ( field ) => {
					values[ field ] = state[ field ];
				} );
				if ( state.editJobId > 0 || state.submitted ) {
					return;
				}
				if ( values.title || values.description ) {
					draft().save( values );
				}
			},
		},
	}
);
