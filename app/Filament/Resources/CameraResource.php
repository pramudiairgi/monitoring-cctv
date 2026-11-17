<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CameraResource\Pages\CreateCamera;
use App\Filament\Resources\CameraResource\Pages\EditCamera;
use App\Filament\Resources\CameraResource\Pages\ListCameras;
use App\Models\Camera;
use App\Models\User;
use App\Rules\PublicHttpUrl;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class CameraResource extends Resource
{
    protected static ?string $model = Camera::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-video-camera';

    protected static string|\UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?string $navigationLabel = 'Cameras';

    protected static ?string $modelLabel = 'Camera';

    protected static ?string $pluralModelLabel = 'Cameras';

    /**
     * Operators get full camera management, including delete.
     * These overrides are the enforcement (navigation hiding is UX only).
     */
    public static function canViewAny(): bool
    {
        return static::panelUserCanManageCameras();
    }

    public static function canCreate(): bool
    {
        return static::panelUserCanManageCameras();
    }

    public static function canEdit(Model $record): bool
    {
        return static::panelUserCanManageCameras();
    }

    public static function canDelete(Model $record): bool
    {
        return static::panelUserCanManageCameras();
    }

    public static function canDeleteAny(): bool
    {
        return static::panelUserCanManageCameras();
    }

    protected static function panelUserCanManageCameras(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ($user->isAdmin() || $user->isOperator());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                TextInput::make('stream_url')
                    ->required()
                    ->url()
                    ->rule(new PublicHttpUrl)
                    ->maxLength(255),

                Select::make('category_id')
                    ->relationship('category', 'name')
                    ->required(),

                TextInput::make('order')
                    ->numeric()
                    ->default(0),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('30s')
            ->columns([
                TextColumn::make('name')
                    ->searchable(),

                TextColumn::make('category.name'),

                TextColumn::make('status')
                    ->badge(fn (string $state): string => match ($state) {
                        'online' => 'success',
                        'offline' => 'danger',
                    })
                    ->icon(fn (string $state): string => match ($state) {
                        'online' => 'heroicon-m-check-circle',
                        'offline' => 'heroicon-m-x-circle',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'online' => 'Online',
                        'offline' => 'Offline',
                    })
                    ->sortable(),

                IconColumn::make('maintenance')
                    ->boolean()
                    ->color(fn (bool $state): string => $state ? 'warning' : 'success')
                    ->label('Maintenance')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('order')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship('category', 'name'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                Action::make('reorder')
                    ->icon('heroicon-m-arrows-up-down')
                    ->label('Reorder')
                    ->modalHeading('Reorder Camera')
                    ->modalDescription('Move this camera up or down in the list order.')
                    ->form([
                        TextInput::make('order')
                            ->label('Order')
                            ->numeric()
                            ->required(),
                    ])
                    ->action(fn (Camera $record, array $data) => $record->update(['order' => $data['order']]))
                    ->color('info')
                    ->requiresConfirmation(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);

    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCameras::route('/'),
            'create' => CreateCamera::route('/create'),
            'edit' => EditCamera::route('/{record}/edit'),
        ];
    }
}
