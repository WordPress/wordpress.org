<?php
$edit_link = gp_link_project_edit_get( $project, __( '(edit)' ) );
$table_headings = [
	'locale'        => 'Locale',
	'dev'           => 'Development',
	'dev-readme'    => 'Development Readme',
	'stable'        => 'Stable',
	'stable-readme' => 'Stable Readme',
	'waiting'       => 'Waiting/Fuzzy',
];

gp_title( sprintf( __( '%s &lt; GlotPress' ), esc_html( $project->name ) ) );
// The Plugins archive redirects to the homepage, so its crumb is merged into the project name.
gp_breadcrumb(
	array(
		gp_link_get( gp_url( '/projects' ), __( 'Projects', 'glotpress' ) ),
		'Plugins: ' . esc_html( $project->name ),
	)
);

gp_enqueue_script( 'common' );
gp_enqueue_script( 'tablesorter' );

gp_tmpl_header();
?>

<div class="project-header">
	<p class="project-description"><?php echo wporg_kses_description( apply_filters( 'project_description', $project->description, $project ) ); ?></p>

	<div class="project-box">
		<div class="project-box-header">
			<div class="project-icon">
				<?php echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon producers escape their markup; preserve responsive image attributes. ?>
			</div>

			<ul class="project-meta">
				<li class="project-name"><?php echo esc_html( $project->name ); ?> <?php echo wp_kses_post( $edit_link ); ?></li>
			</ul>
		</div>

		<div class="project-box-footer">
			<ul class="projects-dropdown">
				<li><span>Projects</span>
					<ul>
						<li><a href="<?php echo esc_url( gp_url_join( gp_url_project( $project ), 'contributors' ) ); ?>">Contributors</a></li>
						<li><a href="<?php echo esc_url( gp_url_join( gp_url_project( $project ), 'language-packs' ) ); ?>">Language Packs</a></li>
					</ul>
				</li>
			</ul>
		</div>
	</div>
</div>

<?php if ( ! $project->active ) : ?>
	<div class="wporg-notice wporg-notice-warning">
		<p>This plugin is no longer listed in the plugin directory. Translations remain for archiving purposes.</p>
	</div>
<?php endif; ?>

<?php if ( \WordPressdotorg\GlotPress\Customizations\Translation_Publishers::get_user_ids( $project ) ) : ?>
	<div class="wporg-notice wporg-notice-info">
		<p>This plugin&#8217;s developers publish machine translations that haven&#8217;t been reviewed by a human yet. They are used wherever no approved translation exists. You can help by reviewing and improving the suggestions waiting in your language.</p>
	</div>
<?php endif; ?>

<?php if ( $has_error ) : ?>
	<div class="wporg-notice wporg-notice-error">
		<p>This plugin is not <a href="https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/">properly prepared for localization</a>. If you would like to translate this plugin, <a href="<?php echo esc_url( 'https://wordpress.org/support/plugin/' . $project->slug ); ?>">please contact the author</a>.</p>
		<p>Import results are logged on Slack in the <a href="https://wordpress.slack.com/archives/C0E7F4RND" >#meta-language-packs</a> channel. Please see the <a href="https://make.wordpress.org/meta/handbook/documentation/translations/#how-to-handle-this-plugin-is-not-properly-prepared-for-localization-warning">handbook for details about Slack and possible errors</a>.</p>
	</div>
<?php endif; ?>

<div class="stats-table">
	<table id="stats-table" class="table">
		<thead>
			<tr>
				<?php foreach ( $table_headings as $key => $heading ) : ?>
				<th class="col-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $heading ); ?></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $translation_locale_complete as $locale_slug => $total_complete ) :
				$gp_locale = GP_Locales::by_slug( $locale_slug );

				if ( ! $gp_locale || ! $gp_locale->wp_locale ) {
					continue;
				}

				list( $locale, $set_slug ) = array_merge( explode( '/', $locale_slug ), [ 'default' ] );
				?>
				<tr>
					<th title="<?php echo esc_attr( $gp_locale->wp_locale ); ?>">
						<a href="<?php echo esc_url( gp_url( gp_url_join( 'locale', $locale, $set_slug, $project->path ) ) ); ?>">
							<?php echo esc_html( $gp_locale->english_name ); ?>
						</a>
					</th>
					<?php
						if ( $translation_locale_statuses[ $locale_slug ] ) :
							foreach ( array( 'dev', 'dev-readme', 'stable', 'stable-readme', 'waiting' ) as $subproject_slug ) :
								if ( isset( $translation_locale_statuses[ $locale_slug ][ $subproject_slug ] ) ) :
									$percent = $translation_locale_statuses[ $locale_slug ][ $subproject_slug ];

									if ( 'waiting' === $subproject_slug ) :
										// Color code it on -0~500 waiting strings
										$percent_class = 100 - min( (int) ( $percent / 50 ) * 10, 100 );

										// It's only 100 if it has 0 strings.
										if ( 100 == $percent_class && $percent ) {
											$percent_class = 90;
										}

										$link_url  = gp_url( gp_url_join( 'locale', $locale, $set_slug, $project->path ) );
										$link_text = number_format( $percent );
									else :
										$percent_class = (int) ( $percent / 10 ) * 10;
										$link_url  = gp_url_project( $project->path, gp_url_join( $subproject_slug, $locale, $set_slug ) );
										$link_text = "$percent%";

									endif;

									echo '<td data-column-title="' . esc_attr( $table_headings[ $subproject_slug ] ) . '" data-sort-value="' . esc_attr( $percent ) . '" class="percent' . esc_attr( $percent_class ) . '">' . wp_kses_post( gp_link_get( $link_url, $link_text ) ) . '</td>';
								else :
									echo '<td class="none" data-column-title="" data-sort-value="-1">&mdash;</td>';
								endif;
							endforeach;
						else :
							echo '<td class="none" data-sort-value="-1">&mdash;</td>';
							echo '<td class="none" data-sort-value="-1">&mdash;</td>';
							echo '<td class="none" data-sort-value="-1">&mdash;</td>';
							echo '<td class="none" data-sort-value="-1">&mdash;</td>';
							echo '<td class="none" data-sort-value="-1">&mdash;</td>';
						endif;
					?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>

<?php
wp_print_inline_script_tag(
	<<<'JS'
jQuery( function( $ ) {
	$( '#stats-table' ).tablesorter( {
		theme: 'wporg-translate',
		textExtraction: function( node ) {
			var cellValue = $( node ).text(),
				sortValue = $( node ).data( 'sortValue' );

			return ( undefined !== sortValue ) ? sortValue : cellValue;
		}
	});

	$( '.projects-dropdown > li' ).on( 'click', function() {
		$( this ).parent( '.projects-dropdown' ).toggleClass( 'open' );
	});
});
JS
);
?>

<?php gp_tmpl_footer();
