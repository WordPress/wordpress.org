<?php
/**
 * Queued indexing of the review emails FreeScout already has.
 *
 * @package WordPressdotorg\FreeScout\WPOrgPluginReview
 */

declare( strict_types = 1 );

namespace Modules\WPOrgPluginReview\Jobs;

use App\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\WPOrgPluginReview\Services\Review;

/**
 * Indexes the review emails that their threads' hooks didn't see: written before the module was switched on, or while
 * it was off.
 *
 * The module's migrations queue it; `php artisan wporgpluginreview:index` runs it again. It indexes a batch of the
 * plugins team's conversations at a time, and queues itself again for the next, behind whatever else is waiting: FreeScout
 * has one queue worker, which sends email too. Running it again is harmless.
 */
final class IndexReviews implements ShouldQueue {
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;

	/**
	 * How many conversations a job indexes before queuing the next.
	 *
	 * @var int
	 */
	private const CONVERSATIONS_PER_JOB = 100;

	/**
	 * Attempts, rather than the worker's one, so a batch a restarted worker cut off runs again instead of ending the indexing.
	 *
	 * @var int
	 */
	public $tries = 3;

	/**
	 * ID of the last conversation indexed before this job.
	 *
	 * @var int
	 */
	public $after_id;

	/**
	 * Constructor.
	 *
	 * @param int $after_id ID of the last conversation indexed before this job.
	 */
	public function __construct( int $after_id = 0 ) {
		$this->after_id = $after_id;
	}

	/**
	 * Indexes the next batch of conversations, and queues the one after.
	 *
	 * @return void
	 */
	public function handle(): void {
		$last = $this->index_batch();

		if ( null !== $last ) {
			self::dispatch( $last );
		}
	}

	/**
	 * Indexes the next batch of conversations.
	 *
	 * @return int|null ID of the last conversation indexed, to start the next batch after; null once there are no more.
	 */
	public function index_batch(): ?int {
		$mailbox_ids = Review::plugins_mailbox_ids();
		if ( ! $mailbox_ids ) {
			return null;
		}

		$conversations = Conversation::query()
			->with( 'mailbox' )
			->whereIn( 'mailbox_id', $mailbox_ids )
			->where( 'id', '>', $this->after_id )
			->orderBy( 'id' )
			->limit( self::CONVERSATIONS_PER_JOB )
			->get();

		foreach ( $conversations as $conversation ) {
			Review::reindex( $conversation );
		}

		return $conversations->count() < self::CONVERSATIONS_PER_JOB ? null : (int) $conversations->last()->id;
	}
}
