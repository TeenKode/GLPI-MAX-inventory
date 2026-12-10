<?php
require '../../../inc/includes.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function photo_respond(array $data, int $status = 200): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit; }
if (!Session::getLoginUserID() || !Plugin::isPluginActive('mobilescan')) { photo_respond(['error'=>'Войдите в GLPI.'],401); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { photo_respond(['error'=>'Требуется POST.'],405); }
if (!isset($_SESSION['mobilescan_token']) || !hash_equals($_SESSION['mobilescan_token'], $_SERVER['HTTP_X_MOBILESCAN_TOKEN'] ?? '')) { photo_respond(['error'=>'Подключитесь к GLPI заново.'],403); }
require_once __DIR__.'/../inc/photos.php';
try {
    $raw = $_POST['metadata'] ?? '';
    if (!is_string($raw) || strlen($raw)>4096) { throw new PluginMobilescanError('Некорректные данные фото.'); }
    try { $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR); } catch (Throwable $e) { throw new PluginMobilescanError('Некорректные данные фото.'); }
    $file=$_FILES['photo'] ?? [];
    if (!is_array($input) || !isset($file['tmp_name']) || !is_string($file['tmp_name']) || ($file['error'] ?? -1)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) { throw new PluginMobilescanError('Фото не загружено. Проверьте размер файла и повторите.'); }
    photo_respond(plugin_mobilescan_photo($input,$file['tmp_name']));
} catch (PluginMobilescanError $e) { photo_respond(['error'=>$e->getMessage()],$e->status); }
catch (Throwable $e) { Toolbox::logError('Mobile Scan photo: '.$e->getMessage()); photo_respond(['error'=>'Фото не сохранено. Проверьте журнал GLPI и повторите отправку.'],500); }
