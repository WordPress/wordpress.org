<?php
gp_title( 'Translation Consistency &lt; GlotPress' );
$breadcrumb   = array();
$breadcrumb[] = gp_link_get( '/', 'Locales' );
$breadcrumb[] = 'Translation Consistency';
gp_breadcrumb( $breadcrumb );
gp_tmpl_header();
?>

<p>Analyze translation consistency across projects. The result is limited to 500 translations.</p>

<form action="/consistency" method="get" class="consistency-form">
	<p class="consistency-fields">
		<span class="consistency-field">
			<label for="original">Original</label>
			<input id="original" type="text" name="search" required value="<?php echo gp_esc_attr_with_entities( $search ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gp_esc_attr_with_entities() escapes the value for an attribute and double-encodes existing entities so they render literally. ?>" class="consistency-form-search" placeholder="Enter original to search for&hellip;">
		</span>

		<span class="consistency-field">
			<label for="set">Locale</label>
			<?php
			$locale_options = [
				'' => 'Select a locale',
			];
			$sets_to_hide   = array(
				'ca/valencia',
				'de/informal',
				'en/formal',
				'en/default',
				'fr/formal',
				'sr/latin',
			);
			$sets           = array_diff_key( $sets, array_flip( $sets_to_hide ) );
			$locale_options = $locale_options + $sets;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- GlotPress escapes select attributes and option labels.
			echo gp_select(
				'set',
				$locale_options,
				$set,
				[
					'class'    => 'consistency-form-locale',
					'required' => 'required',
				]
			);
			?>
		</span>

		<span class="consistency-field">
			<label for="project">Project</label>
			<?php
			$project_options = [
				'' => 'All Projects',
			];
			$project_options = $project_options + $projects;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- GlotPress escapes select attributes and option labels.
			echo gp_select(
				'project',
				$project_options,
				$project,
				[
					'class' => 'consistency-form-project',
				]
			);
			?>
		</span>
	</p>

	<p>
		<label>
			<input type="checkbox" name="search_case_sensitive" value="1"<?php checked( $search_case_sensitive ); ?>>
			Case Sensitive
		</label>
	</p>

	<p>
		<button type="submit" class="button is-primary consistency-form-submit">Analyze</button>
	</p>
</form>

<?php
// Messages from a bulk update. $notice_message is escaped HTML built by the route; it is never read from the request.
$bulk_update_messages = '';
if ( ! empty( $error_message ) ) {
	if ( 1 === count( $error_message ) ) {
		$bulk_update_messages .= '<div class="error"><p>There is an error: ' . esc_html( $error_message[0] ) . '</p></div>';
	} else {
		$bulk_update_messages .= '<div class="error"><p>There are some errors:</p><ul>';
		foreach ( $error_message as $bulk_update_error ) {
			$bulk_update_messages .= '<li>' . esc_html( $bulk_update_error ) . '</li>';
		}
		$bulk_update_messages .= '</ul></div>';
	}
}
if ( $notice_message ) {
	$bulk_update_messages .= '<div class="notice bulk-update-notice"><p>' . $notice_message . '</p></div>';
}

if ( ! $performed_search ) {
	echo $bulk_update_messages; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

} elseif ( ! $results ) {
	echo '<div class="notice"><p>No results were found.</p></div>';
	echo $bulk_update_messages; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

} else {
	$translations_unique_count  = count( $translations_unique );
	$has_different_translations = $translations_unique_count > 1;
	if ( ! $has_different_translations ) {
		echo '<div class="notice"><p>All originals have the same translations.</p></div>';
		echo $bulk_update_messages; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	} else {
		if ( $is_current_user_gte_for_locale ) {
			echo '<form action="/consistency/" method="post" class="bulk-update-form">';
			echo '<input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'bulk-update-consistency' ) ) . '">';
			echo '<input type="hidden" name="set" value="' . esc_attr( $set ) . '">';
			echo '<input type="hidden" name="search" value="' . gp_esc_attr_with_entities( $search ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gp_esc_attr_with_entities() escapes the value for an attribute.
			echo '<input type="hidden" name="search_case_sensitive" value="' . esc_attr( $search_case_sensitive ? '1' : '' ) . '">';
			echo '<input type="hidden" name="project" value="' . esc_attr( $project ) . '">';
			echo '<input type="hidden" name="reviewed_translation_ids" value="' . esc_attr( implode( ',', array_map( 'intval', wp_list_pluck( $results, 'translation_id' ) ) ) ) . '">';
		}

		// GTEs get the list open, since it holds the bulk update form.
		printf(
			'<div id="translations-overview" class="notice wporg-notice-warning"><p>There are %s different translations. <a id="toggle-translations-unique" href="#show">%s</a></p>',
			esc_html( $translations_unique_count ),
			esc_html( $is_current_user_gte_for_locale ? 'Hide' : 'View' )
		);
		echo $bulk_update_messages; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '<div class="translations-unique' . ( $is_current_user_gte_for_locale ? '' : ' hidden' ) . '">';
		if ( $is_current_user_gte_for_locale ) {
			echo '<p>To make bulk updates:</p>';
			echo '<ol class="bulk-update-instructions">';
			echo '<li>In the &#8220;Update with&#8221; list of each translation you want to replace, choose the translation to use instead.</li>';
			echo '<li>Leave &#8220;Don&#8217;t update this translation&#8221; selected for the translations you want to keep.</li>';
			echo '<li>Click the &#8220;Update translations&#8221; button.</li>';
			echo '</ol>';
			if ( $has_synced_plugin_projects ) {
				echo '<p class="bulk-update-sync-notice"><strong>Note:</strong> ' . $plugin_sync_notice . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static text defined in the route.
			}
		}
		echo '<ul>';
		foreach ( $translations_unique_counts as $translation => $count ) {
			$translation_hash = md5( $translation );
			printf(
				'<li>%s <small>(%s)</small> <a class="anchor-jumper with-tooltip" aria-label="Go to translation" href="#%s">&darr;</a>',
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_translation() escapes the markup and double-encodes existing entities so the translation renders exactly as written.
				str_replace( ' ', '<span class="space"> </span>', esc_translation( $translation ) ),
				esc_html( 1 === $count ? $count . ' time' : $count . ' times' ),
				esc_attr( 't-' . $translation_hash )
			);
			if ( $is_current_user_gte_for_locale ) {
				echo ' <label for="' . esc_attr( 'replace-' . $translation_hash ) . '"><small>Update with:</small></label> ';
				echo '<select name="' . esc_attr( 'translation[' . $translation_hash . ']' ) . '" id="' . esc_attr( 'replace-' . $translation_hash ) . '">';
				echo '<option value="">Don&#8217;t update this translation</option>';
				foreach ( $translations_unique as $unique_translation ) {
					if ( $unique_translation === (string) $translation ) {
						continue;
					}
					echo '<option value="' . esc_attr( md5( $unique_translation ) ) . '">' . esc_translation( $unique_translation ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_translation() escapes the markup and double-encodes existing entities.
				}
				echo '</select>';
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( $is_current_user_gte_for_locale ) {
			echo '<button type="submit" class="button is-primary consistency-update-form-submit">Update translations</button>';
		}
		echo '</div>'; // .translations-unique
		echo '</div>'; // #translations-overview
		if ( $is_current_user_gte_for_locale ) {
			echo '</form>'; // .bulk-update-form
		}
	}

	$results_by_translation = [];
	foreach ( $results as $row ) {
		$results_by_translation[ $row->translation ][] = $row;
	}

	$project_cache = [];
	?>
	<table class="gp-table consistency-table">
		<thead>
			<tr>
				<th>Original</th>
				<th>Translation</th>
			</tr>
		</thead>
		<tbody>
		<?php
		foreach ( $translations_unique as $translation_index => $translation ) {
			$prev_translation = $translations_unique[ $translation_index - 1 ] ?? false;
			$next_translation = $translations_unique[ $translation_index + 1 ] ?? false;

			$prev_arrow = false !== $prev_translation
				? '<a class="anchor-jumper with-tooltip" aria-label="Go to previous translation" href="' . esc_attr( '#t-' . md5( $prev_translation ) ) . '">&uarr;</a>'
				: '';

			$next_arrow = false !== $next_translation
				? '<a class="anchor-jumper with-tooltip" aria-label="Go to next translation" href="' . esc_attr( '#t-' . md5( $next_translation ) ) . '">&darr;</a>'
				: '';

			printf(
				'<tr id="%s" class="new-translation"><th colspan="2" scope="rowgroup"><strong>%s</strong> %s %s</th></tr>',
				esc_attr( 't-' . md5( $translation ) ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_translation() escapes the markup and double-encodes existing entities so the translation renders exactly as written.
				esc_translation( $translation ),
				wp_kses_post( $next_arrow ),
				wp_kses_post( $prev_arrow )
			);

			$matching_results = $results_by_translation[ $translation ] ?? [];

			foreach ( $matching_results as $result ) {
				if ( ! isset( $project_cache[ $result->project_id ] ) ) {
					$p_name      = $result->project_name;
					$p_parent_id = $result->project_parent_id;
					$top_parent  = null;
					$is_active   = true;

					while ( $p_parent_id ) {
						$parent_project = GP::$project->get( $p_parent_id );
						if ( ! $parent_project ) {
							break;
						}

						$top_parent  = $parent_project;
						$p_parent_id = $parent_project->parent_project_id;
						$p_name      = "{$parent_project->name} - {$p_name}";
						$is_active   = $is_active && $parent_project->active;
					}

					$project_cache[ $result->project_id ] = [
						'name'      => $p_name,
						'is_active' => $is_active,
						'css_class' => isset( $top_parent->name ) ? sanitize_title( 'project-' . $top_parent->name ) : '',
					];
				}

				$cached_project = $project_cache[ $result->project_id ];

				$original_context = '';
				if ( $result->original_context ) {
					$original_context = sprintf(
						' <span class="context">%s</span>',
						esc_translation( $result->original_context )
					);
				}

				if ( $cached_project['is_active'] ) {
					$active_text = '';
				} else {
					$active_text = sprintf(
						' <span class="dashicons dashicons-flag"></span><span class="inactive">%s</span>',
						esc_translation( '(inactive)' )
					);
				}

				$project_url = sprintf( '/projects/%s/%s/', $result->project_path, $set );
				$source_url  = sprintf(
					'/projects/%s/%s/?filters[status]=either&filters[original_id]=%d&filters[translation_id]=%d',
					$result->project_path,
					$set,
					(int) $result->original_id,
					(int) $result->translation_id
				);

				printf(
					'<tr class="%s"><td>%s</td><td>%s</td></tr>',
					esc_attr( $cached_project['css_class'] ),
					sprintf(
						'<div class="string">%s%s</div>
						<div class="meta">Project: <a href="%s">%s</a>%s</div>',
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_translation() escapes the markup and double-encodes existing entities so the translation renders exactly as written.
						esc_translation( $result->original_singular ),
						wp_kses_post( $original_context ),
						esc_url( $project_url ),
						esc_html( $cached_project['name'] ),
						wp_kses_post( $active_text )
					),
					sprintf(
						'<div class="string%s">%s</div>
						<div class="meta">
							<a href="%s">Source</a> |
							Added: %s
						</div>',
						$locale_is_rtl ? ' rtl' : '',
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_translation() escapes the markup and double-encodes existing entities so the translation renders exactly as written.
						esc_translation( $result->translation ),
						esc_url( $source_url ),
						esc_html( $result->translation_added )
					)
				);
			}
		}
		?>
		</tbody>
	</table>
	<?php
}
?>

<?php
wp_print_inline_script_tag(
	<<<'JS'
	jQuery( document ).ready( function( $ ) {
		$( '#toggle-translations-unique' ).on( 'click', function( event ) {
			event.preventDefault();
			var $list = $( '.translations-unique' );
			$list.toggleClass( 'hidden' );
			$( this ).text( $list.hasClass( 'hidden' ) ? 'View' : 'Hide' );
		});

	});
	JS
);
?>

<?php gp_tmpl_footer();
