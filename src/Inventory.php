<?php

namespace GlpiPlugin\Maxinventory;

use Auth;
use Location;
use Session;
use User;

final class Inventory
{
    private array $types;

    public function __construct(private array $account)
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
        if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) !== $account['profile']
            || !Session::changeActiveEntities($account['entity'])
        ) {
            throw new \DomainException('Нет доступа к выбранной сущности GLPI.');
        }
        $this->types = plugin_mobilescan_types();
    }

    public function rooms(): array
    {
        global $DB;
        $rooms = [];
        foreach ($DB->request([
            'FROM' => 'glpi_locations',
            'WHERE' => ['entities_id' => Session::getActiveEntities()],
            'ORDER' => ['completename', 'id'],
            'LIMIT' => 100,
        ]) as $row) {
            $rooms[(int) $row['id']] = plugin_mobilescan_text($row['completename'] ?: $row['name']);
        }
        return $rooms;
    }

    public function room(int $id): string
    {
        $location = new Location();
        if (!$location->getFromDB($id) || !in_array((int) $location->fields['entities_id'], Session::getActiveEntities(), true)) {
            throw new \DomainException('Кабинет недоступен.');
        }
        return plugin_mobilescan_text($location->fields['completename'] ?: $location->fields['name']);
    }

    public function find(string $code, int $room): array
    {
        global $DB;
        if ($code === '' || mb_strlen($code) > 255 || preg_match('/[\x00-\x1f\x7f]/u', $code)) {
            throw new \DomainException('Введите один номер длиной до 255 символов.');
        }
        $assets = [];
        $entities = Session::getActiveEntities();
        $labels = $DB->request([
            'FROM' => 'glpi_plugin_mobilescan_labels',
            'WHERE' => ['entities_id' => $entities, 'inventory_barcode' => $code],
        ]);
        $labelIds = [];
        foreach ($labels as $row) {
            $labelIds[$row['itemtype']][] = (int) $row['items_id'];
        }

        foreach ($this->types as $type => $label) {
            $table = $type::getTable();
            $matches = [];
            if ($DB->fieldExists($table, 'otherserial')) {
                $matches[] = ['otherserial' => $code];
            }
            if (!empty($labelIds[$type])) {
                $matches[] = ['id' => $labelIds[$type]];
            }
            if (!$matches || !$DB->fieldExists($table, 'locations_id')) {
                continue;
            }
            foreach ($DB->request([
                'FROM' => $table,
                'WHERE' => ['locations_id' => $room, 'entities_id' => $entities, 'OR' => $matches],
                'ORDER' => 'id',
            ]) as $row) {
                try {
                    $item = plugin_mobilescan_load($type, (int) $row['id']);
                } catch (\PluginMobilescanError $error) {
                    if ($error->status !== 403) {
                        throw $error;
                    }
                    continue;
                }
                if ((int) $item->fields['locations_id'] !== $room) {
                    continue;
                }
                $assets[] = [
                    'type' => $type,
                    'id' => (int) $item->getID(),
                    'label' => $label,
                    'name' => plugin_mobilescan_text($item->fields['name']),
                    'number' => (string) $item->fields['otherserial'],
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
        if ((int) $item->fields['locations_id'] !== $run['room']) {
            throw new \DomainException('Кабинет актива изменился. Найдите актив заново.');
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

    public function report(array $run): int
    {
        global $DB;
        return countElementsInTable('glpi_plugin_mobilescan_events', [
            'kind' => 'presence',
            'users_id' => $this->account['glpi_user'],
            'entities_id' => Session::getActiveEntities(),
            'run_uuid' => $run['uuid'],
        ]);
    }
}
