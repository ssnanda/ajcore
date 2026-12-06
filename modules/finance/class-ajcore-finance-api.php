<?php
/**
 * Finance REST API under /ops/finance (AJOps calls it through its /api/finance proxy). No wp-admin screens: the UI is AJOps.
 * Public: POST /finance/plaid-webhook?k=<key> (nudge only; see AJCore_Finance_Sync::webhook).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Finance_API {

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
		if ( AJCore_Finance_Store::enabled() ) {
			$m[] = 'finance';
		}
		return $m;
	}

	public static function ops_sections( $s ) {
		$s            = (array) $s;
		$s['finance'] = 'Finance';
		return $s;
	}

	public static function ops_route_sections( $m ) {
		$m            = (array) $m;
		$m['finance'] = 'finance';
		return $m;
	}

	/** Badge: institutions that need attention (login required, error, disconnected). */
	public static function ops_counts( $counts ) {
		if ( ! AJCore_Finance_Store::enabled() ) {
			return $counts;
		}
		try {
			AJCore_Finance_Store::ensure_schema();
			$db = AJCore_Finance_Store::db();
			$n  = (int) $db->get_var( 'SELECT COUNT(*) FROM `' . AJCore_Finance_Store::t( 'items' ) . "` WHERE removed_at IS NULL AND status <> 'ok'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$counts['finance'] = array( 'value' => $n, 'label' => 'Bank connections needing attention', 'alert' => $n > 0 );
		} catch ( \Throwable $e ) {
			// Counts are optional.
		}
		return $counts;
	}

	public static function catalog( $c ) {
		$add = array(
			array( 'GET', '/ops/finance/status', 'Settings (no secret), institutions with accounts and balances, recent sync runs, webhook URL.' ),
			array( 'POST', '/ops/finance/settings', 'Save Plaid credentials and options (owner site).' ),
			array( 'POST', '/ops/finance/test', 'Check the saved Plaid keys for the selected environment.' ),
			array( 'POST', '/ops/finance/link-token', 'Plaid Link token: new link, or update mode with item_id (reconnect).' ),
			array( 'POST', '/ops/finance/link-exchange', 'Exchange the Plaid Link public token; stores the institution and starts the first sync.' ),
			array( 'POST', '/ops/finance/simplefin-claim', 'Add a SimpleFIN Bridge connection from a Setup Token (paid at SimpleFIN: $1.50/month or $15/year).' ),
			array( 'POST', '/ops/finance/sync', 'Sync one institution (item_id) or all of this site.' ),
			array( 'POST', '/ops/finance/items/{id}/remove', 'Disconnect an institution at Plaid; its accounts and transactions stay.' ),
			array( 'POST', '/ops/finance/accounts/{id}', 'Nickname / hide an account.' ),
			array( 'GET', '/ops/finance/transactions', 'Posted transactions (pending=1 adds pending): account_id, from, to, q, removed=1, limit, offset.' ),
		);
		foreach ( $add as $a ) {
			$c[] = array( 'surface' => 'OPS', 'method' => $a[0], 'path' => $a[1], 'auth' => 'Admin', 'purpose' => $a[2], 'app' => 'OPS finance' );
		}
		return $c;
	}

	public static function routes() {
		$ns  = AJCore_Extensions::rest_namespace();
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		$r   = static function ( $path, $method, $cb ) use ( $ns, $ops ) {
			register_rest_route( $ns, '/ops/finance' . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => $ops ) );
		};
		$r( '/status', 'GET', 'status' );
		$r( '/settings', 'POST', 'save_settings' );
		$r( '/test', 'POST', 'test_keys' );
		$r( '/link-token', 'POST', 'link_token' );
		$r( '/link-exchange', 'POST', 'link_exchange' );
		$r( '/simplefin-claim', 'POST', 'simplefin_claim' );
		$r( '/sync', 'POST', 'sync' );
		$r( '/items/(?P<id>\d+)/remove', 'POST', 'item_remove' );
		$r( '/accounts/(?P<id>\d+)', 'POST', 'account_update' );
		$r( '/transactions', 'GET', 'transactions' );
		register_rest_route( $ns, '/finance/plaid-webhook', array( 'methods' => 'POST', 'callback' => array( 'AJCore_Finance_Sync', 'webhook' ), 'permission_callback' => '__return_true' ) );
	}

	private static function body( WP_REST_Request $req ) {
		$b = $req->get_json_params();
		return is_array( $b ) ? $b : (array) $req->get_body_params();
	}

	private static function err( WP_Error $e, $status = 400 ) {
		$e->add_data( array( 'status' => $status ) );
		return $e;
	}

	// ── status / settings ───────────────────────────────────────────────────────

	public static function status() {
		AJCore_Finance_Store::ensure_schema();
		$db    = AJCore_Finance_Store::db();
		$items = (array) $db->get_results( 'SELECT * FROM `' . AJCore_Finance_Store::t( 'items' ) . '` ORDER BY removed_at IS NOT NULL, institution_name, id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$accts = (array) $db->get_results( 'SELECT * FROM `' . AJCore_Finance_Store::t( 'accounts' ) . '` ORDER BY type, name', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$stats = array();
		foreach ( (array) $db->get_results( 'SELECT account_id, COUNT(*) AS n, MIN(posted_date) AS first_date, MAX(posted_date) AS last_date FROM `' . AJCore_Finance_Store::t( 'transactions' ) . '` WHERE removed_at IS NULL AND pending = 0 GROUP BY account_id', ARRAY_A ) as $s ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$stats[ (int) $s['account_id'] ] = $s;
		}
		$by_item = array();
		foreach ( $accts as $a ) {
			$out                 = AJCore_Finance_Store::account_out( $a );
			$st                  = $stats[ $out['id'] ] ?? null;
			$out['txn_count']    = $st ? (int) $st['n'] : 0;
			$out['first_date']   = $st ? $st['first_date'] : null;
			$out['last_date']    = $st ? $st['last_date'] : null;
			$by_item[ $out['item_id'] ][] = $out;
		}
		$items = array_map( static function ( $i ) use ( $by_item ) {
			$o             = AJCore_Finance_Store::item_out( $i );
			$o['accounts'] = $by_item[ $o['id'] ] ?? array();
			return $o;
		}, $items );
		$runs = array_map( array( 'AJCore_Finance_Sync', 'run_out' ), (array) $db->get_results( 'SELECT * FROM `' . AJCore_Finance_Store::t( 'sync_runs' ) . '` ORDER BY id DESC LIMIT 15', ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$next = wp_next_scheduled( AJCore_Finance_Sync::CRON );
		return rest_ensure_response(
			array(
				'site'        => AJCore_Finance_Store::site(),
				'settings'    => AJCore_Finance_Store::public_settings(),
				'configured'  => AJCore_Finance_Plaid::configured(),
				'has_simplefin' => (bool) array_filter( $items, static function ( $i ) {
					return 'simplefin' === $i['provider'] && ! $i['removed_at'];
				} ),
				'items'       => $items,
				'runs'        => $runs,
				'next_sync'   => $next ? gmdate( 'c', $next ) : null,
				'webhook_url' => AJCore_Finance_Store::webhook_url(),
				'simplefin'   => array( 'site' => AJCore_Finance_SimpleFIN::SITE, 'price' => AJCore_Finance_SimpleFIN::PRICE, 'every_hours' => AJCore_Finance_SimpleFIN::CRON_EVERY / 3600 ),
			)
		);
	}

	public static function save_settings( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$in = self::body( $req );
		$s  = AJCore_Finance_Store::save_settings( $in );
		AJCore_Finance_Store::log_change( 0, 'settings', array_diff_key( $in, array( 'plaid_secret' => 1, 'plaid_secret_production' => 1 ) ), 'ok', null );
		return rest_ensure_response( array( 'settings' => $s, 'webhook_url' => AJCore_Finance_Store::webhook_url() ) );
	}

	/** Check the saved keys for the selected environment: asks Plaid for a link token (creates nothing). */
	public static function test_keys() {
		$env = AJCore_Finance_Store::settings()['plaid_env'];
		$r   = AJCore_Finance_Plaid::link_token();
		if ( '' !== $r['error'] ) {
			return new WP_Error( 'fin_plaid', 'Plaid ' . $env . ' rejected the keys: ' . $r['error'], array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'ok' => true, 'env' => $env, 'message' => 'Plaid ' . $env . ' accepted the client ID and secret.' ) );
	}

	// ── link ────────────────────────────────────────────────────────────────────

	public static function link_token( WP_REST_Request $req ) {
		$in = self::body( $req );
		$r  = AJCore_Finance_Sync::link_token( (int) ( $in['item_id'] ?? 0 ) );
		return is_wp_error( $r ) ? self::err( $r ) : rest_ensure_response( $r );
	}

	public static function link_exchange( WP_REST_Request $req ) {
		$in    = self::body( $req );
		$token = sanitize_text_field( (string) ( $in['public_token'] ?? '' ) );
		if ( '' === $token ) {
			return new WP_Error( 'fin_param', 'public_token is required.', array( 'status' => 400 ) );
		}
		$r = AJCore_Finance_Sync::exchange( $token, isset( $in['institution'] ) && is_array( $in['institution'] ) ? $in['institution'] : array() );
		return is_wp_error( $r ) ? self::err( $r ) : rest_ensure_response( array( 'item' => AJCore_Finance_Store::item_out( $r ) ) );
	}

	public static function simplefin_claim( WP_REST_Request $req ) {
		$in    = self::body( $req );
		$token = trim( (string) ( $in['setup_token'] ?? '' ) );
		if ( '' === $token ) {
			return new WP_Error( 'fin_param', 'Paste the SimpleFIN Setup Token.', array( 'status' => 400 ) );
		}
		$r = AJCore_Finance_Sync::simplefin_claim( $token );
		return is_wp_error( $r ) ? self::err( $r ) : rest_ensure_response( array( 'item' => AJCore_Finance_Store::item_out( $r ) ) );
	}

	/** After Plaid Link in update mode: re-read the item (status, accounts) and sync. */
	public static function sync( WP_REST_Request $req ) {
		$in = self::body( $req );
		$id = (int) ( $in['item_id'] ?? 0 );
		if ( $id ) {
			$r = AJCore_Finance_Sync::run( $id, ! empty( $in['reconnected'] ) ? 'reconnect' : 'manual' );
			return is_wp_error( $r ) ? self::err( $r, 409 ) : rest_ensure_response( array( 'runs' => array( $r ) ) );
		}
		$runs = array_values( array_filter( AJCore_Finance_Sync::run_all( 'manual' ), static function ( $r ) {
			return ! is_wp_error( $r );
		} ) );
		return rest_ensure_response( array( 'runs' => $runs ) );
	}

	public static function item_remove( WP_REST_Request $req ) {
		$r = AJCore_Finance_Sync::remove( (int) $req['id'] );
		return is_wp_error( $r ) ? self::err( $r ) : rest_ensure_response( array( 'item' => AJCore_Finance_Store::item_out( $r ) ) );
	}

	public static function account_update( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db  = AJCore_Finance_Store::db();
		$tbl = AJCore_Finance_Store::t( 'accounts' );
		$id  = (int) $req['id'];
		$in  = self::body( $req );
		$upd = array();
		if ( array_key_exists( 'nickname', $in ) ) {
			$upd['nickname'] = substr( sanitize_text_field( (string) $in['nickname'] ), 0, 191 );
		}
		if ( isset( $in['type'] ) && in_array( $in['type'], array( 'depository', 'credit', 'loan', 'investment', 'other' ), true ) ) {
			$upd['type'] = $in['type']; // SimpleFIN does not report account types; Plaid's can be corrected too
		}
		if ( array_key_exists( 'hidden', $in ) ) {
			$upd['hidden'] = ! empty( $in['hidden'] ) ? 1 : 0;
		}
		if ( ! $upd || ! $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			return new WP_Error( 'fin_param', 'Nothing to change or not found.', array( 'status' => 400 ) );
		}
		$db->update( $tbl, $upd, array( 'id' => $id ) );
		AJCore_Finance_Store::log_change( 0, 'account_update', array( 'account_id' => $id ) + $upd, 'ok', null );
		return rest_ensure_response( array( 'account' => AJCore_Finance_Store::account_out( $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	// ── transactions ────────────────────────────────────────────────────────────

	public static function transactions( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db    = AJCore_Finance_Store::db();
		$tt    = AJCore_Finance_Store::t( 'transactions' );
		$at    = AJCore_Finance_Store::t( 'accounts' );
		$it    = AJCore_Finance_Store::t( 'items' );
		$where = array( ! empty( $req->get_param( 'removed' ) ) ? 't.removed_at IS NOT NULL' : 't.removed_at IS NULL' );
		if ( empty( $req->get_param( 'pending' ) ) ) {
			$where[] = 't.pending = 0'; // posted only unless pending=1
		}
		$acct  = $req->get_param( 'account_id' );
		if ( $acct ) {
			$ids = array_filter( array_map( 'intval', explode( ',', (string) $acct ) ) );
			if ( $ids ) {
				$where[] = 't.account_id IN (' . implode( ',', $ids ) . ')';
			}
		}
		$from = sanitize_text_field( (string) $req->get_param( 'from' ) );
		$to   = sanitize_text_field( (string) $req->get_param( 'to' ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$where[] = $db->prepare( 't.posted_date >= %s', $from );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			$where[] = $db->prepare( 't.posted_date <= %s', $to );
		}
		$q = trim( (string) $req->get_param( 'q' ) );
		if ( '' !== $q ) {
			$like    = '%' . $db->esc_like( $q ) . '%';
			$where[] = $db->prepare( '( t.name LIKE %s OR t.merchant LIKE %s OR t.category_detailed LIKE %s OR CAST(t.amount AS CHAR) LIKE %s )', $like, $like, $like, $like );
		}
		$limit  = max( 1, min( 5000, (int) ( $req->get_param( 'limit' ) ? $req->get_param( 'limit' ) : 2000 ) ) );
		$offset = max( 0, (int) $req->get_param( 'offset' ) );
		$w      = implode( ' AND ', $where );
		$total  = (int) $db->get_var( "SELECT COUNT(*) FROM `{$tt}` t WHERE {$w}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows   = (array) $db->get_results( "SELECT t.id, t.account_id, t.item_id, t.source, t.posted_date, t.authorized_date, t.amount, t.currency, t.name, t.merchant, t.category_primary, t.category_detailed, t.payment_channel, t.pending, t.removed_at, t.removed_reason, a.name AS account_name, a.nickname AS account_nickname, a.mask AS account_mask, a.type AS account_type, i.institution_name FROM `{$tt}` t LEFT JOIN `{$at}` a ON a.id = t.account_id LEFT JOIN `{$it}` i ON i.id = t.item_id WHERE {$w} ORDER BY t.posted_date DESC, t.id DESC LIMIT {$limit} OFFSET {$offset}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as &$r ) {
			$r['id']         = (int) $r['id'];
			$r['account_id'] = (int) $r['account_id'];
			$r['amount']     = (float) $r['amount'];
			$r['pending']    = (bool) $r['pending'];
		}
		unset( $r );
		$sum = $db->get_row( "SELECT SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END) AS money_in, SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END) AS money_out FROM `{$tt}` t WHERE {$w}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response(
			array(
				'transactions' => $rows,
				'total'        => $total,
				'money_in'     => round( (float) ( $sum['money_in'] ?? 0 ), 2 ),
				'money_out'    => round( (float) ( $sum['money_out'] ?? 0 ), 2 ),
			)
		);
	}
}
