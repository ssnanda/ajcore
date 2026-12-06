<?php
/**
 * Telephony sync: Zoom -> aj_tel_resources (hourly job + Sync now).
 *
 * Only the owner site (the one holding the credentials) syncs. A lock row in the shared DB stops two runs at once.
 * Each kind is fetched in full; a resource missing from a complete fetch gets removed_at (never deleted). A kind whose
 * fetch failed keeps its rows untouched. Calling-plan counts update the purchased quantity of the matching subscription.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Sync {

	const CRON       = 'ajcore_telephony_sync';
	const DAILY_CRON = 'ajcore_telephony_daily';

	/** kind => probe capability, list path, response key(s). */
	public static function kinds() {
		return array(
			'site'              => array( 'site', 'phone_sites', '/phone/sites', array( 'sites' ) ),
			'calling_plan'      => array( 'calling_plan', 'calling_plans', '/phone/calling_plans', array( 'calling_plans' ) ),
			'user'              => array( 'user', 'phone_users', '/phone/users', array( 'users' ) ),
			'number'            => array( 'number', 'phone_numbers', '/phone/numbers?type=all', array( 'phone_numbers' ) ),
			'device_a'          => array( 'device', 'devices', '/phone/devices?type=assigned', array( 'devices' ) ),
			'device_u'          => array( 'device', 'devices', '/phone/devices?type=unassigned', array( 'devices' ) ),
			'common_area'       => array( 'common_area', 'common_areas', '/phone/common_areas', array( 'common_areas' ) ),
			'call_queue'        => array( 'call_queue', 'call_queues', '/phone/call_queues', array( 'call_queues' ) ),
			'auto_receptionist' => array( 'auto_receptionist', 'auto_receptionists', '/phone/auto_receptionists', array( 'auto_receptionists' ) ),
			'shared_line_group' => array( 'shared_line_group', 'shared_line_groups', '/phone/shared_line_groups', array( 'shared_line_groups' ) ),
			'provision_template'=> array( 'provision_template', 'provision_templates', '/phone/provision_templates', array( 'provision_templates', 'templates' ) ),
			'setting_template'  => array( 'setting_template', 'setting_templates', '/phone/setting_templates', array( 'templates', 'setting_templates' ) ),
		);
	}

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( self::DAILY_CRON, array( __CLASS__, 'daily' ) );
		add_action( 'init', static function () {
			if ( ! AJCore_Telephony_Store::enabled() ) {
				return;
			}
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + 900, 'hourly', self::CRON );
			}
			if ( ! wp_next_scheduled( self::DAILY_CRON ) ) {
				wp_schedule_event( time() + 1800, 'daily', self::DAILY_CRON );
			}
		} );
	}

	public static function cron() {
		$s = AJCore_Telephony_Store::settings();
		if ( empty( $s['enabled'] ) || empty( $s['sync_enabled'] ) || ! AJCore_Telephony_Zoom::configured() ) {
			return;
		}
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( $acct && AJCore_Telephony_Store::is_owner( $acct ) ) {
			self::run( (int) $acct['id'], 'cron' );
		}
	}

	/** Daily: scheduled offboarding cases, lease-triggered drafts, reminders. */
	public static function daily() {
		if ( ! AJCore_Telephony_Store::enabled() ) {
			return;
		}
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( $acct && ! AJCore_Telephony_Store::is_owner( $acct ) ) {
			return;
		}
		AJCore_Telephony_Offboarding::daily();
	}

	/**
	 * Create or update the Zoom account row for this site's credentials, then probe it.
	 * Returns the account row or WP_Error.
	 */
	public static function connect() {
		AJCore_Telephony_Store::ensure_schema();
		$token = AJCore_Telephony_Zoom::token( true );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$s    = AJCore_Telephony_Store::settings();
		$db   = AJCore_Telephony_Store::db();
		$tbl  = AJCore_Telephony_Store::t( 'accounts' );
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( $acct && ! AJCore_Telephony_Store::is_owner( $acct ) ) {
			return new WP_Error( 'tel_owner', 'This Zoom account is managed from ' . $acct['owner_site'] . '. Connect it there.' );
		}
		$probe    = AJCore_Telephony_Zoom::probe( $acct ? AJCore_Telephony_Store::unjson( $acct['capabilities'] ) : array() );
		$identity = isset( $probe['users_me']['identity'] ) ? $probe['users_me']['identity'] : array();
		$identity['scopes'] = (string) get_option( 'ajcore_tel_zoom_scopes', '' );
		$row = array(
			'label'        => ! empty( $identity['email'] ) ? 'Zoom: ' . $identity['email'] : 'Zoom ' . $s['zoom_account_id'],
			'external_id'  => $s['zoom_account_id'],
			'owner_site'   => AJCore_Telephony_Store::site(),
			'status'       => ! empty( $probe['phone_users']['ok'] ) ? 'connected' : 'limited',
			'identity'     => AJCore_Telephony_Store::json( $identity ),
			'capabilities' => AJCore_Telephony_Store::json( $probe ),
			'probed_at'    => AJCore_Telephony_Store::now(),
			'last_error'   => null,
		);
		if ( $acct ) {
			$db->update( $tbl, $row, array( 'id' => (int) $acct['id'] ) );
			$id = (int) $acct['id'];
		} else {
			$row['provider']   = 'zoom';
			$row['created_at'] = AJCore_Telephony_Store::now();
			$db->insert( $tbl, $row );
			$id = (int) $db->insert_id;
		}
		return AJCore_Telephony_Store::account( $id );
	}

	private static function lock( $account_id ) {
		$db  = AJCore_Telephony_Store::db();
		$now = AJCore_Telephony_Store::now();
		$n   = $db->query( $db->prepare( 'UPDATE `' . AJCore_Telephony_Store::t( 'accounts' ) . '` SET lock_until = %s, lock_owner = %s WHERE id = %d AND ( lock_until IS NULL OR lock_until < %s )', gmdate( 'Y-m-d H:i:s', time() + 20 * MINUTE_IN_SECONDS ), AJCore_Telephony_Store::site(), $account_id, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return 1 === (int) $n;
	}

	private static function unlock( $account_id ) {
		AJCore_Telephony_Store::db()->update( AJCore_Telephony_Store::t( 'accounts' ), array( 'lock_until' => null, 'lock_owner' => '' ), array( 'id' => (int) $account_id ) );
	}

	/** Full sync. Returns the run row (array) or WP_Error. */
	public static function run( $account_id, $trigger = 'manual' ) {
		AJCore_Telephony_Store::ensure_schema();
		$acct = AJCore_Telephony_Store::account( $account_id );
		if ( ! $acct ) {
			return new WP_Error( 'tel_account', 'No Zoom account connected.' );
		}
		if ( ! AJCore_Telephony_Store::is_owner( $acct ) ) {
			return new WP_Error( 'tel_owner', 'Sync runs on ' . $acct['owner_site'] . '.' );
		}
		if ( ! self::lock( $account_id ) ) {
			return new WP_Error( 'tel_locked', 'A sync is already running.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$db  = AJCore_Telephony_Store::db();
		$now = AJCore_Telephony_Store::now();
		$db->insert( AJCore_Telephony_Store::t( 'sync_runs' ), array( 'account_id' => $account_id, 'site' => AJCore_Telephony_Store::site(), 'trigger_type' => $trigger, 'started_at' => $now ) );
		$run_id = (int) $db->insert_id;
		$counts = array();
		$errors = array();
		try {
			// Re-probe each run so capability changes in Zoom show up without reconnecting.
			$probe = AJCore_Telephony_Zoom::probe( AJCore_Telephony_Store::unjson( $acct['capabilities'] ) );
			$db->update( AJCore_Telephony_Store::t( 'accounts' ), array( 'capabilities' => AJCore_Telephony_Store::json( $probe ), 'probed_at' => $now ), array( 'id' => $account_id ) );
			$acct['capabilities'] = AJCore_Telephony_Store::json( $probe );

			self::fetch_kinds( $acct, null, $counts, $errors, $now );
			$usage = self::usage_summary( $acct );
			if ( $usage ) {
				$identity          = AJCore_Telephony_Store::unjson( $acct['identity'] );
				$identity['usage'] = $usage;
				$db->update( AJCore_Telephony_Store::t( 'accounts' ), array( 'identity' => AJCore_Telephony_Store::json( $identity ) ), array( 'id' => $account_id ) );
			}
			$billing = AJCore_Telephony_Billing::sync_billing_api( $acct );
			if ( $billing ) {
				$counts['billing'] = $billing;
			}
		} catch ( \Throwable $e ) {
			$errors[] = $e->getMessage();
		}
		$status = $errors ? ( $counts ? 'partial' : 'failed' ) : 'ok';
		$db->update( AJCore_Telephony_Store::t( 'sync_runs' ), array( 'finished_at' => AJCore_Telephony_Store::now(), 'status' => $status, 'counts' => AJCore_Telephony_Store::json( $counts ), 'errors' => $errors ? AJCore_Telephony_Store::json( $errors ) : null ), array( 'id' => $run_id ) );
		$upd = array( 'last_sync_at' => AJCore_Telephony_Store::now(), 'last_error' => $errors ? implode( "\n", array_slice( $errors, 0, 5 ) ) : null );
		if ( 'failed' !== $status ) {
			$upd['last_success_at'] = AJCore_Telephony_Store::now();
		}
		$db->update( AJCore_Telephony_Store::t( 'accounts' ), $upd, array( 'id' => $account_id ) );
		self::unlock( $account_id );
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'sync_runs' ) . '` WHERE id = %d', $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Fetch the given sync keys (null = all) and upsert; a kind fetched completely marks missing rows removed.
	 */
	private static function fetch_kinds( $acct, $only, array &$counts, array &$errors, $now ) {
		$seen = array(); // kind => [external ids] for kinds fetched completely
		foreach ( self::kinds() as $key => $def ) {
			if ( null !== $only && ! in_array( $key, $only, true ) ) {
				continue;
			}
			list( $kind, $cap, $path, $keys ) = $def;
			if ( ! AJCore_Telephony_Zoom::can( $acct, $cap ) ) {
				continue;
			}
			$items = null;
			$err   = '';
			foreach ( $keys as $k ) {
				$r = AJCore_Telephony_Zoom::list_all( $path, $k );
				if ( '' !== $r['error'] ) {
					$err = $r['error'];
					break;
				}
				if ( $r['items'] || $k === end( $keys ) ) {
					$items = $r['items'];
					break;
				}
			}
			if ( null === $items ) {
				$errors[] = $key . ': ' . $err;
				$seen[ $kind ] = false; // incomplete: do not mark anything removed
				continue;
			}
			if ( ! isset( $seen[ $kind ] ) ) {
				$seen[ $kind ] = array();
			}
			foreach ( $items as $item ) {
				$item = self::enrich( $kind, $item, $errors );
				$norm = self::normalize( $kind, $item );
				if ( '' === $norm['external_id'] ) {
					continue;
				}
				$res = self::upsert( (int) $acct['id'], $kind, $norm, $item, $now );
				$counts[ $kind ][ $res ] = ( isset( $counts[ $kind ][ $res ] ) ? $counts[ $kind ][ $res ] : 0 ) + 1;
				if ( false !== $seen[ $kind ] ) {
					$seen[ $kind ][] = $norm['external_id'];
				}
			}
			if ( 'calling_plan' === $kind ) {
				AJCore_Telephony_Billing::sync_plans_to_subscriptions( (int) $acct['id'], $items );
			}
		}
		foreach ( $seen as $kind => $ids ) {
			if ( false === $ids ) {
				continue;
			}
			$removed = self::mark_removed( (int) $acct['id'], $kind, $ids, $now );
			if ( $removed ) {
				$counts[ $kind ]['removed'] = $removed;
			}
		}
	}

	/**
	 * Re-read devices only (online/offline changes often). Owner site only; no lock, since it touches device rows alone.
	 * Returns counts, or WP_Error.
	 */
	public static function refresh_devices() {
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( ! $acct || ! AJCore_Telephony_Store::is_owner( $acct ) ) {
			return new WP_Error( 'tel_owner', 'Devices are refreshed on the site that holds the Zoom credentials.' );
		}
		$counts = array();
		$errors = array();
		self::fetch_kinds( $acct, array( 'device_a', 'device_u' ), $counts, $errors, AJCore_Telephony_Store::now() );
		return $errors ? new WP_Error( 'tel_sync', implode( '; ', $errors ) ) : $counts;
	}

	/** Membership lists are separate calls in Zoom; fold them into the item so routing and offboarding can see them. */
	private static function enrich( $kind, $item, &$errors ) {
		if ( empty( $item['id'] ) ) {
			return $item;
		}
		$id = rawurlencode( (string) $item['id'] );
		if ( 'call_queue' === $kind ) {
			$r = AJCore_Telephony_Zoom::list_all( "/phone/call_queues/{$id}/members", 'call_queue_members', 5 );
			if ( '' === $r['error'] ) {
				$item['members'] = $r['items'];
			} else {
				$errors[] = 'call_queue members ' . $item['id'] . ': ' . $r['error'];
			}
		} elseif ( 'shared_line_group' === $kind ) {
			$r = AJCore_Telephony_Zoom::call( 'GET', "/phone/shared_line_groups/{$id}" );
			if ( '' === $r['error'] && isset( $r['body']['members'] ) ) {
				$m               = (array) $r['body']['members'];
				$item['members'] = array_merge( isset( $m['users'] ) ? (array) $m['users'] : array(), isset( $m['common_areas'] ) ? (array) $m['common_areas'] : array() );
			}
		}
		return $item;
	}

	private static function normalize( $kind, array $i ) {
		$g = static function ( $k, $d = '' ) use ( $i ) {
			return isset( $i[ $k ] ) && is_scalar( $i[ $k ] ) ? (string) $i[ $k ] : $d;
		};
		$site   = isset( $i['site']['name'] ) ? (string) $i['site']['name'] : '';
		$first_number = '';
		if ( ! empty( $i['phone_numbers'] ) && is_array( $i['phone_numbers'] ) ) {
			$f            = reset( $i['phone_numbers'] );
			$first_number = is_array( $f ) ? (string) ( isset( $f['number'] ) ? $f['number'] : '' ) : (string) $f;
		}
		$n = array(
			'external_id' => $g( 'id' ),
			'name'        => $g( 'name', $g( 'display_name' ) ),
			'number'      => $first_number,
			'extension'   => $g( 'extension_number' ),
			'email'       => $g( 'email' ),
			'status'      => $g( 'status' ),
			'site_name'   => $site,
			'parent_ref'  => '',
		);
		switch ( $kind ) {
			case 'number':
				$n['number']     = $g( 'number' );
				$n['name']       = $g( 'display_name', $g( 'number' ) );
				$n['status']     = ! empty( $i['assignee']['id'] ) ? 'assigned' : 'unassigned';
				$n['parent_ref'] = isset( $i['assignee']['id'] ) ? (string) $i['assignee']['id'] : '';
				$n['extension']  = isset( $i['assignee']['extension_number'] ) ? (string) $i['assignee']['extension_number'] : '';
				break;
			case 'calling_plan':
				$n['external_id'] = $g( 'type' );
				$n['name']        = $g( 'name', 'Plan ' . $g( 'type' ) );
				$n['status']      = 'subscribed';
				break;
			case 'device':
				$n['name']       = $g( 'display_name', $g( 'mac_address' ) );
				$n['number']     = $g( 'mac_address' );
				$a               = isset( $i['assignee'] ) ? (array) $i['assignee'] : ( ! empty( $i['assignees'][0] ) ? (array) $i['assignees'][0] : array() );
				$n['extension']  = isset( $a['extension_number'] ) ? (string) $a['extension_number'] : '';
				$n['parent_ref'] = isset( $a['id'] ) ? (string) $a['id'] : ( isset( $a['extension_id'] ) ? (string) $a['extension_id'] : '' );
				break;
			case 'user':
				$n['name'] = $g( 'name', trim( $g( 'first_name' ) . ' ' . $g( 'last_name' ) ) );
				break;
		}
		return $n;
	}

	/** Insert or update; returns new | changed | same. */
	private static function upsert( $account_id, $kind, array $n, array $raw, $now ) {
		$db   = AJCore_Telephony_Store::db();
		$tbl  = AJCore_Telephony_Store::t( 'resources' );
		$hash = sha1( wp_json_encode( $raw ) );
		$cur  = $db->get_row( $db->prepare( "SELECT id, hash, removed_at FROM `{$tbl}` WHERE account_id = %d AND kind = %s AND external_id = %s", $account_id, $kind, $n['external_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$row  = array_merge( $n, array( 'data' => wp_json_encode( $raw ), 'hash' => $hash, 'last_seen' => $now, 'removed_at' => null ) );
		foreach ( array( 'name', 'email', 'site_name', 'parent_ref' ) as $k ) {
			$row[ $k ] = substr( (string) $row[ $k ], 0, 191 );
		}
		if ( ! $cur ) {
			$row['account_id'] = $account_id;
			$row['kind']       = $kind;
			$row['first_seen'] = $now;
			$row['changed_at'] = $now;
			$db->insert( $tbl, $row );
			return 'new';
		}
		$changed = $cur['hash'] !== $hash || null !== $cur['removed_at'];
		if ( $changed ) {
			$row['changed_at'] = $now;
		}
		$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
		return $changed ? 'changed' : 'same';
	}

	private static function mark_removed( $account_id, $kind, array $ids, $now ) {
		$db   = AJCore_Telephony_Store::db();
		$tbl  = AJCore_Telephony_Store::t( 'resources' );
		$rows = $db->get_results( $db->prepare( "SELECT id, external_id FROM `{$tbl}` WHERE account_id = %d AND kind = %s AND removed_at IS NULL", $account_id, $kind ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$keep = array_flip( $ids );
		$n    = 0;
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $keep[ $r['external_id'] ] ) ) {
				$db->update( $tbl, array( 'removed_at' => $now, 'changed_at' => $now ), array( 'id' => (int) $r['id'] ) );
				$n++;
			}
		}
		return $n;
	}

	/** Last 30 days of calls: totals by direction, international and duration. Null when no call history access. */
	private static function usage_summary( $acct ) {
		$path = AJCore_Telephony_Zoom::can( $acct, 'call_history' ) ? '/phone/call_history' : ( AJCore_Telephony_Zoom::can( $acct, 'call_logs' ) ? '/phone/call_logs' : '' );
		if ( '' === $path ) {
			return null;
		}
		$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		$to   = gmdate( 'Y-m-d' );
		$r    = AJCore_Telephony_Zoom::list_all( $path . '?from=' . $from . '&to=' . $to, 'call_logs', 20 );
		if ( '' !== $r['error'] && ! $r['items'] ) {
			$r = AJCore_Telephony_Zoom::list_all( $path . '?from=' . $from . '&to=' . $to, 'call_history', 20 );
		}
		$sum = array( 'from' => $from, 'to' => $to, 'calls' => 0, 'inbound' => 0, 'outbound' => 0, 'international' => 0, 'minutes' => 0, 'charge' => 0.0, 'truncated' => count( $r['items'] ) >= 2000 );
		foreach ( $r['items'] as $c ) {
			$sum['calls']++;
			$dir = isset( $c['direction'] ) ? strtolower( (string) $c['direction'] ) : '';
			if ( 'inbound' === $dir ) {
				$sum['inbound']++;
			} elseif ( 'outbound' === $dir ) {
				$sum['outbound']++;
			}
			$type = strtolower( (string) ( isset( $c['call_type'] ) ? $c['call_type'] : ( isset( $c['international'] ) && $c['international'] ? 'international' : '' ) ) );
			if ( false !== strpos( $type, 'international' ) ) {
				$sum['international']++;
			}
			$sum['minutes'] += (int) ceil( (int) ( isset( $c['duration'] ) ? $c['duration'] : 0 ) / 60 );
			if ( isset( $c['charge'] ) && is_numeric( preg_replace( '/[^\d.]/', '', (string) $c['charge'] ) ) ) {
				$sum['charge'] += (float) preg_replace( '/[^\d.]/', '', (string) $c['charge'] );
			}
		}
		$sum['charge'] = round( $sum['charge'], 2 );
		return $sum;
	}
}
