/**
 * WP Career Board — candidate-dashboard block Interactivity API store.
 *
 * Actions:
 *   init                  — fetch applications on mount (via data-wp-init).
 *   switchToApplications  — activate My Applications tab.
 *   switchToBookmarks     — activate Saved Jobs tab (loads bookmarks if empty).
 *   switchToResumes       — activate My Resumes tab (loads resumes if empty).
 *   unbookmark            — POST to /jobs/{id}/bookmark to toggle off.
 *   createResume          — POST to /candidates/{id}/resumes to create a new resume.
 *   openResumeEditor      — navigate to resume builder for the current resume.
 *   deleteResume          — DELETE /resumes/{id}.
 *   withdrawApplication   — DELETE /applications/{id}; marks Withdrawn (or removes a dead row).
 *
 * @package WP_Career_Board
 */
import { store, getConfig, getContext, withScope } from '@wordpress/interactivity';
import { wcbFetch, wcbUrl } from '@wcb/fetch';
import { flushEditors, relativeTime, rowMenuActions, savedMetaLine, showError, tabRouter } from '@wcb/ui';

/**
 * Tabs that can appear in the URL hash (first = default). Anything else is
 * ignored on read so a stale `#whatever` never lands in an undefined tab.
 */
// Tabs whose panel rendered, decided in render.php (Pro-only tabs drop out without Pro).
const VALID_TABS = getConfig( 'wcb-candidate-dashboard' ).tabs;

// Retired hashes (#saved, #saved-jobs, #saved-resumes) => the tab that replaced them.
const TAB_ALIASES = getConfig( 'wcb-candidate-dashboard' ).aliases || {};

const tabs = tabRouter( VALID_TABS, 'wcb_candidate_tab' );

/**
 * Rewrite a retired tab hash to its current tab before the router reads it.
 */
function resolveTabAlias() {
	const target = TAB_ALIASES[ window.location.hash.replace( /^#/, '' ) ];
	if ( target ) {
		window.history.replaceState( null, '', window.location.pathname + window.location.search + '#' + target );
	}
}

/**
 * Translation reader.
 *
 * view.js is a script module, so it cannot load JED catalogs. Every string is
 * seeded by render.php under `state.i18n`; the fallback mirrors the English in
 * the matching PHP `__()` call for the (impossible in practice) case where the
 * key is missing.
 *
 * @param {string} key      Key in the seeded `state.i18n` array.
 * @param {string} fallback English source text.
 * @return {string} Translated string.
 */
const t = ( key, fallback ) => ( state.i18n && state.i18n[ key ] ) || fallback;

/**
 * Format a number against the SITE locale, not the browser locale.
 *
 * `Number#toLocaleString()` with no argument resolves against the visitor's
 * browser locale, so a de_DE site browsed from an en-US machine renders
 * "1,000" where it must render "1.000". `state.locale` is seeded by render.php
 * from SalaryFormat::locale() as a BCP-47 tag.
 *
 * @param {number|string} value Raw numeric value.
 * @return {string} Localised digits.
 */
function formatNumber( value ) {
	const n = Number( value );
	if ( ! Number.isFinite( n ) ) {
		return '';
	}
	try {
		return new Intl.NumberFormat( state.locale || undefined ).format( n );
	} catch {
		// Malformed site locale tag — fall back to a FIXED, deterministic locale
		// ('en-US') rather than `new Intl.NumberFormat()` with no argument, which
		// would resolve against the visitor's BROWSER locale (the exact bug this
		// function exists to avoid). A constant tag keeps output identical for
		// every visitor regardless of their browser.
		return new Intl.NumberFormat( 'en-US' ).format( n );
	}
}

/**
 * Compose "symbol + amount" through a translatable, numbered format string so
 * locales that place the symbol after the amount ("1 000 €") can reorder it.
 *
 * @param {number|string} value Raw amount.
 * @return {string} Localised money string.
 */
function formatMoney( value ) {
	const amount = formatNumber( value );
	if ( '' === amount ) {
		return '';
	}
	return t( 'moneyFormat', '%1$s%2$s' )
		.replace( '%1$s', String( state.currencySymbol || t( 'currencySymbolFallback', '$' ) ) )
		.replace( '%2$s', amount );
}

/**
 * Build the salary pill for a saved search.
 *
 * The bounds arrive as raw integers on the alert's `filters` payload, so the
 * label is assembled here rather than server-preformatted. Every separator and
 * marker ("–", "+", "Up to %s") is a seeded format string, never a `+` join.
 *
 * @param {number|string} min Minimum bound, falsy when unset.
 * @param {number|string} max Maximum bound, falsy when unset.
 * @return {string} Pill label, or '' when neither bound is set.
 */
function buildSalaryPill( min, max ) {
	if ( min && max ) {
		return t( 'salaryRange', '%1$s–%2$s' )
			.replace( '%1$s', formatMoney( min ) )
			.replace( '%2$s', formatMoney( max ) );
	}
	if ( min ) {
		return t( 'salaryOpenMin', '%s+' ).replace( '%s', formatMoney( min ) );
	}
	if ( max ) {
		return t( 'salaryUpTo', 'Up to %s' ).replace( '%s', formatMoney( max ) );
	}
	return '';
}

/**
 * Convert an alert's filters JSON string/object into readable pill labels.
 */
function buildFilterPills( filters, labels ) {
	if ( typeof filters === 'string' ) {
		try {
			filters = JSON.parse( filters );
		} catch {
			return [];
		}
	}
	if ( ! filters || typeof filters !== 'object' ) {
		return [];
	}
	// Pro sends term names ("Design, Marketing") beside the slugs.
	if ( labels && typeof labels === 'object' ) {
		filters = { ...filters, ...labels };
	}
	const pills = [];
	if ( filters.category ) pills.push( filters.category );
	if ( filters.type ) pills.push( filters.type );
	if ( filters.location ) pills.push( filters.location );
	if ( filters.experience ) pills.push( filters.experience );
	if ( filters.tag ) pills.push( filters.tag );
	if ( filters.remote ) pills.push( t( 'filterRemote', 'Remote' ) );
	if ( filters.salary_min || filters.salary_max ) {
		const salaryPill = buildSalaryPill( filters.salary_min, filters.salary_max );
		if ( salaryPill ) {
			pills.push( salaryPill );
		}
	}
	return pills;
}

/**
 * One /alerts row as the Job alerts list shows it.
 *
 * @param {Object} a Alert row from GET /wcb/v1/alerts.
 * @return {Object} Row for the template.
 */
function toAlertRow( a ) {
	return {
		id:          a.id,
		label:       a.search_query || t( 'alertLabelAllJobs', 'All jobs' ),
		frequency:   a.frequency,
		filterPills: buildFilterPills( a.filters, a.filter_labels ),
	};
}

const { state, actions } = store( 'wcb-candidate-dashboard', {
	state: {
		navOpen: false,
		// The email field differs from the saved one: ask for the current password.
		get emailChanged() {
			return state.accountEmail.trim() !== state.accountEmailSaved;
		},
		get activeTabLabel() {
			const map = {
				overview:           t( 'tabOverview', 'Overview' ),
				applications:       t( 'tabApplications', 'My Applications' ),
				bookmarks:          t( 'tabSaved', 'Saved' ),
				'saved-companies':  t( 'tabSaved', 'Saved' ),
				resumes:            t( 'tabResumes', 'My Resumes' ),
				alerts:             t( 'tabAlerts', 'Job alerts' ),
				'resume-builder':   t( 'tabResumeBuilder', 'Edit Resume' ),
				profile:            t( 'tabProfile', 'Profile' ),
				settings:           t( 'tabSettings', 'Settings' ),
				notifications:      t( 'tabNotifications', 'Notifications' ),
			};
			return map[ state.tab ] || t( 'tabDashboard', 'Dashboard' );
		},
		get isTabApplications() {
			return state.tab === 'applications';
		},
		get isTabBookmarks() {
			return state.tab === 'bookmarks';
		},
		get isTabResumes() {
			return state.tab === 'resumes';
		},
		get isTabResumeBuilder() {
			return state.tab === 'resume-builder';
		},
		get isTabOverview() {
			return state.tab === 'overview';
		},
		get isTabAlerts() {
			return state.tab === 'alerts';
		},
		get isTabProfile() {
			return state.tab === 'profile';
		},
		get isTabSettings() {
			return state.tab === 'settings';
		},
		get isTabNotifications() {
			return state.tab === 'notifications';
		},
		get isTabSavedCompanies() {
			return state.tab === 'saved-companies';
		},
		// Saved jobs and companies are one sidebar tab; the tab slug picks the switch.
		get isTabSaved() {
			return state.isTabBookmarks || state.isTabSavedCompanies;
		},
		get savedCount() {
			return state.bookmarksCount + state.savedCompaniesCount;
		},
		get alertsCount() {
			return state.alerts.length;
		},
		get hasAlerts() {
			return ! state.alertsLoading && state.alerts.length > 0;
		},
		get noAlerts() {
			return ! state.alertsLoading && state.alerts.length === 0;
		},
		get isAtResumesCap() {
			return state.maxResumes > 0 && state.resumeCount >= state.maxResumes;
		},
		get resumeCapLabel() {
			if ( state.maxResumes <= 0 ) {
				return '';
			}
			// Label form: one string fits every count in every locale.
			const label = t( 'resumeCap', 'Resumes: %1$s of %2$s' )
				.replace( '%1$s', formatNumber( state.resumeCount ) )
				.replace( '%2$s', formatNumber( state.maxResumes ) );
			// At the limit the buttons are off: say why and what frees a slot.
			return state.isAtResumesCap ? label + '. ' + t( 'resumeCapReached', 'Delete a resume to add another.' ) : label;
		},

		// Sidebar display.
		get candidateInitials() {
			const n = state.candidateName;
			return n
				? n.split( ' ' ).map( ( p ) => p[ 0 ] ).slice( 0, 2 ).join( '' ).toUpperCase()
				: '?';
		},

		// Nav badges.
		get appsCount() {
			return state.appsCounts.total;
		},
		// One count for the sidebar badge and the overview tile: the server's count until the
		// list has loaded (so neither flashes 0), the live list after (so a removal is reflected).
		get bookmarksCount() {
			return state.bookmarksLoaded ? state.bookmarks.length : Number( state.savedJobsCount ) || 0;
		},
		// Same rule for saved companies, fetched when their switch first opens.
		get savedCompaniesCount() {
			return state.savedCompaniesLoaded ? state.savedCompanies.length : Number( state.savedCompaniesCountSeed ) || 0;
		},

		// Empty / populated state per panel.
		get hasApplications() {
			return ! state.loading && state.applications.length > 0;
		},
		get noApplications() {
			return ! state.loading && ! state.error && state.applications.length === 0;
		},
		get hasBookmarks() {
			return ! state.loading && state.bookmarks.length > 0;
		},
		get noBookmarks() {
			return ! state.loading && ! state.error && state.bookmarks.length === 0;
		},
		get hasSavedCompanies() {
			return ! state.savedCompaniesLoading && state.savedCompanies.length > 0;
		},
		get noSavedCompanies() {
			return ! state.savedCompaniesLoading && ! state.savedCompaniesError && state.savedCompanies.length === 0;
		},
		// Before the list arrives: a skeleton, not an empty pane under 'N of M'.
		get resumesPending() {
			return ! state.resumesLoaded && ! state.error;
		},
		get hasResumes() {
			return ! state.loading && Array.isArray( state.resumes ) && state.resumes.length > 0;
		},
		// Only "none" once the list has actually loaded: resumes are fetched when the tab opens,
		// and the empty initial array must not read as "no resumes" (it contradicts the N/max count).
		get noResumes() {
			return state.resumesLoaded && ! state.loading && ! state.error && Array.isArray( state.resumes ) && state.resumes.length === 0;
		},

		// Application row action: Withdraw (until an outcome) or Remove (job gone).
		get appCanWithdraw() {
			return state.allowWithdraw && !! getContext().application?.canWithdraw;
		},
		// null, not '': an empty href would link to this page.
		get appJobLink() {
			return getContext().application?.jobPermalink || null;
		},
		get appWithdrawLabel() {
			return t( 'withdrawFor', 'Withdraw application for %s' ).replace( '%s', getContext().application?.jobTitle || '' );
		},
		get appTimelineOpen() {
			return !! getContext().application?.timelineOpen;
		},
		get appRemoveLabel() {
			return t( 'removeFor', 'Remove application for %s' ).replace( '%s', getContext().application?.jobTitle || '' );
		},
		// Saved rows ('...' menu): named after the saved job, company or resume.
		get savedMeta() {
			return savedMetaLine( getContext() );
		},
		get savedMenuLabel() {
			const ctx  = getContext();
			const item = ctx.bookmark || ctx.job || ctx.company || ctx.resume || {};
			return t( 'moreActionsFor', 'More actions for %s' ).replace( '%s', item.title || item.name || '' );
		},
		get resumeMenuLabel() {
			return t( 'moreActionsFor', 'More actions for %s' ).replace( '%s', getContext().resume?.title || '' );
		},

		// A private uploaded CV says who can see it, under its Private badge.
		get resumeIsPrivateFile() {
			const resume = getContext().resume;
			return !! resume && resume.isPdf && ! resume.isPublic;
		},

		// Bell notification getters.
		get hasBellNotifications() {
			return state.bellNotifications.length > 0;
		},

		// Overview computed data.
		get overviewRecentApps() {
			return state.applications.slice( 0, 4 );
		},
		get hasRecentApps() {
			return ! state.loading && state.overviewRecentApps.length > 0;
		},
		get noRecentApps() {
			return ! state.loading && state.overviewRecentApps.length === 0;
		},
		/**
		 * Surface the welcome card only when the user has zero of every key signal.
		 *
		 * Render-side signals are pulled from initial state (savedJobsCount,
		 * resumeCount) so the card displays on first paint without waiting for
		 * the applications API call. Once any signal flips to non-zero (apply,
		 * save, build resume, set up alert) the card hides automatically.
		 */
		get isFirstTime() {
			// Until the first fetch lands, keep what the server painted.
			if ( state.loading || ! state.appsLoaded ) {
				return state.firstTimeSeed;
			}
			return state.applications.length === 0
				&& Number( state.savedJobsCount ) === 0
				&& Number( state.resumeCount ) === 0
				&& ( ! state.alertsCount || Number( state.alertsCount ) === 0 );
		},
		get overviewShortlistedCount() {
			return state.appsCounts.by_status.shortlisted || 0;
		},
		get overviewRecentSavedJobs() {
			return state.bookmarks.slice( 0, 3 );
		},
		get hasRecentSavedJobs() {
			return state.overviewRecentSavedJobs.length > 0;
		},
		get noRecentSavedJobs() {
			return state.overviewRecentSavedJobs.length === 0;
		},
		// Overview next step: the first thing missing, one line at most.
		get nextStepResume() {
			return state.resumesEnabled && Number( state.resumeCount ) === 0;
		},
		get nextStepSkills() {
			return state.resumesEnabled && Number( state.resumeCount ) > 0 && ! state.resumeHasSkills;
		},
		get nextStepAlert() {
			return state.alertsEnabled && state.alertsLoaded && state.alerts.length === 0
				&& ! state.nextStepResume && ! state.nextStepSkills;
		},
		get nextStep() {
			return ! state.isFirstTime && ( state.nextStepResume || state.nextStepSkills || state.nextStepAlert );
		},
		get showRecommendations() {
			return state.aiMatching && state.recommendations.length > 0;
		},
	},

	actions: {
		...rowMenuActions,

		*init() {
			resolveTabAlias();
			state.tab = tabs.initial( state.tab );
			tabs.go( state.tab );

			// Browser back/forward and manual hash edits stay in sync, through the
			// same loaders the tab buttons use (a hash edit to #resumes showed the
			// count with no list).
			const loaders = {
				bookmarks:         actions.switchToBookmarks,
				resumes:           actions.switchToResumes,
				'saved-companies': actions.switchToSavedCompanies,
			};
			window.addEventListener( 'hashchange', withScope( () => {
				resolveTabAlias();
				const next = tabs.read();
				if ( ! next || next === state.tab ) {
					return;
				}
				if ( loaders[ next ] ) {
					loaders[ next ]();
				} else {
					state.tab = next;
				}
			} ) );

			yield actions.fetchApplications();

			// Prefetch bookmarks so the Overview panel can display recent saved jobs.
			try {
				const bmResponse = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/bookmarks',
					{ headers: { 'X-WP-Nonce': state.nonce } }
				);
				if ( bmResponse.ok ) {
					const bmData = yield bmResponse.json();
					state.bookmarks = Array.isArray( bmData ) ? bmData : ( bmData?.bookmarks ?? [] );
					state.bookmarksLoaded = true;
				}
			} catch {
				// wcb-allow-silent: background prefetch; Non-critical — overview saved jobs panel will show empty state.
			}

			// Prefetch alerts count for Overview stat card and nav badge.
			if ( state.alertsEnabled ) {
				try {
					yield actions.loadAlerts();
				} catch {
					// wcb-allow-silent: background prefetch; Non-critical.
				}
			}

			// If resumes tab was restored from sessionStorage, fetch resumes now.
			if ( state.tab === 'resumes' ) {
				yield actions.switchToResumes();
			}

			// Deep-link prefetch: when the URL hash lands the user directly on
			// Saved Companies or Saved Resumes, switchToSaved* never fires from
			// a click and the panel sits empty against a populated sidebar
			// badge. Pull the data inline so the panel paints correctly on
			// first navigation.
			if ( state.tab === 'saved-companies' && state.savedCompanies.length === 0 ) {
				yield actions.switchToSavedCompanies();
			}

			if ( state.bellEnabled ) {
				yield actions.fetchBellNotifications();
			}

			if ( state.aiMatching ) {
				yield actions.loadRecommendations();
			}
		},

		toggleNav() {
			state.navOpen = ! state.navOpen;
		},

		switchToOverview() {
			state.tab     = 'overview';
			state.navOpen = false;
			tabs.go( 'overview' );
		},

		switchToApplications() {
			state.tab     = 'applications';
			state.error   = '';
			state.navOpen = false;
			tabs.go( 'applications' );
		},

		*switchToBookmarks() {
			state.tab     = 'bookmarks';
			state.error   = '';
			state.navOpen = false;
			tabs.go( 'bookmarks' );

			if ( state.bookmarks.length ) {
				return;
			}

			state.loading = true;

			try {
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/bookmarks',
					{ headers: { 'X-WP-Nonce': state.nonce } }
				);

				if ( ! response.ok ) {
					state.error = t( 'errLoadBookmarks', 'Could not load saved jobs.' );
					return;
				}

				const data = yield response.json();
				state.bookmarks = Array.isArray( data ) ? data : ( data?.bookmarks ?? [] );
				state.bookmarksLoaded = true;
			} catch {
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			} finally {
				state.loading = false;
			}
		},

		switchToResumeBuilder() {
			state.tab     = 'resume-builder';
			state.navOpen = false;
			tabs.go( 'resume-builder' );
		},

		/**
		 * Saved Companies tab. Lazy-fetches once per session, mirroring
		 * the `switchToBookmarks` shape.
		 */
		*switchToSavedCompanies() {
			state.tab     = 'saved-companies';
			state.navOpen = false;
			state.savedCompaniesError = '';
			tabs.go( 'saved-companies' );

			if ( state.savedCompaniesLoaded ) {
				return;
			}
			state.savedCompaniesLoading = true;
			try {
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/saved-companies',
					{ headers: { 'X-WP-Nonce': state.nonce } }
				);
				if ( ! response.ok ) {
					state.savedCompaniesError = t( 'errLoadSavedCompanies', 'Could not load saved companies.' );
					return;
				}
				const data = yield response.json();
				state.savedCompanies       = Array.isArray( data ) ? data : ( data?.items ?? [] );
				state.savedCompaniesLoaded = true;
			} catch {
				state.savedCompaniesError = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			} finally {
				state.savedCompaniesLoading = false;
			}
		},

		*loadRecommendations() {
			if ( ! state.aiMatching || ! state.currentUserId ) {
				return;
			}
			state.recsLoading = true;
			try {
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.currentUserId ) + '/matches',
					{ headers: { 'X-WP-Nonce': state.nonce } }
				);
				if ( ! response.ok ) {
					return;
				}
				const data = yield response.json();
				state.recommendations = ( Array.isArray( data ) ? data : [] ).map( ( r ) => ( {
					...r,
					score_label: t( 'scoreFormat', '%1$s%' ).replace( '%1$s', formatNumber( r.score_pct ) ),
				} ) );
			} catch {
				// wcb-allow-silent: background prefetch; Silent — recommendations are non-critical.
			} finally {
				state.recsLoading = false;
			}
		},

		/**
		 * Remove a company bookmark. Mirrors `unbookmark` for jobs.
		 */
		*unbookmarkCompany() {
			const ctx = getContext();
			if ( ! ctx?.company ) {
				return;
			}
			const companyId = ctx.company.id;
			try {
				const response = yield wcbFetch(
					state.apiBase + '/companies/' + String( companyId ) + '/bookmark',
					{
						method:  'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce':   state.nonce,
						},
					}
				);
				if ( response.ok ) {
					state.savedCompanies = state.savedCompanies.filter( function( c ) {
						return c.id !== companyId;
					} );
				}
			} catch {
				showError( t( 'errConnectionFull', 'Connection error. Please check your network and try again.' ) );
			}
		},

		switchToProfile() {
			state.tab         = 'profile';
			state.navOpen     = false;
			state.profileSaved = false;
			tabs.go( 'profile' );
		},

		switchToSettings() {
			state.tab     = 'settings';
			state.navOpen = false;
			tabs.go( 'settings' );
		},

		*switchToNotifications() {
			state.tab     = 'notifications';
			state.navOpen = false;
			tabs.go( 'notifications' );
			if ( state.bellEnabled && state.bellNotifications.length === 0 ) {
				yield actions.fetchBellNotifications();
			}
		},

		updateProfileBio( event ) {
			state.profileBio   = event.target.value;
			state.profileSaved = false;
		},

		updateProfilePhone( event ) {
			state.profilePhone = event.target.value;
			state.profileSaved = false;
		},

		updateProfileLocation( event ) {
			state.profileLocation = event.target.value;
			state.profileSaved    = false;
		},

		updateCustomField( event ) {
			const key = event.target.getAttribute( 'data-wcb-field' );
			if ( ! key ) {
				return;
			}
			const target = event.target;
			const value  = ( target.type === 'checkbox' )
				? target.checked
				: target.value;
			state.customFields = { ...state.customFields, [ key ]: value };
		},

		*saveProfile() {
			state.profileSaving = true;
			state.profileSaved  = false;
			state.error         = '';
			try {
				yield flushEditors();
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ),
					{
						method: 'PUT',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( {
						bio:           state.profileBio,
						resume_data:   {
							phone:    state.profilePhone || '',
							location: state.profileLocation || '',
						},
						custom_fields: state.customFields || {},
					} ),
					}
				);
				if ( response.ok ) {
					state.profileSaved = true;
					setTimeout( () => {
						state.profileSaved = false;
					}, 3000 );
				} else {
					state.error = t( 'errSaveProfile', 'Could not save profile. Please try again.' );
				}
			} catch {
				state.error = t( 'errConnectionRetry', 'Connection error. Please try again.' );
			} finally {
				state.profileSaving = false;
			}
		},

		updateField( event ) {
			const field = event.target.dataset.wcbField;
			if ( field ) {
				state[ field ] = event.target.value;
			}
		},

		*saveAccount( event ) {
			// Submitted from its <form> (so password managers see the fields): stay on the page.
			event?.preventDefault();
			state.accountSaving = true;
			state.accountMsg    = '';
			try {
				const response = yield wcbFetch(
					state.apiBase + '/account',
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( {
							display_name:     state.accountName,
							email:            state.accountEmail,
							current_password: state.accountEmailPassword,
						} ),
					}
				);
				const data = yield response.json();
				if ( response.ok ) {
					state.accountEmailPassword = '';
					state.accountName    = data.display_name;
					state.accountEmail   = data.email;
					state.accountEmailSaved = data.email;
					state.profileEmail   = data.email;
					state.accountMsgType = 'success';
					state.accountMsg     = t( 'accountUpdated', 'Account updated.' );
				} else {
					state.accountMsgType = 'error';
					state.accountMsg     = data?.message || t( 'errSaveAccount', 'Could not save your account.' );
				}
			} catch {
				state.accountMsgType = 'error';
				state.accountMsg     = t( 'errConnectionRetry', 'Connection error. Please try again.' );
			} finally {
				state.accountSaving = false;
			}
		},

		*changePassword( event ) {
			// Submitted from its <form> (so password managers see the fields): stay on the page.
			event?.preventDefault();
			state.pwMsg = '';
			if ( ! state.curPassword || ! state.newPassword ) {
				state.pwMsgType = 'error';
				state.pwMsg     = t( 'errPwRequired', 'Enter your current and new password.' );
				return;
			}
			if ( state.newPassword !== state.confPassword ) {
				state.pwMsgType = 'error';
				state.pwMsg     = t( 'errPwMismatch', 'New password and confirmation do not match.' );
				return;
			}
			state.pwSaving = true;
			try {
				const response = yield wcbFetch(
					state.apiBase + '/account',
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( {
							current_password: state.curPassword,
							new_password:     state.newPassword,
						} ),
					}
				);
				const data = yield response.json();
				if ( response.ok ) {
					if ( data.nonce ) {
						state.nonce = data.nonce;
					}
					state.curPassword  = '';
					state.newPassword  = '';
					state.confPassword = '';
					state.pwMsgType    = 'success';
					state.pwMsg        = t( 'pwUpdated', 'Password updated.' );
				} else {
					state.pwMsgType = 'error';
					state.pwMsg     = data?.message || t( 'errPwUpdate', 'Could not update your password.' );
				}
			} catch {
				state.pwMsgType = 'error';
				state.pwMsg     = t( 'errConnectionRetry', 'Connection error. Please try again.' );
			} finally {
				state.pwSaving = false;
			}
		},

		*switchToAlerts() {
			state.tab     = 'alerts';
			state.error   = '';
			state.navOpen = false;
			tabs.go( 'alerts' );

			if ( state.alertsLoaded ) {
				return;
			}

			state.alertsLoading = true;

			try {
				if ( ! ( yield actions.loadAlerts() ) ) {
					state.error = t( 'errLoadAlerts', 'Could not load your alerts.' );
				}
			} catch {
				state.error = t( 'errConnectionShort', 'Connection error.' );
			} finally {
				state.alertsLoading = false;
			}
		},

		// GET /alerts into the list; false when the request failed.
		*loadAlerts() {
			const response = yield wcbFetch(
				state.apiBase + '/alerts',
				{ headers: { 'X-WP-Nonce': state.nonce } }
			);
			if ( ! response.ok ) {
				return false;
			}
			const raw          = yield response.json();
			state.alerts       = raw.map( toAlertRow );
			state.alertsLoaded = true;
			return true;
		},

		// New alert form: the endpoint applies the per-member limit and says why it refused.
		*createAlert( event ) {
			event?.preventDefault();
			state.alertSaving = true;
			state.alertMsg    = '';
			try {
				const response = yield wcbFetch(
					state.apiBase + '/alerts',
					{
						method:  'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce':   state.nonce,
						},
						body: JSON.stringify( {
							search_query: state.newAlertKeywords.trim(),
							filters:      state.newAlertLocation ? { location: state.newAlertLocation } : {},
							frequency:    state.newAlertFrequency,
						} ),
					}
				);
				const data = yield response.json();
				if ( ! response.ok ) {
					state.alertMsgType = 'error';
					state.alertMsg     = data?.message || t( 'errSaveAlert', 'Could not save the alert. Please try again.' );
					return;
				}
				state.newAlertKeywords = '';
				state.newAlertLocation = '';
				state.alertMsgType     = 'success';
				state.alertMsg         = t( 'alertCreated', 'Alert saved. We will tell you when matching jobs are posted.' );
				yield actions.loadAlerts();
			} catch {
				state.alertMsgType = 'error';
				state.alertMsg     = t( 'errConnectionRetry', 'Connection error. Please try again.' );
			} finally {
				state.alertSaving = false;
			}
		},

		*deleteAlert() {
			const ctx = getContext();
			const alertId = ctx.alert.id;

			try {
				const response = yield wcbFetch(
					state.apiBase + '/alerts/' + String( alertId ),
					{
						method:  'DELETE',
						headers: { 'X-WP-Nonce': state.nonce },
					}
				);

				if ( response.ok ) {
					state.alerts = state.alerts.filter( ( a ) => a.id !== alertId );
				}
			} catch {
				showError( t( 'errConnectionFull', 'Connection error. Please check your network and try again.' ) );
			}
		},

		*changeAlertFrequency( event ) {
			const ctx       = getContext();
			const alertId   = ctx.alert.id;
			const frequency = event.target.value;

			ctx.alert.frequency = frequency;

			try {
				yield wcbFetch(
					state.apiBase + '/alerts/' + String( alertId ),
					{
						method:  'PATCH',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce':   state.nonce,
						},
						body: JSON.stringify( { frequency } ),
					}
				);
			} catch {
				showError( t( 'errConnectionFull', 'Connection error. Please check your network and try again.' ) );
			}
		},

		toggleNewResumeForm() {
			state.showNewResumeForm = ! state.showNewResumeForm;
			state.newResumeTitle   = '';
		},

		setNewResumeTitle( event ) {
			state.newResumeTitle = event.target.value;
			if ( state.newResumeTitle.trim() ) {
				state.error = '';
			}
		},

		*switchToResumes() {
			state.tab     = 'resumes';
			state.error   = '';
			state.navOpen = false;
			tabs.go( 'resumes' );

			// Always re-read: a change made in the resume builder (title,
			// public/private) shows without a reload. Rows already on screen
			// stay put while it loads, and stay if the refresh fails.
			const refreshing = state.resumes.length > 0;
			state.loading    = ! refreshing;

			try {
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/resumes',
					{ headers: { 'X-WP-Nonce': state.nonce } }
				);

				if ( ! response.ok ) {
					if ( ! refreshing ) {
						state.error = t( 'errLoadResumes', 'Could not load your resumes.' );
					}
					return;
				}

				state.resumes = yield response.json();
				state.resumesLoaded = true;
			} catch {
				if ( ! refreshing ) {
					state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
				}
			} finally {
				state.loading = false;
			}
		},

		*unbookmark() {
			const ctx      = getContext();
			const bookmark = ctx.bookmark;

			try {
				const response = yield wcbFetch(
					state.apiBase + '/jobs/' + String( bookmark.id ) + '/bookmark',
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
					}
				);

				if ( ! response.ok ) {
					state.error = t( 'errRemoveBookmark', 'Could not remove saved job. Please try again.' );
					return;
				}

				state.bookmarks = state.bookmarks.filter( function( b ) {
					return b.id !== bookmark.id;
				} );
			} catch {
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			}
		},

		openResumeEditor() {
			const ctx = getContext();
			if ( ! ctx.resume ) {
				return;
			}
			// When embedded resume builder is active, reload current page with resume_id param.
			if ( state.resumeBuilderEmbedded ) {
				window.location.href = wcbUrl( state.dashboardUrl, { resume_id: ctx.resume.id } );
			}
		},

		*reuploadResumePdf( event ) {
			const ctx  = getContext();
			const file = event.target.files && event.target.files[ 0 ];
			if ( ! ctx.resume || ! file ) {
				return;
			}
			const formData = new FormData();
			formData.append( 'resume_file', file );

			state.loading = true;
			state.error   = '';
			try {
				const response = yield wcbFetch(
					state.apiBase + '/resumes/' + String( ctx.resume.id ) + '/pdf',
					{
						method:  'POST',
						headers: { 'X-WP-Nonce': state.nonce },
						body:    formData,
					}
				);
				if ( ! response.ok ) {
					// Re-upload failed — report the upload, not a phantom list load.
					state.error = t( 'errUploadRetry', 'Failed to upload resume file. Please try again.' );
					return;
				}
				const data    = yield response.json();
				ctx.resume.pdfUrl       = data.pdf_url || ctx.resume.pdfUrl;
				ctx.resume.attachmentId = data.attachment_id || ctx.resume.attachmentId;
				ctx.resume.isPdf        = !! ctx.resume.pdfUrl;
			} catch {
				state.error = t( 'errConnectionShort', 'Connection error.' );
			} finally {
				state.loading           = false;
				event.target.value      = '';
			}
		},

		*createResume() {
			const title = state.newResumeTitle.trim();
			if ( ! title ) {
				state.error = t( 'errorResumeTitleRequired', 'Give the resume a title first.' );
				document.getElementById( 'wcb-new-resume-title' )?.focus();
				return;
			}
			state.showNewResumeForm = false;
			state.newResumeTitle    = '';

			state.loading = true;
			state.error   = '';

			try {
				const response = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/resumes',
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( { title } ),
					}
				);

				if ( ! response.ok ) {
					state.error = t( 'errCreateResume', 'Could not create resume. Please try again.' );
					return;
				}

				const resume = yield response.json();
				state.resumes = [ resume, ...state.resumes ];
				state.resumeCount = state.resumeCount + 1;

				if ( state.resumeBuilderEmbedded ) {
					window.location.href = wcbUrl( state.dashboardUrl, { resume_id: resume.id } );
				}
			} catch {
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			} finally {
				state.loading = false;
			}
		},

		*uploadResumeFile( event ) {
			const file = event.target?.files?.[ 0 ];
			if ( ! file ) {
				return;
			}
			event.target.value = '';

			state.loading = true;
			state.error   = '';

			try {
				// Upload the file and get an attachment_id back.
				const formData = new FormData();
				formData.append( 'resume_file', file );

				const uploadResp = yield wcbFetch(
					state.apiBase + '/candidates/resume-upload',
					{
						method: 'POST',
						headers: { 'X-WP-Nonce': state.nonce },
						body: formData,
					}
				);
				const uploadData = yield uploadResp.json();

				if ( ! uploadResp.ok ) {
					state.error = uploadData.message || t( 'errUploadFailed', 'Upload failed.' );
					return;
				}

				const attachmentId = uploadData.attachment_id;
				if ( ! attachmentId ) {
					state.error = t( 'errUploadNoAttachment', 'Upload failed: no attachment returned.' );
					return;
				}

				// Wrap the uploaded file in a wcb_resume post so it shows up
				// in the candidate's resume list. Without this step the file
				// uploads silently and the user has nothing to click on.
				const title = file.name.replace( /\.[^.]+$/, '' ) || t( 'uploadedCvTitle', 'Uploaded CV' );
				const createResp = yield wcbFetch(
					state.apiBase + '/candidates/' + String( state.candidateId ) + '/resumes',
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce':   state.nonce,
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( { title, attachment_id: attachmentId } ),
					}
				);

				if ( ! createResp.ok ) {
					state.error = t( 'errCreateResume', 'Could not create resume. Please try again.' );
					return;
				}

				const resume     = yield createResp.json();
				state.resumes    = [ resume, ...state.resumes ];
				state.resumeCount = state.resumeCount + 1;
			} catch {
				state.error = t( 'errUploadRetry', 'Failed to upload resume file. Please try again.' );
			} finally {
				state.loading = false;
			}
		},

		requestDeleteConfirm() {
			getContext().confirmingDelete = true;
		},

		cancelDelete() {
			getContext().confirmingDelete = false;
		},

		*deleteResume() {
			const ctx    = getContext();
			const resume = ctx.resume;

			try {
				const response = yield wcbFetch(
					state.apiBase + '/resumes/' + String( resume.id ),
					{
						method: 'DELETE',
						headers: { 'X-WP-Nonce': state.nonce },
					}
				);

				if ( ! response.ok ) {
					ctx.confirmingDelete = false;
					state.error = t( 'errDeleteResume', 'Could not delete resume. Please try again.' );
					return;
				}

				state.resumes = state.resumes.filter( function( r ) {
					return r.id !== resume.id;
				} );
				state.resumeCount = Math.max( 0, state.resumeCount - 1 );
			} catch {
				ctx.confirmingDelete = false;
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			}
		},


		*fetchBellNotifications() {
			state.bellLoading = true;
			try {
				const res = yield wcbFetch( wcbUrl( state.apiBase + '/notifications', { per_page: 20 } ), {
					headers: { 'X-WP-Nonce': state.nonce },
				} );
				if ( res.ok ) {
					const data              = yield res.json();
					state.bellNotifications = ( data.notifications || [] ).map( ( n ) => ( { ...n, created_at: relativeTime( state.locale, n.created_at ) } ) );
					state.bellUnreadCount   = data.unread_count  || 0;
				}
			} finally {
				state.bellLoading = false;
			}
		},

		*markBellRead() {
			const ctx = getContext();
			const id  = ctx.notif?.id;
			if ( ! id ) {
				return;
			}
			yield wcbFetch( state.apiBase + '/notifications/' + String( id ) + '/read', {
				method:  'PATCH',
				headers: { 'X-WP-Nonce': state.nonce },
			} );
			const notif = state.bellNotifications.find( ( n ) => n.id === id );
			if ( notif && ! notif.is_read ) {
				notif.is_read         = true;
				state.bellUnreadCount = Math.max( 0, state.bellUnreadCount - 1 );
			}
		},

		*markAllRead() {
			yield wcbFetch( state.apiBase + '/notifications/read-all', {
				method:  'POST',
				headers: { 'X-WP-Nonce': state.nonce },
			} );
			state.bellNotifications.forEach( ( n ) => {
				n.is_read = true;
			} );
			state.bellUnreadCount = 0;
		},

		*deleteBellNotification() {
			const ctx = getContext();
			const id  = ctx.notif?.id;
			if ( ! id ) {
				return;
			}
			yield wcbFetch( state.apiBase + '/notifications/' + String( id ), {
				method:  'DELETE',
				headers: { 'X-WP-Nonce': state.nonce },
			} );
			state.bellNotifications = state.bellNotifications.filter( ( n ) => n.id !== id );
			state.bellUnreadCount   = state.bellNotifications.filter( ( n ) => ! n.is_read ).length;
		},

		*clearBellNotifications() {
			try {
				yield window.wcbConfirm( {
					title:       t( 'confirmClearAllTitle', 'Clear all notifications?' ),
					message:     t( 'confirmClearAllMsg', 'This permanently removes all of your notifications. This cannot be undone.' ),
					confirmText: t( 'clearAll', 'Clear all' ),
					destructive: true,
				} );
			} catch ( cancelled ) {
				return;
			}
			yield wcbFetch( state.apiBase + '/notifications', {
				method:  'DELETE',
				headers: { 'X-WP-Nonce': state.nonce },
			} );
			state.bellNotifications = [];
			state.bellUnreadCount   = 0;
		},

		// One page of the candidate's applications plus per-status totals for
		// all of them; `append` adds the next page for Load more.
		*fetchApplications( append = false ) {
			const flag = append ? 'appsLoadingMore' : 'loading';
			state[ flag ] = true;
			state.error   = '';

			try {
				const url = new URL( state.apiBase + '/candidates/' + String( state.candidateId ) + '/applications' );
				url.searchParams.set( 'per_page', '50' );
				url.searchParams.set( 'page', String( append ? state.appsPage + 1 : 1 ) );
				const response = yield wcbFetch( url.toString(), { headers: { 'X-WP-Nonce': state.nonce } } );

				if ( ! response.ok ) {
					state.error = t( 'errLoadApplications', 'Could not load your applications.' );
					return;
				}

				const data = yield response.json();
				const rows = data?.applications ?? [];
				state.applications = append ? [ ...state.applications, ...rows ] : rows;
				state.appsPage     = append ? state.appsPage + 1 : 1;
				state.appsHasMore  = !! data?.has_more;
				state.appsCounts   = data?.counts ?? { total: rows.length, by_status: {} };
				state.appsLoaded   = true;
			} catch {
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			} finally {
				state[ flag ] = false;
			}
		},

		*loadMoreApplications() {
			yield actions.fetchApplications( true );
		},

		toggleAppTimeline() {
			const application = getContext().application;
			application.timelineOpen = ! application.timelineOpen;
		},

		*withdrawApplication() {
			const ctx         = getContext();
			const application = ctx.application;

			try {
				yield window.wcbConfirm( {
					title:       t( 'confirmWithdrawTitle', 'Withdraw this application?' ),
					message:     t( 'confirmWithdrawMsg', 'You can apply again while the job is open.' ),
					confirmText: t( 'withdraw', 'Withdraw' ),
					destructive: true,
				} );
			} catch ( cancelled ) {
				return;
			}

			try {
				const response = yield wcbFetch(
					state.apiBase + '/applications/' + String( application.id ),
					{
						method:  'DELETE',
						headers: { 'X-WP-Nonce': state.nonce },
					}
				);

				if ( ! response.ok ) {
					state.error = t( 'errWithdraw', 'Could not withdraw application. Please try again.' );
					return;
				}

				const data = yield response.json();
				const by = state.appsCounts.by_status;
				by[ application.status ] = Math.max( 0, ( by[ application.status ] || 0 ) - 1 );
				if ( data.withdrawn ) {
					// Kept as Withdrawn: show the server's label, hide the button.
					by.withdrawn = ( by.withdrawn || 0 ) + 1;
					application.status      = data.status;
					application.statusLabel = data.status_label;
					application.canWithdraw = false;
				} else {
					state.appsCounts.total = Math.max( 0, state.appsCounts.total - 1 );
					state.applications = state.applications.filter( function( a ) {
						return a.id !== application.id;
					} );
				}
			} catch {
				state.error = t( 'errConnectionFull', 'Connection error. Please check your network and try again.' );
			}
		},
	},
} );
