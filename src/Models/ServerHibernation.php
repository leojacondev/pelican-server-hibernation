<?php

namespace LeoJacon\ServerHibernation\Models;

use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property int $idle_minutes
 * @property bool $asleep
 * @property \Carbon\Carbon|null $empty_since
 * @property \Carbon\Carbon|null $last_hibernated_at
 * @property-read Server $server
 */
class ServerHibernation extends Model
{
    protected $table = 'server_hibernation';

    protected $fillable = [
        'server_id',
        'idle_minutes',
        'asleep',
        'empty_since',
        'last_hibernated_at',
    ];

    protected $attributes = [
        'idle_minutes' => 0,
    ];

    protected function casts(): array
    {
        return [
            'idle_minutes' => 'integer',
            'asleep' => 'boolean',
            'empty_since' => 'datetime',
            'last_hibernated_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** Idle minutes that apply to a server: its own setting, or the plugin default when it never had one. */
    public static function idleMinutesFor(Server $server): int
    {
        /** @var self|null $settings */
        $settings = $server->hibernation; // @phpstan-ignore property.notFound

        return $settings ? $settings->idle_minutes : (int) HibernationSetting::value('default_minutes');
    }
}
