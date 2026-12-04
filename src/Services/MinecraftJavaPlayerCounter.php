<?php

namespace LeoJacon\ServerHibernation\Services;

use App\Models\Server;
use xPaw\MinecraftPing;
use xPaw\MinecraftPingException;

/**
 * Counts players on a Minecraft Java server with the Server List Ping, the same request the game's server list makes.
 * Works with any Java server (Vanilla, Paper, Fabric, Forge, modpacks) without plugins or RCON.
 *
 * The protocol itself is handled by xpaw/php-minecraft-query (a composer package of this plugin, also used by the
 * official Player Counter plugin), with a short timeout: the server software is controlled by the server's user.
 */
class MinecraftJavaPlayerCounter
{
    /** Eggs that declare one of these features are treated as Minecraft Java. */
    public const FEATURES = ['srv-minecraft', 'eula'];

    public static function supports(Server $server): bool
    {
        $features = $server->egg->inherit_features ?? [];

        return count(array_intersect(self::FEATURES, $features)) > 0;
    }

    /** Players online, or null when the server did not answer (still starting, crashed, wrong port). */
    public function count(Server $server, float $timeout = 2.0): ?int
    {
        $allocation = $server->allocation;
        if (!$allocation) {
            return null;
        }

        // an allocation on every address (0.0.0.0 / ::) is reached at the node, not at the panel's own loopback:
        // its alias when it has one, else the node's address
        $host = in_array($allocation->ip, ['0.0.0.0', '::'], true)
            ? ($allocation->ip_alias ?: $server->node->fqdn)
            : $allocation->ip;
        $ping = null;

        try {
            // no SRV lookup: the allocation already is the exact address and port
            $ping = new MinecraftPing($host, (int) $allocation->port, $timeout, false);
            $status = $ping->Query();
        } catch (MinecraftPingException|\Throwable) {
            return null;
        } finally {
            $ping?->Close();
        }

        return is_array($status) && isset($status['players']['online']) ? (int) $status['players']['online'] : null;
    }
}
