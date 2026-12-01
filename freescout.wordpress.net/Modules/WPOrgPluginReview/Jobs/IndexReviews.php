<?php
/**
 * Queued indexing of the review emails FreeScout already has.
 *
 * @package WordPressdotorg\FreeScout\WPOrgPluginReview
 */

declare( strict_types = 1 );

namespace Modules\WPOrgPluginReview\Jobs;

use App\Thread;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\WPOrgPluginReview\Services\Review;

/**
 * Indexes the review emails that their threads' hooks didn't see: written before the module was switched on, while it
 * was off, or by a HelpScout import.
 *
 * The module's migration queues it once, as it creates the index, and a HelpScout import into the plugins team's
 * mailbox each time one finishes; `php artisan wporgpluginreview:index` runs it again. It reads a batch of the plugins
 * team's replies at a time, and queues itself again for the next, so no job runs long. Once it's read them all, it takes
 * the conversations no longer in the plugins team's mailbox out of the index, as the import moves them without their
 * event.
 *
 * Only one chain of jobs runs at a time: it holds a lock in the cache while it runs, and start() queues none while
 * another holds it, but has it start again from the first reply once it's done, as it may be past replies that changed
 * mailbox since, like those of conversations an import moved in.
 */
final class IndexReviews implements ShouldQueue {
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;

	/**
	 * How many threads are read at a time.
	 *
	 * @var int
	 */
	private const CHUNK = 200;

	/**
	 * How many chunks a job reads before queuing the next.
	 *
	 * @var int
	 */
	private const CHUNKS_PER_JOB = 25;

	/**
	 * Cache key of the lock the running chain holds, with its token.
	 *
	 * @var string
	 */
	private const LOCK = 'wporgpluginreview.indexing';

	/**
	 * How long the lock lasts without being renewed, so a chain whose worker died doesn't stop indexing for good.
	 *
	 * @var int
	 */
	private const LOCK_MINUTES = 30;

	/**
	 * Cache key of the flag that start() was called while a chain ran, for it to start again once done.
	 *
	 * @var string
	 */
	private const AGAIN = 'wporgpluginreview.indexing_again';

	/**
	 * ID of the last thread read before this job.
	 *
	 * @var int
	 */
	public $after_id;

	/**
	 * Token of the chain the job belongs to, which holds the lock.
	 *
	 * @var string
	 */
	public $chain;

	/**
	 * Constructor.
	 *
	 * @param int    $after_id ID of the last thread read before this job.
	 * @param string $chain    Token of the chain the job belongs to; a new chain if empty.
	 */
	public function __construct( int $after_id = 0, string $chain = '' ) {
		$this->after_id = $after_id;
		$this->chain    = $chain;
	}

	/**
	 * Queues indexing all review emails, or, while a chain is running already, once that's done.
	 *
	 * @return bool Whether it was queued now.
	 */
	public static function start(): bool {
		$chain = self::token();
		if ( ! \Cache::add( self::LOCK, $chain, self::LOCK_MINUTES ) ) {
			\Cache::forever( self::AGAIN, true );

			return false;
		}

		self::dispatch( 0, $chain );

		return true;
	}

	/**
	 * Indexes all review emails in this process, taking the lock over from a chain on the queue, which then stops.
	 *
	 * @return bool Whether a chain held the lock.
	 */
	public static function run_now(): bool {
		$running = \Cache::has( self::LOCK );
		$job     = new self( 0, self::token() );

		try {
			do {
				$job->claim();
				$last          = $job->index_batch();
				$job->after_id = (int) $last;
			} while ( null !== $last );
		} finally {
			$job->release();
		}

		if ( \Cache::pull( self::AGAIN ) ) {
			self::start();
		}

		return $running;
	}

	/**
	 * Indexes the next batch of threads, and queues the one after, unless another chain took the lock over.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! $this->hold() ) {
			return;
		}

		$last = $this->index_batch();

		if ( null === $last ) {
			$this->release();
			if ( \Cache::pull( self::AGAIN ) ) {
				self::start();
			}

			return;
		}

		self::dispatch( $last, $this->chain );
	}

	/**
	 * Lets the next import or command start a chain, once this one has failed for good.
	 *
	 * @return void
	 */
	public function failed(): void {
		$this->release();
	}

	/**
	 * Indexes the next batch of threads.
	 *
	 * @return int|null ID of the last thread read, to start the next batch after; null once there are no more.
	 */
	private function index_batch(): ?int {
		$mailbox_ids = Review::plugins_mailbox_ids();
		if ( ! $mailbox_ids ) {
			return null;
		}

		$last = $this->after_id;

		for ( $chunk = 0; $chunk < self::CHUNKS_PER_JOB; $chunk++ ) {
			$threads = Thread::query()
				->where( 'id', '>', $last )
				->where( 'type', Thread::TYPE_MESSAGE )
				->where( 'state', Thread::STATE_PUBLISHED )
				->whereIn(
					'conversation_id',
					static function ( QueryBuilder $conversations ) use ( $mailbox_ids ): void {
						$conversations->select( 'id' )->from( 'conversations' )->whereIn( 'mailbox_id', $mailbox_ids );
					}
				)
				->where( 'body', 'like', '%Review%' )
				->orderBy( 'id' )
				->limit( self::CHUNK )
				->get();

			foreach ( $threads as $thread ) {
				Review::index_thread( $thread );
				$last = (int) $thread->id;
			}

			if ( $threads->count() < self::CHUNK ) {
				Review::forget_moved();

				return null;
			}
		}

		return $last;
	}

	/**
	 * Takes or renews the lock for this job's chain, unless another chain holds it.
	 *
	 * @return bool Whether the chain holds it.
	 */
	private function hold(): bool {
		// A job queued without a chain, like before chains had one, starts its own.
		if ( '' === (string) $this->chain ) {
			$this->chain = self::token();
		}

		$holder = \Cache::get( self::LOCK );
		if ( null !== $holder && $holder !== $this->chain ) {
			return false;
		}

		$this->claim();

		return true;
	}

	/**
	 * Takes or renews the lock for this job's chain.
	 *
	 * @return void
	 */
	private function claim(): void {
		\Cache::put( self::LOCK, $this->chain, self::LOCK_MINUTES );
	}

	/**
	 * Gives the lock up, if this job's chain still holds it.
	 *
	 * @return void
	 */
	private function release(): void {
		if ( \Cache::get( self::LOCK ) === $this->chain ) {
			\Cache::forget( self::LOCK );
		}
	}

	/**
	 * A new chain's token.
	 *
	 * @return string
	 */
	private static function token(): string {
		return uniqid( '', true );
	}
}
