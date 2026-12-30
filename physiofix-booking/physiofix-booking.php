<?php
/**
 * Plugin Name: PhysioFix записване на час
 * Description: Бързо онлайн записване на час, свързано директно с Google календарите на специалистите. Шорткод: [physiofix_booking]
 * Version:     1.10.18
 * Requires PHP: 7.4
 * Author:      PhysioFix
 * Text Domain: physiofix-booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PFB_VERSION', '1.10.18' );
define( 'PFB_DIR', plugin_dir_path( __FILE__ ) );
define( 'PFB_URL', plugin_dir_url( __FILE__ ) );

require_once PFB_DIR . 'includes/class-pfb-config.php';
require_once PFB_DIR . 'includes/class-pfb-availability.php';
require_once PFB_DIR . 'includes/class-pfb-google.php';
require_once PFB_DIR . 'includes/class-pfb-booking.php';
require_once PFB_DIR . 'includes/class-pfb-waitlist.php';
require_once PFB_DIR . 'includes/class-pfb-mail.php';
require_once PFB_DIR . 'includes/class-pfb-news.php';
require_once PFB_DIR . 'includes/class-pfb-texts.php';
require_once PFB_DIR . 'includes/class-pfb-block.php';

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
		add_action( 'wp_ajax_pfb_noreview', array( __CLASS__, 'ajax_noreview' ) );
		add_action( PFB_Waitlist::CRON, array( __CLASS__, 'tick' ) );
		add_action( 'admin_post_pfb_wait', array( __CLASS__, 'wait_action' ) );
		add_action( 'admin_post_pfb_news', array( __CLASS__, 'news_action' ) );
		add_action( 'admin_post_pfb_import', array( __CLASS__, 'import_clients' ) );
		add_action( 'admin_post_pfb_texts', array( __CLASS__, 'save_texts' ) );
		add_action( 'admin_post_pfb_block', array( __CLASS__, 'block_action' ) );
		add_action( 'wp_ajax_pfb_noshow', array( __CLASS__, 'ajax_noshow' ) );
		add_action( 'wp_ajax_pfb_cancel', array( __CLASS__, 'ajax_cancel' ) );
		PFB_Waitlist::init();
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
				'remind'    => 1,
				'review'    => '',
				'recall'    => 21,
				'recall_m'  => 14,
				'manual'    => 1,
				'noshow'    => 2,
				'brevo_list' => 0,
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
			$out[ $p['id'] ] = array( 'hours' => $h, 'step' => $p['step'], 'off' => PFB_Config::off_for( $p['id'] ), 'extra' => PFB_Config::extra_for( $p['id'] ) );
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
		$bad   = array();
		foreach ( $cals as $staff => $cal ) {
			if ( ! is_array( $by_id[ $cal ] ?? null ) ) {
				$bad[] = PFB_Config::person( $staff )['n'] . ': ' . ( $by_id[ $cal ] ?? 'няма отговор' );
			}
			// A calendar Google cannot read is treated as fully busy: never offer a time we cannot check.
			$out[ $staff ] = is_array( $by_id[ $cal ] ?? null ) ? $by_id[ $cal ] : array( array( 0, PHP_INT_MAX ) );
		}
		if ( $bad ) {
			self::alert( "Тези календари не се четат и при тях не се показват свободни часове:\n" . implode( "\n", $bad ) );
		}
		set_transient( 'pfb_busy', $out, 60 );
		return self::with_recent( $out );
	}

	/**
	 * Tells the clinic when the form cannot read the calendars, at most once every 6 hours.
	 * Otherwise nobody notices until a client complains.
	 */
	private static function alert( $why ) {
		error_log( 'PhysioFix booking: ' . $why );
		$to = self::settings()['notify'];
		if ( ! $to || get_transient( 'pfb_alerted' ) ) {
			return;
		}
		set_transient( 'pfb_alerted', 1, 6 * HOUR_IN_SECONDS );
		wp_mail(
			$to,
			'Внимание: онлайн записването има проблем',
			"Формата за записване на physiofix.bg не може да прочете Google календарите.\n\n" . $why
				. "\n\nДокато това не се оправи, клиентите не виждат свободни часове (при засегнатите специалисти) или виждат съобщение да се обадят на 0884 025 333."
				. "\nПроверка на връзката: " . admin_url( 'admin.php?page=pfb-settings' )
				. "\n\nАко проблемът остане, ще получите това писмо отново след 6 часа."
		);
	}

	/** Every 10 minutes: an hourly health check, the day-before reminders and the waiting list. */
	public static function tick() {
		update_option( 'pfb_last_tick', time(), false );
		if ( get_option( self::OPT_KEY ) && ! get_transient( 'pfb_health' ) ) {
			set_transient( 'pfb_health', 1, HOUR_IN_SECONDS );
			try {
				self::busy_all( true );
			} catch ( Exception $e ) {
				self::alert( $e->getMessage() );
			}
		}
		self::remind();
		self::review_ask();
		self::recall();
		self::wait_check();
	}

	/* ---------- reminders and the "cancel or move" link ---------- */

	public static function manage_url( $staff, $event_id ) {
		return add_query_arg( array( 'b' => $staff . '.' . $event_id, 'k' => PFB_Booking::token( $staff, $event_id, wp_salt( 'auth' ) ) ), rest_url( 'pfb/v1/manage' ) );
	}

	/**
	 * Once a day after 10:00: an email to everyone with an online booking tomorrow.
	 * Each event gets one reminder even when a Google error makes the run repeat.
	 */
	/** Event id => array( when the reminder went, 1 if the email was handed over / 0 if it failed ), last 5 days. */
	public static function reminded() {
		$at = get_option( 'pfb_remind_at' );
		return is_array( $at ) ? $at : array();
	}

	/** What the day page says about a row's reminder email. */
	private static function remind_cell( $done, $to, $soon, $later, $on ) {
		if ( $done ) {
			return $done[1]
				? '<span class="pfb-rm ok">✓ Изпратено ' . esc_html( wp_date( 'd.m в H:i', $done[0] ) ) . '</span>'
				: '<span class="pfb-rm bad">✗ Не тръгна (' . esc_html( wp_date( 'd.m в H:i', $done[0] ) ) . ')</span><br><span class="description">Причината е в Настройки → „Имейли до клиенти“.</span>';
		}
		if ( ! $to ) {
			return '<span class="description">Без имейл</span>';
		}
		if ( ! $on ) {
			return '<span class="description">Напомнянията са изключени</span>';
		}
		if ( $later ) {
			return '<span class="description">Ще тръгне в деня преди часа, след 10:00</span>';
		}
		if ( $soon ) {
			$log = get_option( 'pfb_reminded' );
			$ran = is_array( $log ) && ( $log['day'] ?? '' ) === self::now()->format( 'Y-m-d' ) && ! empty( $log['done'] );
			return '<span class="description">' . ( $ran ? 'Не е изпращано' : 'Ще тръгне днес след 10:00' ) . '</span>';
		}
		return '<span class="description">Не е изпращано</span>';
	}

	public static function remind( $force = false ) {
		$s   = self::settings();
		$now = self::now();
		$day = $now->format( 'Y-m-d' );
		$log = get_option( 'pfb_reminded' );
		$log = is_array( $log ) && ( $log['day'] ?? '' ) === $day ? $log : array( 'day' => $day, 'ids' => array(), 'done' => false );
		if ( empty( $s['remind'] ) || ( ! $force && ( (int) $now->format( 'G' ) < 10 || $log['done'] ) ) ) {
			return 0;
		}
		$g = self::google();
		if ( ! $g ) {
			return 0;
		}
		$from = $now->setTime( 0, 0 )->modify( '+1 day' );
		$sent = 0;
		$at   = self::reminded();
		try {
			foreach ( self::calendars() as $staff => $cal ) {
				foreach ( PFB_Booking::due_reminders( self::events( $g, $staff, $cal, $from, $from->modify( '+1 day' ) ), time() ) as $ev ) {
					if ( in_array( $ev['id'], $log['ids'], true ) ) {
						continue;
					}
					$at[ $ev['id'] ] = array( time(), self::reminder_mail( $staff, $ev ) ? 1 : 0 );
					$log['ids'][] = $ev['id'];
					$sent++;
				}
			}
			$log['done'] = true;
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
		}
		update_option( 'pfb_reminded', $log, false );
		update_option( 'pfb_remind_at', array_filter( $at, function ( $x ) { return $x[0] > time() - 5 * DAY_IN_SECONDS; } ), false );
		return $sent;
	}

	private static function reminder_mail( $staff, array $ev ) {
		$priv = $ev['extendedProperties']['private'];
		$svc  = PFB_Config::service( $priv['pfbSvc'] ?? '' );
		$p    = PFB_Config::person( $staff );
		$ts   = strtotime( $ev['start']['dateTime'] );
		$time = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->format( 'H:i' );
		$name = trim( (string) ( $priv['pfbName'] ?? '' ) );
		$when = PFB_Booking::bg_date( $ts ) . ', ' . $time . ' ч.';
		$vars = array( 'име' => $name, 'услуга' => $svc ? $svc['n'] : '', 'специалист' => $p['n'], 'кога' => $when, 'час' => $time );
		$body = ( $svc ? 'Услуга: ' . $svc['n'] . "\n" : '' ) . 'Специалист: ' . $p['n'] . "\nКога: " . PFB_Booking::bg_date( $ts ) . ', ' . $time . " ч.\nАдрес: ул. „Севастопол“ 19, Пловдив"
			. "\n\nАко не можете да дойдете, отменете или преместете часа до края на деня – онлайн или на 0884 025 333:\n" . ( $manage = self::manage_url( $staff, $ev['id'] ) );
		$body   = PFB_Texts::body( 'remind', $name, $vars, $body );
		$notify = self::settings()['notify'];
		return PFB_Mail::send( PFB_Booking::email_of( $ev ), PFB_Texts::subject( 'remind', $vars ), $body, $notify ? array( 'Reply-To: PhysioFix <' . $notify . '>' ) : array(), array( $manage => array( 'Отмяна или промяна', 'alt' ) ) );
	}

	/**
	 * About an hour after the visit: a short thank-you email. After rehabilitation it has a link to book
	 * the next visit (unless one is already in a calendar); when the review link is set in "Настройки"
	 * it asks for a Google review, at most once in 120 days to the same person. Rehabilitation visits
	 * are also remembered for the "Как сте?" email a few weeks later.
	 */
	public static function review_ask( $now_ts = null ) {
		$link = self::settings()['review'];
		$now  = null === $now_ts ? time() : $now_ts;
		if ( get_transient( 'pfb_review_run' ) ) {
			return 0;
		}
		set_transient( 'pfb_review_run', 1, 9 * MINUTE_IN_SECONDS );
		$g = self::google();
		if ( ! $g ) {
			return 0;
		}
		$log    = get_option( 'pfb_reviewed' );
		$log    = is_array( $log ) ? $log + array( 'ids' => array(), 'who' => array() ) : array( 'ids' => array(), 'who' => array() );
		$visits = get_option( 'pfb_visits' );
		$visits = is_array( $visits ) ? $visits : array();
		$tz     = new DateTimeZone( PFB_Config::TZ );
		$ahead  = null;
		$sent   = 0;
		try {
			foreach ( self::calendars() as $staff => $cal ) {
				$evs = self::events( $g, $staff, $cal, ( new DateTimeImmutable( '@' . ( $now - 6 * HOUR_IN_SECONDS ) ) )->setTimezone( $tz ), ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz ) );
				foreach ( PFB_Booking::due_reviews( $evs, $now ) as $ev ) {
					if ( in_array( $ev['id'], $log['ids'], true ) ) {
						continue;
					}
					$log['ids'][] = $ev['id'];
					$priv   = $ev['extendedProperties']['private'];
					$mail   = strtolower( PFB_Booking::email_of( $ev ) );
					$who    = md5( $mail );
					$svc    = PFB_Config::service( $priv['pfbSvc'] ?? '' );
					$course = PFB_Config::is_course( $svc );
					$ask    = $link && ! isset( self::no_review()[ $who ] ) && ( $log['who'][ $who ] ?? 0 ) <= $now - 120 * DAY_IN_SECONDS;
					$next   = '';
					if ( $course || PFB_Config::is_massage( $svc ) ) {
						$visits[ $who ] = array( 'k' => $course ? 'r' : 'm', 'e' => $mail, 'n' => (string) ( $priv['pfbName'] ?? '' ), 'p' => (string) ( $priv['pfbPhone'] ?? '' ), 's' => $staff, 'v' => $svc['id'], 't' => strtotime( $ev['end']['dateTime'] ) );
					}
					if ( $course ) {
						if ( null === $ahead ) {
							$ahead = self::booked( $now, $now + 90 * DAY_IN_SECONDS );
						}
						if ( ! self::has_booking( $ahead, $priv['pfbPhone'] ?? '', $mail, $now ) ) {
							$next = self::next_url( $svc, $staff, 'next-visit' );
						}
					}
					if ( ! $ask && ! $next ) {
						continue;
					}
					self::review_mail( $staff, $ev, $ask ? $link : '', $next );
					if ( $ask ) {
						$log['who'][ $who ] = $now;
					}
					$sent++;
				}
			}
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
		}
		$log['ids'] = array_slice( $log['ids'], -500 );
		$log['who'] = array_filter( $log['who'], function ( $t ) use ( $now ) { return $t > $now - 120 * DAY_IN_SECONDS; } );
		update_option( 'pfb_reviewed', $log, false );
		update_option( 'pfb_visits', $visits, false );
		return $sent;
	}

	public static function review_mail( $staff, array $ev, $link, $next = '' ) {
		$p      = PFB_Config::person( $staff );
		$name   = trim( (string) ( $ev['extendedProperties']['private']['pfbName'] ?? '' ) );
		$first  = $name ? preg_split( '/\s+/u', $name )[0] : '';
		$body   = 'Здравейте' . ( $first ? ', ' . $first : '' ) . "!\n\nБлагодарим ви, че бяхте днес в PhysioFix" . ( $p ? ' при ' . $p['n'] : '' ) . '.'
			. ( $next ? "\n\nАко още не сте записали следващото си посещение, може да го направите тук – формата се отваря направо със свободните часове" . ( $p ? ' на ' . $p['n'] : '' ) . ":\n" . $next : '' )
			. ( $link ? "\n\nЩе се радваме " . ( $next ? 'и ' : '' ) . "да споделите впечатленията си с кратък отзив в Google – отнема по-малко от минута, а помага и на други хора да намерят правилната грижа:\n" . $link : '' )
			. "\n\nБъдете здрави!\nЕкипът на PhysioFix";
		$notify = self::settings()['notify'];
		PFB_Mail::send( PFB_Booking::email_of( $ev ), 'Благодарим ви за посещението в PhysioFix', $body, $notify ? array( 'Reply-To: PhysioFix <' . $notify . '>' ) : array(), array( $next => array( 'Запишете следващия час', 'go' ), $link => array( 'Оставете отзив в Google', $next ? 'alt' : 'go' ) ) );
	}

	/**
	 * Once a day after 10:00: "Как сте?" to rehabilitation clients whose last visit was N days ago
	 * (setting "recall", 0 = off) and who have no visit or booking since, online or by phone; after a
	 * massage, "Време за масаж?" (setting "recall_m"). One email per visit; nothing for anyone with a
	 * later time in any calendar.
	 */
	public static function recall( $now_ts = null, $force = false ) {
		$s    = self::settings();
		$dk   = array( 'r' => (int) $s['recall'], 'm' => (int) $s['recall_m'] );
		$now  = null === $now_ts ? time() : $now_ts;
		$day  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) );
		if ( ( ! $force && ( (int) $day->format( 'G' ) < 10 || get_option( 'pfb_recall_day' ) === $day->format( 'Y-m-d' ) ) ) ) {
			return 0;
		}
		$visits = get_option( 'pfb_visits' );
		$visits = is_array( $visits ) ? $visits : array();
		$due    = array();
		foreach ( $visits as $who => $v ) {
			$days = $dk[ $v['k'] ?? 'r' ] ?? 0;
			if ( $days < 1 || $v['t'] <= $now - ( $days + 14 ) * DAY_IN_SECONDS ) {
				unset( $visits[ $who ] ); // too long ago: a late "Как сте?" would be odd
			} elseif ( $v['t'] <= $now - $days * DAY_IN_SECONDS ) {
				$due[ $who ] = $v;
			}
		}
		$sent = 0;
		if ( $due && self::google() ) {
			try {
				$seen = self::booked( min( array_column( $due, 't' ) ), $now + 120 * DAY_IN_SECONDS );
				foreach ( $due as $who => $v ) {
					unset( $visits[ $who ] );
					if ( ! self::has_booking( $seen, $v['p'], $v['e'], $v['t'] ) ) {
						self::recall_mail( $v, $dk[ $v['k'] ?? 'r' ] );
						$sent++;
					}
				}
			} catch ( Exception $e ) {
				self::alert( $e->getMessage() );
				return 0; // try again at the next run
			}
		}
		update_option( 'pfb_visits', $visits, false );
		update_option( 'pfb_recall_day', $day->format( 'Y-m-d' ), false );
		return $sent;
	}

	public static function recall_mail( array $v, $days ) {
		$p     = PFB_Config::person( $v['s'] );
		$svc   = PFB_Config::service( $v['v'] );
		$first = $v['n'] ? preg_split( '/\s+/u', trim( $v['n'] ) )[0] : '';
		$url   = $svc ? self::next_url( $svc, $v['s'], 'm' === ( $v['k'] ?? 'r' ) ? 'recall-massage' : 'recall' ) : '';
		$weeks = array( 1 => 'седмица', 'две седмици', 'три седмици', 'четири седмици', 'пет седмици', 'шест седмици' );
		$ago   = 0 === $days % 7 && isset( $weeks[ $days / 7 ] ) ? $weeks[ $days / 7 ] : $days . ' дни';
		$key    = 'm' === ( $v['k'] ?? 'r' ) ? 'recall_m' : 'recall';
		$vars   = array( 'име' => $first, 'услуга' => $svc ? $svc['n'] : '', 'специалист' => $p ? $p['n'] : '', 'преди' => $ago );
		$body   = PFB_Texts::body( $key, $first, $vars, $url, "\n" );
		$notify = self::settings()['notify'];
		PFB_Mail::send( $v['e'], PFB_Texts::subject( $key, $vars ), $body, $notify ? array( 'Reply-To: PhysioFix <' . $notify . '>' ) : array(), array( $url => array( 'recall_m' === $key ? 'Запишете масаж' : 'Запишете час', 'go' ) ) );
	}

	/**
	 * A calendar's events, with the hand-written times of known clients made "system" times
	 * (setting "manual"). Every email seen on the way is remembered with its phone.
	 */
	private static function events( $g, $staff, $cal, $from, $to ) {
		$evs = $g->events( $cal, $from, $to );
		self::learn( $evs );
		return empty( self::settings()['manual'] ) ? $evs : PFB_Booking::adopt( $evs, self::clients(), $staff );
	}

	/** phone => [ e => email, n => name, t => last seen ] of everyone who left an email. */
	public static function clients() {
		$c = get_option( 'pfb_clients' );
		return is_array( $c ) ? $c : array();
	}

	/** Remembers phone + email from online bookings and from notes with "Имейл: …". */
	public static function learn( array $evs, $now = null ) {
		$c   = self::clients();
		$new = false;
		foreach ( $evs as $ev ) {
			$priv  = $ev['extendedProperties']['private'] ?? array();
			$mail  = strtolower( PFB_Booking::email_of( $ev ) );
			$phone = PFB_Booking::phone( $priv['pfbPhone'] ?? '' ) ?: PFB_Booking::find_phone( ( $ev['summary'] ?? '' ) . ' ' . ( $ev['description'] ?? '' ) );
			if ( ! $mail || ! $phone || ! empty( $priv['pfbManual'] ) ) {
				continue;
			}
			$name = (string) ( $priv['pfbName'] ?? '' );
			$old  = $c[ $phone ] ?? array();
			$row  = array( 'e' => $mail, 'n' => ( $old['n'] ?? '' ) ?: $name ) + $old;
			// What the person came for: the last rehabilitation ("r") and the last massage ("m") service.
			$svc  = PFB_Config::service( ( $priv['pfbSvc'] ?? '' ) ?: PFB_Booking::guess_service( (string) ( $ev['summary'] ?? '' ), '' ) );
			$kind = PFB_Config::is_course( $svc ) ? 'r' : ( PFB_Config::is_massage( $svc ) ? 'm' : '' );
			if ( $kind ) {
				$row[ $kind ] = $svc['id'];
			}
			if ( ! empty( $priv['pfbNews'] ) && empty( $row['news'] ) ) {
				$row['news'] = null === $now ? time() : $now; // when the box "новини, промоции и ваучери" was ticked
			}
			if ( array_diff_assoc( $row, $old + array( 't' => 0 ) ) ) {
				$row['t']    = null === $now ? time() : $now;
				$c[ $phone ] = $row;
				$new         = true;
			}
		}
		if ( $new ) {
			update_option( 'pfb_clients', $c, false );
		}
	}

	/** Latest start time per phone and per email of every time in the calendars between two moments. */
	private static function booked( $from_ts, $to_ts ) {
		$g   = self::google();
		$tz  = new DateTimeZone( PFB_Config::TZ );
		$out = array( 'p' => array(), 'e' => array() );
		foreach ( self::calendars() as $cal ) {
			foreach ( $g->events( $cal, ( new DateTimeImmutable( '@' . $from_ts ) )->setTimezone( $tz ), ( new DateTimeImmutable( '@' . $to_ts ) )->setTimezone( $tz ) ) as $ev ) {
				if ( 'cancelled' === ( $ev['status'] ?? '' ) || empty( $ev['start']['dateTime'] ) ) {
					continue;
				}
				$t = strtotime( $ev['start']['dateTime'] );
				$r = PFB_Booking::from_event( $ev );
				$e = strtolower( PFB_Booking::email_of( $ev ) );
				if ( $r && $r['phone'] ) {
					$out['p'][ $r['phone'] ] = max( $t, $out['p'][ $r['phone'] ] ?? 0 );
				}
				if ( $e ) {
					$out['e'][ $e ] = max( $t, $out['e'][ $e ] ?? 0 );
				}
			}
		}
		return $out;
	}

	private static function has_booking( array $seen, $phone, $email, $after_ts ) {
		$phone = PFB_Booking::phone( $phone );
		return ( $phone && ( $seen['p'][ $phone ] ?? 0 ) > $after_ts ) || ( $email && ( $seen['e'][ strtolower( $email ) ] ?? 0 ) > $after_ts );
	}

	/** The booking page opened on the next service with the same specialist (step 3, free times). */
	public static function next_url( array $svc, $staff, $campaign ) {
		$page = get_option( 'pfb_page' );
		if ( ! $page ) {
			return '';
		}
		$nx = PFB_Config::next_service( $svc );
		return add_query_arg( array( 'utm_source' => 'pfb', 'utm_medium' => 'email', 'utm_campaign' => $campaign ), $page ) . '#pfbnext=' . rawurlencode( $nx['id'] ) . '.' . rawurlencode( $staff );
	}

	/** wp_mail with "PhysioFix" as the sender's name. */
	private static function mail( $to, $subject, $body, $headers = array() ) {
		$name = function () { return 'PhysioFix'; };
		add_filter( 'wp_mail_from_name', $name );
		wp_mail( $to, $subject, $body, $headers );
		remove_filter( 'wp_mail_from_name', $name );
	}

	/** [ staff, event id, event ] for a valid link; null for a wrong link; false when the time is already gone. */
	private static function find_booking( $b, $k ) {
		$parts = explode( '.', (string) $b, 2 );
		$cals  = self::calendars();
		if ( 2 !== count( $parts ) || ! isset( $cals[ $parts[0] ] ) || ! hash_equals( PFB_Booking::token( $parts[0], $parts[1], wp_salt( 'auth' ) ), (string) $k ) ) {
			return null;
		}
		$g  = self::google();
		$ev = $g ? $g->get( $cals[ $parts[0] ], $parts[1] ) : null;
		if ( $ev && ! empty( self::settings()['manual'] ) ) {
			$ev = PFB_Booking::adopt( array( $ev ), self::clients(), $parts[0] )[0];
		}
		if ( ! $ev || empty( $ev['extendedProperties']['private']['pfb'] ) || empty( $ev['start']['dateTime'] ) ) {
			return false;
		}
		return array( $parts[0], $parts[1], $ev );
	}

	/** Small page in the clinic's colours, then stop. */
	private static function page( $title, $html ) {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="bg"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . ' – PhysioFix</title>'
			. '<style>body{font:17px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;max-width:520px;margin:0 auto;padding:40px 20px;color:#16351F;background:#F7F8F6}'
			. 'h1{font:700 28px/1.25 Georgia,serif;margin:0 0 16px}.card{background:#fff;border:1px solid #DDE3DE;border-radius:14px;padding:16px 18px;margin:0 0 18px}'
			. '.go,.alt{display:block;width:100%;box-sizing:border-box;text-align:center;border-radius:12px;padding:15px;font-family:inherit;font-weight:600;font-size:17px;line-height:1.2;cursor:pointer;text-decoration:none;margin:0 0 10px}'
			. '.go{background:#EB6F04;color:#fff;border:0}.alt{background:#fff;color:#16351F;border:1.5px solid #16351F}.small{color:#5C6F61;font-size:15px}a{color:#EB6F04}form{margin:0}</style>'
			. '<body><h1>' . esc_html( $title ) . '</h1>' . $html . '<p class="small"><a href="' . esc_url( home_url( '/' ) ) . '">physiofix.bg</a> · <a href="tel:+359884025333">0884 025 333</a></p></body></html>';
		exit;
	}

	/** The "cancel or move" page from the emails. It only changes something after a button press (POST). */
	public static function rest_manage( WP_REST_Request $req ) {
		$b    = (string) $req->get_param( 'b' );
		$k    = (string) $req->get_param( 'k' );
		$call = '<p>Обадете се на <a href="tel:+359884025333">0884 025 333</a> и ще помогнем.</p>';
		$book = (string) get_option( 'pfb_page', home_url( '/' ) );
		try {
			$f = self::find_booking( $b, $k );
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
			self::page( 'Нещо се обърка', '<p>Не успяхме да отворим часа ви.</p>' . $call );
		}
		if ( null === $f ) {
			self::page( 'Връзката не е валидна', $call );
		}
		if ( false === $f ) {
			self::page( 'Този час вече е отменен', '<p>Ако искате нов час:</p><a class="go" href="' . esc_url( $book ) . '">Запазете час</a>' );
		}
		list( $staff, $id, $ev ) = $f;
		$priv = $ev['extendedProperties']['private'];
		$svc  = PFB_Config::service( $priv['pfbSvc'] ?? '' );
		$p    = PFB_Config::person( $staff );
		$ts   = strtotime( $ev['start']['dateTime'] );
		$when = PFB_Booking::bg_date( $ts ) . ', ' . ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->format( 'H:i' ) . ' ч.';
		$card = '<div class="card"><b>' . esc_html( $svc ? $svc['n'] : 'Час' ) . '</b><br>' . esc_html( $when ) . '<br>' . esc_html( $p['n'] ) . ' · ул. „Севастопол“ 19, Пловдив</div>';
		if ( $ts < time() ) {
			self::page( 'Този час вече мина', $card . '<a class="go" href="' . esc_url( $book ) . '">Запазете нов час</a>' );
		}
		if ( ! PFB_Booking::can_change( $ts, time() ) ) {
			self::page( 'Часът е днес', $card . '<p>Онлайн отмяна и промяна е възможна до деня преди часа.</p>' . $call );
		}
		if ( 'POST' === $req->get_method() && 'cancel' === $req->get_param( 'do' ) ) {
			try {
				self::google()->delete( self::calendars()[ $staff ], $id );
			} catch ( Exception $e ) {
				self::alert( $e->getMessage() );
				self::page( 'Часът не можа да се отмени', $card . $call );
			}
			delete_transient( 'pfb_busy' );
			self::cancel_mails( $priv, $svc, $p, $when );
			// Someone on the waiting list may want exactly this time.
			try {
				self::wait_check();
			} catch ( Exception $e ) {
				error_log( 'PhysioFix waiting list: ' . $e->getMessage() );
			}
			self::page( 'Часът е отменен', $card . '<p>Благодарим, че ни уведомихте! Часът вече е свободен за други хора.</p><a class="alt" href="' . esc_url( $book ) . '">Запазете нов час</a>' );
		}
		$mv = wp_generate_password( 20, false );
		set_transient( 'pfb_mv_' . $mv, array( 'staff' => $staff, 'id' => $id, 'from' => $ts ), 2 * HOUR_IN_SECONDS );
		$move = $svc ? $book . '#pfbmove=' . $mv . '.' . rawurlencode( $svc['id'] ) . '.' . rawurlencode( $staff ) : '';
		self::page(
			'Вашият час',
			$card
			. ( $move ? '<a class="go" href="' . esc_url( $move ) . '">Избери друг час</a>' : '' )
			. '<form method="post" action="' . esc_url( rest_url( 'pfb/v1/manage' ) ) . '" onsubmit="return confirm(\'Да отменим ли часа?\')"><input type="hidden" name="b" value="' . esc_attr( $b ) . '"><input type="hidden" name="k" value="' . esc_attr( $k ) . '"><input type="hidden" name="do" value="cancel"><button class="alt" type="submit">Отмени часа</button></form>'
			. '<p class="small">При „Избери друг час“ старият час се отменя чак когато запазите новия. Онлайн промяна е възможна до деня преди часа.</p>'
		);
	}

	private static function cancel_mails( array $priv, $svc, array $p, $when ) {
		$s     = self::settings();
		$name  = (string) ( $priv['pfbName'] ?? '' );
		$email = PFB_Booking::email_of( array( 'extendedProperties' => array( 'private' => $priv ) ) );
		$what  = ( $svc ? $svc['n'] : 'Час' ) . ' при ' . $p['n'] . ', ' . $when;
		if ( $s['notify'] ) {
			self::mail( $s['notify'], 'Отменен час: ' . $name . ' – ' . $when, "Клиентът отмени часа си онлайн:\n\n" . $name . "\n" . ( $priv['pfbPhone'] ?? '' ) . ( $email ? "\n" . $email : '' ) . "\n\n" . $what . "\n\nЧасът е изтрит от календара и е свободен за записване." );
		}
		if ( $email ) {
			$book = get_option( 'pfb_page', home_url( '/' ) );
			PFB_Mail::send( $email, 'Отменихме часа ви в PhysioFix', 'Здравейте' . ( $name ? ', ' . $name : '' ) . "!\n\nОтменихме часа ви: " . $what . ".\n\nКогато ви е удобно, запазете нов час:\n" . $book . "\n\nБъдете здрави!\nЕкипът на PhysioFix", $s['notify'] ? array( 'Reply-To: PhysioFix <' . $s['notify'] . '>' ) : array(), array( $book => array( 'Запазете нов час', 'go' ) ) );
		}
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
		$page = get_permalink();
		if ( $page && get_option( 'pfb_page' ) !== $page ) {
			update_option( 'pfb_page', $page, false ); // waiting-list emails link here
		}
		$staff = array();
		foreach ( PFB_Config::staff( true ) as $p ) {
			// Only what the page needs: never the calendar address.
			$staff[] = array( 'id' => $p['id'], 'n' => $p['n'], 'r' => $p['r'], 'img' => $p['img'], 's' => (object) $p['s'], 'z' => $p['z'] );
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
			'remind'   => ! empty( self::settings()['remind'] ),
			'notes'    => self::notes(),
			'areas'    => PFB_Config::get()['areas'],
			'cats'     => array_map( function ( $c ) {
				return array( 'c' => $c['c'], 'd' => $c['d'], 'svg' => PFB_Config::ICONS[ $c['i'] ][1] );
			}, PFB_Config::cats() ),
		);
		self::load_form( $cfg );
		return '<div id="pfb-root"><noscript>За онлайн записване е нужен JavaScript. Обадете се на 0884 025 333.</noscript></div>';
	}

	/**
	 * Days off and extra working days still ahead and marked "На сайта", for the notices in the form: the strip on
	 * top (whole clinic), the line on a specialist's card and the mark in the calendar. The
	 * page shows only what is due by its own date, so a cached page never shows a past one.
	 */
	private static function notes() {
		$c     = PFB_Config::get();
		$today = self::now()->format( 'Y-m-d' );
		$last  = self::now()->modify( '+90 days' )->format( 'Y-m-d' );
		$ids   = array_column( PFB_Config::staff( true ), 'id' );
		$off   = array();
		$extra = array();
		foreach ( $c['off'] as $o ) {
			if ( ! empty( $o['live'] ) && $o['to'] >= $today && $o['from'] <= $last && ( 'all' === $o['who'] || in_array( $o['who'], $ids, true ) ) ) {
				$off[] = array( 'from' => $o['from'], 'to' => $o['to'], 'who' => $o['who'], 'note' => $o['note'] );
			}
		}
		foreach ( $c['extra'] ?? array() as $x ) {
			if ( ! empty( $x['live'] ) && $x['date'] >= $today && $x['date'] <= $last && in_array( $x['who'], $ids, true ) ) {
				$extra[] = array( 'date' => $x['date'], 'who' => $x['who'], 'note' => $x['note'] ?? '' );
			}
		}
		return array( 'off' => $off, 'extra' => $extra );
	}

	/**
	 * Puts the form's script on the page. The site's optimiser strips "?ver=" from script
	 * addresses, so browsers kept old copies after an update; a script added from code keeps
	 * its version in the address (as the styles do), and each update is fetched fresh.
	 */
	private static function load_form( array $cfg ) {
		wp_register_script( 'pfb-booking', false, array(), PFB_VERSION, true );
		wp_enqueue_script( 'pfb-booking' );
		wp_add_inline_script(
			'pfb-booking',
			'window.PFB=' . wp_json_encode( $cfg ) . ';(function(){var s=document.createElement("script");s.src=' . wp_json_encode( PFB_URL . 'assets/booking.js?v=' . PFB_VERSION ) . ';document.body.appendChild(s);})();'
		);
	}

	/** The "thank you" page: shows the booked time and the calendar buttons. */
	public static function shortcode_done() {
		$cfg = array(
			'doneOnly' => true,
			'remind'   => ! empty( self::settings()['remind'] ),
			'api'      => esc_url_raw( rest_url( 'pfb/v1/' ) ),
			'css'      => PFB_URL . 'assets/booking.css?v=' . PFB_VERSION,
			'services' => array(),
			'staff'    => array(),
			'phone'    => '0884 025 333',
			'book'     => wp_get_referer() ? wp_get_referer() : home_url( '/' ),
		);
		self::load_form( $cfg );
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
		foreach ( array( 'wait' => 'POST', 'wait-booked' => 'POST', 'wait-stop' => 'GET', 'manage' => 'GET,POST' ) as $r => $m ) {
			register_rest_route(
				'pfb/v1',
				'/' . $r,
				array(
					'methods'             => $m,
					'permission_callback' => '__return_true',
					'callback'            => array( __CLASS__, 'rest_' . str_replace( '-', '_', $r ) ),
				)
			);
		}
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
		if ( 'all' === $req->get_param( 'service' ) ) {
			return self::availability_all();
		}
		$svc = PFB_Config::service( (string) $req->get_param( 'service' ) );
		if ( ! $svc ) {
			return new WP_REST_Response( array( 'error' => 'Непозната услуга.' ), 400 );
		}
		try {
			$busy = self::busy_all();
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
			return new WP_REST_Response( array( 'error' => 'В момента не можем да покажем свободните часове. Обадете се на 0884 025 333.' ), 503 );
		}
		// With a pain area chosen, only the people who work with it (and "anyone free" picks among them).
		$area = $svc['zq'] ? (string) $req->get_param( 'area' ) : '';
		$mine = array_intersect_key( $busy, array_flip( PFB_Config::staff_for( $svc['id'], true, $area ) ) );
		$s    = self::settings();
		$slots = PFB_Availability::slots( $mine, $svc['m'], self::now(), (int) $s['days'], (int) $s['lead'], self::sched() );
		$res   = new WP_REST_Response(
			array(
				'staff' => $slots,
				'pick'  => PFB_Availability::picks( $mine, $slots, new DateTimeZone( PFB_Config::TZ ) ),
				'work'  => PFB_Availability::workdays( array_keys( $mine ), $svc['m'], self::now(), (int) $s['days'], self::sched() ),
				'today' => self::now()->format( 'Y-m-d' ),
				'notes' => self::notes(),
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Free times of every service at once, fetched by the form while the visitor still looks at the
	 * categories, so choosing a service shows its times at once. Services with the same length and
	 * the same people share one entry: g => { key => payload }, s => { service id => key }.
	 */
	private static function availability_all() {
		try {
			$busy = self::busy_all();
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
			return new WP_REST_Response( array( 'error' => 'В момента не можем да покажем свободните часове. Обадете се на 0884 025 333.' ), 503 );
		}
		$s     = self::settings();
		$now   = self::now();
		$sched = self::sched();
		$tz    = new DateTimeZone( PFB_Config::TZ );
		$out   = array( 'today' => $now->format( 'Y-m-d' ), 'notes' => self::notes(), 'g' => array(), 's' => array() );
		foreach ( PFB_Config::services( true ) as $grp ) {
			foreach ( $grp['items'] as $svc ) {
				$ids = PFB_Config::staff_for( $svc['id'], true );
				$key = $svc['m'] . ':' . implode( ',', $ids );
				if ( ! isset( $out['g'][ $key ] ) ) {
					$mine  = array_intersect_key( $busy, array_flip( $ids ) );
					$slots = PFB_Availability::slots( $mine, $svc['m'], $now, (int) $s['days'], (int) $s['lead'], $sched );
					$out['g'][ $key ] = array(
						'staff' => (object) $slots,
						'pick'  => (object) PFB_Availability::picks( $mine, $slots, $tz ),
						'work'  => (object) PFB_Availability::workdays( array_keys( $mine ), $svc['m'], $now, (int) $s['days'], $sched ),
					);
				}
				$out['s'][ $svc['id'] ] = $key;
			}
		}
		$res = new WP_REST_Response( $out );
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
		if ( PFB_Block::hit( $d['phone'], $d['email'] ?? '' ) ) {
			return new WP_REST_Response( array( 'blocked' => true, 'error' => 'Онлайн записването за вас е спряно, защото имате пропуснати часове без предупреждение. Ще се радваме да ви видим отново – обадете се и ще запазим часа ви по телефона:' ), 403 );
		}
		$svc  = PFB_Config::service( $d['service'] );
		$tz   = new DateTimeZone( PFB_Config::TZ );
		$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $d['date'], $tz );
		$s    = self::settings();
		$cals = self::calendars();
		$cand = 'any' === $d['staff'] ? PFB_Config::staff_for( $svc['id'], true, $d['areas'][0] ?? '' ) : array( $d['staff'] );
		$cand = array_values( array_intersect( $cand, array_keys( $cals ) ) );
		$gone = new WP_REST_Response( array( 'errors' => array( 'time' => 'Някой току-що записа този час. Изберете друг, моля.' ) ), 409 );
		if ( ! $day || ! $cand ) {
			return $gone;
		}
		$from = PFB_Availability::at( $day, $d['time'] );
		$to   = $from + $svc['m'] * 60;
		// Moving an existing time ("Избери друг час" from the email): the old one goes once the new one is written.
		$mvk  = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $in['move'] ?? '' ) );
		$mv   = $mvk ? get_transient( 'pfb_mv_' . $mvk ) : false;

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
			$event = PFB_Booking::event( $d, $svc, $from, $to, PFB_Config::price( $svc, $staff ) );
			$made  = self::google()->insert( $cals[ $staff ], $event );
			self::remember( $staff, $from, $to );
			delete_transient( 'pfb_busy' );
		} catch ( Exception $e ) {
			self::unlock();
			self::alert( $e->getMessage() );
			return new WP_REST_Response( array( 'error' => 'Часът не можа да се запише. Моля, обадете се на 0884 025 333.' ), 503 );
		}
		self::unlock();
		set_transient( $rl, $cnt + 1, HOUR_IN_SECONDS );

		$person = PFB_Config::person( $staff );
		$moved  = '';
		$stuck  = '';
		if ( is_array( $mv ) && isset( $cals[ $mv['staff'] ] ) && PFB_Booking::can_change( $mv['from'], time() ) ) {
			$old = PFB_Booking::bg_date( $mv['from'] ) . ', ' . ( new DateTimeImmutable( '@' . $mv['from'] ) )->setTimezone( $tz )->format( 'H:i' ) . ' ч.';
			try {
				if ( self::google()->get( $cals[ $mv['staff'] ], $mv['id'] ) ) {
					self::google()->delete( $cals[ $mv['staff'] ], $mv['id'] );
				}
				$moved = $old;
				delete_transient( 'pfb_mv_' . $mvk );
				delete_transient( 'pfb_busy' );
			} catch ( Exception $e ) {
				error_log( 'PhysioFix booking: ' . $e->getMessage() );
				$stuck = $old . ' при ' . PFB_Config::person( $mv['staff'] )['n'];
			}
		}
		self::emails( $d, $svc, $person, $from, $made, $moved, $stuck );
		self::learn( array( array( 'extendedProperties' => array( 'private' => array( 'pfbPhone' => $d['phone'], 'pfbName' => $d['name'], 'pfbEmail' => $d['email'], 'pfbSvc' => $svc['id'] ) + ( $d['news'] ? array( 'pfbNews' => '1' ) : array() ) ) ) ) );
		if ( $d['news'] && isset( self::clients()[ $d['phone'] ] ) ) {
			PFB_News::sync( array( self::clients()[ $d['phone'] ] ), self::settings()['brevo_list'] );
		}
		PFB_Waitlist::booked( $d['phone'], $svc['id'] );
		// Lets the visitor ask for an earlier time with one click on the "booked" screen.
		$wt = wp_generate_password( 24, false );
		set_transient( 'pfb_wt_' . $wt, array( 'name' => $d['name'], 'phone' => $d['phone'], 'email' => $d['email'], 'svc' => $svc['id'], 'staff' => $staff, 'from' => $from ), 3 * HOUR_IN_SECONDS );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'staff'   => $person['n'],
				'date'    => PFB_Booking::bg_date( $from ),
				'time'    => $d['time'],
				'service' => $svc['n'],
				'min'     => (int) $svc['m'],
				'value'   => $d['pkg'] ? 0 : (float) PFB_Config::price( $svc, $person['id'] ),
				'wt'      => $from > time() + DAY_IN_SECONDS && ! $moved ? $wt : '',
				'moved'   => $moved,
				'manage'  => isset( $made['id'] ) ? self::manage_url( $staff, $made['id'] ) : '',
			) + self::cal_links( $svc, $person, $from ),
			200
		);
	}

	/* ---------- waiting list ---------- */

	/** Free times for one service, straight from Google: staff => date => times. */
	private static function slots_now( $busy, $sid ) {
		$svc = PFB_Config::service( $sid );
		$s   = self::settings();
		$all = PFB_Availability::slots( array_intersect_key( $busy, array_flip( PFB_Config::staff_for( $sid, true ) ) ), $svc['m'], self::now(), (int) $s['days'], (int) $s['lead'], self::sched() );
		return array_map( function ( $d ) {
			return is_array( $d ) ? $d : array();
		}, $all );
	}

	public static function wait_check() {
		if ( ! PFB_Waitlist::all( 'wait' ) ) {
			return 0;
		}
		try {
			$busy = self::busy_all( true );
		} catch ( Exception $e ) {
			self::alert( $e->getMessage() );
			return 0;
		}
		return PFB_Waitlist::run(
			function ( $sid ) use ( $busy ) {
				return self::slots_now( $busy, $sid );
			},
			(string) get_option( 'pfb_page', '' ),
			self::settings()['notify']
		);
	}

	/** Adds someone, remembering what is free right now: only times that open later are news. */
	private static function wait_add( array $e ) {
		$seen = array();
		try {
			$seen = PFB_Waitlist::candidates( $e, self::slots_now( self::busy_all( true ), $e['svc'] ), new DateTimeZone( PFB_Config::TZ ) );
		} catch ( Exception $ex ) {
			error_log( 'PhysioFix waiting list: ' . $ex->getMessage() );
		}
		return PFB_Waitlist::add( $e, $seen );
	}

	private static function too_many( $what, $max ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'pfb_' . $what . '_' . md5( $ip );
		$cnt = (int) get_transient( $key );
		set_transient( $key, $cnt + 1, HOUR_IN_SECONDS );
		return $cnt >= $max;
	}

	public static function rest_wait( WP_REST_Request $req ) {
		$in = (array) $req->get_json_params();
		if ( ! empty( $in['website'] ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		$e     = array();
		$svc   = PFB_Config::service( (string) ( $in['service'] ?? '' ) );
		$staff = (string) ( $in['staff'] ?? 'any' );
		$until = (string) ( $in['until'] ?? '' );
		$today = self::now()->format( 'Y-m-d' );
		$last  = self::now()->modify( '+' . (int) self::settings()['days'] . ' day' )->format( 'Y-m-d' );
		$parts = array_values( array_intersect( array_keys( PFB_Waitlist::PARTS ), (array) ( $in['parts'] ?? array() ) ) );
		list( $d, $err ) = PFB_Booking::validate( array( 'service' => $svc ? $svc['id'] : '', 'staff' => $staff, 'date' => $today, 'time' => '10:00' ) + $in );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) || $until < $today || $until > $last ) {
			$err['until'] = 'Изберете до кога търсите час.';
		}
		unset( $err['time'] );
		if ( $err ) {
			return new WP_REST_Response( array( 'errors' => $err ), 422 );
		}
		if ( self::too_many( 'wl', 5 ) ) {
			return new WP_REST_Response( array( 'error' => 'Твърде много заявки от това устройство. Обадете се на 0884 025 333.' ), 429 );
		}
		$id = self::wait_add( array( 'name' => $d['name'], 'phone' => $d['phone'], 'email' => $d['email'], 'svc' => $svc['id'], 'staff' => $staff, 'until' => $until, 'parts' => $parts, 'before' => 0 ) );
		return new WP_REST_Response( array( 'ok' => (bool) $id ), $id ? 200 : 500 );
	}

	public static function rest_wait_booked( WP_REST_Request $req ) {
		$wt = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $req->get_json_params()['wt'] ?? '' ) );
		$b  = $wt ? get_transient( 'pfb_wt_' . $wt ) : false;
		if ( ! is_array( $b ) ) {
			return new WP_REST_Response( array( 'error' => 'Изтекла връзка. Обадете се на 0884 025 333.' ), 410 );
		}
		delete_transient( 'pfb_wt_' . $wt );
		$until = ( new DateTimeImmutable( '@' . $b['from'] ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->format( 'Y-m-d' );
		$id    = self::wait_add( array( 'name' => $b['name'], 'phone' => $b['phone'], 'email' => $b['email'], 'svc' => $b['svc'], 'staff' => $b['staff'], 'until' => $until, 'parts' => array(), 'before' => $b['from'] ) );
		return new WP_REST_Response( array( 'ok' => (bool) $id ), $id ? 200 : 500 );
	}

	/** "No more notices" link in the email. */
	public static function rest_wait_stop( WP_REST_Request $req ) {
		$id = (int) $req->get_param( 'id' );
		$e  = $id ? get_post_meta( $id, PFB_Waitlist::META, true ) : null;
		$ok = is_array( $e ) && hash_equals( (string) $e['key'], (string) $req->get_param( 'k' ) );
		if ( $ok ) {
			PFB_Waitlist::close( $id, 'stopped' );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>PhysioFix</title><body style="font:17px/1.5 system-ui,sans-serif;max-width:520px;margin:60px auto;padding:0 20px;color:#16351F">';
		echo $ok ? '<h1>Готово</h1><p>Няма да получавате повече известия за свободни часове.</p>' : '<h1>Връзката не е валидна</h1><p>Обадете се на 0884 025 333.</p>';
		echo '<p><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#EB6F04">physiofix.bg</a></p></body>';
		exit;
	}

	private static function emails( array $d, array $svc, array $person, $from, array $made, $moved = '', $stuck = '', $test = false ) {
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
			$vars = array( 'име' => $d['name'], 'услуга' => $svc['n'], 'специалист' => $person['n'], 'кога' => $when, 'час' => $d['time'] );
			$body = implode( "\n", $lines )
				. ( $moved ? "\n\nСтарият ви час (" . $moved . ') е отменен.' : '' )
				. "\n\nАдрес: ул. „Севастопол“ 19, Пловдив\nВ деня преди часа ще ви " . ( $s['remind'] ? 'изпратим напомняне по имейл и ще ви пишем във Viber' : 'пишем във Viber, а ако нямате Viber, ще ви се обадим' ) . ".\n\n"
				. "Добавете часа в календара си:\nGoogle: " . $cal['gshort'] . "\niPhone / Outlook: " . $cal['ics']
				. "\n\n" . ( isset( $made['id'] ) ? "Отмяна или промяна до предходния ден – онлайн или на 0884 025 333:\n" . ( $manage = self::manage_url( $person['id'], $made['id'] ) ) : 'Отмяна или промяна до предходния ден на 0884 025 333.' );
			$body = PFB_Texts::body( 'book', $d['name'], $vars, $body );
			// Replies go to the clinic, not to the site's no-reply address.
			$sent = PFB_Mail::send(
				$d['email'],
				PFB_Texts::subject( 'book', $vars ),
				$body,
				$s['notify'] ? array( 'Reply-To: PhysioFix <' . $s['notify'] . '>' ) : array(),
				array( $cal['gshort'] => array( 'Google Календар', 'alt' ), $cal['ics'] => array( 'iPhone / Outlook', 'alt' ), $manage ?? '' => array( 'Отмяна или промяна', 'alt' ) )
			);
		}
		if ( $s['notify'] && ! $test ) {
			$body = ( isset( $sent ) && ! $sent ? 'ВНИМАНИЕ: потвърждението до клиента (' . $d['email'] . ') НЕ тръгна: ' . PFB_Mail::$error . ". Пишете му или му се обадете.\n\n" : '' )
				. ( $stuck ? 'ВНИМАНИЕ: клиентът премести часа си, но старият час (' . $stuck . ") не можа да се изтрие. Изтрийте го ръчно от календара.\n\n" : '' )
				. ( $moved ? 'Преместен час (старият, ' . $moved . ", е изтрит от календара).\n\n" : '' )
				. "Нов онлайн час:\n\n" . $d['name'] . "\n" . $d['phone'] . ( $d['email'] ? "\n" . $d['email'] : '' )
				. "\n\n" . implode( "\n", $lines ) . PFB_Booking::complaint( $d ) . ( isset( $made['htmlLink'] ) ? "\n\nВ календара: " . $made['htmlLink'] : '' );
			wp_mail( $s['notify'], ( $moved || $stuck ? 'Преместен час: ' : 'Нов час: ' ) . $d['name'] . ' – ' . $when, $body, $d['email'] ? array( 'Reply-To: ' . $d['email'] ) : array() );
		}
		remove_filter( 'wp_mail_from_name', $name );
	}

	/* ---------- email texts ---------- */

	/** Where test letters go: the clinic's address from "Настройки", or the admin's own. */
	private static function test_to() {
		$n = self::settings()['notify'];
		return $n ? $n : wp_get_current_user()->user_email;
	}

	public static function page_texts() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$def = PFB_Texts::defaults();
		echo '<div class="wrap pfb-texts"><h1>Текстове на имейлите</h1>';
		if ( isset( $_GET['msg'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['msg'] ) ) ) . '</p></div>';
		}
		echo '<p class="description" style="max-width:760px">Тук променяте <strong>темата</strong>, <strong>началото</strong> и <strong>края</strong> на писмата до клиентите. Поздравът „Здравейте, [име]!“, данните за часа, бутоните, логото и адресът най-долу се добавят автоматично и винаги са верни. Празно поле = оригиналният текст.</p>';
		echo '<p class="description" style="max-width:760px">Можете да използвате: ' . implode( ', ', array_map( function ( $w, $l ) { return '<code>' . esc_html( $w ) . '</code> – ' . esc_html( $l ); }, array_keys( PFB_Texts::words() ), PFB_Texts::words() ) ) . '.</p>';
		echo '<style>.pfb-texts .card{max-width:760px;padding:6px 20px 16px;margin:18px 0}.pfb-texts label{display:block;font-weight:600;margin:12px 0 4px}.pfb-texts textarea,.pfb-texts input.large-text{width:100%}.pfb-texts .auto{background:#f0f6f1;border:1px dashed #9db8a3;border-radius:6px;padding:8px 12px;margin:12px 0 0;color:#2d4a35}.pfb-texts .row{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}</style>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'pfb_texts' );
		echo '<input type="hidden" name="action" value="pfb_texts">';
		foreach ( PFB_Texts::emails() as $key => $info ) {
			$t = PFB_Texts::get( $key );
			echo '<div class="card" id="pfb-' . esc_attr( $key ) . '"><h2>' . esc_html( $info[0] ) . '</h2><p class="description">' . esc_html( $info[1] ) . '</p>';
			echo '<label for="t-' . esc_attr( $key ) . '-subj">Тема на писмото</label><input class="large-text" id="t-' . esc_attr( $key ) . '-subj" name="t[' . esc_attr( $key ) . '][subj]" value="' . esc_attr( $t['subj'] ) . '" data-def="' . esc_attr( $def[ $key ]['subj'] ) . '">';
			echo '<p class="auto">Здравейте, [име]!</p>';
			echo '<label for="t-' . esc_attr( $key ) . '-intro">Начало</label><textarea rows="' . ( substr_count( $t['intro'], "\n" ) + 3 ) . '" id="t-' . esc_attr( $key ) . '-intro" name="t[' . esc_attr( $key ) . '][intro]" data-def="' . esc_attr( $def[ $key ]['intro'] ) . '">' . esc_textarea( $t['intro'] ) . '</textarea>';
			echo '<p class="auto">Добавя се автоматично: ' . esc_html( $info[2] ) . '.</p>';
			echo '<label for="t-' . esc_attr( $key ) . '-outro">Край</label><textarea rows="' . ( substr_count( $t['outro'], "\n" ) + 3 ) . '" id="t-' . esc_attr( $key ) . '-outro" name="t[' . esc_attr( $key ) . '][outro]" data-def="' . esc_attr( $def[ $key ]['outro'] ) . '">' . esc_textarea( $t['outro'] ) . '</textarea>';
			echo '<p class="auto">Екипът на PhysioFix</p>';
			echo '<div class="row"><button type="submit" class="button" name="test" value="' . esc_attr( $key ) . '">Запази и изпрати ми пробен имейл</button> <button type="button" class="button-link pfb-def" data-k="' . esc_attr( $key ) . '">Върни оригиналния текст</button></div></div>';
		}
		echo '<p class="description">Пробните имейли отиват на ' . esc_html( self::test_to() ) . ' с примерни данни.</p>';
		submit_button( 'Запази текстовете' );
		echo '</form></div>';
		echo '<script>document.querySelectorAll(".pfb-def").forEach(function(b){b.addEventListener("click",function(){document.querySelectorAll("#pfb-"+b.dataset.k+" [data-def]").forEach(function(f){f.value=f.dataset.def;});b.textContent="Оригиналният текст е върнат – натиснете „Запази“";});});</script>';
	}

	public static function save_texts() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'pfb_texts' ) ) {
			wp_die( 'Нямате права.' );
		}
		$in = isset( $_POST['t'] ) && is_array( $_POST['t'] ) ? wp_unslash( $_POST['t'] ) : array(); // phpcs:ignore -- cleaned in PFB_Texts::clean().
		update_option( PFB_Texts::OPT, PFB_Texts::clean( $in ), false );
		$msg  = 'Текстовете са запазени.';
		$test = isset( $_POST['test'] ) ? sanitize_key( wp_unslash( $_POST['test'] ) ) : '';
		if ( isset( PFB_Texts::emails()[ $test ] ) ) {
			$ok  = self::test_mail( $test, self::test_to() );
			$msg .= $ok ? ' Пробният имейл е изпратен на ' . self::test_to() . '.' : ' Пробният имейл НЕ тръгна: ' . PFB_Mail::$error;
		}
		wp_safe_redirect( add_query_arg( 'msg', rawurlencode( $msg ), admin_url( 'admin.php?page=pfb-texts' ) ) . ( $test ? '#pfb-' . $test : '' ) );
		exit;
	}

	/** One letter with made-up data, to the given address. */
	private static function test_mail( $key, $to ) {
		$svcs   = array_merge( array(), ...array_column( PFB_Config::services( true ), 'items' ) );
		$course = array_values( array_filter( $svcs, array( 'PFB_Config', 'is_course' ) ) );
		$mass   = array_values( array_filter( $svcs, array( 'PFB_Config', 'is_massage' ) ) );
		$svc    = 'recall_m' === $key ? ( $mass[0] ?? null ) : ( $course[0] ?? null );
		$svc    = $svc ? $svc : ( $svcs[0] ?? null );
		$staff  = $svc ? ( PFB_Config::staff_for( $svc['id'], true )[0] ?? '' ) : '';
		if ( ! $svc || ! $staff ) {
			PFB_Mail::$error = 'няма активна услуга със специалист';
			return false;
		}
		$person = PFB_Config::person( $staff );
		$from   = ( new DateTimeImmutable( 'tomorrow 10:00', new DateTimeZone( PFB_Config::TZ ) ) )->getTimestamp();
		$pre    = function ( $args ) {
			$args['subject'] = '[Проба] ' . $args['subject'];
			return $args;
		};
		add_filter( 'wp_mail', $pre );
		if ( 'book' === $key ) {
			self::emails( array( 'name' => 'Мария Иванова', 'phone' => '+359888000000', 'email' => $to, 'pkg' => false, 'time' => '10:00', 'areas' => array(), 'note' => '' ), $svc, $person, $from, array( 'id' => 'proba' ), '', '', true );
		} elseif ( 'remind' === $key ) {
			self::reminder_mail( $staff, array( 'id' => 'proba', 'start' => array( 'dateTime' => gmdate( 'c', $from ) ), 'extendedProperties' => array( 'private' => array( 'pfbEmail' => $to, 'pfbName' => 'Мария Иванова', 'pfbSvc' => $svc['id'] ) ) ) );
		} else {
			self::recall_mail( array( 'e' => $to, 'n' => 'Мария Иванова', 's' => $staff, 'v' => $svc['id'], 'k' => 'recall_m' === $key ? 'm' : 'r' ), 'recall_m' === $key ? 14 : 21 );
		}
		remove_filter( 'wp_mail', $pre );
		return '' === PFB_Mail::$error;
	}

	/* ---------- admin ---------- */

	public static function menu() {
		add_menu_page( 'Записвания', 'Записвания', 'edit_pages', 'pfb', array( __CLASS__, 'page_day' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'pfb', 'Часове за потвърждаване', 'Утрешни часове', 'edit_pages', 'pfb', array( __CLASS__, 'page_day' ) );
		$hits = count( array_filter( PFB_Waitlist::all( 'wait' ), function ( $e ) {
			return ! empty( $e['hits'] ) && empty( $e['seen_by_staff'] );
		} ) );
		add_submenu_page( 'pfb', 'Черен списък', 'Черен списък', 'edit_pages', 'pfb-block', array( __CLASS__, 'page_block' ) );
		add_submenu_page( 'pfb', 'Списък за изчакване', 'Списък за изчакване' . ( $hits ? ' <span class="awaiting-mod">' . $hits . '</span>' : '' ), 'edit_pages', 'pfb-wait', array( __CLASS__, 'page_wait' ) );
		add_submenu_page( 'pfb', 'Услуги и екип', 'Услуги и екип', 'manage_options', 'pfb-team', array( __CLASS__, 'page_team' ) );
		// The same page, opened at "Почивни дни" and "Допълнителни работни дни": easy to miss at the bottom.
		add_submenu_page( 'pfb', 'Почивни и работни дни', 'Почивни и работни дни', 'manage_options', 'pfb-days', array( __CLASS__, 'page_days' ) );
		add_submenu_page( 'pfb', 'Текстове на имейлите', 'Текстове на имейлите', 'manage_options', 'pfb-texts', array( __CLASS__, 'page_texts' ) );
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
		if ( isset( $_GET['msg'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['msg'] ) ) ) . '</p></div>';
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
			// Reminders and the emails after a visit run from WordPress's own timer, which needs visits to the site.
			$tick = (int) get_option( 'pfb_last_tick' );
			$ago  = $tick ? (int) round( ( time() - $tick ) / 60 ) : -1;
			echo '<tr><td>Автоматични имейли (напомняния, след посещение)</td><td>' . ( $tick && $ago <= 60
				? '✅ Последна проверка преди ' . max( 0, $ago ) . ' мин.'
				: '⚠️ ' . ( $tick ? 'Последна проверка преди ' . $ago . ' мин.' : 'Още не са се пускали.' ) . ' Помолете хостинга (или задайте в cPanel → Cron Jobs) на всеки 10 минути: <code>wget -q -O /dev/null ' . esc_html( site_url( 'wp-cron.php' ) ) . '</code>' ) . '</td></tr>';
			// Emails that did not go (the address was wrong, Gmail refused, the mail plugin was off …).
			$fail = array_reverse( PFB_Mail::failed() );
			$week = array_filter( $fail, function ( $f ) { return $f[0] > time() - 7 * DAY_IN_SECONDS; } );
			echo '<tr><td>Имейли до клиенти</td><td>' . ( ! $week ? '✅ Няма неизпратени през последните 7 дни.' : '⚠️ Неизпратени през последните 7 дни: ' . count( $week ) . '<ul style="margin:6px 0 0 18px;list-style:disc">' . implode( '', array_map( function ( $f ) {
				return '<li>' . esc_html( wp_date( 'd.m H:i', $f[0] ) . ' – ' . $f[1] . ' – ' . $f[2] ) . '<br><small>' . esc_html( $f[3] ) . '</small></li>';
			}, array_slice( $week, 0, 10 ) ) ) . '</ul>' ) . '</td></tr>';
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
		echo '<tr><th>Почивни и работни дни</th><td>Отпуски, празници и допълнителни работни дни (напр. освободен кабинет): <a href="' . esc_url( admin_url( 'admin.php?page=pfb-days' ) ) . '">Записвания → Почивни и работни дни</a>.</td></tr>';
		echo '<tr><th><label for="pfb-notify">Имейл за нови часове</label></th><td><input type="email" class="regular-text" id="pfb-notify" name="notify" value="' . esc_attr( $s['notify'] ) . '"></td></tr>';
		echo '<tr><th><label for="pfb-lead">Най-рано след</label></th><td><input type="number" min="0" step="15" id="pfb-lead" name="lead" value="' . esc_attr( $s['lead'] ) . '"> минути от момента</td></tr>';
		echo '<tr><th><label for="pfb-days">Записване до</label></th><td><input type="number" min="1" max="60" id="pfb-days" name="days" value="' . esc_attr( $s['days'] ) . '"> дни напред</td></tr>';
		echo '<tr><th><label for="pfb-thanks">Страница след записване</label></th><td>';
		wp_dropdown_pages( array( 'name' => 'thanks', 'id' => 'pfb-thanks', 'selected' => (int) $s['thanks'], 'show_option_none' => '— Без отделна страница —', 'option_none_value' => 0, 'post_status' => array( 'publish', 'private', 'draft' ) ) );
		echo '<p class="description">След записване клиентът отива на тази страница. Сложете на нея шорткода <code>[physiofix_booking_done]</code>: той показва записания час и бутоните за календара. Адресът ѝ ползвайте за целите в Analytics, Meta и Google Ads. Всяко записване изпраща и събитие <code>pfb_booking</code> към Tag Manager.</p></td></tr>';
		echo '<tr><th>Напомняне по имейл</th><td><label><input type="checkbox" name="remind" value="1"' . checked( ! empty( $s['remind'] ), true, false ) . '> В деня преди часа (след 10:00) изпращаме имейл на клиентите, оставили имейл, с линк за отмяна или преместване.</label></td></tr>';
		echo '<tr><th><label for="pfb-review">Отзив в Google</label></th><td><input type="url" class="large-text" id="pfb-review" name="review" value="' . esc_attr( $s['review'] ) . '" placeholder="https://g.page/r/…/review"><p class="description">Около час след часа клиентите, оставили имейл, получават кратко писмо с молба за отзив и този линк (на един и същ човек най-много веднъж на 4 месеца). Линкът се взима от Google Business Profile → „Поискайте отзиви“ / „Ask for reviews“. Празно поле = писмото е без молба за отзив (след рехабилитация пак се праща с линка за следващ час). Отделни клиенти се изключват с бутона „Изключи имейл за оценка“ в „Утрешни часове“.</p>';
		$no = self::no_review();
		if ( $no ) {
			echo '<p><strong>Без молба за отзив (' . count( $no ) . '):</strong></p><ul style="margin:4px 0 0">';
			foreach ( $no as $who => $x ) {
				echo '<li>' . esc_html( ( $x['n'] ?: 'Клиент' ) . ' – изключен на ' . wp_date( 'd.m.Y', (int) $x['t'] ) ) . ' ' . self::noreview_button( $who, $x['n'], true ) . '</li>'; // phpcs:ignore -- escaped inside.
			}
			echo '</ul>' . self::noreview_script(); // phpcs:ignore -- built from escaped parts.
		}
		echo '</td></tr>';
		echo '<tr><th>Ръчно записани часове</th><td><label><input type="checkbox" name="manual" value="1"' . checked( ! empty( $s['manual'] ), true, false ) . '> Имейли и за часове, въведени ръчно в календара</label><p class="description">Ако в заглавието на ръчно въведен час има телефона на човек, който някога се е записал онлайн с имейл, той получава същите имейли като при онлайн час: напомняне, писмо след посещението, „Как сте?“. За човек, който не се е записвал онлайн, напишете в описанието на събитието <code>Имейл: адрес@abv.bg</code>. Телефонът може да е 0888…, +359… или чуждестранен с + отпред. Познати клиенти с имейл: ' . count( self::clients() ) . '.</p></td></tr>';
		echo '<tr><th><label for="pfb-recall">Писмо „Как сте?“</label></th><td><input type="number" min="0" max="90" class="small-text" id="pfb-recall" name="recall" value="' . esc_attr( $s['recall'] ) . '"> дни след рехабилитация &nbsp; <input type="number" min="0" max="90" class="small-text" name="recall_m" value="' . esc_attr( $s['recall_m'] ) . '"> дни след масаж<p class="description">Толкова дни след посещение клиентът, оставил имейл, получава кратко писмо с бутон за нов час при същия специалист: след рехабилитация (или консултация) – „Как се чувствате?“, след масаж – „Време ли е за следващия масаж?“. Не се праща, ако човекът вече има записан следващ час в календара (онлайн или по телефона). 0 = не се праща.</p></td></tr>';
		echo '<tr><th><label for="pfb-noshow">Черен списък</label></th><td>Блокирай онлайн записването след <input type="number" min="0" max="10" class="small-text" id="pfb-noshow" name="noshow" value="' . esc_attr( $s['noshow'] ) . '"> неявявания за 12 месеца<p class="description">Неявяванията се отбелязват с бутона „Не дойде“ в „Утрешни часове“ (бутоните „Днес“ и „Предишен ден“). Блокираният човек вижда във формата, че трябва да се обади, за да запишете часа по телефона. Списъкът и ръчното добавяне са в „Черен списък“. 0 = никой не се блокира сам, само ръчно.</p></td></tr>';
		$subs = PFB_News::subscribers( self::clients() );
		$last = get_option( 'pfb_brevo_last' );
		$nurl = wp_nonce_url( admin_url( 'admin-post.php?action=pfb_news' ), 'pfb_news' );
		echo '<tr><th>Бюлетин (Brevo)</th><td>';
		echo '<p><strong>Абонирани: ' . count( $subs ) . '</strong> – клиенти, отметнали във формата „Искам да получавам новини, промоции и ваучери“. <a class="button" href="' . esc_url( $nurl . '&do=csv' ) . '">Изтегли списъка (CSV)</a>';
		if ( get_option( PFB_News::KEY ) ) {
			echo ' <a class="button" href="' . esc_url( $nurl . '&do=sync' ) . '">Изпрати всички към Brevo</a></p>';
			echo '<p>✅ Свързан с Brevo.' . ( is_array( $last ) ? ' Последно: ' . esc_html( wp_date( 'j.m H:i', $last['t'] ) ) . ' – ' . ( $last['err'] ? '❌ ' . esc_html( $last['err'] ) : '✅ изпратени ' . (int) $last['sent'] ) : '' ) . ' <label><input type="checkbox" name="brevo_off" value="1"> Прекъсни връзката</label></p><details><summary>Смяна на ключа</summary>';
		} else {
			echo '</p>';
		}
		echo '<p><input type="password" class="regular-text" name="brevo_key" autocomplete="off" placeholder="API ключ от Brevo (xkeysib-…)"> &nbsp; Списък №: <input type="number" min="0" class="small-text" name="brevo_list" value="' . esc_attr( $s['brevo_list'] ?: '' ) . '"></p>';
		echo get_option( PFB_News::KEY ) ? '</details>' : '';
		echo '<p class="description">Всеки нов абонат отива автоматично в Brevo с име, имейл и полето PFB_USLUGI („рехабилитация“, „масаж“ или двете), за да пращате оферти само на една група. Ключ: Brevo → горе вдясно името ви → SMTP &amp; API → API Keys → Generate. Списък: Contacts → Lists → Add a list (напр. „PhysioFix клиенти“), номерът му е в колоната ID. Отписването и статистиката са в Brevo. Ключът се пази само в сайта и не се показва след запазване.</p></td></tr>';
		echo '<tr><th><label for="pfb-viber">Съобщение за Viber</label></th><td><textarea id="pfb-viber" name="viber" rows="4" class="large-text">' . esc_textarea( $s['viber'] ) . '</textarea><p class="description">Може да ползвате {име}, {дата}, {час}, {специалист}.</p></td></tr>';
		echo '</table>';
		submit_button( 'Запази' );
		echo '</form>';
		echo '<h2 id="pfb-import">Внос на клиенти от старата платформа</h2><form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'pfb_import' );
		echo '<input type="hidden" name="action" value="pfb_import"><table class="form-table" role="presentation"><tr><th>Файл (CSV)</th><td><input type="file" name="clients" accept=".csv,text/csv"><p class="description">Експорт на клиентите от старата платформа или таблица от Excel, запазена като CSV. Първият ред с имената на колоните: <code>Имейл</code> (или Email), <code>Име</code> (или Name / First name + Last name), <code>Телефон</code> (или Phone). Редове без имейл се пропускат. Ако човек вече се е записвал онлайн с друг имейл, остава онлайн имейлът. Файлът не се пази в сайта.</p></td></tr>';
		echo '<tr><th>Съгласие</th><td><label><input type="checkbox" name="consent" value="1"> Всички в този файл са дали съгласие да получават новини и промоции</label> &nbsp; от дата <input type="date" name="since"><p class="description">Отметнете само ако съгласието им е записано (напр. в старата платформа или писмено). Тогава влизат и в бюлетина (и в Brevo, ако е свързан). Без отметка само се запомнят, за да получават напомняния за ръчно записани часове.</p></td></tr></table>';
		submit_button( 'Внеси', 'secondary' );
		echo '</form><p>Страницата за записване: сложете шорткода <code>[physiofix_booking]</code> на страницата /booking вместо Bookly.</p></div>';
	}

	/**
	 * "Внос на клиенти": the list from the old platform. Everyone is remembered by phone (so hand-written
	 * times get the emails); with "съгласие" ticked, they also join the newsletter from that date.
	 * An email already known from an online booking is kept.
	 */
	public static function import_clients() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'pfb_import' ) ) {
			wp_die( 'Нямате права.' );
		}
		$back = admin_url( 'admin.php?page=pfb-settings' );
		$file = $_FILES['clients']['tmp_name'] ?? ''; // phpcs:ignore -- read only, never stored.
		if ( ! $file || ! is_uploaded_file( $file ) ) {
			wp_safe_redirect( add_query_arg( 'err', rawurlencode( 'Изберете файл (CSV).' ), $back ) );
			exit;
		}
		$raw = (string) file_get_contents( $file );
		if ( ! preg_match( '//u', $raw ) ) {
			$raw = mb_convert_encoding( $raw, 'UTF-8', 'Windows-1251' ); // Excel's "CSV" in Bulgarian
		}
		list( $rows, $skip ) = PFB_News::parse( $raw );
		if ( ! $rows ) {
			wp_safe_redirect( add_query_arg( 'err', rawurlencode( 'Не намерихме имейли във файла. Първият ред трябва да има колона „Имейл“ (или Email).' ), $back ) );
			exit;
		}
		$news = ! empty( $_POST['consent'] );
		$when = strtotime( sanitize_text_field( wp_unslash( $_POST['since'] ?? '' ) ) . ' 12:00' ) ?: time();
		$c    = self::clients();
		$byem = array();
		foreach ( $c as $k => $row ) {
			$byem[ $row['e'] ?? '' ] = $k;
		}
		$add  = array();
		foreach ( $rows as $r ) {
			$key = $r['p'] ?: ( $byem[ $r['e'] ] ?? 'mail:' . $r['e'] );
			$row = $c[ $key ] ?? array();
			if ( isset( $c[ $key ] ) && ( $row['e'] ?? '' ) !== $r['e'] && ! empty( $row['e'] ) ) {
				continue; // this phone already has another email from an online booking: keep it
			}
			$row = array( 'e' => $r['e'], 'n' => ( $row['n'] ?? '' ) ?: $r['n'], 't' => $row['t'] ?? time() ) + $row;
			if ( $news && empty( $row['news'] ) ) {
				$row['news'] = $when;
				$row['src']  = 'import';
			}
			$c[ $key ]  = $row;
			$add[]      = $row;
			$byem[ $r['e'] ] = $key;
		}
		update_option( 'pfb_clients', $c, false );
		$msg = 'Внесени: ' . count( $add ) . ( $skip ? ', пропуснати без имейл: ' . $skip : '' ) . '.';
		if ( $news && get_option( PFB_News::KEY ) ) {
			list( $sent, $err ) = PFB_News::sync( array_filter( $add, function ( $r ) { return ! empty( $r['news'] ); } ), self::settings()['brevo_list'] );
			$msg .= $err ? ' ' . $err : ' Изпратени към Brevo: ' . $sent . '.';
		}
		wp_safe_redirect( add_query_arg( 'msg', rawurlencode( $msg ), $back ) );
		exit;
	}

	/** "Изтегли списъка (CSV)" and "Изпрати всички към Brevo". */
	public static function news_action() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'pfb_news' ) ) {
			wp_die( 'Нямате права.' );
		}
		$subs = PFB_News::subscribers( self::clients() );
		if ( 'csv' === ( $_GET['do'] ?? '' ) ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="physiofix-abonati-' . gmdate( 'Y-m-d' ) . '.csv"' );
			echo PFB_News::csv( $subs ); // phpcs:ignore -- CSV, cells quoted.
			exit;
		}
		@set_time_limit( 300 ); // phpcs:ignore
		list( $sent, $err ) = PFB_News::sync( $subs, self::settings()['brevo_list'] );
		$back = admin_url( 'admin.php?page=pfb-settings' );
		wp_safe_redirect( $err ? add_query_arg( 'err', rawurlencode( $err ), $back ) : add_query_arg( 'saved', 1, $back ) );
		exit;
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
		$bk = isset( $_POST['brevo_key'] ) ? sanitize_text_field( wp_unslash( $_POST['brevo_key'] ) ) : '';
		if ( '' !== $bk ) {
			update_option( PFB_News::KEY, $bk, false );
			PFB_News::setup();
		}
		if ( ! empty( $_POST['brevo_off'] ) ) {
			delete_option( PFB_News::KEY );
		}
		update_option(
			self::OPT,
			array(
				'notify'    => sanitize_email( wp_unslash( $_POST['notify'] ?? '' ) ),
				'lead'      => max( 0, (int) ( $_POST['lead'] ?? 120 ) ),
				'days'      => min( 60, max( 1, (int) ( $_POST['days'] ?? 21 ) ) ),
				'thanks'    => absint( $_POST['thanks'] ?? 0 ),
				'remind'    => empty( $_POST['remind'] ) ? 0 : 1,
				'review'    => esc_url_raw( trim( wp_unslash( $_POST['review'] ?? '' ) ), array( 'https' ) ),
				'recall'    => min( 90, max( 0, (int) ( $_POST['recall'] ?? 21 ) ) ),
				'recall_m'  => min( 90, max( 0, (int) ( $_POST['recall_m'] ?? 14 ) ) ),
				'noshow'    => min( 10, max( 0, (int) ( $_POST['noshow'] ?? 2 ) ) ),
				'manual'    => empty( $_POST['manual'] ) ? 0 : 1,
				'brevo_list' => absint( $_POST['brevo_list'] ?? 0 ),
				'viber'     => sanitize_textarea_field( wp_unslash( $_POST['viber'] ?? '' ) ),
			),
			false
		);
		delete_transient( 'pfb_busy' );
		wp_safe_redirect( add_query_arg( 'saved', 1, $back ) );
		exit;
	}

	/** "Услуги и екип": services, prices, people, who does what, hours and days off. */
	public static function page_days() {
		self::page_team( 'pfb-days' );
	}

	public static function page_team( $jump = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$jump = 'pfb-days' === $jump ? 'pfb-days' : '';
		wp_enqueue_media();
		// Written into the page itself: no cached old copy can ever be used after an update.
		wp_register_script( 'pfb-admin', false, array(), PFB_VERSION, true );
		wp_enqueue_script( 'pfb-admin' );
		wp_add_inline_script( 'pfb-admin', 'window.PFB_TEAM=' . wp_json_encode( array_merge( PFB_Config::get(), array( 'cats' => PFB_Config::cats() ) ) ) . ';window.PFB_ICONS=' . wp_json_encode( PFB_Config::ICONS ) . ';window.PFB_JUMP=' . wp_json_encode( $jump ) . ";\n" . file_get_contents( PFB_DIR . 'assets/admin-team.js' ) ); // phpcs:ignore -- own file.
		wp_register_style( 'pfb-admin', false, array(), PFB_VERSION );
		wp_enqueue_style( 'pfb-admin' );
		wp_add_inline_style( 'pfb-admin', file_get_contents( PFB_DIR . 'assets/admin-team.css' ) ); // phpcs:ignore -- own file.
		echo '<div class="wrap"><h1>' . ( $jump ? 'Почивни и работни дни' : 'Услуги и екип' ) . '</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Запазено. Промените вече се виждат на страницата за записване.</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="pfb-team-form">';
		wp_nonce_field( 'pfb_save_team' );
		echo '<input type="hidden" name="action" value="pfb_save_team"><input type="hidden" name="config" id="pfb-config"><input type="hidden" name="back" value="' . esc_attr( $jump ? 'pfb-days' : 'pfb-team' ) . '">';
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
		$back = 'pfb-days' === ( $_POST['back'] ?? '' ) ? 'pfb-days' : 'pfb-team'; // phpcs:ignore -- compared to fixed values.
		wp_safe_redirect( admin_url( 'admin.php?page=' . $back . '&saved=1' ) );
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
		echo '<a class="button" href="' . esc_url( add_query_arg( 'd', self::now()->format( 'Y-m-d' ), $url ) ) . '">Днес</a> ';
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
				foreach ( self::events( $g, $id, $cal, $day, $day->modify( '+1 day' ) ) as $ev ) {
					$r = PFB_Booking::from_event( $ev );
					if ( $r ) {
						$r['staff'] = PFB_Config::person( $id )['n'];
						$r['sid']   = $id;
						$r['mail']  = ! empty( $ev['extendedProperties']['private']['pfb'] ) ? strtolower( PFB_Booking::email_of( $ev ) ) : '';
						$r['to']    = PFB_Booking::email_of( $ev );
						$r['who_n'] = (string) ( $ev['extendedProperties']['private']['pfbName'] ?? $r['name'] );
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
		echo '<table class="widefat striped pfb-table"><thead><tr><th>Час</th><th>Клиент и услуга</th><th>Специалист</th><th>Действие</th><th>Потвърден</th><th>Напомняне по имейл</th><th>Неявяване</th>' . ( $s['review'] ? '<th>Отзив в Google</th>' : '' ) . '</tr></thead><tbody>';
		$no     = self::no_review();
		$rem    = self::reminded();
		$miss   = PFB_Block::missed();
		$soon   = $day->format( 'Y-m-d' ) === self::now()->modify( '+1 day' )->format( 'Y-m-d' );
		$later  = $day > self::now()->modify( '+1 day' );
		$asked  = (array) ( get_option( 'pfb_reviewed' )['who'] ?? array() );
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
			echo '<a class="button" href="tel:' . esc_attr( $r['phone'] ) . '">Обади се</a>' . self::cancel_button( $r ) . '</td>';
			echo '<td><input type="checkbox" class="pfb-confirm" data-id="' . esc_attr( $r['id'] ) . '" aria-label="Потвърден"' . checked( isset( $ok[ $r['id'] ] ), true, false ) . '></td>';
			echo '<td>' . self::remind_cell( $rem[ $r['id'] ] ?? null, $r['to'], $soon, $later, ! empty( $s['remind'] ) ) . '</td>'; // phpcs:ignore -- escaped inside.
			echo '<td>' . self::noshow_cell( $r, isset( $miss[ $r['id'] ] ) ) . '</td>'; // phpcs:ignore -- escaped inside.
			if ( $s['review'] ) {
				$who = $r['mail'] ? md5( $r['mail'] ) : '';
				echo '<td>';
				if ( ! $who ) {
					echo '<span class="description">Без имейл</span>';
				} else {
					$off = isset( $no[ $who ] );
					echo self::noreview_button( $who, $r['who_n'], $off ); // phpcs:ignore -- escaped inside.
					$when = (int) ( $asked[ $who ] ?? 0 );
					echo '<span class="description pfb-nr-note">' . esc_html( $off ? 'Няма да получи молба за отзив.' : ( $when ? 'Молба е изпратена на ' . wp_date( 'd.m', $when ) . ' (нова – не по-рано от 4 месеца).' : '' ) ) . '</span>';
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">„Копирай текст“ копира напомнянето. После „Viber“ отваря чата с клиента: поставете текста и изпратете. „Не дойде“ (за започнали часове) брои неявяванията – след определен брой човекът влиза в „Черен списък“. „Отмени и уведоми“ изтрива бъдещ час от календара и праща на клиента имейл с причината (ако я напишете) и бутон за нов час.</p>' . self::noshow_script() . self::cancel_script(); // phpcs:ignore -- built from escaped parts.
		if ( $s['review'] ) {
			echo '<p class="description">„Изключи имейл за оценка“: този клиент никога няма да получава молба за отзив (писмото след часа с линк за следващо посещение остава). Молбата тръгва около час след края на часа – изключете я преди това. Списъкът с изключените е в „Настройки“.</p>';
			echo self::noreview_script(); // phpcs:ignore -- built from escaped parts.
		}
		echo '</div>';
		$nonce = wp_create_nonce( 'pfb_confirm' );
		?>
		<style>.pfb-table td{vertical-align:middle}.pfb-ok td{background:#e8f5e9!important}.pfb-act .button{margin:2px 0}.pfb-confirm{width:22px!important;height:22px!important}.pfb-rm{font-weight:600}.pfb-rm.ok{color:#1e7b34}.pfb-rm.bad{color:#b32d2e}</style>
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

	public static function page_wait() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return;
		}
		$wait = PFB_Waitlist::all( 'wait' );
		$past = array_diff_key( PFB_Waitlist::all(), $wait );
		$tz   = new DateTimeZone( PFB_Config::TZ );
		$now  = self::now()->format( 'Y-m-d H:i' );
		$act  = function ( $id, $do, $label, $cls = 'button' ) {
			return '<a class="' . $cls . '" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pfb_wait&do=' . $do . '&id=' . $id ), 'pfb_wait' ) ) . '">' . esc_html( $label ) . '</a> ';
		};
		echo '<div class="wrap"><h1>Списък за изчакване</h1>';
		echo '<p>Хората тук чакат час, който още не е свободен. На всеки 10 минути проверяваме календарите. Когато се освободи подходящ час, клиентът получава имейл с линк (ако е оставил имейл), а вие – имейл, и редът светва в зелено. Часът е за първия, който го запише.</p>';
		echo '<p>' . $act( 0, 'check', 'Провери сега' ) . '</p>';
		if ( ! $wait ) {
			echo '<p><em>Никой не чака в момента.</em></p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>Клиент</th><th>Иска</th><th>Освободени часове</th><th>Действие</th></tr></thead><tbody>';
			foreach ( $wait as $id => $e ) {
				$svc  = PFB_Config::service( $e['svc'] );
				$who  = 'any' === $e['staff'] ? 'всеки специалист' : ( PFB_Config::person( $e['staff'] )['n'] ?? $e['staff'] );
				$part = $e['parts'] ? implode( ', ', array_intersect_key( PFB_Waitlist::PARTS, array_flip( $e['parts'] ) ) ) : 'по всяко време';
				$open = array_filter( $e['hits'], function ( $h ) use ( $now ) {
					list( , $date, $time ) = PFB_Waitlist::split( $h[0] );
					return $date . ' ' . $time > $now;
				} );
				$msg  = '';
				if ( $open ) {
					$first = reset( $open )[0];
					$msg   = 'Здравейте, ' . $e['name'] . '! Освободи се час за ' . ( $svc['n'] ?? '' ) . ': ' . PFB_Waitlist::label( $first ) . ' в PhysioFix. Искате ли да го запазим за вас?';
				}
				echo '<tr' . ( $open ? ' style="background:#e8f5e9"' : '' ) . '>';
				echo '<td><strong>' . esc_html( $e['name'] ) . '</strong><br>' . esc_html( $e['phone'] ) . ( $e['email'] ? '<br><span class="description">' . esc_html( $e['email'] ) . '</span>' : '<br><span class="description">без имейл</span>' ) . '<br><span class="description">записан ' . esc_html( wp_date( 'j.m H:i', $e['created'], $tz ) ) . '</span></td>';
				echo '<td>' . esc_html( $svc['n'] ?? $e['svc'] ) . '<br>при ' . esc_html( $who ) . '<br>до ' . esc_html( PFB_Booking::bg_date( DateTimeImmutable::createFromFormat( '!Y-m-d', $e['until'], $tz )->getTimestamp() ) ) . ', ' . esc_html( $part );
				echo ! empty( $e['before'] ) ? '<br><strong>Има час ' . esc_html( PFB_Booking::bg_date( $e['before'] ) . ', ' . wp_date( 'H:i', $e['before'], $tz ) ) . '</strong> – иска по-ранен, преместете го ръчно.' : '';
				echo '</td><td>';
				echo $open ? implode( '<br>', array_map( function ( $h ) {
					return esc_html( PFB_Waitlist::label( $h[0] ) );
				}, array_slice( $open, -5 ) ) ) : '<span class="description">още няма</span>';
				echo '</td><td>';
				if ( $msg ) {
					echo '<button type="button" class="button pfb-copy" data-msg="' . esc_attr( $msg ) . '">Копирай текст</button> ';
				}
				echo '<a class="button button-primary" href="viber://chat?number=' . esc_attr( rawurlencode( $e['phone'] ) ) . '">Viber</a> ';
				echo '<a class="button" href="tel:' . esc_attr( $e['phone'] ) . '">Обади се</a><br>';
				echo $act( $id, 'done', 'Готово, записан е' ) . $act( $id, 'delete', 'Изтрий' );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $past ) {
			$names = array( 'done' => 'готово', 'booked' => 'записа се сам', 'expired' => 'изтече', 'stopped' => 'отказа известията' );
			echo '<h2>Приключени (пазят се 30 дни)</h2><table class="widefat striped"><tbody>';
			foreach ( $past as $id => $e ) {
				$svc = PFB_Config::service( $e['svc'] );
				echo '<tr><td>' . esc_html( $e['name'] . ', ' . $e['phone'] ) . '</td><td>' . esc_html( $svc['n'] ?? $e['svc'] ) . '</td><td>' . esc_html( $names[ $e['status'] ] ?? $e['status'] ) . '</td><td>' . $act( $id, 'delete', 'Изтрий' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
		?>
		<script>
		document.querySelectorAll('.pfb-copy').forEach(function(b){b.addEventListener('click',function(){
			navigator.clipboard.writeText(b.dataset.msg).then(function(){var t=b.textContent;b.textContent='Копирано ✓';setTimeout(function(){b.textContent=t},1500)});
		})});
		</script>
		<?php
		// The badge in the menu counts only news the reception has not seen yet.
		foreach ( $wait as $id => $e ) {
			if ( ! empty( $e['hits'] ) && empty( $e['seen_by_staff'] ) ) {
				$e['seen_by_staff'] = 1;
				PFB_Waitlist::save( $id, $e );
			}
		}
	}

	public static function wait_action() {
		if ( ! current_user_can( 'edit_pages' ) || ! check_admin_referer( 'pfb_wait' ) ) {
			wp_die( 'Нямате права.' );
		}
		$id = absint( $_GET['id'] ?? 0 );
		$do = sanitize_key( $_GET['do'] ?? '' );
		$n  = null;
		if ( 'check' === $do ) {
			$n = self::wait_check();
		} elseif ( $id && PFB_Waitlist::TYPE === get_post_type( $id ) ) {
			'delete' === $do ? wp_delete_post( $id, true ) : PFB_Waitlist::close( $id, 'done' );
		}
		wp_safe_redirect( add_query_arg( null === $n ? array() : array( 'found' => $n ), admin_url( 'admin.php?page=pfb-wait' ) ) );
		exit;
	}

	/** People who never get the review request: md5(email) => [ n => name, t => when ]. */
	public static function no_review() {
		$n = get_option( 'pfb_no_review' );
		return is_array( $n ) ? $n : array();
	}

	public static function ajax_noreview() {
		check_ajax_referer( 'pfb_noreview' );
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( null, 403 );
		}
		$who = preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['who'] ?? '' ) );
		if ( 32 !== strlen( $who ) ) {
			wp_send_json_error( null, 400 );
		}
		$no = self::no_review();
		if ( ! empty( $_POST['off'] ) ) {
			$no[ $who ] = array( 'n' => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ), 't' => time() );
		} else {
			unset( $no[ $who ] );
		}
		update_option( 'pfb_no_review', $no, false );
		wp_send_json_success();
	}

	/** The button "Изключи / Включи имейл за оценка", and the script behind it (once a page). */
	private static function noreview_button( $who, $name, $off ) {
		return '<button type="button" class="button pfb-nr' . ( $off ? ' pfb-nr-off' : '' ) . '" data-who="' . esc_attr( $who ) . '" data-name="' . esc_attr( $name ) . '">' . ( $off ? 'Включи имейл за оценка' : 'Изключи имейл за оценка' ) . '</button>';
	}

	private static function noreview_script() {
		$nonce = wp_create_nonce( 'pfb_noreview' );
		return '<style>.pfb-nr-off{border-color:#b32d2e!important;color:#b32d2e!important}.pfb-nr-note{display:block;margin-top:4px;font-size:12px}</style><script>document.querySelectorAll(".pfb-nr").forEach(function(b){b.addEventListener("click",function(){'
			. 'var off=!b.classList.contains("pfb-nr-off"),f=new FormData();f.append("action","pfb_noreview");f.append("_ajax_nonce",' . wp_json_encode( $nonce ) . ');f.append("who",b.dataset.who);f.append("name",b.dataset.name);f.append("off",off?1:0);b.disabled=true;'
			. 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){b.disabled=false;if(!j.success)return;'
			. 'document.querySelectorAll(".pfb-nr[data-who=\""+b.dataset.who+"\"]").forEach(function(x){x.classList.toggle("pfb-nr-off",off);x.textContent=off?"Включи имейл за оценка":"Изключи имейл за оценка";var n=x.parentNode.querySelector(".pfb-nr-note");if(n)n.textContent=off?"Няма да получи молба за отзив.":"";});'
			. '},function(){b.disabled=false;});});});</script>';
	}

	/** "Не дойде" for a visit that has started; the person's count and block state under it. */
	private static function noshow_cell( array $r, $on ) {
		if ( $r['start'] > time() ) {
			return '<span class="description">–</span>';
		}
		$blk  = PFB_Block::hit( $r['phone'], $r['to'] );
		$c    = PFB_Block::count( $r['phone'], $r['to'] );
		$note = $blk ? '⛔ В черния списък' : ( $c ? 'Неявявания: ' . $c : '' );
		return '<button type="button" class="button pfb-ns' . ( $on ? ' pfb-ns-on' : '' ) . '" data-id="' . esc_attr( $r['id'] ) . '" data-phone="' . esc_attr( $r['phone'] ) . '" data-mail="' . esc_attr( $r['to'] ) . '" data-name="' . esc_attr( $r['who_n'] ) . '" data-start="' . (int) $r['start'] . '" data-on="' . ( $on ? '1' : '' ) . '">' . ( $on ? '✗ Не дойде' : 'Не дойде' ) . '</button>'
			. '<br><span class="description pfb-ns-note">' . esc_html( $note ) . '</span>';
	}

	private static function noshow_script() {
		return '<style>.pfb-ns-on{color:#b32d2e!important;border-color:#b32d2e!important;font-weight:600}</style><script>document.querySelectorAll(".pfb-ns").forEach(function(b){b.addEventListener("click",function(){'
			. 'var on=!b.dataset.on;if(on&&!confirm("Да отбележим ли, че "+(b.dataset.name||"клиентът")+" не е дошъл?"))return;b.disabled=true;var f=new FormData();'
			. 'f.append("action","pfb_noshow");f.append("_ajax_nonce",' . wp_json_encode( wp_create_nonce( 'pfb_noshow' ) ) . ');["id","phone","mail","name","start"].forEach(function(k){f.append(k,b.dataset[k]||"")});f.append("on",on?"1":"");'
			. 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){b.disabled=false;if(!j.success)return;'
			. 'b.dataset.on=on?"1":"";b.classList.toggle("pfb-ns-on",on);b.textContent=on?"✗ Не дойде":"Не дойде";var n=b.parentNode.querySelector(".pfb-ns-note");'
			. 'n.textContent=j.data.blocked?(j.data.now?"⛔ Блокиран: "+j.data.count+" неявявания":"⛔ В черния списък"):(j.data.count?"Неявявания: "+j.data.count:"");'
			. '},function(){b.disabled=false;});});});</script>';
	}

	/** "Отмени и уведоми" for a future row: a reason field opens under it. */
	private static function cancel_button( array $r ) {
		if ( $r['start'] <= time() ) {
			return '';
		}
		return ' <button type="button" class="button pfb-cx" data-staff="' . esc_attr( $r['sid'] ) . '" data-id="' . esc_attr( $r['id'] ) . '">Отмени и уведоми</button>'
			. '<div class="pfb-cx-box" hidden><label>Причина <span class="description">(по желание, ще я види клиентът)</span><br><textarea rows="2" maxlength="300" placeholder="напр. Специалистът е болен."></textarea></label>'
			. '<br><button type="button" class="button button-primary pfb-cx-go">Отмени часа' . ( $r['to'] ? ' и изпрати имейл' : '' ) . '</button> <button type="button" class="button-link pfb-cx-no">Откажи</button>'
			. '<p class="description">' . esc_html( $r['to'] ? 'Имейлът отива до ' . $r['to'] . '.' : 'Клиентът няма имейл – след отмяната ще получите готов текст за Viber.' ) . '</p></div>';
	}

	private static function cancel_script() {
		return '<style>.pfb-cx-box{margin-top:8px;padding:10px;background:#fff;border:1px solid #dcdcde;border-radius:6px;max-width:360px}.pfb-cx-box textarea{width:100%}.pfb-cx-done td{opacity:.5;text-decoration:line-through}.pfb-cx-done td:last-child,.pfb-cx-done .pfb-cx-msg{text-decoration:none;opacity:1}</style><script>document.querySelectorAll(".pfb-cx").forEach(function(b){var box=b.parentNode.querySelector(".pfb-cx-box");'
			. 'b.addEventListener("click",function(){box.hidden=!box.hidden;if(!box.hidden)box.querySelector("textarea").focus();});'
			. 'box.querySelector(".pfb-cx-no").addEventListener("click",function(){box.hidden=true;});'
			. 'box.querySelector(".pfb-cx-go").addEventListener("click",function(){var g=this;if(!confirm("Да отменим ли часа? Изтрива се от календара."))return;g.disabled=true;var f=new FormData();'
			. 'f.append("action","pfb_cancel");f.append("_ajax_nonce",' . wp_json_encode( wp_create_nonce( 'pfb_cancel' ) ) . ');f.append("staff",b.dataset.staff);f.append("id",b.dataset.id);f.append("reason",box.querySelector("textarea").value);'
			. 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){g.disabled=false;'
			. 'if(!j.success){alert(j.data||"Часът не можа да се отмени.");return;}var tr=b.closest("tr");tr.classList.add("pfb-cx-done");'
			. 'var d=j.data,m=document.createElement("div");m.className="pfb-cx-msg";m.innerHTML="<p><strong>Отменен.</strong> </p>";m.firstChild.appendChild(document.createTextNode(d.msg));'
			. 'if(d.phone){var c=document.createElement("button");c.type="button";c.className="button"+(d.need?" button-primary":"");c.textContent="Копирай текст за отмяната";c.onclick=function(){navigator.clipboard.writeText(d.viber).then(function(){c.textContent="Копирано ✓";});};'
			. 'var v=document.createElement("a");v.className="button";v.textContent="Viber";v.href="viber://chat?number="+encodeURIComponent(d.phone);m.appendChild(c);m.appendChild(document.createTextNode(" "));m.appendChild(v);}'
			. 'box.replaceWith(m);b.remove();},function(){g.disabled=false;alert("Няма връзка.");});});});</script>';
	}

	public static function ajax_cancel() {
		check_ajax_referer( 'pfb_cancel' );
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( 'Нямате права.', 403 );
		}
		$staff  = sanitize_key( wp_unslash( $_POST['staff'] ?? '' ) );
		$id     = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) );
		$reason = trim( sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
		$reason = mb_substr( $reason, 0, 300 );
		$cals   = self::calendars();
		if ( ! isset( $cals[ $staff ] ) || ! $id ) {
			wp_send_json_error( 'Часът не е намерен.' );
		}
		try {
			$ev = self::google()->get( $cals[ $staff ], $id );
			if ( ! $ev || 'cancelled' === ( $ev['status'] ?? '' ) ) {
				wp_send_json_error( 'Часът вече е изтрит от календара.' );
			}
			if ( ! empty( self::settings()['manual'] ) ) {
				$ev = PFB_Booking::adopt( array( $ev ), self::clients(), $staff )[0] ?? $ev;
			}
			self::google()->delete( $cals[ $staff ], $id );
		} catch ( Exception $e ) {
			wp_send_json_error( 'Часът не можа да се отмени: ' . $e->getMessage() );
		}
		delete_transient( 'pfb_busy' );
		delete_transient( 'pfb_blk_visits' );
		$priv  = $ev['extendedProperties']['private'] ?? array();
		$row   = PFB_Booking::from_event( $ev );
		$svc   = PFB_Config::service( ( $priv['pfbSvc'] ?? '' ) ?: PFB_Booking::guess_service( (string) ( $ev['summary'] ?? '' ), '' ) );
		$p     = PFB_Config::person( $staff );
		$ts    = strtotime( $ev['start']['dateTime'] ?? 'now' );
		$when  = PFB_Booking::bg_date( $ts ) . ', ' . ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->format( 'H:i' ) . ' ч.';
		$what  = ( $svc ? $svc['n'] : 'Час' ) . ' при ' . $p['n'] . ', ' . $when;
		$email = PFB_Booking::email_of( $ev );
		$name  = (string) ( $priv['pfbName'] ?? '' );
		$first = $name ? preg_split( '/\s+/u', $name )[0] : '';
		$sent  = false;
		if ( $email ) {
			$s    = self::settings();
			$book = get_option( 'pfb_page', home_url( '/' ) );
			$body = 'Здравейте' . ( $first ? ', ' . $first : '' ) . "!\n\nЗа съжаление се налага да отменим часа ви: " . rtrim( $what, '.' ) . '.'
				. ( '' !== $reason ? "\n\nПричина: " . $reason : '' )
				. "\n\nИзвиняваме се за неудобството. Когато ви е удобно, запазете нов час онлайн или ни се обадете на 0884 025 333:\n" . $book
				. "\n\nБъдете здрави!\nЕкипът на PhysioFix";
			$sent = PFB_Mail::send( $email, 'Отменен час в PhysioFix – ' . $when, $body, $s['notify'] ? array( 'Reply-To: PhysioFix <' . $s['notify'] . '>' ) : array(), array( $book => array( 'Запазете нов час', 'go' ) ) );
		}
		try {
			self::wait_check();
		} catch ( Exception $e ) {
			error_log( 'PhysioFix waiting list: ' . $e->getMessage() );
		}
		$phone = $row['phone'] ?? '';
		$vname = $first ? $first : ( $row['name'] ?? '' );
		$viber = 'Здравейте' . ( $vname ? ', ' . $vname : '' ) . '! За съжаление се налага да отменим часа ви в PhysioFix при ' . $p['n'] . ' – ' . $when
			. ( '' !== $reason ? ' Причина: ' . rtrim( $reason, '.' ) . '.' : '' )
			. ' Извиняваме се за неудобството! Когато ви е удобно, запишете нов час на ' . preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( get_option( 'pfb_page', home_url( '/' ) ) ) ) . ' или ни се обадете на 0884 025 333.';
		wp_send_json_success(
			array(
				'msg'   => $sent ? 'Изпратихме имейл до ' . $email . '.'
					: ( $email ? 'Имейлът до ' . $email . ' не тръгна – пишете на клиента по Viber.' : 'Клиентът няма имейл – пишете му по Viber:' ),
				'viber' => $viber,
				'phone' => $phone,
				'need'  => ! $sent,
			)
		);
	}

	public static function ajax_noshow() {
		check_ajax_referer( 'pfb_noshow' );
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( null, 403 );
		}
		$f      = function ( $k ) { return sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ); };
		$before = (bool) PFB_Block::hit( $f( 'phone' ), $f( 'mail' ) );
		$res    = PFB_Block::mark( $f( 'id' ), $f( 'phone' ), $f( 'mail' ), $f( 'name' ), (int) $f( 'start' ), '' !== $f( 'on' ), (int) self::settings()['noshow'] );
		wp_send_json_success( $res + array( 'now' => ! $before && $res['blocked'] ) );
	}

	public static function page_block() {
		$url = admin_url( 'admin-post.php' );
		$n   = (int) self::settings()['noshow'];
		echo '<div class="wrap"><h1>Черен списък</h1>';
		$done = sanitize_key( $_GET['done'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $done ) {
			$msg = array( 'add' => 'Добавен в черния списък.', 'bad' => 'Напишете валиден телефон или имейл.', 'del' => 'Премахнат от черния списък. Неявяванията му се броят отначало.' );
			echo '<div class="notice notice-' . ( 'bad' === $done ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msg[ $done ] ?? '' ) . '</p></div>';
		}
		echo '<p>Хората в списъка не могат да запазят час онлайн. Във формата виждат учтиво съобщение да се обадят на 0884 025 333, за да запишете часа им по телефона. Разпознават се по телефон (както и да е изписан) и по имейл.</p>';
		echo '<p>' . ( $n ? 'Автоматично: след <strong>' . $n . '</strong> неявявания за 12 месеца, отбелязани с бутона „Не дойде“ в <a href="' . esc_url( admin_url( 'admin.php?page=pfb' ) ) . '">Утрешни часове</a>.' : 'Автоматичното блокиране е изключено – хора се добавят само ръчно.' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pfb-settings' ) ) . '">Промяна в Настройки</a>.</p>';
		$people = PFB_Block::people();
		$ahead  = $people ? self::blocked_visits() : array();
		$miss   = PFB_Block::missed();
		if ( $people ) {
			echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Име</th><th>Телефон</th><th>Имейл</th><th>Причина</th><th>От</th><th>Посещения</th><th></th></tr></thead><tbody>';
			foreach ( $people as $k => $r ) {
				echo '<tr><td>' . esc_html( $r['n'] ? $r['n'] : '–' ) . '</td><td>' . esc_html( $r['p'] ? $r['p'] : '–' ) . '</td><td>' . esc_html( $r['e'] ? $r['e'] : '–' ) . '</td>';
				echo '<td>' . esc_html( 'auto' === $r['why'] ? $r['c'] . ' неявявания' : 'Добавен ръчно' ) . '</td><td>' . esc_html( wp_date( 'd.m.Y', $r['t'] ) ) . '</td>';
				$mine = array();
				foreach ( $ahead as $a ) {
					if ( array_intersect( PFB_Block::keys( $r['p'], $r['e'] ), $a['keys'] ) ) {
						$mine[] = $a;
					}
				}
				echo '<td>';
				if ( null === $ahead ) {
					echo '<span class="description">Календарите не се прочетоха</span>';
				} elseif ( ! $mine ) {
					echo '<span class="description">Няма посещения за последните 6 месеца и няма записани часове</span>';
				} else {
					$next = array_values( array_filter( $mine, function ( $a ) { return $a['start'] > time(); } ) );
					$past = array_reverse( array_values( array_filter( $mine, function ( $a ) { return $a['start'] <= time(); } ) ) );
					$line = function ( $a, $style, $tag = '' ) {
						return '<div style="margin:2px 0"><span style="' . $style . '">' . esc_html( wp_date( 'd.m.Y, H:i', $a['start'] ) ) . '</span> · ' . esc_html( $a['staff'] ) . $tag . ( $a['link'] ? ' · <a href="' . esc_url( $a['link'] ) . '" target="_blank" rel="noopener">в календара</a>' : '' ) . '</div>';
					};
					if ( $next ) {
						echo '<div style="font-weight:600;margin-top:2px">Предстоящи:</div>';
						foreach ( $next as $a ) {
							echo $line( $a, 'color:#b32d2e;font-weight:600' ); // phpcs:ignore -- escaped inside.
						}
					}
					if ( $past ) {
						echo '<div style="font-weight:600;margin-top:6px">Предишни' . ( count( $past ) > 8 ? ' (последните 8 от ' . count( $past ) . ')' : '' ) . ':</div>';
						foreach ( array_slice( $past, 0, 8 ) as $a ) {
							$no = isset( $miss[ $a['id'] ] );
							echo $line( $a, $no ? 'color:#b32d2e' : 'color:#50575e', $no ? ' · <strong style="color:#b32d2e">не дойде</strong>' : '' ); // phpcs:ignore -- escaped inside.
						}
					}
				}
				echo '</td>';
				echo '<td><form method="post" action="' . esc_url( $url ) . '" onsubmit="return confirm(&quot;Да премахнем ли блокирането? Човекът ще може отново да записва онлайн.&quot;)">';
				wp_nonce_field( 'pfb_block' );
				echo '<input type="hidden" name="action" value="pfb_block"><input type="hidden" name="do" value="del"><input type="hidden" name="key" value="' . esc_attr( $k ) . '"><button class="button">Премахни</button></form></td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p><em>Списъкът е празен.</em></p>';
		}
		if ( $people ) {
			echo '<p class="description">„Посещения“ показва часовете на блокираните хора от последните 6 месеца и следващите 90 дни – онлайн записаните и ръчно въведените с телефон в заглавието или описанието (обновява се на 10 минути). С „не дойде“ са отбелязаните с бутона в „Утрешни часове“. Блокирането не отменя предстоящите часове: ако искате да отмените някой, изтрийте го в Google Календар и уведомете човека.</p>';
		}
		echo '<h2>Добави ръчно</h2><form method="post" action="' . esc_url( $url ) . '">';
		wp_nonce_field( 'pfb_block' );
		echo '<input type="hidden" name="action" value="pfb_block"><input type="hidden" name="do" value="add"><table class="form-table" role="presentation">';
		echo '<tr><th><label for="pfb-bn">Име</label></th><td><input id="pfb-bn" name="n" class="regular-text"></td></tr>';
		echo '<tr><th><label for="pfb-bp">Телефон</label></th><td><input id="pfb-bp" name="p" class="regular-text" placeholder="0888 123 456"></td></tr>';
		echo '<tr><th><label for="pfb-be">Имейл</label></th><td><input id="pfb-be" name="e" type="email" class="regular-text"><p class="description">По желание. С телефон и имейл човекът се разпознава, дори да смени едното.</p></td></tr>';
		echo '</table><p><button class="button button-primary">Добави в черния списък</button></p></form></div>';
	}

	/**
	 * Every visit from 6 months back to 90 days ahead with the keys (phone / email) of its person,
	 * for the black list page; null when Google cannot be read. Kept for 10 minutes.
	 */
	private static function blocked_visits() {
		$c = get_transient( 'pfb_blk_visits' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$g = self::google();
		if ( ! $g || ! self::calendars() ) {
			return null;
		}
		$now  = self::now();
		$from = $now->modify( '-6 months' );
		$out  = array();
		try {
			foreach ( self::calendars() as $id => $cal ) {
				foreach ( self::events( $g, $id, $cal, $from, $now->modify( '+90 days' ) ) as $ev ) {
					if ( 'cancelled' === ( $ev['status'] ?? '' ) || empty( $ev['start']['dateTime'] ) ) {
						continue;
					}
					$priv  = $ev['extendedProperties']['private'] ?? array();
					$phone = ( $priv['pfbPhone'] ?? '' ) ?: PFB_Booking::find_phone( ( $ev['summary'] ?? '' ) . ' ' . ( $ev['description'] ?? '' ) );
					$keys  = PFB_Block::keys( $phone, PFB_Booking::email_of( $ev ) );
					if ( $keys ) {
						$out[] = array( 'id' => (string) $ev['id'], 'keys' => $keys, 'start' => strtotime( $ev['start']['dateTime'] ), 'staff' => PFB_Config::person( $id )['n'] ?? '', 'link' => (string) ( $ev['htmlLink'] ?? '' ) );
					}
				}
			}
		} catch ( Exception $e ) {
			return null;
		}
		usort( $out, function ( $a, $b ) {
			return $a['start'] <=> $b['start'];
		} );
		set_transient( 'pfb_blk_visits', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	public static function block_action() {
		check_admin_referer( 'pfb_block' );
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( 'Нямате права.' );
		}
		$f    = function ( $k ) { return sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ); };
		$done = 'del';
		if ( 'add' === $f( 'do' ) ) {
			$done = PFB_Block::add( $f( 'p' ), $f( 'e' ), $f( 'n' ) ) ? 'add' : 'bad';
		} else {
			PFB_Block::remove( $f( 'key' ) );
		}
		delete_transient( 'pfb_blk_visits' );
		wp_safe_redirect( admin_url( 'admin.php?page=pfb-block&done=' . $done ) );
		exit;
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
register_deactivation_hook( __FILE__, array( 'PFB_Waitlist', 'unschedule' ) );
