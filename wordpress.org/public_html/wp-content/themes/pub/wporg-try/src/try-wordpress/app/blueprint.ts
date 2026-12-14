import type {
	Blueprint,
	StepDefinition,
	SupportedPHPVersion,
} from '@wp-playground/client';
import type { TryConfig } from './config';
import { importDemoContentSteps } from './demo-media';
import { adminBarStep } from './admin-bar';
import { previewTabsStep } from './preview-tabs';

function ipsumSteps( origin: string ): StepDefinition[] {
	return [
		removeDefaultContentStep,
		{
			step: 'setSiteOptions',
			// The logo is an image in the demo content, set by its ID there, as in Ipsum's own blueprint.
			options: {
				blogname: 'Ipsum',
				blogdescription: 'Until real words arrive',
				site_logo: 78,
			},
		},
		// Ipsum comes with WordPress from 7.2 on, the oldest release this site runs on.
		{
			step: 'activateTheme',
			themeFolderName: 'ipsum',
		},
		...importDemoContentSteps( origin ),
		emptyTrashStep,
	];
}

/**
 * Remove WordPress's default content (Hello world, Sample Page, the draft Privacy
 * Policy). Runs before the blueprint's steps, so content they import under the same
 * slugs is kept.
 */
const removeDefaultContentStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
foreach ([['hello-world', 'post'], ['sample-page', 'page'], ['privacy-policy', 'page']] as [$slug, $type]) {
  $post = get_page_by_path($slug, OBJECT, $type);
  if ($post) wp_delete_post($post->ID, true);
}
update_option('wp_page_for_privacy_policy', 0);`,
};

/**
 * Show the visitor's account as "Administrator" ("Howdy, Administrator", post bylines).
 * Its login stays `admin`, which Playground's auto-login signs in with.
 */
const nameAccountStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
$user = get_user_by('login', 'admin');
if ($user) wp_update_user(['ID' => $user->ID, 'display_name' => 'Administrator', 'nickname' => 'Administrator']);`,
};

/**
 * Gives that account a Wapuu, WordPress's mascot, as its picture: in the admin bar, on
 * its profile, and beside its posts and comments. WordPress would otherwise ask Gravatar,
 * which has nothing for Playground's made-up address. The picture is assets/avatar/wapuu.png,
 * the original Wapuu by Kazuko Kaneuchi (GPL-2.0-or-later, github.com/jawordpressorg/wapuu).
 * It's copied into WordPress, which then serves it itself: a site can't always load a
 * picture from this page's address (a browser won't let it reach a local dev server).
 */
function wapuuAvatarSteps( origin: string ): StepDefinition[] {
	return [
		{
			step: 'writeFile',
			path: '/wordpress/wp-content/mu-plugins/trywp-wapuu-avatar.png',
			data: { resource: 'url', url: `${ origin }/avatar/wapuu.png` },
		},
		{
			step: 'writeFile',
			path: '/wordpress/wp-content/mu-plugins/trywp-wapuu-avatar.php',
			data: `<?php
// Added by Try WordPress: a Wapuu as the Administrator account's picture.
add_filter('pre_get_avatar_data', function ($args, $id_or_email) {
  $user = false;
  if (is_numeric($id_or_email)) $user = get_user_by('id', (int) $id_or_email);
  elseif ($id_or_email instanceof WP_User) $user = $id_or_email;
  elseif ($id_or_email instanceof WP_Post) $user = get_user_by('id', (int) $id_or_email->post_author);
  elseif ($id_or_email instanceof WP_Comment) $user = $id_or_email->user_id ? get_user_by('id', (int) $id_or_email->user_id) : get_user_by('email', $id_or_email->comment_author_email);
  elseif (is_string($id_or_email)) $user = get_user_by('email', $id_or_email);
  if ($user && $user->user_login === 'admin') {
    $args['url'] = WPMU_PLUGIN_URL . '/trywp-wapuu-avatar.png';
    $args['found_avatar'] = true;
  }
  return $args;
}, 10, 2);
`,
		},
	];
}

/** Empty the trash after the blueprint's steps, since demo content can import trashed posts. */
const emptyTrashStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
$trashed = get_posts(['post_type' => get_post_types(), 'post_status' => 'trash', 'numberposts' => -1, 'fields' => 'ids']);
foreach ($trashed as $id) wp_delete_post($id, true);`,
};

/** The WordPress and PHP versions a site runs. */
export type TryVersions = { wp: string; php: SupportedPHPVersion };

/** The latest WordPress release, which has had Ipsum since 7.2. */
export const DEFAULT_VERSIONS: TryVersions = { wp: 'latest', php: '8.3' };

/** Playground's PHP versions (checked against its SupportedPHPVersion type). */
const PHP_VERSIONS: readonly SupportedPHPVersion[] = [
	'8.5',
	'8.4',
	'8.3',
	'8.2',
	'8.1',
	'8.0',
	'7.4',
];

/**
 * The versions to run, from the page's query, as on playground.wordpress.net:
 * `?wp=` takes a release ("6.8"), "beta", or "nightly"; `?php=` a PHP version ("8.2").
 * Anything else falls back to the defaults.
 */
export function getRequestedVersions( search: string ): TryVersions {
	const params = new URLSearchParams( search );
	const wp = params.get( 'wp' )?.trim().toLowerCase();
	const php = PHP_VERSIONS.find( ( v ) => v === params.get( 'php' )?.trim() );
	return {
		wp:
			wp && /^(latest|beta|trunk|nightly|\d+\.\d+)$/.test( wp )
				? wp
				: DEFAULT_VERSIONS.wp,
		php: php ?? DEFAULT_VERSIONS.php,
	};
}

/**
 * Whether a requested WordPress version is a release older than `min`; latest, beta, and nightly never are.
 */
function isOlderThan( wp: string, min: string ) {
	if ( ! /^\d+\.\d+$/.test( wp ) ) {
		return false;
	}
	const [ major, minor ] = wp.split( '.' ).map( Number );
	const [ minMajor, minMinor ] = min.split( '.' ).map( Number );
	return major < minMajor || ( major === minMajor && minor < minMinor );
}

/** Versions before 7.2 keep their bundled theme and sample content. */
export function getTryBlueprint(
	config: TryConfig,
	versions = DEFAULT_VERSIONS
): Blueprint {
	const origin = config.assetsUrl;
	return {
		landingPage: '/',
		preferredVersions: versions,
		features: { networking: true },
		login: true,
		steps: [
			nameAccountStep,
			...( isOlderThan( versions.wp, '7.2' )
				? []
				: ipsumSteps( origin ) ),
			...wapuuAvatarSteps( origin ),
			adminBarStep(),
			previewTabsStep( config.previewUrl ),
		],
	};
}

export const PLAYGROUND_REMOTE_URL =
	'https://playground.wordpress.net/remote.html';
