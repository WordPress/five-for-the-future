<?php
/**
 * Handle submissions to admin-ajax.php.
 */

namespace WordPressDotOrg\FiveForTheFuture\Endpoints;

use WordPressDotOrg\FiveForTheFuture\{ Auth, Contributor, Email, Pledge };
use const WordPressDotOrg\FiveForTheFuture\PledgeMeta\META_PREFIX;

add_action( 'wp_ajax_manage-contributors', __NAMESPACE__ . '\manage_contributors_handler' );
add_action( 'wp_ajax_nopriv_manage-contributors', __NAMESPACE__ . '\manage_contributors_handler' );

add_action( 'wp_ajax_send-manage-email', __NAMESPACE__ . '\send_manage_email_handler' );
add_action( 'wp_ajax_nopriv_send-manage-email', __NAMESPACE__ . '\send_manage_email_handler' );

/**
 * Handle the AJAX request for managing contributors on a pledge.
 * This responds to adding, removing, and resending emails to contributors.
 */
function manage_contributors_handler() {
	check_ajax_referer( 'manage-contributors', '_ajax_nonce' );

	$action         = filter_input( INPUT_POST, 'manage_action' );
	$pledge_id      = filter_input( INPUT_POST, 'pledge_id', FILTER_VALIDATE_INT );
	$contributor_id = filter_input( INPUT_POST, 'contributor_id', FILTER_VALIDATE_INT );
	$token          = filter_input( INPUT_POST, '_token' );
	$authenticated  = Auth\can_manage_pledge( $pledge_id, $token );
	$pledge         = get_post( $pledge_id );

	// A removed pledge can't be managed anymore, even with a manage link that is still valid.
	if ( is_wp_error( $authenticated ) || ! Pledge\is_active_pledge( $pledge_id ) ) {
		wp_send_json(
			array(
				'success' => false,
				'message' => __( 'Sorry, you don’t have permissions to do that.', 'wporg-5ftf' ),
			)
		);
	}

	switch ( $action ) {
		case 'resend-contributor-confirmation':
			$contributor = require_pledge_contributor( $pledge_id, $contributor_id );
			Email\send_contributor_confirmation_emails( $pledge_id, $contributor->ID );
			wp_send_json(
				array(
					'success' => true,
					/* translators: %s: Contributor username. */
					'message' => sprintf( __( 'Confirmation email sent to %s.', 'wporg-5ftf' ), $contributor->post_title ),
				)
			);
			break;

		case 'remove-contributor':
			$contributor = require_pledge_contributor( $pledge_id, $contributor_id );

			// Trash contributor.
			Contributor\remove_contributor( $contributor->ID );
			wp_send_json(
				array(
					'success'      => true,
					'contributors' => Contributor\get_pledge_contributors_data( $pledge_id ),
				)
			);
			break;

		case 'add-contributor':
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each username is sanitized in parse_contributors().
			$new_contributors = Contributor\parse_contributors( wp_unslash( $_POST['contributors'] ?? '' ), $pledge->ID );
			if ( is_wp_error( $new_contributors ) ) {
				wp_send_json(
					array(
						'success' => false,
						'message' => $new_contributors->get_error_message(),
					)
				);
			}

			$contributor_ids = Contributor\add_pledge_contributors( $pledge_id, $new_contributors );
			if ( 'publish' === $pledge->post_status ) {
				foreach ( $contributor_ids as $contributor_id ) {
					Email\send_contributor_confirmation_emails( $pledge_id, $contributor_id );
				}
			}

			// Fetch all contributors, now that the new ones have been added.
			$contributors = Contributor\get_pledge_contributors_data( $pledge_id );

			wp_send_json(
				array(
					'success'      => true,
					'contributors' => $contributors,
				)
			);
			break;
	}

	// No matching action, we can just exit.
	wp_die();
}

/**
 * Get a contributor post after confirming it belongs to the given pledge, or die with a JSON error.
 *
 * The manage token only authorizes `$pledge_id`, so any contributor being
 * acted on must be a child of that pledge.
 *
 * @param int $pledge_id      The pledge the request is authorized for.
 * @param int $contributor_id The contributor to act on.
 *
 * @return \WP_Post
 */
function require_pledge_contributor( $pledge_id, $contributor_id ) {
	$contributor = $contributor_id ? get_post( $contributor_id ) : null;

	if ( ! $contributor
		|| Contributor\CPT_ID !== $contributor->post_type
		|| (int) $contributor->post_parent !== (int) $pledge_id
	) {
		wp_send_json(
			array(
				'success' => false,
				'message' => __( 'Sorry, you don’t have permissions to do that.', 'wporg-5ftf' ),
			)
		);
	}

	return $contributor;
}

/**
 * Handle the AJAX request for managing a pledge.
 * This responds to a request for a pledge manage link.
 */
function send_manage_email_handler() {
	check_ajax_referer( 'send-manage-email', '_ajax_nonce' );

	$pledge_id   = filter_input( INPUT_POST, 'pledge_id', FILTER_VALIDATE_INT );
	$email       = strtolower( filter_input( INPUT_POST, 'email', FILTER_VALIDATE_EMAIL ) );
	$valid_email = strtolower( get_post( $pledge_id )->{ META_PREFIX . 'org-pledge-email' } ?? '' );

	if ( $valid_email && $valid_email === $email ) {
		$message_sent = Email\send_manage_pledge_link( $pledge_id );

		if ( $message_sent ) {
			$result = array(
				'success' => true,
				'message' => __( 'Thanks! We’ve emailed you a link you can open in order to update your pledge.', 'wporg-5ftf' ),
			);
		} else {
			$result = array(
				'success' => false,
				'message' => __( 'There was an error while trying to send the email.', 'wporg-5ftf' ),
			);
		}
	} else {
		$error_message = sprintf(
			/* translators: %s: URL of the contact page. */
			__( 'That’s not the address that we have for this pledge. If you don’t know the email associated with this pledge, <a href="%s">please contact us for help.</a>', 'wporg-5ftf' ),
			get_permalink( get_page_by_path( 'report' ) )
		);

		$result = array(
			'success' => false,
			'message' => $error_message,
		);
	}

	wp_send_json( $result );
}
