<?php
/**
 * Indexes the review emails again, a conversation at a time.
 *
 * @package WordPressdotorg\FreeScout\WPOrgPluginReview
 */

declare( strict_types = 1 );

use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgPluginReview\Jobs\IndexReviews;

/**
 * Queues indexing the review emails once, as the imports before the `wporghelpscoutimport.conversation_imported` action
 * wrote them without their events, and the indexing an earlier version queued for them stopped for good when a deploy
 * restarted the queue worker in the middle of one of its long batches. Deploys run it, so it needs nobody to run
 * `wporgpluginreview:index`. On a new install the index's own migration queues the same just before; indexing twice
 * changes nothing.
 */
class IndexReviewsByConversation extends Migration {

	/**
	 * Runs the migration. If the queue doesn't take the job, it fails, so it isn't recorded and the next deploy tries again.
	 *
	 * @return void
	 */
	public function up(): void {
		IndexReviews::dispatch();
	}

	/**
	 * Reverts the migration: there's nothing to undo.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
