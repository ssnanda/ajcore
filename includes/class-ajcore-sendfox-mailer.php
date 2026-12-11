<?php
/**
 * PHPMailer transport that sends through SendFox's transactional API (https://sendfox.com/developer/docs/).
 *
 * SendFox has no SMTP server, so this replaces only the last step of a wp_mail() call: PHPMailer runs "<Mailer>Send" for
 * a custom Mailer name. Sender rules, the Email Log and the plain-text alternative all happen before it, as with SMTP.
 *
 * Loaded by ajcore_prepare_sendfox_mailer() only when a message is routed to the SendFox profile.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
if ( file_exists( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) { // WordPress 6.8+
	require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
}
if ( ! class_exists( 'AJCore_Base_PHPMailer', false ) ) {
	class_alias( class_exists( 'WP_PHPMailer', false ) ? 'WP_PHPMailer' : 'PHPMailer\PHPMailer\PHPMailer', 'AJCore_Base_PHPMailer' );
}

class AJCore_SendFox_Mailer extends AJCore_Base_PHPMailer {

	const ENDPOINT = 'https://api.sendfox.com/transactional/emails';
	const MAX_ATTACHMENT_BYTES = 5242880; // SendFox: 5 MB in total, 10 files
	const MAX_ATTACHMENTS      = 10;

	/** @var string */
	public $sendfox_api_key = '';

	/** Called by PHPMailer::postSend() when Mailer is 'sendfox'. The built MIME message is not used: SendFox builds its own. */
	protected function sendfoxSend( $header, $body ) { // phpcs:ignore
		$payload  = $this->sendfox_payload();
		$args     = array(
			'timeout' => 20,
			'headers' => array(
				'Authorization'   => 'Bearer ' . $this->sendfox_api_key,
				'Content-Type'    => 'application/json',
				'Accept'          => 'application/json',
				// Makes the retry below safe: SendFox returns the first message instead of sending a second one.
				'Idempotency-Key' => wp_generate_uuid4(),
			),
			'body'    => wp_json_encode( $payload ),
		);
		$response = wp_remote_post( self::ENDPOINT, $args );
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
			$response = wp_remote_post( self::ENDPOINT, $args );
		}
		if ( is_wp_error( $response ) ) {
			throw new \PHPMailer\PHPMailer\Exception( 'SendFox: ' . $response->get_error_message(), self::STOP_CRITICAL );
		}
		$code   = (int) wp_remote_retrieve_response_code( $response );
		$result = json_decode( wp_remote_retrieve_body( $response ), true );
		$result = is_array( $result ) ? $result : array();
		if ( $code < 200 || $code >= 300 ) {
			throw new \PHPMailer\PHPMailer\Exception( self::sendfox_error( $code, $result ), self::STOP_CRITICAL );
		}
		if ( ! empty( $result['id'] ) ) {
			$this->lastMessageID = (string) $result['id'];
		}
		return true; // accepted and queued; a later bounce shows in SendFox
	}

	/** The message as SendFox's JSON. */
	private function sendfox_payload() {
		$addresses = static function ( $list ) {
			return array_values( array_map( static function ( $address ) { return $address[0]; }, $list ) );
		};
		$name    = trim( preg_replace( '/[<>"\r\n]+/', '', (string) $this->FromName ) );
		$payload = array(
			'from'    => '' !== $name ? $name . ' <' . $this->From . '>' : $this->From,
			'to'      => $addresses( $this->getToAddresses() ),
			'subject' => $this->Subject,
		);
		foreach ( array( 'cc' => $this->getCcAddresses(), 'bcc' => $this->getBccAddresses() ) as $field => $list ) {
			if ( $list ) {
				$payload[ $field ] = $addresses( $list );
			}
		}
		$reply_to = $addresses( $this->getReplyToAddresses() );
		if ( $reply_to ) {
			$payload['reply_to'] = $reply_to[0]; // SendFox takes one
		}
		// An AltBody means Body is the HTML part, whatever ContentType PHPMailer has switched to by now.
		if ( '' !== trim( (string) $this->AltBody ) ) {
			$payload['html'] = $this->Body;
			$payload['text'] = $this->AltBody;
		} elseif ( 0 === stripos( (string) $this->ContentType, 'text/html' ) ) {
			$payload['html'] = $this->Body;
		} else {
			$payload['text'] = $this->Body;
		}

		// SendFox refuses the whole message over a header it does not allow, so pass on only the allowed ones.
		$headers = array();
		foreach ( $this->getCustomHeaders() as $header ) {
			$field = trim( (string) $header[0] );
			$value = trim( preg_replace( '/[\r\n]+/', ' ', (string) ( $header[1] ?? '' ) ) );
			if ( '' !== $value && strlen( $value ) <= 998 && preg_match( '/^(List-Unsubscribe|List-Unsubscribe-Post|List-Id|References|In-Reply-To|X-(?!SendFox-|SG-)[A-Za-z0-9-]+)$/i', $field ) ) {
				$headers[ $field ] = $value;
			}
		}
		if ( $headers ) {
			$payload['headers'] = array_slice( $headers, 0, 20, true );
		}

		$files = array();
		$bytes = 0;
		foreach ( $this->getAttachments() as $file ) {
			$content = $file[5] ? $file[0] : file_get_contents( $file[0] ); // [5]: content given as a string, not a path
			if ( false === $content ) {
				throw new \PHPMailer\PHPMailer\Exception( 'SendFox: could not read the attachment ' . $file[2], self::STOP_CRITICAL );
			}
			$bytes  += strlen( $content );
			$files[] = array( 'filename' => (string) $file[2], 'content' => base64_encode( $content ), 'content_type' => (string) $file[4] );
		}
		if ( count( $files ) > self::MAX_ATTACHMENTS || $bytes > self::MAX_ATTACHMENT_BYTES ) {
			throw new \PHPMailer\PHPMailer\Exception( 'SendFox: attachments are limited to 10 files and 5 MB in total. Send this one with another mail profile.', self::STOP_CRITICAL );
		}
		if ( $files ) {
			$payload['attachments'] = $files;
		}
		return $payload;
	}

	/** SendFox's message, its suggested fix and any field errors, in one line for the Email Log and the test result. */
	private static function sendfox_error( $code, array $result ) {
		$parts = array_filter( array( (string) ( $result['message'] ?? '' ), (string) ( $result['fix'] ?? '' ) ), 'strlen' );
		foreach ( (array) ( $result['errors'] ?? array() ) as $errors ) {
			$parts[] = implode( ' ', array_map( 'strval', array_filter( (array) $errors, 'is_scalar' ) ) );
		}
		return sprintf( 'SendFox (HTTP %d): %s', $code, $parts ? implode( ' ', $parts ) : 'no details given' );
	}
}
