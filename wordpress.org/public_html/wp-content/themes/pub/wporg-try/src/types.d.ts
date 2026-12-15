// Stylesheets are bundled by the build (wp-scripts); to TypeScript they're just imports.
declare module '*.css';

declare module '*.php' {
	const source: string;
	export default source;
}
