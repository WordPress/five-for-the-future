<?php
/**
 * Render and process the pledge forms.
 */

namespace WordPressDotOrg\FiveForTheFuture\PledgeForm;

use WordPressDotOrg\FiveForTheFuture;
use WordPressDotOrg\FiveForTheFuture\{ Auth, Contributor, Email, Pledge, PledgeMeta };
use WP_Error;

defined( 'WPINC' ) || die();

// Todo make this into simple optionless blocks instead?
add_shortcode( '5ftf_pledge_form_new', __NAMESPACE__ . '\render_form_new' );
add_shortcode( '5ftf_pledge_form_manage', __NAMESPACE__ . '\render_form_manage' );

// Short-circuit out of both shortcodes for shared functionality (confirming admin email, resending the pledge
// confirmation email).
add_filter( 'pre_do_shortcode_tag', __NAMESPACE__ . '\process_confirmed_email', 10, 2 );
add_filter( 'pre_do_shortcode_tag', __NAMESPACE__ . '\process_resend_confirm_email', 10, 2 );

/**
 * Render the form(s) for creating new pledges.
 *
 * @return false|string
 */
function render_form_new() {
	// Spam submissions come from anonymous visitors, and every real organization has someone with an account.
	if ( ! is_user_logged_in() ) {
		return sprintf(
			'<div class="notice notice-warning notice-alt"><p>%s</p></div>',
			wp_kses_post(
				sprintf(
					/* translators: %s: Login URL. */
					__( 'Please <a href="%s">log in to your WordPress.org account</a> in order to submit a pledge.', 'wporg-5ftf' ),
					esc_url( wp_login_url( get_permalink() ) )
				)
			)
		);
	}

	$action    = isset( $_GET['action'] ) ? filter_input( INPUT_GET, 'action' ) : filter_input( INPUT_POST, 'action' );
	$is_manage = false;
	$pledge_id = 0;

	// Merging keeps the submission's non-meta fields, like contributors and agreement, that the views also read.
	$submission = get_form_submission();
	$data       = array_merge( $submission, PledgeMeta\get_pledge_meta( $pledge_id, '', $submission ) );

	$errors        = array();
	$pledge        = null;
	$complete      = false;
	$directory_url = home_url( 'pledges' );

	if ( 'Submit Pledge' === $action ) {
		$pledge_id = process_form_new();

		if ( is_wp_error( $pledge_id ) ) {
			$errors = array_merge( $errors, $pledge_id->get_error_messages() );
		} elseif ( is_int( $pledge_id ) ) {
			$complete = true;
		}
	}

	ob_start();
	$readonly = false;
	require FiveForTheFuture\get_views_path() . 'form-pledge-new.php';

	return ob_get_clean();
}

/**
 * Process a submission from the New Pledge form.
 *
 * @return int|WP_Error The post ID of the new pledge if the form processed correctly. Otherwise WP_Error.
 */
function process_form_new() {
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'new_pledge' ) ) {
		return new WP_Error(
			'invalid_nonce',
			__( 'Your session has expired. Please submit the form again.', 'wporg-5ftf' )
		);
	}

	$submission = get_form_submission();
	$has_error  = check_invalid_submission( $submission, 'create' );
	if ( $has_error ) {
		return $has_error;
	}

	$contributors = Contributor\parse_contributors( $submission['pledge-contributors'] );
	if ( is_wp_error( $contributors ) ) {
		return $contributors;
	}

	$name = sanitize_meta(
		PledgeMeta\META_PREFIX . 'org-name',
		$submission['org-name'],
		'post',
		Pledge\CPT_ID
	);

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The file array goes to the upload API as-is.
	$logo_attachment_id = upload_image( $_FILES['org-logo'] ?? array(), $name );
	if ( is_wp_error( $logo_attachment_id ) ) {
		return $logo_attachment_id;
	}

	$new_pledge_id = Pledge\create_new_pledge( $name );

	if ( is_wp_error( $new_pledge_id ) ) {
		return $new_pledge_id;
	}

	Contributor\add_pledge_contributors( $new_pledge_id, $contributors );

	// Attach logo to the pledge.
	wp_update_post(
		array(
			'ID'          => $logo_attachment_id,
			'post_parent' => $new_pledge_id,
		)
	);
	set_post_thumbnail( $new_pledge_id, $logo_attachment_id );

	return $new_pledge_id;
}

/**
 * Render the form(s) for managing existing pledges.
 *
 * @return false|string
 */
function render_form_manage() {
	/*
	 * Prevent Gutenberg from executing this on the Edit Post screen.
	 * See https://github.com/WordPress/gutenberg/issues/18394
	 */
	if ( is_admin() ) {
		return '';
	}

	$messages = array();
	$errors   = array();

	$action     = sanitize_text_field( wp_unslash( $_REQUEST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; each action verifies its own nonce.
	$pledge_id  = absint( $_REQUEST['pledge_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked with the auth token below.
	$auth_token = sanitize_text_field( wp_unslash( $_REQUEST['auth_token'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The token is the credential being checked.

	if ( ! $pledge_id ) {
		$errors = array(
			sprintf(
				/* translators: %s: URL of the pledge directory. */
				__( 'To manage a pledge, find it in <a href="%s">the pledge directory</a> and select “Edit Pledge”. We’ll email an edit link to the pledge’s admin address.', 'wporg-5ftf' ),
				esc_url( home_url( 'pledges' ) )
			),
		);

		ob_start();
		require FiveForTheFuture\get_views_path() . 'partial-result-messages.php';
		return ob_get_clean();
	}

	$can_view_form = Auth\can_manage_pledge( $pledge_id, $auth_token );

	if ( is_wp_error( $can_view_form ) ) {
		$errors = array( wp_strip_all_tags( $can_view_form->get_error_message() ) );
	} elseif ( ! Pledge\is_active_pledge( $pledge_id ) ) {
		$errors = array(
			sprintf(
				/* translators: %s: URL of the report page. */
				__( 'This pledge has been removed from Five for the Future. If this was a mistake, please <a href="%s">contact us</a> to reactivate your pledge.', 'wporg-5ftf' ),
				get_permalink( get_page_by_path( 'report' ) )
			),
		);
	}

	if ( Pledge\is_active_pledge( $pledge_id ) && is_wp_error( $can_view_form ) ) {
		ob_start();
		require FiveForTheFuture\get_views_path() . 'partial-request-manage-link.php';
		return ob_get_clean();
	}

	if ( count( $errors ) > 0 ) {
		ob_start();
		require FiveForTheFuture\get_views_path() . 'partial-result-messages.php';
		return ob_get_clean();
	}

	if ( 'remove-pledge' === $action ) {
		$results = process_form_remove( $pledge_id, $auth_token );

		if ( is_wp_error( $results ) ) {
			$errors = $results->get_error_messages();
		} else {
			$messages = array(
				sprintf(
					/* translators: %s: URL of the report page. */
					__( 'Your pledge has been removed. If this was a mistake, please <a href="%s">contact us</a> to reactivate your pledge.', 'wporg-5ftf' ),
					get_permalink( get_page_by_path( 'report' ) )
				),
			);
		}

		ob_start();
		require FiveForTheFuture\get_views_path() . 'partial-result-messages.php';
		return ob_get_clean();
	} elseif ( 'Update Pledge' === $action ) {
		$results = process_form_manage( $pledge_id, $auth_token );

		if ( is_wp_error( $results ) ) {
			$errors = $results->get_error_messages();
		} else {
			$messages = array( __( 'Your pledge has been updated.', 'wporg-5ftf' ) );

			$meta_key = PledgeMeta\META_PREFIX . 'pledge-email-confirmed';
			if ( ! get_post( $pledge_id )->$meta_key ) {
				$messages[] = __( 'You must confirm your new email address before it will be visible.', 'wporg-5ftf' );
			}
		}
	} elseif ( 'reset-join-link' === $action ) {
		$results = process_form_reset_join_link( $pledge_id, $auth_token );

		if ( is_wp_error( $results ) ) {
			$errors = $results->get_error_messages();
		} else {
			$messages = array( __( 'The join link has been reset. The previous link no longer works.', 'wporg-5ftf' ) );
		}
	}

	$data         = PledgeMeta\get_pledge_meta( $pledge_id, '', get_form_submission() );
	$contributors = Contributor\get_pledge_contributors_data( $pledge_id );

	ob_start();
	$readonly  = false;
	$is_manage = true;
	require FiveForTheFuture\get_views_path() . 'form-pledge-manage.php';

	return ob_get_clean();
}

/**
 * Process a submission from the Manage Pledge form.
 *
 * @return WP_Error|true An error if the pledge could not be saved. Otherwise true.
 */
function process_form_manage( $pledge_id, $auth_token ) {
	$errors          = array();
	$nonce           = filter_input( INPUT_POST, '_wpnonce', FILTER_UNSAFE_RAW );
	$nonce_action    = 'manage_pledge_' . $pledge_id;
	$has_valid_nonce = wp_verify_nonce( $nonce, $nonce_action );

	/*
	 * This should be redundant, since it's also called by `render_form_manage()`, but it's good to also do it here
	 * just in case other code changes in the future, or this gets called by another flow, etc.
	 */
	$can_view_form = Auth\can_manage_pledge( $pledge_id, $auth_token );

	if ( ! $has_valid_nonce || is_wp_error( $can_view_form ) ) {
		return new WP_Error(
			'invalid_token',
			sprintf(
				/* translators: %s: URL of the pledge page, where a new link can be requested. */
				__( 'Your link has expired, please <a href="%s">obtain a new one</a>.', 'wporg-5ftf' ),
				get_permalink( $pledge_id )
			)
		);
	}

	$submission = get_form_submission();
	$has_error  = check_invalid_submission( $submission, 'update' );
	if ( $has_error ) {
		return $has_error;
	}

	PledgeMeta\save_pledge_meta( $pledge_id, $submission );

	if ( isset( $_FILES['org-logo'], $_FILES['org-logo']['tmp_name'] ) && ! empty( $_FILES['org-logo']['tmp_name'] ) ) {
		$original_logo_id   = get_post_thumbnail_id( $pledge_id );
		$logo_attachment_id = upload_image( $_FILES['org-logo'], get_post_field( 'post_title', $pledge_id, 'raw' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The file array goes to the upload API as-is.
		if ( is_wp_error( $logo_attachment_id ) ) {
			return $logo_attachment_id;
		}

		// Attach new logo to the pledge.
		wp_update_post(
			array(
				'ID'          => $logo_attachment_id,
				'post_parent' => $pledge_id,
			)
		);
		$updated = set_post_thumbnail( $pledge_id, $logo_attachment_id );

		// Trash the old logo.
		if ( $updated ) {
			$orig_logo_attachment = get_post( $original_logo_id );
			if ( $orig_logo_attachment && $pledge_id === $orig_logo_attachment->post_parent ) {
				wp_delete_attachment( $original_logo_id );
			}
		}
	}

	// If we made it to here, we've successfully saved the pledge.
	return true;
}

/**
 * Process a submission from the Remove Pledge form.
 *
 * @return WP_Error|true An error if the pledge could not be saved. Otherwise true.
 */
function process_form_remove( $pledge_id, $auth_token ) {
	$errors          = array();
	$nonce           = filter_input( INPUT_POST, '_wpnonce', FILTER_UNSAFE_RAW );
	$nonce_action    = 'remove_pledge_' . $pledge_id;
	$has_valid_nonce = wp_verify_nonce( $nonce, $nonce_action );
	$can_view_form   = Auth\can_manage_pledge( $pledge_id, $auth_token );

	if ( ! $has_valid_nonce || is_wp_error( $can_view_form ) ) {
		return new WP_Error(
			'invalid_token',
			sprintf(
				/* translators: %s: URL of the pledge page, where a new link can be requested. */
				__( 'Your link has expired, please <a href="%s">obtain a new one</a>.', 'wporg-5ftf' ),
				get_permalink( $pledge_id )
			)
		);
	}

	$result = Pledge\deactivate( $pledge_id, true, 'Organization admin deactivated via Manage form.' );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	// If we made it to here, we've successfully removed the pledge.
	return true;
}

/**
 * Process a submission from the Reset Join Link form.
 *
 * @param int    $pledge_id  The post ID of the pledge.
 * @param string $auth_token The token that authorizes managing the pledge.
 *
 * @return WP_Error|true An error if the link could not be reset. Otherwise true.
 */
function process_form_reset_join_link( $pledge_id, $auth_token ) {
	$nonce           = filter_input( INPUT_POST, '_wpnonce', FILTER_UNSAFE_RAW );
	$has_valid_nonce = wp_verify_nonce( $nonce, 'reset_join_link_' . $pledge_id );
	$can_view_form   = Auth\can_manage_pledge( $pledge_id, $auth_token );

	if ( ! $has_valid_nonce || is_wp_error( $can_view_form ) ) {
		return new WP_Error(
			'invalid_token',
			sprintf(
				/* translators: %s: URL of the pledge page, where a new link can be requested. */
				__( 'Your link has expired, please <a href="%s">obtain a new one</a>.', 'wporg-5ftf' ),
				get_permalink( $pledge_id )
			)
		);
	}

	Contributor\reset_join_link( $pledge_id );

	return true;
}

/**
 * Process a request to confirm a company's email address.
 *
 * @param string|false $value Short-circuit return value.
 * @param string       $tag   Shortcode name.
 *
 * @return bool|string
 */
function process_confirmed_email( $value, $tag ) {
	if ( ! in_array( $tag, array( '5ftf_pledge_form_new', '5ftf_pledge_form_manage' ), true ) ) {
		return $value;
	}

	$action = sanitize_text_field( wp_unslash( $_REQUEST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; the emailed token authenticates the request.
	if ( 'confirm_pledge_email' !== $action ) {
		return $value;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The emailed token authenticates the request.
	$pledge_id  = absint( $_GET['pledge_id'] ?? 0 );
	$auth_token = sanitize_text_field( wp_unslash( $_GET['auth_token'] ?? '' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$pledge = $pledge_id ? get_post( $pledge_id ) : null;

	// A confirmation token is only issued for a pledge; never confirm or publish any other post.
	if ( ! $pledge || Pledge\CPT_ID !== $pledge->post_type ) {
		return $value;
	}

	$meta_key          = PledgeMeta\META_PREFIX . 'pledge-email-confirmed';
	$already_confirmed = $pledge->$meta_key;
	$is_new_pledge     = '5ftf_pledge_form_new' === $tag;
	$is_confirmable    = accepts_email_confirmation( $pledge );

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The emailed token authenticates the request.
	$is_submission       = isset( $_POST['confirm_pledge_email'] );
	$email_confirmed     = false;
	$awaiting_submission = false;

	/*
	 * Mail scanners open links to check them, so opening the link only shows a button; the token is used up,
	 * and the email confirmed, when a person submits it.
	 */
	if ( $is_confirmable && Auth\is_valid_authentication_token( $pledge_id, $action, $auth_token, $is_submission ) ) {
		if ( $is_submission ) {
			$email_confirmed = true;

			update_post_meta( $pledge_id, $meta_key, true );
			wp_update_post(
				array(
					'ID'          => $pledge_id,
					'post_status' => 'publish',
				)
			);
			if ( $is_new_pledge ) {
				Email\send_contributor_confirmation_emails( $pledge_id );
			}
		} else {
			$awaiting_submission = true;
		}
	}

	// Show success for an already-confirmed pledge on refresh, but never gate the side effects above on it.
	if ( $already_confirmed && $is_confirmable ) {
		$email_confirmed     = true;
		$awaiting_submission = false;
	}

	ob_start();
	$directory_url = home_url( 'pledges' );
	$pledge        = get_post( $pledge_id );
	require FiveForTheFuture\get_views_path() . 'form-pledge-confirm-email.php';
	return ob_get_clean();
}

/**
 * Process a request to resed a company's confirmation email.
 *
 * @param string|false $value Short-circuit return value.
 * @param string       $tag   Shortcode name.
 *
 * @return bool|string
 */
function process_resend_confirm_email( $value, $tag ) {
	if ( ! in_array( $tag, array( '5ftf_pledge_form_new', '5ftf_pledge_form_manage' ), true ) ) {
		return $value;
	}

	$action = sanitize_text_field( wp_unslash( $_REQUEST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public resend request, throttled per pledge; a nonce adds nothing for anonymous visitors.
	if ( 'resend_pledge_confirmation' !== $action ) {
		return $value;
	}

	$pledge_id = filter_input( INPUT_GET, 'pledge_id', FILTER_VALIDATE_INT );
	$pledge    = $pledge_id ? get_post( $pledge_id ) : null;

	// Only act on a real, unconfirmed pledge; the generic notice below leaks nothing for other IDs.
	if ( $pledge && Pledge\CPT_ID === $pledge->post_type ) {
		$confirmed    = get_post_meta( $pledge->ID, PledgeMeta\META_PREFIX . 'pledge-email-confirmed', true );
		$throttle_key = 'ftf_resend_' . $pledge->ID;

		if ( ! $confirmed && accepts_email_confirmation( $pledge ) && ! get_transient( $throttle_key ) ) {
			set_transient( $throttle_key, 1, 15 * MINUTE_IN_SECONDS );
			Email\send_pledge_confirmation_email( $pledge->ID, get_post()->ID );
		}
	}

	$messages = array(
		__( 'If that pledge is awaiting confirmation, we’ve emailed a new link to the address on file for it.', 'wporg-5ftf' ),
	);

	ob_start();
	require FiveForTheFuture\get_views_path() . 'partial-result-messages.php';
	return ob_get_clean();
}

/**
 * Whether a pledge is in a state where an email confirmation still applies.
 *
 * A deactivated or trashed pledge is not awaiting anything, so a confirmation link that predates the
 * deactivation must not be able to bring it back into view.
 *
 * @param \WP_Post $pledge The pledge to check.
 * @return bool
 */
function accepts_email_confirmation( $pledge ) {
	return in_array( $pledge->post_status, array( 'draft', 'pending', 'publish' ), true );
}

/**
 * Get and sanitize $_POST values from a form submission.
 *
 * @return array
 */
function get_form_submission() {
	$input_filters = array_merge(
		// Inputs that correspond to meta values.
		wp_list_pluck( PledgeMeta\get_pledge_meta_config( 'user_input' ), 'php_filter' ),
		// Inputs with no corresponding meta value.
		array(
			'pledge-contributors' => FILTER_UNSAFE_RAW,
			'pledge-agreement'    => FILTER_VALIDATE_BOOLEAN,
		)
	);

	$result = filter_input_array( INPUT_POST, $input_filters );
	if ( ! $result ) {
		$result               = array_fill_keys( array_keys( $input_filters ), '' );
		$result['empty_post'] = true;
	}

	return $result;
}

/**
 * Check whether a submission carries shortcode syntax in a free-text field.
 *
 * @param array $submission The user input.
 *
 * @return bool
 */
function submission_has_shortcode( $submission ) {
	foreach ( array( 'org-name', 'org-description' ) as $field ) {
		if ( empty( $submission[ $field ] ) || ! is_string( $submission[ $field ] ) ) {
			continue;
		}

		$stored = sanitize_meta( PledgeMeta\META_PREFIX . $field, wp_unslash( $submission[ $field ] ), 'post', Pledge\CPT_ID );

		// Anything but a clean no-match is refused: preg_match() returns false when PCRE gives up.
		if ( 0 !== preg_match( '/' . get_shortcode_regex() . '/', $stored ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Check the submission for valid data.
 *
 * @param array  $submission The user input.
 * @param string $context    Whether this is a new pledge (`create`) or an edit to an existing one (`update`).
 *
 * @return false|WP_Error Return any errors in the submission, or false if no errors.
 */
function check_invalid_submission( $submission, $context ) {
	$has_required = PledgeMeta\has_required_pledge_meta( $submission, $context );
	if ( is_wp_error( $has_required ) ) {
		return $has_required;
	}

	if ( submission_has_shortcode( $submission ) ) {
		return new WP_Error(
			'shortcode_in_submission',
			__( 'The organization name and description cannot contain shortcodes. Please remove them and submit again.', 'wporg-5ftf' )
		);
	}

	$email = sanitize_meta(
		PledgeMeta\META_PREFIX . 'org-pledge-email',
		$submission['org-pledge-email'],
		'post',
		Pledge\CPT_ID
	);

	if ( 'create' === $context ) {
		if ( Pledge\has_existing_pledge( $email, 'email' ) ) {
			return new WP_Error(
				'existing_pledge_email',
				__( 'This email address is already connected to an existing pledge.', 'wporg-5ftf' )
			);
		}

		$domain = PledgeMeta\get_normalized_domain_from_url( $submission['org-url'] );

		if ( Pledge\has_existing_pledge( $domain, 'domain' ) ) {
			return new WP_Error(
				'existing_pledge_domain',
				__( 'A pledge already exists for this domain.', 'wporg-5ftf' )
			);
		}
	}

	return false;
}

/**
 * Upload the logo image into the media library.
 *
 * @param array  $logo  $_FILES array for the uploaded logo.
 * @param string $title Title to give the attachment.
 * @return int|WP_Error Upload attachment ID, or WP_Error if there was an error.
 */
function upload_image( $logo, $title ) {
	if ( ! $logo ) {
		return false;
	}

	// Process image.
	if ( ! function_exists( 'media_handle_upload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
	}

	if ( ! function_exists( 'check_upload_size' ) ) {
		require_once ABSPATH . 'wp-includes/ms-functions.php';
		require_once ABSPATH . 'wp-admin/includes/ms.php';
	}

	// The pledge is allowed to be nameless, but the attachment should still not be.
	if ( '' === trim( $title ) ) {
		$title = sanitize_file_name( pathinfo( $logo['name'], PATHINFO_FILENAME ) );
	}

	add_filter( 'upload_mimes', __NAMESPACE__ . '\safelist_image_mimes' );
	add_filter( 'pre_site_option_fileupload_maxk', __NAMESPACE__ . '\restrict_file_size' );
	add_filter( 'wp_handle_sideload_prefilter', 'check_upload_size' );
	add_filter( 'wp_read_image_metadata', __NAMESPACE__ . '\discard_image_metadata_text' );

	// Pass a title and pin `post_content`, so the file's own IPTC and EXIF metadata cannot reach either field.
	$logo_id = \media_handle_sideload( $logo, 0, $title, array( 'post_content' => '' ) );

	remove_filter( 'upload_mimes', __NAMESPACE__ . '\safelist_image_mimes' );
	remove_filter( 'pre_site_option_fileupload_maxk', __NAMESPACE__ . '\restrict_file_size' );
	remove_filter( 'wp_handle_sideload_prefilter', 'check_upload_size' );
	remove_filter( 'wp_read_image_metadata', __NAMESPACE__ . '\discard_image_metadata_text' );

	return $logo_id;
}

/**
 * Only allow image mime types.
 */
function safelist_image_mimes() {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'gif'          => 'image/gif',
		'png'          => 'image/png',
	);
}

/**
 * Restrict images uploaded by this form to be less than 5MB.
 */
function restrict_file_size() {
	return 5 * MB_IN_BYTES;
}

/**
 * Discard the free-text fields a submitted image claims about itself.
 *
 * `wp_read_image_metadata()` returns these through the post kses profile, which keeps `data-*` attributes, and
 * they are stored with the attachment for any later consumer to render.
 *
 * @param array $meta Metadata read from the image.
 * @return array
 */
function discard_image_metadata_text( $meta ) {
	return array_merge(
		$meta,
		array(
			'camera'    => '',
			'caption'   => '',
			'copyright' => '',
			'credit'    => '',
			'keywords'  => array(),
			'title'     => '',
		)
	);
}
