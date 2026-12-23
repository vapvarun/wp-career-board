/**
 * Job form "Skills / Tags" field (templates/parts/job-tag-field.php).
 *
 * The text is the host form's own `state.tags`; the field root's context names
 * that store (`form`) and holds the tags on offer (`tags`). If a search fails,
 * the field is a plain text box.
 *
 * @module @wcb/job-tag-field
 */
import { store, getContext, getElement } from '@wordpress/interactivity';
import { wcbFetch, wcbUrl } from '@wcb/fetch';

const host = () => store( getContext().form ).state;

/**
 * Split the text at its last comma.
 *
 * @param {string} text Typed text.
 * @return {{before: string[], word: string}} The finished tags, and the one being typed.
 */
export function splitTags( text ) {
	const parts = String( text || '' ).split( ',' ).map( ( part ) => part.trim() );
	const word  = parts.pop();
	return { before: parts.filter( Boolean ), word };
}

/**
 * The names to offer: not typed already, and no comma, which would split the tag.
 *
 * @param {string[]} names  Tag names that match.
 * @param {string[]} before Tags typed already.
 * @return {string[]} Names to offer.
 */
export function tagsToOffer( names, before ) {
	const typed = before.map( ( tag ) => tag.toLowerCase() );
	return names.filter( ( name ) => ! name.includes( ',' ) && ! typed.includes( name.toLowerCase() ) );
}

// WordPress stores "R&D" as "R&amp;D" and the route returns it that way.
const plain = ( html ) => new DOMParser().parseFromString( html, 'text/html' ).documentElement.textContent;

let timer  = 0;
let latest = 0;

const { state } = store( 'wcb-job-tag-field', {
	state: {
		get typed() {
			return host().tags || '';
		},
		get hasTags() {
			return getContext().tags.length > 0;
		},
		get found() {
			const { tags } = getContext();
			return tags.length ? state.foundFormat.replace( '%s', () => tags.join( ', ' ) ) : '';
		},
	},
	actions: {
		type( event ) {
			const context = getContext();
			host().tags   = event.target.value;

			const { before, word } = splitTags( event.target.value );
			const request          = ++latest; // An older answer never replaces a newer one.
			clearTimeout( timer );
			if ( word.length < 2 ) {
				context.tags = [];
				return;
			}
			timer = setTimeout( async () => {
				let names = [];
				try {
					const response = await wcbFetch(
						wcbUrl( state.url, { search: word, per_page: 8, orderby: 'count', order: 'desc', _fields: 'name' } ),
						{ headers: { 'X-WP-Nonce': state.nonce } }
					);
					names = response.ok ? ( await response.json() ).map( ( term ) => plain( term.name ) ) : [];
				} catch {
					// wcb-allow-silent: no suggestions; the box still takes any tag.
				}
				if ( request === latest ) {
					context.tags = tagsToOffer( names, before );
				}
			}, 250 );
		},
		pick() {
			const context = getContext();
			const input   = getElement().ref.closest( '.wcb-form-field' ).querySelector( 'input' );
			host().tags   = [ ...splitTags( host().tags ).before, context.tag ].join( ', ' ) + ', ';
			context.tags  = [];
			input.focus(); // The pressed button is gone, so the keyboard goes back to the box.
		},
	},
} );
