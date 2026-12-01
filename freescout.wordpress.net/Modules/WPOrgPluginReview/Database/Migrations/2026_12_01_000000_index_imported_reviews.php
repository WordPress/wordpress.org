<?php
/**
 * Indexes the review emails HelpScout imports wrote before they told the module.
 *
 * @package WordPressdotorg\FreeScout\WPOrgPluginReview
 */

declare( strict_types = 1 );

use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgPluginReview\Jobs\IndexReviews;

/**
 * Queues indexing the review emails once, as the imports before the `wporghelpscoutimport.conversation_imported` action
 * wrote them without their events. Deploys run it, so it needs nobody to run `wporgpluginreview:index`. On a new install
 * the index's own migration queues the same just before; indexing twice changes nothing.
 */
class IndexImportedReviews extends Migration {

	/**
	 * Runs the migration.
	 *
	 * @return void
	 */
	public function up(): void {
		try {
			IndexReviews::dispatch();
		} catch ( \Throwable $e ) {
			\Log::error( '[WPOrgPluginReview] Could not queue indexing the imported review emails: ' . $e->getMessage() );
		}
	}

	/**
	 * Reverts the migration: there's nothing to undo.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
