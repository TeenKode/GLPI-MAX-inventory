<?php
require_once __DIR__.'/service.php';
/** The HTTP entry point validates is_uploaded_file; CLI tests use generated fixtures. */
function plugin_mobilescan_photo(array $input, string $path): array {
    global $DB;
    $type=$input['type'] ?? ''; $id=$input['id'] ?? 0; $uuid=$input['uuid'] ?? ''; $kind=$input['kind'] ?? '';
    if (($input['user'] ?? null)!==(int)Session::getLoginUserID()) { throw new PluginMobilescanError('Фото принадлежит другому пользователю.',403); }
    if (!is_string($type) || !isset(plugin_mobilescan_types()[$type]) || !is_int($id) || $id<1 || !is_string($uuid) || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD',$uuid) || !in_array($kind,['label','equipment'],true)) { throw new PluginMobilescanError('Некорректная карточка или идентификатор фото.'); }
    $item=plugin_mobilescan_load($type,$id,true,false);
    $size=is_file($path)?filesize($path):0; $image=$size && $size<=2000000 ? @getimagesize($path):false;
    if (!$image || $image[2]!==IMAGETYPE_JPEG || $image[0]<1 || $image[1]<1 || $image[0]>3000 || $image[1]>3000 || (new finfo(FILEINFO_MIME_TYPE))->file($path)!=='image/jpeg') { throw new PluginMobilescanError('Требуется фотография JPEG до 2 МБ и 3000 пикселей.'); }
    $hash=hash_file('sha256',$path);$user=(int)Session::getLoginUserID();$locked=false;$transaction=false;$temp=null;
    try {
        $lock=$DB->fetchAssoc($DB->doQuery("SELECT GET_LOCK('glpi_mobilescan_photo',10) AS acquired"));
        if ((int)$lock['acquired']!==1) { throw new PluginMobilescanError('Сервер занят. Повторите отправку.',503); } $locked=true;
        $DB->beginTransaction();$transaction=true;
        foreach ($DB->request(['FROM'=>'glpi_plugin_mobilescan_photos','WHERE'=>['uuid'=>$uuid]]) as $row) {
            if ((int)$row['users_id']!==$user || $row['itemtype']!==$type || (int)$row['items_id']!==$id || $row['sha256']!==$hash || $row['kind']!==$kind) { throw new PluginMobilescanError('Идентификатор фото уже использован.',409); }
            $doc=new Document();
            if (!$doc->getFromDB($row['documents_id']) || !empty($doc->fields['is_deleted']) || !countElementsInTable('glpi_documents_items',['documents_id'=>$row['documents_id'],'itemtype'=>$type,'items_id'=>$id])) { throw new PluginMobilescanError('Фото ранее отправлено, но документ удалён или отвязан в GLPI.',409); }
            $DB->commit();$transaction=false;return ['ok'=>true,'already'=>true,'documentId'=>(int)$row['documents_id']];
        }
        // Idempotency by event UUID is insufficient: a different message, user or
        // category can submit the same JPEG. Reuse the live document for this asset.
        // The advisory lock serializes lookup and creation across both entry points.
        foreach ($DB->request(['FROM'=>'glpi_plugin_mobilescan_photos','WHERE'=>[
            'itemtype'=>$type,'items_id'=>$id,'sha256'=>$hash,
        ],'ORDER'=>['id']]) as $row) {
            $doc=new Document();
            if (!$doc->getFromDB($row['documents_id']) || !empty($doc->fields['is_deleted'])
                || !countElementsInTable('glpi_documents_items',['documents_id'=>$row['documents_id'],'itemtype'=>$type,'items_id'=>$id])) {
                continue;
            }
            // A receipt preserves UUID replay protection, without creating a
            // second Document or a second document-to-asset association.
            if (!$DB->insert('glpi_plugin_mobilescan_photos',[
                'uuid'=>$uuid,'users_id'=>$user,'entities_id'=>(int)$item->fields['entities_id'],
                'itemtype'=>$type,'items_id'=>$id,'documents_id'=>(int)$row['documents_id'],
                'kind'=>$kind,'sha256'=>$hash,'date_creation'=>gmdate('Y-m-d H:i:s'),
            ])) { throw new RuntimeException('Cannot persist duplicate photo receipt'); }
            $DB->commit();$transaction=false;
            return ['ok'=>true,'already'=>true,'documentId'=>(int)$row['documents_id']];
        }
        $name=($kind==='label'?'Наклейка':'Фото техники').' · '.plugin_mobilescan_text($item->fields['name'] ?? '').' #'.$id;
        foreach ([GLPI_DOC_DIR,GLPI_TMP_DIR] as $storage) {
            $free=disk_free_space($storage);
            if ($free===false || $free<512*1024*1024) {
                throw new PluginMobilescanError('На сервере мало места. Фото не сохранено.',507);
            }
        }
        $filename='mobilescan-'.$kind.'-'.$uuid.'.jpg';$temp=GLPI_TMP_DIR.'/'.$filename;
        $doc=new Document();$values=['name'=>mb_substr($name,0,255),'entities_id'=>(int)$item->fields['entities_id'],'is_recursive'=>0,'itemtype'=>$type,'items_id'=>$id,'_filename'=>[$filename],'_only_if_upload_succeed'=>true];
        if (!$doc->can(-1,CREATE,$values)) { throw new PluginMobilescanError('Нет прав на добавление документов к этому активу.',403); }
        if (!copy($path,$temp)) { throw new RuntimeException('Cannot stage photo'); }
        $docId=$doc->add($values);
        if (!$docId || !countElementsInTable('glpi_documents_items',['documents_id'=>$docId,'itemtype'=>$type,'items_id'=>$id])) { throw new RuntimeException('Document or asset link not created'); }
        if (!$DB->insert('glpi_plugin_mobilescan_photos',['uuid'=>$uuid,'users_id'=>$user,'entities_id'=>(int)$item->fields['entities_id'],'itemtype'=>$type,'items_id'=>$id,'documents_id'=>$docId,'kind'=>$kind,'sha256'=>$hash,'date_creation'=>gmdate('Y-m-d H:i:s')])) { throw new RuntimeException('Cannot persist photo receipt'); }
        $DB->commit();$transaction=false;return ['ok'=>true,'documentId'=>(int)$docId];
    } finally {
        if ($transaction) { $DB->rollBack(); }
        if ($temp && is_file($temp)) { unlink($temp); }
        if ($locked) { $DB->doQuery("SELECT RELEASE_LOCK('glpi_mobilescan_photo')"); }
    }
}
