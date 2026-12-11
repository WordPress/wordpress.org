/**
 * The editors' Inline code button, links from pasted URLs, and pasted text without backgrounds.
 *
 * The button, after Underline in the reply and note editors' toolbar and in every editor that takes its toolbar from
 * them, marks the selected text as code, in a `<code>` element, or takes the mark off text that's all code already.
 * With nothing selected, it takes it off the code the caret is in.
 *
 * Pasting a URL over selected text links the text, in every editor, like Gutenberg and GitHub do, rather than
 * replacing it with the URL. Pasting with Cmd/Ctrl+Shift+V pastes the URL as it is.
 *
 * Pasted rich text, in every editor, leaves its backgrounds behind, like the yellow or blue of the thread it was copied
 * from, which the browser copies with it; the rest of its formatting stays.
 *
 * Cmd/Ctrl+Enter, which core sends with, doesn't add a horizontal rule first, as Summernote's own shortcut does.
 *
 * @param {jQuery} $ jQuery.
 */
( function ( $ ) {
	/**
	 * The button's name in Summernote's toolbars.
	 *
	 * @type {string}
	 */
	const BUTTON = 'wporgsitecode';

	/**
	 * Elements that start a line of their own, which an inline element like `<code>` can't hold.
	 *
	 * @type {Set<string>}
	 */
	const BLOCKS = new Set( [
		'ADDRESS',
		'BLOCKQUOTE',
		'CENTER',
		'DD',
		'DIV',
		'DL',
		'DT',
		'H1',
		'H2',
		'H3',
		'H4',
		'H5',
		'H6',
		'HR',
		'LI',
		'OL',
		'P',
		'PRE',
		'TABLE',
		'TBODY',
		'TD',
		'TFOOT',
		'TH',
		'THEAD',
		'TR',
		'UL',
	] );

	/**
	 * Whether text is only spaces, including the zero-width ones editors leave behind.
	 *
	 * @param {string} text Text.
	 * @return {boolean} Whether it's blank.
	 */
	function isBlank( text ) {
		return '' === text.replace( /[\s\u200b\ufeff]+/g, '' );
	}

	/**
	 * Whether text is a web address, and nothing else.
	 *
	 * @param {string} text Text.
	 * @return {boolean} Whether it's a URL.
	 */
	function isUrl( text ) {
		return /^https?:\/\/\S+$/i.test( text );
	}

	/**
	 * The selection, when all of it is in an editor's text.
	 *
	 * @param {Element} editable Editor's text.
	 * @return {Range|null} Selection.
	 */
	function selectedRange( editable ) {
		const selection = editable.ownerDocument.defaultView.getSelection();
		if ( ! selection || ! selection.rangeCount ) {
			return null;
		}

		const range = selection.getRangeAt( 0 );

		return editable.contains( range.commonAncestorContainer )
			? range
			: null;
	}

	/**
	 * The code element a node is in, in an editor's text.
	 *
	 * @param {Node}    node     Node.
	 * @param {Element} editable Editor's text.
	 * @return {Element|null} Code element.
	 */
	function codeOf( node, editable ) {
		const element =
			window.Node.ELEMENT_NODE === node.nodeType
				? node
				: node.parentElement;
		const code = element ? element.closest( 'code' ) : null;

		return code && editable.contains( code ) && code !== editable
			? code
			: null;
	}

	/**
	 * The element whose line a node is on: the nearest that starts a line of its own, or the editor's text.
	 *
	 * @param {Node}    node     Node.
	 * @param {Element} editable Editor's text.
	 * @return {Element} Element.
	 */
	function blockOf( node, editable ) {
		let element = node.parentElement;
		while ( element !== editable && ! BLOCKS.has( element.nodeName ) ) {
			element = element.parentElement;
		}

		return element;
	}

	/**
	 * The text nodes that are all in a range, splitting those it starts and ends in the middle of.
	 *
	 * @param {Range} range Range.
	 * @return {Text[]} Text nodes, in the document's order.
	 */
	function textIn( range ) {
		const TEXT = window.Node.TEXT_NODE;
		const { startContainer, endContainer } = range;

		// The end first: splitting moves what's after the split to a new node, and the range's end with it.
		if (
			TEXT === endContainer.nodeType &&
			range.endOffset > 0 &&
			range.endOffset < endContainer.length
		) {
			endContainer.splitText( range.endOffset );
		}
		if (
			TEXT === startContainer.nodeType &&
			range.startOffset > 0 &&
			range.startOffset < startContainer.length
		) {
			startContainer.splitText( range.startOffset );
		}

		const root = range.commonAncestorContainer;
		const walker = document.createTreeWalker(
			TEXT === root.nodeType ? root.parentNode : root,
			window.NodeFilter.SHOW_TEXT
		);
		const nodes = [];
		for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
			if (
				node.length &&
				0 === range.comparePoint( node, 0 ) &&
				0 === range.comparePoint( node, node.length )
			) {
				nodes.push( node );
			}
		}

		return nodes;
	}

	/**
	 * A node's outermost ancestor that starts, or ends, where the node does, so that what's taken out from there takes
	 * whole elements, rather than leaving empty ones behind.
	 *
	 * @param {Node}      node  Node.
	 * @param {string}    side  `previousSibling`, for where it starts, or `nextSibling`, for where it ends.
	 * @param {Element}   limit Ancestor to stay within.
	 * @param {Node|null} other Node whose ancestors to stay within, too.
	 * @return {Node} Node, or its ancestor.
	 */
	function outermost( node, side, limit, other = null ) {
		while (
			! node[ side ] &&
			node.parentNode !== limit &&
			! ( other && node.parentNode.contains( other ) )
		) {
			node = node.parentNode;
		}

		return node;
	}

	/**
	 * Whether there's a line break between two nodes, the first before the second.
	 *
	 * @param {Node} first  First node.
	 * @param {Node} second Second node.
	 * @return {boolean} Whether there is.
	 */
	function breaksBetween( first, second ) {
		const range = document.createRange();
		range.setStartAfter( first );
		range.setEndBefore( second );

		return !! range.cloneContents().querySelector( 'br' );
	}

	/**
	 * Replaces an element with what's in it.
	 *
	 * @param {Element} element Element.
	 */
	function flatten( element ) {
		element.replaceWith( ...element.childNodes );
	}

	/**
	 * Whether an element has nothing to show.
	 *
	 * @param {Element} element Element.
	 * @return {boolean} Whether it's empty.
	 */
	function isEmpty( element ) {
		return '' === element.textContent && ! element.querySelector( 'img' );
	}

	/**
	 * Marks the text from one node to another, on the same line, as code: one element, joined with the code next to
	 * it, and without code elements of its own.
	 *
	 * @param {Text}    first First text node.
	 * @param {Text}    last  Last text node.
	 * @param {Element} block Element whose line they're on.
	 */
	function wrap( first, last, block ) {
		let start = outermost( first, 'previousSibling', block, last );
		let end = outermost( last, 'nextSibling', block, first );

		// Around an element that's all code, like bold text, rather than in it, so it joins the code next to it.
		while (
			start.parentNode === end.parentNode &&
			start.parentNode !== block &&
			! start.previousSibling &&
			! end.nextSibling
		) {
			start = end = start.parentNode;
		}

		const range = document.createRange();
		range.setStartBefore( start );
		range.setEndAfter( end );

		const code = document.createElement( 'code' );
		code.append( range.extractContents() );
		code.querySelectorAll( 'code' ).forEach( flatten );
		range.insertNode( code );

		const { previousSibling, nextSibling } = code;
		if ( previousSibling && 'CODE' === previousSibling.nodeName ) {
			code.prepend( ...previousSibling.childNodes );
			previousSibling.remove();
		}
		if ( nextSibling && 'CODE' === nextSibling.nodeName ) {
			code.append( ...nextSibling.childNodes );
			nextSibling.remove();
		}
	}

	/**
	 * Takes the code mark off the text from one node to another in a code element, which keeps what's before them, as
	 * a new one does what's after them.
	 *
	 * @param {Element} code  Code element.
	 * @param {Text}    first First text node.
	 * @param {Text}    last  Last text node.
	 */
	function unwrap( code, first, last ) {
		const range = document.createRange();
		const after = code.cloneNode( false );

		range.setStartAfter( outermost( last, 'nextSibling', code ) );
		range.setEnd( code, code.childNodes.length );
		after.append( range.extractContents() );

		range.setStartBefore( outermost( first, 'previousSibling', code ) );
		range.setEnd( code, code.childNodes.length );
		code.after( range.extractContents(), after );

		// Flattened rather than removed, to keep a line break they may hold.
		[ code, after ].filter( isEmpty ).forEach( flatten );
	}

	/**
	 * Marks the selected text as code, or takes the mark off when it's all code already, or, with nothing selected,
	 * off the code the caret is in.
	 *
	 * @param {Element} editable Editor's text.
	 * @return {boolean} Whether anything changed.
	 */
	function toggleCode( editable ) {
		const range = selectedRange( editable );
		if ( ! range ) {
			return false;
		}

		if ( range.collapsed ) {
			const code = codeOf( range.startContainer, editable );
			if ( code ) {
				// Flattening moves the caret before the code's text, so it's put back.
				let { startContainer: node, startOffset: offset } = range;
				if ( node === code ) {
					// Between the code's elements: the code itself goes, so where that is in its parent.
					offset += Array.from( code.parentNode.childNodes ).indexOf(
						code
					);
					node = code.parentNode;
				}
				flatten( code );
				editable.ownerDocument.defaultView
					.getSelection()
					.collapse( node, offset );
			}

			return !! code;
		}

		const nodes = textIn( range );
		const marked = nodes.filter( ( node ) => ! isBlank( node.data ) );
		const inCode = ( node ) => !! codeOf( node, editable );

		if ( marked.length && marked.every( inCode ) ) {
			const codes = new Set(
				nodes.map( ( node ) => codeOf( node, editable ) )
			);
			codes.delete( null );
			codes.forEach( ( code ) => {
				const own = nodes.filter( ( node ) => code.contains( node ) );
				unwrap( code, own[ 0 ], own[ own.length - 1 ] );
			} );
		} else {
			// A code element can't hold lines, so each line's text gets its own.
			const runs = [];
			nodes.forEach( ( node ) => {
				const block = blockOf( node, editable );
				const run = runs[ runs.length - 1 ];
				if (
					run &&
					run.block === block &&
					! breaksBetween( run.nodes[ run.nodes.length - 1 ], node )
				) {
					run.nodes.push( node );
				} else {
					runs.push( { block, nodes: [ node ] } );
				}
			} );
			runs.filter(
				( run ) =>
					run.nodes.some( ( node ) => ! isBlank( node.data ) ) &&
					! run.nodes.every( inCode )
			).forEach( ( run ) => {
				wrap(
					run.nodes[ 0 ],
					run.nodes[ run.nodes.length - 1 ],
					run.block
				);
			} );
		}

		if ( marked.length ) {
			const last = nodes[ nodes.length - 1 ];
			editable.ownerDocument.defaultView
				.getSelection()
				.setBaseAndExtent( nodes[ 0 ], 0, last, last.length );
		}
		editable.normalize();

		return !! marked.length;
	}

	/**
	 * Summernote's plugin for the button, which every editor loads; those with the button in their toolbar show it.
	 *
	 * @param {Object} context Summernote's context for an editor.
	 */
	function CodeButton( context ) {
		const editable = context.layoutInfo.editable.get( 0 );
		let $button = $();

		/**
		 * Shows the button as on while the selection starts in code, as Summernote does for Bold.
		 */
		const update = () => {
			const range = selectedRange( editable );
			$button.toggleClass(
				'active',
				!! range && !! codeOf( range.startContainer, editable )
			);
		};

		context.memo( 'button.' + BUTTON, () => {
			$button = $.summernote.ui
				.button( {
					className: 'wporgsite-code-button',
					contents: '<i class="glyphicon glyphicon-console"></i>',
					tooltip: 'Inline code',
					container: 'body',
					click: () => {
						context.invoke( 'editor.beforeCommand' );
						if ( toggleCode( editable ) ) {
							context.invoke( 'editor.afterCommand' );
						}
						update();
					},
				} )
				.render();

			return $button;
		} );

		this.events = {
			'summernote.keyup summernote.mouseup summernote.change': update,
		};
	}

	/**
	 * Shortens a range to leave out the spaces its text starts and ends with, like the one after a double-clicked word.
	 *
	 * @param {Range} range Range, with more than spaces in it.
	 */
	function trim( range ) {
		const TEXT = window.Node.TEXT_NODE;
		const { startContainer, endContainer } = range;
		let { startOffset, endOffset } = range;

		if ( TEXT === startContainer.nodeType ) {
			while (
				startOffset < startContainer.length &&
				/\s/.test( startContainer.data[ startOffset ] )
			) {
				startOffset++;
			}
		}
		if ( TEXT === endContainer.nodeType ) {
			while (
				endOffset > 0 &&
				/\s/.test( endContainer.data[ endOffset - 1 ] )
			) {
				endOffset--;
			}
		}

		range.setStart( startContainer, startOffset );
		range.setEnd( endContainer, endOffset );
	}

	/**
	 * Whether the last keys pressed were Cmd/Ctrl+Shift+V; paste events don't say which keys pasted.
	 *
	 * @type {boolean}
	 */
	let plainPaste = false;

	/**
	 * Links the selected text to a URL pasted over it. Not text that's a URL itself, which is being replaced, nor text
	 * with a link in it, nor in chats, whose messages are plain text.
	 *
	 * @param {ClipboardEvent} event Event.
	 */
	function onPaste( event ) {
		const skip = plainPaste;
		plainPaste = false;

		const target = event.target;
		const editable =
			target instanceof window.Element
				? target.closest( '.note-editable' )
				: null;
		const range = editable ? selectedRange( editable ) : null;
		if (
			skip ||
			! range ||
			range.collapsed ||
			! editable.isContentEditable ||
			! event.clipboardData ||
			( 'function' === typeof window.convIsChat && window.convIsChat() )
		) {
			return;
		}

		const url = event.clipboardData.getData( 'text/plain' ).trim();
		const label = range.toString().trim();
		const $note = $( editable ).closest( '.note-editor' ).prev();
		if (
			! isUrl( url ) ||
			! label ||
			isUrl( label ) ||
			'function' !== typeof $.fn.summernote ||
			! $note.data( 'summernote' ) ||
			Array.from( editable.querySelectorAll( 'a' ) ).some( ( link ) =>
				range.intersectsNode( link )
			)
		) {
			return;
		}

		// Before Summernote and core see it, which would paste the URL too.
		event.preventDefault();
		event.stopPropagation();

		trim( range );
		const selection = editable.ownerDocument.defaultView.getSelection();
		selection.removeAllRanges();
		selection.addRange( range );

		// Summernote's own command, so it can be undone, and core saves the draft.
		const selected = $note.summernote( 'createRange' );
		$note.summernote( 'createLink', {
			url,
			text: selected.toString(),
			range: selected,
			isNewWindow: false,
		} );
		selection.collapseToEnd();
	}

	document.addEventListener(
		'keydown',
		( event ) => {
			plainPaste =
				'KeyV' === event.code &&
				event.shiftKey &&
				( event.metaKey || event.ctrlKey );
		},
		true
	);
	document.addEventListener( 'paste', onPaste, true );

	/**
	 * Rich text's markup without backgrounds: the browser copies the computed ones, like a thread's yellow or blue.
	 *
	 * @param {string} html Markup.
	 * @return {string} Markup.
	 */
	function withoutBackgrounds( html ) {
		const doc = new window.DOMParser().parseFromString( html, 'text/html' );

		doc.body.querySelectorAll( '[style]' ).forEach( ( element ) => {
			element.style.removeProperty( 'background' );
			element.style.removeProperty( 'background-color' );
			element.style.removeProperty( 'background-image' );
			if ( ! element.style.length ) {
				element.removeAttribute( 'style' );
			}
		} );
		doc.body
			.querySelectorAll( '[bgcolor]' )
			.forEach( ( element ) => element.removeAttribute( 'bgcolor' ) );

		return doc.body.innerHTML;
	}

	/**
	 * Pastes rich text without its backgrounds, and with the rest of its formatting; the browser still leaves out what
	 * the editor has already, like its font. Not images, which Summernote uploads, nor plain text, which core pastes in
	 * chats and for agents who choose it.
	 *
	 * @param {ClipboardEvent} event Event.
	 */
	function onPasteRichText( event ) {
		try {
			const target = event.target;
			const editable =
				target instanceof window.Element
					? target.closest( '.note-editable' )
					: null;
			if (
				event.defaultPrevented ||
				! editable ||
				! editable.isContentEditable ||
				! event.clipboardData ||
				event.clipboardData.files.length ||
				( 'function' === typeof window.convIsChat &&
					window.convIsChat() ) ||
				( 'function' === typeof window.editorPlainTextPasteEnabled &&
					window.editorPlainTextPasteEnabled() ) ||
				'function' !== typeof $.fn.summernote
			) {
				return;
			}

			const html = event.clipboardData.getData( 'text/html' );
			const $note = $( editable ).closest( '.note-editor' ).prev();
			if (
				! /background|bgcolor/i.test( html ) ||
				! $note.data( 'summernote' )
			) {
				return;
			}

			const clean = withoutBackgrounds( html );
			event.preventDefault();

			// The browser's own paste, which leaves out styles the editor has, unlike Summernote's pasteHTML. Summernote's
			// paste handler, after this one, records it to undo, and the input tells core to save the draft.
			editable.ownerDocument.execCommand( 'insertHTML', false, clean );
		} catch ( error ) {
			window.console.error( error );
		}
	}

	document.addEventListener( 'paste', onPasteRichText, true );

	// Core's toolbar for the reply and note editors, which editing a thread, and the Saved Replies module, use too.
	const toolbar = window.fs_conv_editor_toolbar;
	const group = Array.isArray( toolbar )
		? toolbar.find(
				( item ) => Array.isArray( item ) && Array.isArray( item[ 1 ] )
			)
		: null;
	if ( ! group || group[ 1 ].includes( BUTTON ) ) {
		return;
	}

	const underline = group[ 1 ].indexOf( 'underline' );
	group[ 1 ].splice(
		underline < 0 ? group[ 1 ].length : underline + 1,
		0,
		BUTTON
	);

	// Once the page has loaded Summernote, after this script, and before core starts the editors.
	$( () => {
		if ( $.summernote && $.summernote.plugins ) {
			$.summernote.plugins[ BUTTON ] = CodeButton;
		}

		// Cmd/Ctrl+Enter sends, through core; Summernote's own shortcut would first add a horizontal rule to what's
		// sent. Every editor shares the default keymap, so this takes only that key off, unlike core's attempt, which
		// replaced the whole keymap (FreeScout issues #4909 and #5572).
		const keyMap =
			$.summernote && $.summernote.options && $.summernote.options.keyMap;
		if ( keyMap ) {
			delete ( keyMap.mac || {} )[ 'CMD+ENTER' ];
			delete ( keyMap.pc || {} )[ 'CTRL+ENTER' ];
		}
	} );
} )( jQuery );
