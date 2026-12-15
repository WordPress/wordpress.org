<?php
/**
 * Tests for the activities sent to profiles.wordpress.org when strings are suggested, approved and reviewed.
 *
 * @package wporg-gp-profiles
 */

namespace WordPressdotorg\GlotPress\Profiles\Tests;

use GP;
use GP_UnitTestCase_Route;
use function WordPressdotorg\GlotPress\Profiles\register_callbacks;

/**
 * Submits translations through `GP_Route_Translation`, like the editor does, and checks the queued activities.
 */
class Translation_Activity_Test extends GP_UnitTestCase_Route {
	/**
	 * The route under test.
	 *
	 * @var string
	 */
	public $route_class = 'GP_Route_Translation';

	/**
	 * The translation set the strings are translated in.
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
	 * A suggestion from someone who can't approve it is counted once, for its translator.
	 */
	public function test_a_suggestion_is_counted_once() {
		$translator = $this->set_normal_user_as_current();
		$original   = $this->create_original( 'Hello' );

		$this->submit_translation( $original, 'Hallo' );

		$this->assertSame( 'waiting', $this->find_translation( $original, 'Hallo' )->status );
		$this->assertSame(
			array( array( 'glotpress_translation_suggested', $translator ) ),
			$this->queued_activities()
		);
	}

	/**
	 * Each suggestion adds one to the count.
	 */
	public function test_each_suggestion_is_counted() {
		$translator = $this->set_normal_user_as_current();

		$this->submit_translation( $this->create_original( 'Hello' ), 'Hallo' );
		$this->submit_translation( $this->create_original( 'Goodbye' ), 'Tschüss' );

		$this->assertSame(
			array(
				array( 'glotpress_translation_suggested', $translator ),
				array( 'glotpress_translation_suggested', $translator ),
			),
			$this->queued_activities()
		);
	}

	/**
	 * A new suggestion for an original that already has one of the translator's suggestions replaces it, and is counted.
	 */
	public function test_a_new_suggestion_for_the_same_original_is_counted() {
		$translator = $this->set_normal_user_as_current();
		$original   = $this->create_original( 'Hello' );

		$this->submit_translation( $original, 'Hallo' );
		$this->submit_translation( $original, 'Servus' );

		$this->assertSame( 'old', $this->find_translation( $original, 'Hallo' )->status );
		$this->assertSame( 'waiting', $this->find_translation( $original, 'Servus' )->status );
		$this->assertSame(
			array(
				array( 'glotpress_translation_suggested', $translator ),
				array( 'glotpress_translation_suggested', $translator ),
			),
			$this->queued_activities()
		);
	}

	/**
	 * A validator's own translation is approved as it's saved, so it's counted as translated, not suggested.
	 */
	public function test_a_validators_translation_is_counted_as_translated() {
		$validator = $this->become_validator_for_set( $this->set );
		$original  = $this->create_original( 'Hello' );

		$this->submit_translation( $original, 'Hallo' );

		$this->assertSame( 'current', $this->find_translation( $original, 'Hallo' )->status );
		$this->assertSame(
			array( array( 'glotpress_translation_approved', $validator ) ),
			$this->queued_activities()
		);
	}

	/**
	 * Approving a suggestion counts it as translated for its translator, and as reviewed for the validator.
	 */
	public function test_approving_a_suggestion_is_counted_for_the_translator_and_the_validator() {
		$translator = $this->set_normal_user_as_current();
		$original   = $this->create_original( 'Hello' );
		$this->submit_translation( $original, 'Hallo' );
		$suggestion = $this->find_translation( $original, 'Hallo' );

		$validator                           = $this->become_validator_for_set( $this->set );
		$GLOBALS['wporg_gp_profiles_queued'] = array();
		$this->listen();
		ob_start();
		$approved = $this->set_status( $this->set, $suggestion, 'current' );
		ob_end_clean();

		$this->assertSame( 'current', $approved->status );
		$this->assertSame(
			array(
				array( 'glotpress_translation_approved', $translator ),
				array( 'glotpress_translation_reviewed', $validator ),
			),
			$this->queued_activities()
		);
	}

	/**
	 * Rejecting a suggestion is counted as reviewed for the validator, and not counted for the translator.
	 */
	public function test_rejecting_a_suggestion_is_counted_for_the_validator() {
		$this->set_normal_user_as_current();
		$original = $this->create_original( 'Hello' );
		$this->submit_translation( $original, 'Hallo' );
		$suggestion = $this->find_translation( $original, 'Hallo' );

		$validator                           = $this->become_validator_for_set( $this->set );
		$GLOBALS['wporg_gp_profiles_queued'] = array();
		$this->listen();
		ob_start();
		$rejected = $this->set_status( $this->set, $suggestion, 'rejected' );
		ob_end_clean();

		$this->assertSame( 'rejected', $rejected->status );
		$this->assertSame(
			array( array( 'glotpress_translation_reviewed', $validator ) ),
			$this->queued_activities()
		);
	}

	/**
	 * A translator discarding a warning on their own suggestion saves it from `waiting` to `waiting`, which isn't a new suggestion.
	 */
	public function test_discarding_a_warning_on_a_suggestion_is_not_counted() {
		$this->set_normal_user_as_current();
		$original = $this->create_original( 'Hello' );

		// The trailing space adds a warning.
		$this->submit_translation( $original, 'Hallo ' );
		$suggestion = $this->find_translation( $original, 'Hallo ' );
		$this->assertSame( 'waiting', $suggestion->status );
		$this->assertNotEmpty( $suggestion->warnings );

		$GLOBALS['wporg_gp_profiles_queued'] = array();
		$this->discard_warning( $suggestion );

		$this->assertEmpty( GP::$translation->get( $suggestion->id )->warnings );
		$this->assertSame( array(), $this->queued_activities() );
	}

	/**
	 * A validator discarding a warning on a current translation saves it from `current` to `current`, which isn't an approval.
	 */
	public function test_discarding_a_warning_on_a_current_translation_is_not_counted() {
		$this->become_validator_for_set( $this->set );
		$original = $this->create_original( 'Hello' );

		// The trailing space adds a warning.
		$this->submit_translation( $original, 'Hallo ' );
		$translation = $this->find_translation( $original, 'Hallo ' );
		$this->assertSame( 'current', $translation->status );
		$this->assertNotEmpty( $translation->warnings );

		$GLOBALS['wporg_gp_profiles_queued'] = array();
		$this->discard_warning( $translation );

		$this->assertEmpty( GP::$translation->get( $translation->id )->warnings );
		$this->assertSame( array(), $this->queued_activities() );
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
				'project_id' => $this->set->project->id,
				'status'     => '+active',
				'singular'   => $singular,
			)
		);
	}

	/**
	 * Registers the plugin's callbacks, as it does on a request that posts data.
	 */
	private function listen(): void {
		// `register_callbacks()` ignores requests without POST data. Some helpers only fill `$_POST` after this.
		$_POST['wporg_gp_profiles_test'] = 1;
		register_callbacks();
	}

	/**
	 * Submits a translation through the route, like the Suggest and Save buttons do.
	 *
	 * @param \GP_Original $original The original to translate.
	 * @param string       $text     The translation.
	 */
	private function submit_translation( $original, string $text ): void {
		$_POST['original_id']        = $original->id;
		$_POST['translation']        = array( $original->id => array( $text ) );
		$_REQUEST['_gp_route_nonce'] = wp_create_nonce( 'add-translation_' . $original->id );
		$this->listen();

		// The route prints the saved row as JSON.
		ob_start();
		$this->do_route_request(
			function () {
				$this->route->translations_post( $this->set->project->path, $this->set->locale, $this->set->slug );
			}
		);
		ob_end_clean();

		unset( $_POST['original_id'], $_POST['translation'], $_REQUEST['_gp_route_nonce'] );
	}

	/**
	 * Discards the first warning of a translation through the route, like the editor's Discard button does.
	 *
	 * @param \GP_Translation $translation The translation.
	 */
	private function discard_warning( $translation ): void {
		$key = array_key_first( $translation->warnings[0] );

		$_POST['translation_id']     = $translation->id;
		$_POST['index']              = 0;
		$_POST['key']                = $key;
		$_REQUEST['_gp_route_nonce'] = wp_create_nonce( 'discard-warning_0' . $key );
		$this->listen();

		ob_start();
		$this->do_route_request(
			function () {
				$this->route->discard_warning( $this->set->project->path, $this->set->locale, $this->set->slug );
			}
		);
		ob_end_clean();
	}

	/**
	 * Finds the translation of an original with the given text.
	 *
	 * @param \GP_Original $original The original.
	 * @param string       $text     The translation.
	 * @return \GP_Translation|false The translation.
	 */
	private function find_translation( $original, string $text ) {
		return GP::$translation->find_one(
			array(
				'original_id'   => $original->id,
				'translation_0' => $text,
			)
		);
	}

	/**
	 * Lists the type and user of each activity queued so far.
	 *
	 * @return array[] Each as `array( type, user_id )`.
	 */
	private function queued_activities(): array {
		$activities = array();

		foreach ( $GLOBALS['wporg_gp_profiles_queued'] as $request ) {
			foreach ( $request['activities'] as $activity ) {
				$activities[] = array( $activity['type'], (int) $activity['user_id'] );
			}
		}

		return $activities;
	}
}
