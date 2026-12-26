<?php
/**
 * Serves a Master-site public page under this site's own domain.
 *
 * Example: AJCore-RA runs only on the Master site, but its vendor work-order links can read https://intlord.com/?ajra_wo=…
 * This site passes the request (form and uploads included) to the Master and returns the Master's answer.
 *
 *  - Only the query parameters in routes() are relayed, and only to the Master listed in the shared sites table.
 *  - The Master marks such pages with "X-AJCore-Page: 1". Without that mark (old version, firewall page, timeout) the
 *    visitor is sent to the same page on the Master instead.
 *  - Does nothing on the Master, on a site without the shared DB, or where the page's own plugin answered first.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Page_Relay {

	const MAX_FILES = 30;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_relay' ), 1 ); // after the page's own handler at 0
	}

	/** Query parameter that identifies the page => the other parameters passed along with it. */
	private static function routes() {
		return (array) apply_filters( 'ajcore_relay_routes', array(
			'ajra_wo'      => array( 'saved' ),
			'ajra_wo_file' => array( 'k' ),
		) );
	}

	/** Master site URL, or '' when this site must not relay. */
	private static function master_url() {
		if ( ! ajcore_is_shared_db_enabled() || ajcore_is_stripe_sync_owner() ) {
			return '';
		}
		$db = ajcore_get_shared_db();
		if ( ! $db ) {
			return '';
		}
		$url  = (string) $db->get_var( "SELECT domain FROM `{$db->prefix}aj_shared_sites` WHERE is_master = 1 ORDER BY id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$url  = '' !== $url && false === strpos( $url, '://' ) ? 'https://' . $url : $url;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' === $host || strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host ? '' : trailingslashit( $url );
	}

	public static function maybe_relay() {
		// phpcs:disable WordPress.Security.NonceVerification -- the Master validates the request; nothing is stored here.
		$query = array();
		foreach ( self::routes() as $param => $extra ) {
			if ( isset( $_GET[ $param ] ) && is_string( $_GET[ $param ] ) ) {
				foreach ( array_merge( array( $param ), (array) $extra ) as $name ) {
					if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
						$query[ $name ] = sanitize_key( wp_unslash( $_GET[ $name ] ) );
					}
				}
				break;
			}
		}
		if ( ! $query || isset( $_SERVER['HTTP_X_AJCORE_RELAY'] ) ) { // the header = already relayed once: never loop
			return;
		}
		$master = self::master_url();
		if ( '' === $master ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'relayed page' );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-AJCore-Relay: 1' );

		$target  = $master . '?' . http_build_query( $query );
		$is_post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$answer  = self::fetch( $target, $is_post );
		if ( ! $answer || empty( $answer['headers']['x-ajcore-page'] ) ) {
			if ( ! $is_post ) {
				wp_redirect( $target, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect -- Master site from the shared DB
				exit;
			}
			status_header( 424 ); // not 5xx: hosts replace those bodies
			header( 'Content-Type: text/html; charset=UTF-8' );
			echo '<!DOCTYPE html><meta name="viewport" content="width=device-width, initial-scale=1"><title>Please check</title><p style="font:16px/1.5 system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 16px">We could not confirm that your update was saved. Please <a href="' . esc_url( $target ) . '">open the page here</a>, check the timeline, and send it again if it is missing.</p>';
			exit;
		}
		status_header( $answer['status'] );
		foreach ( array( 'content-type', 'content-disposition', 'x-content-type-options', 'x-frame-options' ) as $name ) {
			if ( isset( $answer['headers'][ $name ] ) ) {
				header( $name . ': ' . $answer['headers'][ $name ] );
			}
		}
		if ( isset( $answer['headers']['location'] ) ) {
			header( 'Location: ' . $answer['headers']['location'] );
		}
		header( 'X-AJCore-Page: 1' );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		echo $answer['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- the Master's finished page or file
		exit;
		// phpcs:enable
	}

	/** @return array{status:int,headers:array,body:string}|null cURL directly: wp_remote_post() cannot stream uploads. */
	private static function fetch( $url, $is_post ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return null;
		}
		$headers = array();
		$curl    = curl_init( $url ); // phpcs:disable WordPress.WP.AlternativeFunctions
		$options = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => $is_post ? 120 : 30,
			CURLOPT_USERAGENT      => 'AJCore page relay',
			CURLOPT_HTTPHEADER     => array( 'X-AJCore-Relay: 1', 'Expect:' ),
			CURLOPT_HEADERFUNCTION => static function ( $handle, $line ) use ( &$headers ) {
				$parts = explode( ':', $line, 2 );
				if ( 2 === count( $parts ) ) {
					$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
				}
				return strlen( $line );
			},
		);
		if ( $is_post ) {
			$options[ CURLOPT_POST ]       = true;
			$fields                        = self::post_fields();
			$options[ CURLOPT_POSTFIELDS ] = $fields ? $fields : ''; // empty = the form was over this server's size limit
		}
		curl_setopt_array( $curl, $options );
		$body   = curl_exec( $curl );
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		// phpcs:enable
		return false === $body || ! $status ? null : array( 'status' => $status, 'headers' => $headers, 'body' => (string) $body );
	}

	/**
	 * Form fields as cURL wants them: a list field ("member_name[]") becomes member_name[0], member_name[1]…, so the
	 * Master gets the same arrays. Only plain text was passed before, and lists were dropped (RA onboarding lost its members).
	 */
	private static function flatten( array $values, $prefix, array &$out ) {
		foreach ( $values as $name => $value ) {
			$key = '' === $prefix ? (string) $name : $prefix . '[' . $name . ']';
			if ( is_array( $value ) ) {
				self::flatten( $value, $key, $out );
			} elseif ( is_scalar( $value ) ) {
				$out[ $key ] = (string) $value;
			}
		}
	}

	/** The visitor's form, text fields and uploads. A file that failed to arrive here is named in relay_upload_error. */
	private static function post_fields() {
		// phpcs:disable WordPress.Security
		$fields = array();
		self::flatten( (array) wp_unslash( $_POST ), '', $fields );
		if ( ! $fields ) {
			return array();
		}
		unset( $fields['relay_upload_error'] );
		$count = 0;
		foreach ( $_FILES as $field => $set ) {
			foreach ( (array) ( $set['name'] ?? array() ) as $i => $name ) {
				$code = (int) ( ( (array) $set['error'] )[ $i ] ?? UPLOAD_ERR_NO_FILE );
				$tmp  = (string) ( ( (array) $set['tmp_name'] )[ $i ] ?? '' );
				if ( UPLOAD_ERR_NO_FILE === $code ) {
					continue;
				}
				$name = sanitize_file_name( wp_unslash( (string) $name ) );
				if ( UPLOAD_ERR_OK !== $code || ! is_uploaded_file( $tmp ) || ++$count > self::MAX_FILES ) {
					$fields['relay_upload_error'] = $name;
					continue;
				}
				$fields[ is_array( $set['name'] ) ? $field . '[' . $i . ']' : $field ] = new CURLFile( $tmp, 'application/octet-stream', $name );
			}
		}
		return $fields;
		// phpcs:enable
	}
}
