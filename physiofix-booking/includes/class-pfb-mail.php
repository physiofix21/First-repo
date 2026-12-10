<?php
/**
 * Emails to clients: a light HTML letter (logo, text, orange buttons, address) with the plain
 * text inside too, for mail apps that show no HTML. The text is written once, as plain text:
 * paragraphs split by an empty line, and every link that should look like a button is named
 * in $buttons ( url => [ label, 'go' | 'alt' | 'link' ] ).
 */
defined( 'ABSPATH' ) || defined( 'PFB_TESTING' ) || exit;

class PFB_Mail {

	const LOGO  = 'https://physiofix.bg/wp-content/uploads/2025/10/logo-min.png';
	const GREEN = '#16351F';
	const ORANGE = '#EB6F04';

	const FAILED = 'pfb_mail_failed';

	/** Why the last send() did not go, or ''. */
	public static $error = '';

	/** Sends $text as HTML + plain text, from "PhysioFix". A failure is remembered (see failed()). */
	public static function send( $to, $subject, $text, array $headers = array(), array $buttons = array() ) {
		$html = self::html( $subject, $text, $buttons );
		$name = function () { return 'PhysioFix'; };
		$type = function () { return 'text/html'; };
		$alt  = function ( $m ) use ( $text ) { $m->AltBody = $text; }; // phpcs:ignore -- PHPMailer's property name.
		$why  = '';
		$fail = function ( $err ) use ( &$why ) { $why = is_object( $err ) && method_exists( $err, 'get_error_message' ) ? $err->get_error_message() : ''; };
		add_filter( 'wp_mail_from_name', $name );
		add_filter( 'wp_mail_content_type', $type );
		add_action( 'phpmailer_init', $alt );
		add_action( 'wp_mail_failed', $fail );
		$ok = wp_mail( $to, $subject, $html, $headers );
		remove_filter( 'wp_mail_from_name', $name );
		remove_filter( 'wp_mail_content_type', $type );
		remove_action( 'phpmailer_init', $alt );
		remove_action( 'wp_mail_failed', $fail );
		self::$error = $ok ? '' : ( '' !== $why ? $why : 'неизвестна причина' );
		if ( ! $ok ) {
			self::remember( $to, $subject, self::$error );
		}
		return $ok;
	}

	/** The last 30 emails that did not go: [ t, to, subject, why ]. */
	public static function failed() {
		$list = get_option( self::FAILED );
		return is_array( $list ) ? $list : array();
	}

	private static function remember( $to, $subject, $why ) {
		error_log( 'PhysioFix booking: email to ' . $to . ' not sent: ' . $why );
		$list   = self::failed();
		$list[] = array( time(), (string) $to, (string) $subject, (string) $why );
		update_option( self::FAILED, array_slice( $list, -30 ), false );
	}

	public static function html( $subject, $text, array $buttons = array() ) {
		$e     = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
		$paras = preg_split( "/\n\s*\n/u", trim( str_replace( "\r", '', $text ) ) );
		// The last paragraph is the signature ("Бъдете здрави! / Екипът на PhysioFix"): the footer carries the rest.
		$sign  = array_pop( $paras );
		$out   = '';
		foreach ( $paras as $p ) {
			$lines = explode( "\n", $p );
			$parts = array();
			$btns  = '';
			foreach ( $lines as $i => $line ) {
				$url = self::url_in( $line, $buttons );
				if ( $url && 'link' !== $buttons[ $url ][1] ) {
					// Button: the text before the link on the same line ("Google:") is dropped, a colon before it too.
					if ( $parts ) {
						$parts[ count( $parts ) - 1 ] = preg_replace( '/:\s*$/u', '.', end( $parts ) );
					}
					$btns .= self::button( $url, $buttons[ $url ][0], $buttons[ $url ][1] );
					continue;
				}
				$h = $e( $line );
				if ( $url ) {
					$h = str_replace( $e( $url ), '<a href="' . $e( $url ) . '" style="color:' . self::ORANGE . ';">' . $e( $buttons[ $url ][0] ) . '</a>', $h );
				} else {
					$h = preg_replace_callback( '~https?://[^\s<]+~u', function ( $m ) {
						return '<a href="' . $m[0] . '" style="color:' . self::ORANGE . ';word-break:break-all;">' . $m[0] . '</a>';
					}, $h );
				}
				// "Услуга: …", "Кога: …": label in grey, value in bold.
				$h       = preg_replace( '/^(Услуга|Специалист|Кога|Цена|Адрес):\s*(.+)$/u', '<span style="color:#5C6F61;">$1:</span> <strong>$2</strong>', $h );
				$parts[] = $h;
			}
			$small = preg_match( '/^(Не искате повече известия|Отмяна или промяна)/u', $lines[0] );
			if ( $parts ) {
				$out .= '<p style="margin:0 0 ' . ( $btns ? '14' : '18' ) . 'px;' . ( $small ? 'font-size:15px;color:#5C6F61;' : '' ) . '">' . implode( '<br>', array_filter( $parts, 'strlen' ) ) . '</p>';
			}
			if ( $btns ) {
				$out .= '<div style="margin:0 0 22px;">' . $btns . '</div>';
			}
		}
		$out .= '<p style="margin:26px 0 0;">' . implode( '<br>', array_map( $e, explode( "\n", $sign ) ) ) . '</p>';

		return '<!doctype html><html lang="bg"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#F3F5F2;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5F2;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:14px;border:1px solid #DDE3DE;">'
			. '<tr><td style="padding:26px 28px 6px;"><img src="' . $e( self::LOGO ) . '" width="150" alt="PhysioFix" style="display:block;width:150px;height:auto;border:0;"></td></tr>'
			. '<tr><td style="padding:14px 28px 28px;font-family:-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;font-size:16px;line-height:1.55;color:' . self::GREEN . ';">' . $out . '</td></tr>'
			. '</table>'
			. '<p style="margin:16px 0 0;font-family:-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;font-size:13px;line-height:1.5;color:#5C6F61;">PhysioFix – рехабилитация и здраве<br>ул. „Севастопол“ 19, Пловдив · <a href="tel:+359884025333" style="color:#5C6F61;">0884 025 333</a> · <a href="https://physiofix.bg" style="color:#5C6F61;">physiofix.bg</a></p>'
			. '</td></tr></table></body></html>';
	}

	/** The longest named link on the line (one link can start with another). */
	private static function url_in( $line, array $buttons ) {
		$hit = '';
		foreach ( $buttons as $url => $b ) {
			if ( '' !== $url && strlen( $url ) > strlen( $hit ) && false !== strpos( $line, $url ) ) {
				$hit = (string) $url;
			}
		}
		return $hit;
	}

	private static function button( $url, $label, $kind ) {
		$e    = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
		$go   = 'go' === $kind;
		$st   = 'display:inline-block;margin:0 8px 8px 0;padding:13px 22px;border-radius:10px;font-family:-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;font-size:16px;font-weight:600;line-height:1.2;text-decoration:none;'
			. ( $go ? 'background:' . self::ORANGE . ';color:#ffffff;border:1.5px solid ' . self::ORANGE . ';' : 'background:#ffffff;color:' . self::GREEN . ';border:1.5px solid ' . self::GREEN . ';' );
		return '<a href="' . $e( $url ) . '" style="' . $st . '">' . $e( $label ) . '</a>';
	}
}
