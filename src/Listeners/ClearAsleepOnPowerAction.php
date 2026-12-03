<?php

namespace LeoJacon\ServerHibernation\Listeners;

use App\Events\ActivityLogged;
use App\Models\Server;
use LeoJacon\ServerHibernation\Models\ServerHibernation;

/**
 * Any power action on a server (from the panel, the API or a waker) means someone decided its state, so it is no
 * longer "asleep": started servers run normally, and servers stopped by hand stay off instead of being woken by the
 * next player. The plugin marks a server asleep again right after its own stop (see HibernateIdleServersCommand).
 */
class ClearAsleepOnPowerAction
{
    private const EVENTS = ['server:power.start', 'server:power.restart', 'server:power.stop', 'server:power.kill'];

    public function handle(ActivityLogged $event): void
    {
        if (!in_array($event->model->event, self::EVENTS, true)) {
            return;
        }

        $serverIds = $event->model->subjects()
            ->where('subject_type', (new Server())->getMorphClass())
            ->pluck('subject_id');

        if ($serverIds->isNotEmpty()) {
            ServerHibernation::query()->whereIn('server_id', $serverIds)->where('asleep', true)->update(['asleep' => false]);
        }
    }
}
