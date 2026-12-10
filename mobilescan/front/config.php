<?php

use GlpiPlugin\Maxinventory\Inventory;
use GlpiPlugin\Maxinventory\Max;
use GlpiPlugin\Maxinventory\Settings;

Session::checkRight(Config::$rightname, UPDATE);
require_once __DIR__ . '/../src/Settings.php';
require_once __DIR__ . '/../src/Inventory.php';
require_once __DIR__ . '/../src/Max.php';

global $CFG_GLPI, $DB;
$url = $CFG_GLPI['root_doc'] . '/plugins/mobilescan/front/config.php';
$revision = Settings::revision();
$fingerprint = hash('sha256', $revision ?? '');
$runtime = json_decode(@file_get_contents('/etc/glpi-max-inventory/config.json') ?: '{}', true) ?: [];
$settings = Settings::load($revision) ?? $runtime;
$settings += ['token' => '', 'accounts' => []];
$mobileScanUrl = $settings['mobile_scan_url'] ?? $runtime['mobile_scan_url'] ?? '';
$supportedTypes = [];
if (Plugin::isPluginActive('mobilescan')) {
    require_once Plugin::getPhpDir('mobilescan') . '/inc/service.php';
    $supportedTypes = Inventory::supportedTypes();
}
$enabled = $settings['asset_types'] ?? array_keys($supportedTypes);
$polling = $settings['enabled'] ?? true;
$photoProgress = $settings['photo_progress'] ?? true;
$rows = [];
foreach ($settings['accounts'] as $id => $account) {
    if (!isset($account['recursive'])) {
        $account['recursive'] = false;
        foreach ($DB->request(['FROM' => 'glpi_profiles_users', 'WHERE' => [
            'users_id' => $account['glpi_user'], 'profiles_id' => $account['profile'], 'is_recursive' => 1,
        ]]) as $assignment) {
            if ((int) $assignment['entities_id'] === $account['entity']
                || in_array((int) $assignment['entities_id'], getAncestorsOf('glpi_entities', $account['entity']))) {
                $account['recursive'] = true;
                break;
            }
        }
    }
    $rows[] = ['max_id' => (string) $id] + $account;
}
$error = '';
$status = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'test') {
        try {
            if ($settings['token'] === '' || !is_readable($runtime['ca_bundle'] ?? '')) {
                throw new RuntimeException('Сохраните токен и проверьте файл сертификатов службы.');
            }
            $max = new Max($settings['token'], $runtime['ca_bundle']);
            $me = $max->call('/me');
            $subscriptions = $max->call('/subscriptions');
            $bot = $me['username'] ?? $me['first_name'] ?? (string) ($me['user_id'] ?? '');
            $count = count($subscriptions['subscriptions'] ?? []);
            $status = "MAX принял токен. Бот: $bot. Подписок Webhook: $count.";
            if ($count > 0) {
                $status .= ' При активном Webhook опрос сообщений может быть недоступен.';
            }
        } catch (RuntimeException | JsonException $exception) {
            $message = $exception->getMessage();
            preg_match('/HTTP \d+, cURL \d+/', $message, $code);
            $error = str_starts_with($message, 'MAX HTTPS:')
                ? 'Не удалось подключиться к MAX. ' . ($code[0] ?? '')
                : 'Не удалось проверить соединение. Проверьте сохранённый токен и сертификаты службы.';
        }
    } else {
        $rows = is_array($_POST['bindings'] ?? null) ? $_POST['bindings'] : [];
        $mobileScanUrl = trim((string) ($_POST['mobile_scan_url'] ?? ''));
        $enabled = is_array($_POST['asset_types'] ?? null) ? $_POST['asset_types'] : [];
        $polling = isset($_POST['polling_enabled']);
        $photoProgress = isset($_POST['photo_progress']);
        try {
            if (!hash_equals($fingerprint, (string) ($_POST['revision'] ?? ''))) {
                throw new InvalidArgumentException('Настройки уже изменились. Перезагрузите страницу перед сохранением.');
            }
            $token = trim((string) ($_POST['token'] ?? ''));
            $remove = isset($_POST['remove_token']);
            if (($remove && $token !== '') || preg_match('/[\x00-\x20\x7f]/', $token) || strlen($token) > 1024) {
                throw new InvalidArgumentException('Проверьте токен и выбор действия.');
            }
            $token = $remove ? '' : ($token !== '' ? $token : $settings['token']);
            $parts = parse_url($mobileScanUrl);
            if ($mobileScanUrl !== '' && (!filter_var($mobileScanUrl, FILTER_VALIDATE_URL)
                || ($parts['scheme'] ?? '') !== 'https'
                || isset($parts['user']) || isset($parts['pass']) || strlen($mobileScanUrl) > 2048)
            ) {
                throw new InvalidArgumentException('Укажите адрес Mobile Scan с https:// и без учётных данных.');
            }
            if (count(array_filter($enabled, 'is_string')) !== count($enabled)
                || array_diff($enabled, array_keys($supportedTypes)) || ($supportedTypes && !$enabled)
            ) {
                throw new InvalidArgumentException('Выберите хотя бы один доступный тип оборудования.');
            }
            $lines = [];
            foreach ($rows as $index => $row) {
                if (!is_array($row)) {
                    throw new InvalidArgumentException('Неверный формат привязки.');
                }
                if (isset($row['remove'])) {
                    continue;
                }
                $fields = [];
                foreach (['max_id', 'glpi_user', 'profile', 'entity'] as $field) {
                    $fields[] = trim((string) ($row[$field] ?? ''));
                }
                if (implode('', $fields) === '') {
                    continue;
                }
                if (count(array_filter($fields, 'ctype_digit')) !== 4) {
                    throw new InvalidArgumentException(sprintf('Заполните все четыре поля в строке %d.', $index + 1));
                }
                $lines[] = implode(' ', $fields);
            }
            $mappings = Settings::parseAccounts(implode("\n", $lines));
            foreach ($rows as $row) {
                if (!is_array($row) || isset($row['remove']) || empty($row['max_id'])) {
                    continue;
                }
                $id = trim((string) $row['max_id']);
                if (isset($mappings[$id])) {
                    $mappings[$id]['recursive'] = isset($row['recursive']);
                }
            }
            foreach ($mappings as $id => $account) {
                $user = new User();
                if (!$user->getFromDB($account['glpi_user']) || !$user->fields['is_active'] || $user->fields['is_deleted']) {
                    throw new InvalidArgumentException("MAX ID $id: учётная запись GLPI отсутствует или отключена.");
                }
                $ancestors = getAncestorsOf('glpi_entities', $account['entity']);
                $allowed = false;
                $recursiveAllowed = false;
                foreach ($DB->request(['FROM' => 'glpi_profiles_users', 'WHERE' => [
                    'users_id' => $account['glpi_user'], 'profiles_id' => $account['profile'],
                ]]) as $assignment) {
                    $entity = (int) $assignment['entities_id'];
                    if ($entity === $account['entity'] || ($assignment['is_recursive'] && in_array($entity, $ancestors))) {
                        $allowed = true;
                        $recursiveAllowed = $recursiveAllowed || !empty($assignment['is_recursive']);
                    }
                }
                if (!$allowed || !(new Entity())->getFromDB($account['entity'])) {
                    throw new InvalidArgumentException("MAX ID $id: указанный профиль не назначен в этой сущности.");
                }
                if ($account['recursive'] && !$recursiveAllowed) {
                    throw new InvalidArgumentException("MAX ID $id: включите доступ к дочерним сущностям в назначении профиля GLPI.");
                }
            }
            $preferences = ['mobile_scan_url' => $mobileScanUrl, 'asset_types' => array_values(array_unique($enabled)), 'enabled' => $polling, 'photo_progress' => $photoProgress];
            Settings::save($token, $mappings, $preferences);
            $expected = ['token' => $token, 'accounts' => $mappings] + $preferences;
            $saved = Settings::load(Settings::revision()) ?? [];
            foreach ($expected as $key => $value) {
                if (($saved[$key] ?? null) !== $value) {
                    throw new RuntimeException('GLPI не сохранил настройки.');
                }
            }
            Session::addMessageAfterRedirect('Настройки MAX Inventory сохранены. Служба применит их автоматически.');
            Html::redirect($url);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Не удалось сохранить настройки.';
        }
    }
}

$profiles = iterator_to_array($DB->request(['FROM' => 'glpi_profiles', 'ORDER' => ['name']]), false);
$entities = iterator_to_array($DB->request(['FROM' => 'glpi_entities', 'ORDER' => ['completename']]), false);
$rows = array_merge($rows, [[], [], []]);
$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
Html::header('GLPI Inventory — MAX', '', 'config', 'plugin');
?>
<div class="container-xl">
    <div class="card">
        <div class="card-header"><h2 class="card-title">Настройки бота MAX Inventory</h2></div>
        <form class="card-body" method="post" action="<?= $escape($url) ?>">
            <?php if ($error !== '') { ?><div class="alert alert-danger" role="alert"><?= $escape($error) ?></div><?php } ?>
            <?php if ($status !== '') { ?><div class="alert alert-info" role="status"><?= $escape($status) ?></div><?php } ?>
            <input type="hidden" name="revision" value="<?= $escape($fingerprint) ?>">
            <h3>Подключение к MAX</h3>
            <label class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" name="polling_enabled" value="1" <?= $polling ? 'checked' : '' ?>>
                <span class="form-check-label">Бот принимает сообщения в MAX</span>
            </label>
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="photo_progress" value="1" <?= $photoProgress ? 'checked' : '' ?>>
                <span class="form-check-label">Показывать статус обработки фото в чате</span>
            </label>
            <div class="mb-3">
                <label class="form-label" for="maxinventory-token">Токен бота</label>
                <input class="form-control" id="maxinventory-token" name="token" type="password" autocomplete="new-password">
                <div class="form-hint"><?= $settings['token'] !== ''
                    ? 'Токен сохранён. Пустое поле сохраняет текущий токен.'
                    : 'Токен не настроен.' ?></div>
            </div>
            <?php if ($settings['token'] !== '') { ?>
                <label class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="remove_token" value="1">
                    <span class="form-check-label">Удалить токен и остановить опрос MAX</span>
                </label>
                <button class="btn btn-outline-secondary mb-4" type="submit" name="action" value="test">Проверить сохранённое подключение</button>
            <?php } ?>
            <div class="mb-4">
                <label class="form-label" for="maxinventory-address">Адрес Mobile Scan</label>
                <input class="form-control" id="maxinventory-address" name="mobile_scan_url" type="url" value="<?= $escape($mobileScanUrl) ?>">
                <div class="form-hint">Бот покажет этот адрес по кнопке «Адрес Mobile Scan в GLPI».</div>
            </div>
            <fieldset class="mb-4">
                <legend class="h3">Типы оборудования</legend>
                <?php foreach ($supportedTypes as $type => $label) { ?>
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" name="asset_types[]" type="checkbox" value="<?= $escape($type) ?>" <?= in_array($type, $enabled, true) ? 'checked' : '' ?>>
                        <span class="form-check-label"><?= $escape($label) ?></span>
                    </label>
                <?php } ?>
                <?php if (!$supportedTypes) { ?><p>Для выбора типов активируйте Mobile Scan.</p><?php } ?>
            </fieldset>
            <h3>Привязки пользователей</h3>
            <p class="form-hint">MAX ID можно получить в личном чате с ботом командой /id. Один профиль можно использовать в нескольких привязках.</p>
            <p class="form-hint">Доступ к вложенным сущностям задаётся в назначении профиля GLPI. Откройте карточку пользователя по ссылке, настройте профиль и затем включите вложенные сущности здесь.</p>
            <div class="table-responsive mb-3">
                <table class="table table-vcenter">
                    <thead><tr><th>MAX ID</th><th>ID пользователя GLPI</th><th>Профиль</th><th>Сущность</th><th>Вложенные сущности</th><th>Удалить</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $index => $row) {
                        if (!is_array($row)) { continue; }
                        $name = 'bindings[' . (int) $index . ']';
                        $user = new User();
                        $userName = !empty($row['glpi_user']) && $user->getFromDB((int) $row['glpi_user']) ? $user->getFriendlyName() : '';
                        ?>
                        <tr>
                            <td><input class="form-control" aria-label="MAX ID" inputmode="numeric" name="<?= $name ?>[max_id]" value="<?= $escape($row['max_id'] ?? '') ?>"></td>
                            <td><input class="form-control" aria-label="ID пользователя GLPI" inputmode="numeric" name="<?= $name ?>[glpi_user]" value="<?= $escape($row['glpi_user'] ?? '') ?>">
                                <?php if ($userName !== '') { ?><a class="form-hint" href="<?= $escape($CFG_GLPI['root_doc'] . '/front/user.form.php?id=' . (int) $row['glpi_user']) ?>"><?= $escape($userName) ?> — права GLPI</a><?php } ?></td>
                            <td><select class="form-select" aria-label="Профиль" name="<?= $name ?>[profile]">
                                <option value="">Выберите профиль</option>
                                <?php foreach ($profiles as $profile) { ?>
                                    <option value="<?= (int) $profile['id'] ?>" <?= (string) ($row['profile'] ?? '') === (string) $profile['id'] ? 'selected' : '' ?>><?= $escape($profile['name']) ?></option>
                                <?php } ?>
                            </select></td>
                            <td><select class="form-select" aria-label="Сущность" name="<?= $name ?>[entity]">
                                <option value="">Выберите сущность</option>
                                <?php foreach ($entities as $entity) { ?>
                                    <option value="<?= (int) $entity['id'] ?>" <?= (string) ($row['entity'] ?? '') === (string) $entity['id'] ? 'selected' : '' ?>><?= $escape($entity['completename'] ?: $entity['name']) ?></option>
                                <?php } ?>
                            </select></td>
                            <td><input class="form-check-input" aria-label="Включить вложенные сущности" name="<?= $name ?>[recursive]" type="checkbox" value="1" <?= !empty($row['recursive']) ? 'checked' : '' ?>></td>
                            <td><?php if (!empty($row['max_id'])) { ?><input class="form-check-input" aria-label="Удалить привязку" name="<?= $name ?>[remove]" type="checkbox" value="1" <?= isset($row['remove']) ? 'checked' : '' ?>><?php } ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
            <button class="btn btn-primary" type="submit" name="action" value="save">Сохранить</button>
        </form>
    </div>
</div>
<?php
Html::footer();
