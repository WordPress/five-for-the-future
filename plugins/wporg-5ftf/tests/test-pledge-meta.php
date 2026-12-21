<?php
/**
 * Tests for pledge meta accessors.
 */

declare( strict_types = 1 );

use WordPressDotOrg\FiveForTheFuture\{ Pledge, PledgeForm, PledgeMeta };

defined( 'WPINC' ) || die();

/**
 * @group pledge-meta
 */
class Test_Pledge_Meta extends WP_UnitTestCase {
	/**
	 * Create a published pledge with a known stored description.
	 *
	 * @param string $description Value to store for the `org-description` meta key.
	 *
	 * @return int The new pledge's post ID.
	 */
	protected function create_pledge( string $description = 'StoredCanary' ): int {
		$pledge_id = self::factory()->post->create(
			array(
				'post_type'   => Pledge\CPT_ID,
				'post_status' => 'publish',
			)
		);

		update_post_meta( $pledge_id, PledgeMeta\META_PREFIX . 'org-description', $description );

		return $pledge_id;
	}

	/**
	 * A submission value overriding the stored meta must be run through the field's sanitize callback, so a
	 * reflected `<script>` payload can never be emitted verbatim.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\get_pledge_meta
	 */
	public function test_submission_overlay_strips_script_tags(): void {
		$pledge_id = $this->create_pledge();

		$meta = PledgeMeta\get_pledge_meta(
			$pledge_id,
			'',
			array( 'org-description' => '<script>alert(document.domain)</script>zzCANARY' )
		);

		$this->assertStringNotContainsString( '<script', $meta['org-description'], 'Script tags must be stripped from the overlaid submission.' );
		$this->assertStringContainsString( 'zzCANARY', $meta['org-description'], 'The overlaid submission should still be reflected, only sanitized.' );
	}

	/**
	 * The sanitize callback also removes markup carrying event handlers, so `<img onerror>` cannot execute.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\get_pledge_meta
	 */
	public function test_submission_overlay_strips_event_handlers(): void {
		$pledge_id = $this->create_pledge();

		$meta = PledgeMeta\get_pledge_meta(
			$pledge_id,
			'',
			array( 'org-description' => '<img src=x onerror=alert(1)>zzCANARY' )
		);

		$this->assertStringNotContainsString( 'onerror', $meta['org-description'], 'Event-handler attributes must not survive.' );
		$this->assertStringContainsString( 'zzCANARY', $meta['org-description'] );
	}

	/**
	 * Readers pass no submission, so the accessor returns the stored meta untouched. Only a caller that opts in
	 * by passing a submission gets the in-progress input overlaid.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\get_pledge_meta
	 */
	public function test_reader_returns_stored_value(): void {
		$pledge_id = $this->create_pledge( 'StoredCanary' );

		$reader  = PledgeMeta\get_pledge_meta( $pledge_id );
		$overlay = PledgeMeta\get_pledge_meta( $pledge_id, '', array( 'org-description' => 'SubmittedCanary' ) );

		$this->assertSame( 'StoredCanary', $reader['org-description'], 'A reader must return the stored value.' );
		$this->assertSame( 'SubmittedCanary', $overlay['org-description'], 'An explicit submission must override the stored value.' );
	}

	/**
	 * With no pledge and no submission, every key falls back to a default rather than raising an undefined-index
	 * warning for the config's absent `default` entry.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\get_pledge_meta
	 */
	public function test_no_pledge_returns_defaults(): void {
		$meta = PledgeMeta\get_pledge_meta();

		$this->assertSame( '', $meta['org-description'] );
		$this->assertSame( '', $meta['pledge-email-confirmed'] );
	}

	/**
	 * The "no POST body" sentinel discards the whole submission, so a form re-render with no real input falls
	 * back to the stored meta.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\get_pledge_meta
	 */
	public function test_empty_post_sentinel_falls_back_to_stored_value(): void {
		$pledge_id = $this->create_pledge( 'StoredCanary' );

		$meta = PledgeMeta\get_pledge_meta(
			$pledge_id,
			'',
			array(
				'empty_post'      => true,
				'org-description' => '<script>alert(1)</script>InjectedCanary',
			)
		);

		$this->assertSame( 'StoredCanary', $meta['org-description'], 'The empty_post sentinel must discard the submission.' );
	}

	/**
	 * Values that are not shortcodes until something edits them.
	 *
	 * `[[tag]]` is core's escape syntax, which `strip_shortcode_tag()` unwraps into a
	 * live tag. The spliced ones carry nothing until the inner `[caption]` is removed
	 * and the remainder joins into `[gallery ids="1"]`. The last two need no shortcode
	 * removal at all: storing a value unslashes and sanitizes it, and either step can
	 * close the gap in `cap<x>tion` / `cap\tion` that kept it from matching.
	 *
	 * @return array
	 */
	public function data_single_pass_survivors(): array {
		return array(
			'escaped twin'  => array( 'Org [[caption width="1" caption="x"]y[/caption]] Name' ),
			'splice'        => array( 'Org [gal[caption]lery ids="1"] Name' ),
			'double splice' => array( 'Org [ga[caption]l[caption]lery ids="1"] Name' ),
			'tag splice'    => array( 'Org [cap<x>tion width="1"]y[/caption] Name' ),
			'slash splice'  => array( 'Org [cap\\tion width="1"] Name' ),
		);
	}

	/**
	 * Builds a submission that is valid apart from the field under test.
	 *
	 * @param string            $field Submission key to set.
	 * @param string|false|null $value Value for that key. The form filter gives false for an invalid value and null
	 *                                 for a missing field.
	 *
	 * @return array
	 */
	protected function submission( string $field, $value ): array {
		return array_merge(
			array(
				'org-name'         => 'Fixture Org',
				'org-description'  => 'A fixture pledge.',
				'org-url'          => 'https://example.org',
				'org-pledge-email' => 'fixture@example.org',
			),
			array( $field => $value )
		);
	}

	/**
	 * Editing a pledge needs a valid admin email, like creating one. The form filter turns an address PHP rejects
	 * into `false`, and saving that would empty the stored address and unpublish the pledge.
	 *
	 * @dataProvider data_update_refuses_invalid_email
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\check_invalid_submission
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\has_required_pledge_meta
	 *
	 * @param false|null $email Value the form filter gives for the email field.
	 * @param string     $code  Expected error code.
	 *
	 * @return void
	 */
	public function test_update_refuses_invalid_email( $email, string $code ): void {
		$submission = $this->submission( 'org-pledge-email', $email );

		$required = PledgeMeta\has_required_pledge_meta( $submission, 'update' );
		$error    = PledgeForm\check_invalid_submission( $submission, 'update' );

		$this->assertWPError( $required );
		$this->assertSame( $code, $required->get_error_code() );
		$this->assertWPError( $error );
		$this->assertSame( $code, $error->get_error_code() );
	}

	/**
	 * Email values the form filter can give for an edit that must be refused.
	 *
	 * @return array<string, array{false|null, string}>
	 */
	public function data_update_refuses_invalid_email(): array {
		return array(
			'address PHP rejects' => array( false, 'required_field_invalid' ),
			'field missing'       => array( null, 'required_field_empty' ),
		);
	}

	/**
	 * An edit with a valid admin email still goes through.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\check_invalid_submission
	 *
	 * @return void
	 */
	public function test_update_accepts_valid_email(): void {
		$this->assertFalse( PledgeForm\check_invalid_submission( $this->submission( 'org-pledge-email', 'new-admin@example.org' ), 'update' ) );
	}

	/**
	 * A submitted shortcode is refused rather than edited out of the value.
	 *
	 * @dataProvider data_single_pass_survivors
	 *
	 * @param string $insecure Submitted value.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\check_invalid_submission
	 */
	public function test_submitted_shortcode_is_refused( string $insecure ): void {
		foreach ( array( 'org-name', 'org-description' ) as $field ) {
			$error = PledgeForm\check_invalid_submission( $this->submission( $field, $insecure ), 'create' );

			$this->assertWPError( $error, "A shortcode in {$field} must be refused." );
			$this->assertSame( 'shortcode_in_submission', $error->get_error_code() );
		}
	}

	/**
	 * A value PCRE cannot decide is refused rather than waved through.
	 *
	 * `preg_match()` returns false, not 0, once the subject exhausts the JIT stack,
	 * and the description has no length limit.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\submission_has_shortcode
	 */
	public function test_undecidable_submission_is_refused(): void {
		$payload = '[caption ' . str_repeat( '/x', 10000 ) . ']';

		$this->assertFalse( preg_match( '/' . get_shortcode_regex() . '/', $payload ), 'The payload must actually break PCRE.' );
		$this->assertTrue( PledgeForm\submission_has_shortcode( array( 'org-name' => $payload ) ) );
	}

	/**
	 * A submission carrying only bracketed prose is not refused for it.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\check_invalid_submission
	 */
	public function test_bracketed_prose_is_not_refused(): void {
		$error = PledgeForm\check_invalid_submission(
			$this->submission( 'org-name', 'A pledge from [developers] everywhere' ),
			'create'
		);

		if ( is_wp_error( $error ) ) {
			$this->assertNotSame( 'shortcode_in_submission', $error->get_error_code() );
		} else {
			$this->assertFalse( $error );
		}
	}

	/**
	 * When wp-admin can't save the pledge fields, the admin is told why instead of seeing "Post updated.".
	 *
	 * `save_pledge()` reads `INPUT_POST`, which can't be mocked, so this starts at the function it calls.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\report_save_error
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeMeta\render_save_error
	 */
	public function test_admin_is_told_why_the_pledge_was_not_saved(): void {
		wp_set_current_user( 1 );
		// The website as `FILTER_VALIDATE_URL` leaves it for "https://www.müller.de", which the browser accepts.
		$submission = array_merge( $this->submission( 'org-name', 'Fixture Org' ), array( 'org-url' => false ) );
		$error      = PledgeMeta\has_required_pledge_meta( $submission, 'update' );

		PledgeMeta\report_save_error( $error );

		$this->assertSame(
			'post.php?post=5&action=edit',
			apply_filters( 'redirect_post_location', 'post.php?post=5&action=edit&message=1', 5 )
		);

		ob_start();
		PledgeMeta\render_save_error();
		$notice = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'The <code>org-url</code> field has an invalid value.', $notice );

		ob_start();
		PledgeMeta\render_save_error();
		$this->assertSame( '', ob_get_clean(), 'The notice is shown once.' );
	}
}
