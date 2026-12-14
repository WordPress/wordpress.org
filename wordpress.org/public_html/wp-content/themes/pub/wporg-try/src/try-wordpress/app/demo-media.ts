import type { StepDefinition } from '@wp-playground/client';
import manifest from './demo-media.json';
import demoVersion from './demo-version.json';

const EXPORT = 'ipsum/content.xml';

function demoUrl( origin: string, path: string ) {
	return `${ origin }/demo/${ path }?ver=${ demoVersion.version }`;
}

const MEDIA_ADDRESS = 'https://media.try-wordpress.invalid/';
const MEDIA_FOLDER = '/tmp/try-media';
const ANSWERER = '/wordpress/wp-content/mu-plugins/trywp-demo-media.php';

export function importDemoContentSteps( origin: string ): StepDefinition[] {
	return [
		{ step: 'mkdir', path: MEDIA_FOLDER },
		...manifest[ EXPORT ].map( ( file ): StepDefinition => ( {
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
				url: demoUrl( origin, EXPORT ),
			},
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
