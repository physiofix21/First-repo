<?php
/**
 * One chat turn with Claude: sends the conversation, runs the call-back tool if Claude asks for it,
 * and returns the text to show. Talks to the Messages API over WordPress HTTP (wp_remote_post),
 * so the plugin needs no Composer libraries on the hosting.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFA_TESTING' ) ) {
	exit;
}

class PFA_Claude {

	const URL     = 'https://api.anthropic.com/v1/messages';
	const VERSION = '2026-10-21';
	const MODEL   = 'claude-haiku-5-5';

	/** List price per million tokens (prompts under 100K), for the cost shown in the admin. */
	const USD_IN  = 0.10;
	const USD_OUT = 0.50;

	/** @var callable(array $body, string $key): array  [ 'code' => int, 'json' => array|null ] */
	public static $send = null;

	public static function tool() {
		return array(
			'name'          => 'save_callback_request',
			'description'   => 'Sends the reception a request to call the visitor back. Use once, only after the visitor has given their name and phone and asked to be called. Never put symptoms or health details in it.',
			'strict'        => true,
			'input_schema'  => array(
				'type'                 => 'object',
				'properties'           => array(
					'name'    => array( 'type' => 'string', 'description' => 'Visitor name as they wrote it.' ),
					'phone'   => array( 'type' => 'string', 'description' => 'Phone number as they wrote it.' ),
					'service' => array( 'type' => 'string', 'description' => 'Service they are interested in, or empty.' ),
					'when'    => array( 'type' => 'string', 'description' => 'Convenient time for the call or visit, or empty.' ),
				),
				'required'             => array( 'name', 'phone', 'service', 'when' ),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * @param string   $system   system prompt
	 * @param array    $messages cleaned conversation (PFA_Prompt::clean)
	 * @param string   $key      API key
	 * @param callable $on_tool  function( array $input ): string  – result text for Claude
	 * @return array [ 'text' => string, 'ok' => bool, 'usage' => [in, out], 'lead' => bool ]
	 */
	public static function reply( $system, $messages, $key, $on_tool ) {
		$usage = array( 0, 0 );
		$lead  = false;
		$retry = false;
		for ( $round = 0; $round < 4; $round++ ) {
			$body = array(
				'model'         => self::MODEL,
				'max_tokens'    => 2000,
				'output_config' => array( 'effort' => 'low' ),
				'system'        => array(
					array( 'type' => 'text', 'text' => $system, 'cache_control' => array( 'type' => 'ephemeral' ) ),
				),
				'tools'         => array( self::tool() ),
				'messages'      => $messages,
			);
			$res = self::send( $body, $key );
			if ( 200 !== $res['code'] || ! is_array( $res['json'] ) ) {
				return array( 'text' => '', 'ok' => false, 'usage' => $usage, 'lead' => $lead, 'error' => $res['code'] );
			}
			$m         = $res['json'];
			$usage[0] += (int) ( $m['usage']['input_tokens'] ?? 0 ) + (int) ( $m['usage']['cache_read_input_tokens'] ?? 0 ) + (int) ( $m['usage']['cache_creation_input_tokens'] ?? 0 );
			$usage[1] += (int) ( $m['usage']['output_tokens'] ?? 0 );
			$stop      = $m['stop_reason'] ?? '';

			// Haiku has no server-side fallback: a declined request shows the phone instead.
			if ( 'refusal' === $stop ) {
				return array( 'text' => '', 'ok' => false, 'usage' => $usage, 'lead' => $lead, 'error' => 'refusal' );
			}

			$content = (array) ( $m['content'] ?? array() );
			if ( 'tool_use' === $stop ) {
				$results = array();
				foreach ( $content as $b ) {
					if ( 'tool_use' !== ( $b['type'] ?? '' ) ) {
						continue;
					}
					$in = is_array( $b['input'] ?? null ) ? $b['input'] : array();
					if ( 'save_callback_request' === ( $b['name'] ?? '' ) && ! $lead ) {
						$out  = call_user_func( $on_tool, $in );
						$lead = 0 === strpos( $out, 'OK' );
						$results[] = array( 'type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => $out, 'is_error' => ! $lead );
					} else {
						$results[] = array( 'type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => 'Already sent or unknown tool.', 'is_error' => true );
					}
				}
				// Claude's turn goes back unchanged (thinking blocks included), then all results in one message.
				$messages[] = array( 'role' => 'assistant', 'content' => $content );
				$messages[] = array( 'role' => 'user', 'content' => $results );
				continue;
			}

			$text = '';
			foreach ( $content as $b ) {
				if ( 'text' === ( $b['type'] ?? '' ) ) {
					$text .= $b['text'];
				}
			}
			$text = trim( $text );
			if ( '' !== $text && PFA_Prompt::has_banned( $text ) && ! $retry ) {
				// One more try, with a reminder, before the reply is shown.
				$retry      = true;
				$messages[] = array( 'role' => 'assistant', 'content' => $content );
				$messages[] = array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => '[Automatic check, not from the visitor] Your last reply used a banned word (лекува, гарантирано, гаранция, чудо or similar). Rewrite the same reply without it and without promising any result.' ) ) );
				continue;
			}
			if ( '' === $text || PFA_Prompt::has_banned( $text ) ) {
				return array( 'text' => '', 'ok' => false, 'usage' => $usage, 'lead' => $lead, 'error' => 'empty' );
			}
			return array( 'text' => $text, 'ok' => true, 'usage' => $usage, 'lead' => $lead );
		}
		return array( 'text' => '', 'ok' => false, 'usage' => $usage, 'lead' => $lead, 'error' => 'loop' );
	}

	private static function send( $body, $key ) {
		if ( self::$send ) {
			return call_user_func( self::$send, $body, $key );
		}
		$r = wp_remote_post(
			self::URL,
			array(
				'timeout' => 45,
				'headers' => array(
					'content-type'      => 'application/json',
					'x-api-key'         => $key,
					'anthropic-version' => self::VERSION,
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return array( 'code' => 0, 'json' => null );
		}
		return array( 'code' => (int) wp_remote_retrieve_response_code( $r ), 'json' => json_decode( wp_remote_retrieve_body( $r ), true ) );
	}
}
