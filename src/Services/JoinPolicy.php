<?php

namespace LeoJacon\ServerHibernation\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Who may wake a sleeping server: exactly who could join it. Mirrors the checks a Minecraft Java server makes on
 * login, read from the server's own files:
 *
 *   - online-mode=true (the default) and the account was not verified with Mojang     -> "not_verified"
 *   - banned-players.json: the player (UUID or name) is banned and the ban is active  -> "banned"
 *   - banned-ips.json:     the address is banned and the ban is active               -> "ip_banned"
 *   - white-list=true and the player (UUID or name) is in neither whitelist.json nor
 *     ops.json (ops get past the whitelist, as in Minecraft)                          -> "not_whitelisted"
 *
 * Bans win over ops and the whitelist, as in Minecraft. UUIDs are only compared when the waker verified the account;
 * otherwise names are. When server.properties cannot be read the answer is "unknown" and the server is not woken.
 */
class JoinPolicy
{
    private const MAX_FILE = 512 * 1024;

    /** Whether the server only accepts official accounts (online-mode, true unless set to false). Cached a minute. */
    public function onlineMode(Server $server): bool
    {
        return Cache::remember("server-hibernation.online-mode.$server->uuid", 60, function () use ($server) {
            try {
                $properties = app(DaemonFileRepository::class)->setServer($server)->getContent('server.properties', self::MAX_FILE);
            } catch (\Throwable) {
                return true;
            }

            return self::property($properties, 'online-mode') !== 'false';
        });
    }

    /** Null when the player may join, otherwise the reason. */
    public function reason(Server $server, string $player, ?string $ip, ?string $playerUuid = null, bool $verified = false): ?string
    {
        $files = app(DaemonFileRepository::class)->setServer($server);
        $read = function (string $file) use ($files): ?string {
            try {
                return $files->getContent($file, self::MAX_FILE);
            } catch (\Throwable) {
                return null;                          // missing file, or the daemon did not answer
            }
        };

        $properties = $read('server.properties');
        if ($properties === null) {
            return 'unknown';
        }

        return self::decide($player, $verified ? $playerUuid : null, $verified, $ip, $properties, [
            'banned-players.json' => $read('banned-players.json'),
            'banned-ips.json' => $read('banned-ips.json'),
            'whitelist.json' => $read('whitelist.json'),
            'ops.json' => $read('ops.json'),
        ]);
    }

    /**
     * The decision alone, from the files' contents (null for a file that does not exist).
     *
     * @param  array<string, string|null>  $files
     */
    public static function decide(string $player, ?string $playerUuid, bool $verified, ?string $ip, string $properties,
        array $files, ?Carbon $now = null): ?string
    {
        $now ??= now();

        if (self::property($properties, 'online-mode') !== 'false' && !$verified) {
            return 'not_verified';
        }

        foreach (self::entries($files['banned-players.json'] ?? null) as $ban) {
            if (self::samePlayer($ban, $player, $playerUuid) && self::active($ban, $now)) {
                return 'banned';
            }
        }

        if ($ip !== null) {
            foreach (self::entries($files['banned-ips.json'] ?? null) as $ban) {
                if ((string) ($ban['ip'] ?? '') === $ip && self::active($ban, $now)) {
                    return 'ip_banned';
                }
            }
        }

        if (self::property($properties, 'white-list') === 'true') {
            foreach (['whitelist.json', 'ops.json'] as $list) {
                foreach (self::entries($files[$list] ?? null) as $entry) {
                    if (self::samePlayer($entry, $player, $playerUuid)) {
                        return null;
                    }
                }
            }

            return 'not_whitelisted';
        }

        return null;
    }

    /** Same player: by UUID when we know the verified one and the entry has one, else by name. */
    private static function samePlayer(array $entry, string $player, ?string $playerUuid): bool
    {
        $entryUuid = strtolower(str_replace('-', '', (string) ($entry['uuid'] ?? '')));
        if ($playerUuid !== null && $entryUuid !== '') {
            return hash_equals($entryUuid, strtolower(str_replace('-', '', $playerUuid)));
        }

        return strcasecmp((string) ($entry['name'] ?? ''), $player) === 0;
    }

    /** @return array<int, array<string, mixed>> */
    private static function entries(?string $json): array
    {
        $data = $json === null ? null : json_decode($json, true);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /** A ban is active unless its "expires" date (Minecraft's "yyyy-MM-dd HH:mm:ss Z") has passed. */
    private static function active(array $ban, Carbon $now): bool
    {
        $expires = (string) ($ban['expires'] ?? 'forever');
        if ($expires === '' || strcasecmp($expires, 'forever') === 0) {
            return true;
        }

        try {
            return Carbon::createFromFormat('Y-m-d H:i:s O', $expires)->isAfter($now);
        } catch (\Throwable) {
            return true;                              // unreadable date: treat as banned
        }
    }

    private static function property(string $properties, string $key): ?string
    {
        return preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*(.*?)\s*$/mi', $properties, $m) ? strtolower($m[1]) : null;
    }
}
