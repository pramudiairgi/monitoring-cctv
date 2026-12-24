<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CameraResource\Pages\CreateCamera;
use App\Filament\Resources\CameraResource\Pages\EditCamera;
use App\Filament\Resources\CameraResource\Pages\ListCameras;
use App\Models\Camera;
use App\Models\StreamProvider;
use App\Models\User;
use App\Services\StreamUrlResolver;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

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

                Select::make('provider_id')
                    ->label('Provider')
                    ->options(function ($record): array {
                        return StreamProvider::query()
                            ->where(function ($query) use ($record): void {
                                $query->where('is_active', true);

                                if ($record instanceof Camera && $record->provider_id) {
                                    $query->orWhere('id', $record->provider_id);
                                }
                            })
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    })
                    ->required()
                    ->searchable()
                    ->live()
                    ->exists(
                        table: StreamProvider::class,
                        column: 'id',
                        modifyRuleUsing: function (Exists $rule, Get $get, ?Camera $record): Exists {
                            // Existing cameras on a deactivated provider may still be
                            // edited, but the inactive provider cannot be newly assigned.
                            if ($record instanceof Camera && (int) $get('provider_id') === (int) $record->provider_id) {
                                return $rule;
                            }

                            return $rule->where('is_active', true);
                        },
                    )
                    ->helperText(function (Get $get, ?Camera $record): ?string {
                        $provider = $get('provider_id')
                            ? StreamProvider::find($get('provider_id'))
                            : null;

                        if ($provider instanceof StreamProvider && ! $provider->is_active) {
                            if ($record instanceof Camera && (int) $get('provider_id') === (int) $record->provider_id) {
                                return 'Provider ini nonaktif; kamera tetap offline sampai provider diaktifkan kembali.';
                            }

                            return 'Provider ini nonaktif dan tidak me-resolve stream. Pilih provider aktif untuk menyimpan kamera.';
                        }

                        return null;
                    }),

                TextInput::make('stream_id')
                    ->label('Stream ID')
                    ->required()
                    ->maxLength(255)
                    ->regex(StreamUrlResolver::STREAM_ID_PATTERN)
                    ->live(onBlur: true)
                    ->unique(
                        table: Camera::class,
                        column: 'stream_id',
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('provider_id', $get('provider_id')),
                    )
                    ->helperText(function (Get $get): ?string {
                        $provider = $get('provider_id')
                            ? StreamProvider::find($get('provider_id'))
                            : null;

                        $resolved = app(StreamUrlResolver::class)->resolveForProvider(
                            $provider instanceof StreamProvider ? $provider : null,
                            $get('stream_id'),
                        );

                        return $resolved ? "Resolved URL: {$resolved}" : 'Store only the stream ID; endpoint URLs are resolved from provider templates.';
                    }),

                Select::make('category_id')
                    ->relationship('category', 'name')
                    ->required(),

                Toggle::make('is_enabled')
                    ->label('Enabled')
                    ->default(true)
                    ->helperText('Only streams that are both live and enabled appear on the public dashboard.'),

                TextInput::make('order')
                    ->numeric()
                    ->default(0),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('20s')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('streamProvider.name')
                    ->label('Provider')
                    ->badge(),

                TextColumn::make('stream_id')
                    ->label('Stream ID')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),

                TextColumn::make('category.name'),

                TextColumn::make('is_live')
                    ->label('Live Status')
                    ->badge()
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger')
                    ->icon(fn (bool $state): string => $state ? 'heroicon-m-check-circle' : 'heroicon-m-x-circle')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Live' : 'Offline')
                    ->sortable(),

                ToggleColumn::make('is_enabled')
                    ->label('Enabled')
                    ->sortable(),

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
                SelectFilter::make('provider_id')
                    ->label('Provider')
                    ->options(fn (): array => StreamProvider::query()->orderBy('name')->pluck('name', 'id')->all()),
                TernaryFilter::make('is_live')
                    ->label('Live Status'),
                TernaryFilter::make('is_enabled')
                    ->label('Enabled'),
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
