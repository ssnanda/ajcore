<?php
/**
 * WP-Cron run tracker + job removal for Settings → System → Scheduled Jobs.
 *
 * WordPress keeps no record of cron runs. During a cron request (wp-cron.php or server cron) this
 * wraps every due job with a first and a last callback, so each run's start, end and outcome land
 * in one non-autoloaded option:
 *   ok         = finished
 *   no_handler = fired but nothing on the site handles it (orphan)
 *   failed     = the PHP process hit a fatal error / timeout while the job ran (shutdown handler)
 *   running    = started, never finished; if old, the process was killed (host limit, SIGKILL)
 *
 * @package AJCore
 */

defined( 'ABSPATH' ) || exit;

class AJCore_Cron_Monitor {

	const OPTION        = 'ajcore_cron_runs';
	const SINCE_OPTION  = 'ajcore_cron_runs_since';
	const STUCK_SECONDS = 1800; // "running" longer than this = never finished
	const KEEP_DAYS     = 30;   // forget hooks with no activity for this long

	/** Hooks currently running in this process: hook => start time. */
	private static $current = array();
	private static $attached = array();

	public static function init() {
		add_action( 'admin_post_ajcore_cron_remove', array( __CLASS__, 'handle_remove' ) );
		if ( ! wp_doing_cron() ) {
			return;
		}
		if ( ! get_option( self::SINCE_OPTION ) ) {
			update_option( self::SINCE_OPTION, time(), false );
		}
		// wp-cron.php fires due jobs after wp_loaded, so every plugin's handler is attached by then.
		add_action( 'wp_loaded', array( __CLASS__, 'attach' ), PHP_INT_MAX );
		register_shutdown_function( array( __CLASS__, 'shutdown' ) );
	}

	public static function attach() {
		$crons = function_exists( '_get_cron_array' ) ? (array) _get_cron_array() : array();
		$now   = microtime( true );
		foreach ( $crons as $timestamp => $hooks ) {
			if ( $timestamp > $now ) {
				break; // sorted by time
			}
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				$hook = (string) $hook;
				if ( isset( self::$attached[ $hook ] ) ) {
					continue;
				}
				$handled                 = (bool) has_action( $hook );
				self::$attached[ $hook ] = true;
				add_action(
					$hook,
					static function () use ( $hook ) {
						AJCore_Cron_Monitor::start( $hook );
					},
					PHP_INT_MIN,
					0
				);
				add_action(
					$hook,
					static function () use ( $hook, $handled ) {
						AJCore_Cron_Monitor::finish( $hook, $handled ? 'ok' : 'no_handler' );
					},
					PHP_INT_MAX,
					0
				);
			}
		}
	}

	public static function start( $hook ) {
		self::$current[ $hook ] = microtime( true );
		self::write( $hook, array( 'start' => time(), 'end' => 0, 'status' => 'running', 'error' => '' ) );
	}

	public static function finish( $hook, $status ) {
		$started = isset( self::$current[ $hook ] ) ? self::$current[ $hook ] : microtime( true );
		unset( self::$current[ $hook ] );
		self::write( $hook, array( 'end' => time(), 'secs' => round( microtime( true ) - $started, 2 ), 'status' => $status, 'error' => '' ), $status );
	}

	/** A job still open when PHP shuts down crashed (fatal error or max_execution_time). */
	public static function shutdown() {
		if ( empty( self::$current ) ) {
			return;
		}
		$err = error_get_last();
		$msg = $err && in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true )
			? wp_strip_all_tags( $err['message'] ) . ' (' . basename( (string) $err['file'] ) . ':' . (int) $err['line'] . ')'
			: 'Process ended before the job finished.';
		foreach ( self::$current as $hook => $started ) {
			self::write( $hook, array( 'end' => time(), 'secs' => round( microtime( true ) - $started, 2 ), 'status' => 'failed', 'error' => mb_substr( $msg, 0, 300 ) ), 'failed' );
		}
		self::$current = array();
	}

	private static function write( $hook, array $data, $count_as = '' ) {
		wp_cache_delete( self::OPTION, 'options' ); // another cron process may have written since
		$runs = get_option( self::OPTION, array() );
		$runs = is_array( $runs ) ? $runs : array();
		$row  = isset( $runs[ $hook ] ) && is_array( $runs[ $hook ] ) ? $runs[ $hook ] : array( 'ok' => 0, 'failed' => 0, 'no_handler' => 0 );
		$row  = array_merge( $row, $data );
		if ( '' !== $count_as ) {
			$row[ $count_as ] = ( isset( $row[ $count_as ] ) ? (int) $row[ $count_as ] : 0 ) + 1;
		}
		$runs[ $hook ] = $row;
		$cutoff        = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		foreach ( $runs as $h => $r ) {
			if ( max( (int) ( $r['start'] ?? 0 ), (int) ( $r['end'] ?? 0 ) ) < $cutoff ) {
				unset( $runs[ $h ] );
			}
		}
		update_option( self::OPTION, $runs, false );
	}

	/** hook => last run record (start, end, secs, status, error, ok/failed/no_handler counts). */
	public static function get_runs() {
		$runs = get_option( self::OPTION, array() );
		return is_array( $runs ) ? $runs : array();
	}

	public static function tracking_since() {
		return (int) get_option( self::SINCE_OPTION, 0 );
	}

	/** Effective status: a 'running' record older than STUCK_SECONDS never finished. */
	public static function status_of( $run ) {
		if ( empty( $run ) ) {
			return '';
		}
		$status = (string) ( $run['status'] ?? '' );
		if ( 'running' === $status && time() - (int) ( $run['start'] ?? 0 ) > self::STUCK_SECONDS ) {
			return 'stuck';
		}
		return $status;
	}

	public static function remove_url( $hook, $timestamp, $args ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'ajcore_cron_remove',
					'hook'   => urlencode( $hook ),
					'ts'     => (int) $timestamp,
					'args'   => urlencode( wp_json_encode( (array) $args ) ),
				),
				admin_url( 'admin-post.php' )
			),
			'ajcore_cron_remove_' . $hook . '_' . (int) $timestamp
		);
	}

	/** Unschedule one event (hook + time + args) and drop its run record. */
	public static function handle_remove() {
		$hook = isset( $_GET['hook'] ) ? sanitize_text_field( wp_unslash( $_GET['hook'] ) ) : '';
		$ts   = isset( $_GET['ts'] ) ? absint( $_GET['ts'] ) : 0;
		if ( ! current_user_can( 'manage_options' ) || '' === $hook ) {
			wp_die( esc_html__( 'Not allowed.', 'ajforms' ) );
		}
		check_admin_referer( 'ajcore_cron_remove_' . $hook . '_' . $ts );
		$args = isset( $_GET['args'] ) ? json_decode( wp_unslash( $_GET['args'] ), true ) : array(); // phpcs:ignore -- JSON, nonce-checked
		$args = is_array( $args ) ? $args : array();

		// ts 0 = a one-off job no longer scheduled: just forget its run record ("Dismiss").
		$removed = $ts ? wp_unschedule_event( $ts, $hook, $args ) : true;
		if ( ! wp_next_scheduled( $hook ) ) {
			$runs = self::get_runs();
			unset( $runs[ $hook ] );
			update_option( self::OPTION, $runs, false );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'ajforms-settings',
					'section'     => 'scheduled-jobs',
					'cron-removed' => ( true === $removed ) ? urlencode( $hook ) : '',
					'cron-error'  => ( true === $removed ) ? '' : '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
