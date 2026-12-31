<?php
/**
 * One customer, several Stripe customers.
 *
 * Checkout makes a new Stripe customer per order, so someone who buys two subscriptions separately
 * ends up twice. Stripe cannot merge customers, so AJCore links them: one is the primary (the one
 * with the portal login), the others stay in Stripe and keep billing their own card.
 *
 * - Synced Stripe data (subscriptions, invoices, ledger, snapshots, requests) stays under its own
 *   Stripe ID, or the next sync would undo it. Readers use ids() to show all of it.
 * - Our own records (mailbox profile, onboarding, e-sign, compliance, mail, tasks, ...) move to the
 *   primary, so every screen that looks up one customer ID keeps working. Each move is stored with
 *   the link and undone by unmerge().
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Customer_Merge {

	/** @var array<string,string>|null merged id => primary id */
	private static $map = null;

	private static function db() {
		return ajcore_get_portal_db();
	}

	public static function table() {
		return self::db()->prefix . 'aj_portal_customer_merges';
	}

	private static function has_table( $table ) {
		$db = self::db();
		return $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) === $table;
	}

	/** @return array<string,string> merged id => primary id */
	public static function map() {
		if ( null === self::$map ) {
			self::$map = array();
			if ( self::has_table( self::table() ) ) {
				foreach ( (array) self::db()->get_results( 'SELECT primary_customer_id, merged_customer_id FROM `' . self::table() . '` ORDER BY id ASC' ) as $row ) {
					self::$map[ (string) $row->merged_customer_id ] = (string) $row->primary_customer_id;
				}
			}
		}
		return self::$map;
	}

	/** The customer this ID belongs to; the ID itself when it is not merged. */
	public static function primary( $customer_id ) {
		$customer_id = sanitize_text_field( (string) $customer_id );
		return self::map()[ $customer_id ] ?? $customer_id;
	}

	/** @return string[] All Stripe IDs of this customer, primary first. */
	public static function ids( $customer_id ) {
		$primary = self::primary( $customer_id );
		return '' === $primary ? array() : array_merge( array( $primary ), array_map( 'strval', array_keys( self::map(), $primary, true ) ) );
	}

	/** Quoted list for "column IN (...)"; matches nothing for an empty ID. */
	public static function sql_ids( $customer_id ) {
		$ids = self::ids( $customer_id );
		return "'" . implode( "','", array_map( 'esc_sql', $ids ? $ids : array( '' ) ) ) . "'";
	}

	/** SQL condition: true when the column holds a merged (non-primary) customer. */
	public static function sql_is_merged( $column ) {
		return self::map() ? $column . " IN ('" . implode( "','", array_map( 'esc_sql', array_map( 'strval', array_keys( self::map() ) ) ) ) . "')" : '0=1';
	}

	// ── Merge / unmerge ─────────────────────────────────────────────────────────

	/** @return array{primary_customer_id:string,customer_ids:string[],kept:string[]}|WP_Error */
	public static function merge( $customer_ids, $primary_id ) {
		$db         = self::db();
		$primary_id = sanitize_text_field( (string) $primary_id );
		$requested  = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_merge( (array) $customer_ids, array( $primary_id ) ) ) ) ) );
		if ( '' === $primary_id || count( $requested ) < 2 ) {
			return new WP_Error( 'ajcore_invalid_customer_merge', 'Choose at least two customers and one primary customer.', array( 'status' => 400 ) );
		}
		foreach ( $requested as $id ) {
			if ( 0 !== strpos( $id, 'cus_' ) ) {
				return new WP_Error( 'ajcore_invalid_customer_merge', 'Only Stripe customers can be merged.', array( 'status' => 400 ) );
			}
		}
		if ( ! self::has_table( self::table() ) || ! self::ensure_moved_column() ) {
			return new WP_Error( 'ajcore_customer_merge_unavailable', 'Customer merge storage is unavailable. Run the AJCore database upgrade first.', array( 'status' => 503 ) );
		}

		self::$map = null;
		$all = array();
		foreach ( $requested as $id ) {
			$all = array_merge( $all, self::ids( $id ) );
		}
		$all = array_values( array_unique( $all ) );
		$in  = "'" . implode( "','", array_map( 'esc_sql', $all ) ) . "'";

		$names = array();
		foreach ( (array) $db->get_results( "SELECT stripe_customer_id, name, email FROM `{$db->prefix}aj_portal_stripe_customers` WHERE stripe_customer_id IN ({$in})" ) as $row ) {
			$names[ (string) $row->stripe_customer_id ] = (string) ( $row->name ? $row->name : $row->email );
		}
		if ( count( $names ) !== count( $all ) ) {
			return new WP_Error( 'ajcore_customer_merge_not_found', 'One or more selected Stripe customers were not found.', array( 'status' => 404 ) );
		}

		// The primary must be the one with the portal login, or the customer could not sign in to it.
		if ( ! self::has_login( $primary_id ) ) {
			foreach ( $all as $id ) {
				if ( $id !== $primary_id && self::has_login( $id ) ) {
					return new WP_Error( 'ajcore_merge_primary_login', sprintf( '%s (%s) has the portal login. Choose it as the primary.', $names[ $id ], $id ), array( 'status' => 409 ) );
				}
			}
		}

		// Regrouping: put earlier moves back first, so each link only ever records its own.
		foreach ( (array) $db->get_results( 'SELECT * FROM `' . self::table() . "` WHERE merged_customer_id IN ({$in}) ORDER BY id DESC" ) as $row ) {
			self::undo_moves( $row );
			$db->delete( self::table(), array( 'id' => (int) $row->id ), array( '%d' ) );
		}

		$kept = array();
		foreach ( $all as $id ) {
			if ( $id === $primary_id ) {
				continue;
			}
			$ok = $db->insert(
				self::table(),
				array( 'primary_customer_id' => $primary_id, 'merged_customer_id' => $id, 'created_by' => get_current_user_id(), 'created_at' => current_time( 'mysql' ), 'moved' => '[]' ),
				array( '%s', '%s', '%d', '%s', '%s' )
			);
			if ( ! $ok ) {
				self::$map = null;
				return new WP_Error( 'ajcore_customer_merge_failed', 'The customers could not be linked.', array( 'status' => 500 ) );
			}
			$link_id = (int) $db->insert_id;
			$moved   = array();
			foreach ( self::plan_moves( $primary_id, $id ) as $move ) {
				if ( self::apply_move( $move['table'], $move['column'], $move['id'], $move['from'], $move['to'] ) ) {
					$moved[] = $move;
					// Saved after every move: a timeout halfway must still be undoable.
					$db->update( self::table(), array( 'moved' => wp_json_encode( $moved ) ), array( 'id' => $link_id ), array( '%s' ), array( '%d' ) );
				} elseif ( $move['from'] === $id ) {
					$kept[] = $move['label'];
				}
			}
		}
		self::$map = null;
		return array( 'primary_customer_id' => $primary_id, 'customer_ids' => $all, 'kept' => array_values( array_unique( $kept ) ) );
	}

	/** @return true|WP_Error */
	public static function unmerge( $primary_id, $merged_id ) {
		$db  = self::db();
		$row = self::has_table( self::table() ) ? $db->get_row( $db->prepare( 'SELECT * FROM `' . self::table() . '` WHERE primary_customer_id = %s AND merged_customer_id = %s', $primary_id, $merged_id ) ) : null;
		if ( ! $row ) {
			return new WP_Error( 'ajcore_customer_unmerge_not_found', 'That customer is not linked to this primary customer.', array( 'status' => 404 ) );
		}
		self::undo_moves( $row );
		$db->delete( self::table(), array( 'id' => (int) $row->id ), array( '%d' ) );
		self::$map = null;
		return true;
	}

	/** Added on first use rather than by a schema bump: only this class reads it. */
	private static function ensure_moved_column() {
		$db    = self::db();
		$check = 'SHOW COLUMNS FROM `' . self::table() . "` LIKE 'moved'";
		if ( ! $db->get_var( $check ) ) {
			$db->query( 'ALTER TABLE `' . self::table() . '` ADD COLUMN moved longtext NULL' );
		}
		return (bool) $db->get_var( $check );
	}

	private static function has_login( $customer_id ) {
		global $wpdb;
		$db = self::db();
		foreach ( array( 'aj_portal_customer_states', 'aj_portal_customer_site_access' ) as $suffix ) {
			$table = $db->prefix . $suffix;
			if ( self::has_table( $table ) && $db->get_var( $db->prepare( "SELECT id FROM `{$table}` WHERE stripe_customer_id = %s AND enabled_portal = 1 AND portal_status = 'active' LIMIT 1", $customer_id ) ) ) {
				return true;
			}
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$wpdb->prefix}aj_auth_user_mappings` WHERE stripe_customer_id = %s AND user_id > 0 LIMIT 1", $customer_id ) );
	}

	// ── Moving our own records ──────────────────────────────────────────────────

	/** @return array<int,array{table:string,column:string,id:int,from:string,to:string,label:string}> */
	private static function plan_moves( $primary_id, $merged_id ) {
		$p     = self::db()->prefix;
		$moves = self::swap_blank( $p . 'aj_portal_customer_profiles', 'customer_id', $primary_id, $merged_id, 'Mailbox profile', "pmb_number = '' AND id_file_id = 0 AND address_proof_file_id = 0 AND form_1583_file_id = 0 AND form_1583_status IN ('', 'none')" );
		foreach ( array(
			array( 'aj_portal_local_services', 'local_customer_id', 'Tracking services' ),
			array( 'aj_portal_entity_mappings', 'stripe_customer_id', 'Website / business profile' ),
			array( 'aj_portal_tasks', 'stripe_customer_id', 'Tasks' ),
			array( 'aj_portal_task_statuses', 'stripe_customer_id', 'Task status' ),
			array( 'aj_portal_task_comments', 'stripe_customer_id', 'Task comments' ),
			array( 'aj_portal_reservations', 'stripe_customer_id', 'Reservations' ),
			array( 'aj_portal_mail_items', 'stripe_customer_id', 'Mail' ),
			array( 'aj_esign_documents', 'stripe_customer_id', 'E-signatures' ),
			array( 'aj_tel_assignments', 'customer_id', 'Telephony' ),
			array( 'aj_tel_offboard_cases', 'customer_id', 'Telephony offboarding' ),
		) as $t ) {
			$moves = array_merge( $moves, self::moves_for( $p . $t[0], $t[1], $primary_id, $merged_id, $t[2] ) );
		}
		/** Extensions add moves for their own tables; build them with moves_for() / swap_blank(). */
		return (array) apply_filters( 'ajcore_customer_merge_moves', $moves, $primary_id, $merged_id );
	}

	/** Every row of the merged customer goes to the primary. $where is trusted SQL. */
	public static function moves_for( $table, $column, $primary_id, $merged_id, $label, $where = '1=1' ) {
		$db    = self::db();
		$moves = array();
		if ( self::has_table( $table ) ) {
			foreach ( (array) $db->get_col( $db->prepare( "SELECT id FROM `{$table}` WHERE `{$column}` = %s AND {$where}", $merged_id ) ) as $id ) {
				$moves[] = array( 'table' => $table, 'column' => $column, 'id' => (int) $id, 'from' => $merged_id, 'to' => $primary_id, 'label' => $label );
			}
		}
		return $moves;
	}

	/**
	 * For tables with one row per customer. When the primary's row is still blank ($blank) and the
	 * merged customer's is not, the two trade places, through a temporary ID because of the unique
	 * key. When both hold data neither moves, and staff are told.
	 */
	public static function swap_blank( $table, $column, $primary_id, $merged_id, $label, $blank, $where = '1=1' ) {
		$db    = self::db();
		$moves = self::moves_for( $table, $column, $primary_id, $merged_id, $label, $where );
		if ( ! $moves ) {
			return array();
		}
		$blank_id = (int) $db->get_var( $db->prepare( "SELECT id FROM `{$table}` WHERE `{$column}` = %s AND {$where} AND ({$blank}) LIMIT 1", $primary_id ) );
		if ( ! $db->get_var( $db->prepare( "SELECT id FROM `{$table}` WHERE `{$column}` = %s AND {$where} LIMIT 1", $primary_id ) ) ) {
			return $moves;
		}
		if ( $db->get_var( $db->prepare( "SELECT id FROM `{$table}` WHERE `{$column}` = %s AND {$where} AND ({$blank}) LIMIT 1", $merged_id ) ) ) {
			return array(); // Nothing in it worth moving.
		}
		if ( ! $blank_id ) {
			return $moves; // Both hold data: the unique key refuses the move and it is reported as kept.
		}
		$row = array( 'table' => $table, 'column' => $column, 'id' => $blank_id, 'label' => $label );
		$tmp = 'swap_' . $merged_id;
		return array_merge( array( $row + array( 'from' => $primary_id, 'to' => $tmp ) ), $moves, array( $row + array( 'from' => $tmp, 'to' => $merged_id ) ) );
	}

	/** Only touches a row that is still where the plan says; a duplicate key counts as "not moved". */
	private static function apply_move( $table, $column, $id, $from, $to ) {
		$db = self::db();
		return 1 === (int) $db->query( $db->prepare( "UPDATE IGNORE `{$table}` SET `{$column}` = %s WHERE id = %d AND `{$column}` = %s", $to, $id, $from ) );
	}

	private static function undo_moves( $row ) {
		$moved = json_decode( (string) ( $row->moved ?? '' ), true );
		foreach ( array_reverse( is_array( $moved ) ? $moved : array() ) as $m ) {
			self::apply_move( $m['table'], $m['column'], (int) $m['id'], $m['to'], $m['from'] );
		}
	}
}
