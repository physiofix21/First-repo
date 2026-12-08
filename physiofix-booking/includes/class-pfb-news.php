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

	/** Everyone who agreed, once per email: phone (or "mail:…") => row. */
	public static function subscribers( array $clients ) {
		$seen = array();
		return array_filter( $clients, function ( $c ) use ( &$seen ) {
			if ( empty( $c['news'] ) || empty( $c['e'] ) || isset( $seen[ $c['e'] ] ) ) {
				return false;
			}
			$seen[ $c['e'] ] = 1;
			return true;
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

	/**
	 * Reads a client list exported from the old platform (CSV, "," or ";"). Columns are found by their
	 * names: имейл / email / e-mail, име / name (or first + last name), телефон / phone / mobile.
	 * Returns [ rows, skipped ]; a row is [ e, n, p ] with the phone in the plugin's form or ''.
	 */
	public static function parse( $csv ) {
		$csv   = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $csv );
		$lines = preg_split( '/\r\n|\r|\n/', trim( $csv ) );
		$head  = array_shift( $lines );
		$sep   = substr_count( $head, ';' ) > substr_count( $head, ',' ) ? ';' : ( substr_count( $head, "\t" ) > substr_count( $head, ',' ) ? "\t" : ',' );
		$cols  = array_map( function ( $h ) { return mb_strtolower( trim( $h, " \t\"'" ) ); }, str_getcsv( $head, $sep ) );
		$find  = function ( $re ) use ( $cols ) {
			foreach ( $cols as $i => $c ) {
				if ( preg_match( $re, $c ) ) {
					return $i;
				}
			}
			return null;
		};
		$ce = $find( '/^(e-?mail|имейл|имейл адрес|ел\.? поща|email address)$/u' );
		$cf = $find( '/^(first ?name|име)$/u' );
		$cl = $find( '/^(last ?name|фамилия)$/u' );
		$cn = $find( '/^(name|full ?name|име и фамилия|клиент|customer)$/u' );
		$cp = $find( '/^(phone|telephone|mobile|тел\.?|телефон|мобилен|gsm)/u' );
		$rows = array();
		$skip = 0;
		if ( null === $ce ) {
			return array( $rows, count( $lines ) );
		}
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$r = str_getcsv( $line, $sep );
			$e = strtolower( trim( $r[ $ce ] ?? '' ) );
			if ( ! filter_var( $e, FILTER_VALIDATE_EMAIL ) ) {
				$skip++;
				continue;
			}
			$n = null !== $cn ? trim( $r[ $cn ] ?? '' ) : trim( ( null !== $cf ? $r[ $cf ] ?? '' : '' ) . ' ' . ( null !== $cl ? $r[ $cl ] ?? '' : '' ) );
			$rows[] = array( 'e' => $e, 'n' => $n, 'p' => null !== $cp ? PFB_Booking::phone( $r[ $cp ] ?? '' ) : '' );
		}
		return array( $rows, $skip );
	}

	/** Adds or updates the contacts in Brevo. Returns [ sent, error text or '' ]. */
	public static function sync( array $rows, $list ) {
		if ( ! get_option( self::KEY ) ) {
			return array( 0, '' );
		}
		if ( count( $rows ) > 20 && $list ) {
			// Many at once (the old list): one import in Brevo instead of a call per person.
			$body = array( 'jsonBody' => array(), 'updateExistingContacts' => true, 'emptyContactsAttributes' => false );
			foreach ( $rows as $row ) {
				$c                  = self::contact( $row, 0 );
				$body['jsonBody'][] = array( 'email' => $c['email'], 'attributes' => $c['attributes'] );
			}
			if ( $list ) {
				$body['listIds'] = array( (int) $list );
			}
			list( $code, $res ) = self::call( 'POST', 'contacts/import', $body );
			$ok  = $code >= 200 && $code < 300;
			$msg = json_decode( $res, true );
			$err = $ok ? '' : 'Brevo: ' . ( $msg['message'] ?? ( $code ? 'код ' . $code : $res ) );
			update_option( 'pfb_brevo_last', array( 't' => time(), 'sent' => $ok ? count( $rows ) : 0, 'err' => $err ), false );
			return array( $ok ? count( $rows ) : 0, $err );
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
			$cells = array( $r['e'], $r['n'] ?? '', 0 === strpos( (string) $phone, '+' ) ? $phone : '', self::groups( $r ), gmdate( 'Y-m-d', (int) $r['news'] ) );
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
