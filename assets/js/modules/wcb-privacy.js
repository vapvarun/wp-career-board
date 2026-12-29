/**
 * "Privacy & My Data" panel (both dashboards): data export through WordPress's
 * privacy requests, and "Delete my account" (a warning, then the password or
 * an emailed link, a paused wait, Cancel deletion). Markup: templates/parts/privacy-settings.php.
 */
import { store } from '@wordpress/interactivity';
import { wcbFetch } from '@wcb/fetch';

const { state } = store( 'wcb-privacy', {
	state: {
		get deletionRequested() {
			return 'none' !== state.deletionStatus;
		},
		get deleteButtonHidden() {
			return state.deletionRequested || state.deleteFormOpen;
		},
		get deletionPending() {
			return 'pending' === state.deletionStatus;
		},
		// While the link is out the password starts the wait too, beside Cancel.
		get deleteFormHidden() {
			return ! state.deletionPending && ( ! state.deleteFormOpen || state.deletionRequested );
		},
	},
	actions: {
		*requestExport() {
			if ( state.busy ) {
				return;
			}
			state.busy  = true;
			state.error = '';
			try {
				const response = yield wcbFetch( state.apiBase + '/candidates/me/privacy/export', {
					method:  'POST',
					headers: { 'X-WP-Nonce': state.nonce },
				} );
				if ( response.ok ) {
					state.exportRequested = true;
				} else {
					state.error = state.msgPrivacy;
				}
			} catch {
				state.error = state.msgConnection;
			} finally {
				state.busy = false;
			}
		},
		openDeleteForm() {
			state.deleteFormOpen = true;
			state.deleteError    = '';
		},
		closeDeleteForm() {
			state.deleteFormOpen = false;
			state.deletePassword = '';
			state.deleteError    = '';
		},
		setPassword( event ) {
			state.deletePassword = event.target.value;
		},
		*confirmDeletion( event ) {
			// Submitted from its <form> (so password managers see the fields): stay on the page.
			event?.preventDefault();
			yield* askDeletion( { password: state.deletePassword } );
		},
		// "I don't know my password": the site emails a confirmation link instead.
		*emailDeletionLink() {
			yield* askDeletion( { method: 'email' } );
		},
		// The notice above every dashboard view: reload, so the restored jobs and applications show.
		*cancelFromNotice() {
			yield* cancelDeletion();
			if ( ! state.cancelError && ! state.canCancel ) {
				window.location.reload();
			}
		},
		*cancelDeletion() {
			yield* cancelDeletion();
		},
	},
} );

// POST /account/delete/cancel, for both Cancel buttons.
function* cancelDeletion() {
	if ( state.busy ) {
		return;
	}
	state.busy  = true;
	state.cancelError = '';
	try {
		const response = yield wcbFetch( state.apiBase + '/account/delete/cancel', {
			method:  'POST',
			headers: { 'X-WP-Nonce': state.nonce },
		} );
		const body = yield response.json().catch( () => ( {} ) );
		if ( response.ok ) {
			showDeletion( body );
		} else {
			state.cancelError = ( body && body.message ) || state.msgDeleteCancel;
		}
	} catch {
		state.cancelError = state.msgConnection;
	} finally {
		state.busy = false;
	}
}

// POST /account/delete with the password or { method: 'email' }; the route's words on a refusal.
function* askDeletion( payload ) {
	if ( state.busy ) {
		return;
	}
	state.busy  = true;
	state.deleteError = '';
	try {
		const response = yield wcbFetch( state.apiBase + '/account/delete', {
			method:  'POST',
			headers: { 'X-WP-Nonce': state.nonce, 'Content-Type': 'application/json' },
			body:    JSON.stringify( payload ),
		} );
		const body = yield response.json().catch( () => ( {} ) );
		if ( ! response.ok ) {
			state.deleteError = ( body && body.message ) || state.msgDelete;
			return;
		}
		showDeletion( body );
		state.deleteFormOpen = false;
		state.deletePassword = '';
	} catch {
		state.deleteError = state.msgConnection;
	} finally {
		state.busy = false;
	}
}

// Where the deletion stands, as the route words it.
function showDeletion( body ) {
	state.deletionStatus  = body.status || 'none';
	state.deletionMessage = body.message || '';
	state.canCancel       = !! body.can_cancel;
}
