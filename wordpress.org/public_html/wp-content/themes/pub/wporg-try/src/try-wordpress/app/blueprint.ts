import { runInWordPress } from './run-in-wordpress';
import emptyTrash from './playground/empty-trash.php';
import avatar from './playground/avatar.php';
import administrator from './playground/administrator.php';
import removeDefaults from './playground/remove-default-content.php';
import { DEFAULT_VERSIONS, isOlderThan } from './versions';
import type { Blueprint, StepDefinition } from '@wp-playground/client';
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
	code: runInWordPress( removeDefaults ),
};

/**
 * Show the visitor's account as "Administrator" ("Howdy, Administrator", post bylines).
 * Its login stays `admin`, which Playground's auto-login signs in with.
 */
const nameAccountStep: StepDefinition = {
	step: 'runPHP',
	code: runInWordPress( administrator ),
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
			data: avatar,
		},
	];
}

/** Empty the trash after the blueprint's steps, since demo content can import trashed posts. */
const emptyTrashStep: StepDefinition = {
	step: 'runPHP',
	code: runInWordPress( emptyTrash ),
};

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
