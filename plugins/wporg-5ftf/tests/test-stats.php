<?php

use WordPressDotOrg\FiveForTheFuture\{ Contributor, XProfile };
use WordPressDotOrg\FiveForTheFuture\Tests\Helpers as TestHelpers;
use function WordPressDotOrg\FiveForTheFuture\Stats\{ get_snapshot_data };

defined( 'WPINC' ) || die();

/**
 * @group stats
 */
class Test_Stats extends WP_UnitTestCase {
	/**
	 * Fixture users, keyed by username.
	 *
	 * @var WP_User[]
	 */
	protected static $users;

	/**
	 * Fixture pages, keyed by slug.
	 *
	 * @var WP_Post[]
	 */
	protected static $pages;

	/**
	 * Fixture pledges, keyed by organization.
	 *
	 * @var WP_Post[]
	 */
	protected static $pledges;

	/**
	 * Run once when class loads.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$fixtures      = TestHelpers\database_setup_before_class( self::factory() );
		self::$users   = $fixtures['users'];
		self::$pages   = $fixtures['pages'];
		self::$pledges = $fixtures['pledges'];
	}

	/**
	 * Run before every test.
	 */
	public function set_up() {
		parent::set_up();
		TestHelpers\database_set_up( array_values( wp_list_pluck( self::$users, 'ID' ) ) );
	}

	/**
	 * Run once after all tests are finished.
	 */
	public static function tear_down_after_class() {
		parent::tear_down_after_class();
		TestHelpers\database_tear_down_after_class();
	}

	/**
	 * @covers WordPressDotOrg\FiveForTheFuture\Stats\get_snapshot_data
	 */
	public function test_get_snapshot(): void {
		// Setup 2 company-sponsored contributors.
		$jane               = self::$users['jane'];
		$ashish             = self::$users['ashish'];
		$tenup              = self::$pledges['10up'];
		$tenup_contributors = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login, $ashish->user_login ) );
		$tenup_jane_id      = $tenup_contributors[ $jane->user_login ];
		$tenup_ashish_id    = $tenup_contributors[ $ashish->user_login ];

		wp_update_post(
			array(
				'ID'          => $tenup_jane_id,
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $tenup_ashish_id,
				'post_status' => 'publish',
			)
		);

		$expected = array(
			'company_sponsored_hours'                => 75,
			'self_sponsored_hours'                   => 16,

			'team_company_sponsored_contributors'    => array(
				'Core Team'          => 1,
				'Documentation Team' => 1,
			),

			'team_self_sponsored_contributors'       => array(
				'Meta Team'      => 2,
				'Polyglots Team' => 1,
				'Training Team'  => 1,
			),

			// IDs of the fixture users, which depend on the users other test files created first.
			'inactive_contributor_ids'               => array(
				self::$users['jane']->ID,
				self::$users['kimi']->ID,
				self::$users['caleb']->ID,
			),

			'companies'                              => 2,
			'company_sponsored_contributors'         => 2,
			'self_sponsored_contributors'            => 3,
			'self_sponsored_contributor_activity'    => 33.33,
			'company_sponsored_contributor_activity' => 50.0,
		);

		$actual = get_snapshot_data();

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Own time from a company-sponsored contributor's split counts as self-sponsored.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Stats\get_snapshot_data
	 */
	public function test_get_snapshot_counts_own_time_as_self_sponsored(): void {
		$jane               = self::$users['jane'];
		$ashish             = self::$users['ashish'];
		$tenup              = self::$pledges['10up'];
		$tenup_contributors = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login, $ashish->user_login ) );

		foreach ( $tenup_contributors as $contributor_id ) {
			wp_update_post(
				array(
					'ID'          => $contributor_id,
					'post_status' => 'publish',
				)
			);
		}

		// Jane's profile total is 40: 30 for 10up and 10 of her own time.
		update_user_meta(
			$jane->ID,
			XProfile\HOURS_SPLIT_META_KEY,
			array(
				$tenup->ID => 30,
				'self'     => 10,
			)
		);

		$actual = get_snapshot_data();

		$this->assertSame( 65, $actual['company_sponsored_hours'] );
		$this->assertSame( 26, $actual['self_sponsored_hours'] );
	}

	/**
	 * Own time from a split never moves more than the contributor's total.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Stats\get_snapshot_data
	 */
	public function test_get_snapshot_own_time_stays_within_the_total(): void {
		$jane               = self::$users['jane'];
		$ashish             = self::$users['ashish'];
		$tenup              = self::$pledges['10up'];
		$tenup_contributors = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login, $ashish->user_login ) );

		foreach ( $tenup_contributors as $contributor_id ) {
			wp_update_post(
				array(
					'ID'          => $contributor_id,
					'post_status' => 'publish',
				)
			);
		}

		update_user_meta( $jane->ID, XProfile\HOURS_SPLIT_META_KEY, array( 'self' => 50 ) );

		$actual = get_snapshot_data();

		$this->assertSame( 35, $actual['company_sponsored_hours'] );
		$this->assertSame( 56, $actual['self_sponsored_hours'] );
	}

	/**
	 * A group without contributors has no activity, instead of the snapshot failing on a division by zero.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Stats\get_snapshot_data
	 * @dataProvider data_get_snapshot_with_an_empty_group
	 *
	 * @param string[] $company_sponsored Usernames to publish as company-sponsored contributors.
	 * @param string   $empty_group       The activity key of the group left without contributors.
	 */
	public function test_get_snapshot_with_an_empty_group( array $company_sponsored, string $empty_group ): void {
		$contributors = Contributor\add_pledge_contributors( self::$pledges['10up']->ID, $company_sponsored );

		foreach ( $contributors as $contributor_id ) {
			wp_update_post(
				array(
					'ID'          => $contributor_id,
					'post_status' => 'publish',
				)
			);
		}

		$actual = get_snapshot_data();

		$this->assertSame( 0.0, $actual[ $empty_group ] );
	}

	/**
	 * Groups left without contributors.
	 *
	 * @return array
	 */
	public function data_get_snapshot_with_an_empty_group(): array {
		return array(
			'no company-sponsored contributors' => array( array(), 'company_sponsored_contributor_activity' ),
			'no self-sponsored contributors'    => array( array( 'jane', 'ashish', 'kimi', 'andrea', 'caleb' ), 'self_sponsored_contributor_activity' ),
		);
	}
}
