<?php

namespace LeoJacon\ServerHibernation\Jobs;

use App\Enums\ContainerStatus;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LeoJacon\ServerHibernation\Models\ServerHibernation;

/** Runs a while after the hibernation stop: if the server ignored "stop", saves the world and kills it. */
class KillIfStillRunning implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Server $server) {}

    public function handle(DaemonServerRepository $daemon): void
    {
        $daemon->setServer($this->server);

        // started (or stopped) by someone since the hibernation stop: not ours to kill any more
        if (!ServerHibernation::query()->where('server_id', $this->server->id)->value('asleep')) {
            return;
        }

        $state = $daemon->getState();
        if (!in_array($state, [ContainerStatus::Running, ContainerStatus::Stopping], true)) {
            return;
        }

        // the stop did not go through: flush the world to disk before forcing it
        try {
            $this->server->send('save-all flush');
            sleep(10);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $daemon->power('kill');

        // the kill is logged as a power action, which clears "asleep": this was still the plugin's own hibernation
        ServerHibernation::query()->where('server_id', $this->server->id)->update(['asleep' => true]);
    }
}
