<?php

namespace App\Filament\Resources\StreamProviderResource\Pages;

use App\Filament\Resources\StreamProviderResource;
use Filament\Resources\Pages\EditRecord;

class EditStreamProvider extends EditRecord
{
    protected static string $resource = StreamProviderResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Slug is an immutable technical identifier once the provider exists.
        unset($data['slug']);

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            StreamProviderResource::activateAction(),
            StreamProviderResource::deactivateAction(),
            StreamProviderResource::deleteAction(),
        ];
    }
}
