<?php
/**
 * Imports Trac timeline activity into the Trac tables.
 *
 * @package WordPressdotorg\Trac\Watcher
 */

namespace WordPressdotorg\Trac\Watcher\Trac;

use SimpleXmlElement;
use function WordPressdotorg\Trac\Watcher\SVN\get_svns;

add_action( 'import_trac_feeds', __NAMESPACE__ . '\import_trac_feeds' );

/**
 * Imports the timeline of every Trac that has a table.
 */
function import_trac_feeds() {
	foreach ( get_svns() as $svn ) {
		if ( empty( $svn['trac'] ) || empty( $svn['trac_table'] ) ) {
			continue;
		}

		import_trac_feed( $svn );
	}
}

/**
 * How many timeline items to ask Trac for, in order.
 *
 * Each poll starts with the smallest request and asks for more only when every item it got is new,
 * which means older items it hasn't seen yet may lie beyond it. Trac rounds the timeline's `from`
 * date to the end of the day, so a larger `max` is the only way to reach further back within a day.
 */
const FEED_LIMITS = [ 50, 250, 1000 ];

/**
 * Imports the timeline items of a Trac that aren't in its table yet.
 *
 * @param array $svn The SVN details, from get_svns().
 */
function import_trac_feed( $svn ) {
	global $wpdb;

	$trac_table = $svn['trac_table']; // Not user input, safe.
	$new_items  = [];

	foreach ( FEED_LIMITS as $limit ) {
		$items = fetch_trac_feed( $svn['trac'], $limit );
		if ( null === $items ) {
			// Keep what a smaller request found, so a failed larger one is never worse than not trying.
			break;
		}

		// A feed shorter than requested holds everything in its date range.
		$caught_up = count( $items ) < $limit;

		foreach ( $items as $item ) {
			$fields = parse_trac_feed_item( $item, $svn );

			if ( isset( $new_items[ $fields['md5_id'] ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from get_svns().
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT md5_id FROM {$trac_table} WHERE md5_id = %s LIMIT 1", $fields['md5_id'] ) ) ) {
				// If this entry is already in our database, that means all the previous ones should be too.
				$caught_up = true;
				break;
			}

			$new_items[ $fields['md5_id'] ] = $fields;
		}

		if ( $caught_up ) {
			break;
		}
	}

	// Oldest first, so a run that stops part way never leaves a gap behind the newest entry.
	$new_items = array_reverse( $new_items );
	usort( $new_items, static fn( $a, $b ) => strcmp( $a['pubdate'], $b['pubdate'] ) );

	foreach ( $new_items as $fields ) {
		$wpdb->insert(
			$trac_table,
			$fields
		);
	}
}

/**
 * Fetches the newest items from a Trac timeline feed.
 *
 * @param string $trac  The Trac URL.
 * @param int    $limit How many items to ask for.
 * @return SimpleXmlElement[]|null The items, newest first, or null when the feed couldn't be fetched.
 */
function fetch_trac_feed( $trac, $limit ) {
	$feed_url = $trac . '/timeline?ticket=on&changeset=on&milestone=on&wiki=on&max=' . (int) $limit . '&daysback=5&format=rss';

	$response = wp_remote_get( $feed_url, array( 'timeout' => 60 ) );
	$feed     = wp_remote_retrieve_body( $response );
	if ( ! $feed || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	try {
		$xml = new SimpleXmlElement( $feed );
	} catch ( \Exception $e ) {
		return null;
	}

	if ( ! isset( $xml->channel ) ) {
		return null;
	}

	$items = [];
	foreach ( $xml->channel->item as $item ) {
		$items[] = $item;
	}

	return $items;
}

/**
 * Converts a Trac feed item into a row for the Trac table.
 *
 * @param SimpleXmlElement $item The feed item.
 * @param array            $svn  The SVN details.
 * @return array
 */
function parse_trac_feed_item( $item, $svn ) {
	$dc = $item->children( 'http://purl.org/dc/elements/1.1/' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Must hash exactly as stored rows were; pubDate is the RSS element name.
	$md5_id = md5( strip_tags( $item->title . $dc->creator . $item->pubDate ) );

	$description = (string) $item->description;
	// Trac RSS feeds include a `…` in the changes list..
	$description = str_replace( '<li>…</li>', '', $description );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Keeps links, which wp_strip_all_tags() can't.
	$description = trim( strip_tags( $description, '<a><strike>' ) );

	$fields = [
		'md5_id'      => $md5_id,
		'description' => $description,
		'summary'     => (string) $item->summary,
		'category'    => (string) $item->category,
		'username'    => (string) $dc->creator,
		'link'        => (string) $item->link,
		'pubdate'     => gmdate( 'Y-m-d H:i:s', strtotime( (string) $item->pubDate ) ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- RSS element name.
		'title'       => (string) $item->title,
	];

	if ( 'plugins' === $svn['slug'] && 'changeset' === (string) $item->category ) {
		// The slug is the first line before the first '/'.
		$fields['slug'] = explode( '/', explode( "\n", $description )[0] )[0];
	}

	return $fields;
}

/**
 * Converts a Trac commit message or comment to HTML.
 *
 * @param string $message The Trac markup.
 * @return string The HTML.
 */
function format_trac_markup( $message ) {
	$message = esc_html( $message );

	// Convert some Trac markdown to HTML.
	$message = preg_replace( '!`(.*?)`!i', '<code>$1</code>', $message );
	$message = preg_replace( '!{{{(.*?)}}}!sm', '<code>$1</code>', $message );
	$message = preg_replace( '!\[([^] ]+) ([^]]+)\]!i', '<a href="$1">$2</a>', $message );

	// Mark up the text, using functions we want, rather than `the_content` as it has many filters that don't strictly apply.
	$message = wptexturize( $message );
	$message = wpautop( $message );
	$message = make_clickable( $message );

	// Link tickets and changesets.
	if ( function_exists( 'markup_wporg_links' ) ) {
		$message = markup_wporg_links( $message );
	}

	// Ensure nothing funny is in the output.
	$message = wp_kses_post( $message );

	return $message;
}
