<?php
/**
 * Plain PHP tests (no WordPress, no API calls): php tests/run.php
 */
define( 'PFA_TESTING', true );
define( 'PFB_TESTING', true );
require __DIR__ . '/../includes/class-pfa-prompt.php';
require __DIR__ . '/../includes/class-pfa-claude.php';
require __DIR__ . '/../../physiofix-booking/includes/class-pfb-config.php';

$fail = 0;
$n    = 0;
function check( $name, $cond ) {
	global $fail, $n;
	$n++;
	if ( ! $cond ) {
		$fail++;
		echo "FAIL  $name\n";
	}
}

/* ---- system prompt from the booking config ---- */
$cfg = PFB_Config::sanitize( PFB_Config::defaults() );
$sys = PFA_Prompt::system( $cfg, array( 'info' => 'Адрес: ул. „Севастопол“ 19', 'booking_url' => 'https://physiofix.bg/booking/', 'phone' => '0884 025 333' ) );
check( 'services listed', false !== strpos( $sys, 'Мануален лимфен дренаж: 60 мин, 40 €' ) );
check( 'price range when a specialist charges more', false !== strpos( $sys, 'Рехабилитация с преглед и лечение: 60 мин, 40 €–50 € (зависи от специалиста)' ) );
check( 'decimal price', '42,50 €' === PFA_Prompt::eur( 42.5 ) && '40 €' === PFA_Prompt::eur( 40 ) );
check( 'team listed', false !== strpos( $sys, 'Никола Къев – Рехабилитация, масажи и лимфен дренаж' ) );
check( 'info and booking link', false !== strpos( $sys, 'Севастопол' ) && false !== strpos( $sys, 'https://physiofix.bg/booking/' ) );
check( 'health rules present', false !== strpos( $sys, 'Never diagnose' ) && false !== strpos( $sys, '112' ) );
$cfg2                      = $cfg;
$cfg2['services'][0]['on'] = false;
check( 'hidden service left out', false === strpos( PFA_Prompt::system( $cfg2, array() ), 'Рехабилитация с преглед и лечение' ) );
check( 'no config → no prices', false !== strpos( PFA_Prompt::system( array(), array() ), 'не казвай цени' ) );

/* ---- buttons: prices and the clinic's answers (no AI) ---- */
$svc = PFA_Prompt::services( $cfg );
check( 'price categories', array( 'Рехабилитация и кинезитерапия', 'Масажи', 'Апаратни и естетични процедури' ) === array_keys( $svc ) );
$pt = PFA_Prompt::price_text( $svc['Рехабилитация и кинезитерапия'] );
check( 'price text', false !== strpos( $pt, '• Рехабилитация с преглед и лечение – 60 мин, 40 €–50 €' ) && false !== strpos( $pt, 'зависи от специалиста' ) );
check( 'price text without ranges has no note', false === strpos( PFA_Prompt::price_text( array( array( 'n' => 'A', 'm' => 30, 'price' => '20 €', 'range' => false ) ) ), 'зависи' ) );
check( 'unfilled lines removed', "Ред 1\nРед 3" === PFA_Prompt::filled( "Ред 1\n[ПОПЪЛНЕТЕ: нещо]\nРед 3" ) );
$faq = PFA_Prompt::faq(
	array(
		array( 'label' => 'НЗОК', 'text' => "Не работим с НЗОК.\n[ПОПЪЛНЕТЕ: направление]" ),
		array( 'label' => 'Плащане', 'text' => '[ПОПЪЛНЕТЕ: в брой, с карта]' ),
		array( 'label' => '', 'text' => 'без бутон' ),
	)
);
check( 'faq: partly filled shown, empty dropped', array( array( 'label' => 'НЗОК', 'text' => 'Не работим с НЗОК.' ) ) === $faq );
$sys2 = PFA_Prompt::system( $cfg, array( 'info' => '[ПОПЪЛНЕТЕ: x]', 'faq' => array( array( 'label' => 'Домашни посещения', 'text' => "До 10 км.\n[ПОПЪЛНЕТЕ: цена]" ) ) ) );
check( 'AI gets faq answers, not placeholders', false !== strpos( $sys2, 'Домашни посещения: До 10 км.' ) && false === strpos( $sys2, 'ПОПЪЛНЕТЕ' ) );

/* ---- conversation from the browser ---- */
check( 'not a list', null === PFA_Prompt::clean( 'x' ) );
check( 'must end with visitor', null === PFA_Prompt::clean( array( array( 'role' => 'user', 'text' => 'a' ), array( 'role' => 'assistant', 'text' => 'b' ) ) ) );
check( 'bad role', null === PFA_Prompt::clean( array( array( 'role' => 'system', 'text' => 'a' ) ) ) );
$c = PFA_Prompt::clean( array( array( 'role' => 'assistant', 'text' => 'hi' ), array( 'role' => 'user', 'text' => 'a' ), array( 'role' => 'user', 'text' => 'b' ) ) );
check( 'leading assistant dropped, same side merged', array( array( 'role' => 'user', 'content' => "a\nb" ) ) === $c );
$long = PFA_Prompt::clean( array( array( 'role' => 'user', 'text' => str_repeat( 'я', 2000 ) ) ) );
check( 'long message cut', 800 === mb_strlen( $long[0]['content'] ) );
$many = array();
for ( $i = 0; $i < 30; $i++ ) {
	$many[] = array( 'role' => $i % 2 ? 'assistant' : 'user', 'text' => "t$i" );
}
$many[] = array( 'role' => 'user', 'text' => 'last' );
check( 'only the last turns kept', count( PFA_Prompt::clean( $many ) ) <= PFA_Prompt::MAX_TURNS );

check( 'phones', PFA_Prompt::phone_ok( '0884 025 333' ) && PFA_Prompt::phone_ok( '+359 884-025-333' ) && PFA_Prompt::phone_ok( '+44 7700 900123' ) && ! PFA_Prompt::phone_ok( '123' ) && ! PFA_Prompt::phone_ok( 'abc' ) );
check( 'banned words', PFA_Prompt::has_banned( 'Това ще ви ИЗЛЕКУВА.' ) && PFA_Prompt::has_banned( 'гарантиран резултат – гарантирано' ) && ! PFA_Prompt::has_banned( 'Лечебен масаж на гръб е 40 €.' ) );

/* ---- emergency signs: fixed answer, no AI ---- */
check( 'urgent: numbness in the groin', PFA_Prompt::urgent( "Боли ме кръстът и от вчера\nми изтръпва в СЛАБИНИТЕ" ) );
check( 'urgent: bladder', PFA_Prompt::urgent( 'не мога да задържам урина' ) );
check( 'urgent: chest pain', PFA_Prompt::urgent( 'имам болка в гърдите от сутринта' ) );
check( 'not urgent: ordinary pain', ! PFA_Prompt::urgent( 'Боли ме кръстът от месец, колко струва рехабилитация?' ) );
check( 'not urgent: price', ! PFA_Prompt::urgent( 'Колко струва масаж на гръб?' ) );
$u = PFA_Prompt::urgent_text( array( 'booking_url' => 'https://physiofix.bg/booking/', 'phone' => '0884 025 333' ) );
check( 'urgent text', false !== strpos( $u, '112' ) && false !== strpos( $u, '0884 025 333' ) && ! PFA_Prompt::has_banned( $u ) );

/* ---- tool loop with a fake API ---- */
$calls = array();
$queue = array();
PFA_Claude::$send = function ( $body, $key ) use ( &$calls, &$queue ) {
	$calls[] = $body;
	return array_shift( $queue );
};
$text = function ( $t ) {
	return array( 'code' => 200, 'json' => array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'thinking', 'thinking' => '', 'signature' => 's' ), array( 'type' => 'text', 'text' => $t ) ), 'usage' => array( 'input_tokens' => 100, 'output_tokens' => 20 ) ) );
};
$msgs = array( array( 'role' => 'user', 'content' => 'Колко струва масаж?' ) );

$queue = array( $text( 'Класическият масаж е 40 € за 60 минути.' ) );
$r     = PFA_Claude::reply( 'sys', $msgs, 'k', function () { return 'OK'; } );
check( 'plain answer', $r['ok'] && 'Класическият масаж е 40 € за 60 минути.' === $r['text'] && array( 100, 20 ) === $r['usage'] );
check( 'request shape', 'claude-haiku-5-5' === $calls[0]['model'] && 'low' === $calls[0]['output_config']['effort'] && ! isset( $calls[0]['fallbacks'] ) && ! isset( $calls[0]['temperature'] ) && true === $calls[0]['tools'][0]['strict'] );

$calls = array();
$got   = null;
$queue = array(
	array( 'code' => 200, 'json' => array( 'stop_reason' => 'tool_use', 'content' => array( array( 'type' => 'thinking', 'thinking' => '', 'signature' => 'sig' ), array( 'type' => 'tool_use', 'id' => 'tu1', 'name' => 'save_callback_request', 'input' => array( 'name' => 'Мария', 'phone' => '0888123456', 'service' => '', 'when' => 'утре сутрин' ) ) ), 'usage' => array( 'input_tokens' => 50, 'output_tokens' => 10 ) ) ),
	$text( 'Благодаря, Мария! Рецепцията ще ви се обади утре сутринта.' ),
);
$r = PFA_Claude::reply( 'sys', $msgs, 'k', function ( $in ) use ( &$got ) { $got = $in; return 'OK: sent'; } );
check( 'tool ran with input', 'Мария' === $got['name'] );
check( 'lead reported', $r['ok'] && $r['lead'] && array( 150, 30 ) === $r['usage'] );
$second = $calls[1]['messages'];
check( 'assistant turn passed back unchanged (thinking kept)', 'assistant' === $second[1]['role'] && 'sig' === $second[1]['content'][0]['signature'] );
check( 'tool result follows', 'tool_result' === $second[2]['content'][0]['type'] && 'tu1' === $second[2]['content'][0]['tool_use_id'] && false === $second[2]['content'][0]['is_error'] );

$queue = array( $text( 'Тази процедура гарантирано ще ви помогне.' ), $text( 'Специалистът ще прецени на първия преглед.' ) );
$r     = PFA_Claude::reply( 'sys', $msgs, 'k', function () { return 'OK'; } );
check( 'banned word → rewritten', $r['ok'] && 'Специалистът ще прецени на първия преглед.' === $r['text'] );
$queue = array( $text( 'Лекува всичко.' ), $text( 'Гарантирано лекува.' ) );
$r     = PFA_Claude::reply( 'sys', $msgs, 'k', function () { return 'OK'; } );
check( 'banned twice → not shown', ! $r['ok'] && '' === $r['text'] );

$queue = array( array( 'code' => 200, 'json' => array( 'stop_reason' => 'refusal', 'content' => array(), 'usage' => array() ) ) );
check( 'refusal → fallback text', ! PFA_Claude::reply( 'sys', $msgs, 'k', 'strlen' )['ok'] );
$queue = array( array( 'code' => 529, 'json' => null ) );
check( 'API error', ! PFA_Claude::reply( 'sys', $msgs, 'k', 'strlen' )['ok'] );

echo $fail ? "\n$fail of $n failed\n" : "All $n checks passed\n";
exit( $fail ? 1 : 0 );
