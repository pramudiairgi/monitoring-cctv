<?php

namespace Database\Factories;

use App\Models\Camera;
use App\Models\Category;
use App\Models\StreamProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

class CameraFactory extends Factory
{
    protected $model = Camera::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'provider_id' => fn (): int => StreamProvider::query()->firstOrCreate(
                ['slug' => 'pcctabessmg'],
                [
                    'name' => 'PCC Tabes Semarang',
                    'url_template' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8',
                    'is_active' => true,
                ],
            )->id,
            'stream_id' => fake()->unique()->numerify('########################'),
            'category_id' => Category::factory(),
            'is_live' => fake()->boolean(),
            'is_enabled' => true,
            'order' => fake()->numberBetween(0, 100),
        ];
    }
}
