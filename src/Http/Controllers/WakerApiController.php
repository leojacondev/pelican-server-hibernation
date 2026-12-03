<?php

namespace LeoJacon\ServerHibernation\Http\Controllers;

use App\Enums\ContainerStatus;
use App\Facades\Activity;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use LeoJacon\ServerHibernation\Models\HibernationSetting;
use LeoJacon\ServerHibernation\Models\HibernationWaker;
use LeoJacon\ServerHibernation\Models\ServerHibernation;
use LeoJacon\ServerHibernation\Services\JoinPolicy;
use LeoJacon\ServerHibernation\Services\MinecraftJavaPlayerCounter;

/**
 * The API a node's waker agent uses. A waker only sees the servers of its own node that have hibernation on, and
 * can only ask for one of them to be started. Whether the player may wake it is decided here, with the same rules the
 * server applies on login (bans, IP bans, whitelist; see JoinPolicy), so the waker never receives player lists.
 */
class WakerApiController extends Controller
{
    /** Seconds before the same server can be woken again. */
    private const WAKE_COOLDOWN = 30;

    /** GET /api/hibernation-waker/servers */
    public function servers(Request $request): JsonResponse
    {
        $waker = $this->waker($request);
        $settings = HibernationSetting::all_settings();

        $servers = $this->hibernatingServers($waker)->map(fn (Server $server) => [
            'uuid' => $server->uuid,
            'name' => $server->name,
            'ip' => $server->allocation?->ip,
            'port' => $server->allocation?->port,
            'state' => $server->retrieveStatus()->value,
            'online_mode' => app(JoinPolicy::class)->onlineMode($server),
            // only the plugin's own hibernation counts: a server stopped by hand (or crashed) is not woken
            'asleep' => (bool) $server->hibernation?->asleep, // @phpstan-ignore property.notFound
        ])->values();

        return new JsonResponse([
            'messages' => [
                'motd_sleeping' => $settings['motd_sleeping'],
                'motd_starting' => $settings['motd_starting'],
                'kick_starting' => $settings['kick_starting'],
                'kick_not_allowed' => $settings['kick_not_allowed'],
            ],
            'servers' => $servers,
        ]);
    }

    /**
     * POST /api/hibernation-waker/servers/{uuid}/wake
     * body: {"player": "Name", "ip": "1.2.3.4", "player_uuid": "…", "verified": true}
     * verified: the waker confirmed name and UUID with Mojang (required by online-mode servers).
     */
    public function wake(Request $request, string $uuid): JsonResponse
    {
        $waker = $this->waker($request);
        $data = $request->validate([
            'player' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,16}$/'],
            'ip' => ['nullable', 'ip'],
            'player_uuid' => ['nullable', 'uuid'],
            'verified' => ['sometimes', 'boolean'],
        ]);

        /** @var Server|null $server */
        $server = $this->hibernatingServers($waker)->first(fn (Server $server) => hash_equals($server->uuid, $uuid));
        if (!$server) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        $daemon = app(DaemonServerRepository::class)->setServer($server);
        if (!$server->hibernation?->asleep || $daemon->getState() !== ContainerStatus::Offline) { // @phpstan-ignore property.notFound
            return new JsonResponse(['result' => 'not_sleeping']);
        }

        $reason = app(JoinPolicy::class)->reason($server, $data['player'], $data['ip'] ?? null,
            $data['player_uuid'] ?? null, (bool) ($data['verified'] ?? false));
        if ($reason !== null) {
            // logged once per server and player every 10 minutes, so knocking cannot flood the activity log
            if (Cache::add('server-hibernation.denied.' . $server->uuid . '.' . strtolower($data['player']), true, 600)) {
                Activity::event('server:hibernation.wake-denied')->subject($server)
                    ->property(['player' => $data['player'], 'ip' => $data['ip'] ?? null, 'reason' => $reason])->log();
            }

            return new JsonResponse(['result' => 'denied']);
        }

        // one start per server per cooldown, however many players knock at once
        if (!Cache::add("server-hibernation.wake.$server->uuid", true, self::WAKE_COOLDOWN)) {
            return new JsonResponse(['result' => 'starting']);
        }

        $daemon->power('start');
        Activity::event('server:hibernation.wake')->subject($server)
            ->property(['player' => $data['player'], 'player_uuid' => $data['player_uuid'] ?? null, 'ip' => $data['ip'] ?? null])->log();

        return new JsonResponse(['result' => 'starting']);
    }

    private function waker(Request $request): HibernationWaker
    {
        /** @var HibernationWaker $waker */
        $waker = $request->attributes->get('hibernation_waker');

        return $waker;
    }

    /** @return \Illuminate\Support\Collection<int, Server> */
    private function hibernatingServers(HibernationWaker $waker)
    {
        return Server::query()
            ->where('node_id', $waker->node_id)
            ->whereNull('status')
            ->with(['egg', 'allocation', 'hibernation', 'node'])
            ->get()
            ->filter(fn (Server $server) => MinecraftJavaPlayerCounter::supports($server)
                && ServerHibernation::idleMinutesFor($server) > 0
                && $server->allocation !== null);
    }
}
