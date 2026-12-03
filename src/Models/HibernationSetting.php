<?php

namespace LeoJacon\ServerHibernation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Global hibernation settings, kept in the database so the settings page and the API (for wakers) share them.
 *
 * @property string $key
 * @property string|null $value
 */
class HibernationSetting extends Model
{
    protected $table = 'hibernation_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    private const CACHE_KEY = 'server-hibernation.settings';

    /** @return array<string, int|string> */
    public static function defaults(): array
    {
        return [
            'default_minutes' => (int) config('server-hibernation.default_minutes', 0),
            'minimum_uptime_minutes' => (int) config('server-hibernation.minimum_uptime_minutes', 5),
            'kill_after_seconds' => (int) config('server-hibernation.kill_after_seconds', 90),
            // shown in the game's server list by a waker while the server sleeps / starts (Minecraft § codes allowed)
            'motd_sleeping' => "§7Server sleeping\n§6Join to wake it up",
            'motd_starting' => "§6Server starting...\n§7Please wait a few seconds",
            // shown to a player who tried to join while the server sleeps
            'kick_starting' => "The server is starting.\n\nJoin again in about :seconds seconds.",
            // shown to a player who may not join the server (banned, IP banned, not on the whitelist): never says why
            'kick_not_allowed' => 'You cannot join this server.',
        ];
    }

    /** @return array<string, int|string> */
    public static function all_settings(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, 60, fn () => static::query()->pluck('value', 'key')->all());
        $settings = static::defaults();
        foreach ($settings as $key => $default) {
            if (array_key_exists($key, $stored) && $stored[$key] !== null) {
                $settings[$key] = is_int($default) ? (int) $stored[$key] : (string) $stored[$key];
            }
        }

        return $settings;
    }

    public static function value(string $key): int|string|null
    {
        return static::all_settings()[$key] ?? null;
    }

    /** @param array<string, mixed> $values */
    public static function store(array $values): void
    {
        foreach (array_intersect_key($values, static::defaults()) as $key => $value) {
            static::query()->updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        }
        Cache::forget(self::CACHE_KEY);
    }
}
