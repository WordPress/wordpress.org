/**
 * Webpack config for the WordPress.org Try WordPress theme.
 *
 * Extends the `@wordpress/scripts` default config.
 */

/**
 * External dependencies
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

/**
 * Ends every emitted text file with a newline.
 *
 * The build output is committed, and minified files and copied `block.json`
 * files otherwise end without one.
 */
class FinalNewlinePlugin {
	/**
	 * Hooks into the compilation after all other asset processing.
	 *
	 * @param {Object} compiler Webpack compiler instance.
	 */
	apply( compiler ) {
		const { Compilation, sources } = compiler.webpack;

		compiler.hooks.thisCompilation.tap(
			'FinalNewlinePlugin',
			( compilation ) => {
				compilation.hooks.processAssets.tap(
					{
						name: 'FinalNewlinePlugin',
						stage: Compilation.PROCESS_ASSETS_STAGE_REPORT,
					},
					( assets ) => {
						for ( const name of Object.keys( assets ) ) {
							// Chunks loaded on demand are named with a `?ver=` query.
							if (
								! /\.(css|js|json|php)(\?.*)?$/.test( name )
							) {
								continue;
							}

							const content = assets[ name ].source().toString();
							if ( ! content.endsWith( '\n' ) ) {
								compilation.updateAsset(
									name,
									new sources.RawSource( content + '\n' )
								);
							}
						}
					}
				);
			}
		);
	}
}

/**
 * Gives `import.meta.url` one value on every machine.
 *
 * Playground's client reads it, and webpack replaces it with the file's path on
 * the machine that builds it. The build output is committed, so that path would
 * differ from one build to the next, and name the folders of whoever built it.
 */
class FixedModuleUrlPlugin {
	/**
	 * Defines the value before webpack's own replacement runs.
	 *
	 * @param {Object} compiler Webpack compiler instance.
	 */
	apply( compiler ) {
		new compiler.webpack.DefinePlugin( {
			'import.meta.url': JSON.stringify(
				'file:///node_modules/@wp-playground/client/index.js'
			),
		} ).apply( compiler );
	}
}

module.exports = {
	...defaultConfig,
	output: {
		...defaultConfig.output,
		// Playground's prebuilt code calls a helper `_n`, which string extraction mistakes for a plural; a folder of their own lets it skip them.
		chunkFilename: 'chunks/[name].js?ver=[chunkhash]',
	},
	module: {
		...defaultConfig.module,
		rules: [
			...defaultConfig.module.rules,
			{ test: /\.php$/, type: 'asset/source' },
		],
	},
	plugins: [
		// The same stylesheet serves both text directions.
		...defaultConfig.plugins.filter(
			( plugin ) => plugin.constructor.name !== 'RtlCssPlugin'
		),
		new FixedModuleUrlPlugin(),
		new FinalNewlinePlugin(),
	],
};
