<?php
/**
 * Plugin Name: Chrysotile SMTP
 * Description: Отправка писем WordPress через SMTP. Включается, когда в wp-config.php заданы CHRYSOTILE_SMTP_* константы.
 * Version: 1.0.0
 *
 * Пример для wp-config.php (выше строки "That's all, stop editing!"):
 *
 *   define( 'CHRYSOTILE_SMTP_HOST', 'smtp.gmail.com' );   // Яндекс: smtp.yandex.ru, Mail.ru: smtp.mail.ru
 *   define( 'CHRYSOTILE_SMTP_PORT', 587 );                // 587 = TLS, 465 = SSL
 *   define( 'CHRYSOTILE_SMTP_SECURE', 'tls' );            // 'tls' или 'ssl'
 *   define( 'CHRYSOTILE_SMTP_USER', 'site@example.com' );
 *   define( 'CHRYSOTILE_SMTP_PASS', 'пароль-приложения' );
 *   define( 'CHRYSOTILE_SMTP_FROM', 'site@example.com' ); // обычно = USER
 *   define( 'CHRYSOTILE_SMTP_FROM_NAME', 'Хризотил КМ' );
 *   define( 'CHRYSOTILE_SMTP_REPLY_TO', 'info@example.com' ); // необязательно: куда уходят ответы
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'CHRYSOTILE_SMTP_HOST' ) || '' === CHRYSOTILE_SMTP_HOST ) {
	return;
}

add_action(
	'phpmailer_init',
	static function ( $phpmailer ) {
		$phpmailer->isSMTP();
		$phpmailer->Host       = CHRYSOTILE_SMTP_HOST;
		$phpmailer->Port       = defined( 'CHRYSOTILE_SMTP_PORT' ) ? (int) CHRYSOTILE_SMTP_PORT : 587;
		$phpmailer->SMTPSecure = defined( 'CHRYSOTILE_SMTP_SECURE' ) ? CHRYSOTILE_SMTP_SECURE : 'tls';
		$phpmailer->SMTPAuth   = defined( 'CHRYSOTILE_SMTP_USER' ) && '' !== CHRYSOTILE_SMTP_USER;
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = CHRYSOTILE_SMTP_USER;
			$phpmailer->Password = defined( 'CHRYSOTILE_SMTP_PASS' ) ? CHRYSOTILE_SMTP_PASS : '';
		}
		$from = defined( 'CHRYSOTILE_SMTP_FROM' ) ? CHRYSOTILE_SMTP_FROM : ( defined( 'CHRYSOTILE_SMTP_USER' ) ? CHRYSOTILE_SMTP_USER : '' );
		if ( '' !== $from ) {
			$phpmailer->setFrom( $from, defined( 'CHRYSOTILE_SMTP_FROM_NAME' ) ? CHRYSOTILE_SMTP_FROM_NAME : get_bloginfo( 'name' ), false );
			$phpmailer->Sender = $from;
		}
		// Обратный адрес: ответы на письма сайта уходят сюда, а не на noreply@.
		// Если Reply-To уже задан (например, форма передала адрес посетителя), не трогаем.
		if ( defined( 'CHRYSOTILE_SMTP_REPLY_TO' ) && '' !== CHRYSOTILE_SMTP_REPLY_TO && ! $phpmailer->getReplyToAddresses() ) {
			$phpmailer->addReplyTo( CHRYSOTILE_SMTP_REPLY_TO, defined( 'CHRYSOTILE_SMTP_FROM_NAME' ) ? CHRYSOTILE_SMTP_FROM_NAME : '' );
		}
	}
);

// Ошибки отправки — в лог Apache, чтобы было видно, почему письмо не ушло.
add_action(
	'wp_mail_failed',
	static function ( $error ) {
		error_log( 'Chrysotile SMTP: ' . $error->get_error_message() );
	}
);
