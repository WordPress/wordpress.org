/**
 * Collects the download URLs of the plugins that the agent has open, in the order they opened them, for the header's
 * buttons that copy them, to review the plugins in bulk with a local tool.
 *
 * Each page keeps its plugin's URL in the browser's storage, under a key of its own, so that pages opening at once
 * don't write over each other's, and removes it as it closes. It also holds a lock of the same name for as long as it's
 * open, which the browser lets go of however the page ends, even when it crashes, or closes without saying so: URLs
 * whose page doesn't hold its lock anymore are left out, and removed. Pages the worklists' Open buttons opened go in
 * the order they were opened, which their URL tells; the others, like the ones opened by hand, in the order they
 * loaded.
 *
 * The plugin's status tells whose buttons its URL goes to: Reviews', for plugins in review, new or pending, and Cases',
 * for the others, like published, closed, or disabled ones. Approved plugins wait for their author to release them,
 * and rejected ones have no ZIP, so theirs go to neither.
 *
 * Each has a button for each group: the pages the worklists' +1 and +2 opened, the next groups of conversations, go
 * apart, so they can be reviewed in parallel; the other pages go with the Open buttons' own.
 *
 * Clicking an Open button also copies the URLs of the conversations it opens, once all their pages know theirs, or were
 * closed: like the header's, it leaves closed pages' out. Pages it opened keep an empty URL when they find they have
 * none, so it doesn't wait for them; the header leaves those out.
 *
 * The sidebar's Plugins & Themes panel gets a button next to each plugin's download link, which adds its URL, or
 * removes it when it's there: a release's ZIP to Cases, and an upload to Reviews, after the others of the page's group.
 * Added URLs stay until they're removed: no page holds them.
 *
 * @param {jQuery} $ jQuery.
 */
( function ( $ ) {
	/**
	 * What the keys of the pages' URLs start with, in the browser's storage; their locks are named the same.
	 *
	 * @type {string}
	 */
	const PREFIX = 'wporgpluginreview.download.';

	/**
	 * What the keys of the URLs added from the sidebar start with, followed by the URL, so each is there once.
	 *
	 * @type {string}
	 */
	const ADDED = PREFIX + 'added.';

	/**
	 * What the keys of the conversations' places in the order start with, in the tab's storage, followed by their path,
	 * so a page keeps its place when it's reloaded.
	 *
	 * @type {string}
	 */
	const PLACES = 'wporgpluginreview.download-place.';

	/**
	 * The parameters the worklists' Open buttons add to the conversations they open, as review.js's OPEN_PARAMS.
	 *
	 * @type {Object<string, string>}
	 */
	const OPEN_PARAMS = {
		batch: 'wporg_open_batch',
		order: 'wporg_open_order',
		group: 'wporg_open_group',
	};

	/**
	 * How many groups the URLs go in: the Open buttons' own, 0, and the ones their +1 and +2 opened, as OpenOrder's
	 * GROUPS.
	 *
	 * @type {number}
	 */
	const GROUPS = 3;

	/**
	 * The kinds of plugins whose URLs are copied apart, as Worklist's keys: the ones in review first, which URLs kept
	 * before there were kinds all are, and the others.
	 *
	 * @type {string[]}
	 */
	const KINDS = [ 'reviews', 'cases' ];

	/**
	 * The statuses of the plugins in review.
	 *
	 * @type {string[]}
	 */
	const REVIEW_STATUSES = [ 'new', 'pending' ];

	/**
	 * The statuses of the plugins whose URLs are left out: approved, not released yet, and rejected.
	 *
	 * @type {string[]}
	 */
	const IGNORED_STATUSES = [ 'approved', 'rejected' ];

	/**
	 * How long a click on an Open button waits for the pages it opened to know their URLs before it copies the ones
	 * that do, in milliseconds: a little longer than the Plugin Review panel takes to ask WordPress.org three more times
	 * when it was refused, as review.js's RETRY.
	 *
	 * @type {number}
	 */
	const WAIT_FOR = 160000;

	/**
	 * How often that click checks for them, besides when other pages change them, in milliseconds.
	 *
	 * @type {number}
	 */
	const WAIT_EVERY = 1000;

	/**
	 * How long "Copied" shows, in milliseconds.
	 *
	 * @type {number}
	 */
	const COPIED_FOR = 1200;

	/**
	 * How often a visible page checks for pages that closed without saying so, in milliseconds.
	 *
	 * @type {number}
	 */
	const CHECK_EVERY = 5000;

	/**
	 * How long a page waits for other pages' changes to settle before it shows them, in milliseconds, so that many
	 * pages opening at once don't each refresh for every other.
	 *
	 * @type {number}
	 */
	const SETTLE_FOR = 250;

	/**
	 * This page's key, different for every page that opens, even of the same conversation.
	 *
	 * @type {string}
	 */
	const PAGE_KEY =
		PREFIX +
		Date.now().toString( 36 ) +
		Math.random().toString( 36 ).slice( 2 );

	/**
	 * This page's URL and place, once its plugin is known.
	 *
	 * @type {Object|null}
	 */
	let entry = null;

	/**
	 * Whether this page holds its lock.
	 *
	 * @type {boolean}
	 */
	let locked = false;

	/**
	 * The URLs the header shows, by kind and group, as bucket() names them, which are the ones it copies.
	 *
	 * @type {Object<string, string[]>}
	 */
	let shown = {};

	/**
	 * Until when the header says a kind and group's were copied, as a time in milliseconds, as bucket() names them.
	 *
	 * @type {Object<string, number>}
	 */
	const copiedUntil = {};

	/**
	 * The refresh waiting for other pages' changes to settle.
	 *
	 * @type {number}
	 */
	let settling = 0;

	/**
	 * One of the browser's storages, if the page may use it.
	 *
	 * @param {string} name localStorage or sessionStorage.
	 * @return {Storage|null} Storage.
	 */
	function storage( name ) {
		try {
			return window[ name ] || null;
		} catch {
			return null;
		}
	}

	/**
	 * The browser's locks, which only secure pages have.
	 *
	 * @return {LockManager|null} Locks.
	 */
	function locks() {
		const manager = window.navigator.locks;

		return manager && manager.request && manager.query ? manager : null;
	}

	/**
	 * A group, as a URL or the storage gives it: one of the next groups, or else 0, the Open buttons' own.
	 *
	 * @param {string|number|null|undefined} value Value.
	 * @return {number} Group.
	 */
	function toGroup( value ) {
		const group = Number( value );

		return Number.isInteger( group ) && group > 0 && group < GROUPS
			? group
			: 0;
	}

	/**
	 * A kind, as the storage or the header gives it: one of KINDS, or else the first, the plugins in review.
	 *
	 * @param {string|null|undefined} value Value.
	 * @return {string} Kind.
	 */
	function toKind( value ) {
		return KINDS.includes( value ) ? value : KINDS[ 0 ];
	}

	/**
	 * The kind of a plugin, by its status.
	 *
	 * @param {string} status The plugin's status on WordPress.org.
	 * @return {string|null} Kind; null if its URL is left out.
	 */
	function kindOfStatus( status ) {
		if ( IGNORED_STATUSES.includes( status ) ) {
			return null;
		}

		return REVIEW_STATUSES.includes( status ) ? 'reviews' : 'cases';
	}

	/**
	 * The kind of a plugin, by its download URL, for the sidebar's, which don't come with a status: a release's ZIP is
	 * a case's, and an upload a review's.
	 *
	 * @param {string} url URL.
	 * @return {string} Kind.
	 */
	function kindOfUrl( url ) {
		try {
			const host = new URL( String( url ) ).hostname;

			return 'downloads.wordpress.org' === host ? 'cases' : 'reviews';
		} catch {
			return 'reviews';
		}
	}

	/**
	 * The kind of a kept URL: its own, or, for one kept before there were kinds, what its URL says when the sidebar
	 * added it; a page's was one in review, as only those were kept then.
	 *
	 * @param {Object} item Entry.
	 * @return {string} Kind.
	 */
	function kindOf( item ) {
		if ( KINDS.includes( item.kind ) ) {
			return item.kind;
		}

		return item.added ? kindOfUrl( item.url ) : toKind( item.kind );
	}

	/**
	 * What the URLs of a kind and group are kept under, in shown and copiedUntil.
	 *
	 * @param {string|null|undefined}        kind  Kind.
	 * @param {string|number|null|undefined} group Group.
	 * @return {string} Name.
	 */
	function bucket( kind, group ) {
		return toKind( kind ) + ':' + toGroup( group );
	}

	/**
	 * Where this page goes in the order: when the Open button that opened it was clicked, in which position, and in
	 * which group, or else when it loaded; first time this conversation loaded in this tab, so a reload keeps its
	 * place.
	 *
	 * @return {Object} Batch, a time in milliseconds, order in it, 0 for pages that weren't opened together, and group.
	 */
	function place() {
		const params = new URLSearchParams( window.location.search );
		const batch = Number( params.get( OPEN_PARAMS.batch ) );
		const order = Number( params.get( OPEN_PARAMS.order ) );
		const group = toGroup( params.get( OPEN_PARAMS.group ) );
		const session = storage( 'sessionStorage' );
		const key = PLACES + window.location.pathname;

		let found = batch > 0 && order > 0 ? { batch, order, group } : null;
		if ( ! found && session ) {
			try {
				found = JSON.parse( session.getItem( key ) || 'null' );
			} catch {
				found = null;
			}
		}
		if ( ! found || ! ( Number( found.batch ) > 0 ) ) {
			found = { batch: Date.now(), order: 0, group: 0 };
		}

		try {
			session.setItem( key, JSON.stringify( found ) );
		} catch {
			// Then a reload puts it last.
		}

		return {
			batch: Number( found.batch ),
			order: Number( found.order ),
			group: toGroup( found.group ),
		};
	}

	/**
	 * The pages' URLs and places, as kept; empty for the pages an Open button opened that have none.
	 *
	 * @return {Object[]} Each with its key.
	 */
	function entries() {
		const local = storage( 'localStorage' );
		const found = [];
		if ( ! local ) {
			return found;
		}

		for ( let i = 0; i < local.length; i++ ) {
			const key = local.key( i );
			if ( ! key || ! key.startsWith( PREFIX ) ) {
				continue;
			}

			try {
				const item = JSON.parse( local.getItem( key ) || 'null' );
				if ( item && 'string' === typeof item.url ) {
					found.push( { ...item, key } );
				}
			} catch {
				// Not one of ours.
			}
		}

		return found;
	}

	/**
	 * The ones whose page is still open, removing the others.
	 *
	 * @param {Object[]} found Entries.
	 * @return {Promise<Object[]>} Entries.
	 */
	function open( found ) {
		const manager = locks();
		if ( ! manager ) {
			return Promise.resolve( found );
		}

		return manager
			.query()
			.then( ( state ) => {
				const held = new Set(
					( state.held || [] ).map( ( lock ) => lock.name )
				);
				const local = storage( 'localStorage' );

				return found.filter( ( item ) => {
					if ( item.added || item.unlocked || held.has( item.key ) ) {
						return true;
					}
					if ( local ) {
						local.removeItem( item.key );
					}
					return false;
				} );
			} )
			.catch( () => found );
	}

	/**
	 * What a group's Copy button says in full, for its title and screen readers: how many URLs it copies, of which
	 * kind, and which group, for the next ones.
	 *
	 * @param {jQuery} $button Button.
	 * @param {number} count   How many.
	 * @return {string} Label.
	 */
	function copyLabel( $button, count ) {
		return String(
			$button.attr( 1 === count ? 'data-one' : 'data-many' ) || ''
		).replace( ':count', String( count ) );
	}

	/**
	 * Updates the header's buttons: each kind's shown once it has URLs, with a button for each of its groups that has,
	 * which says how many, and the one that forgets them once any has.
	 */
	function refresh() {
		const $items = $( '.wporg-downloads' );
		if ( ! $items.length ) {
			return;
		}

		open( entries() ).then( ( found ) => {
			found.sort(
				( a, b ) =>
					Number( a.batch ) - Number( b.batch ) ||
					Number( a.order ) - Number( b.order ) ||
					Number( a.at ) - Number( b.at )
			);

			// Without the empty ones of the pages that have none.
			const sorted = {};
			found
				.filter( ( item ) => item.url )
				.forEach( ( item ) => {
					const name = bucket( kindOf( item ), item.group );
					( sorted[ name ] = sorted[ name ] || [] ).push( item.url );
				} );
			shown = {};
			Object.keys( sorted ).forEach( ( name ) => {
				shown[ name ] = [ ...new Set( sorted[ name ] ) ];
			} );

			const strings = $items.first().data( 'strings' ) || {};
			$items.filter( '[data-kind]' ).each( function () {
				const $item = $( this );
				let any = false;

				$item.find( '.wporg-downloads-copy' ).each( function () {
					const $button = $( this );
					const name = bucket(
						$item.attr( 'data-kind' ),
						$button.attr( 'data-group' )
					);
					const count = ( shown[ name ] || [] ).length;
					const label = copyLabel( $button, count );
					const text = String( $button.attr( 'data-text' ) || '' );
					any = any || count > 0;

					$button
						.toggleClass( 'hidden', ! count )
						.attr( { title: label, 'aria-label': label } )
						.text(
							Date.now() < ( copiedUntil[ name ] || 0 )
								? String( strings.copied || '' )
								: text.replace( ':count', String( count ) )
						);
				} );

				$item.toggleClass( 'hidden', ! any );
			} );
			$items
				.not( '[data-kind]' )
				.toggleClass(
					'hidden',
					! Object.values( shown ).some( ( urls ) => urls.length )
				);
			updateToggles();
		} );
	}

	/**
	 * URLs as the local tool reads them: in quotes, separated by pipes.
	 *
	 * @param {string[]} urls URLs.
	 * @return {string} Text.
	 */
	function quoted( urls ) {
		return '"' + urls.join( '|' ) + '"';
	}

	/**
	 * A URL as the browser writes it, to compare it with others.
	 *
	 * @param {string} url URL.
	 * @return {string} URL.
	 */
	function normalize( url ) {
		try {
			return new URL( String( url ) ).href;
		} catch {
			return String( url );
		}
	}

	/**
	 * Whether a URL is a plugin's ZIP: a release, or an upload for review.
	 *
	 * @param {string} url URL.
	 * @return {boolean} Whether it is.
	 */
	function isPluginZip( url ) {
		try {
			const parsed = new URL( String( url ) );

			return (
				( 'downloads.wordpress.org' === parsed.hostname &&
					parsed.pathname.startsWith( '/plugin/' ) ) ||
				( 'wordpress.org' === parsed.hostname &&
					parsed.pathname.startsWith( '/plugins/' ) )
			);
		} catch {
			return false;
		}
	}

	/**
	 * Shows on each of the sidebar's buttons whether its URL is in the list: a minus to remove it, or a plus to add it.
	 */
	function updateToggles() {
		const strings = $( '.wporg-downloads' ).first().data( 'strings' ) || {};
		const listed = new Set(
			Object.values( shown ).flat().map( normalize )
		);

		$( '.wporg-downloads-toggle' ).each( function () {
			const $toggle = $( this );
			const there = listed.has( normalize( $toggle.attr( 'data-url' ) ) );
			const label = String(
				( there ? strings.remove : strings.add ) || ''
			);

			$toggle
				.attr( {
					'aria-pressed': String( there ),
					title: label,
					'aria-label': label,
				} )
				.find( '.glyphicon' )
				.toggleClass( 'glyphicon-minus', there )
				.toggleClass( 'glyphicon-plus', ! there );
		} );
	}

	/**
	 * Adds a URL from the sidebar, after the others of its kind in this page's group.
	 *
	 * @param {string} url URL.
	 */
	function add( url ) {
		const local = storage( 'localStorage' );
		if ( ! local ) {
			return;
		}

		try {
			local.setItem(
				ADDED + url,
				JSON.stringify( {
					url,
					kind: kindOfUrl( url ),
					batch: Date.now(),
					order: 0,
					group: place().group,
					at: Date.now(),
					added: true,
				} )
			);
		} catch {
			// Then it isn't in the list.
		}
	}

	/**
	 * Removes a URL, however it got in the list: added, or kept by a page, this one's or another's, which won't put it
	 * back until it loads again.
	 *
	 * @param {string} url URL.
	 */
	function remove( url ) {
		const local = storage( 'localStorage' );
		if ( ! local ) {
			return;
		}

		const removing = normalize( url );
		entries()
			.filter( ( item ) => normalize( item.url ) === removing )
			.forEach( ( item ) => local.removeItem( item.key ) );
	}

	/**
	 * Keeps this page's URL, while it holds its lock, or, if it can't get one, until it closes.
	 */
	function keep() {
		const local = storage( 'localStorage' );
		const store = ( held ) => {
			if ( entry && local ) {
				try {
					local.setItem(
						PAGE_KEY,
						JSON.stringify(
							held ? entry : { ...entry, unlocked: true }
						)
					);
				} catch {
					// Then it isn't in the list.
				}
			}
			refresh();
		};
		const manager = locks();

		if ( ! manager || locked ) {
			store( locked );
			return;
		}

		// Held until the page ends: the promise never settles.
		manager
			.request( PAGE_KEY, () => {
				locked = true;
				store( true );
				return new Promise( () => {} );
			} )
			.catch( () => store( false ) );
	}

	/**
	 * Keeps this page's plugin's URL, with its place; an empty one for a page an Open button opened whose plugin has
	 * none, or that has no plugin, so the page that opened it knows not to wait for it.
	 *
	 * @param {string}      url  URL; empty if there's none.
	 * @param {string|null} kind Kind; null without a URL.
	 */
	function settle( url, kind ) {
		const where = place();
		if ( ! url && ! where.order ) {
			return;
		}

		entry = { url, kind, ...where, at: Date.now() };
		keep();
	}

	/**
	 * Whether a window was closed.
	 *
	 * @param {Window|null} tab Window.
	 * @return {boolean} Whether it was.
	 */
	function isClosed( tab ) {
		try {
			return ! tab || true === tab.closed;
		} catch {
			return false;
		}
	}

	/**
	 * The URLs of the pages an Open button opened, once each has kept its own, or an empty one, or was closed, or once
	 * WAIT_FOR passed: the ones still kept then, of the pages still open, as the header's.
	 *
	 * @param {number}   batch  When the button was clicked, as the pages' place says.
	 * @param {Object[]} opened The pages that opened, each with its position, order, and window, tab; the browser may
	 *                          have blocked the others.
	 * @return {Promise<string[]>} URLs, in the order they were opened, each once.
	 */
	function batchUrls( batch, opened ) {
		const orders = opened.map( ( page ) => Number( page.order ) );
		const ours = ( found ) =>
			found.filter(
				( item ) =>
					Number( item.batch ) === batch &&
					orders.includes( Number( item.order ) )
			);

		return new Promise( ( resolve ) => {
			const started = Date.now();
			let timer = 0;
			let finished = false;

			const finish = () => {
				if ( finished ) {
					return;
				}
				finished = true;
				clearInterval( timer );
				window.removeEventListener( 'storage', check );

				open( entries() ).then( ( found ) => {
					const urls = ours( found )
						.sort(
							( a, b ) => Number( a.order ) - Number( b.order )
						)
						.map( ( item ) => item.url )
						.filter( Boolean );

					resolve( [ ...new Set( urls ) ] );
				} );
			};

			function check() {
				const kept = new Set(
					ours( entries() ).map( ( item ) => Number( item.order ) )
				);
				const waiting = opened.filter(
					( page ) =>
						! kept.has( Number( page.order ) ) &&
						! isClosed( page.tab )
				);

				if ( ! waiting.length ) {
					finish();
				}
			}

			timer = setInterval( () => {
				if ( Date.now() - started >= WAIT_FOR ) {
					finish();
				} else {
					check();
				}
			}, WAIT_EVERY );
			window.addEventListener( 'storage', check );
			check();
		} );
	}

	/**
	 * Removes this page's URL, as it closes.
	 */
	function forget() {
		const local = storage( 'localStorage' );
		if ( local ) {
			local.removeItem( PAGE_KEY );
		}
	}

	// The Plugin Review panel tells the plugin once WordPress.org did, which may take a while; null if there's none.
	$( document ).on( 'wporgpluginreview:plugin', ( event, plugin ) => {
		const kind = plugin ? kindOfStatus( String( plugin.status ) ) : null;

		if ( kind && plugin.download_url ) {
			settle( String( plugin.download_url ), kind );
		} else {
			settle( '', null );
		}
	} );

	/*
	 * A click on a worklist's Open button, which review.js tells before it opens the conversations, while the page
	 * still has the focus the clipboard needs: copies their URLs once their pages know them. The browser holds the
	 * copy until then.
	 */
	$( document ).on( 'wporgpluginreview:opening', ( event, opening ) => {
		const clipboard = window.navigator.clipboard;
		if (
			! opening ||
			! clipboard ||
			! clipboard.write ||
			! window.ClipboardItem
		) {
			return;
		}

		// With no URLs, the copy fails, and the clipboard stays as it was.
		const text = Promise.resolve( opening.opened )
			.then( ( opened ) =>
				batchUrls( Number( opening.batch ), opened || [] )
			)
			.then( ( urls ) =>
				urls.length
					? new Blob( [ quoted( urls ) ], { type: 'text/plain' } )
					: Promise.reject( new Error( 'No URLs' ) )
			);

		clipboard
			.write( [ new window.ClipboardItem( { 'text/plain': text } ) ] )
			.catch( () => {} );
	} );

	// Closing the page, or leaving it, removes its URL; coming back to it, as with the Back button, puts it back.
	window.addEventListener( 'pagehide', forget );
	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted && entry ) {
			keep();
		}
	} );

	// Other tabs' changes.
	window.addEventListener( 'storage', ( event ) => {
		if ( null === event.key || String( event.key ).startsWith( PREFIX ) ) {
			clearTimeout( settling );
			settling = setTimeout( refresh, SETTLE_FOR );
		}
	} );

	// Copies a kind and group's in quotes, separated by pipes, as the local tool reads them.
	$( document ).on( 'click', '.wporg-downloads-copy', ( event ) => {
		event.preventDefault();

		const $button = $( event.currentTarget );
		const name = bucket(
			$button.closest( '.wporg-downloads' ).attr( 'data-kind' ),
			$button.attr( 'data-group' )
		);
		const urls = shown[ name ] || [];
		const clipboard = window.navigator.clipboard;
		if ( ! clipboard || ! urls.length ) {
			return;
		}

		clipboard
			.writeText( quoted( urls ) )
			.then( () => {
				copiedUntil[ name ] = Date.now() + COPIED_FOR;
				refresh();
				setTimeout( refresh, COPIED_FOR );
			} )
			.catch( () => {} );
	} );

	// The sidebar's Plugins & Themes panel: a button after each plugin's download link, for the agents with the header's.
	$( document ).on( 'wporgsidebar:panel', ( event ) => {
		if ( ! $( '.wporg-downloads' ).length ) {
			return;
		}

		$( event.target )
			.find( '.wporg-sidebar-item-actions a' )
			.filter( function () {
				return (
					$( this ).find( '.glyphicon-download-alt' ).length > 0 &&
					isPluginZip( this.href )
				);
			} )
			.after( function () {
				return $(
					'<button type="button" class="wporg-downloads-toggle">'
				)
					.attr( 'data-url', this.href )
					.append( '<i class="glyphicon glyphicon-plus"></i>' );
			} );

		updateToggles();
	} );

	// Adds the plugin's URL, or removes it if it's there.
	$( document ).on( 'click', '.wporg-downloads-toggle', function ( event ) {
		event.preventDefault();

		const url = String( $( this ).attr( 'data-url' ) );
		if ( 'true' === $( this ).attr( 'aria-pressed' ) ) {
			remove( url );
		} else {
			add( url );
		}
		refresh();
	} );

	// Forgets them all, the open pages' too.
	$( document ).on( 'click', '.wporg-downloads-clear', ( event ) => {
		event.preventDefault();

		const local = storage( 'localStorage' );
		if ( local ) {
			Object.keys( local )
				.filter( ( key ) => key.startsWith( PREFIX ) )
				.forEach( ( key ) => local.removeItem( key ) );
		}
		refresh();
	} );

	$( () => {
		if ( ! $( '.wporg-downloads' ).length ) {
			return;
		}

		// A conversation an Open button opened that has no Plugin Review panel has no plugin to tell.
		const params = new URLSearchParams( window.location.search );
		if (
			params.has( OPEN_PARAMS.batch ) &&
			! $( '.wporg-review' ).length
		) {
			settle( '', null );
		}

		refresh();
		setInterval( () => {
			if ( 'visible' === document.visibilityState ) {
				refresh();
			}
		}, CHECK_EVERY );
		document.addEventListener( 'visibilitychange', refresh );
	} );
} )( jQuery );
