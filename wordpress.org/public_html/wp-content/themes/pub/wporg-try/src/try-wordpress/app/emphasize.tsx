import { createInterpolateElement } from '@wordpress/element';

/**
 * A heading whose last word or two are set in italic: turns the `<em>` in a translated
 * string into the element, so translators can move the emphasis to where it belongs.
 */
export function emphasize( text: string ) {
	return createInterpolateElement( text, { em: <em /> } );
}
