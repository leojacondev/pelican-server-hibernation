<?php

namespace LeoJacon\ServerHibernation\Providers;

use App\Enums\StepPosition;
use App\Enums\TabPosition;
use App\Filament\Admin\Resources\Servers\Pages\CreateServer;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Models\Server;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Wizard\Step;
use App\Events\ActivityLogged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use LeoJacon\ServerHibernation\Listeners\ClearAsleepOnPowerAction;
use Illuminate\Support\ServiceProvider;
use LeoJacon\ServerHibernation\Http\Controllers\WakerApiController;
use LeoJacon\ServerHibernation\Http\Middleware\AuthenticateWaker;
use LeoJacon\ServerHibernation\Models\HibernationSetting;
use LeoJacon\ServerHibernation\Models\ServerHibernation;
use Illuminate\Support\Facades\Route;

class ServerHibernationPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        CreateServer::registerCustomSteps(StepPosition::After,
            Step::make('hibernation')
                ->label(fn () => trans('server-hibernation::strings.hibernation'))
                ->icon('tabler-zzz')
                ->completedIcon('tabler-check')
                ->schema([self::settingsGroup()])
        );

        EditServer::registerCustomTabs(TabPosition::After,
            Tab::make('hibernation')
                ->label(fn () => trans('server-hibernation::strings.hibernation'))
                ->icon('tabler-zzz')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 3])->columnSpanFull()->schema([
                    self::settingsGroup()->columnSpan(['default' => 1, 'md' => 2]),
                    TextEntry::make('last_hibernated_at')
                        ->label(fn () => trans('server-hibernation::strings.last_hibernated_at'))
                        ->state(fn (?Server $record) => $record?->hibernation?->last_hibernated_at?->diffForHumans() // @phpstan-ignore property.notFound
                            ?? trans('server-hibernation::strings.never')),
                    ]),
                ])
        );
    }

    public function boot(): void
    {
        Server::resolveRelationUsing('hibernation', fn (Server $server) => $server->hasOne(ServerHibernation::class, 'server_id', 'id'));

        // any power action clears "asleep": a server started or stopped by someone is no longer the plugin's to wake
        Event::listen(ActivityLogged::class, [ClearAsleepOnPowerAction::class, 'handle']);

        // API for the node waker agents (per-node bearer token; see HibernationWaker). No session, no cookies.
        Route::prefix('/api/hibernation-waker')
            ->middleware(['throttle:240,1', AuthenticateWaker::class])
            ->group(function () {
                Route::get('/servers', [WakerApiController::class, 'servers'])->name('api.hibernation-waker.servers');
                Route::post('/servers/{uuid}/wake', [WakerApiController::class, 'wake'])
                    ->where('uuid', '[0-9a-f-]{36}')
                    ->middleware('throttle:30,1')
                    ->name('api.hibernation-waker.wake');
            });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('p:hibernation:check')->everyMinute()->withoutOverlapping(5)->runInBackground();
        });
    }

    /** The idle-minutes field, saved to the server's hibernation row (created on first save). */
    private static function settingsGroup(): Group
    {
        return Group::make()
            ->relationship('hibernation')
            ->schema([
                TextInput::make('idle_minutes')
                    ->label(fn () => trans('server-hibernation::strings.idle_minutes'))
                    ->helperText(fn () => trans('server-hibernation::strings.idle_minutes_help'))
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(10080)
                    ->suffix('min')
                    ->required()
                    ->default(fn () => (int) HibernationSetting::value('default_minutes')),
            ]);
    }
}
