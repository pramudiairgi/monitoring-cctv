<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StreamProviderResource\Pages\CreateStreamProvider;
use App\Filament\Resources\StreamProviderResource\Pages\EditStreamProvider;
use App\Filament\Resources\StreamProviderResource\Pages\ListStreamProviders;
use App\Models\StreamProvider;
use App\Models\User;
use App\Rules\StreamUrlTemplate;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StreamProviderResource extends Resource
{
    protected static ?string $model = StreamProvider::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-server-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?string $navigationLabel = 'Providers';

    protected static ?string $modelLabel = 'Provider';

    protected static ?string $pluralModelLabel = 'Providers';

    protected static ?int $navigationSort = 10;

    /**
     * Operators may view the provider list. Managing providers is admin-only
     * because URL templates affect every camera and server-side probes.
     */
    public static function canViewAny(): bool
    {
        return static::panelUserCanView();
    }

    public static function canCreate(): bool
    {
        return static::panelUserIsAdmin();
    }

    public static function canEdit(Model $record): bool
    {
        return static::panelUserIsAdmin();
    }

    public static function canDelete(Model $record): bool
    {
        return static::panelUserIsAdmin();
    }

    public static function canDeleteAny(): bool
    {
        return static::panelUserIsAdmin();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::panelUserCanView();
    }

    public static function panelUserCanView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ($user->isAdmin() || $user->isOperator());
    }

    public static function panelUserIsAdmin(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isAdmin();
    }

    public static function deletionRejectionReason(StreamProvider $provider): ?string
    {
        if ($provider->cameras()->exists()) {
            return "Provider \"{$provider->name}\" masih dipakai oleh kamera. Pindahkan kamera tersebut ke provider lain sebelum menghapus.";
        }

        return null;
    }

    public static function deactivationWarning(StreamProvider $provider): string
    {
        $count = $provider->cameras()->count();

        if ($count === 0) {
            return "Belum ada kamera yang memakai provider \"{$provider->name}\".";
        }

        return "{$count} kamera yang memakai provider \"{$provider->name}\" akan langsung offline dan hilang dari dashboard publik sampai provider diaktifkan kembali.";
    }

    public static function activateAction(): Action
    {
        return Action::make('activate')
            ->label('Activate')
            ->icon('heroicon-o-play')
            ->color('success')
            ->visible(fn (StreamProvider $record): bool => static::panelUserIsAdmin() && ! $record->is_active)
            ->requiresConfirmation()
            ->modalHeading('Activate stream provider?')
            ->modalDescription(fn (StreamProvider $record): string => "Kamera dengan provider \"{$record->name}\" tetap offline sampai pengecekan stream berikutnya berhasil.")
            ->action(function (StreamProvider $record, Action $action): void {
                if (! static::panelUserIsAdmin()) {
                    Notification::make()->title('Unauthorized')->danger()->send();
                    $action->halt();

                    return;
                }

                $record->update(['is_active' => true]);

                Notification::make()
                    ->title('Provider activated')
                    ->body('Kamera akan kembali online setelah pengecekan stream berikutnya berhasil.')
                    ->success()
                    ->send();
            });
    }

    public static function deactivateAction(): Action
    {
        return Action::make('deactivate')
            ->label('Deactivate')
            ->icon('heroicon-o-pause')
            ->color('danger')
            ->visible(fn (StreamProvider $record): bool => static::panelUserIsAdmin() && $record->is_active)
            ->requiresConfirmation()
            ->modalHeading('Deactivate stream provider?')
            ->modalDescription(fn (StreamProvider $record): string => static::deactivationWarning($record))
            ->action(function (StreamProvider $record, Action $action): void {
                if (! static::panelUserIsAdmin()) {
                    Notification::make()->title('Unauthorized')->danger()->send();
                    $action->halt();

                    return;
                }

                $record->update(['is_active' => false]);

                Notification::make()
                    ->title('Provider deactivated')
                    ->body('Semua kamera provider ini langsung offline dan disembunyikan dari dashboard publik.')
                    ->warning()
                    ->send();
            });
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (): bool => static::panelUserIsAdmin())
            ->disabled(fn (StreamProvider $record): bool => $record->cameras()->exists())
            ->before(function (DeleteAction $action, StreamProvider $record): void {
                if (! static::panelUserIsAdmin()) {
                    Notification::make()->title('Unauthorized')->danger()->send();
                    $action->halt();

                    return;
                }

                if ($reason = static::deletionRejectionReason($record)) {
                    Notification::make()->title($reason)->danger()->send();
                    $action->halt();
                }
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, string $operation, ?string $state): void {
                        if ($operation === 'create') {
                            $set('slug', Str::slug($state ?? ''));
                        }
                    }),

                TextInput::make('slug')
                    ->required()
                    ->maxLength(64)
                    ->regex('/^[a-z0-9][a-z0-9_-]*$/')
                    ->unique(StreamProvider::class, 'slug', ignoreRecord: true)
                    ->readOnly(fn (string $operation): bool => $operation === 'edit')
                    ->helperText('Kode teknis unik untuk provider. Tidak dapat diubah setelah dibuat.'),

                Textarea::make('url_template')
                    ->label('URL Template')
                    ->required()
                    ->maxLength(2048)
                    ->rows(2)
                    ->rule(new StreamUrlTemplate)
                    ->live(onBlur: true)
                    ->helperText(function (Get $get): string {
                        $template = $get('url_template');

                        if (! is_string($template) || substr_count($template, '{stream_id}') !== 1) {
                            return 'Gunakan tepat satu placeholder {stream_id}, contoh: https://host/live/{stream_id}/index.m3u8';
                        }

                        return 'Contoh hasil: '.StreamUrlTemplate::sample($template);
                    }),

                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->visible(fn (string $operation): bool => $operation === 'create')
                    ->helperText('Provider nonaktif memblokir resolve semua kamera yang memakainya. Untuk menonaktifkan provider yang sudah ada, gunakan aksi Deactivate.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('slug')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('url_template')
                    ->label('URL Template')
                    ->limit(60)
                    ->tooltip(fn (StreamProvider $record): string => $record->url_template)
                    ->copyable(),

                TextColumn::make('cameras_count')
                    ->counts('cameras')
                    ->label('Cameras'),

                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger'),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status'),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (): bool => static::panelUserIsAdmin()),
                static::activateAction(),
                static::deactivateAction(),
                static::deleteAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStreamProviders::route('/'),
            'create' => CreateStreamProvider::route('/create'),
            'edit' => EditStreamProvider::route('/{record}/edit'),
        ];
    }
}
