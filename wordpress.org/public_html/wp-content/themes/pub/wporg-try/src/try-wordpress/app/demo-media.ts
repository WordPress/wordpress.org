import { runInWordPress } from './run-in-wordpress';
import mediaLinks from './playground/media-links.php';
import mediaImport from './playground/media-import.php';
import type { StepDefinition } from '@wp-playground/client';
import manifest from './demo-media.json';
import demoVersion from './demo-version.json';

const EXPORT = 'ipsum/content.xml';

function demoUrl( origin: string, path: string ) {
	return `${ origin }/demo/${ path }?ver=${ demoVersion.version }`;
}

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
			data: mediaImport,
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
			code: runInWordPress( mediaLinks ),
		},
		{ step: 'rm', path: ANSWERER },
		{ step: 'rmdir', path: MEDIA_FOLDER },
	];
}
