import type { SupportedPHPVersion } from '@wp-playground/client';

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
export function isOlderThan( wp: string, min: string ) {
	if ( ! /^\d+\.\d+$/.test( wp ) ) {
		return false;
	}
	const [ major, minor ] = wp.split( '.' ).map( Number );
	const [ minMajor, minMinor ] = min.split( '.' ).map( Number );
	return major < minMajor || ( major === minMajor && minor < minMinor );
}
