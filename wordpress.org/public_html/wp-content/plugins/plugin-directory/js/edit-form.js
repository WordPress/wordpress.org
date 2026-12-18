/*
 * JS for the Plugin Admin screens.
 */

( function( $, wp, pluginDirectory ) {
	var PluginEdit = {

		ready: function() {
			$( '#submitdiv' ).on( 'click', '.set-plugin-status', PluginEdit.setPluginStatus );

			_.each( $( '#post-body' ).find( '.comments-box' ), PluginEdit.loadComments );

			$( '#add-new-comment' ).on( 'click', 'a.button', PluginEdit.prepareCommentForm );
			$( '#the-comment-list' ).on( 'click', '.reply a', PluginEdit.addCommentTypeField );

			$( '#add-committer-toggle' ).on( 'click', PluginEdit.toggleCommitterForm );

			$( '#the-committer-list' ).wpList({
				alt: false,
				confirm: function( element, settings, action ) {
					if ( 'committer' === settings.what && 'delete' === action ) {
						return confirm( pluginDirectory.removeCommitterAYS );
					}
					return true;
				},
				addAfter: PluginEdit.committerRequestAfter,
				delAfter: PluginEdit.committerRequestAfter
			}).on( 'wpListAddEnd', function() {
				$( 'input[name="add_committer"]', '#add-committer' ).val( '' ).focus();
			} );

			$( '#add-support-rep-toggle' ).on( 'click', PluginEdit.toggleSupportRepForm );

			$( '#the-support-rep-list' ).wpList({
				alt: false,
				confirm: function( element, settings, action ) {
					if ( 'support-rep' === settings.what && 'delete' === action ) {
						return confirm( pluginDirectory.removeSupportRepAYS );
					}
					return true;
				},
				addAfter: PluginEdit.supportRepRequestAfter,
				delAfter: PluginEdit.supportRepRequestAfter
			}).on( 'wpListAddEnd', function() {
				$( 'input[name="add_support_rep"]', '#add-support-rep' ).val( '' ).focus();
			} );

			$( '#contact-author' ).appendTo( '#plugin-review .inside' );

			$( '.plugin-upload-zip' ).click( PluginEdit.uploadZip );
			$( '.plugin-upload-zip' ).parents('form').submit( PluginEdit.uploadZipDisable );
		},

		setPluginStatus: function() {
			var $this = $(this),
				status = $this.val();

			if ( 'new' == status ) {
				jQuery('#assigned_reviewer').val(0);

			} else if ( 'pending' == status && $this.hasClass('pending-and-assign') ) {
				jQuery('#assigned_reviewer').val( userSettings.uid );

			} else if ( 'approved' === status ) {
				var timeForDoubleClick = 1000;
				var lastClick = $this.data( 'lastClick' ) || 0,
					now = Date.now();

				if ( now - lastClick > 0 && now - lastClick < timeForDoubleClick ) {
					return true;
				}

				$this.data( 'lastClick', now );

				// Make it clear that a double click is needed.
				if ( ! $this.data( 'originalText' ) ) {
					$this.data( 'originalText', $this.text() );
				}

				$this.text( pluginDirectory.approvePluginConfirm );

				setTimeout( function() {
					$this.text( $this.data( 'originalText' ) );
					$this.data( 'lastClick', 0 );
				}, timeForDoubleClick );

				return false;

			} else if ( 'rejected' === status ) {
				return confirm( pluginDirectory.rejectPluginAYS );

			} else {
				return true;
			}
		},

		loadComments: function ( element ) {
			var $commentsList = $( element ),
				data = {
					_ajax_nonce:  $( '#add_comment_nonce' ).val(),
					p:            $( '#post_ID' ).val(),
					mode:         'single',
					start:        0,
					number:       20,
					comment_type: $commentsList.data( 'comment-type' )
				};

			wp.ajax.post( 'get-notes', data ).always( function( response ) {
				response = wpAjax.parseAjaxResponse( response );

				if ( 'object' == typeof response && response.responses[0] ) {
					$commentsList.append( response.responses[0].data ).show();

					PluginEdit.collapseComments( $commentsList );

					$( 'a[className*=\':\']' ).unbind();

					if ( 0 === location.hash.indexOf( '#comment-' ) ) {
						$( document.body ).animate( { scrollTop: $( location.hash ).offset().top - 100 }, 100 );
					}
				}
			} );
		},

		prepareCommentForm: function( event ) {
			event.preventDefault();

			window.commentReply && commentReply.addcomment( $( '#post_ID' ).val() );

			PluginEdit.addCommentTypeField( event );
		},

		addCommentTypeField: function( event ) {
			if ( 0 === $( '#replyrow' ).find( '.comment-reply input[name="comment_type"]' ).length ) {
				// Add a field with the custom comment type.
				$( '#replyrow' ).find( '.comment-reply' ).append( $( '<input/>' ).attr({
					type: 'hidden',
					name: 'comment_type',
					value: $( '.comments-box' ).data( 'comment-type' )
				}) );
			}
		},

		toggleCommitterForm: function( event ) {
			var $form = $( '#add-committer' );

			// Show/hide form.
			$form.toggleClass( 'wp-hidden-children' );

			// Focus on the input field, and on enter add the committer, don't save post.
			$( 'input[name="add_committer"]', $form ).focus().on( 'keydown', function( event ) {
				if ( 13 === event.which ) {
					event.preventDefault();
					$( '#add-committer-submit', $form ).click();
				}
			} );
		},

		committerRequestAfter: function( response, data ) {
			if ( data.parsed.errors ) {
				$( '#committer-error' ).html( data.parsed.responses[0].errors[0].message ).show();
			} else {
				$( '#committer-error' ).empty().hide();
			}
		},

		toggleSupportRepForm: function( event ) {
			var $form = $( '#add-support-rep' );

			// Show/hide form.
			$form.toggleClass( 'wp-hidden-children' );

			// Focus on the input field, and on enter add the support rep, don't save post.
			$( 'input[name="add_support_rep"]', $form ).focus().on( 'keydown', function( event ) {
				if ( 13 === event.which ) {
					event.preventDefault();
					$( '#add-support-rep-submit', $form ).click();
				}
			} );
		},

		supportRepRequestAfter: function( response, data ) {
			if ( data.parsed.errors ) {
				$( '#support-rep-error' ).html( data.parsed.responses[0].errors[0].message ).show();
			} else {
				$( '#support-rep-error' ).empty().hide();
			}
		},

		uploadZip: function( e ) {
			e.preventDefault();

			var $this = $(this),
				$container = $this.parents('label'),
				post_ID = $( '#post_ID' ).val(),
				$file = $container.find('input[type="file"]' ),
				file_input = $file.get(0),
				restEndpoint = 'plugins/v1/upload/' + post_ID,
				buttonLabel = $this.text();

			if ( ! file_input.files.length ) {
				alert( pluginDirectory.selectFileFirst );
				return;
			}

			$this.prop( 'disabled', true );
			$this.text( pluginDirectory.uploading );
			$container.nextAll( '.plugin-upload-notice' ).remove();

			var data = new FormData()
			data.append( $file.prop( 'name' ), file_input.files[0] );
			data.append( 'admin', true );
			data.append( '_wporg_action', pluginDirectory.uploadNonce );

			wp.apiRequest( {
				path: restEndpoint,
				type: 'POST',
				data: data,
				processData: false,
				contentType: false,
			} )
			.done( function( response, statusText ) {
				// A successful REST response is the message string. Errors carry it in responseJSON.
				var successHtml = ( 'string' === typeof response && response ) || response?.message || statusText;

				PluginEdit.showUploadNotice( $container, 'success', successHtml );

				$('ul.plugin-zip-files').append(
					'<li>' + new Date().toLocaleString() + ' ' + file_input.files[0].name + '</li>'
				);

				$file.val( '' );
			} )
			.fail( function( response, statusText ) {
				// Without a JSON body (network error, timeout) there is no message, and statusText is English.
				var errorHtml = response?.responseJSON?.message || pluginDirectory.uploadFailed;

				PluginEdit.showUploadNotice( $container, 'error', errorHtml );
			} )
			.always( function() {
				$this.text( buttonLabel ).prop( 'disabled', false );
			} );
		},
	
		/*
		 * Shows the upload result after the label, not inside it: a click on a notice inside the label
		 * would open the file picker. Announces it too, as a notice added to the page is not read out.
		 */
		showUploadNotice: function( $container, type, html ) {
			$container.after( '<div class="notice notice-' + type + ' plugin-upload-notice"><p>' + html + '</p></div>' );
			wp.a11y.speak( html, 'error' === type ? 'assertive' : 'polite' );
		},

		// Disable any file input fields, to prevent the browser sending it.
		uploadZipDisable: function() {
			$(this).find('input[type="file"]').prop( 'disabled', true );
		},

		collapseComments: function( $list ) {
			var maxHeight = 100;

			$list.find( '.column-comment' ).each( function() {
				var $col  = $( this ),
					$body = $col.find( '> :not(.row-actions)' ).wrapAll( '<div class="comment-body"></div>' ).parent(),
					$actions = $col.find( '.row-actions' );

				if ( $body.prop( 'scrollHeight' ) <= maxHeight ) {
					return;
				}

				// Match the fade gradient to the row's background color.
				var bg = $col.closest( 'tr' ).css( 'background-color' );
				if ( bg ) {
					$body.css( '--comment-bg', bg );
				}

				$body.addClass( 'comment-collapsed' );

				var $toggle = $( '<a class="comment-toggle">Show more</a>' );
				$toggle.on( 'click', function( e ) {
					e.preventDefault();

					if ( $body.hasClass( 'comment-collapsed' ) ) {
						$body.removeClass( 'comment-collapsed' );
						$toggle.text( 'Show less' );
					} else {
						$body.addClass( 'comment-collapsed' );
						$toggle.text( 'Show more' );
					}
				} );

				$toggle.insertBefore( $actions );
			} );
		}

	};

	$( PluginEdit.ready );
} )( window.jQuery, window.wp, window.pluginDirectory );
