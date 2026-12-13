import demoVersion from './demo-version.json';

/**
 * Where the page that hosts Try WordPress keeps things. The block's render callback
 * says where they are (see ../index.php), and `../view.tsx` sets this before anything
 * renders.
 */
export type TryConfig = {
	/** The theme's assets folder (demo/, avatar/), without a trailing slash. */
	assetsUrl: string;
	/** The page that shows previews (see preview-tabs.ts). */
	previewUrl: string;
	/** The page that runs the demo. */
	homeUrl: string;
	/** The language of the page ("de_DE"), which the demo's WordPress runs in too. */
	locale: string;
};

let config: TryConfig | null = null;

const absolute = ( url: string ) => new URL( url, window.location.href ).href;

/**
 * Missing values fall back to a site that has it all at its root.
 */
export function setTryConfig(
	given: Partial< Record< keyof TryConfig, string | undefined > >
) {
	config = {
		assetsUrl: absolute( given.assetsUrl || '/' ).replace( /\/+$/, '' ),
		previewUrl: absolute( given.previewUrl || '/preview/' ),
		homeUrl: absolute( given.homeUrl || '/' ),
		locale: /^[a-z]{2,3}(_[A-Za-z0-9_]+)?$/.test( given.locale ?? '' )
			? given.locale!
			: 'en_US',
	};
}

export function getTryConfig(): TryConfig {
	if ( ! config ) {
		setTryConfig( {} );
	}
	return config!;
}

/**
 * The address of a file in assets/, given its path there ("/demo/ipsum/preview.jpg").
 * The demo's files carry the mark that changes when they do (see `demoUrl` in demo-media.ts).
 */
export function asset( path: string ): string {
	const file = path.replace( /^\/+/, '' );
	const mark = file.startsWith( 'demo/' )
		? `?ver=${ demoVersion.version }`
		: '';
	return `${ getTryConfig().assetsUrl }/${ file }${ mark }`;
}
