<?php
/**
 * Tests for the sync of plugin translations after an import of originals.
 *
 * @package wporg-gp-plugin-directory
 */

namespace WordPressdotorg\GlotPress\Plugin_Directory\Tests;

use GP;
use GP_UnitTestCase;
use WordPressdotorg\GlotPress\Plugin_Directory\Sync\Translation_Sync;

/**
 * Checks for which locales the sync command gets started.
 */
class Translation_Sync_Test extends GP_UnitTestCase {
	/**
	 * File the stand-in for WP-CLI logs its arguments to.
	 *
	 * @var string
	 */
	private static $log;

	/**
	 * File with the output of the stand-in for WP-CLI.
	 *
	 * @var string
	 */
	private static $reply;

	/**
	 * The dev and stable projects, indexed by slug.
	 *
	 * @var \GP_Project[]
	 */
	private $projects = array();

	/**
	 * Replaces WP-CLI with a command that only logs its arguments.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		self::$log   = tempnam( sys_get_temp_dir(), 'sync' );
		self::$reply = tempnam( sys_get_temp_dir(), 'sync' );
		define( 'WPORGTRANSLATE_WPCLI', 'cat ' . escapeshellarg( self::$reply ) . '; echo >> ' . escapeshellarg( self::$log ) );
	}

	/**
	 * Sets up a plugin with a dev and a stable project.
	 */
	public function setUp(): void {
		parent::setUp();

		// GP_UnitTestCase starts without locales.
		foreach ( array( 'af', 'de', 'fr', 'ja' ) as $locale ) {
			$this->factory->locale->create(
				array(
					'slug'     => $locale,
					'nplurals' => 2,
				)
			);
		}

		$root   = $this->factory->project->create( array( 'slug' => 'wp-plugins' ) );
		$plugin = $this->factory->project->create(
			array(
				'slug'              => 'example-' . wp_generate_password( 8, false ),
				'parent_project_id' => $root->id,
			)
		);

		foreach ( array( 'dev', 'stable' ) as $slug ) {
			$this->projects[ $slug ] = $this->factory->project->create(
				array(
					'slug'              => $slug,
					'parent_project_id' => $plugin->id,
				)
			);

			// The command always runs for the first locale without changes, to confirm that there are none.
			$this->translate( $slug, 'af', array( array( 'translation_0' => 'Welkom' ) ), array( 'singular' => 'Welcome' ) );
		}
	}

	/**
	 * Restore the PHPUnit 9 API that Core's expectDeprecated() relies on.
	 *
	 * @return array[]
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * A locale is skipped if the import has nothing to do, and only then.
	 *
	 * @dataProvider data_stable_translations
	 *
	 * @param array[] $stable   Translations in stable of a string which is translated as "Hallo" in dev.
	 * @param bool    $is_run   Whether the command is expected to run.
	 * @param array   $original Fields of the original in stable.
	 */
	public function test_command_runs_only_if_there_is_something_to_sync( $stable, $is_run, $original = array() ) {
		$this->translate( 'dev', 'de', array( array( 'translation_0' => 'Hallo' ) ) );
		$set = $this->translate( 'stable', 'de', $stable, $original );

		$this->assertSame( $is_run ? array( 'af', 'de' ) : array( 'af' ), $this->sync() );

		if ( ! $is_run ) {
			// What the command does.
			$dev_set = GP::$translation_set->by_project_id_slug_and_locale( $this->projects['dev']->id, 'default', 'de' );
			$entries = new \Translations();
			foreach ( GP::$translation->for_translation( $this->projects['dev'], $dev_set, 'no-limit', array( 'status' => 'current' ) ) as $entry ) {
				$entries->add_entry( $entry );
			}

			$this->assertCount( 1, $entries->entries );
			$this->assertSame( 0, $set->import( $entries ) );
		}
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public static function data_stable_translations() {
		$same = array( 'translation_0' => 'Hallo' );

		return array(
			'same translation'               => array( array( $same ), false ),
			'same and an old translation'    => array( array( array( 'status' => 'old' ) + $same, $same ), false ),
			'no shared string'               => array( array(), true, array( 'context' => 'greeting' ) ),
			'obsolete original'              => array( array(), true, array( 'status' => '-obsolete' ) ),
			'no translation'                 => array( array(), true ),
			'other translation'              => array( array( array( 'translation_0' => 'Servus' ) ), true ),
			'other case'                     => array( array( array( 'translation_0' => 'hallo' ) ), true ),
			'trailing space'                 => array( array( array( 'translation_0' => 'Hallo ' ) ), true ),
			'other plural form'              => array( array( array( 'translation_1' => 'Hallos' ) + $same ), true ),
			'same translation, only waiting' => array( array( array( 'status' => 'waiting' ) + $same ), true ),
			'same and a waiting translation' => array(
				array(
					$same,
					array(
						'translation_0' => 'Servus',
						'status'        => 'waiting',
					),
				),
				true,
			),
			'same and a fuzzy translation'   => array(
				array(
					$same,
					array(
						'translation_0' => 'Servus',
						'status'        => 'fuzzy',
					),
				),
				true,
			),
			'hidden original'                => array( array( $same ), true, array( 'priority' => -2 ) ),
		);
	}

	/**
	 * Only the locales with a difference are synced.
	 */
	public function test_other_locales_are_skipped() {
		foreach ( array( 'de', 'fr', 'ja' ) as $locale ) {
			$this->translate( 'dev', $locale, array( array( 'translation_0' => 'A' ) ) );
			$this->translate( 'stable', $locale, array( array( 'translation_0' => 'fr' === $locale ? 'B' : 'A' ) ) );
		}

		$this->assertSame( array( 'af', 'fr' ), $this->sync() );
	}

	/**
	 * Nothing is skipped if the command changes a locale which looked the same.
	 */
	public function test_nothing_is_skipped_if_the_command_disagrees() {
		foreach ( array( 'de', 'fr' ) as $locale ) {
			$this->translate( 'dev', $locale, array( array( 'translation_0' => 'A' ) ) );
			$this->translate( 'stable', $locale, array( array( 'translation_0' => 'A' ) ) );
		}

		$this->assertSame( array( 'af', 'de', 'fr' ), $this->sync( '1 translations were synced for af/default.' ) );
		$this->assertSame( array( 'af' ), $this->sync( '0 translations were synced for af/default.' ) );
	}

	/**
	 * The check is given up after ten locales in a row which have something to sync.
	 */
	public function test_nothing_is_skipped_after_many_changes() {
		$locales = array( 'b0', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7', 'b8', 'b9', 'de', 'fr' );
		foreach ( $locales as $i => $locale ) {
			$this->factory->locale->create(
				array(
					'slug'     => $locale,
					'nplurals' => 2,
				)
			);
			$this->translate( 'dev', $locale, array( array( 'translation_0' => 'A' ) ) );
			$this->translate( 'stable', $locale, array( array( 'translation_0' => $i < 10 ? 'B' : 'A' ) ) );
		}

		$this->assertSame( array_merge( array( 'af' ), $locales ), $this->sync() );
	}

	/**
	 * The command reports a missing translation set.
	 */
	public function test_command_runs_if_the_stable_set_is_missing() {
		$this->translate( 'dev', 'de', array( array( 'translation_0' => 'Hallo' ) ) );
		$this->translate( 'stable', 'fr', array( array( 'translation_0' => 'Bonjour' ) ) );

		$this->assertSame( array( 'af', 'de' ), $this->sync() );
	}

	/**
	 * A failed query must not be taken for a project without originals or translations.
	 *
	 * @dataProvider data_failing_queries
	 *
	 * @param string $query   Start of the query which fails.
	 * @param string $project Slug of the project it's for.
	 */
	public function test_command_runs_if_a_query_fails( $query, $project ) {
		global $wpdb;

		$sets = array(
			'dev'    => $this->translate( 'dev', 'de', array( array( 'translation_0' => 'Hallo' ) ) ),
			'stable' => $this->translate( 'stable', 'de', array( array( 'translation_0' => 'Hallo' ) ) ),
		);
		$this->assertSame( array( 'af' ), $this->sync() );

		$id     = str_contains( $query, 'singular' ) ? $this->projects[ $project ]->id : $sets[ $project ]->id;
		$filter = static function ( $sql ) use ( $query, $id ) {
			return str_starts_with( $sql, $query ) && preg_match( "/_id = {$id} /", $sql ) ? 'SELECT broken' : $sql;
		};

		add_filter( 'query', $filter );
		$suppress = $wpdb->suppress_errors();
		$run      = $this->sync();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $filter );

		$this->assertSame( array( 'af', 'de' ), $run );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public static function data_failing_queries() {
		return array(
			'dev originals'       => array( 'SELECT id, singular', 'dev' ),
			'stable originals'    => array( 'SELECT id, singular', 'stable' ),
			'dev translations'    => array( 'SELECT original_id, status', 'dev' ),
			'stable translations' => array( 'SELECT original_id, status', 'stable' ),
		);
	}

	/**
	 * Adds the translations of a string to a project, and the string itself if it's missing.
	 *
	 * @param string  $project      Slug of the project.
	 * @param string  $locale       Slug of the locale.
	 * @param array[] $translations Fields of the translations.
	 * @param array   $original     Fields of the original. The singular is "Hello" by default.
	 * @return \GP_Translation_Set The translation set.
	 */
	private function translate( $project, $locale, $translations, $original = array() ) {
		$project_id = $this->projects[ $project ]->id;
		$original  += array( 'singular' => 'Hello' );
		$set        = $this->factory->translation_set->create(
			array(
				'name'       => $locale,
				'project_id' => $project_id,
				'locale'     => $locale,
			)
		);
		$existing   = GP::$original->find_one(
			array(
				'project_id' => $project_id,
				'singular'   => $original['singular'],
			)
		);
		$original   = $existing ? $existing : $this->factory->original->create(
			$original + array(
				'project_id' => $project_id,
				'status'     => '+active',
			)
		);

		foreach ( $translations as $translation ) {
			$this->factory->translation->create(
				$translation + array(
					'original_id'        => $original->id,
					'translation_set_id' => $set->id,
					'user_id'            => 1,
					'status'             => 'current',
				)
			);
		}

		return $set;
	}

	/**
	 * Runs the job.
	 *
	 * @param string $reply Output of the command.
	 * @return string[] Locales for which the command was started.
	 */
	private function sync( $reply = '' ) {
		file_put_contents( self::$log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A local file.
		file_put_contents( self::$reply, $reply ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A local file.

		$project = explode( '/', $this->projects['dev']->path );
		$sync    = new Translation_Sync();
		$this->assertTrue(
			$sync->sync_plugin_translations_on_commit(
				array(
					'plugin'     => $project[1],
					'gp_project' => "{$project[1]}/{$project[2]}",
				)
			)
		);

		preg_match_all( '#sync-plugin-translations \S+ (\S+) --set=default#', file_get_contents( self::$log ), $matches ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.

		return $matches[1];
	}
}
