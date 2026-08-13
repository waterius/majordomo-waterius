<?php
/**
 * Тесты класса модуля на заглушках MajorDoMo. Запуск: php modules/waterius/tests/module.php
 *
 * Проверяется то, что нельзя увидеть в чистых функциях: сохранение формы,
 * чтение показаний из свойств объектов, расписание и отметка «отправлено сегодня».
 */

require_once(dirname(__FILE__) . '/majordomo_stub.php');
require_once(dirname(__FILE__) . '/../waterius.class.php');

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

/**
 * Модуль с подменённым HTTP: ответы берутся из очереди, запросы копятся в $GLOBALS['sent'].
 */
function make_module($responses = array())
{
    $GLOBALS['responses'] = $responses;
    $GLOBALS['sent'] = array();

    $module = new waterius();
    $module->post_options = array(
        'sender' => function ($url, $body, $timeout) {
            $GLOBALS['sent'][] = json_decode($body, true);
            $response = array_shift($GLOBALS['responses']);
            return $response ? $response : array('code' => 200, 'body' => '', 'error' => '');
        },
        'sleeper' => function ($seconds) {
        },
    );
    return $module;
}

$key = 'abcdef0123456789abcdef0123456789';
$minute = waterius_send_minute($key);

echo "Сохранение формы\n";

stub_reset();
$_REQUEST = array(
    'device_key' => '  ' . $key . '  ',
    'device_name' => 'Дача',
    'title0' => 'День', 'object0' => 'Electro', 'property0' => 't1', 'data_type0' => '5', 'serial0' => '111',
    'title1' => 'Ночь', 'object1' => 'Electro', 'property1' => 't2', 'data_type1' => '6', 'serial1' => '',
    'title2' => 'Резерв', 'object2' => '', 'property2' => '', 'data_type2' => '-1', 'serial2' => '',
);
$module = make_module();
$module->getConfig();
$module->normalizeConfig();
$module->saveFormData();

$config = $GLOBALS['stub']['config'];
is_same('ключ сохранён без пробелов', $config['KEY'], $key);
is_same('название устройства сохранено', $config['NAME'], 'Дача');
is_same('тарифная зона сохранена как есть', $config['CHANNELS'][0]['DATA_TYPE'], 5);
is_same('свойство второго счётчика', $config['CHANNELS'][1]['PROPERTY'], 't2');
is_same('третий слот выключен', $config['CHANNELS'][2]['DATA_TYPE'], WATERIUS_TYPE_UNUSED);

$_REQUEST['data_type0'] = '777';
$module->saveFormData();
is_same('неизвестный тип превращается в «не используется»',
    $GLOBALS['stub']['config']['CHANNELS'][0]['DATA_TYPE'], WATERIUS_TYPE_UNUSED);

echo "\nОтправка показаний\n";

stub_reset();
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'NAME' => 'Дача',
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 't1', 'DATA_TYPE' => 5, 'SERIAL' => '111'),
        array('TITLE' => 'Ночь', 'OBJECT' => 'Electro', 'PROPERTY' => 't2', 'DATA_TYPE' => 6, 'SERIAL' => ''),
        array('TITLE' => 'Вода', 'OBJECT' => 'Water', 'PROPERTY' => 'cold', 'DATA_TYPE' => WATERIUS_TYPE_UNUSED, 'SERIAL' => ''),
    ),
);
setGlobal('Electro.t1', '12345.6');
setGlobal('Electro.t2', 777);
setGlobal('Water.cold', 42);

$module = make_module(array(array('code' => 200, 'body' => '', 'error' => '')));
$result = $module->sendNow('manual');

check('отправка удалась', $result['ok'] === true, $result['text']);
is_same('запрос был один', count($GLOBALS['sent']), 1);
$payload = $GLOBALS['sent'][0];
is_same('показания первого тарифа', $payload['ch0'], 12345.6);
// json_encode(777.0) отдаёт "777", поэтому сравниваем как число, а не как тип
is_same('показания второго тарифа', (float)$payload['ch1'], 777.0);
check('выключенный слот не отправлен', !isset($payload['ch2']));
is_same('имя устройства ушло', $payload['name'], 'Дача');
is_same('тариф «день» ушёл своим кодом', $payload['data_type0'], 5);
is_same('тариф «ночь» ушёл своим кодом', $payload['data_type1'], 6);
is_same('свойство объекта обновилось', getGlobal('WateriusCloud.Ch0'), 12345.6);
is_same('статус записан в объект', getGlobal('WateriusCloud.LastStatus'), 'Показания приняты облаком');
check('запись в лог сделана', count($GLOBALS['stub']['log']) === 1);
is_same('лог пишется в свой канал', $GLOBALS['stub']['log'][0]['level'], 'waterius');
is_same('код ответа сохранён', $GLOBALS['stub']['config']['LAST_CODE'], 200);
check('отправленные данные сохранены', strpos($GLOBALS['stub']['config']['LAST_PAYLOAD'], '"ch0"') !== false);

echo "\nОшибки настройки\n";

stub_reset();
$GLOBALS['stub']['config'] = array('KEY' => '', 'NAME' => 'Дача', 'CHANNELS' => array());
$module = make_module();
$result = $module->sendNow('manual');
check('без ключа не отправляем', $result['ok'] === false);
check('сообщение про ключ', mb_strpos($result['text'], 'ключ') !== false);
is_same('запросов не было', count($GLOBALS['sent']), 0);

stub_reset();
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 't1', 'DATA_TYPE' => WATERIUS_TYPE_UNUSED, 'SERIAL' => ''),
    ),
);
$module = make_module();
$result = $module->sendNow('manual');
check('без настроенных счётчиков не отправляем', $result['ok'] === false);
is_same('запросов не было', count($GLOBALS['sent']), 0);

stub_reset();
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 'missing', 'DATA_TYPE' => 2, 'SERIAL' => ''),
        array('TITLE' => 'Ночь', 'OBJECT' => 'Electro', 'PROPERTY' => 't2', 'DATA_TYPE' => 2, 'SERIAL' => ''),
    ),
);
setGlobal('Electro.t2', '5');
$module = make_module(array(array('code' => 200, 'body' => '', 'error' => '')));
$result = $module->sendNow('manual');
check('нечитаемый счётчик не мешает остальным', $result['ok'] === true);
is_same('годный счётчик уехал как ch0', (float)$GLOBALS['sent'][0]['ch0'], 5.0);
check('в статусе указан пропущенный счётчик', mb_strpos($result['text'], 'День') !== false);

echo "\nРасписание\n";

stub_reset();
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 't1', 'DATA_TYPE' => 2, 'SERIAL' => ''),
    ),
);
setGlobal('Electro.t1', '100');

$module = make_module(array(array('code' => 200, 'body' => '', 'error' => '')));
check('вне окна не отправляем', $module->processSchedule(utc('2026-08-12 09:00:00')) === false);
is_same('запросов не было', count($GLOBALS['sent']), 0);

check('в своё время отправляем', $module->processSchedule(utc('2026-08-12 12:0' . $minute . ':00')) === true);
is_same('ушёл один запрос', count($GLOBALS['sent']), 1);
is_same('дата отправки отмечена', $GLOBALS['stub']['config']['LAST_SENT_DATE'], '2026-08-12');

check('второй раз в тот же день не отправляем',
    $module->processSchedule(utc('2026-08-12 12:09:00')) === false);
is_same('запрос по-прежнему один', count($GLOBALS['sent']), 1);

$GLOBALS['responses'] = array(array('code' => 200, 'body' => '', 'error' => ''));
check('на следующий день отправляем снова',
    $module->processSchedule(utc('2026-08-13 12:0' . $minute . ':00')) === true);
is_same('запросов стало два', count($GLOBALS['sent']), 2);

// Отправка провалилась — повтора в тот же день всё равно нет, следующая попытка завтра.
$GLOBALS['responses'] = array(
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
    array('code' => 0, 'body' => '', 'error' => 'timeout'),
);
check('пробуем отправить на третий день',
    $module->processSchedule(utc('2026-08-14 12:0' . $minute . ':00')) === true);
check('после неудачи повтора в тот же день нет',
    $module->processSchedule(utc('2026-08-14 12:09:00')) === false);
is_same('код последней отправки — ошибка', $GLOBALS['stub']['config']['LAST_CODE'], 0);

stub_reset();
$GLOBALS['stub']['config'] = array('KEY' => '', 'CHANNELS' => array());
$module = make_module();
check('без ключа расписание молчит', $module->processSchedule(utc('2026-08-12 12:00:00')) === false);
is_same('лог не засоряется', count($GLOBALS['stub']['log']), 0);

echo "\nСобытие MINUTELY\n";

stub_reset();
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 't1', 'DATA_TYPE' => 2, 'SERIAL' => ''),
    ),
    'LAST_SENT_DATE' => gmdate('Y-m-d'),
);
setGlobal('Electro.t1', '100');
$module = make_module();
$details = array();
$module->processSubscription('MINUTELY', $details);
is_same('сегодня уже отправляли — запроса нет', count($GLOBALS['sent']), 0);
$module->processSubscription('COMMAND', $details);
is_same('чужие события игнорируются', count($GLOBALS['sent']), 0);

echo "\nОбъект и подписка\n";

stub_reset();
$GLOBALS['stub']['tables']['classes'][] = array('ID' => 100, 'TITLE' => 'timer', 'PARENT_ID' => 0);
$GLOBALS['stub']['next_id'] = 101;

$module = new waterius();
$module->ensureObject();

$class = SQLSelectOne("SELECT * FROM classes WHERE TITLE='WateriusCloud'");
check('класс создан', isset($class['ID']));
is_same('класс наследует timer', (int)$class['PARENT_ID'], 100);

$object = SQLSelectOne("SELECT * FROM objects WHERE TITLE='WateriusCloud'");
check('объект создан', isset($object['ID']));
is_same('объект в своём классе', (int)$object['CLASS_ID'], (int)$class['ID']);

is_same('свойств создано пять', count(SQLSelect("SELECT * FROM properties WHERE CLASS_ID='" . $class['ID'] . "'")), 5);
$methods = SQLSelect("SELECT * FROM methods WHERE CLASS_ID='" . $class['ID'] . "'");
is_same('методов создано два', count($methods), 2);
check('в методе есть подключение модуля', strpos($methods[0]['CODE'], 'waterius.class.php') !== false);
check('подписка на MINUTELY оформлена', isset($GLOBALS['stub']['events']['MINUTELY']['waterius']));

$module->ensureObject();
is_same('повторный вызов не плодит классы', count(SQLSelect("SELECT * FROM classes WHERE TITLE='WateriusCloud'")), 1);
is_same('повторный вызов не плодит объекты', count(SQLSelect("SELECT * FROM objects WHERE TITLE='WateriusCloud'")), 1);
is_same('повторный вызов не плодит методы', count(SQLSelect("SELECT * FROM methods WHERE CLASS_ID='" . $class['ID'] . "'")), 2);

$module->uninstall();
check('объект удалён', !isset(SQLSelectOne("SELECT * FROM objects WHERE TITLE='WateriusCloud'")['ID']));
check('класс удалён', !isset(SQLSelectOne("SELECT * FROM classes WHERE TITLE='WateriusCloud'")['ID']));
check('подписка снята', !isset($GLOBALS['stub']['events']['MINUTELY']['waterius']));

echo "\nШаблоны\n";

stub_reset();
$GLOBALS['stub']['tables']['classes'][] = array('ID' => 100, 'TITLE' => 'timer', 'PARENT_ID' => 0);
$GLOBALS['stub']['next_id'] = 101;
$GLOBALS['stub']['config'] = array(
    'KEY' => $key,
    'NAME' => 'Дача',
    'CHANNELS' => array(
        array('TITLE' => 'День', 'OBJECT' => 'Electro', 'PROPERTY' => 't1', 'DATA_TYPE' => 5, 'SERIAL' => '111'),
        array('TITLE' => 'Ночь', 'OBJECT' => 'Electro', 'PROPERTY' => 't2', 'DATA_TYPE' => 6, 'SERIAL' => ''),
        array('TITLE' => 'Резерв', 'OBJECT' => '', 'PROPERTY' => '', 'DATA_TYPE' => WATERIUS_TYPE_UNUSED, 'SERIAL' => ''),
    ),
    'LAST_SENT' => '2026-08-12 15:03:11',
    'LAST_SENT_DATE' => '2026-08-12',
    'LAST_CODE' => 200,
    'LAST_STATUS' => 'Показания приняты облаком',
    'LAST_RESPONSE' => 'ok',
    'LAST_PAYLOAD' => '{"key":"..."}',
);
setGlobal('Electro.t1', '12345.6');
setGlobal('Electro.t2', '777');

// Ключи, которые модуль отдаёт в шаблон: обычное открытие страницы...
$module = make_module(array(array('code' => 200, 'body' => '', 'error' => '')));
$page = array();
$module->admin($page);

// ...и открытие с нажатой кнопкой «отправить сейчас».
$_REQUEST = array('waterius_op' => 'send', 'device_key' => $key, 'device_name' => 'Дача');
for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
    $_REQUEST['title' . $i] = 'Счётчик';
    $_REQUEST['object' . $i] = 'Electro';
    $_REQUEST['property' . $i] = 't1';
    $_REQUEST['data_type' . $i] = '2';
    $_REQUEST['serial' . $i] = '';
}
$GLOBALS['responses'] = array(array('code' => 400, 'body' => 'Incorrect fields: key', 'error' => ''));
$after_send = array();
$module->admin($after_send);

// ...и первое открытие сразу после установки: ключа нет, отправок не было.
$GLOBALS['stub']['config'] = array();
$_REQUEST = array();
$fresh = array();
$module->admin($fresh);
check('на чистой установке есть подсказка про ключ', isset($fresh['NO_KEY']));
check('на чистой установке видно, что отправок не было', isset($fresh['NEVER_SENT']));

// Ключи, которые в шаблон кладёт не admin(), а run() и ядро.
$known = array('ACTION', 'MODE', 'VIEW_MODE', 'EDIT_MODE', 'PARENT_ACTION', 'PARENT_NAME');
$available = array_merge(array_keys($page), array_keys($after_send), array_keys($fresh), $known);

foreach (array('waterius.html', 'action_admin.html', 'action_usual.html') as $file) {
    $template = file_get_contents(dirname(__FILE__) . '/../../../templates/waterius/' . $file);
    check('шаблон ' . $file . ' на месте', $template !== false);

    preg_match_all('/\[#([A-Z][A-Z0-9_]*)#\]/', $template, $variables);
    preg_match_all('/\[#if\s+!?([A-Z][A-Z0-9_]*)/', $template, $conditions);
    $tokens = array_unique(array_merge($variables[1], $conditions[1]));

    $unknown = array_values(array_diff($tokens, $available));
    check('в шаблоне ' . $file . ' нет неизвестных плейсхолдеров', count($unknown) === 0,
        'лишние: ' . implode(', ', $unknown));
}

// Обратная проверка: поля формы, которые читает saveFormData, должны быть в шаблоне.
$template = file_get_contents(dirname(__FILE__) . '/../../../templates/waterius/action_admin.html');
$fields = array('device_key', 'device_name', 'waterius_op');
for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
    $fields[] = 'title' . $i;
    $fields[] = 'object' . $i;
    $fields[] = 'property' . $i;
    $fields[] = 'data_type' . $i;
    $fields[] = 'serial' . $i;
}
$missing = array();
foreach ($fields as $field) {
    if (strpos($template, 'name="' . $field . '"') === false) {
        $missing[] = $field;
    }
}
check('в форме есть все поля, которые читает модуль', count($missing) === 0,
    'нет полей: ' . implode(', ', $missing));

// Виджет выбора объекта должен быть подключён к своим полям — по одному на счётчик.
for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
    $widget = 'name="linkedobject" object_field="object' . $i . '" property_field="property' . $i . '"';
    check('виджет выбора объекта у счётчика ' . ($i + 1), strpos($template, $widget) !== false);
    check('поле объекта счётчика ' . ($i + 1) . ' имеет id для виджета',
        strpos($template, 'id="object' . $i . '"') !== false);
    check('поле свойства счётчика ' . ($i + 1) . ' имеет id для виджета',
        strpos($template, 'id="property' . $i . '"') !== false);
}

echo "\nОшибки не молчат\n";

// Сломанный модуль: admin() падает так же, как упал бы при ошибке в ядре.
class waterius_broken extends waterius
{
    function admin(&$out)
    {
        throw new Exception('тестовая поломка');
    }
}

stub_reset();
$GLOBALS['stub']['tables']['classes'][] = array('ID' => 100, 'TITLE' => 'timer', 'PARENT_ID' => 0);
$module = new waterius_broken();
$module->action = 'admin';
$module->run();

check('страница не остаётся пустой', trim($module->result) !== '');
check('на странице видно текст ошибки', strpos($module->result, 'тестовая поломка') !== false);
check('на странице видно файл и строку', strpos($module->result, 'module.php:') !== false);
check('ошибка попала в журнал', count($GLOBALS['stub']['log']) === 1);
is_same('журнал пишется в свой канал', $GLOBALS['stub']['log'][0]['level'], 'waterius');
check('в журнале есть трассировка', strpos($GLOBALS['stub']['log'][0]['message'], '#0') !== false);

// Исправный модуль доходит до шаблона и ничего не пишет в журнал ошибок.
stub_reset();
$GLOBALS['stub']['tables']['classes'][] = array('ID' => 100, 'TITLE' => 'timer', 'PARENT_ID' => 0);
$module = new waterius();
$module->action = 'admin';
$module->run();

check('исправный модуль отрисовал шаблон', strpos($module->result, 'РЕНДЕР waterius.html') !== false);
is_same('шаблон берётся из своей папки',
    basename(dirname($GLOBALS['stub']['rendered'])), 'waterius');
is_same('журнал ошибок пуст', count($GLOBALS['stub']['log']), 0);

echo "\nСовместимость с ядром\n";

// SQLInsert в ядре принимает запись по ссылке (lib/sqlFunctions.class.php):
// литерал массива вторым аргументом — фатальная ошибка на живой системе.
$source = file_get_contents(dirname(__FILE__) . '/../waterius.class.php');
preg_match_all('/SQLInsert\s*\(\s*[^,]+,\s*([^\s,)]+)/', $source, $inserts);
$by_value = array();
foreach ($inserts[1] as $argument) {
    if (substr($argument, 0, 1) !== '$') {
        $by_value[] = $argument;
    }
}
check('второй аргумент SQLInsert везде переменная', count($by_value) === 0,
    'передаётся значением: ' . implode(', ', $by_value));
check('вызовы SQLInsert вообще найдены', count($inserts[1]) > 0);

echo "\nИтого: пройдено $passed, провалено $failed\n";
exit($failed > 0 ? 1 : 0);
