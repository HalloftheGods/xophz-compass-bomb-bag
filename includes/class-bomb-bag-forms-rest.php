<?php
/**
 * Public signup endpoint: POST /xophz-compass/v1/bomb-bag/subscribe
 *
 * Any site (this one, or another domain such as planner.mycompassconsulting.com) can post a
 * signup here. WordPress answers cross-origin requests with CORS headers, and a form-encoded
 * POST needs no preflight. Guards:
 * - only lists with allow_public_signup = 1 accept signups (403 otherwise, nothing written);
 * - a filled "website" field (honeypot) gets a normal-looking success and writes nothing;
 * - at most RATE_LIMIT signups per client address per RATE_WINDOW seconds (429 after that).
 *
 * Params: email (required), list_id (required), first_name, last_name, source (default
 * "public_form"), website (honeypot, leave empty).
 */
class Xophz_Compass_Bomb_Bag_Forms_Rest {
	const RATE_LIMIT  = 5;
	const RATE_WINDOW = 600;

	private $namespace;

	public function __construct() {
		$this->namespace = 'xophz-compass/v1';
	}

	public function register_routes() {
		register_rest_route( $this->namespace, '/bomb-bag/subscribe', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_subscription' ),
			'permission_callback' => '__return_true', // Public endpoint; guarded in the handler.
		) );
	}

	public function handle_subscription( $request ) {
		global $wpdb;

		$success = rest_ensure_response( array(
			'success' => true,
			'message' => "You're on the list. Check your inbox soon.",
		) );

		$isBot = '' !== trim( (string) $request->get_param( 'website' ) );
		if ( $isBot ) {
			return $success;
		}

		$email = strtolower( trim( (string) $request->get_param( 'email' ) ) );
		$email = sanitize_email( $email );
		if ( empty( $email ) || ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', 'Please enter a valid email address.', array( 'status' => 400 ) );
		}

		$list_id = absint( $request->get_param( 'list_id' ) );
		$lists   = $wpdb->prefix . 'bomb_bag_lists';
		$isOpen  = $list_id && (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT allow_public_signup FROM {$lists} WHERE id = %d",
			$list_id
		) ) === 1;
		if ( ! $isOpen ) {
			return new WP_Error( 'list_closed', 'This list does not accept signups.', array( 'status' => 403 ) );
		}

		$rate_key = 'bomb_bag_signup_' . md5( Bomb_Bag_Signup_IP::resolve() );
		$attempts = (int) get_transient( $rate_key );
		if ( $attempts >= self::RATE_LIMIT ) {
			return new WP_Error( 'too_many', 'Too many signups from your connection. Please try again in a few minutes.', array( 'status' => 429 ) );
		}
		set_transient( $rate_key, $attempts + 1, self::RATE_WINDOW );

		$subscribers = $wpdb->prefix . 'bomb_bag_subscribers';
		$memberships = $wpdb->prefix . 'bomb_bag_list_subscribers';
		$first_name  = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		$last_name   = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		$source      = substr( sanitize_key( (string) $request->get_param( 'source' ) ), 0, 100 ) ?: 'public_form';

		$subscriber = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$subscribers} WHERE email = %s", $email ) );

		if ( $subscriber ) {
			$subscriber_id = (int) $subscriber->id;
			$update        = array();
			if ( $first_name ) {
				$update['first_name'] = $first_name;
			}
			if ( $last_name ) {
				$update['last_name'] = $last_name;
			}
			// Signing up again is a fresh, explicit opt-in, so it reactivates an unsubscribed address.
			// Bounced and complained addresses stay as they are.
			if ( 'unsubscribed' === $subscriber->status ) {
				$update['status']          = 'active';
				$update['unsubscribed_at'] = null;
			}
			if ( $update ) {
				$wpdb->update( $subscribers, $update, array( 'id' => $subscriber_id ) );
			}
		} else {
			$inserted = $wpdb->insert( $subscribers, array(
				'email'         => $email,
				'first_name'    => $first_name,
				'last_name'     => $last_name,
				'status'        => 'active',
				'source'        => $source,
				'subscribed_at' => current_time( 'mysql' ),
				'created_at'    => current_time( 'mysql' ),
			) );
			if ( ! $inserted ) {
				return new WP_Error( 'subscribe_failed', 'Something went wrong. Please try again.', array( 'status' => 500 ) );
			}
			$subscriber_id = (int) $wpdb->insert_id;
		}

		$added = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$memberships} (list_id, subscriber_id) VALUES (%d, %d)",
			$list_id,
			$subscriber_id
		) );

		// Announce a new list membership once, so journeys triggered by this list enroll them.
		if ( $added ) {
			do_action( 'bomb_bag_subscriber_created', $subscriber_id, $list_id );
		}

		return $success;
	}
}
