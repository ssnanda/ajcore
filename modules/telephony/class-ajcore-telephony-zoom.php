<?php
/**
 * Zoom API client for Telephony Management (Server-to-Server OAuth, Phone API v2).
 *
 * Nothing here assumes an endpoint works for this account: probe() calls each read endpoint once and records the HTTP
 * status, and every screen/action is enabled from that record. Write actions are listed in actions() with their
 * endpoint; a failed write returns Zoom's own error text and is never reported as done. Endpoints that are portal-only
 * (or not confirmed) are 'manual' actions: the UI shows the Zoom admin portal entry point and a task to tick off.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Zoom {

	const API   = 'https://api.zoom.us/v2';
	const TOKEN = 'ajcore_tel_zoom_token';

	/** Read endpoints the probe checks: capability key => path. */
	public static function probe_endpoints() {
		return array(
			'users_me'           => '/users/me',
			'phone_users'        => '/phone/users?page_size=1',
			'phone_numbers'      => '/phone/numbers?page_size=1',
			'calling_plans'      => '/phone/calling_plans',
			'phone_sites'        => '/phone/sites?page_size=1',
			'devices'            => '/phone/devices?type=assigned&page_size=1',
			'common_areas'       => '/phone/common_areas?page_size=1',
			'call_queues'        => '/phone/call_queues?page_size=1',
			'auto_receptionists' => '/phone/auto_receptionists?page_size=1',
			'shared_line_groups' => '/phone/shared_line_groups?page_size=1',
			'provision_templates'=> '/phone/provision_templates?page_size=1',
			'setting_templates'  => '/phone/setting_templates?page_size=1',
			'emergency_addresses'=> '/phone/emergency_addresses?page_size=1',
			'call_history'       => '/phone/call_history?page_size=1',
			'call_logs'          => '/phone/call_logs?page_size=1',
			'account_settings'   => '/phone/account_settings',
			'plans'              => '/accounts/me/plans',
			'plans_usage'        => '/accounts/me/plans/usage',
			'billing_invoices'   => '/accounts/me/billing/invoices',
		);
	}

	/** Human labels for the capability list. */
	public static function capability_labels() {
		return array(
			'users_me'            => 'Account identity',
			'phone_users'         => 'Phone users',
			'phone_numbers'       => 'Phone numbers',
			'calling_plans'       => 'Calling plans (licenses)',
			'phone_sites'         => 'Sites',
			'devices'             => 'Desk phones / ATAs',
			'common_areas'        => 'Common-area phones',
			'call_queues'         => 'Call queues',
			'auto_receptionists'  => 'Auto receptionists / IVR',
			'shared_line_groups'  => 'Shared line groups',
			'provision_templates' => 'Provisioning templates',
			'setting_templates'   => 'Setting templates (policies)',
			'emergency_addresses' => 'Emergency addresses',
			'call_history'        => 'Call history',
			'call_logs'           => 'Call logs (legacy)',
			'account_settings'    => 'Account phone settings',
			'plans'               => 'Subscription plans (billing API)',
			'plans_usage'         => 'Plan usage (billing API)',
			'billing_invoices'    => 'Invoices (billing API)',
		);
	}

	// ── auth + transport ────────────────────────────────────────────────────────

	public static function configured() {
		$s = AJCore_Telephony_Store::settings();
		return '' !== $s['zoom_account_id'] && '' !== $s['zoom_client_id'] && '' !== $s['zoom_client_secret'];
	}

	public static function token( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}
		$s = AJCore_Telephony_Store::settings();
		if ( ! self::configured() ) {
			return new WP_Error( 'tel_not_configured', 'Zoom credentials are not set (Settings, Telephony).' );
		}
		$res = wp_remote_post(
			'https://zoom.us/oauth/token?grant_type=account_credentials&account_id=' . rawurlencode( $s['zoom_account_id'] ),
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $s['zoom_client_id'] . ':' . $s['zoom_client_secret'] ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			$msg = isset( $body['reason'] ) ? $body['reason'] : ( isset( $body['error'] ) ? $body['error'] : 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
			return new WP_Error( 'tel_token', 'Zoom token request failed: ' . $msg );
		}
		$ttl = max( 60, (int) ( isset( $body['expires_in'] ) ? $body['expires_in'] : 3600 ) - 120 );
		set_transient( self::TOKEN, $body['access_token'], $ttl );
		update_option( 'ajcore_tel_zoom_scopes', isset( $body['scope'] ) ? (string) $body['scope'] : '', false );
		return $body['access_token'];
	}

	/**
	 * One API call. Returns array( 'status' => int, 'body' => array|null, 'error' => string ) and never throws.
	 * 429 is retried (Retry-After, at most twice); 401 refreshes the token once.
	 */
	public static function call( $method, $path, $body = null, $tries = 0, $refreshed = false ) {
		$token = self::token( $refreshed );
		if ( is_wp_error( $token ) ) {
			return array( 'status' => 0, 'body' => null, 'error' => $token->get_error_message() );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'status' => 0, 'body' => null, 'error' => $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 401 === $code && ! $refreshed ) {
			delete_transient( self::TOKEN );
			return self::call( $method, $path, $body, $tries, true );
		}
		if ( 429 === $code && $tries < 2 ) {
			$wait = (int) wp_remote_retrieve_header( $res, 'retry-after' );
			sleep( max( 1, min( 10, $wait ? $wait : 2 ) ) );
			return self::call( $method, $path, $body, $tries + 1, $refreshed );
		}
		$err = '';
		if ( $code < 200 || $code >= 300 ) {
			$err = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
			if ( is_array( $data ) && isset( $data['code'] ) ) {
				$err .= ' (Zoom code ' . $data['code'] . ')';
			}
		}
		return array( 'status' => $code, 'body' => is_array( $data ) ? $data : null, 'error' => $err );
	}

	/** GET every page of a list endpoint. Returns array( 'items' => [], 'error' => '' , 'status' => int ). */
	public static function list_all( $path, $key, $max_pages = 50 ) {
		$items = array();
		$token = '';
		$sep   = false === strpos( $path, '?' ) ? '?' : '&';
		for ( $i = 0; $i < $max_pages; $i++ ) {
			$url = $path . $sep . 'page_size=100' . ( '' !== $token ? '&next_page_token=' . rawurlencode( $token ) : '' );
			$r   = self::call( 'GET', $url );
			if ( '' !== $r['error'] ) {
				return array( 'items' => $items, 'error' => $r['error'], 'status' => $r['status'] );
			}
			foreach ( (array) ( isset( $r['body'][ $key ] ) ? $r['body'][ $key ] : array() ) as $row ) {
				$items[] = $row;
			}
			$token = isset( $r['body']['next_page_token'] ) ? (string) $r['body']['next_page_token'] : '';
			if ( '' === $token ) {
				break;
			}
		}
		return array( 'items' => $items, 'error' => '', 'status' => 200 );
	}

	/**
	 * Call every probe endpoint; returns key => array( status, ok, error[, rate_limited] ).
	 * A 429 (Zoom rate limit, still there after call()'s retries) says nothing about access, so the previous result is
	 * kept and the row is flagged rate_limited instead of being recorded as unavailable.
	 */
	public static function probe( array $previous = array() ) {
		$out = array();
		foreach ( self::probe_endpoints() as $key => $path ) {
			$r           = self::call( 'GET', $path );
			$limited     = 429 === (int) $r['status'];
			$out[ $key ] = array(
				'label'  => isset( self::capability_labels()[ $key ] ) ? self::capability_labels()[ $key ] : $key,
				'status' => $r['status'],
				'ok'     => $limited ? ! empty( $previous[ $key ]['ok'] ) : ( $r['status'] >= 200 && $r['status'] < 300 ),
				'error'  => $r['error'],
			);
			if ( $limited ) {
				$out[ $key ]['rate_limited'] = true;
			}
			if ( 'users_me' === $key && $out[ $key ]['ok'] ) {
				$out[ $key ]['identity'] = array(
					'name'       => trim( ( isset( $r['body']['first_name'] ) ? $r['body']['first_name'] : '' ) . ' ' . ( isset( $r['body']['last_name'] ) ? $r['body']['last_name'] : '' ) ),
					'email'      => isset( $r['body']['email'] ) ? $r['body']['email'] : '',
					'account_id' => isset( $r['body']['account_id'] ) ? $r['body']['account_id'] : '',
					'role'       => isset( $r['body']['role_name'] ) ? $r['body']['role_name'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Scopes Zoom said are missing ("does not contain scopes: [a, b]"; several names in one bracket = any one of them).
	 * Rows: scope, for (capability labels), either (the other names that would also do).
	 */
	public static function missing_scopes( array $caps ) {
		$rows = array();
		foreach ( $caps as $c ) {
			if ( empty( $c['error'] ) || ! preg_match( '/scopes?:\s*\[([^\]]+)\]/i', (string) $c['error'], $m ) ) {
				continue;
			}
			$names = array_values( array_filter( preg_split( '/[\s,]+/', $m[1] ) ) );
			foreach ( $names as $scope ) {
				if ( ! isset( $rows[ $scope ] ) ) {
					$rows[ $scope ] = array( 'scope' => $scope, 'for' => array(), 'either' => array() );
				}
				$label = isset( $c['label'] ) ? (string) $c['label'] : '';
				if ( '' !== $label && ! in_array( $label, $rows[ $scope ]['for'], true ) ) {
					$rows[ $scope ]['for'][] = $label;
				}
				$rows[ $scope ]['either'] = array_values( array_unique( array_merge( $rows[ $scope ]['either'], array_diff( $names, array( $scope ) ) ) ) );
			}
		}
		ksort( $rows );
		return array_values( $rows );
	}

	/** Scopes the current token carries (from the token response), sorted. */
	public static function granted_scopes() {
		$s = preg_split( '/\s+/', trim( (string) get_option( 'ajcore_tel_zoom_scopes', '' ) ) );
		$s = array_values( array_filter( $s ) );
		sort( $s );
		return $s;
	}

	public static function can( $account, $cap ) {
		$caps = AJCore_Telephony_Store::unjson( $account ? $account['capabilities'] : '' );
		return ! empty( $caps[ $cap ]['ok'] );
	}

	/** ok | rate_limited (Zoom said 429 when last probed; try again later) | no. */
	public static function cap_state( $account, $cap ) {
		$caps = AJCore_Telephony_Store::unjson( $account ? $account['capabilities'] : '' );
		if ( ! empty( $caps[ $cap ]['ok'] ) ) {
			return 'ok';
		}
		return ! empty( $caps[ $cap ]['rate_limited'] ) ? 'rate_limited' : 'no';
	}

	/** Device brands Zoom accepts as the device type when adding a desk phone (suggestions; free text is allowed). */
	const DEVICE_TYPES = array( 'Algo', 'AudioCodes', 'Cisco', 'CyberData', 'Grandstream', 'Poly', 'Yealink', 'Other' );

	/**
	 * Add (provision) a desk phone or ATA. Zoom: POST /phone/devices. Returns array( ok, message, zoom device id ).
	 * The MAC is sent as 12 hex characters without separators.
	 */
	public static function add_device( array $p ) {
		$mac  = strtolower( preg_replace( '/[^0-9a-fA-F]/', '', (string) ( isset( $p['mac_address'] ) ? $p['mac_address'] : '' ) ) );
		$name = sanitize_text_field( (string) ( isset( $p['display_name'] ) ? $p['display_name'] : '' ) );
		$type = sanitize_text_field( (string) ( isset( $p['type'] ) ? $p['type'] : '' ) );
		if ( 12 !== strlen( $mac ) ) {
			return array( false, 'The MAC address must have 12 hex digits.', '' );
		}
		if ( '' === $name || '' === $type ) {
			return array( false, 'Display name and brand are required.', '' );
		}
		$body = array( 'mac_address' => $mac, 'display_name' => $name, 'type' => $type );
		foreach ( array( 'model', 'provision_template_id', 'assigned_to' ) as $k ) {
			$v = sanitize_text_field( (string) ( isset( $p[ $k ] ) ? $p[ $k ] : '' ) );
			if ( '' !== $v ) {
				$body[ $k ] = $v;
			}
		}
		$r  = self::call( 'POST', '/phone/devices', $body );
		$ok = '' === $r['error'];
		return array( $ok, $ok ? 'Zoom added the device (HTTP ' . $r['status'] . ').' : 'Zoom refused: ' . $r['error'], $ok && isset( $r['body']['id'] ) ? (string) $r['body']['id'] : '', $body, $r );
	}

	// ── write actions ───────────────────────────────────────────────────────────

	/**
	 * Action catalog. kind => action => definition:
	 *  label, cap (probe key that must be ok), mode api|manual, fields (editable param names),
	 *  effects (stops_service, frees_entitlement, reduces_bill), reversible.
	 * build( resource, params ) returns array( method, path, body ) for api actions.
	 */
	public static function actions() {
		return array(
			'user'              => array(
				'update_profile'     => array( 'label' => 'Edit extension / site', 'cap' => 'phone_users', 'fields' => array( 'extension_number', 'site_id' ), 'reversible' => true ),
				'assign_number'      => array( 'label' => 'Assign phone number', 'cap' => 'phone_numbers', 'fields' => array( 'number_id' ), 'reversible' => true ),
				'unassign_number'    => array( 'label' => 'Unassign phone number', 'cap' => 'phone_numbers', 'fields' => array( 'number_id' ), 'reversible' => true, 'effects' => array( 'stops_service' ) ),
				'assign_plan'        => array( 'label' => 'Assign calling plan', 'cap' => 'calling_plans', 'fields' => array( 'plan_type' ), 'reversible' => true ),
				'remove_plan'        => array( 'label' => 'Remove calling plan (license)', 'cap' => 'calling_plans', 'fields' => array( 'plan_type' ), 'reversible' => true, 'effects' => array( 'stops_service', 'frees_entitlement' ) ),
				'update_settings'    => array( 'label' => 'Edit user phone settings (JSON)', 'cap' => 'phone_users', 'fields' => array( 'patch' ), 'reversible' => true ),
				'call_handling'      => array( 'label' => 'Edit call handling: hours, holidays, forwarding, overflow (JSON)', 'cap' => 'phone_users', 'fields' => array( 'setting_type', 'patch' ), 'reversible' => true ),
				'disable_phone'      => array( 'label' => 'Disable phone access in Zoom portal', 'mode' => 'manual', 'reversible' => true, 'effects' => array( 'stops_service' ) ),
			),
			'number'            => array(
				'update_number'      => array( 'label' => 'Edit display name / site', 'cap' => 'phone_numbers', 'fields' => array( 'display_name', 'site_id' ), 'reversible' => true ),
				'unassign'           => array( 'label' => 'Unassign from current owner', 'cap' => 'phone_numbers', 'reversible' => true, 'effects' => array( 'stops_service' ) ),
				'transfer'           => array( 'label' => 'Port out / transfer number (Zoom portal)', 'mode' => 'manual', 'reversible' => false, 'effects' => array( 'stops_service', 'reduces_bill' ) ),
				'release'            => array( 'label' => 'Release number back to Zoom (permanent)', 'mode' => 'manual', 'reversible' => false, 'effects' => array( 'stops_service', 'reduces_bill' ) ),
			),
			'device'            => array(
				'update_device'      => array( 'label' => 'Edit name / template', 'cap' => 'devices', 'fields' => array( 'display_name', 'provision_template_id' ), 'reversible' => true ),
				'assign_extension'   => array( 'label' => 'Assign to extension', 'cap' => 'devices', 'fields' => array( 'extension_id' ), 'reversible' => true ),
				'unassign_extension' => array( 'label' => 'Unassign extension', 'cap' => 'devices', 'fields' => array( 'extension_id' ), 'reversible' => true, 'effects' => array( 'stops_service', 'frees_entitlement' ) ),
				'reboot'             => array( 'label' => 'Reboot', 'cap' => 'devices', 'reversible' => true ),
				'delete_device'      => array( 'label' => 'Remove device from Zoom', 'cap' => 'devices', 'reversible' => false, 'effects' => array( 'stops_service' ) ),
				'reclaim'            => array( 'label' => 'Collect the physical phone', 'mode' => 'manual', 'reversible' => true ),
			),
			'common_area'       => array(
				'update_common_area' => array( 'label' => 'Edit (JSON)', 'cap' => 'common_areas', 'fields' => array( 'patch' ), 'reversible' => true ),
				'call_handling'      => array( 'label' => 'Edit call handling (JSON)', 'cap' => 'common_areas', 'fields' => array( 'setting_type', 'patch' ), 'reversible' => true ),
			),
			'call_queue'        => array(
				'update_queue'       => array( 'label' => 'Edit queue (JSON)', 'cap' => 'call_queues', 'fields' => array( 'patch' ), 'reversible' => true ),
				'add_member'         => array( 'label' => 'Add member', 'cap' => 'call_queues', 'fields' => array( 'user_id' ), 'reversible' => true ),
				'remove_member'      => array( 'label' => 'Remove member', 'cap' => 'call_queues', 'fields' => array( 'member_id' ), 'reversible' => true, 'effects' => array( 'stops_service' ) ),
				'call_handling'      => array( 'label' => 'Edit call handling: hours, holidays, overflow (JSON)', 'cap' => 'call_queues', 'fields' => array( 'setting_type', 'patch' ), 'reversible' => true ),
			),
			'auto_receptionist' => array(
				'update_ar'          => array( 'label' => 'Edit auto receptionist (JSON)', 'cap' => 'auto_receptionists', 'fields' => array( 'patch' ), 'reversible' => true ),
				'update_ivr'         => array( 'label' => 'Edit IVR menu (JSON)', 'cap' => 'auto_receptionists', 'fields' => array( 'patch' ), 'reversible' => true ),
				'call_handling'      => array( 'label' => 'Edit call handling: hours, holidays (JSON)', 'cap' => 'auto_receptionists', 'fields' => array( 'setting_type', 'patch' ), 'reversible' => true ),
			),
			'shared_line_group' => array(
				'update_slg'         => array( 'label' => 'Edit group (JSON)', 'cap' => 'shared_line_groups', 'fields' => array( 'patch' ), 'reversible' => true ),
				'add_member'         => array( 'label' => 'Add member', 'cap' => 'shared_line_groups', 'fields' => array( 'user_id' ), 'reversible' => true ),
				'remove_member'      => array( 'label' => 'Remove member', 'cap' => 'shared_line_groups', 'fields' => array( 'member_id' ), 'reversible' => true, 'effects' => array( 'stops_service' ) ),
			),
			'site'              => array(
				'update_site'        => array( 'label' => 'Edit site (JSON)', 'cap' => 'phone_sites', 'fields' => array( 'patch' ), 'reversible' => true ),
			),
		);
	}

	public static function action_def( $kind, $action ) {
		$all = self::actions();
		if ( ! isset( $all[ $kind ][ $action ] ) ) {
			return null;
		}
		$d = $all[ $kind ][ $action ];
		$d = wp_parse_args( $d, array( 'mode' => 'api', 'cap' => '', 'fields' => array(), 'effects' => array(), 'reversible' => true ) );
		return $d;
	}

	/** Actions available for a resource on this account (api ones gated by the probe). */
	public static function actions_for( $account, $resource ) {
		$out = array();
		foreach ( (array) ( self::actions()[ $resource['kind'] ] ?? array() ) as $key => $d ) {
			$d   = self::action_def( $resource['kind'], $key );
			$ok  = 'manual' === $d['mode'] || self::can( $account, $d['cap'] );
			$out[] = array(
				'key'        => $key,
				'label'      => $d['label'],
				'mode'       => $d['mode'],
				'fields'     => $d['fields'],
				'reversible' => (bool) $d['reversible'],
				'effects'    => $d['effects'],
				'available'  => $ok,
				'reason'     => $ok ? '' : 'Not available for this Zoom account (probe: ' . $d['cap'] . ')',
			);
		}
		return $out;
	}

	private static function patch_body( $params ) {
		$p = isset( $params['patch'] ) ? $params['patch'] : array();
		if ( is_string( $p ) ) {
			$p = json_decode( $p, true );
		}
		return is_array( $p ) ? $p : null;
	}

	/** Extension id Zoom uses for call handling (users, common areas, queues, ARs all have one). */
	private static function extension_id( $r ) {
		$d = $r['data'];
		foreach ( array( 'extension_id', 'id' ) as $k ) {
			if ( ! empty( $d[ $k ] ) ) {
				return (string) $d[ $k ];
			}
		}
		return (string) $r['external_id'];
	}

	/**
	 * Request for an api action. Returns array( method, path, body ) or WP_Error for bad params.
	 */
	public static function build( $resource, $action, array $params ) {
		$id  = rawurlencode( (string) $resource['external_id'] );
		$req = static function ( $k ) use ( $params ) {
			return isset( $params[ $k ] ) && '' !== (string) $params[ $k ] ? (string) $params[ $k ] : null;
		};
		$need = static function ( $k ) use ( $req ) {
			return null === $req( $k ) ? new WP_Error( 'tel_param', 'Missing ' . $k . '.' ) : $req( $k );
		};
		$patch = self::patch_body( $params );
		switch ( $resource['kind'] . ':' . $action ) {
			case 'user:update_profile':
				$b = array_filter( array( 'extension_number' => $req( 'extension_number' ), 'site_id' => $req( 'site_id' ) ) );
				return $b ? array( 'PATCH', "/phone/users/{$id}", $b ) : new WP_Error( 'tel_param', 'Nothing to change.' );
			case 'user:assign_number':
				$n = $need( 'number_id' );
				return is_wp_error( $n ) ? $n : array( 'POST', "/phone/users/{$id}/phone_numbers", array( 'phone_numbers' => array( array( 'id' => $n ) ) ) );
			case 'user:unassign_number':
				$n = $need( 'number_id' );
				return is_wp_error( $n ) ? $n : array( 'DELETE', "/phone/users/{$id}/phone_numbers/" . rawurlencode( $n ), null );
			case 'user:assign_plan':
				$t = $need( 'plan_type' );
				return is_wp_error( $t ) ? $t : array( 'POST', "/phone/users/{$id}/calling_plans", array( 'calling_plans' => array( array( 'type' => (int) $t ) ) ) );
			case 'user:remove_plan':
				$t = $need( 'plan_type' );
				return is_wp_error( $t ) ? $t : array( 'DELETE', "/phone/users/{$id}/calling_plans/" . rawurlencode( $t ), null );
			case 'user:update_settings':
				return $patch ? array( 'PATCH', "/phone/users/{$id}/settings", $patch ) : new WP_Error( 'tel_param', 'Settings JSON is missing or invalid.' );
			case 'user:call_handling':
			case 'common_area:call_handling':
			case 'call_queue:call_handling':
			case 'auto_receptionist:call_handling':
				$type = $need( 'setting_type' );
				if ( is_wp_error( $type ) ) {
					return $type;
				}
				if ( ! in_array( $type, array( 'business_hours', 'closed_hours', 'holiday_hours', 'call_forwarding' ), true ) ) {
					return new WP_Error( 'tel_param', 'setting_type must be business_hours, closed_hours, holiday_hours or call_forwarding.' );
				}
				return $patch ? array( 'PATCH', '/phone/extension/' . rawurlencode( self::extension_id( $resource ) ) . '/call_handling/settings/' . $type, $patch ) : new WP_Error( 'tel_param', 'Call handling JSON is missing or invalid.' );
			case 'number:update_number':
				$b = array_filter( array( 'display_name' => $req( 'display_name' ), 'site_id' => $req( 'site_id' ) ) );
				return $b ? array( 'PATCH', "/phone/numbers/{$id}", $b ) : new WP_Error( 'tel_param', 'Nothing to change.' );
			case 'number:unassign':
				$a = isset( $resource['data']['assignee'] ) ? (array) $resource['data']['assignee'] : array();
				if ( empty( $a['id'] ) ) {
					return new WP_Error( 'tel_state', 'The number is not assigned in Zoom (as of the last sync).' );
				}
				$base = array( 'user' => 'users', 'commonArea' => 'common_areas', 'callQueue' => 'call_queues', 'autoReceptionist' => 'auto_receptionists', 'sharedLineGroup' => 'shared_line_groups' );
				$type = isset( $a['type'] ) && isset( $base[ $a['type'] ] ) ? $base[ $a['type'] ] : 'users';
				return array( 'DELETE', '/phone/' . $type . '/' . rawurlencode( (string) $a['id'] ) . '/phone_numbers/' . $id, null );
			case 'device:update_device':
				$b = array_filter( array( 'display_name' => $req( 'display_name' ), 'provision_template_id' => $req( 'provision_template_id' ) ) );
				return $b ? array( 'PATCH', "/phone/devices/{$id}", $b ) : new WP_Error( 'tel_param', 'Nothing to change.' );
			case 'device:assign_extension':
				$e = $need( 'extension_id' );
				return is_wp_error( $e ) ? $e : array( 'POST', "/phone/devices/{$id}/extensions", array( 'assigned_to' => $e ) );
			case 'device:unassign_extension':
				$e = $need( 'extension_id' );
				return is_wp_error( $e ) ? $e : array( 'DELETE', "/phone/devices/{$id}/extensions/" . rawurlencode( $e ), null );
			case 'device:reboot':
				return array( 'POST', "/phone/devices/{$id}/reboot", null );
			case 'device:delete_device':
				return array( 'DELETE', "/phone/devices/{$id}", null );
			case 'common_area:update_common_area':
				return $patch ? array( 'PATCH', "/phone/common_areas/{$id}", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
			case 'call_queue:update_queue':
				return $patch ? array( 'PATCH', "/phone/call_queues/{$id}", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
			case 'call_queue:add_member':
				$u = $need( 'user_id' );
				return is_wp_error( $u ) ? $u : array( 'POST', "/phone/call_queues/{$id}/members", array( 'members' => array( 'users' => array( array( 'id' => $u ) ) ) ) );
			case 'call_queue:remove_member':
				$m = $need( 'member_id' );
				return is_wp_error( $m ) ? $m : array( 'DELETE', "/phone/call_queues/{$id}/members/" . rawurlencode( $m ), null );
			case 'auto_receptionist:update_ar':
				return $patch ? array( 'PATCH', "/phone/auto_receptionists/{$id}", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
			case 'auto_receptionist:update_ivr':
				return $patch ? array( 'PATCH', "/phone/auto_receptionists/{$id}/ivr", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
			case 'shared_line_group:update_slg':
				return $patch ? array( 'PATCH', "/phone/shared_line_groups/{$id}", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
			case 'shared_line_group:add_member':
				$u = $need( 'user_id' );
				return is_wp_error( $u ) ? $u : array( 'POST', "/phone/shared_line_groups/{$id}/members", array( 'members' => array( 'users' => array( array( 'id' => $u ) ) ) ) );
			case 'shared_line_group:remove_member':
				$m = $need( 'member_id' );
				return is_wp_error( $m ) ? $m : array( 'DELETE', "/phone/shared_line_groups/{$id}/members/" . rawurlencode( $m ), null );
			case 'site:update_site':
				return $patch ? array( 'PATCH', "/phone/sites/{$id}", $patch ) : new WP_Error( 'tel_param', 'JSON is missing or invalid.' );
		}
		return new WP_Error( 'tel_action', 'Unknown action.' );
	}

	/** Live read of one resource (detail view and re-read after a write). */
	public static function fetch_one( $resource ) {
		$id    = rawurlencode( (string) $resource['external_id'] );
		$paths = array(
			'user'              => "/phone/users/{$id}",
			'number'            => "/phone/numbers/{$id}",
			'device'            => "/phone/devices/{$id}",
			'common_area'       => "/phone/common_areas/{$id}",
			'call_queue'        => "/phone/call_queues/{$id}",
			'auto_receptionist' => "/phone/auto_receptionists/{$id}",
			'shared_line_group' => "/phone/shared_line_groups/{$id}",
			'site'              => "/phone/sites/{$id}",
		);
		if ( ! isset( $paths[ $resource['kind'] ] ) ) {
			return null;
		}
		$r = self::call( 'GET', $paths[ $resource['kind'] ] );
		return '' === $r['error'] ? $r['body'] : null;
	}

	/** Extra live detail for the resource drawer: user settings and call handling. Missing pieces are skipped. */
	public static function fetch_extras( $resource ) {
		$out = array();
		$id  = rawurlencode( (string) $resource['external_id'] );
		if ( 'user' === $resource['kind'] ) {
			$r = self::call( 'GET', "/phone/users/{$id}/settings" );
			$out['settings'] = '' === $r['error'] ? $r['body'] : array( '_error' => $r['error'] );
		}
		if ( 'auto_receptionist' === $resource['kind'] ) {
			$r = self::call( 'GET', "/phone/auto_receptionists/{$id}/ivr" );
			$out['ivr'] = '' === $r['error'] ? $r['body'] : array( '_error' => $r['error'] );
		}
		if ( in_array( $resource['kind'], array( 'user', 'common_area', 'call_queue', 'auto_receptionist' ), true ) ) {
			$r = self::call( 'GET', '/phone/extension/' . rawurlencode( self::extension_id( $resource ) ) . '/call_handling/settings' );
			$out['call_handling'] = '' === $r['error'] ? $r['body'] : array( '_error' => $r['error'] );
		}
		return $out;
	}
}
