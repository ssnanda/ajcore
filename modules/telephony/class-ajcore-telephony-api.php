<?php
/**
 * Telephony REST routes (/ops/telephony/*, AJOps section "telephony") and AJOps registration.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_API {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'ajcore_ops_modules', array( __CLASS__, 'ops_modules' ) );
		add_filter( 'ajcore_ops_sections', array( __CLASS__, 'ops_sections' ) );
		add_filter( 'ajcore_ops_route_sections', array( __CLASS__, 'ops_route_sections' ) );
		add_filter( 'ajcore_ops_counts', array( __CLASS__, 'ops_counts' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	public static function ops_modules( $m ) {
		$m = (array) $m;
		if ( AJCore_Telephony_Store::enabled() ) {
			$m[] = 'telephony';
		}
		return $m;
	}

	public static function ops_sections( $s ) {
		$s              = (array) $s;
		$s['telephony'] = 'Telephony';
		return $s;
	}

	public static function ops_route_sections( $m ) {
		$m              = (array) $m;
		$m['telephony'] = 'telephony';
		return $m;
	}

	public static function ops_counts( $counts ) {
		if ( ! AJCore_Telephony_Store::enabled() ) {
			return $counts;
		}
		try {
			AJCore_Telephony_Store::ensure_schema();
			$open = count( AJCore_Telephony_Offboarding::cases( 'open' ) );
			$need = count( array_filter( AJCore_Telephony_Offboarding::candidates( 30 ), static function ( $c ) {
				return ! $c['open_case'];
			} ) );
			$counts['telephony'] = array( 'value' => $open + $need, 'label' => 'Offboarding to handle', 'alert' => ( $open + $need ) > 0 );
		} catch ( \Throwable $e ) {
			// Counts are optional.
		}
		return $counts;
	}

	public static function catalog( $c ) {
		$c   = (array) $c;
		$add = array(
			array( 'GET', '/ops/telephony/status', 'Settings (no secret), Zoom account, capability probe, recent sync runs.' ),
			array( 'POST', '/ops/telephony/(settings|connect|sync)', 'Save settings / credentials; connect and probe; run a sync now (owner site only).' ),
			array( 'GET', '/ops/telephony/resources', 'Inventory: kind, q (tenant, suite, number, extension, user, device), designation, status, site.' ),
			array( 'GET|POST', '/ops/telephony/resources/{id}(/action|/hold)', 'Detail (live=1 reads Zoom), run a supported Zoom action, set a number hold.' ),
			array( 'GET|POST', '/ops/telephony/devices(/refresh)', 'Desk phones / ATAs with online status; add (provision) a device; re-read device status from Zoom.' ),
			array( 'GET|POST', '/ops/telephony/assignments(/{id})', 'Effective-dated tenant / internal / shared designations; end one.' ),
			array( 'GET', '/ops/telephony/scopes', 'Assignment scopes an extension offers for a customer (AJCore-RA: suite leases).' ),
			array( 'GET', '/ops/telephony/customer/{id}', 'Telephone services of a customer with known costs (actual / estimate / unknown).' ),
			array( 'GET|POST', '/ops/telephony/billing(/subscriptions|/import|/invoices(/{id}(/file)))', 'Subscriptions, invoices (API / CSV / PDF / manual), cost summary and savings.' ),
			array( 'GET|POST', '/ops/telephony/offboarding(/{id})', 'Lease candidates and offboarding cases; approve, run, per-step operations.' ),
			array( 'GET', '/ops/telephony/dashboard', 'Operational dashboard (filters: site, customer_id, from, to).' ),
			array( 'GET', '/ops/telephony/changes', 'Audit log of every write.' ),
		);
		foreach ( $add as $a ) {
			$c[] = array( 'surface' => 'OPS', 'method' => $a[0], 'path' => $a[1], 'auth' => 'Admin', 'purpose' => $a[2], 'app' => 'OPS telephony' );
		}
		return $c;
	}

	public static function routes() {
		$ns  = AJCore_Extensions::rest_namespace();
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		$r   = static function ( $path, $method, $cb ) use ( $ns, $ops ) {
			register_rest_route( $ns, '/ops/telephony' . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => $ops ) );
		};
		$r( '/status', 'GET', 'status' );
		$r( '/settings', 'POST', 'save_settings' );
		$r( '/connect', 'POST', 'connect' );
		$r( '/sync', 'POST', 'sync' );
		$r( '/sync-runs', 'GET', 'sync_runs' );
		$r( '/resources', 'GET', 'resources' );
		$r( '/resources/(?P<id>\d+)', 'GET', 'resource' );
		$r( '/resources/(?P<id>\d+)/action', 'POST', 'resource_action' );
		$r( '/resources/(?P<id>\d+)/hold', 'POST', 'resource_hold' );
		$r( '/devices', 'GET', 'devices' );
		$r( '/devices', 'POST', 'device_create' );
		$r( '/devices/refresh', 'POST', 'devices_refresh' );
		$r( '/assignments', 'GET', 'assignments' );
		$r( '/assignments', 'POST', 'assign' );
		$r( '/assignments/(?P<id>\d+)', 'POST', 'assignment_update' );
		$r( '/scopes', 'GET', 'scopes' );
		$r( '/customer/(?P<cid>[A-Za-z0-9_\-\.]+)', 'GET', 'customer' );
		$r( '/billing', 'GET', 'billing' );
		$r( '/billing/subscriptions', 'POST', 'subscription' );
		$r( '/billing/import', 'POST', 'import' );
		$r( '/billing/invoices', 'POST', 'invoice_create' );
		$r( '/billing/invoices/(?P<id>\d+)', 'GET', 'invoice' );
		$r( '/billing/invoices/(?P<id>\d+)', 'POST', 'invoice_update' );
		$r( '/billing/invoices/(?P<id>\d+)/file', 'GET', 'invoice_file' );
		$r( '/offboarding', 'GET', 'offboarding' );
		$r( '/offboarding', 'POST', 'offboarding_create' );
		$r( '/offboarding/(?P<id>\d+)', 'GET', 'offboarding_case' );
		$r( '/offboarding/(?P<id>\d+)', 'POST', 'offboarding_operate' );
		$r( '/dashboard', 'GET', 'dashboard' );
		$r( '/changes', 'GET', 'changes' );
	}

	// ── helpers ─────────────────────────────────────────────────────────────────

	private static function acct_or_error() {
		AJCore_Telephony_Store::ensure_schema();
		$a = AJCore_Telephony_Store::zoom_account();
		return $a ? $a : new WP_Error( 'tel_account', 'Connect a Zoom account first (Settings, Telephony).', array( 'status' => 409 ) );
	}

	private static function owner_or_error( $acct ) {
		return AJCore_Telephony_Store::is_owner( $acct ) ? true : new WP_Error( 'tel_owner', 'Changes to this Zoom account are made on ' . $acct['owner_site'] . '.', array( 'status' => 409 ) );
	}

	private static function account_out( $a ) {
		if ( ! $a ) {
			return null;
		}
		$a['id']           = (int) $a['id'];
		$a['identity']     = AJCore_Telephony_Store::unjson( $a['identity'] );
		$a['capabilities'] = AJCore_Telephony_Store::unjson( $a['capabilities'] );
		$a['is_owner']     = AJCore_Telephony_Store::is_owner( $a );
		$a['missing_scopes'] = AJCore_Telephony_Zoom::missing_scopes( $a['capabilities'] );
		$a['granted_scopes'] = AJCore_Telephony_Zoom::granted_scopes();
		unset( $a['lock_owner'] );
		return $a;
	}

	private static function body( WP_REST_Request $req ) {
		$b = $req->get_json_params();
		return is_array( $b ) ? $b : (array) $req->get_body_params();
	}

	// ── status / settings / sync ────────────────────────────────────────────────

	public static function status() {
		AJCore_Telephony_Store::ensure_schema();
		$acct = AJCore_Telephony_Store::zoom_account();
		$db   = AJCore_Telephony_Store::db();
		$runs = $acct ? (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'sync_runs' ) . '` WHERE account_id = %d ORDER BY id DESC LIMIT 10', (int) $acct['id'] ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $runs as &$run ) {
			$run['counts'] = AJCore_Telephony_Store::unjson( $run['counts'] );
			$run['errors'] = AJCore_Telephony_Store::unjson( $run['errors'] );
		}
		return rest_ensure_response(
			array(
				'site'          => AJCore_Telephony_Store::site(),
				'settings'      => AJCore_Telephony_Store::public_settings(),
				'configured'    => AJCore_Telephony_Zoom::configured(),
				'account'       => self::account_out( $acct ),
				'runs'          => $runs,
				'next_sync'     => wp_next_scheduled( AJCore_Telephony_Sync::CRON ) ? gmdate( 'c', wp_next_scheduled( AJCore_Telephony_Sync::CRON ) ) : null,
				'zoom_app_help' => AJCore_Telephony_Store::zoom_app_steps(),
			)
		);
	}

	public static function save_settings( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$acct = AJCore_Telephony_Store::zoom_account();
		$in   = self::body( $req );
		$cred = array_intersect_key( $in, array_flip( array( 'zoom_account_id', 'zoom_client_id', 'zoom_client_secret' ) ) );
		if ( $acct && ! AJCore_Telephony_Store::is_owner( $acct ) && array_filter( $cred ) ) {
			return new WP_Error( 'tel_owner', 'Zoom credentials are kept on ' . $acct['owner_site'] . '.', array( 'status' => 409 ) );
		}
		$s = AJCore_Telephony_Store::save_settings( $in );
		AJCore_Telephony_Store::log_change( $acct ? (int) $acct['id'] : 0, 0, 'settings', array_diff_key( $in, array( 'zoom_client_secret' => 1 ) ), null, null, 'ok', null );
		return rest_ensure_response( array( 'settings' => $s ) );
	}

	public static function connect() {
		$a = AJCore_Telephony_Sync::connect();
		if ( is_wp_error( $a ) ) {
			$a->add_data( array( 'status' => 400 ) );
			return $a;
		}
		AJCore_Telephony_Store::log_change( (int) $a['id'], 0, 'connect', null, null, null, 'ok', array( 'status' => $a['status'] ) );
		return rest_ensure_response( array( 'account' => self::account_out( $a ) ) );
	}

	public static function sync() {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$run = AJCore_Telephony_Sync::run( (int) $acct['id'], 'manual' );
		if ( is_wp_error( $run ) ) {
			$run->add_data( array( 'status' => 409 ) );
			return $run;
		}
		$run['counts'] = AJCore_Telephony_Store::unjson( $run['counts'] );
		$run['errors'] = AJCore_Telephony_Store::unjson( $run['errors'] );
		return rest_ensure_response( array( 'run' => $run ) );
	}

	public static function sync_runs() {
		return self::status();
	}

	// ── resources ───────────────────────────────────────────────────────────────

	public static function resources( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return rest_ensure_response( array( 'resources' => array(), 'total' => 0, 'counts' => array() ) );
		}
		$db    = AJCore_Telephony_Store::db();
		$rt    = AJCore_Telephony_Store::t( 'resources' );
		$at    = AJCore_Telephony_Store::t( 'assignments' );
		$today = AJCore_Telephony_Store::today();
		$where = array( $db->prepare( 'r.account_id = %d', (int) $acct['id'] ) );
		$kind  = (string) $req->get_param( 'kind' );
		$kinds = array_filter( array_map( 'sanitize_key', explode( ',', $kind ) ) );
		if ( $kinds ) {
			$where[] = "r.kind IN ('" . implode( "','", array_map( 'esc_sql', $kinds ) ) . "')";
		}
		$status = sanitize_key( (string) $req->get_param( 'status' ) );
		$where[] = 'removed' === $status ? 'r.removed_at IS NOT NULL' : 'r.removed_at IS NULL';
		if ( in_array( $status, array( 'assigned', 'unassigned' ), true ) ) {
			$where[] = $db->prepare( 'r.status = %s', $status );
		}
		$site = (string) $req->get_param( 'site' );
		if ( '' !== $site ) {
			$where[] = $db->prepare( 'r.site_name = %s', $site );
		}
		$q = trim( (string) $req->get_param( 'q' ) );
		if ( '' !== $q ) {
			$like   = '%' . $db->esc_like( $q ) . '%';
			$digits = preg_replace( '/\D+/', '', $q );
			$parts  = array( $db->prepare( 'r.name LIKE %s OR r.email LIKE %s OR r.extension = %s OR r.site_name LIKE %s OR a.customer_name LIKE %s OR a.scope_label LIKE %s OR r.number LIKE %s', $like, $like, $q, $like, $like, $like, $like ) );
			if ( strlen( $digits ) >= 3 ) {
				$parts[] = $db->prepare( "REPLACE(REPLACE(REPLACE(REPLACE(r.number,'+',''),'-',''),' ',''),'(','') LIKE %s", '%' . $db->esc_like( $digits ) . '%' );
			}
			$where[] = '(' . implode( ' OR ', $parts ) . ')';
		}
		$des = sanitize_key( (string) $req->get_param( 'designation' ) );
		if ( 'none' === $des ) {
			$where[] = 'a.id IS NULL';
			$where[] = "r.kind IN ('" . implode( "','", AJCore_Telephony_Store::ASSIGNABLE ) . "')";
		} elseif ( in_array( $des, array( 'customer', 'internal', 'shared' ), true ) ) {
			$where[] = $db->prepare( 'a.assignee_type = %s', $des );
		}
		$cid = (string) $req->get_param( 'customer_id' );
		if ( '' !== $cid ) {
			$where[] = $db->prepare( 'a.customer_id = %s', $cid );
		}
		$limit  = max( 1, min( 1000, (int) ( $req->get_param( 'limit' ) ? $req->get_param( 'limit' ) : 500 ) ) );
		$offset = max( 0, (int) $req->get_param( 'offset' ) );
		$join   = $db->prepare( "LEFT JOIN `{$at}` a ON a.resource_id = r.id AND a.start_date <= %s AND ( a.end_date IS NULL OR a.end_date >= %s )", $today, $today );
		$sql    = "SELECT r.*, a.id AS a_id, a.assignee_type, a.customer_id, a.customer_name, a.scope_label, a.start_date FROM `{$rt}` r {$join} WHERE " . implode( ' AND ', $where ) . " ORDER BY r.kind, r.name LIMIT {$limit} OFFSET {$offset}";
		$rows   = (array) $db->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$book   = AJCore_Telephony_Billing::price_book( (int) $acct['id'] );
		$out    = array();
		foreach ( $rows as $row ) {
			if ( isset( $out[ $row['id'] ] ) ) {
				continue;
			}
			$a = $row['a_id'] ? array( 'id' => (int) $row['a_id'], 'assignee_type' => $row['assignee_type'], 'customer_id' => $row['customer_id'], 'customer_name' => $row['customer_name'], 'scope_label' => $row['scope_label'], 'start_date' => $row['start_date'] ) : null;
			unset( $row['a_id'], $row['assignee_type'], $row['customer_id'], $row['customer_name'], $row['scope_label'], $row['start_date'] );
			$r                     = AJCore_Telephony_Store::resource_out( $row );
			$r['assignment']       = $a;
			list( $amt, $state )   = AJCore_Telephony_Billing::resource_cost( $r, $book );
			$r['monthly_cost']     = $amt;
			$r['cost_state']       = $state;
			$r['summary']          = self::summary_fields( $r );
			$r['extension_id']     = isset( $r['data']['extension_id'] ) ? (string) $r['data']['extension_id'] : '';
			unset( $r['data'] );
			$out[ $row['id'] ] = $r;
		}
		$counts = (array) $db->get_results( $db->prepare( "SELECT kind, COUNT(*) AS n FROM `{$rt}` WHERE account_id = %d AND removed_at IS NULL GROUP BY kind", (int) $acct['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$sites  = (array) $db->get_col( $db->prepare( "SELECT DISTINCT site_name FROM `{$rt}` WHERE account_id = %d AND site_name <> '' AND removed_at IS NULL ORDER BY site_name", (int) $acct['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response( array( 'resources' => array_values( $out ), 'counts' => wp_list_pluck( $counts, 'n', 'kind' ), 'sites' => $sites, 'is_owner' => AJCore_Telephony_Store::is_owner( $acct ) ) );
	}

	/** A few kind-specific fields for list views, so the full Zoom JSON does not go over the wire. */
	private static function summary_fields( $r ) {
		$d = $r['data'];
		switch ( $r['kind'] ) {
			case 'user':
				return array(
					'numbers' => implode( ', ', array_filter( array_map( static function ( $n ) {
						return isset( $n['number'] ) ? $n['number'] : '';
					}, (array) ( isset( $d['phone_numbers'] ) ? $d['phone_numbers'] : array() ) ) ) ),
					'plans'   => implode( ', ', array_filter( array_map( static function ( $p ) {
						return isset( $p['name'] ) ? $p['name'] : '';
					}, (array) ( isset( $d['calling_plans'] ) ? $d['calling_plans'] : array() ) ) ) ),
				);
			case 'number':
				return array( 'assignee' => isset( $d['assignee']['name'] ) ? $d['assignee']['name'] : '', 'assignee_type' => isset( $d['assignee']['type'] ) ? $d['assignee']['type'] : '', 'number_type' => isset( $d['number_type'] ) ? $d['number_type'] : '', 'source' => isset( $d['source'] ) ? $d['source'] : '' );
			case 'device':
				return array( 'type' => isset( $d['device_type'] ) ? $d['device_type'] : '', 'mac' => isset( $d['mac_address'] ) ? $d['mac_address'] : '', 'assignee' => isset( $d['assignee']['name'] ) ? $d['assignee']['name'] : ( isset( $d['assignees'][0]['name'] ) ? $d['assignees'][0]['name'] : '' ) );
			case 'calling_plan':
				return array( 'subscribed' => isset( $d['subscribed'] ) ? $d['subscribed'] : null, 'assigned' => isset( $d['assigned'] ) ? $d['assigned'] : null, 'available' => isset( $d['available'] ) ? $d['available'] : null );
			case 'call_queue':
			case 'shared_line_group':
				return array( 'members' => count( (array) ( isset( $d['members'] ) ? $d['members'] : array() ) ) );
		}
		return array();
	}

	public static function resource( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$r = AJCore_Telephony_Store::resource( (int) $req['id'] );
		if ( ! $r ) {
			return new WP_Error( 'tel_resource', 'Not found.', array( 'status' => 404 ) );
		}
		$db     = AJCore_Telephony_Store::db();
		$extras = array();
		if ( $req->get_param( 'live' ) && AJCore_Telephony_Store::is_owner( $acct ) ) {
			$r      = AJCore_Telephony_Offboarding::refresh_resource( $r['id'] );
			$extras = AJCore_Telephony_Zoom::fetch_extras( $r );
		}
		$history = array_map( array( 'AJCore_Telephony_Store', 'assignment_out' ), (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'assignments' ) . '` WHERE resource_id = %d ORDER BY start_date DESC, id DESC', $r['id'] ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$changes = self::change_rows( $r['id'], 50 );
		list( $amt, $state, $basis ) = AJCore_Telephony_Billing::resource_cost( $r, AJCore_Telephony_Billing::price_book( (int) $acct['id'] ) );
		$related = array();
		if ( 'user' === $r['kind'] ) {
			foreach ( (array) ( isset( $r['data']['phone_numbers'] ) ? $r['data']['phone_numbers'] : array() ) as $n ) {
				if ( ! empty( $n['id'] ) ) {
					$nr = AJCore_Telephony_Store::resource_by_ext( $r['account_id'], 'number', (string) $n['id'] );
					if ( $nr ) {
						$related[] = array( 'id' => $nr['id'], 'kind' => 'number', 'name' => $nr['number'] );
					}
				}
			}
		}
		if ( in_array( $r['kind'], array( 'number', 'device' ), true ) && '' !== $r['parent_ref'] ) {
			foreach ( array( 'user', 'common_area', 'call_queue', 'auto_receptionist', 'shared_line_group' ) as $k ) {
				$pr = AJCore_Telephony_Store::resource_by_ext( $r['account_id'], $k, $r['parent_ref'] );
				if ( $pr ) {
					$related[] = array( 'id' => $pr['id'], 'kind' => $k, 'name' => $pr['name'] );
					break;
				}
			}
		}
		return rest_ensure_response(
			array(
				'resource'    => $r,
				'assignment'  => AJCore_Telephony_Store::current_assignment( $r['id'] ),
				'history'     => $history,
				'changes'     => $changes,
				'actions'     => AJCore_Telephony_Zoom::actions_for( $acct, $r ),
				'extras'      => $extras,
				'cost'        => array( 'monthly' => $amt, 'state' => $state, 'basis' => $basis ),
				'related'     => $related,
				'is_owner'    => AJCore_Telephony_Store::is_owner( $acct ),
				'portal_url'  => AJCore_Telephony_Store::settings()['portal_url'],
			)
		);
	}

	public static function resource_action( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$own = self::owner_or_error( $acct );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$r = AJCore_Telephony_Store::resource( (int) $req['id'] );
		if ( ! $r ) {
			return new WP_Error( 'tel_resource', 'Not found.', array( 'status' => 404 ) );
		}
		$in     = self::body( $req );
		$action = sanitize_key( isset( $in['action'] ) ? $in['action'] : '' );
		$params = isset( $in['params'] ) && is_array( $in['params'] ) ? $in['params'] : array();
		$def    = AJCore_Telephony_Zoom::action_def( $r['kind'], $action );
		if ( $def && 'manual' === $def['mode'] ) {
			// Portal-only: record that someone did it there; nothing is sent to Zoom.
			AJCore_Telephony_Store::log_change( $r['account_id'], $r['id'], 'manual:' . $action, $params, null, null, 'manual', array( 'note' => isset( $in['note'] ) ? sanitize_text_field( (string) $in['note'] ) : '' ) );
			return rest_ensure_response( array( 'result' => 'manual', 'message' => 'Recorded as done in the Zoom portal. Nothing was sent to Zoom.', 'resource' => $r ) );
		}
		$res = AJCore_Telephony_Offboarding::zoom_action( $acct, $r, $action, $params, 'ops' );
		if ( 'done' === $res[0] && 'delete_device' === $action ) {
			// Gone from Zoom: keep the row (history, designations) but mark it removed now rather than at the next sync.
			$now = AJCore_Telephony_Store::now();
			AJCore_Telephony_Store::db()->update( AJCore_Telephony_Store::t( 'resources' ), array( 'removed_at' => $now, 'changed_at' => $now ), array( 'id' => $r['id'] ) );
			return rest_ensure_response( array( 'result' => 'done', 'message' => $res[1], 'resource' => AJCore_Telephony_Store::resource( $r['id'] ) ) );
		}
		if ( 'done' === $res[0] ) {
			$r = AJCore_Telephony_Offboarding::refresh_resource( $r['id'] );
			if ( ! empty( $params['number_id'] ) ) {
				$n = AJCore_Telephony_Store::resource_by_ext( $r['account_id'], 'number', (string) $params['number_id'] );
				if ( $n ) {
					AJCore_Telephony_Offboarding::refresh_resource( $n['id'] );
				}
			}
		}
		return rest_ensure_response( array( 'result' => $res[0], 'message' => $res[1], 'resource' => $r ) );
	}

	// ── devices ─────────────────────────────────────────────────────────────────

	/** What the Devices screen needs besides the rows: brands, provision templates, extensions to assign, capability. */
	public static function devices() {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$db  = AJCore_Telephony_Store::db();
		$rt  = AJCore_Telephony_Store::t( 'resources' );
		$id  = (int) $acct['id'];
		$tpl = $db->get_results( $db->prepare( "SELECT external_id, name FROM `{$rt}` WHERE account_id = %d AND kind = 'provision_template' AND removed_at IS NULL ORDER BY name", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ext = array();
		foreach ( (array) $db->get_results( $db->prepare( "SELECT kind, external_id, name, extension, data FROM `{$rt}` WHERE account_id = %d AND kind IN ('user','common_area') AND removed_at IS NULL ORDER BY name", $id ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$d     = AJCore_Telephony_Store::unjson( $row['data'] );
			$ext[] = array( 'id' => ! empty( $d['extension_id'] ) ? (string) $d['extension_id'] : $row['external_id'], 'name' => $row['name'], 'extension' => $row['extension'], 'kind' => $row['kind'] );
		}
		return rest_ensure_response(
			array(
				'types'      => AJCore_Telephony_Zoom::DEVICE_TYPES,
				'templates'  => $tpl,
				'extensions' => $ext,
				'can_write'  => AJCore_Telephony_Zoom::can( $acct, 'devices' ) && AJCore_Telephony_Store::is_owner( $acct ),
				'probed_at'  => $acct['probed_at'],
			)
		);
	}

	public static function device_create( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$own = self::owner_or_error( $acct );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$res = AJCore_Telephony_Zoom::add_device( self::body( $req ) );
		AJCore_Telephony_Store::log_change( (int) $acct['id'], 0, 'ops:add_device', isset( $res[3] ) ? $res[3] : self::body( $req ), null, null, $res[0] ? 'ok' : 'failed', isset( $res[4] ) ? array( 'status' => $res[4]['status'], 'body' => $res[4]['body'], 'error' => $res[4]['error'] ) : array( 'error' => $res[1] ) );
		if ( ! $res[0] ) {
			return new WP_Error( 'tel_zoom', $res[1], array( 'status' => 400 ) );
		}
		$sync = AJCore_Telephony_Sync::refresh_devices();
		return rest_ensure_response( array( 'result' => 'done', 'message' => $res[1] . ( is_wp_error( $sync ) ? ' Refresh failed: ' . $sync->get_error_message() : '' ), 'device_id' => $res[2] ) );
	}

	public static function devices_refresh() {
		$r = AJCore_Telephony_Sync::refresh_devices();
		return is_wp_error( $r ) ? new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 409 ) ) : rest_ensure_response( array( 'counts' => $r ) );
	}

	/** Local hold on a number: '' (none), retain, quarantine, released (manual release done; needs confirm). */
	public static function resource_hold( WP_REST_Request $req ) {
		$r = AJCore_Telephony_Store::resource( (int) $req['id'] );
		if ( ! $r || 'number' !== $r['kind'] ) {
			return new WP_Error( 'tel_resource', 'Only numbers can be held.', array( 'status' => 400 ) );
		}
		$in   = self::body( $req );
		$hold = sanitize_key( isset( $in['hold'] ) ? $in['hold'] : '' );
		if ( ! in_array( $hold, array( '', 'retain', 'quarantine', 'released', 'transferred' ), true ) ) {
			return new WP_Error( 'tel_hold', 'Unknown hold.', array( 'status' => 400 ) );
		}
		if ( in_array( $hold, array( 'released', 'transferred' ), true ) && ( empty( $in['confirm'] ) || (string) $in['confirm'] !== (string) $r['number'] ) ) {
			return new WP_Error( 'tel_confirm', 'Type the number to confirm. Releasing or transferring a number is permanent; do it in the Zoom portal first.', array( 'status' => 400 ) );
		}
		$note = sanitize_text_field( (string) ( isset( $in['note'] ) ? $in['note'] : '' ) );
		AJCore_Telephony_Store::db()->update( AJCore_Telephony_Store::t( 'resources' ), array( 'hold' => $hold, 'hold_note' => substr( $note, 0, 255 ) ), array( 'id' => $r['id'] ) );
		AJCore_Telephony_Store::log_change( $r['account_id'], $r['id'], 'number_hold', $in, array( 'hold' => $r['hold'] ), array( 'hold' => $hold ), 'ok', null );
		return rest_ensure_response( array( 'resource' => AJCore_Telephony_Store::resource( $r['id'] ) ) );
	}

	// ── assignments ─────────────────────────────────────────────────────────────

	public static function assignments( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$db  = AJCore_Telephony_Store::db();
		$at  = AJCore_Telephony_Store::t( 'assignments' );
		$cid = (string) $req->get_param( 'customer_id' );
		$rid = (int) $req->get_param( 'resource_id' );
		if ( '' !== $cid ) {
			$rows = $db->get_results( $db->prepare( "SELECT * FROM `{$at}` WHERE customer_id = %s ORDER BY start_date DESC", $cid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		} elseif ( $rid ) {
			$rows = $db->get_results( $db->prepare( "SELECT * FROM `{$at}` WHERE resource_id = %d ORDER BY start_date DESC", $rid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		} else {
			$rows = $db->get_results( "SELECT * FROM `{$at}` ORDER BY id DESC LIMIT 200", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return rest_ensure_response( array( 'assignments' => array_map( array( 'AJCore_Telephony_Store', 'assignment_out' ), (array) $rows ) ) );
	}

	/**
	 * Designate one or more resources: resource_ids[], assignee_type customer|internal|shared, customer_id, customer_name,
	 * scope (from /scopes), start_date (default today), note. An open designation on the same resource ends the day before.
	 */
	public static function assign( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$in   = self::body( $req );
		$ids  = array_filter( array_map( 'intval', (array) ( isset( $in['resource_ids'] ) ? $in['resource_ids'] : ( isset( $in['resource_id'] ) ? array( $in['resource_id'] ) : array() ) ) ) );
		$type = sanitize_key( isset( $in['assignee_type'] ) ? $in['assignee_type'] : 'customer' );
		if ( ! $ids || ! in_array( $type, array( 'customer', 'internal', 'shared' ), true ) ) {
			return new WP_Error( 'tel_assign', 'resource_ids and assignee_type (customer, internal, shared) are required.', array( 'status' => 400 ) );
		}
		$cid = sanitize_text_field( (string) ( isset( $in['customer_id'] ) ? $in['customer_id'] : '' ) );
		if ( 'customer' === $type && '' === $cid ) {
			return new WP_Error( 'tel_assign', 'Pick a customer.', array( 'status' => 400 ) );
		}
		$start = isset( $in['start_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['start_date'] ) ? $in['start_date'] : AJCore_Telephony_Store::today();
		$scope = isset( $in['scope'] ) && is_array( $in['scope'] ) ? $in['scope'] : array();
		$db    = AJCore_Telephony_Store::db();
		$at    = AJCore_Telephony_Store::t( 'assignments' );
		$prev  = gmdate( 'Y-m-d', strtotime( $start . ' -1 day' ) );
		$made  = array();
		foreach ( $ids as $rid ) {
			$r = AJCore_Telephony_Store::resource( $rid );
			if ( ! $r ) {
				continue;
			}
			$open = (array) $db->get_results( $db->prepare( "SELECT * FROM `{$at}` WHERE resource_id = %d AND ( end_date IS NULL OR end_date >= %s )", $rid, $start ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $open as $o ) {
				// A designation starting on or after the new start is replaced from its own start (ends the same day it began).
				$end = $o['start_date'] >= $start ? $o['start_date'] : $prev;
				$db->update( $at, array( 'end_date' => $end ), array( 'id' => (int) $o['id'] ) );
			}
			$db->insert(
				$at,
				array(
					'resource_id'   => $rid,
					'assignee_type' => $type,
					'customer_id'   => 'customer' === $type ? $cid : '',
					'customer_name' => 'customer' === $type ? sanitize_text_field( (string) ( isset( $in['customer_name'] ) ? $in['customer_name'] : '' ) ) : '',
					'scope'         => $scope ? AJCore_Telephony_Store::json( $scope ) : null,
					'scope_label'   => sanitize_text_field( (string) ( isset( $scope['label'] ) ? $scope['label'] : ( isset( $in['scope_label'] ) ? $in['scope_label'] : '' ) ) ),
					'start_date'    => $start,
					'note'          => sanitize_text_field( (string) ( isset( $in['note'] ) ? $in['note'] : '' ) ),
					'created_by'    => AJCore_Telephony_Store::user_login(),
					'created_at'    => AJCore_Telephony_Store::now(),
				)
			);
			$made[] = (int) $db->insert_id;
			AJCore_Telephony_Store::log_change( $r['account_id'], $rid, 'assign', $in, $open ? $open : null, array( 'assignee_type' => $type, 'customer_id' => $cid ), 'ok', null );
		}
		return rest_ensure_response( array( 'created' => $made ) );
	}

	/** End a designation (end_date, default today) or edit its note / scope. History rows are never deleted. */
	public static function assignment_update( WP_REST_Request $req ) {
		$db  = AJCore_Telephony_Store::db();
		$at  = AJCore_Telephony_Store::t( 'assignments' );
		$id  = (int) $req['id'];
		$cur = $db->get_row( $db->prepare( "SELECT * FROM `{$at}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $cur ) {
			return new WP_Error( 'tel_assign', 'Not found.', array( 'status' => 404 ) );
		}
		$in  = self::body( $req );
		$row = array();
		if ( ! empty( $in['end'] ) ) {
			$end             = isset( $in['end_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['end_date'] ) ? $in['end_date'] : AJCore_Telephony_Store::today();
			$row['end_date'] = max( $end, $cur['start_date'] );
		}
		if ( isset( $in['note'] ) ) {
			$row['note'] = sanitize_text_field( (string) $in['note'] );
		}
		if ( isset( $in['scope'] ) && is_array( $in['scope'] ) ) {
			$row['scope']       = AJCore_Telephony_Store::json( $in['scope'] );
			$row['scope_label'] = sanitize_text_field( (string) ( isset( $in['scope']['label'] ) ? $in['scope']['label'] : '' ) );
		}
		if ( $row ) {
			$db->update( $at, $row, array( 'id' => $id ) );
			AJCore_Telephony_Store::log_change( 0, (int) $cur['resource_id'], 'assignment_update', $in, $cur, $row, 'ok', null );
		}
		return rest_ensure_response( array( 'assignment' => AJCore_Telephony_Store::assignment_out( $db->get_row( $db->prepare( "SELECT * FROM `{$at}` WHERE id = %d", $id ), ARRAY_A ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** customer_id → that customer's scopes (suite leases from RA); customer_ids=a,b,c → by_customer map (Users tab lease check). */
	public static function scopes( WP_REST_Request $req ) {
		$ids = array_filter( array_map( 'sanitize_text_field', explode( ',', (string) $req->get_param( 'customer_ids' ) ) ) );
		if ( $ids ) {
			$out = array();
			foreach ( array_slice( array_unique( $ids ), 0, 500 ) as $cid ) {
				$out[ $cid ] = array_values( (array) apply_filters( 'ajcore_telephony_assignment_scopes', array(), $cid ) );
			}
			return rest_ensure_response( array( 'by_customer' => (object) $out ) );
		}
		$cid = sanitize_text_field( (string) $req->get_param( 'customer_id' ) );
		return rest_ensure_response( array( 'scopes' => array_values( (array) apply_filters( 'ajcore_telephony_assignment_scopes', array(), $cid ) ) ) );
	}

	// ── customer card ───────────────────────────────────────────────────────────

	public static function customer( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$cid  = (string) $req['cid'];
		$acct = AJCore_Telephony_Store::zoom_account();
		$book = $acct ? AJCore_Telephony_Billing::price_book( (int) $acct['id'] ) : array();
		$db   = AJCore_Telephony_Store::db();
		$rows = (array) $db->get_results( $db->prepare( 'SELECT a.*, r.kind, r.name, r.number, r.extension, r.status AS resource_status, r.removed_at, r.data FROM `' . AJCore_Telephony_Store::t( 'assignments' ) . '` a JOIN `' . AJCore_Telephony_Store::t( 'resources' ) . '` r ON r.id = a.resource_id WHERE a.customer_id = %s ORDER BY a.start_date DESC', $cid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$services = array();
		$total    = 0.0;
		$unknown  = 0;
		foreach ( $rows as $row ) {
			$a       = AJCore_Telephony_Store::assignment_out( $row );
			$res     = array( 'kind' => $row['kind'], 'data' => AJCore_Telephony_Store::unjson( $row['data'] ) );
			list( $amt, $state, $basis ) = AJCore_Telephony_Billing::resource_cost( $res, $book );
			if ( $a['active'] ) {
				if ( null === $amt ) {
					$unknown++;
				} else {
					$total += $amt;
				}
			}
			$services[] = array(
				'assignment_id' => $a['id'],
				'resource_id'   => $a['resource_id'],
				'kind'          => $row['kind'],
				'name'          => $row['name'],
				'number'        => $row['number'],
				'extension'     => $row['extension'],
				'status'        => $row['removed_at'] ? 'removed in Zoom' : $row['resource_status'],
				'provider'      => 'Zoom',
				'scope_label'   => $a['scope_label'],
				'start_date'    => $a['start_date'],
				'end_date'      => $a['end_date'],
				'active'        => $a['active'],
				'monthly_cost'  => $amt,
				'cost_state'    => $state,
				'cost_basis'    => $basis,
			);
		}
		$cases = array_values( array_filter( AJCore_Telephony_Offboarding::cases(), static function ( $c ) use ( $cid ) {
			return $c['customer_id'] === $cid;
		} ) );
		return rest_ensure_response( array( 'enabled' => AJCore_Telephony_Store::enabled(), 'services' => $services, 'monthly_estimate' => round( $total, 2 ), 'unknown_cost_count' => $unknown, 'cases' => $cases ) );
	}

	// ── billing ─────────────────────────────────────────────────────────────────

	public static function billing( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$id = (int) $acct['id'];
		return rest_ensure_response(
			array(
				'subscriptions' => AJCore_Telephony_Billing::subscriptions( $id ),
				'invoices'      => AJCore_Telephony_Billing::invoices( $id ),
				'summary'       => AJCore_Telephony_Billing::summary( $id, array( 'from' => sanitize_text_field( (string) $req->get_param( 'from' ) ), 'to' => sanitize_text_field( (string) $req->get_param( 'to' ) ) ) ),
				'categories'    => AJCore_Telephony_Billing::CATEGORIES,
				'line_types'    => AJCore_Telephony_Billing::LINE_TYPES,
				'billing_api'   => AJCore_Telephony_Zoom::cap_state( $acct, 'billing_invoices' ),
				'plans_doc'     => isset( AJCore_Telephony_Store::unjson( $acct['identity'] )['billing_plans'] ) ? AJCore_Telephony_Store::unjson( $acct['identity'] )['billing_plans'] : null,
			)
		);
	}

	public static function subscription( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$r = AJCore_Telephony_Billing::save_subscription( self::body( $req ), (int) $acct['id'] );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'subscription' => $r ) );
	}

	/** Multipart: file (PDF or CSV) plus invoice_no, invoice_date, period_start, period_end, total, tax, paid_status, note, lines (JSON). */
	public static function import( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$files = $req->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'tel_file', 'Attach a PDF or CSV invoice.', array( 'status' => 400 ) );
		}
		$hash = ! empty( $files['file']['tmp_name'] ) && is_readable( $files['file']['tmp_name'] ) ? hash_file( 'sha256', $files['file']['tmp_name'] ) : '';
		$dup  = AJCore_Telephony_Billing::find_duplicate( (int) $acct['id'], '', $hash );
		if ( $dup ) {
			return new WP_Error( 'tel_duplicate', 'This file is already imported (#' . $dup . ').', array( 'status' => 409, 'existing_id' => $dup ) );
		}
		$stored = AJCore_Telephony_Billing::store_file( $files['file'] );
		if ( is_wp_error( $stored ) ) {
			$stored->add_data( array( 'status' => 400 ) );
			return $stored;
		}
		$fields = array();
		foreach ( array( 'invoice_no', 'invoice_date', 'period_start', 'period_end', 'total', 'tax', 'paid_status', 'note', 'currency' ) as $k ) {
			if ( null !== $req->get_param( $k ) ) {
				$fields[ $k ] = (string) $req->get_param( $k );
			}
		}
		$lines = json_decode( (string) $req->get_param( 'lines' ), true );
		$ext   = strtolower( pathinfo( $stored['name'], PATHINFO_EXTENSION ) );
		$made  = array();
		$skip  = array();
		if ( 'csv' === $ext ) {
			$groups = AJCore_Telephony_Billing::parse_csv( $stored['abs'], array_merge( $fields, array( 'source' => 'csv' ) ) );
			if ( is_wp_error( $groups ) ) {
				$groups->add_data( array( 'status' => 400 ) );
				return $groups;
			}
			foreach ( $groups as $i => $g ) {
				$g['source'] = 'csv';
				// The stored file is attached to the first invoice in it (one file can carry several invoices).
				if ( 0 === $i ) {
					$g['file'] = $stored;
				} else {
					$g['content_hash'] = '';
				}
				$r = AJCore_Telephony_Billing::create_invoice( (int) $acct['id'], $g );
				if ( is_wp_error( $r ) ) {
					$skip[] = $g['invoice_no'] . ': ' . $r->get_error_message();
				} else {
					$made[] = $r;
				}
			}
		} else {
			$fields['source'] = 'pdf';
			$fields['file']   = $stored;
			$fields['lines']  = is_array( $lines ) ? $lines : array();
			$r                = AJCore_Telephony_Billing::create_invoice( (int) $acct['id'], $fields );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$made[] = $r;
		}
		return rest_ensure_response( array( 'invoices' => $made, 'skipped' => $skip ) );
	}

	public static function invoice_create( WP_REST_Request $req ) {
		$acct = self::acct_or_error();
		if ( is_wp_error( $acct ) ) {
			return $acct;
		}
		$in           = self::body( $req );
		$in['source'] = 'manual';
		unset( $in['file'] );
		$r = AJCore_Telephony_Billing::create_invoice( (int) $acct['id'], $in );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'invoice' => $r ) );
	}

	public static function invoice( WP_REST_Request $req ) {
		$i = AJCore_Telephony_Billing::invoice( (int) $req['id'] );
		return $i ? rest_ensure_response( array( 'invoice' => $i ) ) : new WP_Error( 'tel_invoice', 'Not found.', array( 'status' => 404 ) );
	}

	public static function invoice_update( WP_REST_Request $req ) {
		$r = AJCore_Telephony_Billing::update_invoice( (int) $req['id'], self::body( $req ) );
		return is_wp_error( $r ) ? $r : rest_ensure_response( isset( $r['deleted'] ) ? $r : array( 'invoice' => $r ) );
	}

	public static function invoice_file( WP_REST_Request $req ) {
		$r = AJCore_Telephony_Billing::file_payload( (int) $req['id'] );
		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}

	// ── offboarding ─────────────────────────────────────────────────────────────

	public static function offboarding( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$days = (int) ( $req->get_param( 'days' ) ? $req->get_param( 'days' ) : 90 );
		return rest_ensure_response(
			array(
				'cases'      => AJCore_Telephony_Offboarding::cases( sanitize_key( (string) $req->get_param( 'status' ) ) ),
				'candidates' => AJCore_Telephony_Offboarding::candidates( max( 1, min( 365, $days ) ) ),
				'settings'   => array_intersect_key( AJCore_Telephony_Store::public_settings(), array_flip( array( 'lease_trigger', 'lease_trigger_days', 'reminder_days', 'reminder_email' ) ) ),
			)
		);
	}

	public static function offboarding_create( WP_REST_Request $req ) {
		$r = AJCore_Telephony_Offboarding::create_case( self::body( $req ) );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'case' => $r ) );
	}

	public static function offboarding_case( WP_REST_Request $req ) {
		$c = AJCore_Telephony_Offboarding::get_case( (int) $req['id'] );
		return $c ? rest_ensure_response( array( 'case' => $c ) ) : new WP_Error( 'tel_case', 'Not found.', array( 'status' => 404 ) );
	}

	public static function offboarding_operate( WP_REST_Request $req ) {
		$r = AJCore_Telephony_Offboarding::operate( (int) $req['id'], self::body( $req ) );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'case' => $r ) );
	}

	// ── dashboard / changes ─────────────────────────────────────────────────────

	public static function dashboard( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( ! $acct ) {
			return rest_ensure_response( array( 'account' => null ) );
		}
		$id    = (int) $acct['id'];
		$db    = AJCore_Telephony_Store::db();
		$rt    = AJCore_Telephony_Store::t( 'resources' );
		$at    = AJCore_Telephony_Store::t( 'assignments' );
		$today = AJCore_Telephony_Store::today();
		$site  = (string) $req->get_param( 'site' );
		$cid   = (string) $req->get_param( 'customer_id' );
		$kinds = "'" . implode( "','", AJCore_Telephony_Store::ASSIGNABLE ) . "'";
		$w     = $db->prepare( 'r.account_id = %d AND r.removed_at IS NULL', $id ) . ( '' !== $site ? $db->prepare( ' AND r.site_name = %s', $site ) : '' );
		$join  = $db->prepare( "LEFT JOIN `{$at}` a ON a.resource_id = r.id AND a.start_date <= %s AND ( a.end_date IS NULL OR a.end_date >= %s )", $today, $today );
		$cw    = '' !== $cid ? $db->prepare( ' AND a.customer_id = %s', $cid ) : '';
		$des   = (array) $db->get_results( "SELECT r.kind, COALESCE(a.assignee_type, 'none') AS designation, COUNT(DISTINCT r.id) AS n FROM `{$rt}` r {$join} WHERE {$w} AND r.kind IN ({$kinds}){$cw} GROUP BY r.kind, designation", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$summary = AJCore_Telephony_Billing::summary( $id, array( 'from' => sanitize_text_field( (string) $req->get_param( 'from' ) ), 'to' => sanitize_text_field( (string) $req->get_param( 'to' ) ) ) );
		$cands   = AJCore_Telephony_Offboarding::candidates( 90 );
		if ( '' !== $cid ) {
			$cands = array_values( array_filter( $cands, static function ( $c ) use ( $cid ) {
				return $c['customer_id'] === $cid;
			} ) );
		}
		$sites = (array) $db->get_col( $db->prepare( "SELECT DISTINCT site_name FROM `{$rt}` WHERE account_id = %d AND site_name <> '' AND removed_at IS NULL ORDER BY site_name", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response(
			array(
				'account'      => self::account_out( $acct ),
				'designations' => $des,
				'billing'      => $summary,
				'candidates'   => $cands,
				'open_cases'   => AJCore_Telephony_Offboarding::cases( 'open' ),
				'sites'        => $sites,
			)
		);
	}

	private static function change_rows( $resource_id, $limit ) {
		$db  = AJCore_Telephony_Store::db();
		$ct  = AJCore_Telephony_Store::t( 'changes' );
		$sql = $resource_id ? $db->prepare( "SELECT * FROM `{$ct}` WHERE resource_id = %d ORDER BY id DESC LIMIT %d", $resource_id, $limit ) : $db->prepare( "SELECT * FROM `{$ct}` ORDER BY id DESC LIMIT %d", $limit ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( static function ( $c ) {
			$c['id']       = (int) $c['id'];
			$c['request']  = json_decode( (string) $c['request'], true );
			$c['response'] = json_decode( (string) $c['response'], true );
			unset( $c['before_data'], $c['after_data'] );
			return $c;
		}, (array) $db->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function changes( WP_REST_Request $req ) {
		AJCore_Telephony_Store::ensure_schema();
		return rest_ensure_response( array( 'changes' => self::change_rows( (int) $req->get_param( 'resource_id' ), max( 1, min( 500, (int) ( $req->get_param( 'limit' ) ? $req->get_param( 'limit' ) : 100 ) ) ) ) ) );
	}
}
