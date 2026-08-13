<?php
/**
 * Минимальные заглушки MajorDoMo: базовый класс модуля, обёртки SQL, свойства объектов.
 *
 * Нужны только для тестов (modules/waterius/tests/module.php) — позволяют прогонять waterius.class.php
 * без установленной системы и без базы данных.
 */

if (!defined('DIR_MODULES')) {
    define('DIR_MODULES', dirname(__FILE__) . '/../../');
}
if (!defined('DIR_TEMPLATES')) {
    define('DIR_TEMPLATES', dirname(__FILE__) . '/../../../templates/');
}

// Состояние «системы»: значения свойств, таблицы, лог, подписки.
$GLOBALS['stub'] = array(
    'config' => array(),
    'properties' => array(),
    'tables' => array('classes' => array(), 'objects' => array(), 'properties' => array(), 'methods' => array()),
    'log' => array(),
    'events' => array(),
    'next_id' => 1,
);

class module
{
    var $name;
    var $title;
    var $module_category;
    var $config;
    var $action;
    var $mode;
    var $view_mode;
    var $edit_mode;
    var $tab;
    var $owner;
    var $data;
    var $result;

    public function __construct()
    {
    }

    public function checkInstalled()
    {
    }

    public function getConfig()
    {
        $this->config = $GLOBALS['stub']['config'];
        return $this->config;
    }

    public function saveConfig()
    {
        $GLOBALS['stub']['config'] = $this->config;
    }

    public function install($parent_name = "")
    {
    }

    public function uninstall()
    {
    }

    public function saveParams($data = 1)
    {
    }
}

/**
 * Заглушка шаблонизатора: реальный parser разбирает jTemplate-шаблон,
 * нам достаточно знать, что модуль дошёл до рендера существующего файла.
 */
class parser
{
    public $result;

    public function __construct($template, &$data, $owner = '')
    {
        $GLOBALS['stub']['rendered'] = $template;
        $this->result = is_file($template) ? 'РЕНДЕР ' . basename($template) : '';
    }
}

function gr($var_name, $type = 'trim')
{
    $value = isset($_REQUEST[$var_name]) ? $_REQUEST[$var_name] : '';
    if ($type == 'int') {
        return (int)$value;
    }
    if ($type == 'float') {
        return (float)$value;
    }
    return is_array($value) ? $value : trim($value);
}

function DBSafe($value)
{
    return addslashes($value);
}

function setGlobal($name, $value, $no_linked = 0, $source = '')
{
    $GLOBALS['stub']['properties'][$name] = $value;
}

function getGlobal($name)
{
    return isset($GLOBALS['stub']['properties'][$name]) ? $GLOBALS['stub']['properties'][$name] : '';
}

function DebMes($message, $level = 'debug')
{
    $GLOBALS['stub']['log'][] = array('level' => $level, 'message' => $message);
}

function subscribeToEvent($module_name, $event_name, $filter = '', $priority = 0)
{
    $GLOBALS['stub']['events'][strtoupper($event_name)][$module_name] = true;
}

function unsubscribeFromEvent($module_name, $event_name = '')
{
    unset($GLOBALS['stub']['events'][strtoupper($event_name)][$module_name]);
}

/**
 * Разбирает простейший запрос вида
 * SELECT * FROM table WHERE FIELD='value' [AND FIELD='value']
 */
function stub_match($query)
{
    if (!preg_match('/FROM\s+(\w+)/i', $query, $m)) {
        return array('', array());
    }
    $table = $m[1];
    $conditions = array();
    if (preg_match_all("/(\w+)\s*=\s*'([^']*)'/", $query, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $conditions[$match[1]] = $match[2];
        }
    }
    return array($table, $conditions);
}

function SQLSelectOne($query)
{
    list($table, $conditions) = stub_match($query);
    if (!isset($GLOBALS['stub']['tables'][$table])) {
        return array();
    }
    foreach ($GLOBALS['stub']['tables'][$table] as $row) {
        $found = true;
        foreach ($conditions as $field => $value) {
            if (!isset($row[$field]) || (string)$row[$field] !== (string)$value) {
                $found = false;
                break;
            }
        }
        if ($found) {
            return $row;
        }
    }
    return array();
}

function SQLSelect($query)
{
    list($table, $conditions) = stub_match($query);
    $result = array();
    if (!isset($GLOBALS['stub']['tables'][$table])) {
        return $result;
    }
    foreach ($GLOBALS['stub']['tables'][$table] as $row) {
        $found = true;
        foreach ($conditions as $field => $value) {
            if (!isset($row[$field]) || (string)$row[$field] !== (string)$value) {
                $found = false;
                break;
            }
        }
        if ($found) {
            $result[] = $row;
        }
    }
    return $result;
}

// Сигнатура повторяет ядро (lib/sqlFunctions.class.php): запись принимается
// по ссылке, поэтому передать литерал массива нельзя — на этом модуль уже падал.
function SQLInsert($table, &$record)
{
    $record['ID'] = $GLOBALS['stub']['next_id']++;
    if (!isset($GLOBALS['stub']['tables'][$table])) {
        $GLOBALS['stub']['tables'][$table] = array();
    }
    $GLOBALS['stub']['tables'][$table][] = $record;
    return $record['ID'];
}

function SQLUpdate($table, $record, $ndx = 'ID')
{
    foreach ($GLOBALS['stub']['tables'][$table] as $index => $row) {
        if ((int)$row['ID'] === (int)$record['ID']) {
            $GLOBALS['stub']['tables'][$table][$index] = $record;
            return;
        }
    }
}

function SQLExec($query, $ignore_errors = false)
{
    if (!preg_match('/DELETE\s+FROM\s+(\w+)/i', $query, $m)) {
        return;
    }
    $table = $m[1];
    list(, $conditions) = stub_match($query);
    if (!isset($GLOBALS['stub']['tables'][$table])) {
        return;
    }
    foreach ($GLOBALS['stub']['tables'][$table] as $index => $row) {
        $found = true;
        foreach ($conditions as $field => $value) {
            if (!isset($row[$field]) || (string)$row[$field] !== (string)$value) {
                $found = false;
                break;
            }
        }
        if ($found) {
            unset($GLOBALS['stub']['tables'][$table][$index]);
        }
    }
    $GLOBALS['stub']['tables'][$table] = array_values($GLOBALS['stub']['tables'][$table]);
}

/**
 * Сбрасывает состояние между тестами.
 */
function stub_reset()
{
    $GLOBALS['stub'] = array(
        'config' => array(),
        'properties' => array(),
        'tables' => array('classes' => array(), 'objects' => array(), 'properties' => array(), 'methods' => array()),
        'log' => array(),
        'events' => array(),
        'next_id' => 1,
    );
    $_REQUEST = array();
}
