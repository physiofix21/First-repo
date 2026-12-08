<?php
/**
 * The newsletter list: clients who ticked "Искам да получавам новини…" in the form. They are sent
 * to Brevo (free plan) with what they came for, so offers can go to the right group; Brevo keeps
 * the unsubscribe link and the statistics. The list can also be downloaded as a CSV file.
 */
defined( 'ABSPATH' ) || defined( 'PFB_TESTING' ) || exit;

class PFB_News {

	const API = 'https://api.brevo.com/v3/';
	const KEY = 'pfb_brevo_key';

	/** "рехабилитация", "масаж", "рехабилитация, масаж" or '' from a client row of the register. */
	public static function groups( array $row ) {
		return implode( ', ', array_keys( array_filter( array( 'рехабилитация' => ! empty( $row['r'] ), 'масаж' => ! empty( $row['m'] ) ) ) ) );
	}

	/** Everyone who agreed: phone => row. */
	public static function subscribers( array $clients ) {
		return array_filter( $clients, function ( $c ) {
			return ! empty( $c['news'] ) && ! empty( $c['e'] );
		} );
	}

	/** The contact as Brevo takes it. */
	public static function contact( array $row, $list, $plain = false ) {
		$name  = preg_split( '/\s+/u', trim( (string) ( $row['n'] ?? '' ) ), 2 );
		$attrs = array( 'FIRSTNAME' => $name[0] ?? '', 'LASTNAME' => $name[1] ?? '' );
		if ( ! $plain ) {
			$attrs['PFB_USLUGI']   = self::groups( $row );
			$attrs['PFB_SAGLASIE'] = gmdate( 'Y-m-d', (int) $row['news'] );
		}
		$c = array( 'email' => $row['e'], 'attributes' => $attrs, 'updateEnabled' => true );
		if ( $list ) {
			$c['listIds'] = array( (int) $list );
		}
		return $c;
	}

	/** The two own fields in Brevo, so offers can go only to "масаж" or "рехабилитация". */
	public static function setup() {
		self::call( 'POST', 'contacts/attributes/normal/PFB_USLUGI', array( 'type' => 'text' ) );
		self::call( 'POST', 'contacts/attributes/normal/PFB_SAGLASIE', array( 'type' => 'date' ) );
	}

	/** Adds or updates the contacts in Brevo. Returns [ sent, error text or '' ]. */
	public static function sync( array $rows, $list ) {
		if ( ! get_option( self::KEY ) ) {
			return array( 0, '' );
		}
		$sent = 0;
		$err  = '';
		foreach ( $rows as $row ) {
			list( $code, $body ) = self::call( 'POST', 'contacts', self::contact( $row, $list ) );
			if ( 400 === $code && false !== stripos( $body, 'attribut' ) ) {
				// The own fields could not be made: send name and email only.
				list( $code, $body ) = self::call( 'POST', 'contacts', self::contact( $row, $list, true ) );
			}
			if ( $code >= 200 && $code < 300 ) {
				$sent++;
			} else {
				$msg = json_decode( $body, true );
				$err = 'Brevo: ' . ( $msg['message'] ?? ( $code ? 'код ' . $code : $body ) );
			}
		}
		update_option( 'pfb_brevo_last', array( 't' => time(), 'sent' => $sent, 'err' => $err ), false );
		return array( $sent, $err );
	}

	private static function call( $method, $path, $body ) {
		$res = wp_remote_request(
			self::API . $path,
			array(
				'method'  => $method,
				'timeout' => 8,
				'headers' => array( 'api-key' => get_option( self::KEY ), 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 0, $res->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ) );
	}

	/** CSV for Brevo, MailerLite or Excel. */
	public static function csv( array $subscribers ) {
		$out = "\xEF\xBB\xBF" . "Имейл,Име,Телефон,Услуги,Съгласие от\n";
		foreach ( $subscribers as $phone => $r ) {
			$cells = array( $r['e'], $r['n'] ?? '', $phone, self::groups( $r ), gmdate( 'Y-m-d', (int) $r['news'] ) );
			$out  .= implode( ',', array_map( function ( $v ) {
				$v = (string) $v;
				if ( preg_match( '/^[=+\-@]/', $v ) && ! preg_match( '/^\+\d+$/', $v ) ) {
					$v = "'" . $v; // no formulas when opened in Excel
				}
				return '"' . str_replace( '"', '""', $v ) . '"';
			}, $cells ) ) . "\n";
		}
		return $out;
	}
}
