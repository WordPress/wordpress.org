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
 * Queues indexing the review emails again, as the indexing the previous migration queued could stop for good when a deploy
 * restarted the queue worker in the middle of one of its long batches.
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
