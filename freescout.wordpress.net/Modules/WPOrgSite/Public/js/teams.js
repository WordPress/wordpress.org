/**
 * Searches the Teams page's teams by name, as core's search does the Users page's users.
 *
 * @param {jQuery} $ jQuery.
 */
( function ( $ ) {
	$( function () {
		const $cards = $( '#users-list > .card' );

		// The Teams module's page reuses the Users page's list, but without its search; it links to New Team.
		if (
			$cards.length < 2 ||
			$( '#search-users' ).length ||
			! $( 'a[href$="/teams/new"]' ).length
		) {
			return;
		}

		const teams = $cards.toArray().map( function ( card ) {
			const $card = $( card );

			return {
				$card,
				name: $card.children( 'h4' ).text().trim().toLowerCase(),
			};
		} );

		const $input = $(
			'<input type="text" class="form-control" placeholder="Search Teams...">'
		).attr( 'aria-label', 'Search teams' );
		const $clear = $(
			'<button class="btn btn-default" type="button" aria-label="Search"><i class="glyphicon glyphicon-search" aria-hidden="true"></i></button>'
		);
		const $empty = $(
			'<p class="text-help wporgsite-teams-empty" hidden></p>'
		).text( 'No teams match.' );

		/**
		 * Shows the teams whose name has the search in it.
		 */
		function search() {
			const query = $input.val().trim().toLowerCase();
			let shown = 0;

			teams.forEach( function ( team ) {
				const match = team.name.includes( query );

				team.$card.toggle( match );
				shown += match ? 1 : 0;
			} );

			$clear
				.attr( 'aria-label', query ? 'Clear search' : 'Search' )
				.children( 'i' )
				.toggleClass( 'glyphicon-search', ! query )
				.toggleClass( 'glyphicon-remove', !! query );
			$empty.prop( 'hidden', shown > 0 );
		}

		$input.on( 'input', search );
		$clear.on( 'click', function () {
			$input.val( '' ).trigger( 'focus' );
			search();
		} );

		$( '.flexy-container .flexy-block' )
			.first()
			.after(
				$( '<div class="flexy-item"></div>' ).append(
					$( '<div class="input-group"></div>' ).append(
						$input,
						$( '<span class="input-group-btn"></span>' ).append(
							$clear
						)
					)
				)
			);
		$( '#users-list' ).after( $empty );
	} );
} )( jQuery );
