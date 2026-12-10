<?php

namespace GlpiPlugin\Maxinventory;

use Auth;
use Location;
use Session;
use User;

final class Inventory
{
    private array $types;
    private ?array $divisionRooms=null;
    private ?array $divisionEntities=null;
    private ?array $entityRooms=null;
    private string $divisionPath='';
    private string $divisionName='';
    private int $divisionId=0;

    private function entities(): array
    {
        return $this->divisionEntities??Session::getActiveEntities();
    }

    private function entityRows(): array
    {
        global $DB;
        $out=[];
        foreach($DB->request(['FROM'=>'glpi_entities','WHERE'=>['id'=>Session::getActiveEntities()],
            'ORDER'=>['completename','id']]) as $r){$out[(int)$r['id']]=$r;}
        return $out;
    }

    private static function entityName(array $r): string
    {
        return plugin_mobilescan_text($r['completename']?:$r['name']);
    }

    private static function divisionMatches(string $name,string $query,int $id): bool
    {
        return $query===''||mb_stripos($name,$query)!==false||(ctype_digit($query)&&(int)$query===$id);
    }

    public function divisionOptions(int $offset=0,int $limit=9,string $query=''): array
    {
        $out=[];
        $entities=$this->entityRows();$counts=[];
        foreach($entities as $r){
            $key=mb_strtolower(trim(plugin_mobilescan_text($r['name'])));
            $counts[$key]=($counts[$key]??0)+1;
        }
        foreach($entities as $id=>$r){
            $name=plugin_mobilescan_text($r['name'])?:self::entityName($r);
            $full=self::entityName($r);
            if(!self::divisionMatches($full.' '.$name,$query,$id)){continue;}
            // Keep ordinary school names short. Distinguish real duplicate
            // entity names by their path and stable ID, never merge records.
            if(($counts[mb_strtolower(trim($name))]??0)>1){$name=$full.' · #'.$id;}
            $out['e:'.$id]=['name'=>$name,'id'=>$id,'entity'=>true];
        }
        return array_slice($out,$offset,$limit,true);
    }

    private function locationRows(): array
    {
        global $DB;
        $rows=[];
        foreach($DB->request(['FROM'=>'glpi_locations','WHERE'=>['entities_id'=>Session::getActiveEntities()],
            'ORDER'=>['completename','id']]) as $r){$rows[(int)$r['id']]=$r;}
        return $rows;
    }

    private function locationDivisionName(array $r,array $entities): string
    {
        $path=plugin_mobilescan_text($r['completename']?:$r['name']);
        $entity=$entities[(int)$r['entities_id']]??null;
        return ($entity===null?'':self::entityName($entity).' · ').$path.' · #'.$r['id'];
    }

    public function divisions(int $offset=0,int $limit=9,string $query=''): array
    {
        $out=[];$rows=$this->locationRows();$entities=$this->entityRows();$parents=[];
        foreach($rows as $r){$parents[(int)$r['locations_id']]=true;}
        foreach($rows as $id=>$r){
            if(isset($parents[$id])||!isset($rows[(int)$r['locations_id']])){
                $name=$this->locationDivisionName($r,$entities);
                if(self::divisionMatches($name,$query,$id)){$out[$id]=$name;}
            }
        }
        return array_slice($out,$offset,$limit,true);
    }

    // Upgrade a saved location selection to its owning, authorized entity.
    // A missing location/entity is an error, not an implicit all-entities reset.
    public function divisionEntityForLocation(int $id): int
    {
        $rows=$this->locationRows();
        if(!isset($rows[$id])){throw new \DomainException('Прежнее подразделение недоступно.');}
        $entity=(int)$rows[$id]['entities_id'];
        if(!isset($this->entityRows()[$entity])){throw new \DomainException('Подразделение недоступно.');}
        return $entity;
    }

    public function selectEntityDivision(int $id): string
    {
        $rows=$this->entityRows();
        if(!isset($rows[$id])){throw new \DomainException('Подразделение недоступно.');}
        $children=[];
        foreach($rows as $rid=>$r){if($rid!==$id){$children[(int)$r['entities_id']][]=$rid;}}
        $seen=[];$queue=[$id];
        for($n=0;$n<count($queue);$n++){
            $rid=$queue[$n];if(isset($seen[$rid])){continue;}
            $seen[$rid]=true;foreach($children[$rid]??[] as $child){if(!isset($seen[$child])){$queue[]=$child;}}
        }
        $rooms=[];
        foreach($this->locationRows() as $rid=>$row){if(isset($seen[(int)$row['entities_id']])){$rooms[]=$rid;}}
        $this->divisionRooms=null;$this->divisionPath='';$this->divisionId=0;
        $this->divisionEntities=array_keys($seen);$this->entityRooms=$rooms;
        return $this->divisionName=plugin_mobilescan_text($rows[$id]['name'])?:self::entityName($rows[$id]);
    }

    public function selectDivision(int $id): string
    {
        if($id===0){
            $this->divisionRooms=$this->divisionEntities=$this->entityRooms=null;
            $this->divisionName=$this->divisionPath='';$this->divisionId=0;return '';
        }
        $rows=$this->locationRows();$children=[];
        foreach($rows as $rid=>$r){$children[(int)$r['locations_id']][]=$rid;}
        if(!isset($rows[$id])){throw new \DomainException('Подразделение недоступно.');}
        $seen=[];$queue=[$id];
        for($n=0;$n<count($queue);$n++){
            $rid=$queue[$n];if(isset($seen[$rid])){continue;}
            $seen[$rid]=true;foreach($children[$rid]??[] as $child){if(!isset($seen[$child])){$queue[]=$child;}}
        }
        $this->divisionEntities=$this->entityRooms=null;
        $this->divisionRooms=array_keys($seen);
        $this->divisionId=$id;
        $this->divisionPath=plugin_mobilescan_text($rows[$id]['completename']?:$rows[$id]['name']);
        return $this->divisionName=$this->locationDivisionName($rows[$id],$this->entityRows());
    }

    public function inDivision(int $room): bool
    {
        return ($this->divisionRooms===null||in_array($room,$this->divisionRooms,true))
            && ($this->entityRooms===null||in_array($room,$this->entityRooms,true));
    }

    private function relativeLocation(string $name): string
    {
        if($this->divisionPath===''){return $name;}
        if($name===$this->divisionPath){return 'Само подразделение';}
        $prefix=$this->divisionPath.' > ';
        return str_starts_with($name,$prefix)?substr($name,strlen($prefix)):$name;
    }

    private function scopeItem(object $item): void
    {
        if(($this->divisionEntities!==null&&!in_array((int)($item->fields['entities_id']??-1),$this->divisionEntities,true))
            ||($this->divisionRooms!==null&&!in_array((int)($item->fields['locations_id']??0),$this->divisionRooms,true))){
            throw new \PluginMobilescanError('Актив вне выбранного подразделения.',403);
        }
    }

    public function __construct(private array $account, ?array $enabledTypes = null)
    {
        global $DB;
        $auth = new Auth();
        $auth->user = new User();
        if (!$auth->user->getFromDB($account['glpi_user'])) {
            throw new \DomainException('Учётная запись GLPI недоступна.');
        }
        $auth->auth_succeded = true;
        $DB->setTimezoneForUser($auth->user);
        Session::init($auth, true);
        if ((int) Session::getLoginUserID() !== $account['glpi_user']
            || !isset($_SESSION['glpiprofiles'][$account['profile']])
        ) {
            throw new \DomainException('Учётная запись или профиль GLPI недоступны.');
        }
        Session::changeProfile($account['profile']);
        $authorized = false;
        $recursive = false;
        $ancestors = getAncestorsOf('glpi_entities', $account['entity']);
        foreach ($_SESSION['glpiactiveprofile']['entities'] ?? [] as $assignment) {
            $direct = (int) $assignment['id'] === $account['entity'];
            $inherited = !empty($assignment['is_recursive']) && in_array($assignment['id'], $ancestors);
            $authorized = $authorized || $direct || $inherited;
            $recursive = $recursive || $inherited || ($direct && !empty($assignment['is_recursive']));
        }
        if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) !== $account['profile']
            || !$authorized
            || !Session::changeActiveEntities($account['entity'], $recursive && ($account['recursive'] ?? true))
        ) {
            throw new \DomainException('Нет доступа к выбранной сущности GLPI.');
        }
        $this->types = self::supportedTypes();
        if ($enabledTypes !== null) {
            $this->types = array_intersect_key($this->types, array_fill_keys($enabledTypes, true));
        }
    }

    public static function supportedTypes(): array
    {
        $types = plugin_mobilescan_types();
        // Peripheral assets participate in native GLPI connections as well.
        return $types;
    }

    private static function searchPattern(string $query): string
    {
        return '%' . addcslashes($query, '\\%_') . '%';
    }

    public function rooms(int $offset = 0, int $limit = 100, string $query = '', bool $includeEntity = false): array
    {
        global $DB;
        $rooms = [];
        $entityIds = $this->entities();
        $where = ['entities_id' => $entityIds];
        if($this->divisionRooms!==null){$where['id']=$this->divisionRooms;$includeEntity=false;}
        if($this->divisionEntities!==null && count($this->divisionEntities)===1){$includeEntity=false;}
        $entities = [];
        if ($includeEntity && $entityIds) {
            foreach ($DB->request(['FROM' => 'glpi_entities', 'WHERE' => ['id' => $entityIds]]) as $entity) {
                $entities[(int) $entity['id']] = plugin_mobilescan_text($entity['name']);
            }
        }
        if ($query !== '') {
            $pattern = self::searchPattern($query);
            $where['OR'] = ['completename' => ['LIKE', $pattern], 'name' => ['LIKE', $pattern], 'room' => ['LIKE', $pattern]];
            if (preg_match('/\A[1-9]\d{0,9}\z/', $query)) {
                $where['OR'][] = ['id' => (int) $query];
            }
        }
        foreach ($DB->request([
            'FROM' => 'glpi_locations',
            'WHERE' => $where,
            'ORDER' => ['completename', 'id'],
            'LIMIT' => $limit,
            'START' => $offset,
        ]) as $row) {
            $name = $this->relativeLocation(plugin_mobilescan_text($row['completename'] ?: $row['name']));
            $entity = $entities[(int) $row['entities_id']] ?? '';
            $rooms[(int) $row['id']] = $entity === '' ? $name : $entity . ' · ' . $name;
        }
        return $rooms;
    }

    public function room(int $id): string
    {
        $location = new Location();
        if (!$this->inDivision($id) || !$location->getFromDB($id) || !in_array((int) $location->fields['entities_id'], $this->entities(), true)) {
            throw new \DomainException('Кабинет недоступен.');
        }
        return plugin_mobilescan_text($location->fields['completename'] ?: $location->fields['name']);
    }

    public function catalogTypes(): array
    {
        return array_filter($this->types, static fn(string $type): bool => $type::canView(), ARRAY_FILTER_USE_KEY);
    }

    public function catalogPage(string $type, int $after, int|array|null $room, string $query = '', int $limit = 8): array
    {
        global $DB;
        if (!isset($this->catalogTypes()[$type])) {
            throw new \DomainException('Этот тип активов недоступен.');
        }
        $where = [
            'id' => ['>', $after],
            'entities_id' => $this->entities(),
            'is_deleted' => 0,
            'is_template' => 0,
        ];
        if($this->divisionRooms!==null){
            if(is_array($room)){$room=array_values(array_intersect($room,$this->divisionRooms));}
            elseif($room===null){$room=$this->divisionRooms;}
        }
        if (is_int($room)) {
            $this->room($room);
            $where['locations_id'] = $room;
        } elseif (is_array($room)) {
            if (!$room) {
                return [[], null];
            }
            $where['locations_id'] = $room;
        }
        if (is_subclass_of($type, \Glpi\Asset\Asset::class)) {
            $where['assets_assetdefinitions_id'] = (int) $type::getDefinition()->getID();
        }
        if ($query !== '') {
            $where['OR'] = [
                'name' => ['LIKE', self::searchPattern($query)],
            ];
            foreach (['otherserial', 'serial'] as $field) {
                if ($DB->fieldExists($type::getTable(), $field)) {
                    $where['OR'][$field] = $query;
                }
            }
            if (preg_match('/\A[1-9]\d{0,9}\z/', $query)) {
                $where['OR'][] = ['id' => (int) $query];
            }
            $c = plugin_mobilescan_fields_config();
            $fieldsTable = plugin_mobilescan_fields_table($type, $c);
            if ($fieldsTable && plugin_mobilescan_fields_right($c) >= READ) {
                $ids = [];
                foreach ($DB->request(['FROM'=>$fieldsTable, 'WHERE'=>[
                    'itemtype'=>$type, 'plugin_fields_containers_id'=>(int)$c['id'],
                    'entities_id'=>$this->entities(),
                    'OR'=>['invnamefield'=>['LIKE', self::searchPattern($query)], 'invbarcodefield'=>$query],
                ]]) as $fieldRow) {
                    $id = (int)$fieldRow['items_id'];
                    if ($id <= $after) { continue; }
                    try { $item = plugin_mobilescan_load($type,$id,false,false); }
                    catch (\PluginMobilescanError $e) { if ($e->status===403) { continue; } throw $e; }
                    if (!plugin_mobilescan_fields_applies($item,$c) || !(new \PluginFieldsContainerDisplayCondition())->computeDisplayContainer($item,(int)$c['id'])) { continue; }
                    $ids[] = $id;
                }
                if ($ids) {
                    // Numeric ID search and matching Fields rows are alternative predicates.
                    $where['OR'][] = ['id'=>$ids];
                }
            }
        }
        $assets = [];
        $item = new $type();
        $last = null;
        $scanned = 0;
        foreach ($DB->request(['FROM' => $type::getTable(), 'WHERE' => $where, 'ORDER' => ['id'], 'LIMIT' => 60]) as $row) {
            $last = (int) $row['id'];
            $scanned++;
            if ($item->can($last, READ)) {
                $assets[$last] = plugin_mobilescan_text($row['name'] ?? '') ?: ('ID ' . $last);
                if (count($assets) > $limit) {
                    array_pop($assets);
                    return [$assets, array_key_last($assets)];
                }
            }
        }
        return [$assets, $scanned === 60 ? $last : null];
    }

    public function locationAssets(string $query, ?int $room, int $typeIndex, int $after, string $assetQuery = ''): array
    {
        $locations = [];
        if ($room !== null) {
            $locations[$room] = $this->room($room);
        } else {
            for ($offset = 0; ; $offset += 100) {
                $page = $this->rooms($offset, 100, $query);
                $locations += $page;
                if (count($page) < 100) {
                    break;
                }
            }
        }
        [$results,$next]=$this->browseAssets($assetQuery,array_keys($locations),$typeIndex,$after);
        return [$results,$next,count($locations)];
    }

    public function browseAssets(string $query, int|array|null $room, int $typeIndex, int $after): array
    {
        $types = array_keys($this->catalogTypes());
        $results = [];
        for ($index = $typeIndex; $index < count($types); $index++) {
            $type = $types[$index];
            [$assets, $next] = $this->catalogPage($type, $index === $typeIndex ? $after : 0,
                $room, $query, 8 - count($results));
            foreach ($assets as $id => $name) {
                $results[] = ['type' => $type, 'id' => $id, 'name' => $name];
            }
            if ($next !== null) {
                return [$results, [$index, $next]];
            }
            if (count($results) === 8) {
                return [$results, isset($types[$index + 1]) ? [$index + 1, 0] : null];
            }
        }
        return [$results, null];
    }

    public function catalogAsset(string $type, int $id): array
    {
        if (!isset($this->catalogTypes()[$type])) {
            throw new \DomainException('Этот тип активов недоступен.');
        }
        $item = plugin_mobilescan_load($type, $id, false, false);
        $this->scopeItem($item);
        $asset=plugin_mobilescan_pack($type, $item->fields, $this->types);
        if(isset($asset['location'])){$asset['location']=$this->relativeLocation($asset['location']);}
        return $asset;
    }

    // Read-only traversal of both sides of native GLPI 12 connections.
    public function connections(string $type,int $id): array
    {
        global $DB;
        $this->catalogAsset($type,$id);
        $types=$this->catalogTypes();
        $table=\Glpi\Asset\Asset_PeripheralAsset::getTable();
        $result=[];
        foreach (['asset'=>'peripheral','peripheral'=>'asset'] as $from=>$to) {
            foreach ($DB->request(['FROM'=>$table,'WHERE'=>[
                'itemtype_'.$from=>$type,'items_id_'.$from=>$id,'is_deleted'=>0,
            ]]) as $row) {
                $target=(string)$row['itemtype_'.$to];$targetId=(int)$row['items_id_'.$to];
                $key=$target.':'.$targetId;
                if ($targetId<1 || !isset($types[$target]) || isset($result[$key]) || ($target===$type && $targetId===$id)) { continue; }
                try { $asset=$this->catalogAsset($target,$targetId); }
                catch (\PluginMobilescanError $error) { if($error->status===403){continue;}throw $error; }
                $result[$key]=$asset;
            }
        }
        $result=array_values($result);
        usort($result,static fn($a,$b)=>strcmp($a['type'],$b['type'])?:strnatcasecmp($a['name'],$b['name'])?:($a['id']<=>$b['id']));
        return $result;
    }

    public function canEdit(string $type, int $id): bool
    {
        try {
            $this->editable($type, $id);
            return true;
        } catch (\PluginMobilescanError | \DomainException) {
            return false;
        }
    }

    private function editable(string $type, int $id): object
    {
        if (!isset($this->types[$type])) {
            throw new \DomainException('Тип актива недоступен.');
        }
        $item=plugin_mobilescan_load($type, $id, true, false);
        $this->scopeItem($item);
        return $item;
    }

    public function labelDraft(string $type, int $id): array
    {
        $item = $this->editable($type, $id);
        $values = plugin_mobilescan_labels_get($type, $id);
        $values['number'] = (string) ($item->fields['otherserial'] ?? '');
        return ['type' => $type, 'id' => $id, 'name' => plugin_mobilescan_text($item->fields['name'] ?? ''),
            'original' => $values, 'values' => $values, 'has_number' => array_key_exists('otherserial', $item->fields)];
    }

    public function saveLabel(array $draft, string $event): void
    {
        $this->editable($draft['type'], $draft['id']);
        $old = $draft['original'];
        $new = $draft['values'];
        $numberChanged = $new['number'] !== $old['number'];
        plugin_mobilescan_submit([
            'user' => $this->account['glpi_user'],
            'type' => $draft['type'],
            'id' => $draft['id'],
            'uuid' => self::eventId('label:' . $event),
            'code' => $numberChanged ? $new['number'] : '',
            'old' => $old['number'],
            'inventoryName' => $new['inventoryName'],
            'oldInventoryName' => $old['inventoryName'],
            'inventoryBarcode' => $new['inventoryBarcode'],
            'oldInventoryBarcode' => $old['inventoryBarcode'],
        ], $numberChanged ? 'save' : 'labels', plugin_mobilescan_types());
    }

    public function attachPhoto(array $draft, string $kind, string $bytes, string $event, string $directory): array
    {
        $this->editable($draft['type'], $draft['id']);
        require_once \Plugin::getPhpDir('mobilescan') . '/inc/photos.php';
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            throw new \DomainException('Не удалось прочитать изображение.');
        }
        $scale = min(1, 2400 / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $jpeg = imagecreatetruecolor($width, $height);
        imagefill($jpeg, 0, 0, imagecolorallocate($jpeg, 255, 255, 255));
        imagecopyresampled($jpeg, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        unset($image);
        $path = tempnam($directory, 'attachment-');
        if ($path === false) {
            throw new \RuntimeException('Cannot stage MAX attachment');
        }
        try {
            foreach ([85, 70, 55] as $quality) {
                if (!imagejpeg($jpeg, $path, $quality)) {
                    throw new \RuntimeException('Cannot encode MAX attachment');
                }
                clearstatcache(true, $path);
                if (filesize($path) <= 2_000_000) {
                    return plugin_mobilescan_photo([
                        'user' => $this->account['glpi_user'],
                        'type' => $draft['type'],
                        'id' => $draft['id'],
                        'kind' => $kind,
                        'uuid' => self::eventId('photo:' . $event),
                    ], $path);
                }
            }
            throw new \DomainException('Фото слишком большое. Пришлите снимок меньшего размера.');
        } finally {
            unlink($path);
        }
    }

    private static function eventId(string $key): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr(hash('sha256', $key), 0, 32), 4));
    }

    public function recordUnknown(array $run, string $code, string $event): void
    {
        $location = new Location();
        $name = $this->room($run['room']);
        $location->getFromDB($run['room']);
        $hash = hash('sha256', $run['uuid'] . ':unknown:' . $event);
        plugin_mobilescan_submit([
            'user' => $this->account['glpi_user'],
            'code' => $code,
            'uuid' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hash, 0, 32), 4)),
            'run' => $run['uuid'],
            'runName' => $name,
            'entities_id' => (int) $location->fields['entities_id'],
        ], 'unknown', $this->types);
    }

    public function find(string $code, ?int $room, string $by = 'either', bool $requireNumber = true): array
    {
        global $DB;
        if ($code === '' || mb_strlen($code) > 255 || preg_match('/[\x00-\x1f\x7f]/u', $code)) {
            throw new \DomainException('Введите один номер длиной до 255 символов.');
        }
        $assets = [];
        $entities = $this->entities();
        $labels = in_array($by, ['number', 'identity'], true) ? []
            : plugin_mobilescan_barcode_matches($code, $this->types);
        $labelIds = [];
        foreach ($labels as $row) {
            $labelIds[$row['itemtype']][] = (int) $row['items_id'];
        }

        foreach ($this->types as $type => $label) {
            $table = $type::getTable();
            $matches = [];
            if ($by !== 'barcode' && $DB->fieldExists($table, 'otherserial')) {
                $matches[] = ['otherserial' => $code];
            }
            if ($by === 'identity' && $DB->fieldExists($table, 'serial')) {
                $matches[] = ['serial' => $code];
            }
            if (!empty($labelIds[$type])) {
                $matches[] = ['id' => $labelIds[$type]];
            }
            if (!$matches || !$DB->fieldExists($table, 'locations_id')) {
                continue;
            }
            $where = ['entities_id' => $entities, 'OR' => $matches];
            if ($room !== null) {
                if(!$this->inDivision($room)){return [];}
                $where['locations_id'] = $room;
            }elseif($this->divisionRooms!==null){$where['locations_id']=$this->divisionRooms;}
            foreach ($DB->request([
                'FROM' => $table,
                'WHERE' => $where,
                'ORDER' => 'id',
            ]) as $row) {
                try {
                    $item = plugin_mobilescan_load($type, (int) $row['id'], false, $requireNumber);
                } catch (\PluginMobilescanError $error) {
                    if ($error->status !== 403) {
                        throw $error;
                    }
                    continue;
                }
                if ($room !== null && (int) $item->fields['locations_id'] !== $room) {
                    continue;
                }
                $assets[] = [
                    'type' => $type,
                    'id' => (int) $item->getID(),
                    'label' => $label,
                    'name' => plugin_mobilescan_text($item->fields['name']),
                    'number' => (string) ($item->fields['otherserial'] ?? ''),
                    'serial' => (string) ($item->fields['serial'] ?? ''),
                    'barcode' => plugin_mobilescan_labels_get($type, (int) $item->getID())['inventoryBarcode'],
                    'code' => $code,
                ];
                if (count($assets) === 11) {
                    return $assets;
                }
            }
        }
        return $assets;
    }

    public function mark(array $run, array $asset): void
    {
        if (!isset($this->types[$asset['type']])) {
            throw new \DomainException('Тип актива недоступен.');
        }
        $item = plugin_mobilescan_load($asset['type'], $asset['id']);
        $this->scopeItem($item);
        if ((int) $item->fields['locations_id'] !== $run['room']) {
            throw new \DomainException('Кабинет актива изменился. Найдите актив заново.');
        }
        if (isset($asset['number']) && $asset['number'] !== (string) $item->fields['otherserial']) {
            throw new \DomainException('Инвентарный номер изменился. Найдите актив заново.');
        }
        if (isset($asset['serial']) && $asset['serial'] !== (string) ($item->fields['serial'] ?? '')) {
            throw new \DomainException('Серийный номер изменился. Найдите актив заново.');
        }
        if (isset($asset['photo_barcode'])) {
            $barcode = $asset['photo_barcode'];
            if (plugin_mobilescan_labels_get($asset['type'], $asset['id'])['inventoryBarcode'] !== $barcode
                || $this->barcodeConflict($barcode, $asset)
            ) {
                throw new \DomainException('Штрихкод в GLPI изменился или связан с другой карточкой. Проверьте наклейку и найдите актив заново.');
            }
        }
        $hash = hash('sha256', $run['uuid'] . ':' . $asset['type'] . ':' . $asset['id']);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hash, 0, 32), 4));
        plugin_mobilescan_submit([
            'user' => $this->account['glpi_user'],
            'type' => $asset['type'],
            'id' => $asset['id'],
            'code' => '',
            'uuid' => $uuid,
            'run' => $run['uuid'],
            'runName' => $this->room($run['room']),
        ], 'presence', $this->types);
    }

    public function barcodeConflict(string $barcode, array $asset): bool
    {
        // Duplicate checks remain global across all accessible locations.
        $scope=[$this->divisionRooms,$this->divisionEntities,$this->entityRooms];
        $this->divisionRooms=$this->divisionEntities=$this->entityRooms=null;
        try{$matches=$this->find($barcode,null,'barcode');}
        finally{[$this->divisionRooms,$this->divisionEntities,$this->entityRooms]=$scope;}
        foreach ($matches as $match) {
            if ($match['type'] !== $asset['type'] || $match['id'] !== $asset['id']) {
                return true;
            }
        }
        return false;
    }

    // Count current, readable assets in the selected room. Presence is unique by type and ID.
    public function roomProgress(array $run, int $offset = 0, string $query = ''): array
    {
        global $DB;
        $this->room((int)$run['room']);
        $entities = $this->entities();
        $presentIds = [];
        foreach ($DB->request(['FROM'=>'glpi_plugin_mobilescan_events','WHERE'=>[
            'users_id'=>$this->account['glpi_user'], 'entities_id'=>$entities,
            'run_uuid'=>$run['uuid'], 'kind'=>'presence',
        ]]) as $event) {
            $presentIds[$event['itemtype'] . ':' . (int)$event['items_id']] = true;
        }
        $total = $present = $remaining = $matched = 0;
        $entries = [];
        foreach ($this->catalogTypes() as $type=>$label) {
            $table = $type::getTable();
            if (!$DB->fieldExists($table,'locations_id')) { continue; }
            $where = ['entities_id'=>$entities, 'locations_id'=>(int)$run['room']];
            foreach (['is_deleted','is_template'] as $field) {
                if ($DB->fieldExists($table,$field)) { $where[$field]=0; }
            }
            if (is_subclass_of($type, \Glpi\Asset\Asset::class)) {
                $where['assets_assetdefinitions_id']=(int)$type::getDefinition()->getID();
            }
            foreach ($DB->request(['FROM'=>$table,'WHERE'=>$where,'ORDER'=>['id']]) as $row) {
                $id=(int)$row['id'];
                try { $item=plugin_mobilescan_load($type,$id,false,false); }
                catch (\PluginMobilescanError $e) { if ($e->status===403) { continue; } throw $e; }
                $total++;
                if (isset($presentIds[$type . ':' . $id])) { $present++; continue; }
                $remaining++;
                if ($query !== '') {
                    $labels=plugin_mobilescan_labels_get($type,$id,$item);
                    $name=(string)($item->fields['name'] ?? '');
                    if (mb_stripos($name,$query)===false && mb_stripos($labels['inventoryName'],$query)===false
                        && !in_array($query,[(string)$id,(string)($item->fields['otherserial']??''),(string)($item->fields['serial']??''),$labels['inventoryBarcode']],true)) { continue; }
                }
                if ($matched++ >= $offset && count($entries)<9) {
                    $entries[]=['type'=>$type,'id'=>$id,'name'=>plugin_mobilescan_text($item->fields['name'] ?? '') ?: $label . ' #' . $id,
                        'number'=>(string)($item->fields['otherserial'] ?? '')];
                }
            }
        }
        return ['total'=>$total,'present'=>$present,'remaining'=>$remaining,'entries'=>$entries];
    }

    public function report(array $run): array
    {
        global $DB;
        $scope = [
            'users_id' => $this->account['glpi_user'],
            'entities_id' => $this->entities(),
            'run_uuid' => $run['uuid'],
        ];
        return $this->roomProgress($run) + [
            'unknown' => countElementsInTable('glpi_plugin_mobilescan_events', $scope + ['kind' => 'unknown']),
        ];
    }

    public function reportEntries(array $run, string $kind, int $offset, string $query = ''): array
    {
        global $DB;
        $this->room((int)$run['room']);
        $where=['kind'=>$kind,'users_id'=>$this->account['glpi_user'],
            'entities_id'=>$this->entities(),'run_uuid'=>$run['uuid']];
        if ($query!=='') {
            $pattern=self::searchPattern($query);
            $where['OR']=['name'=>['LIKE',$pattern],'code'=>['LIKE',$pattern]];
            if (preg_match('/\A[1-9]\d{0,9}\z/',$query)) { $where['OR']['items_id']=(int)$query; }
        }
        return iterator_to_array($DB->request([
            'FROM' => 'glpi_plugin_mobilescan_events',
            'WHERE' => $where,
            'ORDER' => ['id DESC'], 'LIMIT' => 9, 'START' => $offset,
        ]), false);
    }

    public function assetHistory(string $type, int $id, int $offset = 0, string $query = ''): array
    {
        global $DB;
        if (!isset($this->catalogTypes()[$type])) {
            throw new \DomainException('Этот тип активов недоступен.');
        }
        $this->scopeItem(plugin_mobilescan_load($type, $id, false, false));
        $where=['itemtype'=>$type,'items_id'=>$id,'entities_id'=>$this->entities()];
        if ($query!=='') {
            $pattern=self::searchPattern($query);
            foreach (['date_creation','name','code','old_value','inventory_name','old_inventory_name','inventory_barcode','old_inventory_barcode'] as $field) {
                $where['OR'][$field]=['LIKE',$pattern];
            }
        }
        return iterator_to_array($DB->request([
            'FROM' => 'glpi_plugin_mobilescan_events',
            'WHERE' => $where,
            'ORDER' => ['id DESC'], 'LIMIT' => 9,'START'=>$offset,
        ]), false);
    }
}
