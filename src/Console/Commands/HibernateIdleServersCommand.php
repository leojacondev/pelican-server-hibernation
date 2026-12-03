<?php

namespace LeoJacon\ServerHibernation\Console\Commands;

use App\Enums\ContainerStatus;
use App\Facades\Activity;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Console\Command;
use LeoJacon\ServerHibernation\Jobs\KillIfStillRunning;
use LeoJacon\ServerHibernation\Models\HibernationSetting;
use LeoJacon\ServerHibernation\Models\ServerHibernation;
use LeoJacon\ServerHibernation\Services\MinecraftJavaPlayerCounter;

/**
 * Runs every minute (scheduled by the plugin provider). For each server with hibernation on, counts the players and
 * stops the server once it has been empty for its idle minutes.
 */
class HibernateIdleServersCommand extends Command
{
    protected $signature = 'p:hibernation:check {--dry-run : Only report what would be stopped}';

    protected $description = 'Stops servers that have been empty longer than their hibernation time.';

    public function handle(DaemonServerRepository $daemon, MinecraftJavaPlayerCounter $counter): int
    {
        $minimumUptime = (int) HibernationSetting::value('minimum_uptime_minutes') * 60;
        $killAfter = (int) HibernationSetting::value('kill_after_seconds');

        $servers = Server::query()
            ->with(['egg', 'allocation', 'node', 'hibernation'])
            ->whereNull('status')                        // not installing, suspended or restoring
            ->get()
            ->filter(fn (Server $server) => ServerHibernation::idleMinutesFor($server) > 0)
            ->filter(fn (Server $server) => MinecraftJavaPlayerCounter::supports($server));

        foreach ($servers as $server) {
            try {
                $this->check($server, $daemon, $counter, $minimumUptime, $killAfter);
            } catch (\Throwable $exception) {
                report($exception);
                $this->warn("$server->name: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function check(Server $server, DaemonServerRepository $daemon, MinecraftJavaPlayerCounter $counter, int $minimumUptime, int $killAfter): void
    {
        if ($server->node->isUnderMaintenance() || $server->transfer) {
            return;
        }

        /** @var ServerHibernation $settings */
        $settings = $server->hibernation()->firstOrCreate([], ['idle_minutes' => ServerHibernation::idleMinutesFor($server)]); // @phpstan-ignore method.notFound

        $details = $daemon->setServer($server)->getDetails(2);
        $running = ($details['state'] ?? null) === ContainerStatus::Running->value;
        $uptime = (int) (($details['utilization']['uptime'] ?? 0) / 1000);

        $players = $running ? $counter->count($server) : null;

        // not running, still booting (no answer yet), or somebody is playing: the empty clock does not run
        if (!$running || $players === null || $players > 0) {
            if ($settings->empty_since) {
                $settings->update(['empty_since' => null]);
            }

            return;
        }

        if (!$settings->empty_since) {
            $settings->update(['empty_since' => now()]);
            $this->line("$server->name: empty, hibernates in {$settings->idle_minutes} min");

            return;
        }

        $emptyFor = (int) $settings->empty_since->diffInSeconds(now(), true);
        if ($emptyFor < $settings->idle_minutes * 60 || $uptime < $minimumUptime) {
            return;
        }

        if ($this->option('dry-run')) {
            $this->info("$server->name: would hibernate (empty for " . intdiv($emptyFor, 60) . ' min)');

            return;
        }

        // the stop is logged (and clears "asleep" like any power action); only then is the server marked asleep
        $daemon->power('stop');
        $settings->update(['asleep' => true, 'empty_since' => null, 'last_hibernated_at' => now()]);

        Activity::event('server:hibernation.sleep')
            ->subject($server)
            ->property(['idle_minutes' => $settings->idle_minutes])
            ->log();

        if ($killAfter > 0) {
            KillIfStillRunning::dispatch($server)->delay(now()->addSeconds($killAfter));
        }

        $this->info("$server->name: hibernated after " . intdiv($emptyFor, 60) . ' min empty');
    }
}
