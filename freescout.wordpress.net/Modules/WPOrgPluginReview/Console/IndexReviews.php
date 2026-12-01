<?php
/**
 * Indexes the review emails again.
 *
 * @package WordPressdotorg\FreeScout\WPOrgPluginReview
 */

declare( strict_types = 1 );

namespace Modules\WPOrgPluginReview\Console;

use Illuminate\Console\Command;
use Modules\WPOrgPluginReview\Jobs\IndexReviews as IndexReviewsJob;

/**
 * Brings the index of review emails up to date with every reply of the plugins team's mailbox, like after the module
 * was switched off for a while, when their threads' hooks didn't run.
 */
final class IndexReviews extends Command {

	/**
	 * Command signature.
	 *
	 * @var string
	 */
	protected $signature = 'wporgpluginreview:index {--now : Index in this process instead of on the queue, taking over from indexing running there}';

	/**
	 * Command description.
	 *
	 * @var string
	 */
	protected $description = 'Indexes the plugin review emails FreeScout already has, on the queue unless asked to do it now.';

	/**
	 * Runs the command.
	 *
	 * @return int Exit code.
	 */
	public function handle(): int {
		if ( ! $this->option( 'now' ) ) {
			if ( IndexReviewsJob::start() ) {
				$this->line( 'Indexing the review emails on the queue.' );
			} else {
				$this->line( 'The review emails are being indexed on the queue already; they will be indexed again once that is done. Use --now to index them in this process instead.' );
			}

			return 0;
		}

		if ( IndexReviewsJob::run_now() ) {
			$this->line( 'Took indexing over from the queue.' );
		}

		$this->line( 'Indexed the review emails.' );

		return 0;
	}
}
