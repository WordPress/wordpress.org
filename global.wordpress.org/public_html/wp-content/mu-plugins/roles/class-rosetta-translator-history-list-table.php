<?php
/**
 * List table for the Translator History page.
 *
 * @package Rosetta
 */

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists the translation sets a user added translations to, with a count per status.
 */
class Rosetta_Translator_History_List_Table extends WP_List_Table {

	/**
	 * Translation sets of the user.
	 *
	 * @var object[]
	 */
	private $sets;

	/**
	 * The user whose history is shown.
	 *
	 * @var WP_User
	 */
	private $user;

	/**
	 * GlotPress locale of the current site.
	 *
	 * @var GP_Locale
	 */
	private $gp_locale;

	/**
	 * Constructor.
	 *
	 * @param array $args {
	 *     Arguments.
	 *
	 *     @type object[]  $items     Translation sets of the user.
	 *     @type WP_User   $user      The user.
	 *     @type GP_Locale $gp_locale GlotPress locale of the current site.
	 * }
	 */
	public function __construct( array $args ) {
		parent::__construct(
			array(
				'singular' => 'translation-set',
				'plural'   => 'translation-sets',
			)
		);

		$this->sets      = $args['items'];
		$this->user      = $args['user'];
		$this->gp_locale = $args['gp_locale'];
	}

	/**
	 * Paginates the sets.
	 */
	public function prepare_items() {
		$per_page = 20;

		$this->set_pagination_args(
			array(
				'total_items' => count( $this->sets ),
				'per_page'    => $per_page,
			)
		);

		$this->items = array_slice( $this->sets, ( $this->get_pagenum() - 1 ) * $per_page, $per_page );
	}

	/**
	 * Returns the columns.
	 *
	 * @return string[] Column titles, keyed by column name.
	 */
	public function get_columns() {
		return array(
			'project'          => __( 'Project', 'rosetta' ),
			'waiting'          => __( 'Waiting', 'rosetta' ),
			'changesrequested' => __( 'Changes requested', 'rosetta' ),
			'fuzzy'            => __( 'Fuzzy', 'rosetta' ),
			'current'          => __( 'Current', 'rosetta' ),
			'rejected'         => __( 'Rejected', 'rosetta' ),
			'old'              => __( 'Replaced', 'rosetta' ),
			'first_added'      => __( 'First added', 'rosetta' ),
			'last_added'       => __( 'Last added', 'rosetta' ),
		);
	}

	/**
	 * Message shown when there are no items.
	 */
	public function no_items() {
		printf(
			/* translators: %s: Language name. */
			esc_html__( 'No translations to show for this user in %s.', 'rosetta' ),
			esc_html( $this->gp_locale->native_name )
		);
	}

	/**
	 * Prints the project column: the project, its parent, and the translation set when it isn't the default one.
	 *
	 * @param object $set Translation set.
	 */
	public function column_project( $set ) {
		$name = $set->name;
		if ( 'default' !== $set->set_slug ) {
			$name .= ' (' . $set->set_slug . ')';
		}

		if ( $set->parent_name ) {
			printf( '<strong>%s</strong><br>', esc_html( $set->parent_name ) );
		}

		printf(
			'<a href="%s">%s</a>',
			esc_url( $this->get_set_url( $set ) ),
			esc_html( $name )
		);
	}

	/**
	 * Prints a count column, linked to the user's translations with that status.
	 *
	 * @param object $set         Translation set.
	 * @param string $column_name The status.
	 */
	public function column_default( $set, $column_name ) {
		$count = (int) $set->$column_name;
		if ( ! $count ) {
			echo '0';
			return;
		}

		$columns = $this->get_columns();
		$project = $set->parent_name ? $set->parent_name . ' / ' . $set->name : $set->name;

		printf(
			'<a href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( $this->get_set_url( $set, $column_name ) ),
			esc_html( number_format_i18n( $count ) ),
			/* translators: 1: Translation status, for example Waiting. 2: Project name. */
			esc_html( sprintf( __( '%1$s in %2$s', 'rosetta' ), $columns[ $column_name ], $project ) )
		);
	}

	/**
	 * Prints the date the user first added a translation to the set.
	 *
	 * @param object $set Translation set.
	 */
	public function column_first_added( $set ) {
		$this->print_date( $set->first_added );
	}

	/**
	 * Prints the date the user last added a translation to the set.
	 *
	 * @param object $set Translation set.
	 */
	public function column_last_added( $set ) {
		$this->print_date( $set->last_added );
	}

	/**
	 * Prints a date from the translations table, or nothing when it is empty or a zero date.
	 *
	 * @param string|null $date Date in GMT, as stored.
	 */
	private function print_date( $date ) {
		if ( $date && $date > '1000-01-01' ) {
			echo esc_html( get_date_from_gmt( $date, get_option( 'date_format' ) ) );
		}
	}

	/**
	 * Returns the URL of a translation set on translate.wordpress.org, filtered to the user.
	 *
	 * @param object $set    Translation set.
	 * @param string $status Optional. Status to filter by. Default all of the user's translations.
	 * @return string URL.
	 */
	private function get_set_url( $set, $status = 'current_or_waiting_or_changesrequested_or_fuzzy_or_rejected_or_old' ) {
		return add_query_arg(
			array(
				'filters[user_login]' => rawurlencode( $this->user->user_login ),
				'filters[status]'     => $status,
			),
			sprintf(
				'https://translate.wordpress.org/projects/%s/%s/%s/',
				$set->path,
				$this->gp_locale->slug,
				$set->set_slug
			)
		);
	}
}
