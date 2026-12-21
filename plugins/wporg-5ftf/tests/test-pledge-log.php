<?php
/**
 * Tests for the pledge activity log.
 */

use WordPressDotOrg\FiveForTheFuture;
use WordPressDotOrg\FiveForTheFuture\{ Pledge, PledgeLog };

defined( 'WPINC' ) || die();

/**
 * @group pledge-log
 */
class Test_Pledge_Log extends WP_UnitTestCase {
	/**
	 * Run before every test.
	 *
	 * The plugin doesn't load the logger when PHPUnit runs (see `load()`), so load it here. The parent has already
	 * backed up the hooks, so the ones the file adds are removed again after each test.
	 */
	public function set_up() {
		parent::set_up();

		require_once FiveForTheFuture\get_includes_path() . 'pledge-log.php';
	}

	/**
	 * Data for the deactivation reason test.
	 *
	 * @return array
	 */
	public function data_deactivation_reasons(): array {
		return array(
			'given'   => array( 'Site admin deactivated via wp-admin list table.', 'Reason for deactivation was: Site admin deactivated via wp-admin list table.' ),
			'missing' => array( '', 'Reason for deactivation was: No reason given.' ),
		);
	}

	/**
	 * The log names the deactivation reason, or says that none was given.
	 *
	 * `bin/deactivate-pledges.php` starts with an empty `$reason`, and `deactivate()` defaults to one.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeLog\capture_pledge_deactivation
	 * @dataProvider data_deactivation_reasons
	 *
	 * @param string $reason   The reason passed to `deactivate()`.
	 * @param string $expected The logged message.
	 */
	public function test_deactivation_log_names_the_reason( string $reason, string $expected ): void {
		$pledge_id = self::factory()->post->create( array( 'post_type' => Pledge\CPT_ID ) );

		PledgeLog\capture_pledge_deactivation( $pledge_id, false, $reason, $pledge_id );

		$entries = wp_list_filter( PledgeLog\get_pledge_log( $pledge_id ), array( 'type' => 'deactivated_pledge' ) );

		$this->assertCount( 1, $entries );
		$this->assertSame( $expected, reset( $entries )['message'] );
	}
}
