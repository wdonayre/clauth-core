<?php
declare(strict_types=1);

namespace CLBrain\Laravel;

use Illuminate\Database\DatabaseManager;

/**
 * Settings sent by the CLBrain Platform tab (0.3.0 setup call), kept in `clbrain_settings` on the
 * outbox's connection, so installing an app for an organization needs no .env change or release.
 *
 * Stored as one row `brains`: { "<brain slug>": {url, source, secret, accounts: [...], enabled, at} }.
 * apply() lays them over the config from .env:
 * - one stored brain and no `brains` in config (a one-brain app like Commy): `url` becomes
 *   `<server>/v1/orgs/<slug>/events`, with its `secret`, `source`, `enabled`, and `accounts` lists
 *   which of the app's own accounts feed it (the app reads them with Brain::accounts());
 * - otherwise (a several-brains app like Xpenses): each brain joins config `brains`, and each
 *   account id maps to it in `orgs`. A brain switched off is left out.
 * Values in .env win where both set the same brain, so a hand-set app keeps working as before.
 */
final class Settings
{
    public const TABLE = 'clbrain_settings';

    /** @return array<string, array{url:string,source:string,secret:string,accounts:list<string>,enabled:bool,at?:string}> */
    public static function load(DatabaseManager $db, ?string $connection): array
    {
        try {
            $raw = $db->connection($connection)->table(self::TABLE)->where('key', 'brains')->value('value');
        } catch (\Throwable) {
            return []; // no table yet (migrations not run) or no database: use .env only
        }
        $v = $raw ? json_decode((string) $raw, true) : null;

        return is_array($v) ? $v : [];
    }

    /** Saves one brain's settings (from CLBrain\Setup::settings()). */
    public static function store(DatabaseManager $db, ?string $connection, array $s): void
    {
        $all = self::load($db, $connection);
        $all[$s['brain']] = ['url' => $s['url'], 'source' => $s['source'], 'secret' => $s['secret'], 'accounts' => $s['accounts'], 'enabled' => $s['enabled'], 'at' => gmdate('c')];
        $db->connection($connection)->table(self::TABLE)->updateOrInsert(['key' => 'brains'], ['value' => json_encode($all, JSON_UNESCAPED_SLASHES), 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    public static function apply(array $config, array $stored): array
    {
        if (!$stored) {
            return $config;
        }
        $config['setup_brains'] = array_keys($stored);
        if (empty($config['brains']) && count($stored) === 1) {
            $slug = (string) array_key_first($stored);
            $s = $stored[$slug];
            // .env wins when it already names a brain with a secret.
            if (trim((string) ($config['url'] ?? '')) === '' || trim((string) ($config['secret'] ?? '')) === '') {
                $config['url'] = rtrim($s['url'], '/') . "/v1/orgs/{$slug}/events";
                $config['secret'] = $s['secret'];
                $config['source'] = $s['source'] ?: ($config['source'] ?? '');
                $config['enabled'] = (bool) $s['enabled'];
            }
            $config['accounts'] = $s['accounts'] ?? [];

            return $config;
        }
        foreach ($stored as $slug => $s) {
            if (!($s['enabled'] ?? true) || isset($config['brains'][$slug]['secret']) && $config['brains'][$slug]['secret'] !== '') {
                continue;
            }
            $config['brains'][$slug] = ['secret' => $s['secret'], 'source' => $s['source']];
            foreach ($s['accounts'] ?? [] as $acct) {
                $config['orgs'][(string) $acct] ??= $slug;
            }
            if (trim((string) ($config['url'] ?? '')) === '') {
                $config['url'] = rtrim($s['url'], '/');
            }
        }

        return $config;
    }
}
