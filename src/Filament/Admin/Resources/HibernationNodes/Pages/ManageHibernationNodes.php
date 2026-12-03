<?php

namespace LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationNodes\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use LeoJacon\ServerHibernation\Filament\Admin\Resources\HibernationNodes\HibernationNodeResource;

class ManageHibernationNodes extends ManageRecords
{
    protected static string $resource = HibernationNodeResource::class;

    public function showCommandAction(): Action
    {
        return HibernationNodeResource::showCommandAction();
    }
}
