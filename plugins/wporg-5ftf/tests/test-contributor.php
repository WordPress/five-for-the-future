<?php

use WordPressDotOrg\FiveForTheFuture\{ Contributor, Email, Pledge, XProfile };
use WordPressDotOrg\FiveForTheFuture\Tests\Helpers as TestHelpers;

defined( 'WPINC' ) || die();

/**
 * Some of these are integration tests rather than unit tests. They target the the highest functions in the call stack
 * in order to test everything beneath them, to the extent that that's practical. `INPUT_POST` can't be mocked,
 * so functions that reference it can't be used.
 *
 * Mocking that can become unwieldy, though, so sometimes unit tests are more practical.
 *
 * @group contributor
 */
class Test_Contributor extends WP_UnitTestCase {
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
		reset_phpmailer_instance();
	}

	/**
	 * Run once after all tests are finished.
	 */
	public static function tear_down_after_class() {
		parent::tear_down_after_class();
		TestHelpers\database_tear_down_after_class();
	}

	/**
	 * Create an invitation with the given status, attached to the given pledge.
	 *
	 * An invitation is always named after a real user, and the cached pledge data assumes it.
	 *
	 * @param string $status    Status to give the invitation.
	 * @param int    $pledge_id The pledge to attach it to.
	 *
	 * @return WP_Post
	 */
	protected function create_invitation( string $status, int $pledge_id ): WP_Post {
		return get_post(
			self::factory()->post->create(
				array(
					'post_type'   => Contributor\CPT_ID,
					'post_status' => $status,
					'post_parent' => $pledge_id,
					'post_title'  => self::$users['jane']->user_login,
				)
			)
		);
	}

	/**
	 * A join nonce stays valid for hours after the sponsor removes the invitation, so only the invitation's own
	 * state may decide this. A removed invitee must not be able to restore their own sponsorship by replaying
	 * one, and no invitation to a pledge that is no longer live may be accepted either.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\can_accept_invitation
	 */
	public function test_only_a_pending_invitation_to_a_live_pledge_can_be_accepted(): void {
		$live_pledge = get_post(
			self::factory()->post->create(
				array(
					'post_type'   => Pledge\CPT_ID,
					'post_status' => 'publish',
				)
			)
		);

		$dead_pledge = get_post(
			self::factory()->post->create(
				array(
					'post_type'   => Pledge\CPT_ID,
					'post_status' => Pledge\DEACTIVE_STATUS,
				)
			)
		);

		$this->assertTrue(
			Contributor\can_accept_invitation( $this->create_invitation( 'pending', $live_pledge->ID ), $live_pledge )
		);

		foreach ( array( 'trash', 'draft', 'publish' ) as $status ) {
			$this->assertFalse(
				Contributor\can_accept_invitation( $this->create_invitation( $status, $live_pledge->ID ), $live_pledge ),
				$status
			);
		}

		$this->assertFalse(
			Contributor\can_accept_invitation( $this->create_invitation( 'pending', $dead_pledge->ID ), $dead_pledge ),
			'A deactivated pledge must not accept a join.'
		);

		$this->assertFalse(
			Contributor\can_accept_invitation( $this->create_invitation( 'pending', 0 ), null ),
			'An invitation with no pledge must not accept a join.'
		);
	}

	/**
	 * The join link is a pledge's standing invitation, so it must only work with its own key, and only while the
	 * pledge is live.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\get_join_link
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\is_valid_join_key
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\reset_join_link
	 */
	public function test_join_link_only_works_for_its_live_pledge(): void {
		$pledge_id       = self::factory()->post->create(
			array(
				'post_type'   => Pledge\CPT_ID,
				'post_status' => 'publish',
			)
		);
		$other_pledge_id = self::factory()->post->create(
			array(
				'post_type'   => Pledge\CPT_ID,
				'post_status' => 'publish',
			)
		);

		$link = Contributor\get_join_link( $pledge_id );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $args );

		$this->assertSame( $link, Contributor\get_join_link( $pledge_id ), 'The link must stay stable once shared.' );
		$this->assertSame( $pledge_id, (int) $args['join'] );
		$this->assertTrue( Contributor\is_valid_join_key( $pledge_id, $args['key'] ) );

		$this->assertFalse( Contributor\is_valid_join_key( $pledge_id, 'wrong' ) );
		$this->assertFalse(
			Contributor\is_valid_join_key( $other_pledge_id, $args['key'] ),
			'A key must not open another pledge.'
		);

		Contributor\reset_join_link( $pledge_id );
		parse_str( (string) wp_parse_url( Contributor\get_join_link( $pledge_id ), PHP_URL_QUERY ), $new_args );

		$this->assertFalse(
			Contributor\is_valid_join_key( $pledge_id, $args['key'] ),
			'A reset must stop the previous link from working.'
		);
		$this->assertTrue( Contributor\is_valid_join_key( $pledge_id, $new_args['key'] ) );

		wp_update_post(
			array(
				'ID'          => $pledge_id,
				'post_status' => Pledge\DEACTIVE_STATUS,
			)
		);

		$this->assertFalse(
			Contributor\is_valid_join_key( $pledge_id, $new_args['key'] ),
			'A deactivated pledge must not accept joins.'
		);
	}

	/**
	 * Opening the join link invites the user once, and someone who was removed can't put themselves back.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\add_contributor_from_join_link
	 */
	public function test_join_link_invites_once_and_respects_removal(): void {
		$pledge_id = self::factory()->post->create(
			array(
				'post_type'   => Pledge\CPT_ID,
				'post_status' => 'publish',
			)
		);
		$user      = self::$users['jane'];

		parse_str( (string) wp_parse_url( Contributor\get_join_link( $pledge_id ), PHP_URL_QUERY ), $args );
		$args['join'] = (int) $args['join'];

		$get_invitations = function () use ( $pledge_id ): array {
			return get_posts(
				array(
					'post_type'   => Contributor\CPT_ID,
					'post_parent' => $pledge_id,
					'post_status' => array( 'pending', 'publish', 'trash' ),
				)
			);
		};

		Contributor\add_contributor_from_join_link( $user, array( 'key' => 'wrong' ) + $args );
		$this->assertCount( 0, $get_invitations(), 'A wrong key must not invite anyone.' );

		Contributor\add_contributor_from_join_link( $user, $args );
		$invitations = $get_invitations();
		$this->assertCount( 1, $invitations );
		$this->assertSame( 'pending', $invitations[0]->post_status );
		$this->assertSame( $user->ID, (int) $invitations[0]->wporg_user_id );

		Contributor\add_contributor_from_join_link( $user, $args );
		$this->assertCount( 1, $get_invitations(), 'Reopening the link must not invite again.' );

		Contributor\remove_contributor( $invitations[0]->ID );
		Contributor\add_contributor_from_join_link( $user, $args );
		$this->assertCount( 1, $get_invitations(), 'A removed contributor must not rejoin through the link.' );
		$this->assertSame( 'trash', get_post_status( $invitations[0]->ID ) );
	}

	/**
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\remove_pledge_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\remove_contributor
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\add_pledge_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\XProfile\get_contributor_user_data
	 * @covers WordPressDotOrg\FiveForTheFuture\Pledge\deactivate
	 */
	public function test_data_reset_once_no_active_sponsors(): void {
		// Setup scenario where Jane is sponsored by two companies.
		$mailer                = tests_retrieve_phpmailer_instance();
		$jane                  = self::$users['jane'];
		$jane_contribution     = XProfile\get_contributor_user_data( $jane->ID );
		$tenup                 = self::$pledges['10up'];
		$bluehost              = self::$pledges['bluehost'];
		$tenup_contributors    = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login ) );
		$bluehost_contributors = Contributor\add_pledge_contributors( $bluehost->ID, array( $jane->user_login ) );
		$tenup_jane_id         = $tenup_contributors[ $jane->user_login ];
		$bluehost_jane_id      = $bluehost_contributors[ $jane->user_login ];

		wp_update_post(
			array(
				'ID'          => $tenup_jane_id,
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $bluehost_jane_id,
				'post_status' => 'publish',
			)
		);

		$bluehost_jane = get_post( $bluehost_jane_id );

		$this->assertSame( 'publish', $bluehost->post_status );
		$this->assertSame( 'publish', $bluehost_jane->post_status );
		$this->assertSame( 40, $jane_contribution['hours_per_week'] );
		$this->assertContains( 'Core Team', $jane_contribution['team_names'] );

		// Deactivating a pledge shouldn't trigger a data resets if they have another active sponsor.
		Pledge\deactivate( $bluehost->ID, false );

		$bluehost          = get_post( $bluehost->ID );
		$bluehost_jane     = get_post( $bluehost_jane->ID );
		$tenup_jane        = get_post( $tenup_jane_id );
		$jane_contribution = XProfile\get_contributor_user_data( $jane->ID );

		$this->assertSame( Pledge\DEACTIVE_STATUS, $bluehost->post_status );
		$this->assertSame( 'trash', $bluehost_jane->post_status );
		$this->assertSame( 'publish', $tenup_jane->post_status );
		$this->assertSame( 40, $jane_contribution['hours_per_week'] );
		$this->assertContains( 'Core Team', $jane_contribution['team_names'] );

		$this->assertContains( $jane->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertSame( "Removed from $bluehost->post_title Five for the Future pledge", $mailer->mock_sent[0]['subject'] );

		// Once the last sponsor has been deactivated, contribution data should be reset.
		Pledge\deactivate( $tenup->ID, false );

		$tenup             = get_post( $tenup->ID );
		$tenup_jane        = get_post( $tenup_jane_id );
		$jane_contribution = XProfile\get_contributor_user_data( $jane->ID );

		$this->assertSame( Pledge\DEACTIVE_STATUS, $tenup->post_status );
		$this->assertSame( 'trash', $tenup_jane->post_status );
		$this->assertSame( 0, $jane_contribution['hours_per_week'] );
		$this->assertEmpty( $jane_contribution['team_names'] );
		$this->assertContains( $jane->user_email, $mailer->mock_sent[1]['to'][0] );
		$this->assertSame( "Removed from $tenup->post_title Five for the Future pledge", $mailer->mock_sent[1]['subject'] );
	}

	/**
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\remove_pledge_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\remove_contributor
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\add_pledge_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\XProfile\get_contributor_user_data
	 * @covers WordPressDotOrg\FiveForTheFuture\Pledge\deactivate
	 */
	public function test_data_not_reset_when_unconfirmed_sponsor(): void {
		// Setup scenario where Jane was invited to join a company but didn't respond.
		$mailer             = tests_retrieve_phpmailer_instance();
		$jane               = self::$users['jane'];
		$jane_contribution  = XProfile\get_contributor_user_data( $jane->ID );
		$tenup              = self::$pledges['10up'];
		$tenup_contributors = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login ) );
		$tenup_jane_id      = $tenup_contributors[ $jane->user_login ];

		wp_update_post(
			array(
				'ID'          => $tenup_jane_id,
				'post_status' => 'pending',
			)
		);

		$tenup_jane = get_post( $tenup_jane_id );

		$this->assertSame( 'publish', $tenup->post_status );
		$this->assertSame( 'pending', $tenup_jane->post_status );
		$this->assertSame( 40, $jane_contribution['hours_per_week'] );
		$this->assertContains( 'Core Team', $jane_contribution['team_names'] );

		// Deactivating a pledge shouldn't trigger a data resets if they haven't confirmed their connection to the company.
		Pledge\deactivate( $tenup->ID, false );

		$tenup             = get_post( $tenup->ID );
		$tenup_jane        = get_post( $tenup_jane_id );
		$jane_contribution = XProfile\get_contributor_user_data( $jane->ID );

		$this->assertSame( Pledge\DEACTIVE_STATUS, $tenup->post_status );
		$this->assertSame( 'trash', $tenup_jane->post_status );
		$this->assertSame( 40, $jane_contribution['hours_per_week'] );
		$this->assertContains( 'Core Team', $jane_contribution['team_names'] );

		$this->assertEmpty( $mailer->mock_sent );
	}

	/**
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\remove_contributor
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\add_pledge_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\XProfile\get_contributor_user_data
	 */
	public function test_data_reset_when_single_contributor_removed_from_pledge(): void {
		// Setup scenario where Jane and Ashish are sponsored by a company.
		$mailer              = tests_retrieve_phpmailer_instance();
		$jane                = self::$users['jane'];
		$jane_contribution   = XProfile\get_contributor_user_data( $jane->ID );
		$ashish              = self::$users['ashish'];
		$ashish_contribution = XProfile\get_contributor_user_data( $ashish->ID );
		$tenup               = self::$pledges['10up'];
		$tenup_contributors  = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login, $ashish->user_login ) );
		$tenup_jane_id       = $tenup_contributors[ $jane->user_login ];
		$tenup_ashish_id     = $tenup_contributors[ $ashish->user_login ];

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

		$tenup_jane   = get_post( $tenup_jane_id );
		$tenup_ashish = get_post( $tenup_ashish_id );

		$this->assertSame( 'publish', $tenup_ashish->post_status );
		$this->assertSame( 'publish', $tenup_jane->post_status );
		$this->assertSame( 40, $jane_contribution['hours_per_week'] );
		$this->assertContains( 'Core Team', $jane_contribution['team_names'] );
		$this->assertSame( 35, $ashish_contribution['hours_per_week'] );
		$this->assertContains( 'Documentation Team', $ashish_contribution['team_names'] );

		// Removing Jane should reset her data, but leave Ashish unaffected.
		Contributor\remove_contributor( $tenup_jane_id );

		$tenup_jane          = get_post( $tenup_jane_id );
		$jane_contribution   = XProfile\get_contributor_user_data( $jane->ID );
		$tenup_ashish        = get_post( $tenup_ashish_id );
		$ashish_contribution = XProfile\get_contributor_user_data( $ashish->ID );

		$this->assertSame( 'trash', $tenup_jane->post_status );
		$this->assertSame( 'publish', $tenup_ashish->post_status );
		$this->assertSame( 0, $jane_contribution['hours_per_week'] );
		$this->assertEmpty( $jane_contribution['team_names'] );
		$this->assertSame( 35, $ashish_contribution['hours_per_week'] );
		$this->assertContains( 'Documentation Team', $ashish_contribution['team_names'] );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $jane->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertSame( "Removed from $tenup->post_title Five for the Future pledge", $mailer->mock_sent[0]['subject'] );
	}

	/**
	 * Empty entries between commas are skipped, so a trailing or doubled comma does not turn into an
	 * unnamed "not valid" username.
	 *
	 * @dataProvider data_parse_contributors_skips_empty_entries
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 *
	 * @param string $usernames Comma-separated usernames as typed in the form.
	 */
	public function test_parse_contributors_skips_empty_entries( string $usernames ): void {
		$this->assertSame( array( 'jane', 'ashish' ), Contributor\parse_contributors( $usernames ) );
	}

	/**
	 * Lists of the two fixture users with empty entries.
	 */
	public function data_parse_contributors_skips_empty_entries(): array {
		return array(
			'trailing comma' => array( 'jane, ashish,' ),
			'doubled comma'  => array( 'jane,, ashish' ),
			'blank entry'    => array( 'jane, , ashish' ),
			'leading comma'  => array( ', jane, ashish' ),
		);
	}

	/**
	 * A list with only commas asks for a username, instead of listing an empty one as not valid.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 */
	public function test_parse_contributors_requires_a_name_when_the_list_is_only_commas(): void {
		$result = Contributor\parse_contributors( ' , ,' );

		$this->assertWPError( $result );
		$this->assertSame( 'contributor_required', $result->get_error_code() );
	}

	/**
	 * An unresolved contributor name must be reported through its sanitized form, never the raw
	 * request bytes, so a tag-shaped entry cannot smuggle markup into the error message that
	 * lists it.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 */
	public function test_parse_contributors_reports_sanitized_invalid_names(): void {
		$payload = '<img src=x onerror=alert(document.domain)>';
		$result  = Contributor\parse_contributors( $payload );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_contributor', $result->get_error_code() );

		$message = $result->get_error_message();
		$this->assertStringNotContainsString( '<img', $message );
		$this->assertStringNotContainsString( '<', $message );
		$this->assertStringNotContainsString( '>', $message );
	}

	/**
	 * `sanitize_user()` keeps a `<` followed by whitespace, which kses rebuilds into a real element, so an
	 * unresolved name must be escaped before it reaches the HTML error message.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 */
	public function test_parse_contributors_escapes_tag_residue_in_invalid_names(): void {
		$payload = "< math data-wp-interactive='x' data-wp-bind--onfocusin='context.p' tabindex='0' >< /math >";
		$result  = Contributor\parse_contributors( $payload );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_contributor', $result->get_error_code() );

		$rendered = wp_kses_post( $result->get_error_message() );
		$this->assertStringNotContainsString( '<math', $rendered );
		$this->assertStringNotContainsString( '<', $rendered );
		$this->assertStringContainsString( '&lt; math', $rendered );
	}

	/**
	 * Contributors already on the pledge are refused, whether they confirmed or not, however many of each
	 * the pledge has.
	 *
	 * @dataProvider data_parse_contributors_refuses_existing_contributors
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 *
	 * @param string[] $confirmed Usernames that have joined the pledge.
	 * @param string[] $pending   Usernames that have been invited but have not joined yet.
	 * @param string   $added     Username being added again.
	 *
	 * @return void
	 */
	public function test_parse_contributors_refuses_existing_contributors( array $confirmed, array $pending, string $added ): void {
		$pledge_id   = self::$pledges['10up']->ID;
		$invitations = Contributor\add_pledge_contributors( $pledge_id, array_merge( $confirmed, $pending ) );

		foreach ( $confirmed as $username ) {
			wp_update_post(
				array(
					'ID'          => $invitations[ $username ],
					'post_status' => 'publish',
				)
			);
		}

		$result = Contributor\parse_contributors( $added, $pledge_id );

		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_contributor', $result->get_error_code() );
		$this->assertStringContainsString( $added, $result->get_error_message() );
	}

	/**
	 * Someone who was removed from the pledge can still be added back.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\parse_contributors
	 *
	 * @return void
	 */
	public function test_parse_contributors_allows_removed_contributors(): void {
		$pledge_id   = self::$pledges['10up']->ID;
		$invitations = Contributor\add_pledge_contributors( $pledge_id, array( 'jane', 'kimi' ) );

		wp_update_post(
			array(
				'ID'          => $invitations['jane'],
				'post_status' => 'publish',
			)
		);
		Contributor\remove_contributor( $invitations['kimi'] );

		$this->assertSame( 'trash', get_post_status( $invitations['kimi'] ) );
		$this->assertSame( array( 'kimi' ), Contributor\parse_contributors( 'kimi', $pledge_id ) );
	}

	/**
	 * Pledges with different mixes of confirmed and pending contributors, and the one being added again.
	 *
	 * @return array<string, array{string[], string[], string}>
	 */
	public function data_parse_contributors_refuses_existing_contributors(): array {
		return array(
			'pending, more confirmed than pending'   => array( array( 'jane', 'ashish' ), array( 'kimi' ), 'kimi' ),
			'pending, as many confirmed as pending'  => array( array( 'jane' ), array( 'kimi' ), 'kimi' ),
			'pending, more pending than confirmed'   => array( array( 'jane' ), array( 'ashish', 'kimi' ), 'ashish' ),
			'pending, no confirmed contributors'     => array( array(), array( 'kimi' ), 'kimi' ),
			'confirmed, more confirmed than pending' => array( array( 'jane', 'ashish' ), array( 'kimi' ), 'ashish' ),
			'confirmed, no pending contributors'     => array( array( 'jane' ), array(), 'jane' ),
		);
	}

	/**
	 * @covers WordPressDotOrg\FiveForTheFuture\Contributor\prune_unnotifiable_users
	 */
	public function test_prune_unnotifiable_users() {
		global $wpdb;

		update_user_meta(
			self::$users['kimi']->ID,
			$wpdb->base_prefix . WPORG_SUPPORT_FORUMS_BLOGID . '_capabilities',
			array( 'bbp_blocked' => true )
		);

		$contributors = array(
			'active + due for email'       => array(
				'user_id'                    => self::$users['jane']->ID,
				'last_logged_in'             => strtotime( '1 week ago' ),
				'user_registered'            => strtotime( '1 year ago' ),
				'5ftf_last_inactivity_email' => 0,
			),

			'active + not due for email'   => array(
				'user_id'                    => self::$users['ashish']->ID,
				'last_logged_in'             => strtotime( '1 week ago' ),
				'user_registered'            => strtotime( '1 year ago' ),
				'5ftf_last_inactivity_email' => strtotime( '1 month ago' ),
			),

			'inactive + due for email'     => array(
				'user_id'                    => self::$users['andrea']->ID,
				'last_logged_in'             => strtotime( '4 months ago' ),
				'user_registered'            => strtotime( '1 year ago' ),
				'5ftf_last_inactivity_email' => strtotime( '4 months ago' ),
			),

			'inactive + not due for email' => array(
				'user_id'                    => self::$users['caleb']->ID,
				'last_logged_in'             => strtotime( '4 months ago' ),
				'user_registered'            => strtotime( '1 year ago' ),
				'5ftf_last_inactivity_email' => strtotime( '2 months ago' ),
			),

			'new user'                     => array(
				'user_id'                    => self::$users['jane']->ID,
				'last_logged_in'             => 0,
				'user_registered'            => strtotime( '1 week ago' ),
				'5ftf_last_inactivity_email' => 0,
			),

			'inactive + blocked'           => array(
				'user_id'                    => self::$users['kimi']->ID,
				'last_logged_in'             => strtotime( '4 months ago' ),
				'user_registered'            => strtotime( '1 year ago' ),
				'5ftf_last_inactivity_email' => strtotime( '4 months ago' ),
			),
		);

		$expected = array( 'inactive + due for email' );
		$actual   = Contributor\prune_unnotifiable_users( $contributors );
		$this->assertSame( $expected, array_keys( $actual ) );
	}

	/**
	 * The invitation asks the contributor to confirm an affiliation, and only suggests adding hours and teams,
	 * because they can join without them.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Email\send_contributor_confirmation_emails
	 */
	public function test_confirmation_email_asks_to_confirm_an_affiliation(): void {
		$mailer = tests_retrieve_phpmailer_instance();
		$tenup  = self::$pledges['10up'];
		$kimi   = self::$users['kimi'];

		Contributor\add_pledge_contributors( $tenup->ID, array( $kimi->user_login ) );
		Email\send_contributor_confirmation_emails( $tenup->ID );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertSame( "Confirm your $tenup->post_title affiliation", $mailer->mock_sent[0]['subject'] );
		$this->assertStringContainsString( 'To confirm your affiliation', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( "If you'd like, you can also add the number of hours", $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsStringIgnoringCase( 'sponsor', $mailer->mock_sent[0]['body'] );
	}

	/**
	 * The removal email talks about the affiliation, not a sponsorship.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Email\send_contributor_removed_email
	 */
	public function test_removed_email_talks_about_the_affiliation(): void {
		$mailer          = tests_retrieve_phpmailer_instance();
		$tenup           = self::$pledges['10up'];
		$jane            = self::$users['jane'];
		$contributor_ids = Contributor\add_pledge_contributors( $tenup->ID, array( $jane->user_login ) );

		Email\send_contributor_removed_email( $tenup->ID, get_post( $contributor_ids[ $jane->user_login ] ) );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'If this was the only organization you were affiliated with', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsStringIgnoringCase( 'sponsor', $mailer->mock_sent[0]['body'] );
	}

	/**
	 * A pledge whose only confirmed contributor has no hours or teams still has a confirmed contributor in its
	 * cached data, even though no one on it is counted as sponsored.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\update_single_cached_pledge_data
	 */
	public function test_cached_contributor_count_includes_affiliated_contributors(): void {
		global $wpdb;

		$pledge = self::$pledges['10up'];
		$kimi   = self::$users['kimi'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes test profile data.
		$wpdb->delete( 'bpmain_bp_xprofile_data', array( 'user_id' => $kimi->ID ) );

		$contributor_ids = Contributor\add_pledge_contributors( $pledge->ID, array( $kimi->user_login ) );
		wp_update_post(
			array(
				'ID'          => $contributor_ids[ $kimi->user_login ],
				'post_status' => 'publish',
			)
		);

		$this->assertSame( 0, XProfile\get_aggregate_contributor_data_for_pledge( $pledge->ID )['contributors'] );
		$this->assertSame( '1', get_post_meta( $pledge->ID, '5ftf_pledge-confirmed-contributors', true ) );
	}

	/**
	 * A pledge whose only confirmed contributors are affiliated, without hours or teams, isn't treated as having no
	 * contributors by the update reminder, so it isn't told it will be deactivated.
	 *
	 * Reported by @mayankmajeji in https://github.com/WordPress/five-for-the-future/pull/440.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Pledge\send_update_reminders
	 */
	public function test_pledge_with_only_affiliated_contributors_is_not_flagged_inactive(): void {
		global $wpdb;

		$pledge = self::$pledges['10up'];
		$kimi   = self::$users['kimi'];

		wp_update_post(
			array(
				'ID'            => $pledge->ID,
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-1 year' ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 year' ) ),
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes test profile data.
		$wpdb->delete( 'bpmain_bp_xprofile_data', array( 'user_id' => $kimi->ID ) );

		$contributor_ids = Contributor\add_pledge_contributors( $pledge->ID, array( $kimi->user_login ) );
		foreach ( $contributor_ids as $contributor_id ) {
			wp_update_post(
				array(
					'ID'          => $contributor_id,
					'post_status' => 'publish',
				)
			);
		}

		Pledge\send_update_reminders();

		$this->assertEmpty( get_post_meta( $pledge->ID, '5ftf_inactive_deactivate_date', true ) );
	}
}
