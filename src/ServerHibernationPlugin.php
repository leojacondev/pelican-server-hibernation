<?php

namespace LeoJacon\ServerHibernation;

use Filament\Contracts\Plugin;
use Filament\Panel;

class ServerHibernationPlugin implements Plugin
{
    public function getId(): string
    {
        return 'server-hibernation';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverResources(plugin_path($this->getId(), "src/Filament/$id/Resources"), "LeoJacon\\ServerHibernation\\Filament\\$id\\Resources");
        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "LeoJacon\\ServerHibernation\\Filament\\$id\\Pages");
    }

    public function boot(Panel $panel): void {}
}
