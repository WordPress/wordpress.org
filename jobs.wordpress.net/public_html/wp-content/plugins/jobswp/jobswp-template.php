<?php

defined( 'ABSPATH' ) or die();

/**
 * Marks a job's apply link as coming from the job board, so the hiring side can tell.
 *
 * Web links get `utm` parameters, unless the poster already set some. Email links get a
 * default subject, and a body that asks for the listing's URL.
 *
 * @param string $apply_url A `mailto:` or web address to apply at.
 * @param int    $post_id   Job ID.
 * @return string
 */
function jobswp_add_apply_referral( $apply_url, $post_id ) {
	if ( '' === $apply_url || 'mailto:' === $apply_url ) {
		return $apply_url;
	}

	if ( str_starts_with( $apply_url, 'mailto:' ) ) {
		$subject = sprintf(
			/* translators: %s: Job title. */
			__( 'Job Application: %s', 'jobswp' ),
			html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		);
		$body = sprintf(
			/* translators: %s: URL of the job listing. */
			__( 'Please include the URL of the job you’re applying for: %s', 'jobswp' ),
			get_permalink( $post_id )
		) . "\r\n" . __( 'Please ensure that you include all details that have been requested in the listing by the poster.', 'jobswp' );

		return $apply_url . '?subject=' . rawurlencode( $subject ) . '&body=' . rawurlencode( $body );
	}

	// Appended by hand: add_query_arg() rewrites the poster's parameters, turning `entry.1` into `entry_1`.
	list( $url, $fragment ) = array_pad( explode( '#', $apply_url, 2 ), 2, null );

	// Only the link's own parameters count, not those of an address passed in one of them.
	$query = str_contains( $url, '?' ) ? explode( '?', $url, 2 )[1] : '';
	foreach ( explode( '&', $query ) as $pair ) {
		if ( str_starts_with( strtolower( urldecode( explode( '=', $pair, 2 )[0] ) ), 'utm_' ) ) {
			return $apply_url;
		}
	}

	$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . 'utm_source=jobs.wordpress.net&utm_medium=referral';

	return null === $fragment ? $url : "$url#$fragment";
}

/**
 * Returns the value of a job's meta field, for display.
 *
 * @param int $post_id The post ID
 * @param string $meta_key The field name/key
 * @return string
 */
function jobswp_get_job_meta( $post_id, $meta_key ) {
	$val = get_post_meta( $post_id, $meta_key, true );
	$val = apply_filters( 'jobswp_metadata_raw', $val, $post_id, $meta_key );
	$val = Jobs_Dot_WP::validate_job_field( $meta_key, $val );

	switch ( $meta_key ) :
		case 'location':
			$val = empty( $val ) ? 'N/A' : esc_html( $val );
			break;
		case 'jobtype':
			if ( 'ppt' == $val )
				$val = 'Project';
			elseif ( 'ft' == $val )
				$val = 'Full Time';
			elseif ( 'pt' == $val )
				$val = 'Part Time';
			else
				$val = 'N/A';
			break;
		case 'howtoapply':
			$method = get_post_meta( $post_id, 'howtoapply_method', true );
			// For older jobs that didn't define howtoapply_method explicitly, figure it out
			if ( ! $method ) {
				if ( 0 < strpos( $val, '@' ) )
					$method = 'email';
				elseif ( 0 === strpos( $val, 'http' ) )
					$method = 'web';
				else
					$method = 'phone';
			}
			if ( 'email' == $method ) {
				$val = sprintf(
					/* translators: %s: mailto link wrapping the word "email". */
					__( 'Via %s', 'jobswp' ),
					sprintf( '<a href="%s">email</a>', esc_attr( 'mailto:' . sanitize_email( $val ) ) )
				);
			} elseif ( 'web' == $method ) {
				// Prepend 'http://' if no protocol was specified by job poster
				if ( 0 !== strpos( $val, 'http' ) )
					$val = 'http://' . $val;
				$val = sprintf(
					/* translators: %s: Link wrapping the words "web form". */
					__( 'Via %s', 'jobswp' ),
					sprintf(
						'<a href="%s" rel="nofollow ugc noopener">web form</a>',
						esc_url( $val )
					)
				);
			} else {
				$val = esc_html( $val );
			}
			break;
		default:
			$val = esc_html( $val );
	endswitch;

	return apply_filters( 'jobswp_metadata', $val, $post_id, $meta_key );
}

/**
 * Outputs the "table" section header for a given job category.
 *
 * @param string $before Text to appear before the header
 * @param string $after Text to appear after the header
 * @param int $jobscnt Count of jobs in the given job category/section
 * @param WP_Category|null $category The job category, if a job category
 * @return string
 */
function jobswp_archive_header( $before = '', $after = '', $jobscnt = 0, $category = null ) {
	$output = '<div class="row row-head">';
	$link = $before;
	if ( $category ) {
		$link .= sprintf(
			'<a href="%1$s" title="%2$s"></a> <a href="%3$s" title="%4$s">%5$s</a>',
			esc_url( get_term_feed_link( $category->term_id, $category->taxonomy ) ),
			esc_attr( $category->name ),
			esc_url( get_term_link( $category, 'job_category' ) ),
			/* translators: %s: Job category name. */
			esc_attr( sprintf( __( 'View all jobs listed under %s', 'jobswp' ), $category->name ) ),
			esc_html( apply_filters( 'list_cats', $category->name, $category ) )
		);
	}

	$orig_jobscnt = $jobscnt;
	if ( is_search() ) {
		$feed_link = get_search_feed_link();
		$jobscnt = '';
	} else {
		$feed_link = get_term_feed_link( $category->term_id, $category->taxonomy );
		$jobscnt = sprintf( _n( '%d job', '%d jobs', $jobscnt, 'jobswp' ), $jobscnt );
	}

	$link .= " <span class='posts-count'>($orig_jobscnt)</span> $after";
	$output .= $link;
	$output .= '<div class="jobs-count">';

	$output .= '<a href="' . esc_url( $feed_link ) . '">RSS</a> <span>' . $jobscnt . '</span></div>
		</div>
		<div class="row job-list-col-labels">
			<div class="job-date">Date Posted</div>
			<div class="job-title">Job Title</div>
			<div class="job-type">Job Type</div>
			<div class="job-location">Location</div>
		</div>';

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Field and help-text markup assembled by the template helpers.
	echo $output;
}

/**
 * Outputs the text field input and surrounding markup.
 *
 * @param string $field_name  The field name/key.
 * @param string $field_label The label text.
 * @param bool   $required    Is the field a required input? Default false.
 * @param string $type        The HTML5 input type. Default 'text'.
 * @param string $help_text   Help text for the input. Default ''.
 * @return string
 */
function jobswp_text_field( $field_name, $field_label, $required = false, $type = 'text', $help_text = '' ) {
	echo '<div class="post-job-input post-job-input-' . esc_attr( $field_name ) . '">' . "\n";
	echo '<label for="' . esc_attr( $field_name ) . '">' . esc_html( $field_label ) . ( $required ? '*' : '' ) . "</label>\n";

	$html5_input_types = array( 'color', 'date', 'datetime', 'datetime-local', 'email', 'month', 'number',
		'range', 'search', 'tel', 'time', 'url', 'week' );
	if ( ! in_array( $type, $html5_input_types ) )
		$type = 'text';

	$classes = $required ? jobswp_required_field_classes( $field_name ) : '';
	printf(
		'<input type="%s" name="%s" id="%s" class="%s" %s%s />' . "\n",
		esc_attr( $type ),
		esc_attr( $field_name ),
		esc_attr( $field_name ),
		esc_attr( $classes ),
		jobswp_field_value( $field_name ),
		( $required ? ' required' : '' )
	);

	if ( $help_text ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Field and help-text markup assembled by the template helpers.
		echo '<div class="job-help-text">' . $help_text . "</div>\n";
	}

	echo "</div>\n";
}

/**
 * Returns the classes for a required field.
 *
 * Takes into consideration if it is called during a POST. If so and the field
 * is not defined or is blank, then 'lacks-input' is also assigned.
 *
 * @param string $field The field name/key
 * @return string Space-separated string of classes
 */
function jobswp_required_field_classes( $field ) {
	$classes = 'required';
	if ( $_POST && ( ! isset( $_POST[ $field ] ) || '' == trim( $_POST[ $field ] ) ) )
		$classes .= ' lacks-input';
	return $classes;
}

/**
 * Returns the appropriate field value markup for use in appropriate form field.
 *
 * Returns a complete attribute pair (`value='…'`), or selected() output for the
 * select fields, meant to be echoed between attributes inside a tag rather than
 * inside an attribute's quotes. The value is run through esc_attr(). Returns
 * nothing when there is no submitted value. The job description is not handled
 * here because it carries HTML; see jobswp_field_description_value().
 *
 * @param string $field Field name/key
 * @param string $option_value Related value, if appropriate. (e.g. the other
 *  value to compare against for selected() or checked())
 * @return string
 */
function jobswp_field_value( $field, $option_value = '' ) {
	$val = '';

	if ( $_POST && isset( $_POST[ $field ] ) && ! empty( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Display-only form redisplay.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Slashes are stripped and the value is escaped on the same line.
		$val = esc_attr( trim( strip_tags( stripslashes( $_POST[ $field ] ) ) ) );
	}

	// Output appropriate attribute based on field type
	if ( $val ) {
		if ( in_array( $field, array( 'category', 'howtoapply_method', 'jobtype' ) ) )
			return selected( $val, $option_value, false );
		else
			return "value='$val'";
	}
}

/**
 * Returns the submitted job description, with its allowed HTML preserved.
 *
 * The return value is kses-filtered HTML meant for an element body. It carries
 * unescaped quotes, so unlike jobswp_field_value() it must never be printed
 * into an attribute.
 *
 * @return string
 */
function jobswp_field_description_value() {
	$field = 'job_description';

	if ( $_POST && isset( $_POST[ $field ] ) && ! empty( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Display-only form redisplay.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- wp_filter_kses() unslashes and kses-filters the value, then re-slashes it; the outer stripslashes() undoes that.
		return stripslashes( wp_filter_kses( trim( $_POST[ $field ] ) ) );
	}

	return '';
}

/**
 * Gets the list of allowed HTML tags.
 *
 * Like WP's allowed_tags(), but gets the allowed tags via wp_kses_allowed_html() instead
 * of using the global $allowedtags.
 *
 * @return string Displayable string of acceptable tags (e.g. "<tag1> <tag2 attr=''> <tag3>")
 */
function jobswp_allowed_tags() {
	$allowed = '';
	$allowedtags = wp_kses_allowed_html();
	ksort( $allowedtags );
	foreach ( (array) $allowedtags as $tag => $attributes ) {
		$allowed .= '<'.$tag;
		if ( 0 < count( $attributes ) ) {
			foreach ( $attributes as $attribute => $limits ) {
				$allowed .= ' '.$attribute.'=""';
			}
		}
		$allowed .= '> ';
	}
	return htmlentities( $allowed );
}

/**
 * Returns the list of supported how-to-apply methods.
 *
 * @return array<string, string> List of how-to-apply methods, with the key being
 *                               the method and the value being the label.
 */
function jobswp_get_howtoapply_methods() {
	return [
		'email' => __( 'Email', 'jobswp' ),
		'web'   => __( 'Online Form', 'jobswp' ),
	];
}
