<?php
/**
 * Tests for the component table and the Trac API calls behind it.
 *
 * @package trac-notifications
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || die();

// phpcs:disable WordPress.DB

/**
 * Renders component table rows against a stubbed Trac API.
 */
class WPorg_Trac_Components_Table_Test extends WPorg_Trac_Components_TestCase {

	/**
	 * Clears what the shared instance memoized, so no test inherits another's.
	 */
	public function tearDown(): void {
		$this->components->breakdown_component_type           = null;
		$this->components->breakdown_component_milestone_type = null;
		$this->components->breakdown_component_unreplied      = null;
		$this->components->component_histories                = null;
		$this->components->trac_failed                        = false;

		parent::tearDown();
	}

	/**
	 * Installs a Trac API stub that records the methods called.
	 *
	 * @param array $responses Responses keyed by method. Any other method fails, as on an HTTP error.
	 */
	protected function stub_api( array $responses ): void {
		$this->components->api = new class( $responses ) {
			/**
			 * Methods called, in order.
			 *
			 * @var string[]
			 */
			public $calls = array();

			/**
			 * Responses keyed by method.
			 *
			 * @var array
			 */
			protected $responses;

			/**
			 * Stores the responses.
			 *
			 * @param array $responses Responses keyed by method.
			 */
			public function __construct( $responses ) {
				$this->responses = $responses;
			}

			/**
			 * Records the call and returns its response.
			 *
			 * @param string $name      The method called.
			 * @param array  $arguments The call arguments.
			 * @return mixed
			 */
			public function __call( $name, $arguments ) {
				$this->calls[] = $name;

				return $this->responses[ $name ] ?? false;
			}
		};
	}

	/**
	 * Renders a table row for each component.
	 *
	 * @param string[] $titles Component names.
	 * @return string
	 */
	protected function render_rows( array $titles ): string {
		$html = '';
		foreach ( $titles as $title ) {
			$post = $this->factory->post->create_and_get(
				array(
					'post_type'  => Make_Core_Trac_Components::POST_TYPE_NAME,
					'post_title' => $title,
				)
			);

			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The row links to the current post.
			ob_start();
			$this->components->component_table_row( $post );
			$html .= ob_get_clean();
		}

		return $html;
	}

	/**
	 * Open ticket counts for one component, as the API returns them.
	 *
	 * @return array
	 */
	protected function open_tickets(): array {
		return array(
			array(
				'component' => 'Media',
				'type'      => 'enhancement',
				'milestone' => '7.1',
				'count'     => 4,
			),
		);
	}

	/**
	 * One call covers the history of every row, including components without any.
	 */
	public function test_rows_share_one_history_call(): void {
		$this->stub_api(
			array(
				'get_tickets_by_component_type_milestone'  => $this->open_tickets(),
				'get_unreplied_ticket_counts_by_component' => array( 'Media' => array( 12 ) ),
				'get_component_histories'                  => array(
					'Media'          => array( 'change' => 3 ),
					'Options & Meta' => array( 'change' => -2 ),
				),
			)
		);

		$html = $this->render_rows( array( 'Media', 'Options &amp; Meta', 'Quiet' ) );

		$this->assertSame( 3, substr_count( $html, '<tr><td>' ) );
		$this->assertStringContainsString( '>+3</a>', $html );
		$this->assertStringContainsString( '<span class="history shrinking"></span> -2</td>', $html );
		$this->assertCount( 3, $this->components->api->calls );
		$this->assertSame( 300, apply_filters( 'trac_components_page_cache_time', 300 ) );
	}

	/**
	 * Each row asks for its own history when Trac does not know the shared call yet.
	 */
	public function test_rows_fall_back_to_a_history_call_each(): void {
		$this->stub_api(
			array(
				'get_tickets_by_component_type_milestone'  => $this->open_tickets(),
				'get_unreplied_ticket_counts_by_component' => array(),
				'get_component_history'                    => array( 'change' => 5 ),
			)
		);

		$html  = $this->render_rows( array( 'Media', 'Menus' ) );
		$calls = array_count_values( $this->components->api->calls );

		$this->assertSame( 2, substr_count( $html, '>+5</a>' ) );
		$this->assertSame( 1, $calls['get_component_histories'] );
		$this->assertSame( 2, $calls['get_component_history'] );
		$this->assertSame( 300, apply_filters( 'trac_components_page_cache_time', 300 ) );
	}

	/**
	 * Trac failing is remembered for the remaining rows, and the table is not cached for long.
	 */
	public function test_trac_failure_is_remembered(): void {
		$this->stub_api( array() );

		$this->assertSame( '', $this->render_rows( array( 'Media', 'Menus', 'Users' ) ) );
		$this->assertSame( array( 'get_tickets_by_component_type_milestone' ), $this->components->api->calls );
		$this->assertSame( 60, apply_filters( 'trac_components_page_cache_time', 300 ) );
	}

	/**
	 * Trac failing after the ticket counts leaves the rows in place without their history.
	 */
	public function test_history_failure_keeps_the_rows(): void {
		$this->stub_api(
			array(
				'get_tickets_by_component_type_milestone'  => $this->open_tickets(),
				'get_unreplied_ticket_counts_by_component' => array(),
			)
		);

		$html = $this->render_rows( array( 'Media', 'Menus', 'Users' ) );

		$this->assertSame( 3, substr_count( $html, '<tr><td>' ) );
		$this->assertCount( 4, $this->components->api->calls );
		$this->assertSame( 60, apply_filters( 'trac_components_page_cache_time', 300 ) );
	}

	/**
	 * The shared history call counts the same as the one for a single component.
	 */
	public function test_histories_match_the_single_component_history(): void {
		global $wpdb;

		$wpdb->query( 'CREATE TEMPORARY TABLE ticket ( id int, component varchar(255), time bigint ) DEFAULT CHARSET=utf8 COLLATE=utf8_bin' );
		$wpdb->query( 'CREATE TEMPORARY TABLE ticket_change ( ticket int, time bigint, field varchar(50), oldvalue text, newvalue longtext ) DEFAULT CHARSET=utf8 COLLATE=utf8_bin' );

		$recent  = ( time() - DAY_IN_SECONDS ) * 1000000;
		$old     = ( time() - MONTH_IN_SECONDS ) * 1000000;
		$tickets = array(
			array( 1, 'Media', $recent ),
			array( 2, 'Media', $old ),
			array( 3, "Bob's \"Meta\" & More", $old ),
			array( 4, 'media', $recent ),
			array( 5, 'Quiet', $old ),
		);
		foreach ( $tickets as $ticket ) {
			$wpdb->insert( 'ticket', array_combine( array( 'id', 'component', 'time' ), $ticket ) );
		}

		$changes = array(
			// Closed twice counts once.
			array( 2, $recent, 'status', 'new', 'closed' ),
			array( 2, $recent + 1, 'status', 'closed', 'reopened' ),
			array( 2, $recent + 2, 'status', 'reopened', 'closed' ),
			array( 1, $recent, 'status', 'new', 'accepted' ),
			array( 5, $old, 'status', 'new', 'closed' ),
			array( 3, $recent, 'component', 'Media', "Bob's \"Meta\" & More" ),
			array( 3, $recent + 1, 'component', 'Media', 'Media' ),
			array( 3, $recent + 2, 'component', null, 'Media' ),
			array( 1, $recent, 'component', 'Media', null ),
			array( 5, $old, 'component', 'Media', 'Quiet' ),
		);
		foreach ( $changes as $change ) {
			$wpdb->insert( 'ticket_change', array_combine( array( 'ticket', 'time', 'field', 'oldvalue', 'newvalue' ), $change ) );
		}

		$trac      = new Trac_Notifications_DB( $wpdb );
		$histories = $trac->get_component_histories();

		foreach ( array( 'Media', 'media', "Bob's \"Meta\" & More" ) as $component ) {
			$this->assertEquals( $trac->get_component_history( $component ), $histories[ $component ], $component );
		}
		$this->assertArrayNotHasKey( 'Quiet', $histories );
		$this->assertSame( 0, $trac->get_component_history( 'Quiet' )['change'] );

		$wpdb->query( 'DROP TEMPORARY TABLE ticket, ticket_change' );
	}
}
