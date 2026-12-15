/**
 * Keeps the panels of a conversation's sidebar, like Previous Conversations, closed once the agent closed them, in
 * other conversations and after a reload, until they open them again; the browser remembers which, and the module's
 * script in the page's head hides them before the page shows.
 *
 * Only where the sidebar is next to the conversation, wider than 1100px: narrower, core shows the panels the other
 * way around.
 *
 * @param {jQuery} $ jQuery.
 */
( function ( $ ) {
	/**
	 * Where the browser remembers the closed panels' names, as WPOrgSiteServiceProvider::PANELS_KEY.
	 *
	 * @type {string}
	 */
	const KEY = 'wporgsite.panels';

	/**
	 * A panel's name: the class its toggles name it by, like collapse-conv-prev.
	 *
	 * @type {RegExp}
	 */
	const NAME = /^collapse-[\w-]+$/;

	const wide = window.matchMedia( '(min-width: 1101px)' );

	/**
	 * Gets the names of the panels the agent closed.
	 *
	 * @return {string[]} Their names.
	 */
	function closed() {
		try {
			const names = JSON.parse( window.localStorage.getItem( KEY ) );

			return Array.isArray( names ) ? names : [];
		} catch {
			return [];
		}
	}

	/**
	 * Gets a panel's name.
	 *
	 * @param {Element} panel Panel.
	 * @return {string} Its name, or an empty string.
	 */
	function nameOf( panel ) {
		return (
			[ ...panel.classList ].find( ( name ) => NAME.test( name ) ) || ''
		);
	}

	const PANELS = '.conv-sidebar-block .panel-collapse';

	/**
	 * Marks a panel's toggles, which Bootstrap only does for toggles naming a panel by its ID.
	 *
	 * @param {string}  name Panel's name.
	 * @param {boolean} open Whether it's open.
	 */
	function markToggles( name, open ) {
		$( '[data-toggle="collapse"][href=".' + name + '"]' )
			.toggleClass( 'collapsed', ! open )
			.attr( 'aria-expanded', String( open ) );
	}

	/**
	 * Closes the open panels the agent closed before.
	 */
	function closeSaved() {
		if ( ! wide.matches ) {
			return;
		}

		const names = closed();

		$( PANELS + '.in' ).each( function () {
			const name = nameOf( this );

			if ( name && names.includes( name ) ) {
				$( this ).removeClass( 'in' ).attr( 'aria-expanded', 'false' );
				markToggles( name, false );
			}
		} );
	}

	closeSaved();

	// Bootstrap's state matches what shows now.
	$( '#wporgsite-panels' ).remove();

	// Some sidebars load later, like a new conversation's customer's, once the recipient is chosen.
	$( document ).ajaxComplete( closeSaved );

	$( document ).on(
		'shown.bs.collapse hidden.bs.collapse',
		PANELS,
		function ( event ) {
			const name = nameOf( this );

			if ( event.target !== this || ! name || ! wide.matches ) {
				return;
			}

			const open = 'shown' === event.type;
			const names = closed().filter( ( other ) => other !== name );

			if ( ! open ) {
				names.push( name );
			}

			markToggles( name, open );

			try {
				window.localStorage.setItem( KEY, JSON.stringify( names ) );
			} catch {}
		}
	);
} )( jQuery );
