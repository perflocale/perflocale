/**
 * PerfLocale - the "Do not translate" marker's contract in the block editor.
 *
 * A marked block keeps `perflocaleSkipTranslation` in its comment and `data-perflocale-skip="1"` in its markup. An editor
 * that does not know both reads the block as invalid, or rewrites it on save. So this script loads in every block editor,
 * for every user, whether the Translate toolbar loads or not.
 *
 * @package PerfLocale
 */

/* global wp */
( function () {
	'use strict';

	if ( ! window.wp || ! wp.hooks ) {
		return;
	}

	var ATTRIBUTE = 'perflocaleSkipTranslation';

	// Text blocks that take the marker whatever their schema says.
	var TEXT_BLOCKS = [
		'core/paragraph', 'core/heading', 'core/list-item',
		'core/quote', 'core/pullquote', 'core/button',
		'core/preformatted', 'core/verse', 'core/code',
		// Only the `summary` attribute: the body is inner blocks with their own types.
		'core/details'
	];

	// Their schema had a text attribute in older WordPress versions (6.4 to 6.7), so posts hold them marked.
	var MARKED_BEFORE = [ 'core/group', 'core/cover', 'core/navigation' ];

	var IGNORED = /^(class|className|anchor|id|url|href|src|target|rel|tagName|level|align|orientation|direction|mode|style|color|backgroundColor|fontSize|fontFamily|borderRadius|borderColor|width|height|gap)$/i;

	// Text a visitor reads although it is stored in an HTML attribute; every other such attribute is a URL, class or id.
	var READ_ATTRIBUTES = /^(alt|title|placeholder|ariaLabel|aria-label|description|summary|tooltip)$/i;

	/**
	 * The attributes of a block type's schema that hold translatable text: rich text, HTML content, and the attributes of
	 * READ_ATTRIBUTES. A stored string without a source is configuration and is left out.
	 *
	 * @param {Object} attributes Attribute schema (`name -> definition`).
	 * @return {string[]} Attribute names.
	 */
	function textAttributes( attributes ) {
		return Object.keys( attributes && typeof attributes === 'object' ? attributes : {} ).filter( function ( name ) {
			var def = attributes[ name ];

			if ( IGNORED.test( name ) || ! def || typeof def !== 'object' ) {
				return false;
			}

			return def.type === 'rich-text' || ( def.type === 'string' && (
				[ 'html', 'rich-text', 'children' ].indexOf( def.source ) !== -1 ||
				( def.source === 'attribute' && READ_ATTRIBUTES.test( name ) )
			) );
		} );
	}

	// The filter runs while the type registers, so its schema comes from the settings.
	wp.hooks.addFilter( 'blocks.registerBlockType', 'perflocale/register-skip-attribute', function ( settings, name ) {
		if ( TEXT_BLOCKS.concat( MARKED_BEFORE ).indexOf( name ) === -1 && ! textAttributes( settings && settings.attributes ).length ) {
			return settings;
		}

		var marker = {};
		// No default: an unmarked block then sends nothing to a server-side preview, which refuses an unknown attribute.
		marker[ ATTRIBUTE ] = { type: 'boolean' };
		settings.attributes = Object.assign( {}, settings.attributes, marker );

		return settings;
	} );

	// Only a type registered above can hold the attribute.
	wp.hooks.addFilter( 'blocks.getSaveContent.extraProps', 'perflocale/emit-skip-data-attr', function ( extraProps, blockType, attributes ) {
		if ( attributes && attributes[ ATTRIBUTE ] === true ) {
			extraProps[ 'data-perflocale-skip' ] = '1';
		}

		return extraProps;
	} );

	// For block-toolbar.js.
	window.perflocaleBlockMarker = {
		ATTRIBUTE: ATTRIBUTE,
		TEXT_BLOCKS: TEXT_BLOCKS,
		textAttributes: textAttributes
	};
}() );
