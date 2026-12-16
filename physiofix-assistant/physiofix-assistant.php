<?php
/**
 * Plugin Name: PhysioFix асистент
 * Description: Чат на сайта: бутони с готови отговори, цени и „Обадете ми се“ (безплатно), а свободните въпроси – по желание с AI (Claude Haiku). Не дава здравни съвети. Цените идват от „PhysioFix записване на час“.
 * Version:     0.3.0
 * Requires PHP: 7.4
 * Author:      PhysioFix
 * Text Domain: physiofix-assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PFA_VERSION', '0.3.0' );
define( 'PFA_URL', plugin_dir_url( __FILE__ ) );

require_once __DIR__ . '/includes/class-pfa-prompt.php';
require_once __DIR__ . '/includes/class-pfa-claude.php';

class PhysioFix_Assistant {

	const OPT   = 'pfa_settings';
	const STATS = 'pfa_stats';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'widget' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_pfa_save', array( __CLASS__, 'save' ) );
	}

	/* ---------- settings ---------- */

	public static function defaults() {
		return array(
			'on'          => false,
			'ai'          => true,
			'key'         => '',
			'phone'       => '0884 025 333',
			'booking_url' => home_url( '/booking/' ),
			'privacy_url' => '',
			'notify'      => get_option( 'admin_email' ),
			'per_ip_hour' => 30,
			'per_day'     => 400,
			'faq'         => array(
				array(
					'label' => 'Адрес и работно време',
					'text'  => "PhysioFix е на ул. „Севастопол“ 19, 4002 Пловдив.\nОнлайн записването работи денонощно.\nПо телефона 0884 025 333 – в работни дни от 9:00 до 17:30.\n[ПОПЪЛНЕТЕ: работно време на центъра, паркиране]",
				),
				array(
					'label' => 'Домашни посещения',
					'text'  => "Правим рехабилитация по домовете в Пловдив и до 10 км от града.\nДомашните посещения се записват по телефона 0884 025 333 в работни дни от 9:00 до 17:30.\n[ПОПЪЛНЕТЕ: цена на домашно посещение]",
				),
				array(
					'label' => 'НЗОК и направление',
					'text'  => "PhysioFix не работи с НЗОК.\n[ПОПЪЛНЕТЕ: нужно ли е направление]",
				),
				array(
					'label' => 'Какво да нося',
					'text'  => '[ПОПЪЛНЕТЕ: изследвания, облекло, кърпа и т.н.]',
				),
				array(
					'label' => 'Начини на плащане',
					'text'  => '[ПОПЪЛНЕТЕ: в брой, с карта, пакети, ваучери]',
				),
			),
			'info'        => '[ПОПЪЛНЕТЕ: друго, което AI може да казва – пакети, карти, отстъпки, паркиране]',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	/** Key from wp-config.php (PFA_ANTHROPIC_KEY) wins over the one saved in the admin. */
	private static function key() {
		return defined( 'PFA_ANTHROPIC_KEY' ) ? (string) PFA_ANTHROPIC_KEY : (string) self::settings()['key'];
	}

	private static function booking_cfg() {
		return class_exists( 'PFB_Config' ) ? PFB_Config::get() : array();
	}

	/* ---------- chat endpoint ---------- */

	public static function routes() {
		register_rest_route(
			'physiofix-assistant/v1',
			'/chat',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'chat' ),
			)
		);
		register_rest_route(
			'physiofix-assistant/v1',
			'/callback',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'callback_form' ),
			)
		);
	}

	/** True when free-text questions may go to Claude. */
	private static function ai_on( $s ) {
		return ! empty( $s['ai'] ) && '' !== self::key();
	}

	/** Counts a request from this visitor (IP kept only as a hash). False when over the limit. */
	private static function allow( $bucket, $limit ) {
		$ip    = hash( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) . wp_salt() );
		$t     = 'pfa_' . $bucket . '_' . substr( $ip, 0, 20 );
		$count = (int) get_transient( $t );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $t, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/** The "Обадете ми се" form in the chat. No AI, nothing stored, only emailed. */
	public static function callback_form( WP_REST_Request $req ) {
		$s = self::settings();
		if ( empty( $s['on'] ) || '' !== (string) $req->get_param( 'website' ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		if ( ! self::allow( 'cb', 5 ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'text' => 'Твърде много заявки. Обадете се на ' . $s['phone'] . '.' ), 429 );
		}
		$res = self::callback_request(
			array(
				'name'    => mb_substr( (string) $req->get_param( 'name' ), 0, 80 ),
				'phone'   => mb_substr( (string) $req->get_param( 'phone' ), 0, 30 ),
				'service' => mb_substr( (string) $req->get_param( 'service' ), 0, 120 ),
				'when'    => mb_substr( (string) $req->get_param( 'when' ), 0, 120 ),
			)
		);
		$ok = 0 === strpos( $res, 'OK' );
		if ( $ok ) {
			$st = self::stats();
			$st['leads']++;
			update_option( self::STATS, $st, false );
		}
		return new WP_REST_Response(
			array(
				'ok'   => $ok,
				'text' => $ok ? 'Благодарим! Рецепцията ще ви се обади в работно време (делнични дни 9:00–17:30).' : 'Проверете името и телефона и опитайте пак.',
			),
			$ok ? 200 : 400
		);
	}

	public static function chat( WP_REST_Request $req ) {
		$s     = self::settings();
		$phone = $s['phone'];
		$sorry = 'В момента не мога да отговоря. Обадете се на ' . $phone . ' или запишете час онлайн: ' . $s['booking_url'];

		if ( empty( $s['on'] ) ) {
			return new WP_REST_Response( array( 'text' => $sorry ), 200 );
		}
		$messages = PFA_Prompt::clean( $req->get_param( 'messages' ) );
		if ( null === $messages ) {
			return new WP_REST_Response( array( 'text' => 'Не разбрах въпроса. Опитайте отново.' ), 400 );
		}

		// Limits: per visitor and for the whole site per day.
		$stats = self::stats();
		if ( $stats['n'] >= (int) $s['per_day'] || ! self::allow( 'ip', (int) $s['per_ip_hour'] ) ) {
			return new WP_REST_Response( array( 'text' => 'Достигнат е лимитът на съобщения за момента. ' . $sorry ), 429 );
		}

		// Possible emergency: a fixed answer, no AI call, so the message does not leave the site.
		$last = end( $messages )['content'];
		if ( PFA_Prompt::urgent( $last ) ) {
			$stats['n']++;
			$stats['urgent'] = (int) ( $stats['urgent'] ?? 0 ) + 1;
			update_option( self::STATS, $stats, false );
			return new WP_REST_Response( array( 'text' => PFA_Prompt::urgent_text( $s ) ), 200 );
		}

		// Buttons only: a free-text question gets a fixed answer.
		if ( ! self::ai_on( $s ) ) {
			return new WP_REST_Response( array( 'text' => 'Мога да отговарям само на въпросите от менюто. За друго се обадете на ' . $phone . ' (делнични дни 9:00–17:30) или натиснете „Обадете ми се“.', 'menu' => true ), 200 );
		}

		$r = PFA_Claude::reply(
			PFA_Prompt::system( self::booking_cfg(), $s ),
			$messages,
			self::key(),
			array( __CLASS__, 'callback_request' )
		);

		$stats['n']++;
		$stats['in']  += $r['usage'][0];
		$stats['out'] += $r['usage'][1];
		if ( $r['lead'] ) {
			$stats['leads']++;
		}
		if ( ! $r['ok'] ) {
			$stats['err']++;
		}
		update_option( self::STATS, $stats, false );

		return new WP_REST_Response( array( 'text' => $r['ok'] ? $r['text'] : $sorry, 'lead' => $r['lead'] ), 200 );
	}

	/** Runs when Claude uses save_callback_request. Nothing is stored on the site, only emailed. */
	public static function callback_request( $in ) {
		$name    = sanitize_text_field( (string) ( $in['name'] ?? '' ) );
		$phone   = sanitize_text_field( (string) ( $in['phone'] ?? '' ) );
		$service = sanitize_text_field( (string) ( $in['service'] ?? '' ) );
		$when    = sanitize_text_field( (string) ( $in['when'] ?? '' ) );
		if ( '' === $name || ! PFA_Prompt::phone_ok( $phone ) ) {
			return 'ERROR: name or phone missing or not valid. Ask the visitor again.';
		}
		$s    = self::settings();
		$body = "Заявка за обаждане от асистента на сайта\n\n"
			. "Име: $name\nТелефон: $phone\n"
			. ( '' !== $service ? "Услуга: $service\n" : '' )
			. ( '' !== $when ? "Удобно време: $when\n" : '' )
			. "\nИзпратено: " . wp_date( 'd.m.Y H:i' );
		$sent = wp_mail( $s['notify'], 'Обадете се: ' . $name . ' (асистент)', $body );
		return $sent ? 'OK: request sent to reception.' : 'ERROR: could not send. Give the visitor the phone number instead.';
	}

	private static function stats() {
		$today = wp_date( 'Y-m-d' );
		$st    = get_option( self::STATS, array() );
		if ( ! is_array( $st ) || ( $st['day'] ?? '' ) !== $today ) {
			$prev = is_array( $st ) && isset( $st['day'] ) ? $st : null;
			$st   = array( 'day' => $today, 'n' => 0, 'in' => 0, 'out' => 0, 'leads' => 0, 'err' => 0, 'urgent' => 0, 'prev' => $prev ? array_diff_key( $prev, array( 'prev' => 1 ) ) : null );
		}
		return $st;
	}

	/* ---------- widget on the site ---------- */

	public static function widget() {
		$s = self::settings();
		if ( empty( $s['on'] ) || is_admin() ) {
			return;
		}
		$prices = array();
		foreach ( PFA_Prompt::services( self::booking_cfg() ) as $cat => $rows ) {
			$prices[] = array( 'label' => $cat, 'text' => PFA_Prompt::price_text( $rows ) );
		}
		$services = array();
		foreach ( PFA_Prompt::services( self::booking_cfg() ) as $rows ) {
			foreach ( $rows as $r ) {
				$services[] = $r['n'];
			}
		}
		wp_enqueue_script( 'pfa-chat', PFA_URL . 'assets/chat.js', array(), PFA_VERSION, true );
		wp_localize_script(
			'pfa-chat',
			'PFA',
			array(
				'api'      => esc_url_raw( rest_url( 'physiofix-assistant/v1/chat' ) ),
				'cb'       => esc_url_raw( rest_url( 'physiofix-assistant/v1/callback' ) ),
				'ai'       => self::ai_on( $s ),
				'hello'    => 'Здравейте! Аз съм асистентът на PhysioFix. Изберете тема' . ( self::ai_on( $s ) ? ' или напишете въпрос' : '' ) . ' – отговарям и вечер.',
				'note'     => ( self::ai_on( $s ) ? 'Свободните въпроси се обработват от AI. ' : '' ) . 'Не даваме медицински съвети тук – моля, не пишете здравни подробности.',
				'faq'      => PFA_Prompt::faq( $s['faq'] ),
				'prices'   => $prices,
				'services' => $services,
				'phone'    => $s['phone'],
				'privacy' => esc_url_raw( $s['privacy_url'] ),
				'booking' => esc_url_raw( $s['booking_url'] ),
			)
		);
	}

	/* ---------- admin ---------- */

	public static function menu() {
		add_options_page( 'PhysioFix асистент', 'PhysioFix асистент', 'manage_options', 'pfa', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s  = self::settings();
		$st = self::stats();
		$usd = function ( $x ) {
			return $x ? number_format( ( $x['in'] * PFA_Claude::USD_IN + $x['out'] * PFA_Claude::USD_OUT ) / 1e6, 2 ) : '0.00';
		};
		?>
		<div class="wrap">
			<h1>PhysioFix асистент</h1>
			<?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success"><p>Запазено.</p></div><?php endif; ?>
			<p>Днес: <?php echo (int) $st['n']; ?> отговора, <?php echo (int) $st['leads']; ?> заявки за обаждане, <?php echo (int) $st['err']; ?> грешки, <?php echo (int) ( $st['urgent'] ?? 0 ); ?> пъти готов текст за спешност, около $<?php echo esc_html( $usd( $st ) ); ?>.
			<?php if ( ! empty( $st['prev'] ) ) : ?> Предишен ден (<?php echo esc_html( $st['prev']['day'] ); ?>): <?php echo (int) $st['prev']['n']; ?> отговора, около $<?php echo esc_html( $usd( $st['prev'] ) ); ?>.<?php endif; ?></p>
			<p><?php echo class_exists( 'PFB_Config' ) ? '✅ Услугите и цените се вземат от „PhysioFix записване на час“.' : '⚠️ Плъгинът „PhysioFix записване на час“ не е активен – асистентът няма да казва цени.'; ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="pfa_save">
				<?php wp_nonce_field( 'pfa_save' ); ?>
				<table class="form-table">
					<tr><th>Включен на сайта</th><td><label><input type="checkbox" name="on" value="1" <?php checked( ! empty( $s['on'] ) ); ?>> Показвай чата на всички страници</label></td></tr>
					<tr><th>AI за свободни въпроси</th><td><label><input type="checkbox" name="ai" value="1" <?php checked( ! empty( $s['ai'] ) ); ?>> Когато някой напише свой въпрос, отговаря Claude Haiku (около $1 на месец). Без отметка или без ключ чатът работи само с бутоните – безплатно.</label></td></tr>
					<tr><th>Ключ за Claude API</th><td>
						<?php if ( defined( 'PFA_ANTHROPIC_KEY' ) ) : ?>Зададен в wp-config.php.<?php else : ?>
						<input type="password" name="key" class="regular-text" autocomplete="off" placeholder="<?php echo $s['key'] ? 'запазен – оставете празно, за да не се променя' : 'sk-ant-…'; ?>">
						<p class="description">По-сигурно: в wp-config.php добавете <code>define( 'PFA_ANTHROPIC_KEY', '…' );</code></p><?php endif; ?>
					</td></tr>
					<tr><th>Телефон</th><td><input name="phone" class="regular-text" value="<?php echo esc_attr( $s['phone'] ); ?>"></td></tr>
					<tr><th>Страница за записване</th><td><input name="booking_url" class="regular-text" value="<?php echo esc_attr( $s['booking_url'] ); ?>"></td></tr>
					<tr><th>Политика за поверителност</th><td><input name="privacy_url" class="regular-text" value="<?php echo esc_attr( $s['privacy_url'] ); ?>"><p class="description">Линкът се показва под чата.</p></td></tr>
					<tr><th>Имейл за заявки</th><td><input name="notify" class="regular-text" value="<?php echo esc_attr( $s['notify'] ); ?>"></td></tr>
					<tr><th>Лимити</th><td>
						<input type="number" name="per_ip_hour" min="5" max="200" value="<?php echo (int) $s['per_ip_hour']; ?>"> съобщения на посетител на час,
						<input type="number" name="per_day" min="10" max="5000" value="<?php echo (int) $s['per_day']; ?>"> общо на ден
					</td></tr>
					<tr><th>Бутони и отговори</th><td>
						<p class="description">Бутонът „Цени“ се прави сам от услугите в записването; „Запиши час“ и „Обадете ми се“ също са винаги там. Тук са останалите. Ред, в който пише [ПОПЪЛНЕТЕ…], не се показва, докато не го замените. Празен бутон не се показва. Само факти – без здравни твърдения.</p>
						<?php
						$rows = array_values( (array) $s['faq'] );
						for ( $i = 0; $i < 8; $i++ ) :
							$r = $rows[ $i ] ?? array( 'label' => '', 'text' => '' );
							?>
							<p><input name="faq[<?php echo (int) $i; ?>][label]" class="regular-text" placeholder="Текст на бутона" value="<?php echo esc_attr( $r['label'] ); ?>"><br>
							<textarea name="faq[<?php echo (int) $i; ?>][text]" rows="3" class="large-text" placeholder="Отговор"><?php echo esc_textarea( $r['text'] ); ?></textarea></p>
						<?php endfor; ?>
					</td></tr>
					<tr><th>Още информация за AI</th><td>
						<textarea name="info" rows="5" class="large-text"><?php echo esc_textarea( $s['info'] ); ?></textarea>
						<p class="description">Факти, които AI може да казва освен отговорите на бутоните и услугите. Не се показва като бутон.</p>
					</td></tr>
				</table>
				<?php submit_button( 'Запази' ); ?>
			</form>
		</div>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Нямате права.' );
		}
		check_admin_referer( 'pfa_save' );
		$s   = self::settings();
		$key = trim( (string) wp_unslash( $_POST['key'] ?? '' ) );
		$new = array(
			'on'          => ! empty( $_POST['on'] ),
			'ai'          => ! empty( $_POST['ai'] ),
			'key'         => '' !== $key ? sanitize_text_field( $key ) : $s['key'],
			'phone'       => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			'booking_url' => esc_url_raw( wp_unslash( $_POST['booking_url'] ?? '' ) ),
			'privacy_url' => esc_url_raw( wp_unslash( $_POST['privacy_url'] ?? '' ) ),
			'notify'      => sanitize_email( wp_unslash( $_POST['notify'] ?? '' ) ) ?: get_option( 'admin_email' ),
			'per_ip_hour' => max( 5, min( 200, (int) ( $_POST['per_ip_hour'] ?? 30 ) ) ),
			'per_day'     => max( 10, min( 5000, (int) ( $_POST['per_day'] ?? 400 ) ) ),
			'info'        => sanitize_textarea_field( wp_unslash( $_POST['info'] ?? '' ) ),
			'faq'         => array(),
		);
		foreach ( (array) wp_unslash( $_POST['faq'] ?? array() ) as $r ) {
			$label = sanitize_text_field( (string) ( $r['label'] ?? '' ) );
			$text  = sanitize_textarea_field( (string) ( $r['text'] ?? '' ) );
			if ( '' !== $label || '' !== $text ) {
				$new['faq'][] = array( 'label' => mb_substr( $label, 0, 40 ), 'text' => mb_substr( $text, 0, 1000 ) );
			}
		}
		update_option( self::OPT, $new, false );
		wp_safe_redirect( admin_url( 'options-general.php?page=pfa&saved=1' ) );
		exit;
	}
}

PhysioFix_Assistant::init();
