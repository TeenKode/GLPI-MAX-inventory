<?php

namespace GlpiPlugin\Maxinventory;

final class Dialog
{
    public function __construct(private Max $max, private string $directory)
    {
    }

    public function handle(array $message, Inventory $inventory, array &$run): string
    {
        $text = trim($message['text'] ?? '');
        if ($text === '/start' || $text === '/help') {
            return "Инвентаризация GLPI\n/rooms — список кабинетов\n/room ID — начать проверку\n/finish — завершить и показать итог";
        }
        if ($text === '/rooms') {
            $lines = ['Введите /room ID, например /room 42. Показаны первые 100 кабинетов.'];
            foreach ($inventory->rooms() as $id => $name) {
                $lines[] = "$id — $name";
            }
            return mb_substr(implode("\n", $lines), 0, 3800);
        }
        if (preg_match('/\A\/room ([1-9]\d{0,9})\z/', $text, $parts)) {
            if (isset($run['uuid'])) {
                return 'Сначала завершите текущую проверку командой /finish.';
            }
            $room = (int) $parts[1];
            $name = $inventory->room($room);
            $hash = hash('sha256', $message['mid']);
            $run = [
                'uuid' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hash, 0, 32), 4)),
                'room' => $room,
            ];
            return "Начата проверка: $name. Пришлите фото наклейки или введите инвентарный номер.";
        }
        if (!isset($run['uuid'])) {
            return 'Выберите кабинет. Команда /rooms покажет список.';
        }
        if ($text === '/finish') {
            $count = $inventory->report($run);
            $room = $inventory->room($run['room']);
            $run = [];
            return "Проверка завершена: $room. Отмечено активов: $count.";
        }
        if (preg_match('/\A\/found ([a-f0-9]{8})-(10|[1-9])\z/', $text, $parts)) {
            $asset = $run['matches'][(int) $parts[2] - 1] ?? null;
            if (!$asset || $parts[1] !== $run['choice']) {
                return 'Выбор устарел. Пришлите номер или фото ещё раз.';
            }
            $inventory->mark($run, $asset);
            unset($run['matches'], $run['choice']);
            return 'Отмечено в GLPI: ' . $asset['name'] . '. Пришлите следующую наклейку или /finish.';
        }
        if (str_starts_with($text, '/')) {
            return 'Команды доступны по /help. Для подтверждения отправьте /found с кодом из последнего списка.';
        }

        $photo = null;
        foreach ($message['attachments'] ?? [] as $attachment) {
            if (($attachment['type'] ?? '') === 'image') {
                $photo = $attachment['payload']['url'] ?? '';
                break;
            }
        }
        $codes = [$text];
        if ($photo !== null && $text === '') {
            try {
                $codes = Labels::read($this->max->photo($photo), $this->directory);
            } catch (\RuntimeException | \DomainException) {
                return 'Фото не удалось получить или прочитать. Пришлите его ещё раз либо введите номер.';
            }
        }
        unset($run['matches'], $run['choice']);
        if (!$codes || $codes === ['']) {
            return 'Номер не распознан. Сфотографируйте наклейку крупнее или введите номер вручную.';
        }

        $matches = [];
        foreach ($codes as $code) {
            foreach ($inventory->find($code, $run['room']) as $asset) {
                $matches[$asset['type'] . ':' . $asset['id']] = $asset;
            }
        }
        if (!$matches) {
            return 'В выбранном кабинете нет доступного актива с таким номером или штрихкодом.';
        }
        if (count($matches) > 10) {
            return 'Слишком много совпадений. Введите точный инвентарный номер.';
        }
        $run['matches'] = array_values($matches);
        $run['choice'] = substr(hash('sha256', $message['mid']), 0, 8);
        $lines = ['Выберите актив и отправьте команду рядом с ним.'];
        foreach ($run['matches'] as $index => $asset) {
            $number = $index + 1;
            $name = mb_substr($asset['name'], 0, 140);
            $serial = mb_substr($asset['number'], 0, 80);
            $lines[] = "/found {$run['choice']}-$number — {$asset['label']} $name, инв. $serial";
        }
        return implode("\n", $lines);
    }
}
