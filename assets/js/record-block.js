/**
 * Editor side of a block that shows one job or one company: a picker in the
 * sidebar and the real block, or a note on what to choose.
 *
 * @param {Object} options           Block options.
 * @param {string} options.name      Block name.
 * @param {string} options.attribute Attribute holding the post ID.
 * @param {string} options.postType  Post type to choose from.
 * @param {string} options.label     Picker label, also the panel title.
 * @param {string} options.help      What the block shows when nothing is chosen.
 */
window.wcbRecordBlock = function ( options ) {
	var el     = wp.element.createElement;
	var decode = wp.htmlEntities.decodeEntities;

	function option( post ) {
		return { value: post.id, label: decode( post.title.rendered ) || '#' + post.id };
	}

	wp.blocks.registerBlockType( options.name, {
		edit: function ( props ) {
			var id     = props.attributes[ options.attribute ] || 0;
			var typed  = wp.element.useState( '' );
			var search = wp.compose.useDebounce( typed[ 1 ], 300 );
			var meta   = wp.blocks.getBlockType( options.name ) || {};
			var found  = wp.data.useSelect( function ( select ) {
				var core  = select( 'core' );
				// 'view': an editor may not read these posts in the default 'edit' context.
				var one   = { context: 'view', _fields: 'id,title' };
				var query = Object.assign( { per_page: 20, status: 'publish' }, one );
				if ( typed[ 0 ] ) {
					query.search = typed[ 0 ];
				}
				return {
					list:   core.getEntityRecords( 'postType', options.postType, query ) || [],
					chosen: id ? core.getEntityRecord( 'postType', options.postType, id, one ) : null,
				};
			}, [ typed[ 0 ], id ] );

			var choices = found.list.map( option );
			if ( found.chosen && ! found.list.some( function ( post ) { return post.id === id; } ) ) {
				choices.unshift( option( found.chosen ) );
			}

			return el( 'div', wp.blockEditor.useBlockProps(),
				el( wp.blockEditor.InspectorControls, { key: 'inspector' },
					el( wp.components.PanelBody, { title: options.label, initialOpen: true },
						el( wp.components.ComboboxControl, {
							__next40pxDefaultSize: true,
							__nextHasNoMarginBottom: true,
							label: options.label,
							help: options.help,
							value: id || null,
							options: choices,
							onFilterValueChange: search,
							onChange: function ( value ) {
								var next = {};
								next[ options.attribute ] = parseInt( value, 10 ) || 0;
								props.setAttributes( next );
							},
						} )
					)
				),
				el( wp.components.Disabled, { key: 'preview' },
					el( wp.serverSideRender, {
						block: options.name,
						attributes: props.attributes,
						EmptyResponsePlaceholder: function () {
							return el( 'div', { style: { padding: '12px 16px', background: '#f0f6fc', border: '1px dashed #93c5fd', borderRadius: '4px' } },
								el( 'strong', { style: { color: '#1e40af', display: 'block' } }, meta.title ),
								el( 'span', { style: { color: '#475569', fontSize: '12px', marginTop: '4px', display: 'block' } }, options.help )
							);
						},
					} )
				)
			);
		},
	} );
};
