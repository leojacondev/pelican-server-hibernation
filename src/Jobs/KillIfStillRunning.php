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

/** Runs a while after the hibernation stop: if the server ignored "stop", saves the world and kills it. */
class KillIfStillRunning implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Server $server) {}

    public function handle(DaemonServerRepository $daemon): void
    {
        $daemon->setServer($this->server);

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
    }
}
