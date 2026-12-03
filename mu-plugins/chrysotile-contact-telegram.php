<?php
/**
 * Plugin Name: Chrysotile — отправка заявок «Контакты» в Telegram
 * Description: Одна реализация отправки для любой темы (mu-plugin загружается раньше темы, поэтому версия из functions.php не используется). Токен и чат берутся из wp-config.php: CHRYSOTILE_TG_BOT_TOKEN, CHRYSOTILE_TG_CHAT_ID.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CHRYSOTILE_TG_TIMEOUT   = 8;    // Секунд на один запрос.
const CHRYSOTILE_TG_MAX_TEXT  = 4000; // Лимит Telegram — 4096 символов на сообщение.

function chrysotile_tg_config() {
	$token = defined( 'CHRYSOTILE_TG_BOT_TOKEN' ) ? (string) CHRYSOTILE_TG_BOT_TOKEN : '';
	$chat  = defined( 'CHRYSOTILE_TG_CHAT_ID' ) ? (string) CHRYSOTILE_TG_CHAT_ID : '';
	return array(
		trim( (string) apply_filters( 'chrysotile_contact_telegram_bot_token', $token ) ),
		trim( (string) apply_filters( 'chrysotile_contact_telegram_chat_id', $chat ) ),
	);
}

/**
 * Убирает токен из любых строк, которые попадают в лог или в админку.
 */
function chrysotile_tg_mask( $text, $token ) {
	return '' === $token ? (string) $text : str_replace( $token, '***', (string) $text );
}

function chrysotile_tg_build_text( $name, $phone, $email, $message, $source = '' ) {
	$e = static function ( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	};

	$title = 'app' === $source ? 'Новая заявка из приложения' : 'Новая заявка с сайта';
	$head  = '📩 <b>' . $title . "</b>\n\n"
		. '<b>Имя:</b> ' . $e( $name ) . "\n"
		. '<b>Телефон:</b> ' . $e( $phone ) . "\n"
		. '<b>Почта:</b> ' . $e( $email ) . "\n\n"
		. "<b>Сообщение:</b>\n";

	$room = CHRYSOTILE_TG_MAX_TEXT - mb_strlen( $head ) - 40;
	$msg  = (string) $message;
	if ( mb_strlen( $msg ) > $room ) {
		$msg = mb_substr( $msg, 0, max( 0, $room ) ) . "…\n[обрезано, полный текст — в админке: Инструменты → Заявки контактов]";
	}

	return $head . $e( $msg );
}

/**
 * Один POST в Bot API. Возвращает [http_code, body_array|null, wp_error_message].
 */
function chrysotile_tg_request( $token, $chat_id, $text ) {
	$res = wp_remote_post(
		'https://api.telegram.org/bot' . $token . '/sendMessage',
		array(
			'timeout'     => CHRYSOTILE_TG_TIMEOUT,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'        => wp_json_encode(
				array(
					'chat_id'              => $chat_id,
					'text'                 => $text,
					'parse_mode'           => 'HTML',
					'link_preview_options' => array( 'is_disabled' => true ),
				)
			),
		)
	);

	if ( is_wp_error( $res ) ) {
		return array( 0, null, $res->get_error_message() );
	}
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	return array( (int) wp_remote_retrieve_response_code( $res ), is_array( $body ) ? $body : null, '' );
}

if ( ! function_exists( 'chrysotile_contact_send_to_telegram' ) ) {
	/**
	 * Отправка заявки в Telegram.
	 * Максимум 2 запроса: повтор только при сетевой ошибке, 429, 5xx или смене id чата (группа → супергруппа).
	 *
	 * @return array{ok: bool, reason: string, debug: string, telegram_message_id: int}
	 */
	function chrysotile_contact_send_to_telegram( $name, $phone, $email, $message, $source = '' ) {
		list( $token, $chat_id ) = chrysotile_tg_config();

		if ( '' === $token || '' === $chat_id ) {
			return array( 'ok' => false, 'reason' => 'telegram_config', 'debug' => 'Не заданы CHRYSOTILE_TG_BOT_TOKEN / CHRYSOTILE_TG_CHAT_ID в wp-config.php', 'telegram_message_id' => 0 );
		}

		$text = chrysotile_tg_build_text( $name, $phone, $email, $message, $source );

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			list( $code, $body, $net_err ) = chrysotile_tg_request( $token, $chat_id, $text );

			if ( 200 === $code && ! empty( $body['ok'] ) ) {
				return array(
					'ok'                  => true,
					'reason'              => '',
					'debug'               => '',
					'telegram_message_id' => isset( $body['result']['message_id'] ) ? (int) $body['result']['message_id'] : 0,
				);
			}

			// Группа стала супергруппой — у чата новый id.
			if ( ! empty( $body['parameters']['migrate_to_chat_id'] ) ) {
				$chat_id = (string) $body['parameters']['migrate_to_chat_id'];
				error_log( 'chrysotile_contact telegram: чат переехал, обновите CHRYSOTILE_TG_CHAT_ID на ' . $chat_id ); // phpcs:ignore
				continue;
			}

			$retryable = '' !== $net_err || 429 === $code || $code >= 500;
			if ( ! $retryable || 2 === $attempt ) {
				break;
			}
			// Короткая пауза; retry_after от Telegram учитываем, но не дольше 3 с — посетитель ждёт.
			$wait = isset( $body['parameters']['retry_after'] ) ? (int) $body['parameters']['retry_after'] : 1;
			sleep( min( 3, max( 1, $wait ) ) );
		}

		if ( '' !== $net_err ) {
			$reason = 'telegram_http';
			$debug  = 'Сеть: ' . $net_err;
		} else {
			$reason = 'telegram_api';
			$debug  = 'Telegram API: HTTP ' . $code . ', ' . ( ! empty( $body['description'] ) ? (string) $body['description'] : 'unknown' );
		}
		$debug = chrysotile_tg_mask( $debug, $token );
		error_log( 'chrysotile_contact telegram fail: ' . $debug ); // phpcs:ignore

		return array( 'ok' => false, 'reason' => $reason, 'debug' => $debug, 'telegram_message_id' => 0 );
	}
}

/**
 * Заявки из мобильного приложения (POST /wp-json/chrysotile/v1/contact):
 * раньше уходили через wp_mail (почта на сервере не настроена → ошибка 500).
 * Теперь — как с сайта: сохраняются в «Заявки контактов» и отправляются в того же бота.
 * Антиспам (chrysotile-contact-antispam.php) срабатывает раньше, с приоритетом 5.
 */
function chrysotile_tg_app_contact( $response, $server, $request ) {
	if ( null !== $response || ! $request instanceof WP_REST_Request || '/chrysotile/v1/contact' !== $request->get_route()
		|| 'POST' !== $request->get_method() ) {
		return $response;
	}

	$name    = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$phone   = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	$email   = sanitize_email( (string) $request->get_param( 'email' ) );
	$message = sanitize_textarea_field( (string) $request->get_param( 'message' ) );
	$consent = (bool) $request->get_param( 'consent' );

	$user = get_current_user_id() > 0 ? wp_get_current_user() : null;
	if ( $user instanceof WP_User && $user->exists() ) {
		$name  = '' !== $user->display_name ? $user->display_name : $user->user_login;
		$email = $user->user_email;
	}

	if ( '' === $name ) {
		return new WP_REST_Response( array( 'message' => 'Укажите имя.' ), 400 );
	}
	if ( ! is_email( $email ) ) {
		return new WP_REST_Response( array( 'message' => 'Укажите корректный email.' ), 400 );
	}
	if ( '' === $message ) {
		return new WP_REST_Response( array( 'message' => 'Напишите сообщение.' ), 400 );
	}
	if ( '' === $phone ) {
		return new WP_REST_Response( array( 'message' => 'Укажите телефон.' ), 400 );
	}
	if ( ! $consent ) {
		return new WP_REST_Response( array( 'message' => 'Нужно согласие на обработку данных.' ), 400 );
	}

	$entry_id = function_exists( 'chrysotile_contact_create_entry' )
		? chrysotile_contact_create_entry( array( 'name' => $name, 'phone' => $phone, 'email' => $email, 'message' => '[Приложение] ' . $message, 'consent' => true ) )
		: 0;

	$send = chrysotile_contact_send_to_telegram( $name, $phone, $email, $message, 'app' );

	if ( $entry_id && function_exists( 'chrysotile_contact_update_entry_result' ) ) {
		chrysotile_contact_update_entry_result( $entry_id, ! empty( $send['ok'] ), (string) $send['debug'], (int) $send['telegram_message_id'] );
	}

	// Заявка сохранена в админке даже при сбое Telegram — пользователю не показываем ошибку, если запись есть.
	if ( ! empty( $send['ok'] ) || $entry_id ) {
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
	return new WP_REST_Response( array( 'message' => 'Не удалось отправить сообщение. Попробуйте позже.' ), 500 );
}
add_filter( 'rest_pre_dispatch', 'chrysotile_tg_app_contact', 10, 3 );
