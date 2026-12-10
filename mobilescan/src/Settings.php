<?php

namespace GlpiPlugin\Maxinventory;

use Config;
use GLPIKey;
use InvalidArgumentException;

final class Settings
{
    private const CONTEXT = 'plugin:mobilescan';
    private const LEGACY_CONTEXT = 'plugin:maxinventory';
    private const NAME = 'settings';

    public static function revision(): ?string
    {
        return Config::getConfigurationValue(self::CONTEXT, self::NAME)
            ?? Config::getConfigurationValue(self::LEGACY_CONTEXT, self::NAME);
    }

    public static function load(?string $revision): ?array
    {
        if ($revision === null) {
            return null;
        }

        $value = (new GLPIKey())->decrypt($revision);
        return json_decode($value ?? '', true, 32, JSON_THROW_ON_ERROR);
    }

    public static function save(string $token, array $accounts, ?array $preferences = null): void
    {
        $settings = self::load(self::revision()) ?? [];
        $settings['token'] = $token;
        $settings['accounts'] = $accounts;
        if ($preferences !== null) {
            $settings = array_replace($settings, $preferences);
        }
        if (!(new GLPIKey())->isConfigSecured(self::CONTEXT, self::NAME)) {
            throw new \RuntimeException('GLPI Inventory secured settings hook is unavailable');
        }
        Config::setConfigurationValues(self::CONTEXT, [
            self::NAME => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
    }

    public static function parseAccounts(string $input): array
    {
        $accounts = [];
        foreach (preg_split('/\R/', $input) as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/\A([1-9]\d{0,18})\h+([1-9]\d{0,9})\h+([1-9]\d{0,9})\h+(0|[1-9]\d{0,9})\z/', $line, $parts)
                || isset($accounts[$parts[1]])
            ) {
                throw new InvalidArgumentException(sprintf('Некорректная или повторная привязка в строке %d.', $index + 1));
            }
            $accounts[$parts[1]] = [
                'glpi_user' => (int) $parts[2],
                'profile' => (int) $parts[3],
                'entity' => (int) $parts[4],
            ];
        }
        return $accounts;
    }
}
