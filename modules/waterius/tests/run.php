<?php
/**
 * Тесты чистых функций модуля. Запуск: php modules/waterius/tests/run.php
 *
 * MajorDoMo и база данных не нужны — проверяется только waterius_api.php.
 */

require_once(dirname(__FILE__) . '/../waterius_api.php');

$failed = 0;
$passed = 0;

function check($title, $condition, $details = '')
{
    global $failed, $passed;
    if ($condition) {
        $passed++;
        echo "  ok   " . $title . "\n";
    } else {
        $failed++;
        echo "  FAIL " . $title . ($details !== '' ? ' — ' . $details : '') . "\n";
    }
}

function is_same($title, $actual, $expected)
{
    check($title, $actual === $expected, 'получено ' . json_encode($actual, JSON_UNESCAPED_UNICODE)
        . ', ожидалось ' . json_encode($expected, JSON_UNESCAPED_UNICODE));
}

function utc($datetime)
{
    return strtotime($datetime . ' UTC');
}

$key = 'abcdef0123456789abcdef0123456789';
$minute = waterius_send_minute($key);

echo "Сборка запроса\n";

$slots = array(
    array('TITLE' => 'Т1', 'DATA_TYPE' => 2, 'VALUE' => '1234.5', 'SERIAL' => '12345'),
    array('TITLE' => 'Т2', 'DATA_TYPE' => WATERIUS_TYPE_UNUSED, 'VALUE' => '99', 'SERIAL' => ''),
    array('TITLE' => 'Т3', 'DATA_TYPE' => 2, 'VALUE' => '77.25', 'SERIAL' => ''),
);
$built = waterius_build_payload($key, 'MajorDoMo', $slots);

is_same('ключ уходит как есть', $built['payload']['key'], $key);
is_same('имя устройства', $built['payload']['name'], 'MajorDoMo');
is_same('первый слот стал ch0', $built['payload']['ch0'], 1234.5);
is_same('тип первого канала', $built['payload']['data_type0'], 2);
is_same('серийный номер первого канала', $built['payload']['serial0'], '12345');
is_same('третий слот стал ch1, а не ch2', $built['payload']['ch1'], 77.25);
check('серийный номер не отправляется пустым', !isset($built['payload']['serial1']));
check('неиспользуемый слот пропущен', !isset($built['payload']['ch2']));
is_same('число каналов', $built['channels'], 2);
is_same('пропусков нет', count($built['skipped']), 0);

$built = waterius_build_payload($key, '', array(
    array('TITLE' => 'Свет', 'DATA_TYPE' => 2, 'VALUE' => 'нет данных', 'SERIAL' => ''),
    array('TITLE' => 'Вода', 'DATA_TYPE' => 0, 'VALUE' => null, 'SERIAL' => ''),
    array('TITLE' => 'Газ', 'DATA_TYPE' => 3, 'VALUE' => '5', 'SERIAL' => ''),
));
is_same('нечисловые значения пропущены', $built['channels'], 1);
is_same('годное значение стало ch0', $built['payload']['ch0'], 5.0);
is_same('пропуски описаны', count($built['skipped']), 2);
check('в описании пропуска есть название счётчика', strpos($built['skipped'][0], 'Свет') === 0);
check('пустое имя устройства не отправляется', !isset($built['payload']['name']));

$built = waterius_build_payload($key, str_repeat('и', 150), array(
    array('TITLE' => 'Т1', 'DATA_TYPE' => 2, 'VALUE' => 1, 'SERIAL' => str_repeat('9', 40)),
));
is_same('имя обрезано до 100 символов', mb_strlen($built['payload']['name']), 100);
is_same('серийный номер обрезан до 15 символов', mb_strlen($built['payload']['serial0']), 15);

$built = waterius_build_payload($key, 'MajorDoMo', array(
    array('TITLE' => 'Т1', 'DATA_TYPE' => WATERIUS_TYPE_UNUSED, 'VALUE' => 1, 'SERIAL' => ''),
));
is_same('без используемых слотов каналов нет', $built['channels'], 0);
check('без каналов в теле остаётся только ключ и имя', !isset($built['payload']['ch0']));

echo "\nСчётчики и тарифы\n";

// Коды берутся из облака (DATA_TYPES в бэкенде waterius.ru). Тарифные зоны
// электричества — отдельные коды, по ним кабинет и УК различают тарифы.
$expected_types = array(
    -1 => 'Не используется',
    0 => 'Холодная вода',
    1 => 'Горячая вода',
    2 => 'Электричество',
    3 => 'Газ',
    4 => 'Отопление (ГКал)',
    5 => 'Электричество (День)',
    6 => 'Электричество (Ночь)',
    7 => 'Электричество (Пик)',
    8 => 'Электричество (Полупик)',
    9 => 'Питьевая вода',
    10 => 'Другой',
    11 => 'Электричество (всего)',
    12 => 'Отопление (КВт)',
    13 => 'Водоотведение',
    14 => 'Отопление (ГДж)',
);

$types = waterius_types();
ksort($types);
ksort($expected_types);
is_same('список типов совпадает с облаком', $types, $expected_types);

foreach (array(5 => 'День', 6 => 'Ночь', 7 => 'Пик', 8 => 'Полупик') as $type => $zone) {
    check('тарифная зона «' . $zone . '» на месте', isset($types[$type]));
}

// Двухтарифный счётчик: зоны различаются кодом, серийный номер один и тот же.
$built = waterius_build_payload($key, 'MajorDoMo', array(
    array('TITLE' => 'День', 'DATA_TYPE' => 5, 'VALUE' => '12345.6', 'SERIAL' => '0110731'),
    array('TITLE' => 'Ночь', 'DATA_TYPE' => 6, 'VALUE' => '7890.1', 'SERIAL' => '0110731'),
));
is_same('день ушёл своим кодом', $built['payload']['data_type0'], 5);
is_same('ночь ушла своим кодом', $built['payload']['data_type1'], 6);
is_same('серийный номер у тарифов общий',
    $built['payload']['serial0'], $built['payload']['serial1']);

echo "\nРасписание\n";

check('минута отправки в диапазоне 0..9', $minute >= 0 && $minute <= 9);
is_same('минута зависит только от ключа', waterius_send_minute($key), $minute);
is_same('время отправки в человеческом виде', waterius_send_time_utc($key), sprintf('12:0%d', $minute));

$today = '2026-08-12';
check('отправляем в свою минуту',
    waterius_is_send_time($key, '', utc($today . ' 12:0' . $minute . ':00')));
check('отправляем и позже внутри окна, если тик пропущен',
    waterius_is_send_time($key, '', utc($today . ' 12:09:00')));
check('до своей минуты не отправляем',
    $minute == 0 || !waterius_is_send_time($key, '', utc($today . ' 12:00:00')));
check('после окна не отправляем',
    !waterius_is_send_time($key, '', utc($today . ' 12:10:00')));
check('в другой час не отправляем',
    !waterius_is_send_time($key, '', utc($today . ' 03:0' . $minute . ':00')));
check('дважды в сутки не отправляем',
    !waterius_is_send_time($key, $today, utc($today . ' 12:0' . $minute . ':00')));
check('на следующий день отправляем снова',
    waterius_is_send_time($key, $today, utc('2026-08-13 12:0' . $minute . ':00')));
check('пропущенный день не догоняем вечером',
    !waterius_is_send_time($key, '2026-08-10', utc($today . ' 20:00:00')));

echo "\nОтправка и повторы\n";

$calls = array();
$responses = array();
$sender = function ($url, $body, $timeout) use (&$calls, &$responses) {
    $calls[] = array('url' => $url, 'body' => $body, 'timeout' => $timeout);
    return array_shift($responses);
};
$sleeper = function ($seconds) {
};

$responses = array(array('code' => 200, 'body' => '', 'error' => ''));
$calls = array();
$result = waterius_post(WATERIUS_URL, array('key' => $key, 'ch0' => 1.5),
    array('sender' => $sender, 'sleeper' => $sleeper));
is_same('успех с первой попытки', $result['attempts'], 1);
is_same('адрес облака', $calls[0]['url'], 'https://uc.waterius.ru');
is_same('тело — JSON', json_decode($calls[0]['body'], true), array('key' => $key, 'ch0' => 1.5));

$responses = array(
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
    array('code' => 502, 'body' => 'bad gateway', 'error' => ''),
    array('code' => 200, 'body' => '', 'error' => ''),
);
$calls = array();
$result = waterius_post(WATERIUS_URL, array('key' => $key), array('sender' => $sender, 'sleeper' => $sleeper));
is_same('сетевую ошибку и 5xx повторяем', $result['attempts'], 3);
is_same('в итоге успех', $result['code'], 200);

$responses = array(
    array('code' => 400, 'body' => 'Incorrect fields: key', 'error' => ''),
    array('code' => 200, 'body' => '', 'error' => ''),
);
$calls = array();
$result = waterius_post(WATERIUS_URL, array('key' => 'x'), array('sender' => $sender, 'sleeper' => $sleeper));
is_same('400 не повторяем', $result['attempts'], 1);
is_same('после 400 второй попытки не было', count($calls), 1);

$responses = array(
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
);
$result = waterius_post(WATERIUS_URL, array('key' => $key), array('sender' => $sender, 'sleeper' => $sleeper));
is_same('больше трёх попыток не делаем', $result['attempts'], 3);

echo "\nРазбор ответа\n";

$described = waterius_describe_response(array('code' => 200, 'body' => '', 'error' => ''));
check('200 — принято', $described['ok'] === true);

$described = waterius_describe_response(array('code' => 400, 'body' => 'Incorrect fields: key', 'error' => ''));
check('400 — не принято', $described['ok'] === false);
check('400 показывает ответ сервера', strpos($described['text'], 'Incorrect fields: key') !== false);

$described = waterius_describe_response(array('code' => 404, 'body' => '', 'error' => ''));
check('404 — подсказка про ключ', strpos($described['text'], 'ключ') !== false || strpos($described['text'], 'Ключ') !== false);

$described = waterius_describe_response(array('code' => 0, 'body' => '', 'error' => 'Connection timed out'));
check('нет связи — показываем ошибку curl', strpos($described['text'], 'Connection timed out') !== false);

$described = waterius_describe_response(array('code' => 503, 'body' => 'oops', 'error' => ''));
check('прочие коды показываем как есть', strpos($described['text'], '503') !== false);

echo "\nИтого: пройдено $passed, провалено $failed\n";
exit($failed > 0 ? 1 : 0);
