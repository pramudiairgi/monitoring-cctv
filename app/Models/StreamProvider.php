<?php

namespace App\Models;

use Database\Factories\StreamProviderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StreamProvider extends Model
{
    /** @use HasFactory<StreamProviderFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'url_template',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StreamProvider $provider): void {
            // Slug is an immutable technical identifier once the provider exists.
            if ($provider->isDirty('slug')) {
                $provider->slug = $provider->getOriginal('slug');
            }
        });

        static::deleting(function (StreamProvider $provider): bool {
            return ! $provider->cameras()->exists();
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function cameras(): HasMany
    {
        return $this->hasMany(Camera::class, 'provider_id');
    }
}
