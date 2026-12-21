<?php
/**
 * Tests for the Company Report and Contributor Report exports.
 */

use WordPressDotOrg\FiveForTheFuture\{ Contributor, Pledge, PledgeMeta, Reports };

defined( 'WPINC' ) || die();

/**
 * @group reports
 */
class Test_Reports extends WP_UnitTestCase {
	/**
	 * Create a pledge the way the pledge form does: the typed name goes through the `org-name` sanitize callback,
	 * and then becomes the post title.
	 *
	 * @param string $typed_name The organization name as typed in the form.
	 *
	 * @return WP_Post
	 */
	protected function create_pledge( string $typed_name ): WP_Post {
		$name      = sanitize_meta( PledgeMeta\META_PREFIX . 'org-name', $typed_name, 'post', Pledge\CPT_ID );
		$pledge_id = self::factory()->post->create(
			array(
				'post_type'   => Pledge\CPT_ID,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);

		return get_post( $pledge_id );
	}

	/**
	 * Data for the organization name tests.
	 *
	 * @return array
	 */
	public function data_organization_names(): array {
		return array(
			'ampersand'  => array( 'Smith & Co' ),
			'apostrophe' => array( "Joe's Plugins" ),
			'quotes'     => array( 'The "Best" Agency' ),
			'plain'      => array( 'Acme Inc' ),
		);
	}

	/**
	 * The Company Report export holds the organization name as typed, not with HTML entities.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Reports\render_company_report_page
	 * @dataProvider data_organization_names
	 *
	 * @param string $typed_name The organization name as typed in the form.
	 */
	public function test_company_report_export_has_the_name_as_typed( string $typed_name ): void {
		$this->create_pledge( $typed_name );

		$_GET['status'] = 'publish';
		ob_start();
		Reports\render_company_report_page();
		ob_end_clean();
		unset( $_GET['status'] );

		$rows = get_transient( 'wporg_5ftf_company_report_publish' );

		$this->assertSame( $typed_name, $rows[0][0] );
	}

	/**
	 * The Contributor Report export holds the organization name as typed, not with HTML entities.
	 *
	 * The contributor is the install's admin account. Creating a user here would shift the user IDs that
	 * `Test_Stats::test_get_snapshot()` expects.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Reports\render_contributor_report_page
	 * @dataProvider data_organization_names
	 *
	 * @param string $typed_name The organization name as typed in the form.
	 */
	public function test_contributor_report_export_has_the_name_as_typed( string $typed_name ): void {
		$pledge = $this->create_pledge( $typed_name );
		$user   = get_userdata( 1 );

		$contributor_id = self::factory()->post->create(
			array(
				'post_type'   => Contributor\CPT_ID,
				'post_status' => 'publish',
				'post_parent' => $pledge->ID,
				'post_title'  => $user->user_login,
			)
		);
		update_post_meta( $contributor_id, 'wporg_user_id', $user->ID );

		$_GET['status'] = 'publish';
		ob_start();
		Reports\render_contributor_report_page();
		ob_end_clean();
		unset( $_GET['status'] );

		$rows = get_transient( 'wporg_5ftf_contributor_report_publish' );

		$this->assertSame( $typed_name, $rows[0][2] );
	}

	/**
	 * A contributor whose pledge was deleted for good is listed as "unattached".
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Reports\render_contributor_report_page
	 */
	public function test_contributor_report_marks_a_contributor_without_a_pledge(): void {
		$pledge = $this->create_pledge( 'Acme Inc' );
		$user   = get_userdata( 1 );

		$contributor_id = self::factory()->post->create(
			array(
				'post_type'   => Contributor\CPT_ID,
				'post_status' => 'publish',
				'post_parent' => $pledge->ID,
				'post_title'  => $user->user_login,
			)
		);
		update_post_meta( $contributor_id, 'wporg_user_id', $user->ID );
		wp_delete_post( $pledge->ID, true );

		$_GET['status'] = 'publish';
		ob_start();
		Reports\render_contributor_report_page();
		ob_end_clean();
		unset( $_GET['status'] );

		$rows = get_transient( 'wporg_5ftf_contributor_report_publish' );

		$this->assertSame( 'unattached', $rows[0][2] );
	}
}
