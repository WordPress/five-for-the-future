<?php
/**
 * Tests for the pledge form's logo upload.
 */

declare( strict_types = 1 );

use WordPressDotOrg\FiveForTheFuture\{ Auth, Pledge, PledgeForm };

defined( 'WPINC' ) || die();

/**
 * @group pledge-form
 */
class Test_Pledge_Form extends WP_UnitTestCase {
	/**
	 * Attachments created by a test, removed when it ends.
	 *
	 * @var int[]
	 */
	protected $attachments = array();

	/**
	 * Logo files built for a test, removed when it ends if the upload did not consume them.
	 *
	 * @var string[]
	 */
	protected $logos = array();

	/**
	 * Delete the attachments, the files the sideload wrote for them, and any unconsumed fixture.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->attachments as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}

		foreach ( $this->logos as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		$this->attachments = array();
		$this->logos       = array();

		parent::tear_down();
	}

	/**
	 * Write a JPEG carrying the given text in its IPTC Caption (2#120) record.
	 *
	 * @param string $caption Text to embed in the file.
	 *
	 * @return string Path to the new file.
	 */
	protected function create_logo( string $caption ): string {
		if ( ! function_exists( 'imagejpeg' ) ) {
			$this->markTestSkipped( 'The GD extension is required to build the test logo.' );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		$image = imagecreatetruecolor( 40, 30 );
		$path  = get_temp_dir() . uniqid( 'logo-' ) . '.jpg';

		ob_start();
		imagejpeg( $image );
		$jpeg = ob_get_clean();
		imagedestroy( $image );

		/*
		 * An IIM record, inside an 8BIM IPTC-NAA resource, inside an APP13 segment, spliced in right after
		 * the JPEG's SOI marker. Resources are padded to an even length.
		 */
		$record   = "\x1c\x02\x78" . pack( 'n', strlen( $caption ) ) . $caption;
		$resource = "8BIM\x04\x04\x00\x00" . pack( 'N', strlen( $record ) ) . $record;
		$resource = str_pad( $resource, strlen( $resource ) + strlen( $resource ) % 2, "\x00" );
		$body     = "Photoshop 3.0\x00" . $resource;
		$segment  = "\xff\xed" . pack( 'n', strlen( $body ) + 2 ) . $body;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing a fixture to the temp dir, where WP_Filesystem is not set up.
		file_put_contents( $path, substr( $jpeg, 0, 2 ) . $segment . substr( $jpeg, 2 ) );

		$this->logos[] = $path;

		$metadata = wp_read_image_metadata( $path );
		$this->assertNotEmpty( $metadata['caption'], 'The test logo must actually carry the caption.' );

		return $path;
	}

	/**
	 * Build the `$_FILES` entry the pledge form would hand to the upload.
	 *
	 * @param string $path Path to the file being submitted.
	 *
	 * @return array
	 */
	protected function submitted_file( string $path ): array {
		return array(
			'name'     => wp_basename( $path ),
			'tmp_name' => $path,
			'type'     => 'image/jpeg',
			'error'    => 0,
			'size'     => filesize( $path ),
		);
	}

	/**
	 * Upload a logo and remember the attachment for cleanup.
	 *
	 * @param string $caption Text to embed in the file.
	 * @param string $title   Title the form would pass for the pledge.
	 *
	 * @return int The new attachment's post ID.
	 */
	protected function upload_logo( string $caption, string $title ): int {
		$attachment_id = PledgeForm\upload_image( $this->submitted_file( $this->create_logo( $caption ) ), $title );

		$this->assertNotWPError( $attachment_id );
		$this->attachments[] = $attachment_id;

		return $attachment_id;
	}

	/**
	 * Create a pledge with the given status.
	 *
	 * @param string $status Status to give the pledge.
	 *
	 * @return WP_Post
	 */
	protected function create_pledge( string $status ): WP_Post {
		return get_post(
			self::factory()->post->create(
				array(
					'post_type'   => Pledge\CPT_ID,
					'post_status' => $status,
				)
			)
		);
	}

	/**
	 * The logo's own IPTC caption must not become the attachment's content. `post_content` is stored through
	 * the post kses profile, which keeps `data-*` attributes, and the block theme renders it on the
	 * attachment's own page — so an anonymous submitter could otherwise store Interactivity directives there.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\upload_image
	 */
	public function test_logo_caption_does_not_become_attachment_content(): void {
		$caption = '<div data-wp-interactive="probe" data-wp-context=\'{"u":"javascript:alert(document.domain)"}\'>zzCANARY</div>';

		/* The profile that stores `post_content` keeps these, which is what makes a stored caption dangerous. */
		$this->assertStringContainsString( 'data-wp-interactive', wp_kses_post( $caption ) );

		$attachment_id = $this->upload_logo( $caption, 'Example Org' );

		$this->assertSame( '', get_post( $attachment_id )->post_content );
	}

	/**
	 * The IPTC title channel is closed the same way: the attachment is named after the pledge, not after
	 * anything the submitted file says about itself.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\upload_image
	 */
	public function test_logo_is_titled_after_the_pledge(): void {
		$this->assertSame( 'Example Org', get_post( $this->upload_logo( 'zzCANARY', 'Example Org' ) )->post_title );
	}

	/**
	 * A nameless pledge is accepted, so the file's name stands in rather than leaving the attachment untitled.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\upload_image
	 */
	public function test_nameless_pledge_falls_back_to_the_file_name(): void {
		$path          = $this->create_logo( 'zzCANARY' );
		$attachment_id = PledgeForm\upload_image( $this->submitted_file( $path ), '   ' );

		$this->assertNotWPError( $attachment_id );
		$this->attachments[] = $attachment_id;

		$this->assertSame( pathinfo( $path, PATHINFO_FILENAME ), get_post( $attachment_id )->post_title );
	}

	/**
	 * A pledge awaiting confirmation is a draft; one an administrator has deactivated, or that has been
	 * trashed, is not awaiting anything, and a confirmation link must not bring it back into view.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\accepts_email_confirmation
	 */
	public function test_only_a_live_pledge_accepts_email_confirmation(): void {
		foreach ( array( 'draft', 'pending', 'publish' ) as $status ) {
			$this->assertTrue( PledgeForm\accepts_email_confirmation( $this->create_pledge( $status ) ), $status );
		}

		foreach ( array( Pledge\DEACTIVE_STATUS, 'trash' ) as $status ) {
			$this->assertFalse( PledgeForm\accepts_email_confirmation( $this->create_pledge( $status ) ), $status );
		}
	}

	/**
	 * What the file says about itself is not kept alongside the attachment either, where a later consumer
	 * would find it still carrying whatever the post kses profile allows.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\discard_image_metadata_text
	 */
	public function test_logo_metadata_is_not_stored_with_the_attachment(): void {
		$image_meta = wp_get_attachment_metadata( $this->upload_logo( 'zzCANARY', 'Example Org' ) )['image_meta'];

		$this->assertSame( '', $image_meta['caption'] );
		$this->assertSame( '', $image_meta['title'] );
	}

	/**
	 * Opening the Manage Pledge page without a pledge, as links from the handbook do, explains how to get an
	 * edit link instead of claiming a link has expired.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\render_form_manage
	 */
	public function test_manage_page_without_a_pledge_points_to_the_directory(): void {
		$output = PledgeForm\render_form_manage();

		$this->assertStringContainsString( 'href="' . home_url( 'pledges' ) . '"', $output );
		$this->assertStringNotContainsString( 'Your link has expired', $output );
	}

	/**
	 * Only a logged-in visitor gets the new pledge form; anyone else is asked to log in, which keeps anonymous
	 * spam submissions out.
	 *
	 * @dataProvider data_new_pledge_form_requires_login
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\render_form_new
	 *
	 * @param bool $logged_in Whether the visitor is logged in.
	 *
	 * @return void
	 */
	public function test_new_pledge_form_requires_login( bool $logged_in ): void {
		// The install's admin, since a new user would shift the IDs Test_Stats hardcodes.
		wp_set_current_user( $logged_in ? 1 : 0 );

		$output = PledgeForm\render_form_new();

		$this->assertSame( $logged_in, str_contains( $output, 'id="5ftf-form-pledge-new"' ) );
		$this->assertSame( ! $logged_in, str_contains( $output, 'wp-login.php' ) );
	}

	/**
	 * Visitors on either side of the login check.
	 *
	 * @return array<string, array{bool}>
	 */
	public function data_new_pledge_form_requires_login(): array {
		return array(
			'logged out' => array( false ),
			'logged in'  => array( true ),
		);
	}

	/**
	 * A submission is only processed with the nonce the form printed for the visitor, so another site cannot
	 * create a pledge through a logged-in visitor's browser.
	 *
	 * @dataProvider data_new_pledge_submission_needs_the_form_nonce
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\process_form_new
	 *
	 * @param string $nonce Where the submitted nonce comes from: 'form', 'other action' or 'none'.
	 * @param string $code  Expected error code.
	 *
	 * @return void
	 */
	public function test_new_pledge_submission_needs_the_form_nonce( string $nonce, string $code ): void {
		// The install's admin, since a new user would shift the IDs Test_Stats hardcodes.
		wp_set_current_user( 1 );

		preg_match( '/name="_wpnonce" value="([^"]+)"/', PledgeForm\render_form_new(), $field );
		$nonces = array(
			'form'         => $field[1],
			'other action' => wp_create_nonce( 'manage_pledge_1' ),
			'none'         => '',
		);

		$_POST['_wpnonce'] = $nonces[ $nonce ];

		$result = PledgeForm\process_form_new();

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Submitted nonces. The form's own one passes the check and reaches the validation, which refuses the empty
	 * test submission for its missing contributors.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function data_new_pledge_submission_needs_the_form_nonce(): array {
		return array(
			'nonce from the form'   => array( 'form', 'contributor_required' ),
			'nonce for another use' => array( 'other action', 'invalid_nonce' ),
			'no nonce'              => array( 'none', 'invalid_nonce' ),
		);
	}

	/**
	 * Mail scanners open links to check them. Opening the confirmation link must leave the token usable, so the
	 * person who clicks the button afterwards still confirms the pledge.
	 *
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\process_confirmed_email
	 */
	public function test_opening_the_confirmation_link_waits_for_the_button(): void {
		$pledge = $this->create_pledge( 'draft' );
		$url    = Auth\get_authentication_url(
			$pledge->ID,
			'confirm_pledge_email',
			self::factory()->post->create( array( 'post_type' => 'page' ) )
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Simulates following the emailed link.
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$_REQUEST = $_GET;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$output = PledgeForm\process_confirmed_email( false, '5ftf_pledge_form_new' );

		$this->assertStringContainsString( 'name="confirm_pledge_email"', $output );
		$this->assertSame( 'draft', get_post_status( $pledge->ID ), 'Opening the link should not confirm the pledge.' );

		$_POST['confirm_pledge_email'] = '1';
		PledgeForm\process_confirmed_email( false, '5ftf_pledge_form_new' );

		$this->assertSame( 'publish', get_post_status( $pledge->ID ) );
		$this->assertEmpty( get_post_meta( $pledge->ID, Auth\TOKEN_PREFIX . 'confirm_pledge_email', true ) );
	}

	/**
	 * Once the pledge email is confirmed, the message links to the pledge directory, both for a new pledge and
	 * for a changed email.
	 *
	 * @dataProvider data_confirmed_email_links_to_the_directory
	 * @covers WordPressDotOrg\FiveForTheFuture\PledgeForm\process_confirmed_email
	 *
	 * @param string $tag    Shortcode on the page the confirmation link opens.
	 * @param string $status Status of the pledge when the email is confirmed.
	 *
	 * @return void
	 */
	public function test_confirmed_email_links_to_the_directory( string $tag, string $status ): void {
		$pledge = $this->create_pledge( $status );
		$url    = Auth\get_authentication_url(
			$pledge->ID,
			'confirm_pledge_email',
			self::factory()->post->create( array( 'post_type' => 'page' ) )
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Simulates pressing the button on the emailed link.
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$_REQUEST                      = $_GET;
		$_POST['confirm_pledge_email'] = '1';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$output = PledgeForm\process_confirmed_email( false, $tag );

		$this->assertStringContainsString( 'Thank you for confirming your address!', $output );
		$this->assertStringContainsString( '<a href="' . home_url( 'pledges' ) . '">the directory</a>', $output );
	}

	/**
	 * The two pages a confirmation link opens: the new pledge form, and the Manage Pledge form after the email
	 * was changed.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function data_confirmed_email_links_to_the_directory(): array {
		return array(
			'new pledge'    => array( '5ftf_pledge_form_new', 'draft' ),
			'changed email' => array( '5ftf_pledge_form_manage', 'pending' ),
		);
	}
}
