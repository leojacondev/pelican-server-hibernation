<?php

namespace LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationNodes;

use App\Models\Node;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationNodes\Pages\ManageHibernationNodes;
use LeoJacon\ServerHibernation\Models\HibernationWaker;

/** The waker agent of each node: whether it is online, and the command to deploy it with a fresh token. */
class HibernationNodeResource extends Resource
{
    protected static ?string $model = Node::class;

    protected static ?string $slug = 'hibernation/nodes';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-alarm';

    protected static ?int $navigationSort = 3;

    /** The pinned waker image (repository:tag@sha256:digest) from config/server-hibernation.php. */
    public static function wakerImage(): string
    {
        return (string) config('server-hibernation.waker_image');
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('server-hibernation::strings.hibernation');
    }

    public static function getNavigationLabel(): string
    {
        return trans('server-hibernation::strings.wakers');
    }

    public static function getModelLabel(): string
    {
        return trans('server-hibernation::strings.waker');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('server-hibernation::strings.wakers');
    }

    public static function canAccess(): bool
    {
        return (bool) user()?->isRootAdmin();
    }

    private static function waker(Node $node): ?HibernationWaker
    {
        return HibernationWaker::query()->where('node_id', $node->id)->first();
    }

    public static function deployCommand(string $token): string
    {
        $panel = rtrim((string) config('app.url'), '/');
        $image = self::wakerImage();

        // the token goes to a root-only file, not the command line (keeps it out of `docker inspect` and shell history)
        return <<<CMD
            sudo install -d -m 700 /etc/pelican-hibernation-waker
            printf 'PANEL_URL=%s\\nWAKER_TOKEN=%s\\n' '{$panel}' '{$token}' | sudo tee /etc/pelican-hibernation-waker/env >/dev/null
            sudo chmod 600 /etc/pelican-hibernation-waker/env
            sudo docker run -d --name pelican-hibernation-waker --restart unless-stopped \\
              --network host --cap-drop ALL --cap-add NET_ADMIN \\
              --security-opt no-new-privileges --read-only --tmpfs /run --tmpfs /tmp \\
              --env-file /etc/pelican-hibernation-waker/env \\
              -v pelican-hibernation-waker:/data \\
              {$image}
            CMD;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(trans('admin/node.table.name')),
                TextColumn::make('fqdn')->label(trans('admin/node.table.address')),
                TextColumn::make('waker_status')
                    ->label(trans('server-hibernation::strings.waker_status'))
                    ->badge()
                    ->state(fn (Node $node) => match (true) {
                        !self::waker($node) => trans('server-hibernation::strings.waker_not_deployed'),
                        self::waker($node)->isOnline() => trans('server-hibernation::strings.waker_online'),
                        default => trans('server-hibernation::strings.waker_offline'),
                    })
                    ->color(fn (Node $node) => match (true) {
                        !self::waker($node) => 'gray',
                        self::waker($node)->isOnline() => 'success',
                        default => 'danger',
                    }),
                TextColumn::make('waker_seen')
                    ->label(trans('server-hibernation::strings.waker_last_seen'))
                    ->state(fn (Node $node) => self::waker($node)?->last_seen_at?->diffForHumans() ?? '-'),
                TextColumn::make('waker_version')
                    ->label(trans('server-hibernation::strings.waker_version'))
                    ->state(fn (Node $node) => self::waker($node)?->version ?? '-'),
            ])
            ->recordActions([
                Action::make('deploy')
                    ->label(trans('server-hibernation::strings.waker_deploy'))
                    ->icon('tabler-terminal-2')
                    ->requiresConfirmation()
                    ->modalDescription(trans('server-hibernation::strings.waker_deploy_confirm'))
                    ->action(function (Node $node, Action $action) {
                        $token = HibernationWaker::issueToken($node);
                        $action->getLivewire()->replaceMountedAction('showCommand', ['command' => self::deployCommand($token)]); // @phpstan-ignore method.notFound
                    }),
                Action::make('revoke')
                    ->label(trans('server-hibernation::strings.waker_revoke'))
                    ->icon('tabler-key-off')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Node $node) => self::waker($node) !== null)
                    ->action(function (Node $node) {
                        HibernationWaker::query()->where('node_id', $node->id)->delete();
                        Notification::make()->title(trans('server-hibernation::strings.waker_revoked'))->success()->send();
                    }),
            ])
            ->emptyStateIcon('tabler-alarm')
            ->emptyStateHeading(trans('admin/node.no_nodes'));
    }

    /** The modal that shows the deploy command once; the token is never shown again. */
    public static function showCommandAction(): Action
    {
        return Action::make('showCommand')
            ->modalHeading(trans('server-hibernation::strings.waker_command_title'))
            ->modalDescription(trans('server-hibernation::strings.waker_command_help'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(trans('server-hibernation::strings.close'))
            ->fillForm(fn (array $arguments) => ['command' => $arguments['command'] ?? ''])
            ->schema([
                Textarea::make('command')->hiddenLabel()->rows(12)->autosize()->readOnly()->extraInputAttributes(['class' => 'font-mono text-sm']),
                TextEntry::make('firewall')->hiddenLabel()->state(trans('server-hibernation::strings.waker_firewall_help')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHibernationNodes::route('/'),
        ];
    }
}
