<?php

namespace Database\Factories;

use App\Models\StreamProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StreamProvider>
 */
class StreamProviderFactory extends Factory
{
    protected $model = StreamProvider::class;

    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'name' => Str::title($name),
            'slug' => 'provider-'.fake()->unique()->numerify('####-####'),
            'url_template' => 'https://93.184.216.34/streams/{stream_id}.m3u8',
            'is_active' => true,
        ];
    }
}
