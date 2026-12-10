<?php

namespace GlpiPlugin\Maxinventory;

final class LabelEditor
{
    private const FIELDS = [
        'number' => 'Инвентарный номер',
        'inventoryBarcode' => 'Инвентарный штрихкод',
        'inventoryName' => 'Имя на наклейке',
    ];

    public function __construct(private Max $max, private string $directory)
    {
    }

    public function handle(array $message, Inventory $inventory, array &$run): ?array
    {
        $text = trim($message['text'] ?? '');
        $event = $message['mid'];
        if (preg_match('/\A\/label (\S+) ([1-9]\d{0,9})\z/', $text, $matches)) {
            $run['editor'] = $inventory->labelDraft($matches[1], (int) $matches[2]);
            $run['editor']['revision'] = $this->revision($event);
            return $this->view($run['editor']);
        }
        if (!isset($run['editor'])) {
            return str_starts_with($text, '/label-') ? Dialog::reply('⌛ Черновик закрыт. Откройте карточку актива заново.', [[['Назад', '/catalog']]]) : null;
        }
        $draft = &$run['editor'];
        if (preg_match('/\A\/label-(view|cancel|save|field|read|choose|photo|attach) ([a-f0-9]{12})(?: (\w+))?\z/', $text, $parts)) {
            [, $action, $revision] = $parts;
            $argument = $parts[3] ?? '';
            if ($revision !== $draft['revision']) {
                return $this->view($draft, '⌛ Эта кнопка устарела. Проверьте текущий черновик.');
            }
            if ($action === 'cancel') {
                unset($run['editor']);
                return Dialog::reply('Изменения отменены.', [[['Назад', '/catalog-return']]]);
            }
            if ($action === 'view') {
                unset($draft['input'], $draft['choices'], $draft['photo'], $draft['ocr_photo']);
                $draft['revision'] = $this->revision($event);
                return $this->view($draft);
            }
            if ($action === 'save' && $draft['values'] !== $draft['original']) {
                $inventory->saveLabel($draft, $event);
                if (isset($draft['label_photo'])) {
                    $photo = $draft['label_photo'];
                    try {
                        if (time() - $photo['time'] > 600) {
                            throw new \DomainException('Ссылка на снимок устарела. Пришлите фото наклейки заново.');
                        }
                        $inventory->attachPhoto($draft, 'label', $this->max->photo($photo['url']), $event, $this->directory);
                    } catch (\PluginMobilescanError | \DomainException | \RuntimeException $error) {
                        $draft['original'] = $draft['values'];
                        $draft['revision'] = $this->revision($event);
                        $draft['photo'] = $photo;
                        unset($draft['label_photo']);
                        $reason = $error instanceof \DomainException || ($error instanceof \PluginMobilescanError && $error->status < 500)
                            ? ' ' . $error->getMessage() : '';
                        return $this->view($draft, '✅ Данные сохранены. Фото пока не прикреплено.' . $reason);
                    }
                    unset($run['editor']);
                    return Dialog::reply('✅ Данные наклейки сохранены, фото прикреплено к активу в GLPI.', [[['Назад', '/catalog-return']]]);
                }
                unset($run['editor']);
                return Dialog::reply('✅ Данные наклейки сохранены в GLPI.', [[['Назад', '/catalog-return']]]);
            }
            if (in_array($action, ['field', 'read'], true) && isset(self::FIELDS[$argument])
                && ($argument !== 'number' || $draft['has_number'])
            ) {
                $draft['input'] = ['mode' => $action, 'field' => $argument];
                unset($draft['choices'], $draft['photo'], $draft['ocr_photo']);
                $draft['revision'] = $this->revision($event);
                $field = self::FIELDS[$argument];
                $rows = [[['Назад', '/label-view ' . $draft['revision']]]];
                if ($action === 'field' && $argument !== 'number') {
                    $rows[] = [['Очистить поле', '/label-choose ' . $draft['revision'] . ' clear']];
                }
                return Dialog::reply($action === 'field' ? "✏️ Введите новое значение. Поле: $field."
                    : "📷 Пришлите фото наклейки. Поле: $field.", $rows);
            }
            if ($action === 'choose') {
                $field = $draft['input']['field'] ?? '';
                if (isset(self::FIELDS[$field])) {
                    $value = $argument === 'clear' && $field !== 'number' ? '' : ($draft['choices'][$argument] ?? null);
                    if (is_string($value)) {
                        if ($argument !== 'clear' && isset($draft['ocr_photo'])) {
                            $draft['label_photo'] = $draft['ocr_photo'];
                        }
                        return $this->setValue($draft, $field, $value, $event);
                    }
                }
            }
            if ($action === 'photo' && in_array($argument, ['label', 'equipment'], true)) {
                $draft['input'] = ['mode' => 'photo', 'kind' => $argument];
                unset($draft['choices'], $draft['photo'], $draft['ocr_photo']);
                $draft['revision'] = $this->revision($event);
                return Dialog::reply('📷 Пришлите фото, чтобы прикрепить его к карточке актива.', [
                    [['Назад', '/label-view ' . $draft['revision']]],
                ]);
            }
            if ($action === 'attach' && isset($draft['photo'])) {
                $photo = $draft['photo'];
                if (time() - $photo['time'] > 600) {
                    unset($draft['photo']);
                    return $this->view($draft, '⌛ Ссылка на фото устарела. Пришлите его снова.');
                }
                $inventory->attachPhoto($draft, $photo['kind'], $this->max->photo($photo['url']), $event, $this->directory);
                unset($draft['photo'], $draft['label_photo']);
                $draft['revision'] = $this->revision($event);
                return $this->view($draft, '✅ Фото прикреплено к карточке GLPI.');
            }
            return $this->view($draft);
        }
        if (str_starts_with($text, '/')) {
            unset($draft['input'], $draft['photo'], $draft['choices'], $draft['ocr_photo']);
            return null;
        }
        $input = $draft['input'] ?? [];
        if (!$input) {
            return null;
        }
        $field = $input['field'] ?? '';
        $mode = $input['mode'];
        if ($mode === 'field' && $text !== '') {
            return $this->setValue($draft, $field, $text, $event);
        }
        foreach ($message['attachments'] ?? [] as $attachment) {
            $url = $attachment['payload']['url'] ?? null;
            if (($attachment['type'] ?? '') !== 'image' || !is_string($url) || $url === '') {
                continue;
            }
            $draft['revision'] = $this->revision($event);
            if ($mode === 'photo') {
                $draft['photo'] = ['url' => $url, 'kind' => $input['kind'], 'time' => time()];
                unset($draft['input']);
                return Dialog::reply('📎 Прикрепить это фото к активу «' . $draft['name'] . '»?', [
                    [['Прикрепить фото', '/label-attach ' . $draft['revision']]],
                    [['Назад', '/label-view ' . $draft['revision']]],
                ]);
            }
            if ($mode === 'read') {
                try {
                    $result = Labels::inspect($this->max->photo($url), $this->directory);
                } catch (\RuntimeException) {
                    return $this->view($draft, 'Фото не загрузилось или не обработалось. Попробуйте ещё раз.');
                }
                $choices = match ($field) {
                    'number' => $result['numbers'],
                    'inventoryBarcode' => $result['barcodes'],
                    default => array_values(array_filter(explode("\n", $result['text']), static fn(string $line): bool =>
                        preg_match('/\pL/u', $line) && !preg_match('/\A(?:инв\b|инвентарн|inventory)/iu', $line))),
                };
                $draft['choices'] = array_slice($choices, 0, 6);
                $draft['ocr_photo'] = ['url' => $url, 'kind' => 'label', 'time' => time()];
                $rows = [];
                foreach ($draft['choices'] as $index => $value) {
                    $rows[] = [[$value, '/label-choose ' . $draft['revision'] . ' ' . $index]];
                }
                $rows[] = [['Ввести вручную', '/label-field ' . $draft['revision'] . ' ' . $field]];
                $rows[] = [['Назад', '/label-view ' . $draft['revision']]];
                return Dialog::reply($choices ? '🔎 Выберите верное значение. Оно попадёт в черновик.'
                    : '🔎 Значение не распознано. Пришлите другое фото или введите вручную.', $rows);
            }
        }
        return $this->view($draft, 'В этом шаге ожидается ' . ($mode === 'field' ? 'введённое значение.' : 'фото.'));
    }

    private function setValue(array &$draft, string $field, string $value, string $event): array
    {
        if (mb_strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/u', $value)) {
            return $this->view($draft, 'Значение должно быть одной строкой длиной до 255 символов.');
        }
        $draft['values'][$field] = $value;
        $draft['revision'] = $this->revision($event);
        unset($draft['input'], $draft['choices'], $draft['photo'], $draft['ocr_photo']);
        return $this->view($draft);
    }

    private function view(array $draft, string $notice = ''): array
    {
        $text = ['🏷️ ' . $draft['name'] . ' · ID ' . $draft['id']];
        if ($notice !== '') {
            $text[] = $notice;
        }
        $rows = [];
        $revision = $draft['revision'];
        foreach (self::FIELDS as $field => $label) {
            if ($field === 'number' && !$draft['has_number']) {
                continue;
            }
            $value = $draft['values'][$field];
            $before = $draft['original'][$field];
            $text[] = "$label: " . ($before === '' ? '—' : $before) . ($before !== $value ? ' → ' . ($value === '' ? '—' : $value) : '');
            $rows[] = [[$label, "/label-field $revision $field"], ['С фото', "/label-read $revision $field"]];
        }
        $rows[] = [['Сфотографировать технику', "/label-photo $revision equipment"], ['Фото наклейки', "/label-photo $revision label"]];
        if ($draft['values'] !== $draft['original']) {
            $rows[] = [[isset($draft['label_photo']) ? 'Сохранить данные и фото' : 'Подтвердить и сохранить', "/label-save $revision"]];
        }
        if (isset($draft['photo']) && time() - $draft['photo']['time'] <= 600) {
            $rows[] = [['Прикрепить фото повторно', "/label-attach $revision"]];
        }
        $rows[] = [['Отмена', "/label-cancel $revision"]];
        return Dialog::reply(implode("\n", $text), $rows);
    }

    private function revision(string $event): string
    {
        return substr(hash('sha256', $event), 0, 12);
    }
}
