<?php
/**
 * Renders the Open to Work block, searched and paginated on the server through the `otw` and `cp` query arguments.
 *
 * @package wporg-jobs-blocks
 *
 * @var array    $attributes Block attributes.
 * @var WP_Block $block      Block instance.
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'jobswp_get_open_to_work_candidates' ) ) {
	return;
}

$wporg_jobs_blocks_variant  = in_array( $attributes['variant'] ?? 'grid', array( 'grid', 'compact', 'list' ), true ) ? $attributes['variant'] : 'grid';
$wporg_jobs_blocks_per_page = max( 1, min( 30, (int) ( $attributes['perPage'] ?? 10 ) ) );
$wporg_jobs_blocks_paged    = 'grid' === $wporg_jobs_blocks_variant && ! empty( $attributes['showPagination'] );
$wporg_jobs_blocks_page     = $wporg_jobs_blocks_paged && isset( $_GET['cp'] ) ? max( 1, absint( $_GET['cp'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.

// Search needs the full list, so it is only offered once that has been fetched.
$wporg_jobs_blocks_searchable = $wporg_jobs_blocks_paged && function_exists( 'jobswp_has_candidate_index' ) && jobswp_has_candidate_index();
$wporg_jobs_blocks_search     = $wporg_jobs_blocks_searchable && isset( $_GET['otw'] ) && is_string( $_GET['otw'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET['otw'] ) ), 0, 100 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
$wporg_jobs_blocks_result     = '' !== $wporg_jobs_blocks_search ? jobswp_search_open_to_work_candidates( $wporg_jobs_blocks_search, $wporg_jobs_blocks_page, $wporg_jobs_blocks_per_page ) : null;

// The search failed, so do not offer it again on this page.
if ( '' !== $wporg_jobs_blocks_search && null === $wporg_jobs_blocks_result ) {
	$wporg_jobs_blocks_searchable = false;
}

if ( null === $wporg_jobs_blocks_result ) {
	$wporg_jobs_blocks_search = '';
	$wporg_jobs_blocks_page   = min( 100, $wporg_jobs_blocks_page );
	$wporg_jobs_blocks_result = jobswp_get_open_to_work_candidates( $wporg_jobs_blocks_page, $wporg_jobs_blocks_per_page );
} else {
	$wporg_jobs_blocks_page = $wporg_jobs_blocks_result['page'];
}
$wporg_jobs_blocks_people = (array) $wporg_jobs_blocks_result['candidates'];

if ( ! $wporg_jobs_blocks_people && '' === $wporg_jobs_blocks_search ) {
	return;
}

$wporg_jobs_blocks_avatar = array(
	'grid'    => 80,
	'compact' => 64,
	'list'    => 32,
);
$wporg_jobs_blocks_size   = $wporg_jobs_blocks_avatar[ $wporg_jobs_blocks_variant ];
$wporg_jobs_blocks_new    = '<span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'wporg-jobs-blocks' ) . '</span>';

$wporg_jobs_blocks_items = array();
foreach ( $wporg_jobs_blocks_people as $wporg_jobs_blocks_person ) {
	if ( empty( $wporg_jobs_blocks_person->user_login ) || empty( $wporg_jobs_blocks_person->profile_url ) ) {
		continue;
	}

	$wporg_jobs_blocks_role    = isset( $wporg_jobs_blocks_person->current_role ) ? trim( (string) $wporg_jobs_blocks_person->current_role ) : '';
	$wporg_jobs_blocks_company = isset( $wporg_jobs_blocks_person->current_company ) ? trim( (string) $wporg_jobs_blocks_person->current_company ) : '';
	if ( '' === $wporg_jobs_blocks_role && '' === $wporg_jobs_blocks_company && ! empty( $wporg_jobs_blocks_person->positions[0] ) ) {
		$wporg_jobs_blocks_role    = isset( $wporg_jobs_blocks_person->positions[0]->role ) ? (string) $wporg_jobs_blocks_person->positions[0]->role : '';
		$wporg_jobs_blocks_company = isset( $wporg_jobs_blocks_person->positions[0]->company ) ? (string) $wporg_jobs_blocks_person->positions[0]->company : '';
	}

	$wporg_jobs_blocks_img  = sprintf(
		'<img class="wporg-jobs-open-to-work__avatar" src="%1$s" alt="" width="%2$d" height="%2$d" loading="lazy" />',
		esc_url( 'https://wordpress.org/grav-redirect.php?user=' . rawurlencode( (string) $wporg_jobs_blocks_person->user_login ) . '&s=' . $wporg_jobs_blocks_size ),
		$wporg_jobs_blocks_size
	);
	$wporg_jobs_blocks_name = '<span class="wporg-jobs-open-to-work__name">' . esc_html( $wporg_jobs_blocks_person->display_name ?? $wporg_jobs_blocks_person->user_login ) . '</span>';

	if ( 'list' === $wporg_jobs_blocks_variant ) {
		$wporg_jobs_blocks_body = $wporg_jobs_blocks_img . $wporg_jobs_blocks_name;
	} else {
		$wporg_jobs_blocks_img  = sprintf(
			'<span class="wporg-jobs-open-to-work__photo%1$s">%2$s</span>',
			empty( $wporg_jobs_blocks_person->show_badge ) ? '' : ' has-badge',
			$wporg_jobs_blocks_img
		);
		$wporg_jobs_blocks_meta = '';
		if ( '' !== $wporg_jobs_blocks_role || '' !== $wporg_jobs_blocks_company ) {
			$wporg_jobs_blocks_meta = '<span class="wporg-jobs-open-to-work__role">' . esc_html( $wporg_jobs_blocks_role )
				. ( '' !== $wporg_jobs_blocks_company ? ' <span class="wporg-jobs-open-to-work__company">' . esc_html( $wporg_jobs_blocks_company ) . '</span>' : '' )
				. '</span>';
		}
		$wporg_jobs_blocks_body = $wporg_jobs_blocks_img
			. '<span class="wporg-jobs-open-to-work__info">' . $wporg_jobs_blocks_name . $wporg_jobs_blocks_meta . '</span>'
			. '<span class="wporg-jobs-open-to-work__arrow" aria-hidden="true">&#8594;</span>';
	}

	$wporg_jobs_blocks_items[] = sprintf(
		'<li class="wporg-jobs-open-to-work__person"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s%3$s</a></li>',
		esc_url( $wporg_jobs_blocks_person->profile_url ),
		$wporg_jobs_blocks_body,
		$wporg_jobs_blocks_new
	);
}

/**
 * Filters the rendered people of the Open to Work block.
 *
 * @param string[] $items   One <li> per person.
 * @param string   $variant Layout: grid, compact or list.
 */
$wporg_jobs_blocks_items = (array) apply_filters( 'wporg_jobs_blocks_open_to_work_items', $wporg_jobs_blocks_items, $wporg_jobs_blocks_variant );

$wporg_jobs_blocks_url  = get_permalink() ? get_permalink() : home_url( '/' );
$wporg_jobs_blocks_form = '';
if ( $wporg_jobs_blocks_searchable ) {
	$wporg_jobs_blocks_id     = wp_unique_id( 'wporg-jobs-open-to-work-search-' );
	$wporg_jobs_blocks_hidden = '';

	// A GET form drops the query string of its action, which plain permalinks rely on.
	wp_parse_str( (string) wp_parse_url( $wporg_jobs_blocks_url, PHP_URL_QUERY ), $wporg_jobs_blocks_url_args );
	foreach ( $wporg_jobs_blocks_url_args as $wporg_jobs_blocks_key => $wporg_jobs_blocks_value ) {
		$wporg_jobs_blocks_hidden .= sprintf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $wporg_jobs_blocks_key ), esc_attr( $wporg_jobs_blocks_value ) );
	}

	$wporg_jobs_blocks_terms = array(
		'developer' => __( 'Developers', 'wporg-jobs-blocks' ),
		'design'    => __( 'Design', 'wporg-jobs-blocks' ),
		'writer'    => __( 'Writing', 'wporg-jobs-blocks' ),
		'marketing' => __( 'Marketing', 'wporg-jobs-blocks' ),
		'support'   => __( 'Support', 'wporg-jobs-blocks' ),
	);
	$wporg_jobs_blocks_links = '';
	foreach ( $wporg_jobs_blocks_terms as $wporg_jobs_blocks_term => $wporg_jobs_blocks_label ) {
		$wporg_jobs_blocks_links .= sprintf(
			'<li><a href="%1$s"%2$s>%3$s</a></li>',
			esc_url( add_query_arg( 'otw', $wporg_jobs_blocks_term, $wporg_jobs_blocks_url ) . '#candidates' ),
			$wporg_jobs_blocks_term === $wporg_jobs_blocks_search ? ' aria-current="true"' : '',
			esc_html( $wporg_jobs_blocks_label )
		);
	}

	$wporg_jobs_blocks_status = '';
	if ( '' !== $wporg_jobs_blocks_search ) {
		$wporg_jobs_blocks_total  = (int) $wporg_jobs_blocks_result['total'];
		$wporg_jobs_blocks_status = sprintf(
			'<p class="wporg-jobs-open-to-work__status">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html(
				$wporg_jobs_blocks_total
					/* translators: 1: number of people, 2: search term. */
					? sprintf( _n( '%1$s person matches “%2$s”.', '%1$s people match “%2$s”.', $wporg_jobs_blocks_total, 'wporg-jobs-blocks' ), number_format_i18n( $wporg_jobs_blocks_total ), $wporg_jobs_blocks_search )
					/* translators: %s: search term. */
					: sprintf( __( 'Nobody matches “%s”.', 'wporg-jobs-blocks' ), $wporg_jobs_blocks_search )
			),
			esc_url( $wporg_jobs_blocks_url . '#candidates' ),
			esc_html__( 'Show everyone', 'wporg-jobs-blocks' )
		);
	}

	$wporg_jobs_blocks_form = sprintf(
		'<form class="wporg-jobs-open-to-work__search" role="search" method="get" action="%1$s">%2$s<label class="screen-reader-text" for="%3$s">%4$s</label><input type="search" id="%3$s" name="otw" value="%5$s" placeholder="%6$s" maxlength="100" /><button type="submit" class="wp-element-button">%7$s</button></form><ul class="wporg-jobs-open-to-work__quick-links">%8$s</ul>%9$s',
		esc_url( $wporg_jobs_blocks_url . '#candidates' ),
		$wporg_jobs_blocks_hidden,
		esc_attr( $wporg_jobs_blocks_id ),
		esc_html__( 'Search people open to work', 'wporg-jobs-blocks' ),
		esc_attr( $wporg_jobs_blocks_search ),
		esc_attr__( 'Name, role or company', 'wporg-jobs-blocks' ),
		esc_html__( 'Search', 'wporg-jobs-blocks' ),
		$wporg_jobs_blocks_links,
		$wporg_jobs_blocks_status
	);
}

$wporg_jobs_blocks_pagination = '';
$wporg_jobs_blocks_pages      = (int) $wporg_jobs_blocks_result['pages'];
if ( '' === $wporg_jobs_blocks_search ) {
	$wporg_jobs_blocks_pages = min( 100, $wporg_jobs_blocks_pages ); // The candidates helper serves pages 1-100.
}
if ( $wporg_jobs_blocks_paged && $wporg_jobs_blocks_pages > 1 ) {
	if ( '' !== $wporg_jobs_blocks_search ) {
		$wporg_jobs_blocks_url = add_query_arg( 'otw', rawurlencode( $wporg_jobs_blocks_search ), $wporg_jobs_blocks_url );
	}
	$wporg_jobs_blocks_link = static function ( int $page, string $label, bool $enabled ) use ( $wporg_jobs_blocks_url ): string {
		if ( ! $enabled ) {
			return '<span class="wporg-jobs-open-to-work__page is-disabled">' . $label . '</span>';
		}
		$url = add_query_arg( 'cp', $page, $wporg_jobs_blocks_url ) . '#candidates';
		return '<a class="wporg-jobs-open-to-work__page" href="' . esc_url( $url ) . '">' . $label . '</a>';
	};

	$wporg_jobs_blocks_pagination = sprintf(
		'<nav class="wporg-jobs-open-to-work__pagination" aria-label="%1$s">%2$s<span class="wporg-jobs-open-to-work__page-info">%3$s</span>%4$s</nav>',
		esc_attr__( 'People open to work, pages', 'wporg-jobs-blocks' ),
		$wporg_jobs_blocks_link( $wporg_jobs_blocks_page - 1, '&larr; ' . esc_html__( 'Previous', 'wporg-jobs-blocks' ), $wporg_jobs_blocks_page > 1 ),
		/* translators: 1: current page, 2: total pages. */
		esc_html( sprintf( __( 'Page %1$s of %2$s', 'wporg-jobs-blocks' ), number_format_i18n( $wporg_jobs_blocks_page ), number_format_i18n( $wporg_jobs_blocks_pages ) ) ),
		$wporg_jobs_blocks_link( $wporg_jobs_blocks_page + 1, esc_html__( 'Next', 'wporg-jobs-blocks' ) . ' &rarr;', $wporg_jobs_blocks_page < $wporg_jobs_blocks_pages )
	);
}

printf(
	'<div %1$s>%2$s<ul class="wporg-jobs-open-to-work__people">%3$s</ul>%4$s</div>',
	wp_kses_data( get_block_wrapper_attributes( array( 'class' => 'is-variant-' . $wporg_jobs_blocks_variant ) ) ),
	$wporg_jobs_blocks_form, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	implode( '', $wporg_jobs_blocks_items ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item is escaped above.
	$wporg_jobs_blocks_pagination // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
);
