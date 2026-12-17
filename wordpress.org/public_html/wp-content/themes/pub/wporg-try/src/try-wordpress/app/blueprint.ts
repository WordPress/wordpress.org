import type { Blueprint } from '@wp-playground/client';
import { adminBarStep } from './admin-bar';
import type { TryConfig } from './config';
import { importDemoContentSteps } from './demo-media';
import removeDefaults from './playground/remove-default-content.php';
import { previewTabsStep } from './preview-tabs';
import { runInWordPress } from './run-in-wordpress';

export const PLAYGROUND_REMOTE_URL =
	'https://playground.wordpress.net/remote.html';

export function getTryBlueprint( {
	assetsUrl,
	previewUrl,
}: TryConfig ): Blueprint {
	return {
		landingPage: '/',
		preferredVersions: { wp: 'latest', php: '8.3' },
		features: { networking: true },
		login: true,
		steps: [
			// Remove the sample posts before importing Ipsum's content.
			{ step: 'runPHP', code: runInWordPress( removeDefaults ) },
			{
				step: 'setSiteOptions',
				options: {
					blogname: 'Ipsum',
					blogdescription: 'Until real words arrive',
					site_logo: 78, // Attachment ID in the Ipsum export.
				},
			},
			{ step: 'activateTheme', themeFolderName: 'ipsum' },
			...importDemoContentSteps( assetsUrl ),
			adminBarStep(),
			previewTabsStep( previewUrl ),
		],
	};
}
