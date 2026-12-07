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
			array( 'POST', '/ops/finance/categories', 'Category list: add, rename (updates transactions and rules), set group, remove (move transactions to another category or uncategorized).' ),
			array( 'POST', '/ops/finance/rules', 'Category rule: description contains X → category / type; applied to uncategorized now and after each sync. Edit moves rows it set; delete with undo clears them.' ),
			array( 'POST', '/ops/finance/import/account', 'Create an account filled by statement imports (for banks/cards Plaid and SimpleFIN cannot reach).' ),
			array( 'POST', '/ops/finance/import', 'Import statement rows (date, description, signed amount) into an imported account; re-imports skip rows already there.' ),
			array( 'POST', '/ops/finance/rules/preview', 'Preview a rule: matches, uncategorized it would label, already categorized, rows it labelled, sample.' ),
			array( 'POST', '/ops/finance/entities', 'Create / rename / archive an entity (business) that owns accounts.' ),
			array( 'POST', '/ops/finance/accounts/{id}/purge', 'Remove an account and delete its transactions here (confirm: true); not imported again.' ),
			array( 'POST', '/ops/finance/accounts/{id}/restore', 'Undo a purge; history is re-read.' ),
			array( 'GET', '/ops/finance/transactions', 'Posted transactions (pending=1 adds pending): entity_id, account_id, from, to, q, kinds (expense,income,transfer,ignore), uncategorized=1, category, removed=1, limit, offset; plus dashboard totals.' ),
			array( 'POST', '/ops/finance/transactions/update', 'Set category / memo / kind on ids[] (stored here only; banks are read-only).' ),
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
		$r( '/entities', 'POST', 'entity_save' );
		$r( '/rules', 'POST', 'rule_save' );
		$r( '/rules/preview', 'POST', 'rule_preview' );
		$r( '/import/account', 'POST', 'import_account' );
		$r( '/import', 'POST', 'import_rows' );
		$r( '/categories', 'POST', 'category_save' );
		$r( '/accounts/(?P<id>\d+)/purge', 'POST', 'account_purge' );
		$r( '/accounts/(?P<id>\d+)/restore', 'POST', 'account_restore' );
		$r( '/transactions', 'GET', 'transactions' );
		$r( '/transactions/update', 'POST', 'transactions_update' );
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
				'entities'    => AJCore_Finance_Store::entities( true ),
				'rules'       => AJCore_Finance_Store::rules(),
				'categories'  => AJCore_Finance_Store::category_names(),
				'category_list' => AJCore_Finance_Store::categories(),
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
		if ( array_key_exists( 'entity_id', $in ) ) {
			$upd['entity_id'] = max( 0, (int) $in['entity_id'] ); // 0 = no entity
		}
		if ( ! $upd || ! $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			return new WP_Error( 'fin_param', 'Nothing to change or not found.', array( 'status' => 400 ) );
		}
		$db->update( $tbl, $upd, array( 'id' => $id ) );
		AJCore_Finance_Store::log_change( 0, 'account_update', array( 'account_id' => $id ) + $upd, 'ok', null );
		return rest_ensure_response( array( 'account' => AJCore_Finance_Store::account_out( $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Category list. Body op:
	 *  add    {name, group}                  group = expense | income | other
	 *  update {id, name?, group?}            a rename also renames it on every transaction and rule
	 *  remove {id, move_to}                  transactions and rules move to move_to ('' = uncategorized; rules are deleted)
	 */
	public static function category_save( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db  = AJCore_Finance_Store::db();
		$ct  = AJCore_Finance_Store::t( 'categories' );
		$tt  = AJCore_Finance_Store::t( 'transactions' );
		$rt  = AJCore_Finance_Store::t( 'rules' );
		$in  = self::body( $req );
		$op  = (string) ( $in['op'] ?? '' );
		$grp = in_array( (string) ( $in['group'] ?? '' ), array( 'expense', 'income', 'other' ), true ) ? (string) $in['group'] : '';
		$nm  = substr( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 128 );
		AJCore_Finance_Store::categories(); // seed
		$cur = ! empty( $in['id'] ) ? $db->get_row( $db->prepare( "SELECT * FROM `{$ct}` WHERE id = %d", (int) $in['id'] ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		$msg = '';
		if ( 'add' === $op ) {
			if ( '' === $nm ) {
				return new WP_Error( 'fin_param', 'Enter a name.', array( 'status' => 400 ) );
			}
			if ( $db->get_var( $db->prepare( "SELECT id FROM `{$ct}` WHERE name = %s", $nm ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				return new WP_Error( 'fin_param', 'That category already exists.', array( 'status' => 400 ) );
			}
			AJCore_Finance_Store::add_category( $nm, $grp ? $grp : 'expense' );
			$msg = "Added {$nm}.";
		} elseif ( 'update' === $op && $cur ) {
			$upd = array();
			if ( $grp ) {
				$upd['grp'] = $grp;
			}
			if ( '' !== $nm && $nm !== $cur['name'] ) {
				if ( $db->get_var( $db->prepare( "SELECT id FROM `{$ct}` WHERE name = %s", $nm ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
					return new WP_Error( 'fin_param', "{$nm} already exists: remove {$cur['name']} and move its transactions there instead.", array( 'status' => 400 ) );
				}
				$upd['name'] = $nm;
				$n           = (int) $db->query( $db->prepare( "UPDATE `{$tt}` SET category = %s WHERE category = %s", $nm, $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				$db->query( $db->prepare( "UPDATE `{$rt}` SET category = %s WHERE category = %s", $nm, $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				$msg = "Renamed {$cur['name']} to {$nm} ({$n} transaction(s)).";
			}
			if ( $upd ) {
				$db->update( $ct, $upd, array( 'id' => (int) $cur['id'] ) );
			}
			$msg = $msg ? $msg : 'Saved.';
		} elseif ( 'remove' === $op && $cur ) {
			$to = substr( trim( sanitize_text_field( (string) ( $in['move_to'] ?? '' ) ) ), 0, 128 );
			if ( $to === $cur['name'] ) {
				return new WP_Error( 'fin_param', 'Pick a different category to move to.', array( 'status' => 400 ) );
			}
			if ( '' !== $to ) {
				AJCore_Finance_Store::add_category( $to, $cur['grp'] );
			}
			$n = (int) $db->query( $db->prepare( "UPDATE `{$tt}` SET category = %s WHERE category = %s", $to, $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( '' === $to ) {
				$db->query( $db->prepare( "DELETE FROM `{$rt}` WHERE category = %s AND kind = ''", $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				$db->query( $db->prepare( "UPDATE `{$rt}` SET category = '' WHERE category = %s", $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			} else {
				$db->query( $db->prepare( "UPDATE `{$rt}` SET category = %s WHERE category = %s", $to, $cur['name'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$db->delete( $ct, array( 'id' => (int) $cur['id'] ) );
			$msg = "Removed {$cur['name']}; {$n} transaction(s) " . ( '' === $to ? 'are uncategorized now.' : "moved to {$to}." );
		} else {
			return new WP_Error( 'fin_param', 'Unknown operation or category.', array( 'status' => 400 ) );
		}
		AJCore_Finance_Store::log_change( 0, 'category_' . $op, $in, 'ok', array( 'message' => $msg ) );
		return rest_ensure_response( array( 'category_list' => AJCore_Finance_Store::categories(), 'message' => $msg ) );
	}

	/**
	 * Category rule: add (match_text, category, kind), update (id + fields) or delete (id, delete: true).
	 * A new or changed rule is applied to existing uncategorized transactions right away.
	 */
	public static function rule_save( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db = AJCore_Finance_Store::db();
		$rt = AJCore_Finance_Store::t( 'rules' );
		$in = self::body( $req );
		$id = (int) ( $in['id'] ?? 0 );
		if ( $id && ! empty( $in['delete'] ) ) {
			// undo=true also clears what this rule labelled (see rule_set_where); hand-set rows are never touched.
			$undone = 0;
			$old    = $db->get_row( $db->prepare( "SELECT match_text, category, kind FROM `{$rt}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $old && ! empty( $in['undo'] ) && '' !== $old['category'] ) {
				$tt     = AJCore_Finance_Store::t( 'transactions' );
				$kind   = '' !== $old['kind'] ? $db->prepare( 'kind = IF(kind = %s, \'\', kind), ', $old['kind'] ) : '';
				$undone = (int) $db->query( "UPDATE `{$tt}` SET category = '', {$kind}edited_by = '', edited_at = NULL WHERE " . self::rule_set_where( $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$db->delete( $rt, array( 'id' => $id ) );
			AJCore_Finance_Store::log_change( 0, 'rule_delete', array( 'rule_id' => $id, 'undo' => ! empty( $in['undo'] ) ), 'ok', array( 'undone' => $undone ) );
			return rest_ensure_response( array( 'rules' => AJCore_Finance_Store::rules(), 'applied' => 0, 'undone' => $undone ) );
		}
		$row = array(
			'match_text' => substr( trim( sanitize_text_field( (string) ( $in['match_text'] ?? '' ) ) ), 0, 191 ),
			'category'   => substr( sanitize_text_field( (string) ( $in['category'] ?? '' ) ), 0, 128 ),
			'kind'       => in_array( (string) ( $in['kind'] ?? '' ), AJCore_Finance_Store::KINDS, true ) ? (string) $in['kind'] : '',
		);
		if ( strlen( $row['match_text'] ) < 3 || ( '' === $row['category'] && '' === $row['kind'] ) ) {
			return new WP_Error( 'fin_param', 'Enter at least 3 characters to match and a category (or type).', array( 'status' => 400 ) );
		}
		AJCore_Finance_Store::add_category( $row['category'] );
		$moved = 0;
		if ( $id ) {
			$old = $db->get_row( $db->prepare( "SELECT match_text, category FROM `{$rt}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			$db->update( $rt, $row, array( 'id' => $id ) );
			// Category changed: rows this rule categorized earlier (edited_by 'rule', still on the old category,
			// matching the old text) follow it. Rows staff set by hand are never touched.
			if ( $old && '' !== $old['category'] && '' !== $row['category'] && $old['category'] !== $row['category'] ) {
				$tt    = AJCore_Finance_Store::t( 'transactions' );
				$like  = '%' . $db->esc_like( trim( $old['match_text'] ) ) . '%';
				$moved = (int) $db->query( $db->prepare( "UPDATE `{$tt}` SET category = %s WHERE edited_by = 'rule' AND category = %s AND ( name LIKE %s OR merchant LIKE %s )", $row['category'], $old['category'], $like, $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		} else {
			$db->insert( $rt, $row + array( 'created_by' => AJCore_Finance_Store::user_login(), 'created_at' => AJCore_Finance_Store::now() ) );
			$id = (int) $db->insert_id;
		}
		$n = AJCore_Finance_Store::apply_rules( $id );
		AJCore_Finance_Store::log_change( 0, 'rule_save', array( 'rule_id' => $id ) + $row, 'ok', array( 'applied' => $n, 'moved' => $moved ) );
		return rest_ensure_response( array( 'rules' => AJCore_Finance_Store::rules(), 'applied' => $n, 'moved' => $moved ) );
	}

	// ── statement import (accounts Plaid / SimpleFIN cannot reach) ─────────────────

	/**
	 * Create an imported account: one "import" item (shows as its own card under Connections) + one account.
	 * Body: name, institution, mask, type (credit|depository), entity_id. Never synced; filled by /import.
	 */
	public static function import_account( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db   = AJCore_Finance_Store::db();
		$in   = self::body( $req );
		$name = substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 191 );
		if ( '' === $name ) {
			return new WP_Error( 'fin_param', 'Enter an account name.', array( 'status' => 400 ) );
		}
		$inst = substr( sanitize_text_field( (string) ( $in['institution'] ?? '' ) ), 0, 191 );
		$type = in_array( (string) ( $in['type'] ?? '' ), array( 'credit', 'depository' ), true ) ? (string) $in['type'] : 'credit';
		$now  = AJCore_Finance_Store::now();
		$key  = 'import:' . wp_generate_uuid4();
		$db->insert( AJCore_Finance_Store::t( 'items' ), array(
			'provider'         => 'import',
			'external_id'      => $key,
			'env'              => 'live',
			'institution_name' => '' !== $inst ? $inst : $name,
			'owner_site'       => AJCore_Finance_Store::site(),
			'status'           => 'ok',
			'history_complete' => 1,
			'created_by'       => AJCore_Finance_Store::user_login(),
			'created_at'       => $now,
		) );
		$item_id = (int) $db->insert_id;
		$db->insert( AJCore_Finance_Store::t( 'accounts' ), array(
			'item_id'     => $item_id,
			'provider'    => 'import',
			'external_id' => $key,
			'name'        => $name,
			'institution' => $inst,
			'mask'        => substr( preg_replace( '/\D/', '', (string) ( $in['mask'] ?? '' ) ), -4 ),
			'type'        => $type,
			'subtype'     => 'credit' === $type ? 'credit card' : 'checking',
			'entity_id'   => max( 0, (int) ( $in['entity_id'] ?? 0 ) ),
			'first_seen'  => $now,
			'last_seen'   => $now,
		) );
		$acct_id = (int) $db->insert_id;
		AJCore_Finance_Store::log_change( $item_id, 'import_account', array( 'name' => $name, 'type' => $type ), 'ok', array( 'account_id' => $acct_id ) );
		return rest_ensure_response( array( 'account_id' => $acct_id, 'item_id' => $item_id ) );
	}

	/**
	 * Import statement rows into an imported account. Body: account_id, rows[] { date: Y-m-d, description,
	 * amount (signed: money out negative), ref (optional bank reference) }, balance (optional, current balance).
	 * Each row's id is its bank reference, else date|description|amount plus its position among identical rows in
	 * the file, so importing the same or an overlapping statement again skips what is already there.
	 */
	public static function import_rows( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db   = AJCore_Finance_Store::db();
		$in   = self::body( $req );
		$acct = $db->get_row( $db->prepare( 'SELECT * FROM `' . AJCore_Finance_Store::t( 'accounts' ) . '` WHERE id = %d', (int) ( $in['account_id'] ?? 0 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $acct || 'import' !== $acct['provider'] ) {
			return new WP_Error( 'fin_param', 'Pick an imported account (bank-linked accounts fill themselves).', array( 'status' => 400 ) );
		}
		$rows = array_values( (array) ( $in['rows'] ?? array() ) );
		if ( ! $rows || count( $rows ) > 10000 ) {
			return new WP_Error( 'fin_param', 'Send 1 to 10,000 rows.', array( 'status' => 400 ) );
		}
		$tt    = AJCore_Finance_Store::t( 'transactions' );
		$now   = AJCore_Finance_Store::now();
		$seen  = array();
		$added = 0;
		$dupes = 0;
		$bad   = 0;
		$min   = null;
		$max   = null;
		foreach ( $rows as $r ) {
			$date = (string) ( $r['date'] ?? '' );
			$desc = substr( trim( sanitize_text_field( (string) ( $r['description'] ?? '' ) ) ), 0, 255 );
			$amt  = is_numeric( $r['amount'] ?? null ) ? round( (float) $r['amount'], 2 ) : null;
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || null === $amt || '' === $desc ) {
				++$bad;
				continue;
			}
			$ref = trim( (string) ( $r['ref'] ?? '' ) );
			if ( '' !== $ref ) {
				$id = sha1( 'ref|' . $ref );
			} else {
				$base          = $date . '|' . strtolower( $desc ) . '|' . number_format( $amt, 2, '.', '' );
				$seen[ $base ] = ( $seen[ $base ] ?? 0 ) + 1;
				$id            = sha1( $base . '|' . $seen[ $base ] );
			}
			$n = (int) $db->query( $db->prepare(
				"INSERT IGNORE INTO `{$tt}` (account_id, item_id, source, external_id, posted_date, amount, provider_amount, currency, name, hash, first_seen, updated_at) VALUES (%d, %d, 'import', %s, %s, %f, %f, %s, %s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL
				(int) $acct['id'], (int) $acct['item_id'], 'imp:' . (int) $acct['id'] . ':' . $id, $date, $amt, $amt, $acct['currency'] ? $acct['currency'] : 'USD', $desc, $id, $now, $now
			) );
			$n ? ++$added : ++$dupes;
			$min = null === $min || $date < $min ? $date : $min;
			$max = null === $max || $date > $max ? $date : $max;
		}
		$upd = array( 'last_seen' => $now );
		if ( isset( $in['balance'] ) && is_numeric( $in['balance'] ) ) {
			$upd['balance_current'] = round( (float) $in['balance'], 2 );
			$upd['balance_at']      = $now;
		}
		$db->update( AJCore_Finance_Store::t( 'accounts' ), $upd, array( 'id' => (int) $acct['id'] ) );
		$db->update( AJCore_Finance_Store::t( 'items' ), array( 'last_sync_at' => $now, 'last_success_at' => $now ), array( 'id' => (int) $acct['item_id'] ) );
		$ruled = $added ? AJCore_Finance_Store::apply_rules() : 0;
		$res   = array( 'added' => $added, 'duplicates' => $dupes, 'invalid' => $bad, 'ruled' => $ruled, 'from' => $min, 'to' => $max );
		AJCore_Finance_Store::log_change( (int) $acct['item_id'], 'import_rows', array( 'account_id' => (int) $acct['id'], 'rows' => count( $rows ) ), 'ok', $res );
		return rest_ensure_response( $res );
	}

	/**
	 * WHERE clause for "transactions this rule labelled": set by a rule (edited_by 'rule', i.e. no staff edit since),
	 * still on the rule's category, and matching its text. Used by rule delete-with-undo and the preview.
	 */
	private static function rule_set_where( array $rule ) {
		$db   = AJCore_Finance_Store::db();
		$like = '%' . $db->esc_like( trim( (string) $rule['match_text'] ) ) . '%';
		return $db->prepare( "edited_by = 'rule' AND category = %s AND ( name LIKE %s OR merchant LIKE %s )", (string) $rule['category'], $like, $like );
	}

	/**
	 * Preview a rule before saving (or an existing rule): body match_text, category, id (optional).
	 * Returns total matches, how many are uncategorized (the rule would label them), how many already have another
	 * category (left alone), how many this rule labelled (id given: what "delete + undo" would clear), and a sample.
	 */
	public static function rule_preview( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db    = AJCore_Finance_Store::db();
		$tt    = AJCore_Finance_Store::t( 'transactions' );
		$at    = AJCore_Finance_Store::t( 'accounts' );
		$in    = self::body( $req );
		$match = trim( sanitize_text_field( (string) ( $in['match_text'] ?? '' ) ) );
		if ( strlen( $match ) < 3 ) {
			return new WP_Error( 'fin_param', 'Enter at least 3 characters.', array( 'status' => 400 ) );
		}
		$cat   = sanitize_text_field( (string) ( $in['category'] ?? '' ) );
		$like  = '%' . $db->esc_like( $match ) . '%';
		$w     = $db->prepare( 't.removed_at IS NULL AND ( t.name LIKE %s OR t.merchant LIKE %s )', $like, $like );
		$c     = $db->get_row( "SELECT COUNT(*) AS total, SUM(t.category = '') AS uncategorized, " . $db->prepare( 'SUM(t.category = %s) AS same', $cat ) . ", COALESCE(SUM(t.amount), 0) AS amount FROM `{$tt}` t WHERE {$w}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$by    = 0;
		$id    = (int) ( $in['id'] ?? 0 );
		if ( $id ) {
			$rule = $db->get_row( $db->prepare( 'SELECT match_text, category FROM `' . AJCore_Finance_Store::t( 'rules' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $rule && '' !== $rule['category'] ) {
				$by = (int) $db->get_var( "SELECT COUNT(*) FROM `{$tt}` WHERE " . self::rule_set_where( $rule ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		$sample = (array) $db->get_results( "SELECT t.id, t.posted_date, t.name, t.merchant, t.amount, t.currency, t.category, t.edited_by, a.nickname AS account_nickname, a.name AS account_name, a.mask AS account_mask FROM `{$tt}` t LEFT JOIN `{$at}` a ON a.id = t.account_id WHERE {$w} ORDER BY t.category <> '', t.posted_date DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $sample as &$row ) {
			$row['id']     = (int) $row['id'];
			$row['amount'] = (float) $row['amount'];
		}
		unset( $row );
		$total = (int) ( $c['total'] ?? 0 );
		$unc   = (int) ( $c['uncategorized'] ?? 0 );
		$same  = '' !== $cat ? (int) ( $c['same'] ?? 0 ) : 0;
		return rest_ensure_response( array(
			'total'         => $total,
			'uncategorized' => $unc,
			'other'         => max( 0, $total - $unc - $same ),
			'same'          => $same,
			'by_rule'       => $by,
			'amount'        => (float) ( $c['amount'] ?? 0 ),
			'sample'        => $sample,
		) );
	}

	/**
	 * Create / update / archive an entity (a business that owns accounts). Body: id (update), name, short_name,
	 * tax_id_last4, notes, sort, archived (bool). Archiving keeps its accounts' link; it just leaves the pickers.
	 */
	public static function entity_save( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db  = AJCore_Finance_Store::db();
		$et  = AJCore_Finance_Store::t( 'entities' );
		$in  = self::body( $req );
		$id  = (int) ( $in['id'] ?? 0 );
		$row = array();
		foreach ( array( 'name' => 191, 'short_name' => 64 ) as $k => $len ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = substr( sanitize_text_field( (string) $in[ $k ] ), 0, $len );
			}
		}
		if ( array_key_exists( 'tax_id_last4', $in ) ) {
			$row['tax_id_last4'] = substr( preg_replace( '/\D+/', '', (string) $in['tax_id_last4'] ), -4 ); // last 4 only, never a full EIN/SSN
		}
		if ( array_key_exists( 'notes', $in ) ) {
			$row['notes'] = sanitize_textarea_field( (string) $in['notes'] );
		}
		if ( array_key_exists( 'sort', $in ) ) {
			$row['sort'] = (int) $in['sort'];
		}
		if ( array_key_exists( 'archived', $in ) ) {
			$row['archived_at'] = ! empty( $in['archived'] ) ? AJCore_Finance_Store::now() : null;
		}
		if ( isset( $row['name'] ) && '' === $row['name'] ) {
			return new WP_Error( 'fin_param', 'Name is required.', array( 'status' => 400 ) );
		}
		if ( $id ) {
			if ( ! $row || ! $db->get_var( $db->prepare( "SELECT id FROM `{$et}` WHERE id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				return new WP_Error( 'fin_param', 'Nothing to change or not found.', array( 'status' => 400 ) );
			}
			$db->update( $et, $row, array( 'id' => $id ) );
		} else {
			if ( empty( $row['name'] ) ) {
				return new WP_Error( 'fin_param', 'Name is required.', array( 'status' => 400 ) );
			}
			$db->insert( $et, $row + array( 'created_at' => AJCore_Finance_Store::now() ) );
			$id = (int) $db->insert_id;
		}
		AJCore_Finance_Store::log_change( 0, 'entity_save', array( 'entity_id' => $id ) + $row, 'ok', null );
		return rest_ensure_response( array( 'entities' => AJCore_Finance_Store::entities( true ) ) );
	}

	/**
	 * Remove an account and delete its transactions here (not at the bank). The account row stays as a marker
	 * (excluded_at) so the next sync does not import it again; Restore clears it and re-reads history.
	 */
	public static function account_purge( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db  = AJCore_Finance_Store::db();
		$at  = AJCore_Finance_Store::t( 'accounts' );
		$id  = (int) $req['id'];
		$acc = $db->get_row( $db->prepare( "SELECT * FROM `{$at}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $acc ) {
			return new WP_Error( 'fin_param', 'Account not found.', array( 'status' => 404 ) );
		}
		if ( empty( self::body( $req )['confirm'] ) ) {
			return new WP_Error( 'fin_param', 'Send confirm: true to delete this account\'s transactions.', array( 'status' => 400 ) );
		}
		$n = (int) $db->query( $db->prepare( 'DELETE FROM `' . AJCore_Finance_Store::t( 'transactions' ) . '` WHERE account_id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$db->update( $at, array( 'excluded_at' => AJCore_Finance_Store::now(), 'hidden' => 1, 'balance_current' => null, 'balance_available' => null, 'balance_limit' => null ), array( 'id' => $id ) );
		AJCore_Finance_Store::log_change( (int) $acc['item_id'], 'account_purge', array( 'account_id' => $id, 'name' => $acc['name'], 'mask' => $acc['mask'] ), 'ok', array( 'deleted' => $n ) );
		return rest_ensure_response( array( 'deleted' => $n, 'message' => sprintf( 'Removed %1$s and deleted %2$d transaction(s). It will not be imported again.', $acc['nickname'] ? $acc['nickname'] : $acc['name'], $n ) ) );
	}

	public static function account_restore( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db  = AJCore_Finance_Store::db();
		$at  = AJCore_Finance_Store::t( 'accounts' );
		$id  = (int) $req['id'];
		$acc = $db->get_row( $db->prepare( "SELECT * FROM `{$at}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $acc || ! $acc['excluded_at'] ) {
			return new WP_Error( 'fin_param', 'Not a removed account.', array( 'status' => 400 ) );
		}
		$db->update( $at, array( 'excluded_at' => null, 'hidden' => 0 ), array( 'id' => $id ) );
		// Re-read the item's history from the start (upserts are idempotent), so the account's transactions come back.
		$db->update( AJCore_Finance_Store::t( 'items' ), array( 'cursor_value' => '', 'history_complete' => 0 ), array( 'id' => (int) $acc['item_id'] ) );
		AJCore_Finance_Store::log_change( (int) $acc['item_id'], 'account_restore', array( 'account_id' => $id ), 'ok', null );
		AJCore_Finance_Sync::schedule_soon( (int) $acc['item_id'], 5 );
		return rest_ensure_response( array( 'message' => 'Restored. Its history is being re-read; this can take a few sync runs.' ) );
	}

	// ── transactions ────────────────────────────────────────────────────────────

	/** Effective kind: staff's choice, else expense for money out and income for money in. */
	const KIND_SQL = "IF(t.kind <> '', t.kind, IF(t.amount < 0, 'expense', 'income'))";

	/**
	 * Staff edits (category, memo, kind) on one or many transactions. Stored here only; the bank never sees them.
	 * Body: ids[], and any of category, memo, kind ('' = automatic).
	 */
	public static function transactions_update( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$in  = self::body( $req );
		$ids = array_values( array_filter( array_map( 'intval', (array) ( $in['ids'] ?? array() ) ) ) );
		if ( ! $ids || count( $ids ) > 5000 ) {
			return new WP_Error( 'fin_param', 'Pick 1 to 5000 transactions.', array( 'status' => 400 ) );
		}
		$upd = array();
		if ( array_key_exists( 'category', $in ) ) {
			$upd['category'] = substr( trim( sanitize_text_field( (string) $in['category'] ) ), 0, 128 );
			AJCore_Finance_Store::add_category( $upd['category'] ); // a new name typed on a transaction joins the list
		}
		if ( array_key_exists( 'memo', $in ) ) {
			$upd['memo'] = sanitize_textarea_field( (string) $in['memo'] );
		}
		if ( array_key_exists( 'kind', $in ) ) {
			$k = (string) $in['kind'];
			if ( '' !== $k && ! in_array( $k, AJCore_Finance_Store::KINDS, true ) ) {
				return new WP_Error( 'fin_param', 'Unknown type.', array( 'status' => 400 ) );
			}
			$upd['kind'] = $k;
		}
		if ( ! $upd ) {
			return new WP_Error( 'fin_param', 'Nothing to change.', array( 'status' => 400 ) );
		}
		$db  = AJCore_Finance_Store::db();
		$tt  = AJCore_Finance_Store::t( 'transactions' );
		$set = array();
		foreach ( $upd as $k => $v ) {
			$set[] = $db->prepare( "`{$k}` = %s", $v ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$set[] = $db->prepare( 'edited_at = %s, edited_by = %s', AJCore_Finance_Store::now(), AJCore_Finance_Store::user_login() );
		$n     = (int) $db->query( "UPDATE `{$tt}` SET " . implode( ', ', $set ) . ' WHERE id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
		AJCore_Finance_Store::log_change( 0, 'transactions_update', array( 'ids' => count( $ids ) > 50 ? count( $ids ) . ' ids' : $ids ) + $upd, 'ok', array( 'updated' => $n ) );
		return rest_ensure_response( array( 'updated' => $n ) );
	}

	public static function transactions( WP_REST_Request $req ) {
		AJCore_Finance_Store::ensure_schema();
		$db    = AJCore_Finance_Store::db();
		$tt    = AJCore_Finance_Store::t( 'transactions' );
		$at    = AJCore_Finance_Store::t( 'accounts' );
		$it    = AJCore_Finance_Store::t( 'items' );
		$kind  = self::KIND_SQL;
		$where = array( ! empty( $req->get_param( 'removed' ) ) ? 't.removed_at IS NOT NULL' : 't.removed_at IS NULL' );
		if ( empty( $req->get_param( 'pending' ) ) ) {
			$where[] = 't.pending = 0'; // posted only unless pending=1
		}
		$ent = $req->get_param( 'entity_id' );
		if ( null !== $ent && '' !== (string) $ent ) {
			$where[] = $db->prepare( 't.account_id IN (SELECT id FROM `' . $at . '` WHERE entity_id = %d)', (int) $ent ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$acct  = $req->get_param( 'account_id' );
		if ( $acct ) {
			$ids = array_filter( array_map( 'intval', explode( ',', (string) $acct ) ) );
			if ( $ids ) {
				$where[] = 't.account_id IN (' . implode( ',', $ids ) . ')';
			}
		} else {
			// All accounts = the ones staff haven't hidden or removed.
			$where[] = 't.account_id NOT IN (SELECT id FROM `' . $at . '` WHERE hidden = 1 OR excluded_at IS NOT NULL)';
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
			$where[] = $db->prepare( '( t.name LIKE %s OR t.merchant LIKE %s OR t.category_detailed LIKE %s OR t.category LIKE %s OR t.memo LIKE %s OR CAST(t.amount AS CHAR) LIKE %s )', $like, $like, $like, $like, $like, $like );
		}
		// Dashboard figures use the range/account/search only; the list filters below narrow the rows.
		$base  = implode( ' AND ', $where );
		$kinds = array_values( array_intersect( AJCore_Finance_Store::KINDS, array_filter( explode( ',', (string) $req->get_param( 'kinds' ) ) ) ) );
		if ( $kinds ) {
			$where[] = "{$kind} IN ('" . implode( "','", $kinds ) . "')";
		}
		if ( ! empty( $req->get_param( 'uncategorized' ) ) ) {
			$where[] = "t.category = ''";
		}
		$cat = (string) $req->get_param( 'category' );
		if ( '' !== $cat ) {
			$where[] = $db->prepare( 't.category = %s', sanitize_text_field( $cat ) );
		}
		$limit  = max( 1, min( 5000, (int) ( $req->get_param( 'limit' ) ? $req->get_param( 'limit' ) : 2000 ) ) );
		$offset = max( 0, (int) $req->get_param( 'offset' ) );
		$w      = implode( ' AND ', $where );
		$total  = (int) $db->get_var( "SELECT COUNT(*) FROM `{$tt}` t WHERE {$w}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows   = (array) $db->get_results( "SELECT t.id, t.account_id, t.item_id, t.source, t.posted_date, t.authorized_date, t.amount, t.currency, t.name, t.merchant, t.category_primary, t.category_detailed, t.payment_channel, t.pending, t.category, t.memo, t.kind, {$kind} AS eff_kind, t.edited_at, t.edited_by, t.removed_at, t.removed_reason, a.name AS account_name, a.nickname AS account_nickname, a.mask AS account_mask, a.type AS account_type, a.entity_id, i.institution_name FROM `{$tt}` t LEFT JOIN `{$at}` a ON a.id = t.account_id LEFT JOIN `{$it}` i ON i.id = t.item_id WHERE {$w} ORDER BY t.posted_date DESC, t.id DESC LIMIT {$limit} OFFSET {$offset}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as &$r ) {
			$r['id']         = (int) $r['id'];
			$r['account_id'] = (int) $r['account_id'];
			$r['amount']     = (float) $r['amount'];
			$r['pending']    = (bool) $r['pending'];
		}
		unset( $r );
		$sum = $db->get_row( "SELECT SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END) AS money_in, SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END) AS money_out FROM `{$tt}` t WHERE {$w}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Dashboard: by kind, uncategorized expenses, top expense categories and expenses by month (range/account/search only).
		$by_kind = array();
		foreach ( (array) $db->get_results( "SELECT {$kind} AS k, COUNT(*) AS n, SUM(ABS(t.amount)) AS total FROM `{$tt}` t WHERE {$base} GROUP BY k", ARRAY_A ) as $k ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$by_kind[ $k['k'] ] = array( 'count' => (int) $k['n'], 'total' => round( (float) $k['total'], 2 ) );
		}
		$uncat = $db->get_row( "SELECT COUNT(*) AS n, SUM(ABS(t.amount)) AS total FROM `{$tt}` t WHERE {$base} AND {$kind} = 'expense' AND t.category = ''", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$cats  = (array) $db->get_results( "SELECT t.category AS category, COUNT(*) AS n, SUM(ABS(t.amount)) AS total FROM `{$tt}` t WHERE {$base} AND {$kind} = 'expense' GROUP BY t.category ORDER BY total DESC LIMIT 200", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$month = (array) $db->get_results( "SELECT DATE_FORMAT(t.posted_date, '%Y-%m') AS month, SUM(CASE WHEN {$kind} = 'expense' THEN ABS(t.amount) ELSE 0 END) AS expense, SUM(CASE WHEN {$kind} = 'income' THEN ABS(t.amount) ELSE 0 END) AS income FROM `{$tt}` t WHERE {$base} GROUP BY month ORDER BY month DESC LIMIT 24", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ents  = (array) $db->get_results( "SELECT a.entity_id AS entity_id, SUM(CASE WHEN {$kind} = 'expense' THEN ABS(t.amount) ELSE 0 END) AS expense, SUM(CASE WHEN {$kind} = 'income' THEN ABS(t.amount) ELSE 0 END) AS income, COUNT(*) AS n FROM `{$tt}` t JOIN `{$at}` a ON a.id = t.account_id WHERE {$base} GROUP BY a.entity_id ORDER BY expense DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response(
			array(
				'transactions' => $rows,
				'total'        => $total,
				'money_in'     => round( (float) ( $sum['money_in'] ?? 0 ), 2 ),
				'money_out'    => round( (float) ( $sum['money_out'] ?? 0 ), 2 ),
				'dashboard'    => array(
					'by_kind'       => (object) $by_kind,
					'uncategorized' => array( 'count' => (int) ( $uncat['n'] ?? 0 ), 'total' => round( (float) ( $uncat['total'] ?? 0 ), 2 ) ),
					'categories'    => array_map( static function ( $c ) {
						return array( 'category' => $c['category'], 'count' => (int) $c['n'], 'total' => round( (float) $c['total'], 2 ) );
					}, $cats ),
					'entities'      => array_map( static function ( $e ) {
						return array( 'entity_id' => (int) $e['entity_id'], 'expense' => round( (float) $e['expense'], 2 ), 'income' => round( (float) $e['income'], 2 ), 'count' => (int) $e['n'] );
					}, $ents ),
					'months'        => array_reverse( array_map( static function ( $m ) {
						return array( 'month' => $m['month'], 'expense' => round( (float) $m['expense'], 2 ), 'income' => round( (float) $m['income'], 2 ) );
					}, $month ) ),
				),
				'categories'   => AJCore_Finance_Store::category_names(),
			)
		);
	}
}
