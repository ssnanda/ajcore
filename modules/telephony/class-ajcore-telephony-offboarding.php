<?php
/**
 * Telephony offboarding: a case per tenant (optionally per lease) with one action per step.
 *
 * Rules:
 *  - Only the tenant's own active designations are included. Internal and shared resources are never touched, and a
 *    resource also designated to another customer, or flagged in use by an extension (another active lease), is skipped.
 *  - Nothing runs without approval. Scheduled cases run from the daily job on the owner site, after the extension guard
 *    rechecks the lease (renewed / extended / cancelled blocks the run).
 *  - Numbers are kept (hold = retain) unless someone picks another disposition. Release and transfer are manual,
 *    irreversible steps in the Zoom portal; nothing here releases a number through the API.
 *  - Each action says whether it stops service, frees an entitlement for reuse, or reduces the bill. Only a subscription
 *    reduction reduces the bill, and it counts as confirmed only once a later invoice is linked as proof.
 *  - The tenant's Zoom user and unrelated Zoom services are never deleted.
 *
 * Extension filters (AJCore-RA supplies the lease side):
 *  ajcore_telephony_offboarding_candidates ( array $list, int $within_days ) rows: customer_id, customer_name, scope (array),
 *      scope_label, end_date, days_left
 *  ajcore_telephony_offboarding_guard ( true|WP_Error $ok, array $case )
 *  ajcore_telephony_resource_in_use ( false|string $reason, array $resource, array $assignment, array $case )
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Offboarding {

	const OPEN = array( 'draft', 'approved', 'running', 'waiting', 'partial' );

	private static function db() {
		return AJCore_Telephony_Store::db();
	}

	private static function t( $n ) {
		return AJCore_Telephony_Store::t( $n );
	}

	// ── candidates ──────────────────────────────────────────────────────────────

	/** Customers with active designations whose lease ends within $days (or has ended), with open case id if any. */
	public static function candidates( $days = 90 ) {
		$list = apply_filters( 'ajcore_telephony_offboarding_candidates', array(), (int) $days );
		$out  = array();
		foreach ( (array) $list as $c ) {
			if ( empty( $c['customer_id'] ) ) {
				continue;
			}
			$asg = array_values( array_filter( self::customer_assignments( (string) $c['customer_id'] ), array( __CLASS__, 'has_service' ) ) );
			if ( ! $asg ) {
				continue; // no phone number, license or device: nothing to offboard
			}
			$c['services'] = array_map( static function ( $a ) {
				return array( 'resource_id' => $a['resource_id'], 'kind' => $a['kind'], 'name' => $a['name'], 'number' => $a['number'], 'extension' => $a['extension'] );
			}, $asg );
			$c['open_case'] = self::open_case_for( (string) $c['customer_id'], isset( $c['scope'] ) ? (array) $c['scope'] : array() );
			$out[]          = $c;
		}
		return $out;
	}

	/** Active customer designations joined with their resources. */
	public static function customer_assignments( $customer_id ) {
		$db    = self::db();
		$today = AJCore_Telephony_Store::today();
		$rows  = (array) $db->get_results( $db->prepare( 'SELECT a.*, r.kind, r.name, r.number, r.extension, r.external_id, r.status AS resource_status, r.removed_at, r.data AS resource_data FROM `' . self::t( 'assignments' ) . '` a JOIN `' . self::t( 'resources' ) . "` r ON r.id = a.resource_id WHERE a.customer_id = %s AND a.assignee_type = 'customer' AND a.start_date <= %s AND ( a.end_date IS NULL OR a.end_date >= %s ) ORDER BY r.kind, r.name", $customer_id, $today, $today ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( static function ( $r ) {
			$r['id']          = (int) $r['id'];
			$r['resource_id'] = (int) $r['resource_id'];
			$r['scope']       = AJCore_Telephony_Store::unjson( $r['scope'] );
			$r['resource_data'] = AJCore_Telephony_Store::unjson( $r['resource_data'] );
			return $r;
		}, $rows );
	}

	/**
	 * Whether a designated resource still carries phone service worth offboarding: a number, a device, routing, or a
	 * user / common area that has a number or a calling plan. Removed-in-Zoom resources and bare users don't count.
	 */
	public static function has_service( array $a ) {
		if ( ! empty( $a['removed_at'] ) ) {
			return false;
		}
		if ( in_array( $a['kind'], array( 'user', 'common_area' ), true ) ) {
			$d = is_array( $a['resource_data'] ?? null ) ? $a['resource_data'] : array();
			return ! empty( $d['phone_numbers'] ) || ! empty( $d['calling_plans'] ) || '' !== (string) $a['number'];
		}
		return true;
	}

	private static function scope_key( array $scope ) {
		return isset( $scope['key'] ) ? (string) $scope['key'] : '';
	}

	public static function open_case_for( $customer_id, array $scope ) {
		$db   = self::db();
		$rows = (array) $db->get_results( $db->prepare( 'SELECT id, scope FROM `' . self::t( 'offboard_cases' ) . "` WHERE customer_id = %s AND status IN ('draft','approved','running','waiting','partial')", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			if ( self::scope_key( AJCore_Telephony_Store::unjson( $r['scope'] ) ) === self::scope_key( $scope ) ) {
				return (int) $r['id'];
			}
		}
		return 0;
	}

	// ── cases ───────────────────────────────────────────────────────────────────

	/**
	 * New case with generated actions. $in: customer_id, customer_name, scope (array), scope_label, trigger, scheduled_for.
	 * When the case has a scope, only designations with the same scope key or with no scope are included.
	 */
	public static function create_case( array $in ) {
		AJCore_Telephony_Store::ensure_schema();
		$cid = sanitize_text_field( (string) ( isset( $in['customer_id'] ) ? $in['customer_id'] : '' ) );
		if ( '' === $cid ) {
			return new WP_Error( 'tel_case', 'customer_id is required.', array( 'status' => 400 ) );
		}
		$scope = isset( $in['scope'] ) && is_array( $in['scope'] ) ? $in['scope'] : array();
		$open  = self::open_case_for( $cid, $scope );
		if ( $open ) {
			return new WP_Error( 'tel_case_open', 'An open offboarding case already exists (#' . $open . ').', array( 'status' => 409, 'existing_id' => $open ) );
		}
		$asg = array_values( array_filter( self::customer_assignments( $cid ), static function ( $a ) use ( $scope ) {
			$k = self::scope_key( $scope );
			return self::has_service( $a ) && ( '' === $k || '' === self::scope_key( $a['scope'] ) || self::scope_key( $a['scope'] ) === $k );
		} ) );
		if ( ! $asg ) {
			return new WP_Error( 'tel_case_empty', 'This customer has no active telephone services to offboard.', array( 'status' => 400 ) );
		}
		$name = sanitize_text_field( (string) ( isset( $in['customer_name'] ) ? $in['customer_name'] : '' ) );
		if ( '' === $name ) {
			$name = (string) $asg[0]['customer_name'];
		}
		$db  = self::db();
		$now = AJCore_Telephony_Store::now();
		$db->insert(
			self::t( 'offboard_cases' ),
			array(
				'customer_id'   => $cid,
				'customer_name' => $name,
				'scope'         => $scope ? AJCore_Telephony_Store::json( $scope ) : null,
				'scope_label'   => sanitize_text_field( (string) ( isset( $in['scope_label'] ) ? $in['scope_label'] : ( isset( $scope['label'] ) ? $scope['label'] : '' ) ) ),
				'trigger_type'  => 'lease' === ( isset( $in['trigger'] ) ? $in['trigger'] : '' ) ? 'lease' : 'manual',
				'status'        => 'draft',
				'scheduled_for' => isset( $in['scheduled_for'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['scheduled_for'] ) ? $in['scheduled_for'] : null,
				'created_by'    => AJCore_Telephony_Store::user_login(),
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$case_id = (int) $db->insert_id;
		$case    = self::get_case_row( $case_id );
		$sort    = 0;
		$acct    = AJCore_Telephony_Store::zoom_account();
		$book    = $acct ? AJCore_Telephony_Billing::price_book( (int) $acct['id'] ) : array();
		foreach ( $asg as $a ) {
			$r = AJCore_Telephony_Store::resource( $a['resource_id'] );
			if ( ! $r ) {
				continue;
			}
			$skip = self::in_use_reason( $r, $a, $case );
			if ( $skip ) {
				self::add_action( $case_id, $r, $a, 'skip', 'Skipped ' . self::rname( $r ) . ': ' . $skip, array(), 'local', $sort++, array( 'enabled' => 0, 'status' => 'skipped' ) );
				continue;
			}
			foreach ( self::plan_for( $r, $book ) as $p ) {
				self::add_action( $case_id, $r, $a, $p['action'], $p['label'], $p['params'], $p['mode'], $sort++, $p );
			}
		}
		AJCore_Telephony_Store::log_change( $acct ? (int) $acct['id'] : 0, 0, 'offboard_case_create', array( 'case_id' => $case_id, 'customer_id' => $cid ), null, null, 'ok', null );
		return self::get_case( $case_id );
	}

	private static function rname( $r ) {
		return trim( $r['name'] . ( '' !== $r['number'] ? ' ' . $r['number'] : '' ) . ( '' !== $r['extension'] ? ' x' . $r['extension'] : '' ) );
	}

	/** Why a resource must not be offboarded with this case (false = go ahead). */
	private static function in_use_reason( $r, $a, $case ) {
		$db     = self::db();
		$today  = AJCore_Telephony_Store::today();
		$others = (array) $db->get_results( $db->prepare( 'SELECT assignee_type, customer_id, customer_name FROM `' . self::t( 'assignments' ) . '` WHERE resource_id = %d AND id <> %d AND start_date <= %s AND ( end_date IS NULL OR end_date >= %s )', $r['id'], $a['id'], $today, $today ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $others as $o ) {
			if ( 'customer' !== $o['assignee_type'] ) {
				return 'also designated ' . $o['assignee_type'];
			}
			if ( $o['customer_id'] !== $a['customer_id'] ) {
				return 'also assigned to ' . ( $o['customer_name'] ? $o['customer_name'] : $o['customer_id'] );
			}
		}
		$reason = apply_filters( 'ajcore_telephony_resource_in_use', false, $r, $a, $case );
		return $reason ? (string) $reason : false;
	}

	/** Steps for one resource. Each: action, label, params, mode, effects, reversible, enabled, monthly_amount. */
	private static function plan_for( $r, array $book ) {
		$steps = array();
		$name  = self::rname( $r );
		$step  = static function ( $action, $label, $params, $mode, array $effects = array(), $reversible = true, $enabled = 1, $monthly = null ) {
			return array( 'action' => $action, 'label' => $label, 'params' => $params, 'mode' => $mode, 'stops_service' => in_array( 'stops_service', $effects, true ) ? 1 : 0, 'frees_entitlement' => in_array( 'frees_entitlement', $effects, true ) ? 1 : 0, 'reduces_bill' => in_array( 'reduces_bill', $effects, true ) ? 1 : 0, 'reversible' => $reversible ? 1 : 0, 'enabled' => $enabled, 'monthly_amount' => $monthly );
		};
		switch ( $r['kind'] ) {
			case 'user':
				// Routing memberships first, so calls stop reaching the tenant before the line goes.
				foreach ( self::memberships( $r ) as $m ) {
					$steps[] = $step( 'remove_member', 'Remove ' . $r['name'] . ' from ' . $m['label'], array( 'target_resource_id' => $m['resource_id'], 'member_id' => $r['external_id'] ), 'api', array( 'stops_service' ) );
				}
				foreach ( (array) ( isset( $r['data']['phone_numbers'] ) ? $r['data']['phone_numbers'] : array() ) as $n ) {
					if ( empty( $n['id'] ) ) {
						continue;
					}
					$num     = isset( $n['number'] ) ? $n['number'] : $n['id'];
					$steps[] = $step( 'unassign_number', 'Unassign ' . $num . ' from ' . $r['name'], array( 'number_id' => $n['id'], 'number' => $num ), 'api', array( 'stops_service' ) );
					$steps[] = $step( 'number_disposition', 'Keep ' . $num . ' for reuse', array( 'number_external_id' => $n['id'], 'number' => $num, 'disposition' => 'retain' ), 'local' );
				}
				foreach ( (array) ( isset( $r['data']['calling_plans'] ) ? $r['data']['calling_plans'] : array() ) as $p ) {
					if ( ! isset( $p['type'] ) ) {
						continue;
					}
					$pname   = isset( $p['name'] ) ? $p['name'] : 'plan ' . $p['type'];
					$price   = isset( $book[ 'plan:' . $p['type'] ] ) ? round( $book[ 'plan:' . $p['type'] ]['price'], 2 ) : null;
					$steps[] = $step( 'remove_plan', 'Remove ' . $pname . ' from ' . $r['name'] . ' (license back in the pool)', array( 'plan_type' => $p['type'] ), 'api', array( 'stops_service', 'frees_entitlement' ) );
					$steps[] = $step( 'reduce_subscription', 'Lower the ' . $pname . ' quantity by 1 in Zoom billing (only if not reused)', array( 'plan_key' => 'plan:' . $p['type'] ), 'manual', array( 'reduces_bill' ), true, 0, $price );
				}
				$steps[] = $step( 'disable_phone', 'Confirm ' . $r['name'] . ' has no phone access left in the Zoom portal (the Zoom user is not deleted)', array(), 'manual', array( 'stops_service' ), true, 0 );
				break;
			case 'number':
				if ( 'assigned' === $r['status'] ) {
					$steps[] = $step( 'unassign', 'Unassign ' . $name . ' in Zoom', array(), 'api', array( 'stops_service' ) );
				}
				$steps[] = $step( 'number_disposition', 'Keep ' . $name . ' for reuse', array( 'number_external_id' => $r['external_id'], 'number' => $r['number'], 'disposition' => 'retain' ), 'local' );
				break;
			case 'device':
				if ( '' !== $r['parent_ref'] ) {
					$steps[] = $step( 'unassign_extension', 'Unassign ' . $name . ' from its extension', array( 'extension_id' => $r['parent_ref'] ), 'api', array( 'stops_service', 'frees_entitlement' ) );
				}
				$steps[] = $step( 'reclaim', 'Collect ' . $name . ' from the suite', array(), 'manual' );
				break;
			default:
				$steps[] = $step( 'review', 'Review ' . str_replace( '_', ' ', $r['kind'] ) . ' ' . $name . ' in the Zoom portal (shared routing is not changed automatically)', array(), 'manual' );
		}
		return $steps;
	}

	/** Call queues / shared line groups the user is a member of (as of the last sync). */
	private static function memberships( $user ) {
		$db   = self::db();
		$rows = (array) $db->get_results( $db->prepare( 'SELECT id, kind, name, data FROM `' . self::t( 'resources' ) . "` WHERE account_id = %d AND kind IN ('call_queue','shared_line_group') AND removed_at IS NULL", $user['account_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		foreach ( $rows as $q ) {
			$d = AJCore_Telephony_Store::unjson( $q['data'] );
			foreach ( (array) ( isset( $d['members'] ) ? $d['members'] : array() ) as $m ) {
				if ( isset( $m['id'] ) && (string) $m['id'] === (string) $user['external_id'] ) {
					$out[] = array( 'resource_id' => (int) $q['id'], 'label' => ( 'call_queue' === $q['kind'] ? 'call queue ' : 'shared line group ' ) . $q['name'] );
					break;
				}
			}
		}
		return $out;
	}

	private static function add_action( $case_id, $r, $a, $action, $label, $params, $mode, $sort, array $extra = array() ) {
		self::db()->insert(
			self::t( 'offboard_actions' ),
			array(
				'case_id'           => $case_id,
				'resource_id'       => (int) $r['id'],
				'assignment_id'     => (int) $a['id'],
				'action'            => $action,
				'label'             => substr( $label, 0, 255 ),
				'params'            => AJCore_Telephony_Store::json( $params ),
				'mode'              => $mode,
				'reversible'        => isset( $extra['reversible'] ) ? (int) $extra['reversible'] : 1,
				'stops_service'     => isset( $extra['stops_service'] ) ? (int) $extra['stops_service'] : 0,
				'frees_entitlement' => isset( $extra['frees_entitlement'] ) ? (int) $extra['frees_entitlement'] : 0,
				'reduces_bill'      => isset( $extra['reduces_bill'] ) ? (int) $extra['reduces_bill'] : 0,
				'enabled'           => isset( $extra['enabled'] ) ? (int) $extra['enabled'] : 1,
				'status'            => isset( $extra['status'] ) ? $extra['status'] : 'pending',
				'monthly_amount'    => isset( $extra['monthly_amount'] ) ? $extra['monthly_amount'] : null,
				'sort'              => $sort,
			)
		);
	}

	private static function get_case_row( $id ) {
		$db = self::db();
		$c  = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'offboard_cases' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $c ) {
			$c['id']    = (int) $c['id'];
			$c['scope'] = AJCore_Telephony_Store::unjson( $c['scope'] );
		}
		return $c;
	}

	public static function get_case( $id ) {
		$c = self::get_case_row( $id );
		if ( ! $c ) {
			return null;
		}
		$db           = self::db();
		$c['actions'] = array_map( static function ( $a ) {
			foreach ( array( 'id', 'case_id', 'resource_id', 'assignment_id', 'reversible', 'stops_service', 'frees_entitlement', 'reduces_bill', 'enabled', 'sort' ) as $k ) {
				$a[ $k ] = (int) $a[ $k ];
			}
			$a['params']          = AJCore_Telephony_Store::unjson( $a['params'] );
			$a['monthly_amount']  = null === $a['monthly_amount'] ? null : (float) $a['monthly_amount'];
			$a['verified_doc_id'] = null === $a['verified_doc_id'] ? null : (int) $a['verified_doc_id'];
			return $a;
		}, (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . self::t( 'offboard_actions' ) . '` WHERE case_id = %d ORDER BY sort, id', $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $c;
	}

	public static function cases( $status = '' ) {
		$db  = self::db();
		$sql = 'SELECT c.*, (SELECT COUNT(*) FROM `' . self::t( 'offboard_actions' ) . "` a WHERE a.case_id = c.id AND a.enabled = 1 AND a.status IN ('pending','manual_pending','failed')) AS open_actions FROM `" . self::t( 'offboard_cases' ) . '` c';
		if ( 'open' === $status ) {
			$sql .= " WHERE c.status IN ('draft','approved','running','waiting','partial')";
		} elseif ( '' !== $status ) {
			$sql .= $db->prepare( ' WHERE c.status = %s', $status );
		}
		$sql .= ' ORDER BY c.updated_at DESC LIMIT 200';
		return array_map( static function ( $c ) {
			$c['id']           = (int) $c['id'];
			$c['open_actions'] = (int) $c['open_actions'];
			$c['scope']        = AJCore_Telephony_Store::unjson( $c['scope'] );
			return $c;
		}, (array) $db->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function touch( $id, array $row ) {
		$row['updated_at'] = AJCore_Telephony_Store::now();
		self::db()->update( self::t( 'offboard_cases' ), $row, array( 'id' => (int) $id ) );
	}

	/**
	 * Case operations: approve, unapprove, cancel, schedule (scheduled_for), run, and per action: toggle (enabled),
	 * disposition (retain|quarantine|transfer|release, with confirm for release), done, skip, retry, billing
	 * (billing_effective_date, monthly_amount, verified_doc_id).
	 */
	public static function operate( $id, array $in ) {
		$c = self::get_case_row( $id );
		if ( ! $c ) {
			return new WP_Error( 'tel_case', 'Case not found.', array( 'status' => 404 ) );
		}
		$op = isset( $in['op'] ) ? sanitize_key( $in['op'] ) : '';
		switch ( $op ) {
			case 'approve':
				if ( ! in_array( $c['status'], array( 'draft' ), true ) ) {
					return new WP_Error( 'tel_case_state', 'Only a draft can be approved.', array( 'status' => 409 ) );
				}
				self::touch( $id, array( 'status' => 'approved', 'approved_by' => AJCore_Telephony_Store::user_login(), 'approved_at' => AJCore_Telephony_Store::now() ) );
				break;
			case 'unapprove':
				if ( 'approved' === $c['status'] ) {
					self::touch( $id, array( 'status' => 'draft', 'approved_by' => '', 'approved_at' => null ) );
				}
				break;
			case 'cancel':
				self::touch( $id, array( 'status' => 'cancelled', 'last_message' => 'Cancelled by ' . AJCore_Telephony_Store::user_login() ) );
				break;
			case 'schedule':
				$d = isset( $in['scheduled_for'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['scheduled_for'] ) ? $in['scheduled_for'] : null;
				self::touch( $id, array( 'scheduled_for' => $d ) );
				break;
			case 'run':
				if ( ! in_array( $c['status'], array( 'approved', 'waiting', 'partial' ), true ) ) {
					return new WP_Error( 'tel_case_state', 'Approve the case before running it.', array( 'status' => 409 ) );
				}
				return self::run( $id );
			default:
				$r = self::operate_action( $c, $op, $in );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
		}
		return self::get_case( $id );
	}

	private static function operate_action( $c, $op, array $in ) {
		$db  = self::db();
		$aid = isset( $in['action_id'] ) ? (int) $in['action_id'] : 0;
		$a   = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'offboard_actions' ) . '` WHERE id = %d AND case_id = %d', $aid, $c['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $a ) {
			return new WP_Error( 'tel_action', 'Unknown case operation.', array( 'status' => 400 ) );
		}
		$tbl  = self::t( 'offboard_actions' );
		$user = AJCore_Telephony_Store::user_login();
		switch ( $op ) {
			case 'toggle':
				if ( in_array( $a['status'], array( 'done' ), true ) ) {
					return new WP_Error( 'tel_action_done', 'This step is already done.', array( 'status' => 409 ) );
				}
				$db->update( $tbl, array( 'enabled' => empty( $in['enabled'] ) ? 0 : 1, 'status' => empty( $in['enabled'] ) ? 'skipped' : 'pending' ), array( 'id' => $aid ) );
				break;
			case 'disposition':
				$disp  = isset( $in['disposition'] ) ? sanitize_key( $in['disposition'] ) : '';
				$p     = AJCore_Telephony_Store::unjson( $a['params'] );
				$num   = isset( $p['number'] ) ? $p['number'] : '';
				$label = array(
					'retain'     => array( 'Keep ' . $num . ' for reuse', 'local', 1, 0 ),
					'quarantine' => array( 'Quarantine ' . $num . ' (held, not reassigned until released by hand)', 'local', 1, 0 ),
					'transfer'   => array( 'Port out / transfer ' . $num . ' in the Zoom portal (irreversible)', 'manual', 0, 1 ),
					'release'    => array( 'Release ' . $num . ' back to Zoom in the Zoom portal (permanent; the number is lost)', 'manual', 0, 1 ),
				);
				if ( 'number_disposition' !== $a['action'] || ! isset( $label[ $disp ] ) ) {
					return new WP_Error( 'tel_disp', 'Pick retain, quarantine, transfer or release.', array( 'status' => 400 ) );
				}
				if ( in_array( $disp, array( 'transfer', 'release' ), true ) && ( empty( $in['confirm'] ) || (string) $in['confirm'] !== (string) $num ) ) {
					return new WP_Error( 'tel_confirm', 'Type the number to confirm this irreversible step.', array( 'status' => 400 ) );
				}
				$p['disposition'] = $disp;
				$db->update( $tbl, array( 'params' => AJCore_Telephony_Store::json( $p ), 'label' => $label[ $disp ][0], 'mode' => $label[ $disp ][1], 'reversible' => $label[ $disp ][2], 'reduces_bill' => $label[ $disp ][3], 'stops_service' => $label[ $disp ][3], 'status' => 'pending', 'enabled' => 1 ), array( 'id' => $aid ) );
				break;
			case 'done':
				if ( 'manual' !== $a['mode'] && 'failed' !== $a['status'] ) {
					return new WP_Error( 'tel_action_api', 'Only manual or failed steps can be marked done by hand.', array( 'status' => 400 ) );
				}
				$db->update( $tbl, array( 'status' => 'done', 'done_by' => $user, 'done_at' => AJCore_Telephony_Store::now(), 'result_message' => isset( $in['note'] ) ? sanitize_text_field( (string) $in['note'] ) : 'Marked done by hand' ), array( 'id' => $aid ) );
				self::after_manual_done( $a, $in );
				self::settle( (int) $c['id'] );
				break;
			case 'skip':
				$db->update( $tbl, array( 'status' => 'skipped', 'enabled' => 0, 'done_by' => $user, 'done_at' => AJCore_Telephony_Store::now() ), array( 'id' => $aid ) );
				self::settle( (int) $c['id'] );
				break;
			case 'retry':
				if ( 'failed' === $a['status'] ) {
					$db->update( $tbl, array( 'status' => 'pending' ), array( 'id' => $aid ) );
				}
				break;
			case 'billing':
				$u = array();
				if ( array_key_exists( 'billing_effective_date', $in ) ) {
					$u['billing_effective_date'] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['billing_effective_date'] ) ? $in['billing_effective_date'] : null;
				}
				if ( array_key_exists( 'monthly_amount', $in ) ) {
					$u['monthly_amount'] = '' === (string) $in['monthly_amount'] ? null : round( (float) $in['monthly_amount'], 2 );
				}
				if ( array_key_exists( 'verified_doc_id', $in ) ) {
					$u['verified_doc_id'] = $in['verified_doc_id'] ? (int) $in['verified_doc_id'] : null;
				}
				if ( $u ) {
					$db->update( $tbl, $u, array( 'id' => $aid ) );
				}
				break;
			default:
				return new WP_Error( 'tel_op', 'Unknown operation.', array( 'status' => 400 ) );
		}
		return true;
	}

	/** Manual release / transfer done: the number is marked so it is not offered for reuse. */
	private static function after_manual_done( $a, $in ) {
		if ( 'number_disposition' !== $a['action'] ) {
			return;
		}
		$p    = AJCore_Telephony_Store::unjson( $a['params'] );
		$disp = isset( $p['disposition'] ) ? $p['disposition'] : '';
		if ( in_array( $disp, array( 'transfer', 'release' ), true ) ) {
			self::set_number_hold( $a, 'transfer' === $disp ? 'transferred' : 'released', 'Done by hand ' . AJCore_Telephony_Store::today() );
		}
	}

	private static function number_resource( $a ) {
		$p  = AJCore_Telephony_Store::unjson( $a['params'] );
		$r  = AJCore_Telephony_Store::resource( (int) $a['resource_id'] );
		if ( $r && 'number' === $r['kind'] ) {
			return $r;
		}
		if ( $r && ! empty( $p['number_external_id'] ) ) {
			return AJCore_Telephony_Store::resource_by_ext( $r['account_id'], 'number', (string) $p['number_external_id'] );
		}
		return null;
	}

	private static function set_number_hold( $a, $hold, $note ) {
		$n = self::number_resource( $a );
		if ( $n ) {
			self::db()->update( self::t( 'resources' ), array( 'hold' => $hold, 'hold_note' => substr( $note, 0, 255 ) ), array( 'id' => (int) $n['id'] ) );
			AJCore_Telephony_Store::log_change( $n['account_id'], $n['id'], 'number_hold', array( 'hold' => $hold ), array( 'hold' => $n['hold'] ), array( 'hold' => $hold ), 'ok', null );
		}
	}

	/** Execute pending enabled steps in order. Manual steps become manual_pending. */
	public static function run( $id ) {
		$c    = self::get_case_row( $id );
		$acct = AJCore_Telephony_Store::zoom_account();
		if ( ! $acct || ! AJCore_Telephony_Store::is_owner( $acct ) ) {
			return new WP_Error( 'tel_owner', $acct ? 'Offboarding runs on ' . $acct['owner_site'] . '.' : 'No Zoom account connected.', array( 'status' => 409 ) );
		}
		$guard = apply_filters( 'ajcore_telephony_offboarding_guard', true, $c );
		if ( is_wp_error( $guard ) ) {
			self::touch( $id, array( 'status' => 'draft', 'approved_by' => '', 'approved_at' => null, 'last_message' => 'Stopped before running: ' . $guard->get_error_message() ) );
			return new WP_Error( 'tel_guard', $guard->get_error_message(), array( 'status' => 409 ) );
		}
		self::touch( $id, array( 'status' => 'running' ) );
		$db      = self::db();
		$tbl     = self::t( 'offboard_actions' );
		$actions = (array) $db->get_results( $db->prepare( "SELECT * FROM `{$tbl}` WHERE case_id = %d AND enabled = 1 AND status = 'pending' ORDER BY sort, id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$touched = array();
		foreach ( $actions as $a ) {
			$res = self::execute( $acct, $a );
			$db->update( $tbl, array( 'status' => $res[0], 'result_message' => substr( (string) $res[1], 0, 2000 ), 'done_by' => 'done' === $res[0] ? AJCore_Telephony_Store::user_login() : '', 'done_at' => 'done' === $res[0] ? AJCore_Telephony_Store::now() : null ), array( 'id' => (int) $a['id'] ) );
			if ( ! empty( $res[2] ) ) {
				$touched[ $res[2] ] = true;
			}
		}
		// Re-read what changed so the inventory matches Zoom right away.
		foreach ( array_keys( $touched ) as $rid ) {
			self::refresh_resource( (int) $rid );
		}
		return self::settle( $id );
	}

	/** Returns array( status, message, resource_id_to_refresh ). */
	private static function execute( $acct, $a ) {
		$p = AJCore_Telephony_Store::unjson( $a['params'] );
		if ( 'manual' === $a['mode'] ) {
			return array( 'manual_pending', 'Waiting for someone to do this in the Zoom portal and mark it done.', 0 );
		}
		if ( 'number_disposition' === $a['action'] ) {
			$disp = isset( $p['disposition'] ) ? $p['disposition'] : 'retain';
			self::set_number_hold( $a, 'quarantine' === $disp ? 'quarantine' : 'retain', 'Offboarding case #' . $a['case_id'] );
			return array( 'done', 'quarantine' === $disp ? 'Number quarantined.' : 'Number kept for reuse.', 0 );
		}
		if ( 'skip' === $a['action'] ) {
			return array( 'skipped', '', 0 );
		}
		$target = ! empty( $p['target_resource_id'] ) ? AJCore_Telephony_Store::resource( (int) $p['target_resource_id'] ) : AJCore_Telephony_Store::resource( (int) $a['resource_id'] );
		if ( ! $target ) {
			return array( 'failed', 'Resource no longer exists locally.', 0 );
		}
		return self::zoom_action( $acct, $target, $a['action'], $p, 'offboard:' . $a['case_id'] );
	}

	/** Run one catalog action against Zoom with audit. Returns array( done|failed, message, resource_id ). */
	public static function zoom_action( $acct, $resource, $action, array $params, $context = 'manual' ) {
		$def = AJCore_Telephony_Zoom::action_def( $resource['kind'], $action );
		if ( ! $def ) {
			return array( 'failed', 'Action ' . $action . ' is not supported for ' . $resource['kind'] . '.', 0 );
		}
		if ( 'manual' === $def['mode'] ) {
			return array( 'failed', 'This is a Zoom portal step; mark it done by hand.', 0 );
		}
		if ( ! AJCore_Telephony_Zoom::can( $acct, $def['cap'] ) ) {
			return array( 'failed', 'Not available for this Zoom account (' . $def['cap'] . ').', 0 );
		}
		$req = AJCore_Telephony_Zoom::build( $resource, $action, $params );
		if ( is_wp_error( $req ) ) {
			return array( 'failed', $req->get_error_message(), 0 );
		}
		list( $method, $path, $body ) = $req;
		$r  = AJCore_Telephony_Zoom::call( $method, $path, $body );
		$ok = '' === $r['error'];
		AJCore_Telephony_Store::log_change( $resource['account_id'], $resource['id'], $context . ':' . $action, array( 'method' => $method, 'path' => $path, 'body' => $body ), $resource['data'], null, $ok ? 'ok' : 'failed', array( 'status' => $r['status'], 'body' => $r['body'], 'error' => $r['error'] ) );
		return array( $ok ? 'done' : 'failed', $ok ? 'Zoom accepted the change (HTTP ' . $r['status'] . ').' : 'Zoom refused: ' . $r['error'], $resource['id'] );
	}

	/** Re-read one resource from Zoom and store it (no-op if Zoom does not return it). */
	public static function refresh_resource( $id ) {
		$r = AJCore_Telephony_Store::resource( $id );
		if ( ! $r ) {
			return null;
		}
		$live = AJCore_Telephony_Zoom::fetch_one( $r );
		if ( ! is_array( $live ) ) {
			return $r;
		}
		$db  = self::db();
		$row = array( 'data' => wp_json_encode( array_merge( $r['data'], $live ) ), 'last_seen' => AJCore_Telephony_Store::now(), 'changed_at' => AJCore_Telephony_Store::now() );
		if ( 'number' === $r['kind'] ) {
			$row['status']     = ! empty( $live['assignee']['id'] ) ? 'assigned' : 'unassigned';
			$row['parent_ref'] = isset( $live['assignee']['id'] ) ? (string) $live['assignee']['id'] : '';
		} elseif ( isset( $live['status'] ) && is_scalar( $live['status'] ) ) {
			$row['status'] = (string) $live['status'];
		}
		if ( isset( $live['extension_number'] ) ) {
			$row['extension'] = (string) $live['extension_number'];
		}
		$db->update( self::t( 'resources' ), $row, array( 'id' => (int) $id ) );
		return AJCore_Telephony_Store::resource( $id );
	}

	/** Recompute case status; when nothing is left, end the tenant's designations covered by the case. */
	private static function settle( $id ) {
		$db   = self::db();
		$tbl  = self::t( 'offboard_actions' );
		$rows = (array) $db->get_results( $db->prepare( "SELECT action, status, assignment_id, enabled FROM `{$tbl}` WHERE case_id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$cnt  = array( 'failed' => 0, 'manual_pending' => 0, 'pending' => 0, 'done' => 0 );
		foreach ( $rows as $r ) {
			if ( ! (int) $r['enabled'] ) {
				continue;
			}
			if ( isset( $cnt[ $r['status'] ] ) ) {
				$cnt[ $r['status'] ]++;
			}
		}
		if ( $cnt['failed'] ) {
			$status = 'partial';
		} elseif ( $cnt['manual_pending'] || $cnt['pending'] ) {
			$status = $cnt['done'] || $cnt['manual_pending'] ? 'waiting' : 'approved';
		} else {
			$status = 'completed';
		}
		$msg = sprintf( '%d done, %d failed, %d waiting on manual steps, %d not run.', $cnt['done'], $cnt['failed'], $cnt['manual_pending'], $cnt['pending'] );
		self::touch( $id, array( 'status' => $status, 'last_message' => $msg ) );
		if ( 'completed' === $status ) {
			// End a designation only when at least one of its steps was done and none was skipped as still in use.
			$done = array();
			$keep = array();
			foreach ( $rows as $r ) {
				$aid = (int) $r['assignment_id'];
				if ( 'skip' === $r['action'] ) {
					$keep[ $aid ] = true;
				} elseif ( 'done' === $r['status'] ) {
					$done[ $aid ] = true;
				}
			}
			foreach ( array_keys( $done ) as $aid ) {
				if ( $aid && empty( $keep[ $aid ] ) ) {
					$db->query( $db->prepare( 'UPDATE `' . self::t( 'assignments' ) . '` SET end_date = %s WHERE id = %d AND ( end_date IS NULL OR end_date > %s )', AJCore_Telephony_Store::today(), $aid, AJCore_Telephony_Store::today() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				}
			}
		}
		return self::get_case( $id );
	}

	// ── daily job ───────────────────────────────────────────────────────────────

	public static function daily() {
		$s = AJCore_Telephony_Store::settings();
		// 1. Approved cases whose date has come.
		$db  = self::db();
		$due = (array) $db->get_col( $db->prepare( 'SELECT id FROM `' . self::t( 'offboard_cases' ) . "` WHERE status = 'approved' AND scheduled_for IS NOT NULL AND scheduled_for <= %s", AJCore_Telephony_Store::today() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $due as $cid ) {
			self::run( (int) $cid );
		}
		$days       = AJCore_Telephony_Store::reminder_days();
		$window     = max( 90, $days ? max( $days ) : 0 );
		$candidates = self::candidates( $window );
		// 2. Lease trigger: a draft case (needs approval) once the lease has ended.
		if ( ! empty( $s['lease_trigger'] ) ) {
			foreach ( $candidates as $c ) {
				if ( $c['open_case'] || null === $c['days_left'] || (int) $c['days_left'] > 0 ) {
					continue;
				}
				$when = gmdate( 'Y-m-d', strtotime( (string) $c['end_date'] . ' +' . (int) $s['lease_trigger_days'] . ' days' ) );
				self::create_case( array( 'customer_id' => $c['customer_id'], 'customer_name' => $c['customer_name'], 'scope' => isset( $c['scope'] ) ? $c['scope'] : array(), 'scope_label' => isset( $c['scope_label'] ) ? $c['scope_label'] : '', 'trigger' => 'lease', 'scheduled_for' => $when ) );
			}
		}
		// 3. Reminders, once per customer + lease + threshold.
		$lines = array();
		foreach ( $candidates as $c ) {
			if ( null === $c['days_left'] ) {
				continue;
			}
			$hit = null;
			foreach ( $days as $d ) {
				if ( (int) $c['days_left'] <= $d ) {
					$hit = $d;
				}
			}
			if ( (int) $c['days_left'] < 0 ) {
				$hit = 0;
			}
			if ( null === $hit ) {
				continue;
			}
			$key = 'lease|' . $c['customer_id'] . '|' . self::scope_key( isset( $c['scope'] ) ? (array) $c['scope'] : array() ) . '|' . $hit;
			if ( false === $db->insert( self::t( 'notices' ), array( 'notice_key' => substr( $key, 0, 191 ), 'sent_at' => AJCore_Telephony_Store::now() ) ) ) {
				continue; // already sent
			}
			$lines[] = sprintf( '%s (%s): lease %s %s, %d service(s)%s', $c['customer_name'], isset( $c['scope_label'] ) ? $c['scope_label'] : '', (int) $c['days_left'] < 0 ? 'ended' : 'ends', $c['end_date'], count( $c['services'] ), $c['open_case'] ? ', case #' . $c['open_case'] : ', no case yet' );
		}
		if ( $lines ) {
			$to = '' !== $s['reminder_email'] ? $s['reminder_email'] : get_option( 'admin_email' );
			wp_mail( $to, 'Telephony: leases ending with active phone services', "These tenants have telephone services and a lease that is ending or has ended:\n\n" . implode( "\n", $lines ) . "\n\nOpen AJOps, Telephony, Offboarding." );
		}
	}
}
