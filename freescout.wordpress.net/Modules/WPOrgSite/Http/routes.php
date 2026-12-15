<?php
/**
 * WPOrgSite routes.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

Route::group(
	array(
		'middleware' => array( 'web', 'auth' ),
		'prefix'     => \Helper::getSubdirectory(),
		'namespace'  => 'Modules\WPOrgSite\Http\Controllers',
	),
	static function (): void {
		// `/conversation/{ID}` alone is core's route, handled by the RedirectHelpScoutLinks middleware.
		Route::get( '/conversation/{helpscout_id}/{number}', 'HelpScoutLinksController@show' )
			->where(
				array(
					'helpscout_id' => '[0-9]+',
					'number'       => '[0-9]+',
				)
			)
			->name( 'wporgsite.helpscout_link' );
	}
);

// Endpoints the API & Webhooks module's API lacks, behind its API keys, which WPOrgHotfixes' guards check too. Only with
// that paid module on. Finding it loads its files, which are deployed apart: a failure there leaves these endpoints out,
// and must not take the module's boot, and with it every request, down too.
try {
	if ( \Module::isActive( 'apiwebhooks' ) && class_exists( 'Modules\\ApiWebhooks\\Http\\Middleware\\ApiAuth' ) ) {
		Route::group(
			array(
				'middleware' => array( 'bindings', 'Modules\\ApiWebhooks\\Http\\Middleware\\ApiAuth' ),
				'prefix'     => \Helper::getSubdirectory( true ) . 'api/',
				'namespace'  => 'Modules\WPOrgSite\Http\Controllers',
			),
			static function (): void {
				Route::post( '/conversations/{conversationId}/merge', 'ApiMergeController@mergeConversations' )
					->where( 'conversationId', '[0-9]+' )
					->name( 'wporgsite.api_merge' );
				Route::post( '/conversations/{conversationId}/assign', 'ApiAssignController@assignConversation' )
					->where( 'conversationId', '[0-9]+' )
					->name( 'wporgsite.api_assign' );
			}
		);
	}
} catch ( \Throwable $e ) {
	\Log::error( '[WPOrgSite] Could not add the API endpoints: ' . $e->getMessage() );
}
