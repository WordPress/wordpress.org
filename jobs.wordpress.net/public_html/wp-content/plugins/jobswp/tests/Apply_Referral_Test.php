<?php
/**
 * Tests for the referral added to apply links.
 *
 * @package jobswp
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests for `jobswp_add_apply_referral()`.
 */
#[Group( 'jobswp' )]
class Apply_Referral_Test extends TestCase {

	/**
	 * ID of the job applied for.
	 *
	 * @var int
	 */
	private int $job_id;

	/**
	 * Creates the job.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->job_id = wp_insert_post(
			array(
				'post_type'   => 'job',
				'post_status' => 'publish',
				'post_title'  => 'Designer & Developer',
			)
		);
	}

	/**
	 * Removes the job.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		wp_delete_post( $this->job_id, true );

		parent::tearDown();
	}

	/**
	 * Web links are tagged without touching what the poster wrote.
	 *
	 * @return void
	 */
	public function test_web_links_are_tagged(): void {
		$tag   = 'utm_source=jobs.wordpress.net&utm_medium=referral';
		$cases = array(
			'https://example.org/apply'           => "https://example.org/apply?$tag",
			'https://example.org/form?entry.1=a'  => "https://example.org/form?entry.1=a&$tag",
			'https://example.org/careers#apply'   => "https://example.org/careers?$tag#apply",
			'https://example.org/?utm_source=own' => 'https://example.org/?utm_source=own',
			'https://example.org/?a=1&utm_term=b' => 'https://example.org/?a=1&utm_term=b',
			'https://example.org/?to=/x?utm_id=1' => "https://example.org/?to=/x?utm_id=1&$tag",
			'https://example.org/?%75tm_id=1'     => 'https://example.org/?%75tm_id=1',
			'https://example.org/?UTM_ID=1'       => 'https://example.org/?UTM_ID=1',
		);

		foreach ( $cases as $url => $expected ) {
			$this->assertSame( $expected, jobswp_add_apply_referral( $url, $this->job_id ) );
		}
	}

	/**
	 * Email links get a subject naming the job and a body linking to it.
	 *
	 * @return void
	 */
	public function test_email_links_get_a_subject_and_body(): void {
		$url = jobswp_add_apply_referral( 'mailto:hiring@example.org', $this->job_id );

		$this->assertStringStartsWith( 'mailto:hiring@example.org?subject=', $url );
		$this->assertStringContainsString( rawurlencode( 'Designer & Developer' ), $url );
		$this->assertStringContainsString( rawurlencode( get_permalink( $this->job_id ) ), $url );
		$this->assertSame( $url, esc_url_raw( $url ), 'Escaping must keep the body intact.' );
	}
}
