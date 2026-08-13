<?php
/**
 * Ватериус
 *
 * Отправка показаний счётчиков из MajorDoMo в облако waterius.ru.
 *
 * @package MajorDoMo
 * @author Waterius <support@waterius.ru> https://waterius.ru/
 * @version 1.0
 */

require_once(dirname(__FILE__) . '/waterius_api.php');

if (!defined('WATERIUS_CLASS')) {
    define('WATERIUS_CLASS', 'WateriusCloud');
}
if (!defined('WATERIUS_OBJECT')) {
    define('WATERIUS_OBJECT', 'WateriusCloud');
}

if (!function_exists('waterius_report_fatal_error')) {
    /**
     * Записывает в журнал фатальную ошибку, которую не поймать через try/catch
     * (исчерпание памяти, превышение времени выполнения).
     *
     * Регистрируется как shutdown-функция при создании модуля. Без неё такая
     * ошибка при выключенном display_errors оставляет пустую страницу без следов.
     *
     * @return void
     */
    function waterius_report_fatal_error()
    {
        $error = error_get_last();
        if (!$error || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR))) {
            return;
        }

        $text = $error['message'] . ' (' . $error['file'] . ':' . $error['line'] . ')';
        if (function_exists('DebMes')) {
            DebMes('Фатальная ошибка: ' . $text, 'waterius');
        }

        // На страницу выводим, только если ошибка в файлах модуля: чужие поломки
        // не наше дело, а подписывать их своим именем — вводить в заблуждение.
        if (strpos($error['file'], 'waterius') !== false) {
            echo '<div class="alert alert-danger"><b>Ошибка модуля «Ватериус»</b><br>'
                . htmlspecialchars($text) . '</div>';
        }
    }
}

class waterius extends module
{
    /**
     * @var array параметры HTTP-отправки; подменяются в тестах (см. tests/module.php)
     */
    var $post_options = array();

    /**
     * Module class constructor
     *
     * @access private
     */
    function __construct()
    {
        $this->name = "waterius";
        $this->title = "Ватериус";
        $this->module_category = "<#LANG_SECTION_DEVICES#>";

        if (!defined('WATERIUS_FATAL_HANDLER')) {
            define('WATERIUS_FATAL_HANDLER', 1);
            register_shutdown_function('waterius_report_fatal_error');
        }

        $this->checkInstalled();
    }

    /**
     * Saving module parameters
     *
     * @access public
     */
    function saveParams($data = 0)
    {
        $p = array();
        if (isset($this->id)) {
            $p["id"] = $this->id;
        }
        if (isset($this->view_mode)) {
            $p["view_mode"] = $this->view_mode;
        }
        if (isset($this->edit_mode)) {
            $p["edit_mode"] = $this->edit_mode;
        }
        if (isset($this->tab)) {
            $p["tab"] = $this->tab;
        }
        return parent::saveParams($p);
    }

    /**
     * Getting module parameters from query string
     *
     * @access public
     */
    function getParams()
    {
        global $id;
        global $mode;
        global $view_mode;
        global $edit_mode;
        global $tab;
        if (isset($id)) {
            $this->id = $id;
        }
        if (isset($mode)) {
            $this->mode = $mode;
        }
        if (isset($view_mode)) {
            $this->view_mode = $view_mode;
        }
        if (isset($edit_mode)) {
            $this->edit_mode = $edit_mode;
        }
        if (isset($tab)) {
            $this->tab = $tab;
        }
    }

    /**
     * Run
     *
     * @access public
     */
    function run()
    {
        // Ошибку внутри модуля ловим сами: иначе при выключенном display_errors
        // пользователь видит пустую страницу и не знает, что случилось.
        try {
            $out = array();

            if ($this->action == 'admin') {
                $this->admin($out);
            } else {
                $this->usual($out);
            }

            if (isset($this->owner->action)) {
                $out['PARENT_ACTION'] = $this->owner->action;
            }
            if (isset($this->owner->name)) {
                $out['PARENT_NAME'] = $this->owner->name;
            }

            $out['VIEW_MODE'] = $this->view_mode;
            $out['EDIT_MODE'] = $this->edit_mode;
            $out['MODE'] = $this->mode;
            $out['ACTION'] = $this->action;

            $this->data = $out;
            $p = new parser(DIR_TEMPLATES . $this->name . "/" . $this->name . ".html", $this->data, $this);
            $this->result = $p->result;
        } catch (Throwable $error) {
            $this->result = $this->reportFailure($error);
        }
    }

    /**
     * Пишет ошибку модуля в лог и возвращает сообщение для страницы.
     *
     * @param Throwable $error пойманная ошибка
     * @return string HTML для вывода вместо страницы модуля
     * @access public
     */
    function reportFailure($error)
    {
        $where = $error->getFile() . ':' . $error->getLine();
        $message = $error->getMessage();

        DebMes('Ошибка модуля: ' . $message . ' (' . $where . ')' . "\n" . $error->getTraceAsString(), 'waterius');

        return '<div class="alert alert-danger">'
            . '<b>Ошибка модуля «Ватериус»</b><br>'
            . htmlspecialchars($message) . '<br>'
            . '<small>' . htmlspecialchars($where) . '</small><br><br>'
            . 'Подробности с трассировкой — в журнале MajorDoMo, метка <code>waterius</code> '
            . '(файлы <code>cms/debmes/</code>). Сообщите об ошибке: '
            . '<a href="https://github.com/waterius/majordomo-waterius/issues" target="_blank">issues</a>.'
            . '</div>';
    }

    /**
     * BackEnd
     *
     * Единственная страница модуля: ключ устройства, счётчики, состояние.
     *
     * @access public
     */
    function admin(&$out)
    {
        $this->getConfig();
        $this->normalizeConfig();
        $this->ensureObject();

        // Имя параметра с префиксом: короткое `op` уже занято виджетом linkedobject,
        // который выводится на этой же странице.
        $op = gr('waterius_op');

        if ($op == 'save' || $op == 'send') {
            $this->saveFormData();
            $out['SAVED'] = 1;
        }

        if ($op == 'send') {
            $result = $this->sendNow('manual');
            $out['SENT'] = 1;
            $out['SENT_CLASS'] = $result['ok'] ? 'alert-success' : 'alert-danger';
            $out['SENT_TEXT'] = htmlspecialchars($result['text']);
        }

        $this->fillOut($out);
    }

    /**
     * FrontEnd
     *
     * @access public
     */
    function usual(&$out)
    {
        $this->admin($out);
    }

    /**
     * Приводит конфигурацию к ожидаемому виду (после установки и после обновления модуля).
     *
     * @access public
     */
    function normalizeConfig()
    {
        if (!is_array($this->config)) {
            $this->config = array();
        }

        $defaults = array(
            'KEY' => '',
            'NAME' => 'MajorDoMo',
            'LAST_SENT_DATE' => '',
            'LAST_SENT' => '',
            'LAST_CODE' => 0,
            'LAST_STATUS' => '',
            'LAST_RESPONSE' => '',
            'LAST_PAYLOAD' => '',
        );
        foreach ($defaults as $field => $value) {
            if (!isset($this->config[$field])) {
                $this->config[$field] = $value;
            }
        }

        if (!isset($this->config['CHANNELS']) || !is_array($this->config['CHANNELS'])) {
            $this->config['CHANNELS'] = array();
        }
        for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
            if (!isset($this->config['CHANNELS'][$i]) || !is_array($this->config['CHANNELS'][$i])) {
                $this->config['CHANNELS'][$i] = array();
            }
            $channel = $this->config['CHANNELS'][$i];
            $this->config['CHANNELS'][$i] = array(
                'TITLE' => isset($channel['TITLE']) ? $channel['TITLE'] : 'Счётчик ' . ($i + 1),
                'OBJECT' => isset($channel['OBJECT']) ? $channel['OBJECT'] : '',
                'PROPERTY' => isset($channel['PROPERTY']) ? $channel['PROPERTY'] : '',
                'DATA_TYPE' => isset($channel['DATA_TYPE']) ? (int)$channel['DATA_TYPE'] : WATERIUS_TYPE_UNUSED,
                'SERIAL' => isset($channel['SERIAL']) ? $channel['SERIAL'] : '',
            );
        }
    }

    /**
     * Сохраняет данные формы настроек.
     *
     * @access public
     */
    function saveFormData()
    {
        $this->config['KEY'] = mb_substr(gr('device_key'), 0, 40);
        $this->config['NAME'] = mb_substr(gr('device_name'), 0, 100);

        $types = waterius_types();
        for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
            $type = (int)gr('data_type' . $i, 'int');
            if (!isset($types[$type])) {
                $type = WATERIUS_TYPE_UNUSED;
            }
            $this->config['CHANNELS'][$i] = array(
                'TITLE' => mb_substr(gr('title' . $i), 0, 50),
                'OBJECT' => gr('object' . $i),
                'PROPERTY' => gr('property' . $i),
                'DATA_TYPE' => $type,
                'SERIAL' => mb_substr(gr('serial' . $i), 0, 15),
            );
        }

        $this->saveConfig();
    }

    /**
     * Наполняет шаблон данными.
     *
     * @access public
     */
    function fillOut(&$out)
    {
        $key = trim($this->config['KEY']);

        $out['DEVICE_KEY'] = htmlspecialchars($key);
        $out['DEVICE_NAME'] = htmlspecialchars($this->config['NAME']);

        $send_time = waterius_send_time_utc($key);
        $out['SEND_TIME_UTC'] = $send_time;
        $out['SEND_TIME_LOCAL'] = date('H:i', strtotime($send_time . ' UTC'));

        $types = waterius_types();
        for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
            $channel = $this->config['CHANNELS'][$i];

            $out['CH' . $i . '_TITLE'] = htmlspecialchars($channel['TITLE']);
            $out['CH' . $i . '_OBJECT'] = htmlspecialchars($channel['OBJECT']);
            $out['CH' . $i . '_PROPERTY'] = htmlspecialchars($channel['PROPERTY']);
            $out['CH' . $i . '_SERIAL'] = htmlspecialchars($channel['SERIAL']);

            $options = '';
            foreach ($types as $type => $title) {
                $options .= '<option value="' . $type . '"'
                    . ((int)$channel['DATA_TYPE'] === (int)$type ? ' selected' : '')
                    . '>' . $title . '</option>';
            }
            $out['CH' . $i . '_TYPES'] = $options;

            if ((int)$channel['DATA_TYPE'] !== WATERIUS_TYPE_UNUSED) {
                $out['CH' . $i . '_USED'] = 1;
                $out['CH' . $i . '_VALUE'] = htmlspecialchars(waterius_printable($this->readChannelValue($channel)));
            }
        }

        $out['LAST_SENT'] = htmlspecialchars($this->config['LAST_SENT']);
        $out['LAST_STATUS'] = htmlspecialchars($this->config['LAST_STATUS']);
        $out['LAST_RESPONSE'] = htmlspecialchars($this->config['LAST_RESPONSE']);
        $out['LAST_PAYLOAD'] = htmlspecialchars($this->config['LAST_PAYLOAD']);
        $out['LAST_LABEL'] = ((int)$this->config['LAST_CODE'] === 200) ? 'label-success' : 'label-danger';
        if (trim($this->config['LAST_SENT']) === '') {
            // Отдельный флаг вместо [#else#]: так в шаблоне нет вложенных if с else
            $out['NEVER_SENT'] = 1;
        }

        if ($key === '') {
            $out['NO_KEY'] = 1;
        }
    }

    /**
     * Читает текущее значение счётчика из свойства объекта.
     *
     * @param array $channel слот счётчика
     * @return mixed значение свойства или null, если объект/свойство не заданы
     * @access public
     */
    function readChannelValue($channel)
    {
        $object = trim($channel['OBJECT']);
        $property = trim($channel['PROPERTY']);
        if ($object === '' || $property === '') {
            return null;
        }
        return getGlobal($object . '.' . $property);
    }

    /**
     * Системное событие. Раз в минуту MajorDoMo рассылает MINUTELY всем подписчикам —
     * это основной механизм расписания модуля.
     *
     * @access public
     */
    function processSubscription($event, &$details)
    {
        if ($event == 'MINUTELY') {
            $this->processSchedule();
        }
    }

    /**
     * Плановая проверка: пора ли отправлять.
     *
     * Вызывается из подписки MINUTELY и, как резерв, из метода объекта onNewMinute.
     * Повторно за сутки не отправит: отметка LAST_SENT_DATE ставится до отправки.
     *
     * @access public
     */
    function processSchedule($now = null)
    {
        if ($now === null) {
            $now = time();
        }

        $this->getConfig();
        $this->normalizeConfig();

        $key = trim($this->config['KEY']);
        if ($key === '') {
            return false;
        }

        if (!waterius_is_send_time($key, $this->config['LAST_SENT_DATE'], $now)) {
            return false;
        }

        // Отметку ставим до отправки: одна попытка в сутки, повтора в тот же день не будет
        // даже если запрос завершится ошибкой или зависнет на все три попытки.
        $this->config['LAST_SENT_DATE'] = gmdate('Y-m-d', $now);
        $this->saveConfig();

        $this->sendNow('schedule');
        return true;
    }

    /**
     * Собирает показания и отправляет их в облако.
     *
     * @param string $reason 'schedule' или 'manual' — попадает в лог
     * @return array ok, text
     * @access public
     */
    function sendNow($reason = 'manual')
    {
        $this->getConfig();
        $this->normalizeConfig();
        $this->config['LAST_PAYLOAD'] = '';

        $key = trim($this->config['KEY']);
        if ($key === '') {
            return $this->storeResult(0, '', 'Не заполнен ключ устройства', false, $reason);
        }

        $slots = array();
        foreach ($this->config['CHANNELS'] as $channel) {
            $channel['VALUE'] = ((int)$channel['DATA_TYPE'] === WATERIUS_TYPE_UNUSED)
                ? null
                : $this->readChannelValue($channel);
            $slots[] = $channel;
        }

        $built = waterius_build_payload($key, $this->config['NAME'], $slots);

        if ($built['channels'] === 0) {
            $text = 'Нечего отправлять: не настроен ни один счётчик';
            if ($built['skipped']) {
                $text .= '. ' . implode('; ', $built['skipped']);
            }
            return $this->storeResult(0, '', $text, false, $reason);
        }

        $result = waterius_post(WATERIUS_URL, $built['payload'], $this->post_options);
        $described = waterius_describe_response($result);

        $text = $described['text'];
        if ($built['skipped']) {
            $text .= '. Пропущены: ' . implode('; ', $built['skipped']);
        }

        $this->config['LAST_PAYLOAD'] = isset($result['request']) ? $result['request'] : '';

        if ($described['ok']) {
            $this->updateObjectValues($built['payload']);
        }

        return $this->storeResult($result['code'], $result['body'], $text, $described['ok'], $reason);
    }

    /**
     * Сохраняет результат отправки в конфигурацию, свойства объекта и лог.
     *
     * @access public
     */
    function storeResult($code, $response, $text, $ok, $reason)
    {
        $this->config['LAST_SENT'] = date('Y-m-d H:i:s');
        $this->config['LAST_CODE'] = (int)$code;
        $this->config['LAST_STATUS'] = $text;
        $this->config['LAST_RESPONSE'] = mb_substr(trim((string)$response), 0, 500);
        $this->saveConfig();

        setGlobal(WATERIUS_OBJECT . '.LastSent', $this->config['LAST_SENT']);
        setGlobal(WATERIUS_OBJECT . '.LastStatus', $text);

        DebMes('[' . $reason . '] ' . $text, 'waterius');

        return array('ok' => $ok, 'text' => $text);
    }

    /**
     * Пишет отправленные показания в свойства объекта — их удобно строить графиком.
     *
     * @access public
     */
    function updateObjectValues($payload)
    {
        for ($i = 0; $i < WATERIUS_TOTAL_CHANNELS; $i++) {
            if (isset($payload['ch' . $i])) {
                setGlobal(WATERIUS_OBJECT . '.Ch' . $i, $payload['ch' . $i]);
            }
        }
    }

    /**
     * Создаёт (или восстанавливает) класс, объект, свойства и методы модуля.
     *
     * Вызывается при установке и при каждом открытии страницы модуля — если
     * пользователь удалил объект, отправка молча перестала бы работать.
     *
     * @access public
     */
    function ensureObject()
    {
        // Расписание держится на подписке MINUTELY (см. processSubscription).
        // Подписка идемпотентна, поэтому восстанавливаем её при каждом открытии страницы.
        subscribeToEvent($this->name, 'MINUTELY');

        // Класс наследуем от timer: тогда cycle_main.php после ближайшего перезапуска
        // начнёт звать onNewMinute — резервный путь на случай, если рассылка
        // системных событий в инсталляции не работает.
        $timer = SQLSelectOne("SELECT ID FROM classes WHERE TITLE='timer'");
        $parent_id = isset($timer['ID']) ? (int)$timer['ID'] : 0;

        $class = SQLSelectOne("SELECT * FROM classes WHERE TITLE='" . DBSafe(WATERIUS_CLASS) . "'");
        if (!isset($class['ID'])) {
            $class = array(
                'TITLE' => WATERIUS_CLASS,
                'PARENT_ID' => $parent_id,
                'DESCRIPTION' => 'Отправка показаний в облако waterius.ru',
            );
            $class['ID'] = SQLInsert('classes', $class);
            $this->updateClassTree();
        } elseif ($parent_id && (int)$class['PARENT_ID'] !== $parent_id) {
            $class['PARENT_ID'] = $parent_id;
            SQLUpdate('classes', $class);
            $this->updateClassTree();
        }

        $properties = array(
            'LastSent' => 'Время последней отправки',
            'LastStatus' => 'Результат последней отправки',
            'Ch0' => 'Показания счётчика 1, отправленные в облако',
            'Ch1' => 'Показания счётчика 2, отправленные в облако',
            'Ch2' => 'Показания счётчика 3, отправленные в облако',
        );
        foreach ($properties as $title => $description) {
            $property = SQLSelectOne("SELECT * FROM properties WHERE CLASS_ID='" . (int)$class['ID'] . "' AND TITLE='" . DBSafe($title) . "'");
            if (!isset($property['ID'])) {
                // SQLInsert принимает запись по ссылке — передавать литерал массива нельзя
                $property = array(
                    'TITLE' => $title,
                    'CLASS_ID' => $class['ID'],
                    'DESCRIPTION' => $description,
                );
                SQLInsert('properties', $property);
            }
        }

        $methods = array(
            'onNewMinute' => array(
                'Проверка расписания. Вызывается системой раз в минуту',
                '$m->processSchedule();',
            ),
            'Send' => array(
                'Отправить показания сейчас. Можно вызывать из сценариев',
                '$m->sendNow(\'method\');',
            ),
        );
        foreach ($methods as $title => $method) {
            $code = "include_once(DIR_MODULES . 'waterius/waterius.class.php');\n"
                . "\$m = new waterius();\n"
                . $method[1];

            $record = SQLSelectOne("SELECT * FROM methods WHERE CLASS_ID='" . (int)$class['ID'] . "' AND TITLE='" . DBSafe($title) . "'");
            if (!isset($record['ID'])) {
                $record = array(
                    'TITLE' => $title,
                    'CLASS_ID' => $class['ID'],
                    'DESCRIPTION' => $method[0],
                );
                $record['ID'] = SQLInsert('methods', $record);
            }
            // Код метода перезаписываем всегда: так он не отстаёт от версии модуля.
            $record['CODE'] = $code;
            SQLUpdate('methods', $record);
        }

        $object = SQLSelectOne("SELECT * FROM objects WHERE TITLE='" . DBSafe(WATERIUS_OBJECT) . "'");
        if (!isset($object['ID'])) {
            $object = array(
                'TITLE' => WATERIUS_OBJECT,
                'CLASS_ID' => $class['ID'],
                'DESCRIPTION' => 'Ватериус: отправка показаний в облако',
            );
            SQLInsert('objects', $object);
        }
    }

    /**
     * Перестраивает дерево классов (SUB_LIST/PARENT_LIST).
     *
     * Без этого cycle_main.php не узнает, что наш класс — наследник timer:
     * список классов он берёт из timer.SUB_LIST.
     *
     * @access public
     */
    function updateClassTree()
    {
        $path = DIR_MODULES . 'classes/classes.class.php';
        if (!file_exists($path)) {
            return;
        }
        include_once($path);
        $classes = new classes();
        $classes->updateTree_classes();
    }

    /**
     * Module installation routine
     *
     * @access private
     */
    function install($parent_name = "")
    {
        parent::install($parent_name);
        $this->ensureObject();
    }

    /**
     * Module uninstall routine
     *
     * @access public
     */
    function uninstall()
    {
        unsubscribeFromEvent($this->name, 'MINUTELY');

        $object = SQLSelectOne("SELECT * FROM objects WHERE TITLE='" . DBSafe(WATERIUS_OBJECT) . "'");
        if (isset($object['ID'])) {
            SQLExec("DELETE FROM pvalues WHERE OBJECT_ID='" . (int)$object['ID'] . "'");
            SQLExec("DELETE FROM objects WHERE ID='" . (int)$object['ID'] . "'");
        }

        $class = SQLSelectOne("SELECT * FROM classes WHERE TITLE='" . DBSafe(WATERIUS_CLASS) . "'");
        if (isset($class['ID'])) {
            SQLExec("DELETE FROM properties WHERE CLASS_ID='" . (int)$class['ID'] . "'");
            SQLExec("DELETE FROM methods WHERE CLASS_ID='" . (int)$class['ID'] . "'");
            SQLExec("DELETE FROM classes WHERE ID='" . (int)$class['ID'] . "'");
            $this->updateClassTree();
        }

        parent::uninstall();
    }
// --------------------------------------------------------------------
}
