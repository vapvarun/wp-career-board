/**
 * Job Form Simple block — Interactivity API store.
 *
 * Single-page sibling of blocks/job-form. Same /wcb/v1/jobs endpoint,
 * same body shape, same honeypot hook. Drops step navigation,
 * preview, and edit mode by design — keep this store small and focused.
 *
 * @package WP_Career_Board
 * @since   1.1.0
 */

import { store, getContext } from '@wordpress/interactivity';
import { flushEditors, formatSiteDate, formDraft } from '@wcb/ui';
import { wcbFetch } from '@wcb/fetch';
import { customFieldValue, fitDeadline, groupOnBoard, isEmailAddress, isWebAddress, jobLocation, jobLocationLabel, restErrorMessage, salaryInverted, salaryOutOfRange } from '@wcb/fields';

/**
 * Translated-string reader.
 *
 * view.js ships as a script MODULE (block.json: viewScriptModule), and script
 * modules cannot load JED translation files. Every user-facing string is
 * therefore seeded by render.php under state.i18n and read through t(). The
 * fallback is the English source text, byte-identical to the __() call in
 * render.php, so a missing key degrades to English instead of blank.
 *
 * @param {string} key      Key seeded in render.php's `i18n` array.
 * @param {string} fallback English source text.
 * @return {string} Translated string, or the English fallback.
 */
const t = ( key, fallback ) => ( state.i18n && state.i18n[ key ] ) || fallback;

/**
 * Format an integer against the SITE locale (state.locale, a BCP-47 tag seeded
 * by render.php) — never the browser locale.
 *
 * Number(n).toLocaleString() with no locale argument groups digits per the
 * VISITOR's browser, so a de_DE site viewed from an en-US browser renders
 * "1,000" where it must render "1.000".
 *
 * @param {number|string} value Number to format.
 * @return {string} Locale-formatted number.
 */
const nf = ( value ) => {
	const num = Number( value );
	const safe = Number.isFinite( num ) ? num : 0;
	try {
		return new Intl.NumberFormat( state.locale || undefined ).format( safe );
	} catch ( _e ) {
		// state.locale is SalaryFormat::locale() = str_replace( '_', '-', get_user_locale() ),
		// not a true BCP-47 normalizer, so a WP locale with a variant/suffix (e.g.
		// "de_DE_formal" -> "de-DE-formal") can throw. Retry with the primary language
		// subtag, then a deterministic 'en' — never construct with no locale, which
		// would group digits per the VISITOR's browser instead of the SITE.
		try {
			const primary = String( state.locale || '' ).split( '-' )[ 0 ];
			return new Intl.NumberFormat( primary || 'en' ).format( safe );
		} catch ( _e2 ) {
			return new Intl.NumberFormat( 'en' ).format( safe );
		}
	}
};

/**
 * Fields kept in the browser draft, so a refresh or an ended login keeps the job.
 */
const DRAFT_FIELDS = [
	'title', 'description', 'salaryMin', 'salaryMax', 'salaryType', 'currencyCode', 'deadline',
	'applyUrl', 'applyEmail', 'locationSlug', 'locationCustom', 'typeSlug', 'categorySlugs',
	'expSlug', 'tags', 'remote', 'featured', 'customFields', 'boardId', 'companyId',
];

const draft = () => formDraft( state.draftKey );

/**
 * Show a description in the editor (it reads the source textarea on hydrate).
 *
 * @param {string} value Description HTML.
 */
const showDescription = ( value ) => {
	const source = document.getElementById( 'wcb-simple-desc' );
	if ( source ) {
		source.value = value;
		source.dispatchEvent( new Event( 'wcb:editor:hydrate', { bubbles: true } ) );
	}
};

/**
 * Empty the form for the next job, and drop its browser draft.
 */
const clearForm = () => {
	state.submitted     = false;
	state.jobUrl        = '';
	state.jobStatus     = '';
	state.error         = '';
	state.title         = '';
	state.description   = '';
	state.salaryMin     = '';
	state.salaryMax     = '';
	state.deadline      = state.deadlineMax || state.deadline;
	state.deadlineClamped = false;
	state.applyUrl      = '';
	state.applyEmail    = '';
	state.locationSlug  = '';
	state.locationCustom = '';
	state.typeSlug      = '';
	state.categorySlugs = [];
	state.expSlug       = '';
	state.tags          = '';
	state.remote        = false;
	state.customFields  = {};
	state.draftRestored = false;
	draft().clear();
};

const { state, actions } = store( 'wcb-job-form-simple', {
	state: {
		// A custom-field group shows only on the boards that use it.
		get isGroupOnBoard() {
			return groupOnBoard( getContext().groupBoards, state.boardId );
		},

		get hasInsufficientCredits() {
			return state.creditCost > 0 && state.creditBalance < state.creditCost;
		},

		get hasCreditCost() {
			return state.creditCost > 0;
		},

		// A paid board's price includes one featured period (Pro).
		get featureIncluded() {
			return !! ( state.featureBoards || {} )[ String( state.boardId || 0 ) ];
		},

		// Only a board that charges gets the banner; a free board shows nothing.
		get hasCreditBanner() {
			return state.creditCost > 0;
		},

		// Dynamic message — numbers come live from state.creditCost /
		// state.creditBalance (seeded server-side). Format strings are
		// pre-translated PHP-side and pushed via wp_interactivity_state
		// so the literal English strings live in the .pot file.
		get creditMessage() {
			const cost    = state.creditCost;
			const balance = state.creditBalance;
			if ( ! cost ) {
				return '';
			}
			// Plural form resolved in PHP by _n() against the real count — see
			// render.php's $wcb_credit_noun. JS never branches on `count === 1`.
			const noun = state.creditNoun || '';
			if ( balance < cost ) {
				return ( state.creditPurchaseUrl
					? t( 'creditInsufficient', 'This board requires %1$s. Your balance: %2$s. Please purchase more credits.' )
					: t( 'creditInsufficientNoBuy', 'This board requires %1$s. Your balance: %2$s. Contact the site owner to add credits.' ) )
					.replace( '%1$s', noun )
					.replace( '%2$s', nf( balance ) );
			}
			return t( 'creditDeduction', 'Posting deducts %1$s. Balance after: %2$s (currently %3$s).' )
				.replace( '%1$s', noun )
				.replace( '%2$s', nf( balance - cost ) )
				.replace( '%3$s', nf( balance ) );
		},

		// Same rule as the multi-step job form: a pending job has no public page yet.
		get jobPending() {
			return state.jobStatus === 'pending';
		},

		get showJobLink() {
			return !! state.jobUrl && ! state.jobPending;
		},

		get hasListingWindow() {
			// A job waiting for review is not live yet, so promise no date.
			return ! ! state.deadline && ! state.jobPending;
		},

		get listingWindowMessage() {
			if ( ! state.deadline ) {
				return '';
			}
			return t( 'listingWindow', 'Your listing stays live until %1$s. You can renew it from your dashboard.' )
				.replace( '%1$s', formatSiteDate( state.deadline, state.locale ) );
		},

		get deadlineHelp() {
			if ( ! state.deadlineMax ) {
				return '';
			}
			return t( 'deadlineHelp', 'Pick a date from tomorrow up to %s, the longest this board allows.' )
				.replace( '%s', formatSiteDate( state.deadlineMax, state.locale ) );
		},

		// Announced when a picked date was moved into range.
		get deadlineNotice() {
			return state.deadlineClamped ? state.deadlineHelp : '';
		},

		get locationIsCustom() {
			return state.locationSlug === '__custom__';
		},
	},

	actions: {
		setDeadline( event ) {
			// Write back too: an unchanged state value would not re-render the field.
			event.target.value = fitDeadline( state, event.target.value );
		},

		updateField( event ) {
			const key = event.target.getAttribute( 'data-wcb-field' );
			if ( key && key in state ) {
				state[ key ] = event.target.value;
				if ( key === 'companyId' ) {
					state.companyName = ( state.companyNames || {} )[ event.target.value ] || '';
				}
				// When the employer switches boards, re-derive the credit
				// cost AND currency from the seeded per-board maps so the
				// deduction banner and the salary currency dropdown update
				// without a REST round-trip.
				if ( key === 'boardId' ) {
					const costMap  = state.boardCreditCosts || {};
					const nounMap  = state.boardCreditNouns || {};
					const curMap   = state.boardCurrencies || {};
					const boardKey = String( state.boardId || 0 );
					const cost     = Number( costMap[ boardKey ] );
					state.creditCost = Number.isFinite( cost ) ? cost : 0;
					// Swap in the plural form PHP already resolved for this board.
					state.creditNoun = nounMap[ boardKey ] || state.creditNoun;
					if ( curMap[ boardKey ] ) {
						state.currencyCode = curMap[ boardKey ];
					}
					fitDeadline( state );
				}
			}
		},

		*generateDescription() {
			if ( state._aiGenerating || ! state.title ) {
				if ( ! state.title ) {
					state.error = t( 'errorAiNoTitle', 'Enter a job title first so AI can generate a description.' );
				}
				return;
			}
			state._aiGenerating = true;
			state.error = '';
			try {
				const response = yield wcbFetch( state.apiBase + '/jobs/ai-description', {
					method:  'POST',
					// LLM generation takes 10-30s; the 15s wcbFetch default aborts mid-generation.
					timeout: 60000,
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce':   state.nonce,
					},
					body: JSON.stringify( {
						title:        state.title,
						company_type: state.companyName || '',
						location:     jobLocationLabel( state.locationSlug, state.locationCustom ),
					} ),
				} );
				const data = yield response.json();
				if ( data.description ) {
					state.description = data.description;
					// Force the rich editor to repaint from its source textarea.
					const source = document.querySelector(
						'.wcb-editor textarea.wcb-editor-source'
					);
					if ( source ) {
						source.value = data.description;
						source.dispatchEvent(
							new Event( 'wcb:editor:hydrate', { bubbles: true } )
						);
					}
				} else if ( data.message ) {
					state.error = data.message;
				}
			} catch ( _e ) {
				state.error = t( 'errorAiFailed', 'Failed to generate description. Please try again.' );
			} finally {
				state._aiGenerating = false;
			}
		},

		toggleFeatured( event ) {
			state.featured = !! event.target.checked;
		},

		toggleRemote( event ) {
			state.remote = !! event.target.checked;
		},

		updateCustomField( event ) {
			const key = event.target.getAttribute( 'data-wcb-field' );
			if ( ! key ) return;
			const target = event.target;
			const value = customFieldValue( target );
			state.customFields = { ...state.customFields, [ key ]: value };
		},

		* submitJob() {
			// Set before the first yield: a second click during a wait must not
			// pass this check (Basecamp 10350213909).
			if ( state.submitting ) {
				return;
			}
			state.submitting = true;

			try {
				yield flushEditors();

				// Honeypot — bots that fill all fields trigger a fake success.
				const hpEl = document.getElementById( 'wcb-hp-simple' );
				if ( hpEl && hpEl.value ) {
					state.submitted = true;
					return;
				}

				// Required field gate (matches markup `required` attributes).
				if ( ! state.title.trim() ) {
					state.error = t( 'errorTitleRequired', 'Job title is required.' );
					return;
				}
				if ( ! state.description.trim() ) {
					state.error = t( 'errorDescriptionRequired', 'Job description is required.' );
					return;
				}
				if ( salaryOutOfRange( state.salaryMin, state.salaryMax ) ) {
					state.error = t( 'errorSalaryAmount', 'Enter a salary from 0 to 1,000,000,000.' );
					return;
				}
				if ( salaryInverted( state.salaryMin, state.salaryMax ) ) {
					state.error = t( 'errorSalaryRange', 'The minimum salary is more than the maximum.' );
					return;
				}
				if ( ! isWebAddress( state.applyUrl ) ) {
					state.error = t( 'errorApplyUrl', 'Enter a web address, like https://example.com/apply. For an email address, use Apply Email.' );
					const field = document.getElementById( 'wcb-simple-apply-url' );
					field?.setAttribute( 'aria-invalid', 'true' );
					field?.setAttribute( 'aria-describedby', 'wcb-simple-apply-url-error' );
					field?.focus();
					return;
				}
				if ( ! isEmailAddress( state.applyEmail ) ) {
					state.error = t( 'errorApplyEmail', 'Apply email is not a valid email address.' );
					const field = document.getElementById( 'wcb-simple-apply-email' );
					field?.setAttribute( 'aria-invalid', 'true' );
					field?.setAttribute( 'aria-describedby', 'wcb-simple-apply-email-error' );
					field?.focus();
					return;
				}

				// Credit gate.
				if ( state.hasInsufficientCredits ) {
					state.error = t( 'errorInsufficientCredits', 'Insufficient credits. This board requires %1$s but your balance is %2$s.' )
						.replace( '%1$s', state.creditNoun || '' )
						.replace( '%2$s', nf( state.creditBalance ) );
					return;
				}

				state.error = '';
				const tagSlugs = state.tags
					? state.tags.split( ',' ).map( ( t ) => t.trim() ).filter( Boolean )
					: [];

				const body = {
					featured:        state.featured,
					title:             state.title,
					description:       state.description,
					salary_min:        state.salaryMin,
					salary_max:        state.salaryMax,
					salary_currency:   state.currencyCode || state.defaultCurrency,
					salary_type:       state.salaryType || 'yearly',
					remote:            state.remote,
					deadline:          state.deadline,
					apply_url:         state.applyUrl,
					apply_email:       state.applyEmail,
					categories:        state.categorySlugs,
					job_types:         state.typeSlug ? [ state.typeSlug ] : [],
					...jobLocation( state.locationSlug, state.locationCustom ),
					experience:        state.expSlug ? [ state.expSlug ] : [],
					tags:              tagSlugs,
					board_id:          state.boardId ? Number( state.boardId ) : 0,
					company_id:        Number( state.companyId ) || 0,
					custom_fields:     state.customFields,
					hp:                hpEl ? hpEl.value : '',
				};

				const response = yield wcbFetch( state.apiBase + '/jobs', {
					method:  'POST',
					headers: {
						'X-WP-Nonce':   state.nonce,
						'Content-Type': 'application/json',
					},
					body: JSON.stringify( body ),
				} );

				if ( ! response.ok ) {
					const err = yield response.json().catch( () => null );
					if ( err && err.code === 'rest_cookie_invalid_nonce' ) {
						state.error = t( 'errorSessionExpired', 'You have been signed out. Sign in again in a new tab, then submit again here. Your job details are still on this page.' );
					} else {
						state.error = restErrorMessage( err, t( 'errorGeneric', 'Job could not be posted. Please try again.' ) );
						// The server refused the Apply URL: put the cursor in that field, as the job form does.
						if ( err?.data?.params?.apply_url ) {
							const field = document.getElementById( 'wcb-simple-apply-url' );
							field?.setAttribute( 'aria-invalid', 'true' );
							field?.setAttribute( 'aria-describedby', 'wcb-simple-apply-url-error' );
							field?.focus();
						}
					}
					// Not enough credits: offer the Credits tab right there.
					state.buyUrl = ( err && err.code === 'wcb_insufficient_credits' && err.data && err.data.purchase_url ) || '';
					return;
				}

				const json = yield response.json();
				state.jobUrl    = json && json.permalink ? json.permalink : '';
				// Show the day the server saved, not the one typed.
				state.deadline  = ( json && json.deadline_day ) || state.deadline;
				state.featureError = ( json && json.feature_error ) || '';
				state.jobStatus = ( json && json.status ) || 'publish';
				state.submitted = true;
				// The job is saved: drop the draft and its notice together.
				state.draftRestored = false;
				draft().clear();


				// Auto-dismiss the success state after 8 seconds and clear
				// volatile fields so the user gets a fresh form instead of a
				// stuck banner — same UX rule as the multi-step job-form.
				// A job held for review keeps its message: it is the only
				// place the employer learns the job is not live yet.
				setTimeout( () => {
					if ( state.submitted && ! state.jobPending ) {
						clearForm();
					}
				}, 8000 );
			} catch {
				state.error = t( 'errorConnection', 'Connection error. Please check your network and try again.' );
			} finally {
				state.submitting = false;
			}
		},

		// "Post another job" and the draft notice's "Start over".
		resetForm() {
			clearForm();
			showDescription( '' );
		},
	},

	callbacks: {
		// data-wp-init: bring back a job that a refresh or an ended login interrupted.
		restoreDraft() {
			const saved = draft().load();
			if ( ! saved || state.title ) {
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
			const values = {};
			DRAFT_FIELDS.forEach( ( field ) => {
				values[ field ] = state[ field ];
			} );
			if ( state.submitted ) {
				return;
			}
			if ( values.title || values.description ) {
				draft().save( values );
			}
		},
	},
} );
