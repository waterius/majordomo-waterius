<?php
/**
 * Ватериус: отправка показаний счётчиков в облако waterius.ru.
 *
 * Файл намеренно не зависит от MajorDoMo: здесь только чистые функции,
 * которые можно подключить и протестировать отдельно (см. tests/run.php).
 *
 * @package MajorDoMo
 * @author Waterius <support@waterius.ru> https://waterius.ru/
 */

if (!defined('WATERIUS_URL')) {
    // Эндпойнт «умного дома». Тот же, что используют WirenBoard, SprutHub и Home Assistant.
    define('WATERIUS_URL', 'https://uc.waterius.ru');
}
if (!defined('WATERIUS_TYPE_UNUSED')) {
    // Внутренний маркер модуля: слот счётчика не используется. В облако не уходит.
    define('WATERIUS_TYPE_UNUSED', -1);
}
if (!defined('WATERIUS_SEND_HOUR_UTC')) {
    // Отправка раз в сутки в 12:0X UTC. Минута X зависит от ключа (см. waterius_send_minute).
    define('WATERIUS_SEND_HOUR_UTC', 12);
}
if (!defined('WATERIUS_TOTAL_CHANNELS')) {
    define('WATERIUS_TOTAL_CHANNELS', 3);
}
if (!defined('WATERIUS_ATTEMPTS')) {
    define('WATERIUS_ATTEMPTS', 3);
}
if (!defined('WATERIUS_TIMEOUT')) {
    define('WATERIUS_TIMEOUT', 15);
}
if (!defined('WATERIUS_RETRY_PAUSE')) {
    define('WATERIUS_RETRY_PAUSE', 3);
}

/**
 * Счётчики и тарифы облака waterius.ru (поле data_typeN).
 *
 * Значения и названия взяты из облака (DATA_TYPES в бэкенде waterius.ru), а не из
 * документации прошивки: приставка умеет ставить лишь часть типов, а у многотарифного
 * электричества каждая зона — отдельный тип, и именно по нему кабинет и управляющая
 * компания понимают, какой это тариф.
 *
 * @return array тип => название
 */
function waterius_types()
{
    return array(
        WATERIUS_TYPE_UNUSED => 'Не используется',

        0 => 'Холодная вода',
        1 => 'Горячая вода',
        9 => 'Питьевая вода',

        2 => 'Электричество',
        5 => 'Электричество (День)',
        6 => 'Электричество (Ночь)',
        7 => 'Электричество (Пик)',
        8 => 'Электричество (Полупик)',
        11 => 'Электричество (всего)',

        3 => 'Газ',

        4 => 'Отопление (ГКал)',
        12 => 'Отопление (КВт)',
        14 => 'Отопление (ГДж)',

        13 => 'Водоотведение',
        10 => 'Другой',
    );
}

/**
 * Минута отправки внутри часа: 0..9, детерминированно от ключа устройства.
 *
 * Нужна, чтобы тысячи инсталляций модуля не били в облако в одну и ту же секунду.
 *
 * @param string $key ключ устройства
 * @return int 0..9
 */
function waterius_send_minute($key)
{
    $key = trim((string)$key);
    if ($key === '') {
        return 0;
    }
    $unsigned = sprintf('%u', crc32($key));
    return (int)substr($unsigned, -1);
}

/**
 * Время отправки в человекочитаемом виде, например «12:03».
 *
 * @param string $key ключ устройства
 * @return string
 */
function waterius_send_time_utc($key)
{
    return sprintf('%02d:%02d', WATERIUS_SEND_HOUR_UTC, waterius_send_minute($key));
}

/**
 * Пора ли отправлять показания.
 *
 * Отправляем один раз в сутки, в окне 12:0X..12:09 UTC. Если MajorDoMo был выключен
 * в это время, догоняющей отправки нет — показания уйдут на следующий день.
 *
 * @param string $key ключ устройства (задаёт минуту начала окна)
 * @param string $last_sent_date дата последней попытки, gmdate('Y-m-d')
 * @param int $now_ts текущее время (unix)
 * @return bool
 */
function waterius_is_send_time($key, $last_sent_date, $now_ts)
{
    if ((int)gmdate('H', $now_ts) !== WATERIUS_SEND_HOUR_UTC) {
        return false;
    }
    $minute = (int)gmdate('i', $now_ts);
    if ($minute < waterius_send_minute($key) || $minute > 9) {
        return false;
    }
    return trim((string)$last_sent_date) !== gmdate('Y-m-d', $now_ts);
}

/**
 * Собирает тело запроса из слотов счётчиков.
 *
 * Слоты с типом WATERIUS_TYPE_UNUSED и слоты с нечисловым значением пропускаются.
 * Каналы нумеруются подряд от нуля по используемым слотам: если настроен только
 * третий слот, он уедет как ch0/data_type0.
 *
 * @param string $key ключ устройства
 * @param string $name название устройства в кабинете
 * @param array $slots список слотов: DATA_TYPE, VALUE, SERIAL, TITLE
 * @return array payload, channels (сколько каналов попало в запрос), skipped (описания пропусков)
 */
function waterius_build_payload($key, $name, $slots)
{
    $payload = array('key' => trim((string)$key));

    $name = trim((string)$name);
    if ($name !== '') {
        $payload['name'] = mb_substr($name, 0, 100);
    }

    $skipped = array();
    $number = 0;

    foreach ($slots as $index => $slot) {
        $type = isset($slot['DATA_TYPE']) ? (int)$slot['DATA_TYPE'] : WATERIUS_TYPE_UNUSED;
        if ($type === WATERIUS_TYPE_UNUSED) {
            continue;
        }

        $title = isset($slot['TITLE']) && trim((string)$slot['TITLE']) !== ''
            ? trim((string)$slot['TITLE'])
            : 'Счётчик ' . ((int)$index + 1);

        $value = isset($slot['VALUE']) ? $slot['VALUE'] : null;
        if (!is_numeric($value)) {
            $skipped[] = $title . ': значение не число (' . waterius_printable($value) . ')';
            continue;
        }

        $payload['ch' . $number] = (float)$value;
        $payload['data_type' . $number] = $type;

        $serial = isset($slot['SERIAL']) ? trim((string)$slot['SERIAL']) : '';
        if ($serial !== '') {
            $payload['serial' . $number] = mb_substr($serial, 0, 15);
        }

        $number++;
    }

    return array('payload' => $payload, 'channels' => $number, 'skipped' => $skipped);
}

/**
 * Приводит значение к короткой строке для сообщения об ошибке.
 *
 * @param mixed $value
 * @return string
 */
function waterius_printable($value)
{
    if ($value === null) {
        return 'пусто';
    }
    if (is_array($value)) {
        return 'массив';
    }
    $value = trim((string)$value);
    if ($value === '') {
        return 'пусто';
    }
    return mb_substr($value, 0, 30);
}

/**
 * Одна HTTP-попытка. Вынесена отдельно, чтобы в тестах подменяться заглушкой.
 *
 * @param string $url адрес
 * @param string $body тело запроса (JSON)
 * @param int $timeout таймаут, секунд
 * @return array code (0 при сетевой ошибке), body, error
 */
function waterius_curl_send($url, $body, $timeout)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT => $timeout,
    ));
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return array(
        'code' => $code,
        'body' => $response === false ? '' : (string)$response,
        'error' => $error,
    );
}

/**
 * Отправляет показания с повторами при сетевой ошибке и 5xx.
 *
 * Стратегия та же, что в прошивке Ватериуса: до трёх попыток.
 *
 * @param string $url адрес облака
 * @param array $payload тело запроса
 * @param array $options sender, sleeper, attempts, timeout, pause — для тестов
 * @return array code, body, error, attempts, request
 */
function waterius_post($url, $payload, $options = array())
{
    $sender = isset($options['sender']) ? $options['sender'] : 'waterius_curl_send';
    $sleeper = isset($options['sleeper']) ? $options['sleeper'] : 'sleep';
    $attempts = isset($options['attempts']) ? (int)$options['attempts'] : WATERIUS_ATTEMPTS;
    $timeout = isset($options['timeout']) ? (int)$options['timeout'] : WATERIUS_TIMEOUT;
    $pause = isset($options['pause']) ? (int)$options['pause'] : WATERIUS_RETRY_PAUSE;

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $result = array('code' => 0, 'body' => '', 'error' => 'нет попыток отправки');

    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        $result = call_user_func($sender, $url, $body, $timeout);
        $result['attempts'] = $attempt;
        $result['request'] = $body;

        $retryable = ((int)$result['code'] === 0 || (int)$result['code'] >= 500);
        if (!$retryable || $attempt === $attempts) {
            return $result;
        }
        call_user_func($sleeper, $pause);
    }

    return $result;
}

/**
 * Превращает ответ облака в понятное пользователю сообщение.
 *
 * @param array $result результат waterius_post()
 * @return array ok (принято ли облаком), text
 */
function waterius_describe_response($result)
{
    $code = isset($result['code']) ? (int)$result['code'] : 0;
    $body = isset($result['body']) ? trim((string)$result['body']) : '';
    $error = isset($result['error']) ? trim((string)$result['error']) : '';

    if ($code === 200) {
        return array('ok' => true, 'text' => 'Показания приняты облаком');
    }
    if ($code === 0) {
        return array('ok' => false, 'text' => 'Нет связи с облаком' . ($error !== '' ? ': ' . $error : ''));
    }
    if ($code === 400) {
        return array('ok' => false, 'text' => 'Облако отклонило данные: ' . mb_substr($body, 0, 200));
    }
    if ($code === 404) {
        return array('ok' => false, 'text' => 'Ключ не найден в облаке — проверьте ключ устройства в личном кабинете');
    }

    return array('ok' => false, 'text' => 'Облако ответило HTTP ' . $code . ($body !== '' ? ': ' . mb_substr($body, 0, 200) : ''));
}
