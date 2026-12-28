/**
 * "Privacy & My Data" panel (both dashboards): data export through WordPress's
 * privacy requests, and "Delete my account" (email confirmation, a paused
 * wait, Cancel deletion). Markup: templates/parts/privacy-settings.php.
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
		get deleteFormHidden() {
			return ! state.deleteFormOpen || state.deletionRequested;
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
			state.error          = '';
		},
		closeDeleteForm() {
			state.deleteFormOpen = false;
			state.deletePassword = '';
			state.deleteConfirm  = '';
			state.error          = '';
		},
		setPassword( event ) {
			state.deletePassword = event.target.value;
		},
		setConfirm( event ) {
			state.deleteConfirm = event.target.value;
		},
		*confirmDeletion( event ) {
			// Submitted from its <form> (so password managers see the fields): stay on the page.
			event?.preventDefault();
			if ( state.busy ) {
				return;
			}
			state.busy  = true;
			state.error = '';
			try {
				const response = yield wcbFetch( state.apiBase + '/account/delete', {
					method:  'POST',
					headers: { 'X-WP-Nonce': state.nonce, 'Content-Type': 'application/json' },
					body:    JSON.stringify( { password: state.deletePassword, confirm: state.deleteConfirm } ),
				} );
				const body = yield response.json().catch( () => ( {} ) );
				if ( ! response.ok ) {
					// The route tells a wrong password from a missing confirmation.
					state.error = ( body && body.message ) || state.msgDelete;
					return;
				}
				showDeletion( body );
				state.deleteFormOpen = false;
				state.deletePassword = '';
				state.deleteConfirm  = '';
			} catch {
				state.error = state.msgConnection;
			} finally {
				state.busy = false;
			}
		},
		*cancelDeletion() {
			if ( state.busy ) {
				return;
			}
			state.busy  = true;
			state.error = '';
			try {
				const response = yield wcbFetch( state.apiBase + '/account/delete/cancel', {
					method:  'POST',
					headers: { 'X-WP-Nonce': state.nonce },
				} );
				const body = yield response.json().catch( () => ( {} ) );
				if ( response.ok ) {
					showDeletion( body );
				} else {
					state.error = ( body && body.message ) || state.msgDeleteCancel;
				}
			} catch {
				state.error = state.msgConnection;
			} finally {
				state.busy = false;
			}
		},
	},
} );

// Where the deletion stands, as the route words it.
function showDeletion( body ) {
	state.deletionStatus  = body.status || 'none';
	state.deletionMessage = body.message || '';
	state.canCancel       = !! body.can_cancel;
}
