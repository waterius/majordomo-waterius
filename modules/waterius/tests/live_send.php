<?php
/**
 * Живая отправка показаний в облако — без MajorDoMo.
 *
 *   php modules/waterius/tests/live_send.php <ключ устройства> <показания> [тип счётчика] [серийный номер]
 *
 * Тип счётчика по умолчанию 2 (электричество). Ключ берётся в личном кабинете
 * waterius.ru: Устройства → Добавить → Умный дом.
 *
 * Ожидаемые результаты:
 *   верный ключ    → HTTP 200, устройство появляется в кабинете
 *   чужой ключ     → HTTP 404
 *   ключ короче 4  → HTTP 400 Incorrect fields: key
 */

require_once(dirname(__FILE__) . '/../waterius_api.php');

if ($argc < 3) {
    echo "Использование: php modules/waterius/tests/live_send.php <ключ> <показания> [тип] [серийный номер]\n";
    exit(2);
}

$key = $argv[1];
$value = $argv[2];
$type = isset($argv[3]) ? (int)$argv[3] : 2;
$serial = isset($argv[4]) ? $argv[4] : '';

$built = waterius_build_payload($key, 'MajorDoMo (тест)', array(
    array('TITLE' => 'Тестовый счётчик', 'DATA_TYPE' => $type, 'VALUE' => $value, 'SERIAL' => $serial),
));

if ($built['skipped']) {
    echo "Пропущено: " . implode('; ', $built['skipped']) . "\n";
}

echo "POST " . WATERIUS_URL . "\n";
echo json_encode($built['payload'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";

$result = waterius_post(WATERIUS_URL, $built['payload']);
$described = waterius_describe_response($result);

echo "Попыток: " . $result['attempts'] . "\n";
echo "HTTP: " . $result['code'] . "\n";
if (trim((string)$result['body']) !== '') {
    echo "Ответ: " . $result['body'] . "\n";
}
if (trim((string)$result['error']) !== '') {
    echo "Ошибка соединения: " . $result['error'] . "\n";
}
echo "Итог: " . $described['text'] . "\n";

exit($described['ok'] ? 0 : 1);
