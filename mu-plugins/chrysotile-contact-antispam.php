<?php
/**
 * Plugin Name: Chrysotile — антиспам формы «Контакты»
 * Description: Cloudflare Turnstile, поле-ловушка, проверка времени заполнения, фильтр ссылок и лимит по IP для формы на /kontakty/ и для /wp-json/chrysotile/v1/contact. Спам сохраняется со статусом «spam» и в Telegram не уходит.
 * Version: 1.0.0
 *
 * Ключи Turnstile задаются в wp-config.php:
 *   define( 'CHRYSOTILE_TURNSTILE_SITE_KEY', '...' );
 *   define( 'CHRYSOTILE_TURNSTILE_SECRET_KEY', '...' );
 * Пока ключей нет, капча не показывается и не проверяется (остальные фильтры работают).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CHRYSOTILE_AS_MIN_SECONDS = 4;   // Быстрее — бот.
const CHRYSOTILE_AS_MAX_LINKS   = 1;   // Больше ссылок — спам.
const CHRYSOTILE_AS_RATE_LIMIT  = 3;   // Заявок с одного IP…
const CHRYSOTILE_AS_RATE_WINDOW = HOUR_IN_SECONDS; // …за этот период.

function chrysotile_as_turnstile_enabled() {
	return defined( 'CHRYSOTILE_TURNSTILE_SITE_KEY' ) && defined( 'CHRYSOTILE_TURNSTILE_SECRET_KEY' )
		&& '' !== CHRYSOTILE_TURNSTILE_SITE_KEY && '' !== CHRYSOTILE_TURNSTILE_SECRET_KEY;
}

function chrysotile_as_ip() {
	// Apache mod_remoteip уже подставляет реальный IP из CF-Connecting-IP.
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * Дополнительные поля формы (вызывается из page-kontakty.php).
 */
function chrysotile_as_form_fields() {
	$ts  = time();
	$sig = wp_hash( 'chrysotile_contact_ts|' . $ts );
	?>
	<div class="chrysotile-hp" aria-hidden="true" style="position:absolute!important;left:-10000px!important;top:auto;width:1px;height:1px;overflow:hidden;">
		<label for="chrysotile_contact_website">Website</label>
		<input type="text" id="chrysotile_contact_website" name="chrysotile_contact_website" value="" tabindex="-1" autocomplete="off" />
	</div>
	<input type="hidden" name="chrysotile_contact_ts" value="<?php echo esc_attr( $ts . '.' . $sig ); ?>" />
	<?php if ( chrysotile_as_turnstile_enabled() ) : ?>
		<div class="chrysotile-contacts-captcha" style="margin:12px 0;">
			<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( CHRYSOTILE_TURNSTILE_SITE_KEY ); ?>" data-language="ru" data-action="contact"></div>
		</div>
		<?php
		wp_print_script_tag(
			array(
				'src'   => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
				'async' => true,
				'defer' => true,
			)
		);
	endif;
}
add_action( 'chrysotile_contact_form_fields', 'chrysotile_as_form_fields' );

/**
 * Количество ссылок в тексте.
 */
function chrysotile_as_count_links( $text ) {
	$n  = preg_match_all( '~(?:https?://|www\.)\S+~iu', $text );
	$n += preg_match_all( '~(?<![@\w/.])[\p{L}\d-]+\.(?:ru|рф|su|com|net|org|info|ph|io|top|xyz|site|online|shop)(?:/\S*)?(?!\w)~iu', preg_replace( '~(?:https?://|www\.)\S+~iu', ' ', $text ) );
	return (int) $n;
}

/**
 * Проверка текста (общая для сайта и приложения). Возвращает причину или ''.
 */
function chrysotile_as_check_content( $name, $email, $message ) {
	$text = $name . "\n" . $message;

	if ( chrysotile_as_count_links( $text ) > CHRYSOTILE_AS_MAX_LINKS ) {
		return 'links';
	}
	// Сайт русско/казахскоязычный: сообщение совсем без кириллицы — почти всегда спам.
	if ( ! preg_match( '/\p{Cyrillic}/u', $message ) ) {
		return 'no_cyrillic';
	}
	$stop = '~(telegra\.ph|casino|казино|viagra|crypto|криптовалют|\$\d{2,}[\d,]*\s*per\s*month|seo[- ]?продвижен|прогон|xrumer)~iu';
	if ( preg_match( $stop, $text . ' ' . $email ) ) {
		return 'stopword';
	}
	return '';
}

/**
 * Лимит заявок по IP. Возвращает true, если лимит превышен.
 */
function chrysotile_as_rate_limited( $scope ) {
	$ip = chrysotile_as_ip();
	if ( '' === $ip ) {
		return false;
	}
	$key   = 'chr_as_' . $scope . '_' . md5( $ip );
	$count = (int) get_transient( $key );
	if ( $count >= CHRYSOTILE_AS_RATE_LIMIT ) {
		return true;
	}
	set_transient( $key, $count + 1, CHRYSOTILE_AS_RATE_WINDOW );
	return false;
}

function chrysotile_as_verify_turnstile( $token ) {
	if ( '' === $token ) {
		return false;
	}
	$res = wp_remote_post(
		'https://challenges.cloudflare.com/turnstile/v0/siteverify',
		array(
			'timeout' => 10,
			'body'    => array(
				'secret'   => CHRYSOTILE_TURNSTILE_SECRET_KEY,
				'response' => $token,
				'remoteip' => chrysotile_as_ip(),
			),
		)
	);
	if ( is_wp_error( $res ) ) {
		// Cloudflare недоступен — не теряем возможную настоящую заявку, остальные фильтры всё равно отработали.
		error_log( 'chrysotile antispam: turnstile verify error ' . $res->get_error_message() ); // phpcs:ignore
		return true;
	}
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	return ! empty( $body['success'] );
}

/**
 * Сохранить отсеянную заявку со статусом spam (для проверки в админке), без отправки в Telegram.
 */
function chrysotile_as_store_spam( $reason ) {
	global $wpdb;
	if ( ! function_exists( 'chrysotile_contact_table_name' ) ) {
		return;
	}
	$get = static function ( $k ) {
		return isset( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore
	};
	// Чистим старый спам (старше 30 дней), чтобы таблица не разрасталась.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . chrysotile_contact_table_name() . " WHERE status = 'spam' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	$wpdb->insert(
		chrysotile_contact_table_name(),
		array(
			'created_at' => current_time( 'mysql' ),
			'name'       => mb_substr( sanitize_text_field( $get( 'chrysotile_contact_name' ) ), 0, 191 ),
			'phone'      => mb_substr( sanitize_text_field( $get( 'chrysotile_contact_phone' ) ), 0, 64 ),
			'email'      => mb_substr( sanitize_text_field( $get( 'chrysotile_contact_email' ) ), 0, 191 ),
			'message'    => sanitize_textarea_field( $get( 'chrysotile_contact_message' ) ),
			'consent'    => '1' === $get( 'chrysotile_contact_consent' ) ? 1 : 0,
			'status'     => 'spam',
			'attempts'   => 0,
			'last_error' => 'antispam: ' . $reason . ' / IP ' . chrysotile_as_ip(),
		)
	);
}

/**
 * Проверка формы сайта до штатного обработчика темы.
 */
function chrysotile_as_check_site_form() {
	$post = static function ( $k ) {
		return isset( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore
	};

	// Без nonce пусть отработает штатная ошибка темы.
	if ( '' === $post( 'chrysotile_contact_nonce' ) ) {
		return;
	}

	$silent = ''; // Причины, при которых боту показываем «успех».
	$shown  = ''; // Причины, о которых честно говорим человеку.

	if ( '' !== $post( 'chrysotile_contact_website' ) ) {
		$silent = 'honeypot';
	}

	if ( '' === $silent ) {
		$parts = explode( '.', $post( 'chrysotile_contact_ts' ), 2 );
		if ( 2 !== count( $parts ) || ! hash_equals( wp_hash( 'chrysotile_contact_ts|' . (int) $parts[0] ), $parts[1] ) ) {
			$silent = 'no_ts';
		} elseif ( time() - (int) $parts[0] < CHRYSOTILE_AS_MIN_SECONDS ) {
			$silent = 'too_fast';
		}
	}

	if ( '' === $silent && chrysotile_as_turnstile_enabled()
		&& ! chrysotile_as_verify_turnstile( $post( 'cf-turnstile-response' ) ) ) {
		$shown = 'captcha';
	}

	if ( '' === $silent && '' === $shown ) {
		$silent = chrysotile_as_check_content(
			sanitize_text_field( $post( 'chrysotile_contact_name' ) ),
			sanitize_text_field( $post( 'chrysotile_contact_email' ) ),
			sanitize_textarea_field( $post( 'chrysotile_contact_message' ) )
		);
	}

	if ( '' === $silent && '' === $shown && chrysotile_as_rate_limited( 'site' ) ) {
		$shown = 'rate_limit';
	}

	if ( '' === $silent && '' === $shown ) {
		return; // Чисто — дальше штатный обработчик темы (сохранение + Telegram).
	}

	chrysotile_as_store_spam( '' !== $silent ? $silent : $shown );

	if ( function_exists( 'chrysotile_contact_redirect' ) ) {
		chrysotile_contact_redirect( '' !== $silent ? 'sent' : 'error', $shown );
	}
	wp_safe_redirect( home_url( '/kontakty/' ) );
	exit;
}
add_action( 'admin_post_nopriv_chrysotile_contact', 'chrysotile_as_check_site_form', 1 );
add_action( 'admin_post_chrysotile_contact', 'chrysotile_as_check_site_form', 1 );

/**
 * Текст ошибок капчи/лимита на странице «Контакты».
 */
function chrysotile_as_error_notice() {
	$reason = isset( $_GET['contact_reason'] ) ? sanitize_key( wp_unslash( $_GET['contact_reason'] ) ) : ''; // phpcs:ignore
	$texts  = array(
		'captcha'    => 'Не удалось пройти проверку «я не робот». Обновите страницу и попробуйте ещё раз.',
		'rate_limit' => 'Слишком много сообщений подряд. Попробуйте через час или позвоните нам.',
	);
	if ( isset( $texts[ $reason ] ) ) {
		echo '<p class="chrysotile-contacts-notice chrysotile-contacts-notice--error" role="alert" style="color:#b32d2e;font-weight:600;">' . esc_html( $texts[ $reason ] ) . '</p>';
	}
}
add_action( 'chrysotile_contact_form_fields', 'chrysotile_as_error_notice', 5 );

/**
 * Мобильное приложение: те же фильтры текста + лимит (капчи там нет).
 */
function chrysotile_as_check_rest( $response, $server, $request ) {
	// rest_pre_dispatch: непустой ответ прерывает обработку (rest_request_before_callbacks прерывает только WP_Error).
	if ( null !== $response || ! $request instanceof WP_REST_Request || '/chrysotile/v1/contact' !== $request->get_route()
		|| 'POST' !== $request->get_method() ) {
		return $response;
	}
	$reason = chrysotile_as_check_content(
		sanitize_text_field( (string) $request->get_param( 'name' ) ),
		sanitize_email( (string) $request->get_param( 'email' ) ),
		sanitize_textarea_field( (string) $request->get_param( 'message' ) )
	);
	if ( '' !== $reason ) {
		error_log( 'chrysotile antispam (app): ' . $reason . ' / IP ' . chrysotile_as_ip() ); // phpcs:ignore
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
	if ( chrysotile_as_rate_limited( 'app' ) ) {
		return new WP_REST_Response( array( 'message' => 'Слишком много сообщений. Попробуйте позже.' ), 429 );
	}
	return $response;
}
add_filter( 'rest_pre_dispatch', 'chrysotile_as_check_rest', 5, 3 );
