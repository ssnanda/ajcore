<?php
/**
 * Plaid API client (JSON over HTTPS; no SDK). Plaid is only a data source: every call here reads from Plaid or manages
 * the link; storage and everything after it is ours.
 *
 * Endpoints used: /link/token/create, /item/public_token/exchange, /accounts/get, /transactions/sync, /item/remove.
 * Balances come from /accounts/get (Plaid's cached balances; the paid real-time /accounts/balance/get is not used).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Finance_Plaid {

	public static function base() {
		return 'production' === AJCore_Finance_Store::settings()['plaid_env'] ? 'https://production.plaid.com' : 'https://sandbox.plaid.com';
	}

	public static function configured() {
		return '' !== AJCore_Finance_Store::settings()['plaid_client_id'] && '' !== AJCore_Finance_Store::secret();
	}

	/**
	 * One API call. Returns array( 'status' => int, 'body' => array|null, 'error' => string, 'error_code' => string ).
	 * Never throws. Plaid errors carry error_type / error_code / error_message.
	 */
	public static function call( $path, array $body ) {
		$s = AJCore_Finance_Store::settings();
		if ( ! self::configured() ) {
			return array( 'status' => 0, 'body' => null, 'error' => 'Plaid client ID or the ' . $s['plaid_env'] . ' secret is not set (Settings → Finance).', 'error_code' => 'NOT_CONFIGURED' );
		}
		$body = array_merge( array( 'client_id' => $s['plaid_client_id'], 'secret' => AJCore_Finance_Store::secret() ), $body );
		$res  = wp_remote_post(
			self::base() . $path,
			array(
				'timeout' => 45,
				'headers' => array( 'Content-Type' => 'application/json', 'Plaid-Version' => '2020-09-14' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'status' => 0, 'body' => null, 'error' => $res->get_error_message(), 'error_code' => 'HTTP' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$data = is_array( $data ) ? $data : null;
		if ( $code >= 200 && $code < 300 ) {
			return array( 'status' => $code, 'body' => $data, 'error' => '', 'error_code' => '' );
		}
		$msg = $data && ! empty( $data['error_message'] ) ? (string) $data['error_message'] : 'HTTP ' . $code;
		if ( $data && ! empty( $data['display_message'] ) && $data['display_message'] !== $msg ) {
			$msg .= ' (' . $data['display_message'] . ')';
		}
		return array( 'status' => $code, 'body' => $data, 'error' => $msg, 'error_code' => $data && ! empty( $data['error_code'] ) ? (string) $data['error_code'] : 'HTTP_' . $code );
	}

	/** Link token for a new link, or update mode (re-login) when an access token is given. */
	public static function link_token( $access_token = '' ) {
		$s    = AJCore_Finance_Store::settings();
		$name = '' !== (string) $s['link_name'] ? (string) $s['link_name'] : get_bloginfo( 'name' );
		$body = array(
			'client_name'   => substr( '' !== $name ? $name : 'AJCore', 0, 30 ),
			'language'      => 'en',
			'country_codes' => array( 'US' ),
			'user'          => array( 'client_user_id' => AJCore_Finance_Store::site() . ':' . get_current_user_id() ),
		);
		$hook = AJCore_Finance_Store::webhook_url();
		if ( '' !== $hook && 0 === strpos( $hook, 'https://' ) ) {
			$body['webhook'] = $hook; // Plaid needs a public https URL; local DDEV sites rely on the hourly sync.
		}
		if ( '' !== $s['redirect_uri'] ) {
			$body['redirect_uri'] = $s['redirect_uri'];
		}
		// Only the account types chosen in Settings → Finance are offered (Plaid account_filters); all four = no filter.
		$types = array_values( array_intersect( array( 'depository', 'credit', 'loan', 'investment' ), (array) $s['account_types'] ) );
		if ( $types && count( $types ) < 4 ) {
			$body['account_filters'] = array();
			foreach ( $types as $t ) {
				$body['account_filters'][ $t ] = array( 'account_subtypes' => array( 'all' ) );
			}
		}
		if ( '' !== $access_token ) {
			$body['access_token'] = $access_token; // update mode: no products
			$body['update']       = array( 'account_selection_enabled' => true ); // lets the user add or drop accounts on reconnect
		} else {
			$body['products']     = array( 'transactions' );
			$body['transactions'] = array( 'days_requested' => (int) $s['days_requested'] );
		}
		return self::call( '/link/token/create', $body );
	}

	public static function exchange( $public_token ) {
		return self::call( '/item/public_token/exchange', array( 'public_token' => $public_token ) );
	}

	public static function accounts( $access_token ) {
		return self::call( '/accounts/get', array( 'access_token' => $access_token ) );
	}

	public static function transactions_sync( $access_token, $cursor, $count = 500 ) {
		$body = array( 'access_token' => $access_token, 'count' => $count );
		if ( '' !== (string) $cursor ) {
			$body['cursor'] = (string) $cursor;
		}
		return self::call( '/transactions/sync', $body );
	}

	public static function remove_item( $access_token ) {
		return self::call( '/item/remove', array( 'access_token' => $access_token ) );
	}

	/** Item status from a Plaid error code (ok when the call worked). */
	public static function status_for_error( $code ) {
		switch ( (string) $code ) {
			case '':
				return 'ok';
			case 'ITEM_LOGIN_REQUIRED':
			case 'PENDING_EXPIRATION':
			case 'INVALID_CREDENTIALS':
			case 'INVALID_MFA':
			case 'ITEM_LOCKED':
			case 'USER_SETUP_REQUIRED':
			case 'MFA_NOT_SUPPORTED':
				return 'login_required';
			case 'ITEM_NOT_FOUND':
			case 'INVALID_ACCESS_TOKEN':
				return 'disconnected';
			case 'PRODUCT_NOT_READY':
				return 'ok'; // first history still loading at Plaid; try again later
			default:
				return 'error';
		}
	}
}
