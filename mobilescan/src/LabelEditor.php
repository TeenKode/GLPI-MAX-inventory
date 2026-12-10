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
            $run['editor']['connections']=count($inventory->connections($matches[1],(int)$matches[2]));
            $run['editor']['workplace']=($run['workplace_active']??null)===$matches[1].':'.$matches[2];
            return $this->view($run['editor']);
        }
        if (!isset($run['editor'])) {
            return str_starts_with($text, '/label-') ? Dialog::reply('⌛ Черновик закрыт. Откройте карточку актива заново.', [[['Назад', '/catalog']]]) : null;
        }
        self::expirePhotos($run,time());
        $draft = &$run['editor'];
        if (preg_match('/\A\/label-(view|cancel|save|done|field|read|choose|photo|attach|attach-ocr|skip-ocr|all|use-ocr) ([a-f0-9]{12})(?: (\w+))?\z/', $text, $parts)) {
            [, $action, $revision] = $parts;
            $argument = $parts[3] ?? '';
            if ($revision !== $draft['revision']) {
                return !empty($draft['ocr_prompt'])?$this->photoQuestion($draft):$this->view($draft, '⌛ Эта кнопка устарела. Проверьте текущий черновик.');
            }
            if ($action === 'skip-ocr' && !empty($draft['ocr_prompt'])) {
                return $this->finish($run,'✅ Реквизиты сохранены. Фото не прикреплено.');
            }
            if ($action==='done' && !empty($draft['workplace']) && $draft['values']===$draft['original'] && !self::fresh($draft['bulk_photo']??null,time())) {
                return $this->finish($run,'✅ Карточка проверена без изменений.');
            }
            if (!empty($draft['ocr_prompt']) && !in_array($action,['attach-ocr','skip-ocr'],true)) {
                return $this->photoQuestion($draft);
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
            if ($action === 'save' && ($draft['values'] !== $draft['original'] || self::fresh($draft['bulk_photo']??null,time()))) {
                $changed=$draft['values'] !== $draft['original'];
                if ($changed) { $inventory->saveLabel($draft, $event); }
                if (self::fresh($draft['bulk_photo']??null,time())) {
                    $draft['original']=$draft['values'];
                    $draft['revision']=$this->revision($event);
                    $draft['ocr_prompt']=true;
                    unset($draft['input'],$draft['choices'],$draft['ocr_photo'],$draft['label_photo'],$draft['photo']);
                    return $this->photoQuestion($draft);
                }
                return $this->finish($run,'✅ Реквизиты сохранены в GLPI.');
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
            if (in_array($action,['attach','attach-ocr'],true)) {
                $key=$action==='attach-ocr'?'bulk_photo':'photo';
                $photo=$draft[$key]??null;
                $question=$action==='attach-ocr' && !empty($draft['ocr_prompt']);
                if (!self::fresh($photo,time())) {
                    unset($draft[$key]);
                    if ($question) {
                        return $this->finish($run,'✅ Реквизиты сохранены. Срок действия ссылки на фото истёк; фото не прикреплено.');
                    }
                    return $this->view($draft,'⌛ Ссылка на фото устарела. Пришлите его снова.');
                }
                try {
                    $result=$inventory->attachPhoto($draft,$photo['kind'],$this->max->photo($photo['url']),$event,$this->directory);
                } catch (\DomainException | \RuntimeException $error) {
                    if (!$question) { throw $error; }
                    return $this->photoQuestion($draft,'Не удалось прикрепить фото. Реквизиты уже сохранены. Попробуйте ещё раз или пропустите.');
                }
                if ($question) {
                    return $this->finish($run,!empty($result['already'])?'ℹ️ Фото уже прикреплено. Дубликат не создан.':'✅ Реквизиты и фото наклейки сохранены в GLPI.');
                }
                unset($draft[$key],$draft['label_photo'],$draft['ocr_photo']);
                if (isset($draft['bulk_photo']) && $draft['bulk_photo']['url']===$photo['url']) { unset($draft['bulk_photo']); }
                if (isset($draft['photo']) && $draft['photo']['url']===$photo['url']) { unset($draft['photo']); }
                $draft['revision']=$this->revision($event);
                return $this->view($draft,!empty($result['already'])?'ℹ️ Фото уже прикреплено. Дубликат не создан.':'✅ Фото прикреплено к карточке GLPI.');
            }
            return $this->view($draft);
        }
        if (!empty($draft['ocr_prompt']) && !str_starts_with($text,'/')) { return $this->photoQuestion($draft); }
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
                try { $result = Labels::inspect($this->max->photo($url), $this->directory, true); }
                catch (\DomainException | \RuntimeException $e) { return $this->view($draft,'Фото не удалось распознать. Попробуйте ещё раз.'); }
                $names = $result['names'] ?? array_values(array_filter(explode("\n", $result['text']), static fn(string $line): bool =>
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
                return $this->view($draft,'Распознавание выполнено. Выберите реквизиты. После сохранения бот спросит, прикреплять ли фото.');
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
                    default => $result['names'] ?? array_values(array_filter(explode("\n", $result['text']), static fn(string $line): bool =>
                        preg_match('/\pL/u', $line) && !preg_match('/\A(?:инв\b|инвентарн|inventory)/iu', $line))),
                };
                $draft['choices'] = array_slice($choices, 0, 6);
                $draft['bulk_photo'] = ['url' => $url, 'kind' => 'label', 'time' => time()];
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
            $rows[] = [['Сохранить реквизиты', "/label-save $revision"]];
        } elseif (self::fresh($draft['bulk_photo']??null,time())) {
            $rows[] = [['Завершить заполнение', "/label-save $revision"]];
        }
        if (self::fresh($draft['photo']??null,time())) {
            $rows[] = [['Прикрепить фото повторно', "/label-attach $revision"]];
        }
        if(!empty($draft['workplace']) && $draft['values']===$draft['original'] && !self::fresh($draft['bulk_photo']??null,time())) {
            $rows[]=[['Готово без изменений',"/label-done $revision",'✅']];
        }
        $rows[]=[['Соединения ('.($draft['connections']??0).')','/conn '.$draft['type'].' '.$draft['id'],'🔗']];
        if(empty($draft['workplace'])){$rows[]=[['Заполнить рабочее место','/workplace '.$draft['type'].' '.$draft['id'],'📋']];}
        $rows[] = [[($draft['values'] === $draft['original'] ? 'Назад' : 'Отмена'), "/label-cancel $revision"]];
        return Dialog::reply(implode("\n", $text), $rows);
    }

    private function photoQuestion(array $draft,string $notice=''): array
    {
        $revision=$draft['revision'];
        return Dialog::reply(($notice!==''?$notice:"✅ Реквизиты сохранены в GLPI.") . "\nПрикрепить фото наклейки к карточке «".$draft['name']."»?", [
            [['Да, прикрепить',"/label-attach-ocr $revision",'📎']],
            [['Нет, пропустить',"/label-skip-ocr $revision",'⏭️']],
        ]);
    }

    private function finish(array &$run,string $message): array
    {
        $draft=$run['editor'];unset($run['editor']);
        $rows=[];
        if(!empty($draft['workplace'])){
            $run['workplace_done'][$draft['type'].':'.$draft['id']]=true;
            $run['workplace_done']=array_slice($run['workplace_done'],-1000,null,true);
            $rows[]=[['Следующее имущество','/workplace-next','➡️']];
            $rows[]=[['Рабочее место','/workplace-list','📋']];
        }
        $rows[]=[['Соединения ('.($draft['connections']??0).')','/conn '.$draft['type'].' '.$draft['id'],'🔗']];
        $rows[]=[['Назад','/catalog-return']];
        $rows[]=[['Следующая карточка','/search-return']];
        $rows[]=[['Главное меню','/start']];
        return Dialog::reply($message,$rows);
    }

    private static function fresh(mixed $photo,int $now): bool
    {
        return is_array($photo) && is_string($photo['url']??null) && $photo['url']!==''
            && is_int($photo['time']??null) && $photo['time']<=$now && $now-$photo['time']<=600;
    }

    public static function expirePhotos(array &$run,int $now): void
    {
        if (!isset($run['editor']) || !is_array($run['editor'])) { return; }
        $draft=&$run['editor'];
        // Upgrade old drafts without allowing the former implicit attachment.
        if (!isset($draft['bulk_photo']) && self::fresh($draft['label_photo']??null,$now)) {
            $draft['bulk_photo']=$draft['label_photo'];
        }
        unset($draft['label_photo'],$draft['ocr_photo']);
        foreach (['bulk_photo','photo'] as $key) {
            if (isset($draft[$key]) && !self::fresh($draft[$key],$now)) { unset($draft[$key]); }
        }
    }

    private function revision(string $event): string
    {
        return substr(hash('sha256', $event), 0, 12);
    }
}
