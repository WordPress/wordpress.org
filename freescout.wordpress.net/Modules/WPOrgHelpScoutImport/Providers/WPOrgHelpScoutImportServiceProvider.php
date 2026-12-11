<?php
/**
 * WPOrgHelpScoutImport service provider.
 *
 * @package WordPressdotorg\FreeScout\WPOrgHelpScoutImport
 */

declare( strict_types = 1 );

namespace Modules\WPOrgHelpScoutImport\Providers;

use App\Console\Commands\FetchEmails;
use App\Conversation;
use App\Mailbox;
use Illuminate\Support\ServiceProvider;
use Modules\WPOrgHelpScoutImport\Entities\ImportedConversation;
use Modules\WPOrgHelpScoutImport\Services\Copies;
use Modules\WPOrgHelpScoutImport\Services\HelpScout;
use Modules\WPOrgHelpScoutImport\Services\Replies;

/**
 * Adds the import page under Manage, for administrators.
 */
final class WPOrgHelpScoutImportServiceProvider extends ServiceProvider {

	/**
	 * Module alias.
	 *
	 * @var string
	 */
	public const ALIAS = 'wporghelpscoutimport';

	/**
	 * Registers the module.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hide_secret_from_debug_pages();

		$this->app->bind(
			HelpScout::class,
			static function (): HelpScout {
				return HelpScout::from_config();
			}
		);
	}

	/**
	 * Boots the module.
	 *
	 * @return void
	 */
	public function boot(): void {
		try {
			$this->mergeConfigFrom( __DIR__ . '/../Config/config.php', self::ALIAS );
			$this->loadViewsFrom( __DIR__ . '/../Resources/views', self::ALIAS );
			$this->loadRoutesFrom( __DIR__ . '/../Http/routes.php' );
			$this->loadMigrationsFrom( __DIR__ . '/../Database/Migrations' );

			$this->register_hooks();
		} catch ( \Throwable $e ) {
			\Log::error( '[WPOrgHelpScoutImport] Could not boot: ' . $e->getMessage() );
		}
	}

	/**
	 * Keeps the app secret off the Whoops error pages that APP_DEBUG shows, which list the environment.
	 *
	 * @return void
	 */
	private function hide_secret_from_debug_pages(): void {
		$blacklist = (array) config( 'app.debug_blacklist', array() );

		foreach ( array( '_ENV', '_SERVER' ) as $key ) {
			$blacklist[ $key ] = (array) ( $blacklist[ $key ] ?? array() );

			if ( ! in_array( 'WPORG_HELPSCOUT_APP_SECRET', $blacklist[ $key ], true ) ) {
				$blacklist[ $key ][] = 'WPORG_HELPSCOUT_APP_SECRET';
			}
		}

		config( array( 'app.debug_blacklist' => $blacklist ) );
	}

	/**
	 * Registers the Eventy hooks.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		\Eventy::addAction(
			'menu.manage.append',
			static function (): void {
				try {
					$user = auth()->user();
					if ( $user && $user->isAdmin() ) {
						echo view( self::ALIAS . '::menu' )->render();
					}
				} catch ( \Throwable $e ) {
					\Log::error( '[WPOrgHelpScoutImport] Could not add the menu item: ' . $e->getMessage() );
				}
			}
		);

		// The Users page searches FreeScout's users with FreeScout's own select2; the import page refreshes while running.
		\Eventy::addFilter(
			'javascripts',
			static function ( $javascripts = array() ) {
				$scripts = array(
					'wporghelpscoutimport.agents' => 'agents.js',
					'wporghelpscoutimport.index'  => 'import.js',
				);

				try {
					$route = \Route::current();
					if ( is_array( $javascripts ) && $route && isset( $scripts[ $route->getName() ] ) ) {
						$javascripts[] = \Module::getPublicPath( self::ALIAS ) . '/js/' . $scripts[ $route->getName() ];
					}
				} catch ( \Throwable $e ) {
					\Log::error( '[WPOrgHelpScoutImport] Could not add its scripts: ' . $e->getMessage() );
				}

				return $javascripts;
			}
		);

		// Names the HelpScout conversation whose copy an imported one's replaces.
		\Eventy::addFilter(
			'wporgwebhooks.helpscout_id',
			static function ( mixed $helpscout_id = 0, mixed $conversation = null, mixed $conversation_id = 0 ): mixed {
				// Deleted for good, the conversation is null, but its ID still finds the import.
				$id = $conversation instanceof Conversation ? (int) $conversation->id : (int) $conversation_id;

				try {
					if ( ! $helpscout_id && $id ) {
						$helpscout_id = (int) ImportedConversation::query()->where( 'conversation_id', $id )->value( 'helpscout_id' );
					}
				} catch ( \Throwable $e ) {
					\Log::error( '[WPOrgHelpScoutImport] Could not find the HelpScout conversation of ' . $id . ': ' . $e->getMessage() );
				}

				return $helpscout_id;
			},
			10,
			3
		);

		// Imported conversations' events leave the copy alone until their mailbox switches.
		\Eventy::addFilter(
			'wporgwebhooks.copy',
			static function ( mixed $copy = true, mixed $conversation = null, mixed $conversation_id = 0, mixed $mailbox_id = 0 ): mixed {
				$id      = $conversation instanceof Conversation ? (int) $conversation->id : (int) $conversation_id;
				$mailbox = $conversation instanceof Conversation ? (int) $conversation->mailbox_id : (int) $mailbox_id;

				try {
					return $copy && ( ! $id || Copies::sends( $id, $mailbox ) );
				} catch ( \Throwable $e ) {
					\Log::error( '[WPOrgHelpScoutImport] Could not tell whether to copy conversation ' . $id . ': ' . $e->getMessage() );

					return $copy;
				}
			},
			10,
			4
		);

		// Files senders' replies to HelpScout's emails in the conversations they were imported as.
		\Eventy::addFilter(
			'fetch_emails.data_to_save',
			static function ( $data = array() ) {
				try {
					if ( is_array( $data ) && empty( $data['prev_thread'] ) && ! empty( $data['message_from_customer'] ) && $data['mailbox'] instanceof Mailbox ) {
						$data['prev_thread'] = Replies::prev_thread( $data['mailbox'], (string) $data['from'], $data['message']->getInReplyTo(), $data['message']->getReferences() );

						// Core only cuts off the quoted emails of replies it found the conversation of itself.
						if ( $data['prev_thread'] ) {
							$data['body'] = ( new FetchEmails() )->separateReply( $data['body'], true, true );
						}
					}
				} catch ( \Throwable $e ) {
					\Log::error( '[WPOrgHelpScoutImport] Could not look for the conversation of a reply: ' . $e->getMessage() );
				}

				return $data;
			}
		);

		// Highlights Manage while the pages are open.
		\Eventy::addFilter(
			'menu.selected',
			static function ( $menu = null ) {
				if ( is_array( $menu ) && isset( $menu['manage'] ) && is_array( $menu['manage'] ) ) {
					$menu['manage'][ self::ALIAS ] = array( 'wporghelpscoutimport.index', 'wporghelpscoutimport.agents' );
				}

				return $menu;
			}
		);
	}
}
