<?php

namespace LeoJacon\ServerHibernation\Filament\Admin\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use LeoJacon\ServerHibernation\Models\HibernationSetting;

/**
 * @property Schema $form
 */
class HibernationSettings extends Page
{
    use InteractsWithFormActions;
    use InteractsWithForms;

    protected static ?string $slug = 'hibernation/settings';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-settings';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.server.pages.server-form-page';

    /** @var array<mixed>|null */
    public ?array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return trans('server-hibernation::strings.hibernation');
    }

    public static function getNavigationLabel(): string
    {
        return trans('server-hibernation::strings.settings');
    }

    public function getTitle(): string
    {
        return trans('server-hibernation::strings.settings_title');
    }

    public static function canAccess(): bool
    {
        return (bool) user()?->isRootAdmin();
    }

    public function mount(): void
    {
        $this->form->fill(HibernationSetting::all_settings());
    }

    /** @return Component[] */
    public function getFormSchema(): array
    {
        return [
            Section::make(trans('server-hibernation::strings.section_sleep'))
                ->description(trans('server-hibernation::strings.section_sleep_help'))
                ->columns(3)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('default_minutes')
                        ->label(trans('server-hibernation::strings.default_minutes'))
                        ->helperText(trans('server-hibernation::strings.default_minutes_help'))
                        ->numeric()->integer()->minValue(0)->maxValue(10080)->suffix('min')->required(),
                    TextInput::make('minimum_uptime_minutes')
                        ->label(trans('server-hibernation::strings.minimum_uptime'))
                        ->helperText(trans('server-hibernation::strings.minimum_uptime_help'))
                        ->numeric()->integer()->minValue(0)->maxValue(1440)->suffix('min')->required(),
                    TextInput::make('kill_after_seconds')
                        ->label(trans('server-hibernation::strings.kill_after'))
                        ->helperText(trans('server-hibernation::strings.kill_after_help'))
                        ->numeric()->integer()->minValue(0)->maxValue(3600)->suffix('s')->required(),
                ]),
            Section::make(trans('server-hibernation::strings.section_wake'))
                ->description(trans('server-hibernation::strings.section_wake_help'))
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    Textarea::make('motd_sleeping')
                        ->label(trans('server-hibernation::strings.motd_sleeping'))
                        ->helperText(trans('server-hibernation::strings.motd_help'))
                        ->rows(2)->maxLength(512)->required(),
                    Textarea::make('motd_starting')
                        ->label(trans('server-hibernation::strings.motd_starting'))
                        ->helperText(trans('server-hibernation::strings.motd_help'))
                        ->rows(2)->maxLength(512)->required(),
                    Textarea::make('kick_starting')
                        ->label(trans('server-hibernation::strings.kick_starting'))
                        ->helperText(trans('server-hibernation::strings.kick_starting_help'))
                        ->rows(3)->maxLength(512)->required(),
                    Textarea::make('kick_not_allowed')
                        ->label(trans('server-hibernation::strings.kick_not_allowed'))
                        ->helperText(trans('server-hibernation::strings.kick_not_allowed_help'))
                        ->rows(3)->maxLength(512)->required(),
                ]),
        ];
    }

    protected function getFormStatePath(): ?string
    {
        return 'data';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->hiddenLabel()
                ->action('save')
                ->keyBindings(['mod+s'])
                ->tooltip(trans('filament-panels::resources/pages/edit-record.form.actions.save.label'))
                ->icon('tabler-device-floppy'),
        ];
    }

    public function save(): void
    {
        HibernationSetting::store($this->form->getState());

        Notification::make()->title(trans('server-hibernation::strings.settings_saved'))->success()->send();
    }
}
