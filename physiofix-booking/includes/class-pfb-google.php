<?php
/**
 * Minimal Google Calendar client using a service account (no Composer libraries).
 *
 * The HTTP layer is injected, so the class runs both inside WordPress
 * (wp_remote_request) and in tests (a fake).
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Google {

	const API   = 'https://www.googleapis.com/calendar/v3';
	const TOKEN = 'https://oauth2.googleapis.com/token';
	const SCOPE = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy';

	/** @var array service account key (decoded JSON) */
	private $key;
	/** @var callable function( $method, $url, $headers, $body ) : array [ status, body ] */
	private $http;
	/** @var callable|null function( $token, $ttl ) to cache, and function() to read */
	private $cache_get;
	private $cache_set;
	private $token;

	public function __construct( array $key, callable $http, $cache_get = null, $cache_set = null ) {
		$this->key       = $key;
		$this->http      = $http;
		$this->cache_get = $cache_get;
		$this->cache_set = $cache_set;
	}

	/** Reads and checks a pasted service-account JSON. Returns the array or a message. */
	public static function parse_key( $json ) {
		$k = json_decode( (string) $json, true );
		if ( ! is_array( $k ) || empty( $k['client_email'] ) || empty( $k['private_key'] ) ) {
			return 'Това не е валиден JSON ключ на service account (липсват client_email или private_key).';
		}
		if ( ! function_exists( 'openssl_sign' ) || ! openssl_pkey_get_private( $k['private_key'] ) ) {
			return 'Частният ключ не може да бъде прочетен. Копирайте целия JSON файл без промени.';
		}
		return $k;
	}

	/** Busy intervals: calendar id => [ [startTs, endTs], … ], or calendar id => 'error text'. */
	public function busy( array $calendar_ids, DateTimeInterface $from, DateTimeInterface $to ) {
		$items = array();
		foreach ( array_unique( array_filter( $calendar_ids ) ) as $id ) {
			$items[] = array( 'id' => $id );
		}
		if ( ! $items ) {
			return array();
		}
		$res = $this->call(
			'POST',
			self::API . '/freeBusy',
			array(
				'timeMin'  => $from->format( DATE_RFC3339 ),
				'timeMax'  => $to->format( DATE_RFC3339 ),
				'timeZone' => PFB_Config::TZ,
				'items'    => $items,
			)
		);
		$out = array();
		foreach ( $items as $it ) {
			$c = isset( $res['calendars'][ $it['id'] ] ) ? $res['calendars'][ $it['id'] ] : null;
			if ( ! $c || ! empty( $c['errors'] ) ) {
				$reason          = isset( $c['errors'][0]['reason'] ) ? $c['errors'][0]['reason'] : 'notFound';
				$out[ $it['id'] ] = 'notFound' === $reason
					? 'Календарът не е споделен със service account или ID-то е грешно.'
					: 'Google върна грешка: ' . $reason;
				continue;
			}
			$out[ $it['id'] ] = array();
			foreach ( $c['busy'] as $b ) {
				$out[ $it['id'] ][] = array( strtotime( $b['start'] ), strtotime( $b['end'] ) );
			}
		}
		return $out;
	}

	/** Creates an event and returns it. */
	public function insert( $calendar_id, array $event ) {
		return $this->call( 'POST', self::API . '/calendars/' . rawurlencode( $calendar_id ) . '/events', $event );
	}

	/** One event, or null when it is gone. */
	public function get( $calendar_id, $event_id ) {
		try {
			$ev = $this->call( 'GET', self::API . '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id ) );
		} catch ( RuntimeException $e ) {
			if ( in_array( $e->getCode(), array( 404, 410 ), true ) ) {
				return null;
			}
			throw $e;
		}
		return ( $ev && 'cancelled' !== ( $ev['status'] ?? '' ) ) ? $ev : null;
	}

	/** Removes an event (it goes to the calendar's trash). */
	public function delete( $calendar_id, $event_id ) {
		$this->call( 'DELETE', self::API . '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id ) );
	}

	/** Lists single events between two times, earliest first. */
	public function events( $calendar_id, DateTimeInterface $from, DateTimeInterface $to ) {
		$q   = http_build_query(
			array(
				'timeMin'      => $from->format( DATE_RFC3339 ),
				'timeMax'      => $to->format( DATE_RFC3339 ),
				'singleEvents' => 'true',
				'orderBy'      => 'startTime',
				'maxResults'   => 250,
			)
		);
		$out  = array();
		$page = '';
		// Up to 10 pages of 250: a busy calendar over a few months has more than one page.
		for ( $i = 0; $i < 10; $i++ ) {
			$res = $this->call( 'GET', self::API . '/calendars/' . rawurlencode( $calendar_id ) . '/events?' . $q . ( $page ? '&pageToken=' . rawurlencode( $page ) : '' ) );
			$out = array_merge( $out, isset( $res['items'] ) ? $res['items'] : array() );
			$page = isset( $res['nextPageToken'] ) ? $res['nextPageToken'] : '';
			if ( ! $page ) {
				break;
			}
		}
		return $out;
	}

	private function call( $method, $url, $body = null ) {
		$headers = array(
			'Authorization' => 'Bearer ' . $this->access_token(),
			'Content-Type'  => 'application/json',
		);
		$json = null === $body ? null : json_encode( $body );
		list( $status, $raw ) = call_user_func( $this->http, $method, $url, $headers, $json );
		// Google sometimes answers "Internal error encountered" (5xx) or "rate limit" (429) for a moment.
		// Reading is safe to try again; writing is not (the event may have been made after all).
		$reads = 'GET' === $method || false !== strpos( $url, '/freeBusy' );
		for ( $try = 1; $reads && $try <= 2 && ( 429 === (int) $status || (int) $status >= 500 || 0 === (int) $status ); $try++ ) {
			usleep( $try * 400000 );
			list( $status, $raw ) = call_user_func( $this->http, $method, $url, $headers, $json );
		}
		$data = json_decode( (string) $raw, true );
		if ( $status < 200 || $status >= 300 ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $status;
			throw new RuntimeException( 'Google Calendar: ' . $msg, (int) $status );
		}
		return is_array( $data ) ? $data : array();
	}

	private function access_token() {
		if ( $this->token ) {
			return $this->token;
		}
		if ( $this->cache_get ) {
			$t = call_user_func( $this->cache_get );
			if ( $t ) {
				return $this->token = $t;
			}
		}
		$now    = time();
		$claims = array(
			'iss'   => $this->key['client_email'],
			'scope' => self::SCOPE,
			'aud'   => self::TOKEN,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);
		$jwt    = self::b64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . self::b64( json_encode( $claims ) );
		$sig    = '';
		if ( ! openssl_sign( $jwt, $sig, $this->key['private_key'], 'sha256WithRSAEncryption' ) ) {
			throw new RuntimeException( 'Ключът не може да подпише заявката.' );
		}
		$jwt .= '.' . self::b64( $sig );

		list( $status, $raw ) = call_user_func(
			$this->http,
			'POST',
			self::TOKEN,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				)
			)
		);
		$data = json_decode( (string) $raw, true );
		if ( 200 !== (int) $status || empty( $data['access_token'] ) ) {
			$msg = isset( $data['error_description'] ) ? $data['error_description'] : 'HTTP ' . $status;
			throw new RuntimeException( 'Google вход: ' . $msg );
		}
		if ( $this->cache_set ) {
			call_user_func( $this->cache_set, $data['access_token'], max( 60, (int) $data['expires_in'] - 300 ) );
		}
		return $this->token = $data['access_token'];
	}

	private static function b64( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}
}
