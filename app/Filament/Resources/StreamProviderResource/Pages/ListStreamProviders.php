<?php

namespace App\Filament\Resources\StreamProviderResource\Pages;

use App\Filament\Resources\StreamProviderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStreamProviders extends ListRecords
{
    protected static string $resource = StreamProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn (): bool => StreamProviderResource::canCreate()),
        ];
    }
}
