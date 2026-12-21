<?php

namespace App\Models;

use App\Services\StreamUrlResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Camera extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'provider_id',
        'stream_id',
        'category_id',
        'is_live',
        'is_enabled',
        'order',
    ];

    protected $appends = [
        'provider',
    ];

    protected $casts = [
        'is_live' => 'boolean',
        'is_enabled' => 'boolean',
        'order' => 'integer',
    ];

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_live', true);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    public function scopeVisibleToPublic(Builder $query): Builder
    {
        return $query->where('is_live', true)->where('is_enabled', true);
    }

    public function resolvedStreamUrl(): ?string
    {
        return app(StreamUrlResolver::class)->resolveForCamera($this);
    }

    public function streamProvider(): BelongsTo
    {
        return $this->belongsTo(StreamProvider::class, 'provider_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function getProviderAttribute(): ?string
    {
        return $this->streamProvider?->slug;
    }
}
