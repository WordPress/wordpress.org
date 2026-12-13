import type { StepDefinition } from '@wp-playground/client';
import manifest from './demo-media.json';
import demoVersion from './demo-version.json';

/**
 * The demo content's images, which live in assets/demo/media/.
 *
 * An export (assets/demo/…/content.xml) names each image by address, and WordPress
 * downloads it while importing. It can't download from this page's address, though:
 * the site runs at Playground's, and a browser only lets it fetch from hosts that
 * allow other sites to. So this page downloads the images instead and puts them
 * in the site's files, and the exports use a made-up address that the site answers
 * from those files. `bin/localize-demo-media.py` prepares the exports that way, and
 * writes the list of each one's images (demo-media.json) and the mark that goes on
 * the files' addresses (demo-version.json).
 */
/** An export in assets/demo/, by its path there. */
export type DemoExport = keyof typeof manifest;

/**
 * The address of a file in assets/demo/, given its path there ("metis/metis.zip").
 * It carries a mark that changes whenever any of the demo's files do, so that a new
 * version of this script is never handed an older copy of one that a browser kept.
 */
export function demoUrl( origin: string, path: string ) {
	return `${ origin }/demo/${ path }?ver=${ demoVersion.version }`;
}

const MEDIA_ADDRESS = 'https://media.try-wordpress.invalid/';
const MEDIA_FOLDER = '/tmp/try-media';
const ANSWERER = '/wordpress/wp-content/mu-plugins/trywp-demo-media.php';

/**
 * Imports one of the exports, by its path in assets/demo/ ("ipsum/content.xml"),
 * along with its images.
 */
export function importDemoContentSteps(
	origin: string,
	path: DemoExport,
	options: { authorsMode?: 'create'; importUsers?: boolean } = {}
): StepDefinition[] {
	return [
		{ step: 'mkdir', path: MEDIA_FOLDER },
		...manifest[ path ].map( ( file ): StepDefinition => ( {
			step: 'writeFile',
			path: `${ MEDIA_FOLDER }/${ file }`,
			data: {
				resource: 'url',
				url: demoUrl( origin, `media/${ file }` ),
			},
		} ) ),
		{
			step: 'writeFile',
			path: ANSWERER,
			data: `<?php
// Added by Try WordPress: answers requests for the demo content's images from the copies in ${ MEDIA_FOLDER }.
add_filter('pre_http_request', function ($response, $args, $url) {
  if (strpos($url, '${ MEDIA_ADDRESS }') !== 0) return $response;
  $file = '${ MEDIA_FOLDER }/' . basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
  if (!is_readable($file)) return new WP_Error('http_404', 'Not Found');
  $streamed = !empty($args['stream']) && !empty($args['filename']);
  if ($streamed) copy($file, $args['filename']);
  return [
    'headers' => ['content-length' => (string) filesize($file), 'content-type' => (string) wp_check_filetype($file)['type']],
    'body' => $streamed ? '' : file_get_contents($file),
    'response' => ['code' => 200, 'message' => 'OK'],
    'cookies' => [],
    'filename' => $streamed ? $args['filename'] : null,
  ];
}, 10, 3);
`,
		},
		{
			step: 'importWxr',
			file: {
				resource: 'url',
				url: demoUrl( origin, path ),
			},
			...options,
		},
		{
			step: 'runPHP',
			code: `<?php
// The import points a post's pictures at the copies it made, but not its sound or video. Point those too.
require '/wordpress/wp-load.php';
global $wpdb;
$copies = [];
foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {
  $copies['${ MEDIA_ADDRESS }' . wp_basename(get_attached_file($id))] = wp_get_attachment_url($id);
}
$like = '%' . $wpdb->esc_like('${ MEDIA_ADDRESS }') . '%';
foreach ($wpdb->get_results($wpdb->prepare("SELECT ID, post_content FROM $wpdb->posts WHERE post_content LIKE %s", $like)) as $post) {
  $wpdb->update($wpdb->posts, ['post_content' => strtr($post->post_content, $copies)], ['ID' => $post->ID]);
  clean_post_cache($post->ID);
}
foreach ($wpdb->get_results($wpdb->prepare("SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE meta_key = 'enclosure' AND meta_value LIKE %s", $like)) as $meta) {
  $wpdb->update($wpdb->postmeta, ['meta_value' => strtr($meta->meta_value, $copies)], ['meta_id' => $meta->meta_id]);
}
wp_cache_flush();
`,
		},
		{ step: 'rm', path: ANSWERER },
		{ step: 'rmdir', path: MEDIA_FOLDER },
	];
}
