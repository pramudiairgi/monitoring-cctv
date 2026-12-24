<?php

namespace Database\Seeders;

use App\Models\Camera;
use App\Models\Category;
use App\Models\StreamProvider;
use Illuminate\Database\Seeder;

class CameraSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name' => 'Live Patroli', 'slug' => 'patroli'],
            ['name' => 'Monitoring – Lalin', 'slug' => 'monitoring-lalin'],
            ['name' => 'Monitoring – Polsek', 'slug' => 'monitoring-polsek'],
            ['name' => 'Monitoring – Kantor', 'slug' => 'monitoring-kantor'],
        ];

        foreach ($categories as $cat) {
            Category::updateOrCreate(
                ['slug' => $cat['slug']],
                ['name' => $cat['name']]
            );
        }

        $providerIds = [];
        foreach ($this->providerDefinitions() as $slug => $provider) {
            $providerIds[$slug] = StreamProvider::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => $provider['label'],
                    'url_template' => $provider['url_template'],
                    'is_active' => true,
                ],
            )->id;
        }

        $cameras = [
            [
                'name' => 'PTZ 1 PAHLAWAN',
                'provider' => 'pantausemar',
                'stream_id' => '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d',
                'category_slug' => 'monitoring-kantor',
                'is_live' => true,
                'is_enabled' => true,
                'order' => 1,
            ],
            [
                'name' => 'PAHLAWAN 180',
                'provider' => 'pantausemar',
                'stream_id' => '5a9b5e8f-3336-4a0a-8fe0-6a7e48c43c1f',
                'category_slug' => 'monitoring-kantor',
                'is_live' => true,
                'is_enabled' => true,
                'order' => 1,
            ],
            [
                'name' => 'PTZ 2 PAHLAWAN',
                'provider' => 'pantausemar',
                'stream_id' => 'd7fa15ea-df64-4865-a24e-32a333b17207',
                'category_slug' => 'monitoring-kantor',
                'is_live' => true,
                'is_enabled' => true,
                'order' => 1,
            ],
            [
                'name' => 'PATROLI 1',
                'provider' => 'pcctabessmg',
                'stream_id' => '305273463144370038881079',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 2',
                'provider' => 'pcctabessmg',
                'stream_id' => '456894804730895764350561',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 3',
                'provider' => 'pcctabessmg',
                'stream_id' => '704266912873134926588108',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 4',
                'provider' => 'pcctabessmg',
                'stream_id' => '316070009420151011926115',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 5',
                'provider' => 'pcctabessmg',
                'stream_id' => '269243784546563313118434',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 6',
                'provider' => 'pcctabessmg',
                'stream_id' => '855547824790277339148013',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 7',
                'provider' => 'pcctabessmg',
                'stream_id' => '504459775951506263441065',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 8',
                'provider' => 'pcctabessmg',
                'stream_id' => '698005882731233773189510',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 9',
                'provider' => 'pcctabessmg',
                'stream_id' => '718945451280463289963515',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 10',
                'provider' => 'pcctabessmg',
                'stream_id' => '273425931127851001994981',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 11',
                'provider' => 'pcctabessmg',
                'stream_id' => '836113559784315851701616',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'PATROLI 12',
                'provider' => 'pcctabessmg',
                'stream_id' => '457700364477230783854749',
                'category_slug' => 'patroli',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'Polsek Pedurungan',
                'provider' => 'pcctabessmg',
                'stream_id' => '310042472124215705543913',
                'category_slug' => 'monitoring-polsek',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'Polsek Semarang Tengah',
                'provider' => 'pcctabessmg',
                'stream_id' => '923691955514471113115883',
                'category_slug' => 'monitoring-polsek',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'Polsek Semarang Utara',
                'provider' => 'pcctabessmg',
                'stream_id' => '856480786231112092706226',
                'category_slug' => 'monitoring-polsek',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
            [
                'name' => 'Polsek Banyumanik',
                'provider' => 'pcctabessmg',
                'stream_id' => '482390122098687704626744',
                'category_slug' => 'monitoring-polsek',
                'is_live' => false,
                'is_enabled' => true,
                'order' => 0,
            ],
        ];

        foreach ($cameras as $cam) {
            $category = Category::where('slug', $cam['category_slug'])->first();
            $providerId = $providerIds[$cam['provider']] ?? null;
            if (! $category || $providerId === null) {
                continue;
            }

            // Create-only defaults: name / is_live / is_enabled / order must never be
            // overwritten on re-deploy, or live health-check state flips back.
            $camera = Camera::firstOrCreate(
                [
                    'provider_id' => $providerId,
                    'stream_id' => $cam['stream_id'],
                ],
                [
                    'name' => $cam['name'],
                    'category_id' => $category->id,
                    'is_live' => $cam['is_live'],
                    'is_enabled' => $cam['is_enabled'],
                    'order' => $cam['order'],
                ]
            );

            // On existing rows only refresh category wiring. Admin-managed
            // values and live health-check state stay untouched.
            if (! $camera->wasRecentlyCreated) {
                $camera->fill([
                    'category_id' => $category->id,
                ]);

                if ($camera->isDirty()) {
                    $camera->save();
                }
            }
        }

        // Pruning is opt-in: run `db:seed` with CAMERA_SEEDER_PRUNE=true to
        // delete cameras that are not in the catalogue above. Off by default
        // so a deploy can never delete admin-created cameras.
        if (config('services.cameras.seeder_prune', false)) {
            $liveKeys = collect($cameras)
                ->mapWithKeys(fn (array $cam) => [($providerIds[$cam['provider']] ?? '').":{$cam['stream_id']}" => true])
                ->all();

            Camera::query()
                ->get(['id', 'provider_id', 'stream_id'])
                ->reject(fn (Camera $camera) => isset($liveKeys["{$camera->provider_id}:{$camera->stream_id}"]))
                ->each->delete();

            Category::whereIn('slug', ['traffic', 'drone', 'public_facility', 'lalin', 'polsek', 'kantor-pemerintahan'])->delete();
        }
    }

    /**
     * @return array<string, array{label: string, url_template: string}>
     */
    private function providerDefinitions(): array
    {
        $defaults = [
            'pcctabessmg' => [
                'label' => 'PCC Tabes Semarang',
                'url_template' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8',
            ],
            'pantausemar' => [
                'label' => 'Pantau Semar',
                'url_template' => 'https://livepantau.semarangkota.go.id/{stream_id}/video1_stream.m3u8',
            ],
            'mediamtx' => [
                'label' => 'MediaMTX Local',
                'url_template' => 'http://10.0.2.2:8888/{stream_id}/index.m3u8?cookieCheck=1',
            ],
        ];

        $configured = config('services.streams.providers', []);
        if (! is_array($configured)) {
            return $defaults;
        }

        foreach ($configured as $slug => $provider) {
            if (! is_string($slug) || $slug === '' || ! is_array($provider)) {
                continue;
            }

            $defaults[$slug] = [
                'label' => (string) ($provider['label'] ?? $defaults[$slug]['label'] ?? $slug),
                'url_template' => (string) ($provider['url_template'] ?? $defaults[$slug]['url_template'] ?? ''),
            ];
        }

        return array_filter($defaults, fn (array $provider): bool => $provider['url_template'] !== '');
    }
}
