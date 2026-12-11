<?php
/**
 * Tests for the activities sent to profiles.wordpress.org when a translation file is imported.
 *
 * @package wporg-gp-profiles
 */

namespace WordPressdotorg\GlotPress\Profiles\Tests;

use GP;
use GP_UnitTestCase;
use Translation_Entry;
use Translations;
use function WordPressdotorg\GlotPress\Profiles\register_callbacks;

/**
 * Imports translations with `GP_Translation_Set::import()`, like the import form does, and checks the queued activities.
 */
class Import_Activity_Test extends GP_UnitTestCase {
	/**
	 * The translation set the strings are imported into.
	 *
	 * @var \GP_Translation_Set
	 */
	private $set;

	/**
	 * Sets up a translation set and an empty activity queue.
	 */
	public function setUp(): void {
		parent::setUp();

		$GLOBALS['wporg_gp_profiles_queued'] = array();

		// `register_callbacks()` only listens to requests that render a theme, which the tests don't.
		add_filter( 'wp_using_themes', '__return_true' );

		$this->set = $this->factory->translation_set->create_with_project_and_locale();
	}

	/**
	 * Removes the upload the tests pretend to have received.
	 */
	public function tearDown(): void {
		unset( $_FILES['import-file'], $_POST['wporg_gp_profiles_test'] );

		parent::tearDown();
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
	 * A validator importing strings as current is counted once, with all the strings, as translated.
	 */
	public function test_a_validators_import_is_counted_as_translated() {
		$validator = $this->create_validator();
		$this->create_original( 'Hello' );
		$this->create_original( 'Goodbye' );

		$this->import_file(
			$validator,
			array(
				'Hello'   => 'Hallo',
				'Goodbye' => 'Tschüss',
			),
			'current'
		);

		$this->assertSame(
			array( array( 'glotpress_translation_approved', $validator, 2 ) ),
			$this->queued_activities()
		);
	}

	/**
	 * Strings imported as waiting are counted as suggestions.
	 */
	public function test_an_import_as_waiting_is_counted_as_suggested() {
		$translator = $this->factory->user->create();
		$this->create_original( 'Hello' );
		$this->create_original( 'Goodbye' );

		$this->import_file(
			$translator,
			array(
				'Hello'   => 'Hallo',
				'Goodbye' => 'Tschüss',
			),
			'waiting'
		);

		$this->assertSame(
			array( array( 'glotpress_translation_suggested', $translator, 2 ) ),
			$this->queued_activities()
		);
	}

	/**
	 * Approving someone else's identical suggestion by import is counted as translated for them, and reviewed for the validator.
	 */
	public function test_approving_a_suggestion_by_import_is_counted_for_the_translator_and_the_validator() {
		$translator = $this->factory->user->create();
		$validator  = $this->create_validator();
		$hello      = $this->create_original( 'Hello' );
		$this->create_original( 'Goodbye' );

		$this->factory->translation->create(
			array(
				'original_id'        => $hello->id,
				'translation_set_id' => $this->set->id,
				'translation_0'      => 'Hallo',
				'user_id'            => $translator,
				'status'             => 'waiting',
			)
		);

		$this->import_file(
			$validator,
			array(
				'Hello'   => 'Hallo',
				'Goodbye' => 'Tschüss',
			),
			'current'
		);

		$this->assertSame(
			$this->sorted(
				array(
					array( 'glotpress_translation_approved', $validator, 1 ),
					array( 'glotpress_translation_approved', $translator, 1 ),
					array( 'glotpress_translation_reviewed', $validator, 1 ),
				)
			),
			$this->sorted( $this->queued_activities() )
		);
	}

	/**
	 * A string with warnings is saved as waiting even when imported as current, so it's counted as a suggestion.
	 */
	public function test_a_string_with_warnings_is_counted_as_suggested() {
		$validator = $this->create_validator();
		$this->create_original( 'Hello' );
		$this->create_original( 'Goodbye' );

		// The trailing space adds a warning.
		$this->import_file(
			$validator,
			array(
				'Hello'   => 'Hallo ',
				'Goodbye' => 'Tschüss',
			),
			'current'
		);

		$this->assertSame(
			array(
				array( 'glotpress_translation_approved', $validator, 1 ),
				array( 'glotpress_translation_suggested', $validator, 1 ),
			),
			$this->sorted( $this->queued_activities() )
		);
	}

	/**
	 * An import that adds nothing, because every string is already translated the same way, isn't counted.
	 */
	public function test_an_import_that_adds_nothing_is_not_counted() {
		$validator = $this->create_validator();
		$original  = $this->create_original( 'Hello' );

		$this->factory->translation->create(
			array(
				'original_id'        => $original->id,
				'translation_set_id' => $this->set->id,
				'translation_0'      => 'Hallo',
				'user_id'            => $validator,
				'status'             => 'current',
			)
		);

		$this->import_file( $validator, array( 'Hello' => 'Hallo' ), 'current' );

		$this->assertSame( array(), $this->queued_activities() );
	}

	/**
	 * Translations imported by code, without an uploaded file, aren't counted.
	 */
	public function test_an_import_without_an_uploaded_file_is_not_counted() {
		$validator = $this->create_validator();
		$this->create_original( 'Hello' );

		$this->import_file( $validator, array( 'Hello' => 'Hallo' ), 'current', false );

		$this->assertSame( array(), $this->queued_activities() );
	}

	/**
	 * Creates a user who can approve strings in the set, and makes them the current user.
	 *
	 * @return int The user's ID.
	 */
	private function create_validator(): int {
		$validator = $this->factory->user->create();

		GP::$validator_permission->create(
			array(
				'user_id'     => $validator,
				'action'      => 'approve',
				'project_id'  => $this->set->project_id,
				'locale_slug' => $this->set->locale,
				'set_slug'    => $this->set->slug,
			)
		);

		return $validator;
	}

	/**
	 * Creates an active original in the set's project.
	 *
	 * @param string $singular The original string.
	 * @return \GP_Original The original.
	 */
	private function create_original( string $singular ) {
		return $this->factory->original->create(
			array(
				'project_id' => $this->set->project_id,
				'status'     => '+active',
				'singular'   => $singular,
			)
		);
	}

	/**
	 * Imports strings into the set, as the import form does after a file is uploaded.
	 *
	 * @param int      $user_id      The user who imports the file.
	 * @param string[] $strings      Translations, keyed by their original.
	 * @param string   $status       The status to import them as: `current` or `waiting`.
	 * @param bool     $with_upload  Whether the request has an uploaded file, like the import form's.
	 */
	private function import_file( int $user_id, array $strings, string $status, bool $with_upload = true ): void {
		wp_set_current_user( $user_id );

		if ( $with_upload ) {
			$_FILES['import-file'] = array(
				'name'     => 'import.po',
				'tmp_name' => '/tmp/import.po',
				'error'    => 0,
			);
		}

		// `register_callbacks()` ignores requests without POST data.
		$_POST['wporg_gp_profiles_test'] = 1;
		register_callbacks();

		$translations = new Translations();

		foreach ( $strings as $singular => $translation ) {
			$translations->add_entry(
				new Translation_Entry(
					array(
						'singular'     => $singular,
						'translations' => array( $translation ),
					)
				)
			);
		}

		$this->set->import( $translations, $status );
	}

	/**
	 * Lists the type, user and count of each activity queued so far.
	 *
	 * @return array[] Each as `array( type, user_id, count )`.
	 */
	private function queued_activities(): array {
		$activities = array();

		foreach ( $GLOBALS['wporg_gp_profiles_queued'] as $request ) {
			foreach ( $request['activities'] as $activity ) {
				$activities[] = array( $activity['type'], (int) $activity['user_id'], (int) ( $activity['bump'] ?? 1 ) );
			}
		}

		return $activities;
	}

	/**
	 * Sorts activities by type, then user, so tests don't depend on the order they're grouped in.
	 *
	 * @param array[] $activities The activities, as returned by `queued_activities()`.
	 * @return array[] The sorted activities.
	 */
	private function sorted( array $activities ): array {
		usort(
			$activities,
			function ( $a, $b ) {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);

		return $activities;
	}
}
