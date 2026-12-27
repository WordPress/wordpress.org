<?php
/**
 * Database stub for the translations API tests.
 *
 * @package WordPressdotorg
 */

/**
 * Return the language pack and installer rows for each test.
 */
class Installer_Translations_Test_DB {
	/**
	 * Installer translations to return, including their approval status.
	 *
	 * @var object[]
	 */
	public $installer_rows = [];

	/**
	 * Fill in placeholders in the language-pack query.
	 *
	 * @param string $query Query template.
	 * @param mixed  ...$args Placeholder values.
	 * @return string Query with placeholders replaced.
	 */
	public function prepare( $query, ...$args ) {
		return vsprintf( $query, $args );
	}

	/**
	 * Return fixture rows for the query, honoring the status filter if present.
	 *
	 * @param string $query SQL query.
	 * @return object[] Matching fixture rows.
	 * @throws LogicException If the query does not target a fixture table.
	 */
	public function get_results( $query ) {
		if ( str_contains( $query, 'FROM language_packs' ) ) {
			return [
				(object) [
					'language' => 'de_DE',
					'version'  => '6.9',
					'updated'  => '2025-12-01 00:00:00',
				],
			];
		}

		if ( ! str_contains( $query, 'FROM translate_translation_sets' ) ) {
			throw new LogicException( 'Unexpected translations query.' );
		}

		if ( str_contains( $query, "t.status = 'current'" ) ) {
			return array_values( array_filter( $this->installer_rows, static fn ( $row ) => 'current' === $row->status ) );
		}

		return $this->installer_rows;
	}
}
