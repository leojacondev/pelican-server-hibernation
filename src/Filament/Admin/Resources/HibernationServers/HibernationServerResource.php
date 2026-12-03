<?php

namespace LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationServers;

use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Enums\ContainerStatus;
use App\Models\Server;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationServers\Pages\ManageHibernationServers;
use LeoJacon\ServerHibernation\Models\ServerHibernation;
use LeoJacon\ServerHibernation\Services\MinecraftJavaPlayerCounter;

/** Every Minecraft Java server, with its idle minutes editable in place and when it last hibernated. */
class HibernationServerResource extends Resource
{
    protected static ?string $model = Server::class;

    protected static ?string $slug = 'hibernation/servers';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-zzz';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return trans('server-hibernation::strings.hibernation');
    }

    public static function getNavigationLabel(): string
    {
        return trans('server-hibernation::strings.servers');
    }

    public static function getModelLabel(): string
    {
        return trans('server-hibernation::strings.server');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('server-hibernation::strings.servers');
    }

    public static function canAccess(): bool
    {
        return (bool) user()?->isRootAdmin();
    }

    public static function getEloquentQuery(): Builder
    {
        $features = MinecraftJavaPlayerCounter::FEATURES;

        return parent::getEloquentQuery()
            ->with(['egg', 'hibernation'])
            ->where(function (Builder $query) use ($features) {
                foreach ($features as $feature) {
                    $query->orWhereHas('egg', fn (Builder $egg) => $egg->whereJsonContains('features', $feature));
                }
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(trans('server-hibernation::strings.server'))
                    ->searchable()
                    ->url(fn (Server $server) => user()?->can('update', $server) ? EditServer::getUrl(['record' => $server]) : null),
                TextColumn::make('egg.name')
                    ->label('Egg'),
                TextColumn::make('hibernation_state')
                    ->label(trans('server-hibernation::strings.state'))
                    ->badge()
                    ->state(fn (Server $server) => self::state($server))
                    ->formatStateUsing(fn (string $state) => trans("server-hibernation::strings.state_$state"))
                    ->color(fn (string $state) => match ($state) {
                        'asleep' => 'info',
                        'running' => 'success',
                        default => 'gray',
                    }),
                TextInputColumn::make('idle_minutes')
                    ->label(trans('server-hibernation::strings.idle_minutes'))
                    ->type('number')
                    ->rules(['required', 'integer', 'min:0', 'max:10080'])
                    ->getStateUsing(fn (Server $server) => ServerHibernation::idleMinutesFor($server))
                    ->updateStateUsing(function (Server $server, $state) {
                        $server->hibernation()->updateOrCreate([], ['idle_minutes' => (int) $state]); // @phpstan-ignore method.notFound
                    }),
                TextColumn::make('hibernation.empty_since')
                    ->label(trans('server-hibernation::strings.empty_since'))
                    ->since()
                    ->placeholder('-'),
                TextColumn::make('hibernation.last_hibernated_at')
                    ->label(trans('server-hibernation::strings.last_hibernated_at'))
                    ->since()
                    ->placeholder(trans('server-hibernation::strings.never')),
            ])
            ->emptyStateIcon('tabler-zzz')
            ->emptyStateDescription(trans('server-hibernation::strings.no_servers_help'))
            ->emptyStateHeading(trans('server-hibernation::strings.no_servers'));
    }

    /** asleep (put to sleep by the plugin, wakes when a player joins), running, or off (stopped by hand or crashed) */
    public static function state(Server $server): string
    {
        if ($server->hibernation?->asleep) { // @phpstan-ignore property.notFound
            return 'asleep';
        }

        return in_array($server->retrieveStatus(), [ContainerStatus::Running, ContainerStatus::Starting], true) ? 'running' : 'off';
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHibernationServers::route('/'),
        ];
    }
}
