<?php
require '../../../inc/includes.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function respond($data, $status = 200) { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit; }
if (!Session::getLoginUserID() || !Plugin::isPluginActive('mobilescan')) { respond(['error' => 'Войдите в GLPI и включите плагин.'], 401); }
require_once __DIR__ . '/../inc/service.php';
try {
    global $DB;
    $types = plugin_mobilescan_types();
    $action = $_GET['action'] ?? '';
    if ($action === 'session' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $_SESSION['mobilescan_token'] ??= bin2hex(random_bytes(32));
        $user = new User(); $user->getFromDB(Session::getLoginUserID());
        respond(['user' => (int) Session::getLoginUserID(), 'userName' => plugin_mobilescan_text($user->getFriendlyName()), 'token' => $_SESSION['mobilescan_token'], 'types' => $types, 'version' => '0.7.0']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { respond(['error' => 'Требуется POST.'], 405); }
    if (!isset($_SESSION['mobilescan_token']) || !hash_equals($_SESSION['mobilescan_token'], $_SERVER['HTTP_X_MOBILESCAN_TOKEN'] ?? '')) { respond(['error' => 'Сессия изменилась. Подключитесь заново.'], 403); }
    $raw = file_get_contents('php://input', false, null, 0, 32769);
    if (strlen($raw) > 32768) { respond(['error' => 'Слишком большой запрос.'], 413); }
    try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); } catch (Throwable $e) { throw new PluginMobilescanError('Некорректный JSON.'); }
    if (!is_array($input)) { throw new PluginMobilescanError('Некорректный запрос.'); }
    if ($action === 'options') { respond(plugin_mobilescan_options()); }
    if (in_array($action, ['save','presence','unknown','labels'], true)) { respond(plugin_mobilescan_submit($input, $action, $action==='labels'?plugin_mobilescan_field_types():$types)); }
    if ($action === 'history') {
        $where = ['users_id' => (int) Session::getLoginUserID(), 'entities_id' => Session::getActiveEntities()];
        if (!empty($input['before'])) {
            $before = filter_var($input['before'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$before) { throw new PluginMobilescanError('Некорректная страница.'); }
            $where['id'] = ['<', $before];
        }
        $events = Session::getActiveEntities() ? iterator_to_array($DB->request(['FROM' => 'glpi_plugin_mobilescan_events', 'WHERE' => $where, 'ORDER' => ['id DESC'], 'LIMIT' => 100])) : [];
        respond(['events' => array_values($events)]);
    }
    $type = $input['type'] ?? '';
    if (!is_string($type) || !isset($types[$type])) { throw new PluginMobilescanError('Неизвестный тип актива.'); }
    if ($action === 'catalog') { respond(plugin_mobilescan_catalog($type, $input, $types)); }
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) { throw new PluginMobilescanError('Укажите числовой ID карточки GLPI.'); }
    $item = plugin_mobilescan_load($type, $id);
    if ($action === 'asset') { respond(plugin_mobilescan_pack($type, $item->fields, $types)); }
    if ($action === 'duplicates') {
        if (!isset($input['code']) || !is_string($input['code']) || mb_strlen($input['code']) > 255) { throw new PluginMobilescanError('Некорректный номер.'); }
        respond(['conflicts' => plugin_mobilescan_duplicates($input['code'], $type, $id, $types)]);
    }
    throw new PluginMobilescanError('Неизвестное действие.');
} catch (PluginMobilescanError $e) { respond(['error' => $e->getMessage()] + $e->details, $e->status); }
catch (Throwable $e) { Toolbox::logError('Mobile Scan: ' . $e->getMessage()); respond(['error' => 'Запрос не выполнен. Проверьте журнал GLPI.'], 500); }
