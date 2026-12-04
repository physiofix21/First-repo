<?php
/**
 * Plugin Name: PhysioFix записване на час
 * Description: Бързо онлайн записване на час, свързано директно с Google календарите на специалистите. Шорткод: [physiofix_booking]
 * Version:     1.1.9
 * Requires PHP: 7.4
 * Author:      PhysioFix
 * Text Domain: physiofix-booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PFB_VERSION', '1.1.9' );
define( 'PFB_DIR', plugin_dir_path( __FILE__ ) );
define( 'PFB_URL', plugin_dir_url( __FILE__ ) );

require_once PFB_DIR . 'includes/class-pfb-config.php';
require_once PFB_DIR . 'includes/class-pfb-availability.php';
require_once PFB_DIR . 'includes/class-pfb-google.php';
require_once PFB_DIR . 'includes/class-pfb-booking.php';

class PhysioFix_Booking {

	const OPT     = 'pfb_settings';
	const OPT_KEY = 'pfb_service_key';
	const OPT_OK  = 'pfb_confirmed';

	public static function init() {
		add_shortcode( 'physiofix_booking', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'physiofix_booking_done', array( __CLASS__, 'shortcode_done' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_pfb_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_pfb_save_team', array( __CLASS__, 'save_team' ) );
		add_action( 'wp_ajax_pfb_confirm', array( __CLASS__, 'ajax_confirm' ) );
	}

	/* ---------- settings ---------- */

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'notify'    => get_option( 'admin_email' ),
				'lead'      => 120,
				'days'      => 21,
				'thanks'    => 0,
				'viber'     => "Здравейте, {име}! Напомняме ви за часа утре, {дата}, от {час} ч. при {специалист} в PhysioFix, ул. „Севастопол“ 19, Пловдив.\nМоля, потвърдете с отговор на това съобщение. Благодарим!",
			)
		);
	}

	/** staff id => calendar id, for active staff with a calendar set. */
	public static function calendars() {
		$out = array();
		foreach ( PFB_Config::staff( true ) as $p ) {
			$out[ $p['id'] ] = $p['cal'];
		}
		return $out;
	}

	/** Working hours, step and days off of every bookable person, for PFB_Availability. */
	public static function sched() {
		$out = array();
		foreach ( PFB_Config::staff( true ) as $p ) {
			$h = array();
			for ( $d = 0; $d < 7; $d++ ) {
				$h[ $d ] = PFB_Config::hours_of( $p['id'], $d );
			}
			$out[ $p['id'] ] = array( 'hours' => $h, 'step' => $p['step'], 'off' => PFB_Config::off_for( $p['id'] ) );
		}
		return $out;
	}

	/** @return PFB_Google|null */
	public static function google() {
		$key = get_option( self::OPT_KEY );
		$k   = $key ? PFB_Google::parse_key( $key ) : null;
		if ( ! is_array( $k ) ) {
			return null;
		}
		$http = function ( $method, $url, $headers, $body ) {
			$r = wp_remote_request(
				$url,
				array(
					'method'  => $method,
					'headers' => $headers,
					'body'    => $body,
					'timeout' => 15,
				)
			);
			if ( is_wp_error( $r ) ) {
				throw new RuntimeException( 'Няма връзка с Google: ' . $r->get_error_message() );
			}
			return array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
		};
		return new PFB_Google(
			$k,
			$http,
			function () {
				return get_transient( 'pfb_token' );
			},
			function ( $t, $ttl ) {
				set_transient( 'pfb_token', $t, $ttl );
			}
		);
	}

	private static function now() {
		return new DateTimeImmutable( 'now', new DateTimeZone( PFB_Config::TZ ) );
	}

	/**
	 * Busy intervals for every configured specialist, cached for one minute so that
	 * many visitors cost one Google call. staff id => [ [start, end], … ].
	 */
	private static function busy_all( $fresh = false ) {
		$cache = get_transient( 'pfb_busy' );
		if ( ! $fresh && is_array( $cache ) ) {
			return self::with_recent( $cache );
		}
		$g = self::google();
		if ( ! $g ) {
			throw new RuntimeException( 'Записването още не е настроено.' );
		}
		$cals  = self::calendars();
		$from  = self::now()->setTime( 0, 0 );
		$to    = $from->modify( '+' . (int) self::settings()['days'] . ' day' );
		$by_id = $g->busy( array_values( $cals ), $from, $to );
		$out   = array();
		foreach ( $cals as $staff => $cal ) {
			// A calendar Google cannot read is treated as fully busy: never offer a time we cannot check.
			$out[ $staff ] = is_array( $by_id[ $cal ] ?? null ) ? $by_id[ $cal ] : array( array( 0, PHP_INT_MAX ) );
		}
		set_transient( 'pfb_busy', $out, 60 );
		return self::with_recent( $out );
	}

	/*
	 * Two people pressing "Запази" in the same second: only one may get the time.
	 * Bookings run one at a time (a database lock), and times booked in the last
	 * 10 minutes count as busy even if Google has not shown them yet.
	 */
	const RECENT = 'pfb_recent';

	private static function lock() {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'pfb_book_' . $wpdb->prefix, 20 ) );
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'pfb_book_' . $wpdb->prefix ) );
	}

	/** Read straight from the database: a page cache or object cache may hold an older copy. */
	private static function recent() {
		global $wpdb;
		$v    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RECENT ) );
		$list = is_string( $v ) ? json_decode( $v, true ) : array();
		return array_values( array_filter( is_array( $list ) ? $list : array(), function ( $x ) {
			return isset( $x[3] ) && $x[3] > time() - 10 * MINUTE_IN_SECONDS;
		} ) );
	}

	private static function remember( $staff, $from, $to ) {
		$list   = self::recent();
		$list[] = array( $staff, (int) $from, (int) $to, time() );
		update_option( self::RECENT, wp_json_encode( $list ), false );
	}

	private static function with_recent( array $busy ) {
		foreach ( self::recent() as $x ) {
			if ( isset( $busy[ $x[0] ] ) ) {
				$busy[ $x[0] ][] = array( $x[1], $x[2] );
			}
		}
		return $busy;
	}

	/* ---------- front end ---------- */

	public static function shortcode() {
		if ( ! get_option( self::OPT_KEY ) || ! self::calendars() ) {
			return current_user_can( 'manage_options' )
				? '<p><strong>PhysioFix записване:</strong> довършете настройките в админ панела → Записвания → Настройки.</p>'
				: '<p>Онлайн записването временно не работи. Моля, обадете се на 0884 025 333.</p>';
		}
		$staff = array();
		foreach ( PFB_Config::staff( true ) as $p ) {
			// Only what the page needs: never the calendar address.
			$staff[] = array( 'id' => $p['id'], 'n' => $p['n'], 'r' => $p['r'], 'img' => $p['img'], 's' => (object) $p['s'] );
		}
		$cfg = array(
			'api'      => esc_url_raw( rest_url( 'pfb/v1/' ) ),
			'css'      => PFB_URL . 'assets/booking.css?v=' . PFB_VERSION,
			'services' => PFB_Config::services( true ),
			'staff'    => $staff,
			'days'     => (int) self::settings()['days'],
			'phone'    => '0884 025 333',
			'privacy'  => get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/privacy-policy/' ),
			'prices'   => home_url( '/prices/' ),
			'thanks'   => self::settings()['thanks'] ? get_permalink( (int) self::settings()['thanks'] ) : '',
		);
		wp_enqueue_script( 'pfb-booking', PFB_URL . 'assets/booking.js', array(), PFB_VERSION, true );
		wp_add_inline_script( 'pfb-booking', 'window.PFB=' . wp_json_encode( $cfg ) . ';', 'before' );
		return '<div id="pfb-root"><noscript>За онлайн записване е нужен JavaScript. Обадете се на 0884 025 333.</noscript></div>';
	}

	/** The "thank you" page: shows the booked time and the calendar buttons. */
	public static function shortcode_done() {
		$cfg = array(
			'doneOnly' => true,
			'css'      => PFB_URL . 'assets/booking.css?v=' . PFB_VERSION,
			'services' => array(),
			'staff'    => array(),
			'phone'    => '0884 025 333',
			'book'     => wp_get_referer() ? wp_get_referer() : home_url( '/' ),
		);
		wp_enqueue_script( 'pfb-booking', PFB_URL . 'assets/booking.js', array(), PFB_VERSION, true );
		wp_add_inline_script( 'pfb-booking', 'window.PFB=' . wp_json_encode( $cfg ) . ';', 'before' );
		return '<div id="pfb-root"></div>';
	}

	public static function routes() {
		register_rest_route(
			'pfb/v1',
			'/availability',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_availability' ),
			)
		);
		register_rest_route(
			'pfb/v1',
			'/ics',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_ics' ),
			)
		);
		register_rest_route(
			'pfb/v1',
			'/book',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_book' ),
			)
		);
	}

	public static function rest_availability( WP_REST_Request $req ) {
		$svc = PFB_Config::service( (string) $req->get_param( 'service' ) );
		if ( ! $svc ) {
			return new WP_REST_Response( array( 'error' => 'Непозната услуга.' ), 400 );
		}
		try {
			$busy = self::busy_all();
		} catch ( Exception $e ) {
			error_log( 'PhysioFix booking: ' . $e->getMessage() );
			return new WP_REST_Response( array( 'error' => 'В момента не можем да покажем свободните часове. Обадете се на 0884 025 333.' ), 503 );
		}
		$mine = array_intersect_key( $busy, array_flip( PFB_Config::staff_for( $svc['id'], true ) ) );
		$s    = self::settings();
		$slots = PFB_Availability::slots( $mine, $svc['m'], self::now(), (int) $s['days'], (int) $s['lead'], self::sched() );
		$res   = new WP_REST_Response(
			array(
				'staff' => $slots,
				'pick'  => PFB_Availability::picks( $mine, $slots, new DateTimeZone( PFB_Config::TZ ) ),
				'today' => self::now()->format( 'Y-m-d' ),
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** The visitor's own calendar file. Holds only service, specialist and time; nothing private. */
	public static function rest_ics( WP_REST_Request $req ) {
		$svc    = PFB_Config::service( (string) $req->get_param( 's' ) );
		$person = PFB_Config::person( (string) $req->get_param( 'p' ) );
		$from   = (int) $req->get_param( 't' );
		if ( ! $svc || ! $person || $from < time() - DAY_IN_SECONDS || $from > time() + 120 * DAY_IN_SECONDS ) {
			return new WP_REST_Response( array( 'error' => 'Няма такъв час.' ), 404 );
		}
		$to = $from + $svc['m'] * 60;
		nocache_headers();
		if ( $req->get_param( 'g' ) ) {
			// Short link for emails; Google's own link is very long.
			wp_redirect( PFB_Booking::gcal_url( $svc, $person, $from, $to ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- fixed Google host.
			exit;
		}
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="physiofix-chas.ics"' );
		echo PFB_Booking::ics( $svc, $person, $from, $to ); // phpcs:ignore WordPress.Security.EscapeOutput -- calendar file, not HTML.
		exit;
	}

	/** Links for "add to my calendar". */
	private static function cal_links( array $svc, array $person, $from ) {
		$ics = add_query_arg( array( 's' => $svc['id'], 'p' => $person['id'], 't' => $from ), rest_url( 'pfb/v1/ics' ) );
		return array(
			'gcal'   => PFB_Booking::gcal_url( $svc, $person, $from, $from + $svc['m'] * 60 ),
			'gshort' => add_query_arg( 'g', 1, $ics ),
			'ics'    => $ics,
		);
	}

	public static function rest_book( WP_REST_Request $req ) {
		$in = (array) $req->get_json_params();

		// Bots fill the hidden field; people never see it.
		if ( ! empty( $in['website'] ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$rl  = 'pfb_rl_' . md5( $ip );
		$cnt = (int) get_transient( $rl );
		if ( $cnt >= 6 ) {
			return new WP_REST_Response( array( 'error' => 'Твърде много записвания от това устройство. Обадете се на 0884 025 333.' ), 429 );
		}

		list( $d, $errors ) = PFB_Booking::validate( $in );
		if ( $errors ) {
			return new WP_REST_Response( array( 'errors' => $errors ), 422 );
		}
		$svc  = PFB_Config::service( $d['service'] );
		$tz   = new DateTimeZone( PFB_Config::TZ );
		$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $d['date'], $tz );
		$s    = self::settings();
		$cals = self::calendars();
		$cand = 'any' === $d['staff'] ? PFB_Config::staff_for( $svc['id'], true ) : array( $d['staff'] );
		$cand = array_values( array_intersect( $cand, array_keys( $cals ) ) );
		$gone = new WP_REST_Response( array( 'errors' => array( 'time' => 'Някой току-що записа този час. Изберете друг, моля.' ) ), 409 );
		if ( ! $day || ! $cand ) {
			return $gone;
		}
		$from = PFB_Availability::at( $day, $d['time'] );
		$to   = $from + $svc['m'] * 60;

		if ( ! self::lock() ) {
			return new WP_REST_Response( array( 'error' => 'В момента записваме много часове. Опитайте пак след малко или се обадете на 0884 025 333.' ), 503 );
		}
		try {
			// Always ask Google again right before writing, then apply every rule (hours, days off, lead time).
			$busy  = array_intersect_key( self::busy_all( true ), array_flip( $cand ) );
			$slots = PFB_Availability::slots( $busy, $svc['m'], self::now(), (int) $s['days'], (int) $s['lead'], self::sched() );
			$free  = array_values( array_filter( $cand, function ( $id ) use ( $slots, $d ) {
				return in_array( $d['time'], $slots[ $id ][ $d['date'] ] ?? array(), true );
			} ) );
			$staff = PFB_Availability::lightest( $busy, $free, $day->getTimestamp(), $day->modify( '+1 day' )->getTimestamp() );
			if ( ! $staff ) {
				self::unlock();
				return $gone;
			}
			$event = PFB_Booking::event( $d, $svc, $from, $to );
			$made  = self::google()->insert( $cals[ $staff ], $event );
			self::remember( $staff, $from, $to );
			delete_transient( 'pfb_busy' );
		} catch ( Exception $e ) {
			self::unlock();
			error_log( 'PhysioFix booking: ' . $e->getMessage() );
			return new WP_REST_Response( array( 'error' => 'Часът не можа да се запише. Моля, обадете се на 0884 025 333.' ), 503 );
		}
		self::unlock();
		set_transient( $rl, $cnt + 1, HOUR_IN_SECONDS );

		$person = PFB_Config::person( $staff );
		self::emails( $d, $svc, $person, $from, $made );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'staff'   => $person['n'],
				'date'    => PFB_Booking::bg_date( $from ),
				'time'    => $d['time'],
				'service' => $svc['n'],
				'min'     => (int) $svc['m'],
				'value'   => $d['pkg'] ? 0 : (float) PFB_Config::price( $svc, $person['id'] ),
			) + self::cal_links( $svc, $person, $from ),
			200
		);
	}

	private static function emails( array $d, array $svc, array $person, $from, array $made ) {
		$when  = PFB_Booking::bg_date( $from ) . ', ' . $d['time'] . ' ч.';
		$price = $d['pkg'] ? 'по пакет или ваучер' : PFB_Config::price( $svc, $person['id'] ) . ' €';
		$lines = array(
			'Услуга: ' . $svc['n'] . ' (' . $svc['m'] . ' мин.)',
			'Специалист: ' . $person['n'],
			'Кога: ' . $when,
			'Цена: ' . $price,
		);
		$s    = self::settings();
		$name = function () { return 'PhysioFix'; };
		add_filter( 'wp_mail_from_name', $name );
		if ( $d['email'] ) {
			$cal  = self::cal_links( $svc, $person, $from );
			$body = 'Здравейте, ' . $d['name'] . "!\n\nЗаписахме ви час в PhysioFix:\n\n" . implode( "\n", $lines )
				. "\n\nАдрес: ул. „Севастопол“ 19, Пловдив\nВ деня преди часа ще ви пишем във Viber, а ако нямате Viber, ще ви се обадим.\n"
				. "Отмяна или промяна до предходния ден на 0884 025 333.\n\n"
				. "Добавете часа в календара си:\nGoogle: " . $cal['gshort'] . "\niPhone / Outlook: " . $cal['ics']
				. "\n\nPhysioFix – рехабилитация и здраве";
			// Replies go to the clinic, not to the site's no-reply address.
			wp_mail( $d['email'], 'Вашият час в PhysioFix – ' . $when, $body, $s['notify'] ? array( 'Reply-To: PhysioFix <' . $s['notify'] . '>' ) : array() );
		}
		if ( $s['notify'] ) {
			$body = "Нов онлайн час:\n\n" . $d['name'] . "\n" . $d['phone'] . ( $d['email'] ? "\n" . $d['email'] : '' )
				. "\n\n" . implode( "\n", $lines ) . ( isset( $made['htmlLink'] ) ? "\n\nВ календара: " . $made['htmlLink'] : '' );
			wp_mail( $s['notify'], 'Нов час: ' . $d['name'] . ' – ' . $when, $body, $d['email'] ? array( 'Reply-To: ' . $d['email'] ) : array() );
		}
		remove_filter( 'wp_mail_from_name', $name );
	}

	/* ---------- admin ---------- */

	public static function menu() {
		add_menu_page( 'Записвания', 'Записвания', 'edit_pages', 'pfb', array( __CLASS__, 'page_day' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'pfb', 'Часове за потвърждаване', 'Утрешни часове', 'edit_pages', 'pfb', array( __CLASS__, 'page_day' ) );
		add_submenu_page( 'pfb', 'Услуги и екип', 'Услуги и екип', 'manage_options', 'pfb-team', array( __CLASS__, 'page_team' ) );
		add_submenu_page( 'pfb', 'Настройки на записването', 'Настройки', 'manage_options', 'pfb-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = self::settings();
		$key = get_option( self::OPT_KEY );
		$k   = $key ? PFB_Google::parse_key( $key ) : null;
		echo '<div class="wrap"><h1>Настройки на записването</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success"><p>Запазено.</p></div>';
		}
		if ( isset( $_GET['err'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['err'] ) ) ) . '</p></div>';
		}

		// Connection check.
		if ( is_array( $k ) && self::calendars() ) {
			echo '<h2>Проверка на връзката</h2><table class="widefat striped" style="max-width:720px"><tbody>';
			try {
				$g   = self::google();
				$now = self::now();
				$res = $g->busy( array_values( self::calendars() ), $now, $now->modify( '+1 day' ) );
				foreach ( self::calendars() as $id => $cal ) {
					$ok = is_array( $res[ $cal ] ?? null );
					echo '<tr><td>' . esc_html( PFB_Config::person( $id )['n'] ) . '</td><td>' . ( $ok ? '✅ Работи' : '❌ ' . esc_html( $res[ $cal ] ?? 'няма отговор' ) ) . '</td></tr>';
				}
			} catch ( Exception $e ) {
				echo '<tr><td colspan="2">❌ ' . esc_html( $e->getMessage() ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'pfb_save' );
		echo '<input type="hidden" name="action" value="pfb_save"><table class="form-table" role="presentation">';

		echo '<tr><th>Ключ от Google (service account)</th><td>';
		if ( is_array( $k ) ) {
			echo '<p>✅ Записан ключ за <code>' . esc_html( $k['client_email'] ) . '</code>. Споделете всеки календар с този адрес с право „Да прави промени в събитията“.</p>';
			echo '<details><summary>Смяна на ключа</summary>';
		}
		echo '<textarea name="key" rows="5" class="large-text code" placeholder="Поставете тук цялото съдържание на JSON файла"></textarea>';
		echo is_array( $k ) ? '</details>' : '';
		echo '</td></tr>';

		echo '<tr><th>Календари</th><td>Календарът на всеки колега се въвежда в <a href="' . esc_url( admin_url( 'admin.php?page=pfb-team' ) ) . '">Услуги и екип</a>.</td></tr>';
		echo '<tr><th><label for="pfb-notify">Имейл за нови часове</label></th><td><input type="email" class="regular-text" id="pfb-notify" name="notify" value="' . esc_attr( $s['notify'] ) . '"></td></tr>';
		echo '<tr><th><label for="pfb-lead">Най-рано след</label></th><td><input type="number" min="0" step="15" id="pfb-lead" name="lead" value="' . esc_attr( $s['lead'] ) . '"> минути от момента</td></tr>';
		echo '<tr><th><label for="pfb-days">Записване до</label></th><td><input type="number" min="1" max="60" id="pfb-days" name="days" value="' . esc_attr( $s['days'] ) . '"> дни напред</td></tr>';
		echo '<tr><th><label for="pfb-thanks">Страница след записване</label></th><td>';
		wp_dropdown_pages( array( 'name' => 'thanks', 'id' => 'pfb-thanks', 'selected' => (int) $s['thanks'], 'show_option_none' => '— Без отделна страница —', 'option_none_value' => 0, 'post_status' => array( 'publish', 'private', 'draft' ) ) );
		echo '<p class="description">След записване клиентът отива на тази страница. Сложете на нея шорткода <code>[physiofix_booking_done]</code>: той показва записания час и бутоните за календара. Адресът ѝ ползвайте за целите в Analytics, Meta и Google Ads. Всяко записване изпраща и събитие <code>pfb_booking</code> към Tag Manager.</p></td></tr>';
		echo '<tr><th><label for="pfb-viber">Съобщение за Viber</label></th><td><textarea id="pfb-viber" name="viber" rows="4" class="large-text">' . esc_textarea( $s['viber'] ) . '</textarea><p class="description">Може да ползвате {име}, {дата}, {час}, {специалист}.</p></td></tr>';
		echo '</table>';
		submit_button( 'Запази' );
		echo '</form><p>Страницата за записване: сложете шорткода <code>[physiofix_booking]</code> на страницата /booking вместо Bookly.</p></div>';
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'pfb_save' ) ) {
			wp_die( 'Нямате права.' );
		}
		$back = admin_url( 'admin.php?page=pfb-settings' );
		$key  = isset( $_POST['key'] ) ? trim( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore -- JSON key, checked below.
		if ( '' !== $key ) {
			$k = PFB_Google::parse_key( $key );
			if ( ! is_array( $k ) ) {
				wp_safe_redirect( add_query_arg( 'err', rawurlencode( $k ), $back ) );
				exit;
			}
			update_option( self::OPT_KEY, $key, false );
			delete_transient( 'pfb_token' );
		}
		update_option(
			self::OPT,
			array(
				'notify'    => sanitize_email( wp_unslash( $_POST['notify'] ?? '' ) ),
				'lead'      => max( 0, (int) ( $_POST['lead'] ?? 120 ) ),
				'days'      => min( 60, max( 1, (int) ( $_POST['days'] ?? 21 ) ) ),
				'thanks'    => absint( $_POST['thanks'] ?? 0 ),
				'viber'     => sanitize_textarea_field( wp_unslash( $_POST['viber'] ?? '' ) ),
			),
			false
		);
		delete_transient( 'pfb_busy' );
		wp_safe_redirect( add_query_arg( 'saved', 1, $back ) );
		exit;
	}

	/** "Услуги и екип": services, prices, people, who does what, hours and days off. */
	public static function page_team() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'pfb-admin', PFB_URL . 'assets/admin-team.js', array(), PFB_VERSION, true );
		wp_enqueue_style( 'pfb-admin', PFB_URL . 'assets/admin-team.css', array(), PFB_VERSION );
		wp_add_inline_script( 'pfb-admin', 'window.PFB_TEAM=' . wp_json_encode( PFB_Config::get() ) . ';', 'before' );
		echo '<div class="wrap"><h1>Услуги и екип</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Запазено. Промените вече се виждат на страницата за записване.</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="pfb-team-form">';
		wp_nonce_field( 'pfb_save_team' );
		echo '<input type="hidden" name="action" value="pfb_save_team"><input type="hidden" name="config" id="pfb-config">';
		echo '<div id="pfb-team"><p>Зареждане…</p></div>';
		echo '<p class="submit"><button type="submit" class="button button-primary button-hero">Запази промените</button></p></form></div>';
	}

	public static function save_team() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'pfb_save_team' ) ) {
			wp_die( 'Нямате права.' );
		}
		$cfg = json_decode( wp_unslash( $_POST['config'] ?? '' ), true ); // phpcs:ignore -- cleaned by PFB_Config::sanitize.
		if ( is_array( $cfg ) ) {
			update_option( PFB_Config::OPTION, PFB_Config::sanitize( $cfg ), false );
			PFB_Config::set( null );
			delete_transient( 'pfb_busy' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=pfb-team&saved=1' ) );
		exit;
	}

	/** "Утрешни часове": every appointment of a day, with Viber, call and "потвърден". */
	public static function page_day() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return;
		}
		$tz   = new DateTimeZone( PFB_Config::TZ );
		$date = isset( $_GET['d'] ) ? sanitize_text_field( wp_unslash( $_GET['d'] ) ) : self::now()->modify( '+1 day' )->format( 'Y-m-d' );
		$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $tz );
		if ( ! $day ) {
			$day = self::now()->modify( '+1 day' )->setTime( 0, 0 );
		}
		$prev = $day->modify( '-1 day' )->format( 'Y-m-d' );
		$next = $day->modify( '+1 day' )->format( 'Y-m-d' );
		$url  = admin_url( 'admin.php?page=pfb' );
		$s    = self::settings();
		$ok   = (array) get_option( self::OPT_OK, array() );

		echo '<div class="wrap pfb-day"><h1>Часове за ' . esc_html( PFB_Booking::bg_date( $day->getTimestamp() ) ) . '</h1>';
		echo '<p><a class="button" href="' . esc_url( add_query_arg( 'd', $prev, $url ) ) . '">← Предишен ден</a> ';
		echo '<a class="button" href="' . esc_url( $url ) . '">Утре</a> ';
		echo '<a class="button" href="' . esc_url( add_query_arg( 'd', $next, $url ) ) . '">Следващ ден →</a></p>';

		$g = self::google();
		if ( ! $g || ! self::calendars() ) {
			echo '<p>Първо довършете <a href="' . esc_url( admin_url( 'admin.php?page=pfb-settings' ) ) . '">настройките</a>.</p></div>';
			return;
		}
		$rows = array();
		foreach ( self::calendars() as $id => $cal ) {
			try {
				foreach ( $g->events( $cal, $day, $day->modify( '+1 day' ) ) as $ev ) {
					$r = PFB_Booking::from_event( $ev );
					if ( $r ) {
						$r['staff'] = PFB_Config::person( $id )['n'];
						$rows[]     = $r;
					}
				}
			} catch ( Exception $e ) {
				echo '<div class="notice notice-error"><p>' . esc_html( PFB_Config::person( $id )['n'] . ': ' . $e->getMessage() ) . '</p></div>';
			}
		}
		usort( $rows, function ( $a, $b ) {
			return $a['start'] <=> $b['start'];
		} );
		$done = count( array_filter( $rows, function ( $r ) use ( $ok ) {
			return isset( $ok[ $r['id'] ] );
		} ) );
		echo '<p class="pfb-count"><strong>' . count( $rows ) . '</strong> часа, потвърдени <strong id="pfb-done">' . (int) $done . '</strong>.</p>';
		if ( ! $rows ) {
			echo '<p>Няма записани часове с телефон за този ден.</p></div>';
			return;
		}
		echo '<table class="widefat striped pfb-table"><thead><tr><th>Час</th><th>Клиент и услуга</th><th>Специалист</th><th>Действие</th><th>Потвърден</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$time = wp_date( 'H:i', $r['start'], $tz );
			$msg  = PFB_Booking::message(
				$s['viber'],
				array(
					'name'  => $r['name'],
					'date'  => PFB_Booking::bg_date( $r['start'] ),
					'time'  => $time,
					'staff' => $r['staff'],
				)
			);
			$num  = rawurlencode( $r['phone'] );
			echo '<tr' . ( isset( $ok[ $r['id'] ] ) ? ' class="pfb-ok"' : '' ) . '>';
			echo '<td><strong>' . esc_html( $time ) . '</strong></td>';
			echo '<td>' . esc_html( $r['title'] ) . '<br><span class="description">' . esc_html( $r['phone'] ) . '</span></td>';
			echo '<td>' . esc_html( $r['staff'] ) . '</td>';
			echo '<td class="pfb-act"><button type="button" class="button pfb-copy" data-msg="' . esc_attr( $msg ) . '">Копирай текст</button> ';
			echo '<a class="button button-primary" href="viber://chat?number=' . esc_attr( $num ) . '">Viber</a> ';
			echo '<a class="button" href="tel:' . esc_attr( $r['phone'] ) . '">Обади се</a></td>';
			echo '<td><input type="checkbox" class="pfb-confirm" data-id="' . esc_attr( $r['id'] ) . '" aria-label="Потвърден"' . checked( isset( $ok[ $r['id'] ] ), true, false ) . '></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">„Копирай текст“ копира напомнянето. После „Viber“ отваря чата с клиента: поставете текста и изпратете.</p></div>';
		$nonce = wp_create_nonce( 'pfb_confirm' );
		?>
		<style>.pfb-table td{vertical-align:middle}.pfb-ok td{background:#e8f5e9!important}.pfb-act .button{margin:2px 0}.pfb-confirm{width:22px!important;height:22px!important}</style>
		<script>
		(function(){
			document.querySelectorAll('.pfb-copy').forEach(function(b){b.addEventListener('click',function(){
				navigator.clipboard.writeText(b.dataset.msg).then(function(){var t=b.textContent;b.textContent='Копирано ✓';setTimeout(function(){b.textContent=t},1500)});
			})});
			document.querySelectorAll('.pfb-confirm').forEach(function(c){c.addEventListener('change',function(){
				var f=new FormData();f.append('action','pfb_confirm');f.append('_ajax_nonce','<?php echo esc_js( $nonce ); ?>');f.append('id',c.dataset.id);f.append('on',c.checked?1:0);
				fetch(ajaxurl,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(){
					c.closest('tr').classList.toggle('pfb-ok',c.checked);
					document.getElementById('pfb-done').textContent=document.querySelectorAll('.pfb-confirm:checked').length;
				});
			})});
		})();
		</script>
		<?php
	}

	public static function ajax_confirm() {
		check_ajax_referer( 'pfb_confirm' );
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( null, 403 );
		}
		$id = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) );
		$ok = (array) get_option( self::OPT_OK, array() );
		if ( ! empty( $_POST['on'] ) ) {
			$ok[ $id ] = time();
		} else {
			unset( $ok[ $id ] );
		}
		$ok = array_filter( $ok, function ( $t ) {
			return $t > time() - 30 * DAY_IN_SECONDS;
		} );
		update_option( self::OPT_OK, $ok, false );
		wp_send_json_success();
	}
}

PhysioFix_Booking::init();
