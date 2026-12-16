<?php
/**
 * Tests that a backslash typed into the pledge form is saved.
 *
 * The forms read their input with `filter_input()`, which isn't slashed, but the meta and post APIs unslash
 * what they are given.
 */

use WordPressDotOrg\FiveForTheFuture\{ Pledge, PledgeMeta };

defined( 'WPINC' ) || die();

/**
 * @group pledge-backslashes
 */
class Test_Pledge_Backslashes extends WP_UnitTestCase {
	/**
	 * Saving the form keeps backslashes in the name, the description and the pledge title.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\save_pledge_meta
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\sanitize_description
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\update_generated_meta
	 */
	public function test_saving_the_form_keeps_backslashes(): void {
		$pledge_id = self::factory()->post->create(
			array(
				'post_type'  => Pledge\CPT_ID,
				'post_title' => 'Acme Inc',
			)
		);
		update_post_meta( $pledge_id, PledgeMeta\META_PREFIX . 'org-name', 'Acme Inc' );

		PledgeMeta\save_pledge_meta(
			$pledge_id,
			array(
				'org-name'        => 'Back\Slash Co',
				'org-description' => 'Our tools live in C:\Agency\Tools.',
			)
		);

		$this->assertSame( 'Back\Slash Co', get_post_meta( $pledge_id, PledgeMeta\META_PREFIX . 'org-name', true ) );
		$this->assertSame( 'Our tools live in C:\Agency\Tools.', get_post_meta( $pledge_id, PledgeMeta\META_PREFIX . 'org-description', true ) );
		$this->assertSame( 'Back\Slash Co', get_post( $pledge_id )->post_title );
	}

	/**
	 * The description sanitizer keeps backslashes and still adds `rel="nofollow"` to links.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\sanitize_description
	 */
	public function test_description_keeps_backslashes_and_nofollow(): void {
		$this->assertSame(
			'See C:\Tools at <a href="https://acme.test" rel="nofollow">our site</a>.',
			PledgeMeta\sanitize_description( 'See C:\Tools at <a href="https://acme.test">our site</a>.' )
		);
	}

	/**
	 * A new pledge keeps the backslash in its title.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\Pledge\create_new_pledge
	 */
	public function test_new_pledge_title_keeps_backslashes(): void {
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		reset_phpmailer_instance();

		$pledge_id = Pledge\create_new_pledge( 'Back\Slash Co' );

		$this->assertSame( 'Back\Slash Co', get_post( $pledge_id )->post_title );
	}
}
