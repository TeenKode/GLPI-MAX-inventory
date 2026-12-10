# GLPI Inventory 0.9.3

GLPI 12 / Fields 1.25.1. Unified web scanner + MAX polling worker; installation directory remains `mobilescan`. The former `maxinventory` plugin is deactivated and backed up. No uninstall or database-table removal. Existing MAX config, cursor and service are preserved. A systemd override points the existing service to the merged worker. The installer copies the old encrypted config into the new secured context without removing the old copy.

Before upgrading, migrate Mobile Scan labels into Fields (`inv`, `invnamefield`, `invbarcodefield`). Back up the database and flush any unsent browser offline inventory queue. Run `bash install.sh` from the unpacked archive as root. Default GLPI root `/opt/glpi`, DB `glpi_db`. The scanner remains at `/plugins/mobilescan/front/scan.php`; MAX configuration is at `/plugins/mobilescan/front/config.php`. See `mobilescan/README.ru.md` and `mobilescan/README.MAX.md`.

After installing, verify the plugin, scanner, MAX login and an inventory update from both interfaces. For a previously running MAX bot check `journalctl -u glpi-max-inventory -n 60`.

## 0.8.0

В MAX раздельные режимы поиска, заполнения реквизитов и инвентаризации. Поиск включает поля Fields, выбор кабинета и типа, распознавание фото. Редактор использует один снимок для выбора значений нескольких полей; запись только после подтверждения. Завершение инвентаризации требует подтверждения.

## 0.8.1

Контекстный поиск, сохранение фильтров и отдельные кнопки возврата и перелистывания списков в MAX.

## 0.8.2

Адаптация всех кнопок MAX к узкому экрану: длинные действия на отдельной строке, компактная навигация, раздельные кнопки фото и OCR, расшифровка длинных названий в тексте сообщения.

## 0.8.3

OCR в MAX и веб-сканере по умолчанию сохраняет только реквизиты. Фотография прикрепляется по отдельному выбору. MAX использует tmpfs; ссылки на снимки удаляются через 10 минут. Совпадающие SHA256 сохранённых JPEG одной карточки переиспользуют существующий документ независимо от пользователя и категории. Старые документы не удаляются автоматически. Различные перекодировки одного снимка могут иметь разные SHA256.

## 0.8.4

После сохранения распознанных реквизитов MAX задаёт отдельный вопрос о прикреплении фотографии. При отказе ссылка удаляется; при согласии используется уже отправленная наклейка. Даже если реквизиты не изменились, можно завершить заполнение и ответить на вопрос.

## 0.9.0

Серверное OCR MAX: независимые проходы 0°, 90°, 180° и 270°, резервные наклонные повороты, TSV-оценка уверенности, приоритет подписанных номеров, сохранение букв и ведущих нулей. Проверка GD и языков при запуске. Синтетические тесты реального Tesseract; ручное подтверждение и политика хранения фото без изменений.

## 0.9.1

MAX OCR: поиск области параллельных полос, текст над/под штрихкодом в обеих ориентациях, увеличение фрагмента, нормализация освещения и адаптивная бинаризация Sauvola/Adaptive Otsu. Штрихкод по-прежнему декодируется ZBar; OCR не угадывает его значение. Универсальные проходы остаются запасным вариантом. Снимок школы не включён в репозиторий.

## 0.9.2

Соединения GLPI 12 доступны в карточках, редакторе и после сохранения. Чтение прямых и обратных связей, поиск, страницы и возврат. Рабочее место: компьютер и непосредственно связанное имущество, при нескольких компьютерах выбор хозяина, обработка без повторов в текущем состоянии бота. Права GLPI сохраняются, связи не изменяются. Для дополнительных полей периферии требуется включить тип в контейнер Fields `inv`.

## 0.9.3

MAX: анимация этапов OCR с кнопкой отмены, прерывание ZBar/Tesseract и скачивания, сохранение исходного черновика, очередь обновлений с записью до подтверждения маркера. Отмена работает для своей активной фотографии; посторонние сообщения остаются в очереди. Обновление примерно раз в 1,8 секунды, зависит от связи с MAX. Без новых системных пакетов (PHP proc_open).
