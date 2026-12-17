<?php
/**
 * Media import for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

// Added by Try WordPress: answers requests for the demo content's images from the copies in /tmp/try-media.
add_filter(
	'pre_http_request',
	function ( $response, $args, $url ) {
		if ( strpos( $url, 'https://media.try-wordpress.invalid/' ) !== 0 ) {
			return $response;
		}
		$file = '/tmp/try-media/' . basename( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( ! is_readable( $file ) ) {
			return new WP_Error( 'http_404', 'Not Found' );
		}
		$streamed = ! empty( $args['stream'] ) && ! empty( $args['filename'] );
		if ( $streamed ) {
			copy( $file, $args['filename'] );
		}
		return [
			'headers'  => [
				'content-length' => (string) filesize( $file ),
				'content-type'   => (string) wp_check_filetype( $file )['type'],
			],
			'body'     => $streamed ? '' : file_get_contents( $file ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file inside Playground.
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => $streamed ? $args['filename'] : null,
		];
	},
	10,
	3
);
