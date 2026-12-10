<?php

namespace GlpiPlugin\Maxinventory;

final class LabelEditor
{
    private const FIELDS = [
        'number' => 'Инвентарный номер',
        'inventoryBarcode' => 'Инвентарный штрихкод',
        'inventoryName' => 'Имя в инвентаризации',
    ];

    public function __construct(private Max $max, private string $directory)
    {
    }

    public function handle(array $message, Inventory $inventory, array &$run): ?array
    {
        $text = trim($message['text'] ?? '');
        $event = $message['mid'];
        if (preg_match('/\A\/label (\S+) ([1-9]\d{0,9})\z/', $text, $matches)) {
            if (isset($run['editor']) && $run['editor']['values'] !== $run['editor']['original']) {
                return $this->view($run['editor'], 'Сначала сохраните или отмените текущие изменения.');
            }
            $run['editor'] = $inventory->labelDraft($matches[1], (int) $matches[2]);
            $run['editor']['revision'] = $this->revision($event);
            return $this->view($run['editor']);
        }
        if (!isset($run['editor'])) {
            return str_starts_with($text, '/label-') ? Dialog::reply('⌛ Черновик закрыт. Откройте карточку актива заново.', [[['Назад', '/catalog']]]) : null;
        }
        $draft = &$run['editor'];
        if (preg_match('/\A\/label-(view|cancel|save|field|read|choose|photo|attach|all|use-ocr) ([a-f0-9]{12})(?: (\w+))?\z/', $text, $parts)) {
            [, $action, $revision] = $parts;
            $argument = $parts[3] ?? '';
            if ($revision !== $draft['revision']) {
                return $this->view($draft, '⌛ Эта кнопка устарела. Проверьте текущий черновик.');
            }
            if ($action === 'all') {
                $draft['input'] = ['mode'=>'all'];
                unset($draft['bulk_ocr'], $draft['bulk_photo'], $draft['choices'], $draft['photo'], $draft['ocr_photo']);
                $draft['revision'] = $this->revision($event);
                return Dialog::reply('📷 Отправьте одну фотографию наклейки. Распознанные значения нужно будет проверить.', [[['Назад','/label-view ' . $draft['revision']]]]);
            }
            if ($action === 'use-ocr' && isset(self::FIELDS[$argument], $draft['bulk_ocr'][$argument])) {
                $draft['input'] = ['mode'=>'read','field'=>$argument];
                $draft['choices'] = $draft['bulk_ocr'][$argument];
                $draft['ocr_photo'] = $draft['bulk_photo'] ?? null;
                $draft['revision'] = $this->revision($event);
                $rows = [];
                foreach ($draft['choices'] as $i=>$value) {
                    $rows[] = [[$value,'/label-choose ' . $draft['revision'] . ' ' . $i]];
                }
                $rows[] = [['Ввести вручную','/label-field ' . $draft['revision'] . ' ' . $argument]];
                $rows[] = [['Назад','/label-view ' . $draft['revision']]];
                return Dialog::reply('Выберите верное значение: ' . self::FIELDS[$argument], $rows);
            }
            if ($action === 'cancel') {
                $dirty=$draft['values'] !== $draft['original'];
                unset($run['editor']);
                return Dialog::reply($dirty?'Изменения отменены.':'Реквизиты не изменены.', [[['Назад', '/catalog-return']], [['Следующая карточка', '/search-return']], [['Главное меню', '/start']]]);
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
                    return Dialog::reply('✅ Данные наклейки сохранены, фото прикреплено к активу в GLPI.', [[['Назад', '/catalog-return']], [['Следующая карточка', '/search-return']], [['Главное меню', '/start']]]);
                }
                unset($run['editor']);
                return Dialog::reply('✅ Данные наклейки сохранены в GLPI.', [[['Назад', '/catalog-return']], [['Следующая карточка', '/search-return']], [['Главное меню', '/start']]]);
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
            if ($draft['values'] !== $draft['original']) { return $this->view($draft, 'Сначала сохраните или отмените текущие изменения.'); }
            unset($run['editor']);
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
            if ($mode === 'all') {
                try { $result = Labels::inspect($this->max->photo($url), $this->directory); }
                catch (\DomainException | \RuntimeException $e) { return $this->view($draft,'Фото не удалось распознать. Попробуйте ещё раз.'); }
                $names = array_values(array_filter(explode("\n", $result['text']), static fn(string $line): bool =>
                    preg_match('/\pL/u',$line) && !preg_match('/\A(?:инв\b|инвентарн|inventory)/iu',$line)));
                $draft['bulk_ocr'] = [
                    'number'=>array_slice($result['labelled_numbers'] ?: $result['numbers'],0,6),
                    'inventoryBarcode'=>array_slice($result['barcodes'],0,6),
                    'inventoryName'=>array_slice($names,0,6),
                ];
                if (!$draft['has_number']) { unset($draft['bulk_ocr']['number']); }
                // Only a user-selected candidate enters the draft; nothing is saved automatically.
                $draft['bulk_photo'] = ['url'=>$url,'kind'=>'label','time'=>time()];
                unset($draft['input']);
                return $this->view($draft,'Распознавание выполнено. Выберите значения из фото для нужных полей; пересылать снимок не требуется.');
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
        $text = ['✏️ Реквизиты · ' . $draft['name'] . ' · ID ' . $draft['id']];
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
            $rows[] = [[$label, "/label-field $revision $field", '✏️']];
            if (!empty($draft['bulk_ocr'][$field])) {
                $caption = match ($field) {
                    'number'=>'Из фото: номер',
                    'inventoryBarcode'=>'Из фото: штрихкод',
                    default=>'Из фото: имя',
                };
                $rows[] = [[$caption, "/label-use-ocr $revision $field", '📷']];
            }
        }
        $rows[] = [['Распознать всю наклейку', "/label-all $revision", '📷']];
        $rows[] = [['Фото имущества', "/label-photo $revision equipment", '📷']];
        $rows[] = [['Фото наклейки', "/label-photo $revision label", '🏷️']];
        if ($draft['values'] !== $draft['original']) {
            $rows[] = [[isset($draft['label_photo']) ? 'Сохранить данные и фото' : 'Подтвердить и сохранить', "/label-save $revision"]];
        }
        if (isset($draft['photo']) && time() - $draft['photo']['time'] <= 600) {
            $rows[] = [['Прикрепить фото повторно', "/label-attach $revision"]];
        }
        $rows[] = [[($draft['values'] === $draft['original'] ? 'Назад' : 'Отмена'), "/label-cancel $revision"]];
        return Dialog::reply(implode("\n", $text), $rows);
    }

    private function revision(string $event): string
    {
        return substr(hash('sha256', $event), 0, 12);
    }
}
