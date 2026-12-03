<?php

namespace LeoJacon\ServerHibernation\Models;

use App\Models\Node;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * The waker agent of a node: the process on the node that answers a sleeping server's port and asks the panel to
 * start it when a player joins. It authenticates with a per-node token; only the token's hash is stored.
 *
 * @property int $id
 * @property int $node_id
 * @property string $token_hash
 * @property \Carbon\Carbon|null $last_seen_at
 * @property string|null $last_ip
 * @property string|null $version
 * @property-read Node $node
 */
class HibernationWaker extends Model
{
    protected $table = 'hibernation_wakers';

    protected $fillable = ['node_id', 'token_hash', 'last_seen_at', 'last_ip', 'version'];

    protected $hidden = ['token_hash'];

    public const TOKEN_PREFIX = 'phw_';

    /** A waker that reported in within this many seconds is shown as online. */
    public const ONLINE_SECONDS = 30;

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }

    /**
     * Issues a new token for a node, revoking the previous one. Returns the plain token, which is never stored.
     * Format: phw_<node id>.<64 random characters>
     */
    public static function issueToken(Node $node): string
    {
        $secret = Str::random(64);
        $token = self::TOKEN_PREFIX . $node->id . '.' . $secret;

        static::query()->updateOrCreate(
            ['node_id' => $node->id],
            ['token_hash' => hash('sha256', $token), 'last_seen_at' => null, 'last_ip' => null, 'version' => null],
        );

        return $token;
    }

    /** The waker a token belongs to, or null. Constant-time comparison of the hash. */
    public static function findByToken(string $token): ?self
    {
        if (!preg_match('/^' . self::TOKEN_PREFIX . '(\d{1,10})\.[A-Za-z0-9]{64}$/', $token, $m)) {
            return null;
        }

        /** @var self|null $waker */
        $waker = static::query()->where('node_id', (int) $m[1])->first();
        if (!$waker || !hash_equals($waker->token_hash, hash('sha256', $token))) {
            return null;
        }

        return $waker;
    }
}
