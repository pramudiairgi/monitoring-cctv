<?php

namespace Tests\Feature;

use App\Filament\Resources\CameraResource\Pages\CreateCamera;
use App\Filament\Resources\CameraResource\Pages\EditCamera;
use App\Filament\Resources\StreamProviderResource;
use App\Filament\Resources\StreamProviderResource\Pages\CreateStreamProvider;
use App\Filament\Resources\StreamProviderResource\Pages\EditStreamProvider;
use App\Filament\Resources\StreamProviderResource\Pages\ListStreamProviders;
use App\Models\Camera;
use App\Models\Category;
use App\Models\StreamProvider;
use App\Models\User;
use App\Services\CameraExport;
use App\Services\StreamUrlResolver;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class StreamProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Cache::forget(StreamUrlResolver::PROVIDERS_CACHE_KEY);
        File::delete(CameraExport::path());

        $this->actingAs(User::factory()->admin()->create());
    }

    protected function tearDown(): void
    {
        File::delete(CameraExport::path());

        parent::tearDown();
    }

    public function test_admin_can_create_and_update_provider(): void
    {
        Livewire::test(CreateStreamProvider::class)
            ->fillForm([
                'name' => 'Provider Baru',
                'slug' => 'provider-baru',
                'url_template' => 'https://93.184.216.34/live/{stream_id}/index.m3u8',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $provider = StreamProvider::query()->where('slug', 'provider-baru')->firstOrFail();
        $this->assertSame('Provider Baru', $provider->name);
        $this->assertTrue($provider->is_active);

        Livewire::test(EditStreamProvider::class, ['record' => $provider->getRouteKey()])
            ->fillForm([
                'name' => 'Provider Diperbarui',
                'slug' => 'slug-tidak-boleh-berubah',
                'url_template' => 'https://93.184.216.34/updated/{stream_id}.m3u8',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $provider->refresh();
        $this->assertSame('Provider Diperbarui', $provider->name);
        $this->assertSame('provider-baru', $provider->slug);
        $this->assertSame('https://93.184.216.34/updated/{stream_id}.m3u8', $provider->url_template);
    }

    public function test_slug_is_immutable_even_via_direct_model_updates(): void
    {
        $provider = StreamProvider::factory()->create(['slug' => 'locked-slug']);

        $provider->update([
            'name' => 'Renamed',
            'slug' => 'changed-slug',
        ]);

        $this->assertSame('locked-slug', $provider->fresh()->slug);
        $this->assertSame('Renamed', $provider->fresh()->name);
    }

    public function test_operator_can_view_provider_list_but_cannot_manage_providers(): void
    {
        $provider = StreamProvider::factory()->create(['is_active' => true]);
        $inactive = StreamProvider::factory()->create(['is_active' => false]);
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator);

        $this->assertTrue(StreamProviderResource::canViewAny());
        $this->assertFalse(StreamProviderResource::canCreate());
        $this->assertFalse(StreamProviderResource::canEdit($provider));
        $this->assertFalse(StreamProviderResource::canDelete($provider));
        $this->assertFalse(StreamProviderResource::canDeleteAny());

        $this->get('/admin/stream-providers')->assertOk();
        $this->get('/admin/stream-providers/create')->assertForbidden();
        $this->get("/admin/stream-providers/{$provider->getRouteKey()}/edit")->assertForbidden();

        Livewire::test(ListStreamProviders::class)
            ->assertActionHidden('create')
            ->assertTableActionHidden('edit', $provider)
            ->assertTableActionHidden('delete', $provider)
            ->assertTableActionHidden('deactivate', $provider)
            ->assertTableActionHidden('activate', $inactive);

        $this->assertTrue($provider->fresh()->is_active);
        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_admin_can_access_provider_pages(): void
    {
        $provider = StreamProvider::factory()->create();

        $this->assertTrue(StreamProviderResource::canViewAny());
        $this->assertTrue(StreamProviderResource::canCreate());
        $this->assertTrue(StreamProviderResource::canEdit($provider));
        $this->assertTrue(StreamProviderResource::canDelete($provider));

        $this->get('/admin/stream-providers')->assertOk();
        $this->get('/admin/stream-providers/create')->assertOk();
        $this->get("/admin/stream-providers/{$provider->getRouteKey()}/edit")->assertOk();

        Livewire::test(ListStreamProviders::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$provider]);
    }

    public function test_deactivating_provider_blocks_resolution_marks_cameras_offline_and_hides_export(): void
    {
        $provider = StreamProvider::factory()->create([
            'slug' => 'test-provider',
            'url_template' => 'https://93.184.216.34/live/{stream_id}.m3u8',
            'is_active' => true,
        ]);
        $category = Category::factory()->create(['slug' => 'traffic']);
        $camera = Camera::factory()->create([
            'provider_id' => $provider->id,
            'stream_id' => 'cam-live-1',
            'category_id' => $category->id,
            'is_live' => true,
            'is_enabled' => true,
        ]);

        $resolver = app(StreamUrlResolver::class);
        $this->assertNotNull($resolver->resolveForCamera($camera->fresh()));

        Livewire::test(ListStreamProviders::class)
            ->callTableAction('deactivate', $provider)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($provider->fresh()->is_active);
        $this->assertFalse($camera->fresh()->is_live);
        $this->assertNull($resolver->resolveForCamera($camera->fresh()));
        $this->assertArrayNotHasKey($provider->slug, $resolver->providerOptions());

        $payload = json_decode(File::get(CameraExport::path()), true);
        $this->assertSame([], $payload['cameras']);

        Livewire::test(ListStreamProviders::class)
            ->callTableAction('activate', $provider->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertTrue($provider->fresh()->is_active);
        $this->assertNotNull($resolver->resolveForCamera($camera->fresh()));
        $this->assertFalse($camera->fresh()->is_live);
    }

    public function test_template_change_regenerates_export_and_invalidates_cached_resolution(): void
    {
        $provider = StreamProvider::factory()->create([
            'slug' => 'template-provider',
            'url_template' => 'https://93.184.216.34/old/{stream_id}.m3u8',
            'is_active' => true,
        ]);
        $category = Category::factory()->create(['slug' => 'traffic']);
        $camera = Camera::factory()->create([
            'provider_id' => $provider->id,
            'stream_id' => 'cam-template-1',
            'category_id' => $category->id,
            'is_live' => true,
            'is_enabled' => true,
        ]);

        app(CameraExport::class)->handle();
        $resolver = app(StreamUrlResolver::class);

        $this->assertSame(
            'https://93.184.216.34/old/cam-template-1.m3u8',
            $resolver->resolve($provider->slug, 'cam-template-1')
        );

        $provider->update([
            'url_template' => 'https://93.184.216.34/new/{stream_id}/index.m3u8',
        ]);

        $this->assertSame(
            'https://93.184.216.34/new/cam-template-1/index.m3u8',
            $resolver->resolve($provider->slug, 'cam-template-1')
        );

        $payload = json_decode(File::get(CameraExport::path()), true);
        $this->assertSame('https://93.184.216.34/new/cam-template-1/index.m3u8', $payload['cameras'][0]['stream_url']);
        $this->assertSame($provider->slug, $payload['cameras'][0]['provider']);
        $this->assertSame($camera->id, $payload['cameras'][0]['id']);
    }

    public function test_provider_in_use_cannot_be_deleted(): void
    {
        $provider = StreamProvider::factory()->create();
        $camera = Camera::factory()->create(['provider_id' => $provider->id]);

        $this->assertNotNull(StreamProviderResource::deletionRejectionReason($provider));
        $this->assertFalse((bool) $provider->delete());
        $this->assertDatabaseHas('stream_providers', ['id' => $provider->id]);

        Livewire::test(ListStreamProviders::class)
            ->assertTableActionDisabled('delete', $provider);

        $camera->delete();

        $this->assertNull(StreamProviderResource::deletionRejectionReason($provider->fresh()));
        $this->assertTrue((bool) $provider->fresh()->delete());
        $this->assertDatabaseMissing('stream_providers', ['id' => $provider->id]);
    }

    public function test_inactive_provider_cannot_be_assigned_to_new_camera_but_active_provider_can(): void
    {
        $active = StreamProvider::factory()->create(['is_active' => true]);
        $inactive = StreamProvider::factory()->create(['is_active' => false]);
        $category = Category::factory()->create();

        Livewire::test(CreateCamera::class)
            ->fillForm([
                'name' => 'Inactive Provider Camera',
                'provider_id' => $inactive->id,
                'stream_id' => 'cam-inactive-1',
                'category_id' => $category->id,
                'is_enabled' => true,
                'order' => 0,
            ])
            ->call('create')
            ->assertHasFormErrors(['provider_id']);

        $this->assertDatabaseMissing('cameras', ['stream_id' => 'cam-inactive-1']);

        Livewire::test(CreateCamera::class)
            ->fillForm([
                'name' => 'Active Provider Camera',
                'provider_id' => $active->id,
                'stream_id' => 'cam-active-1',
                'category_id' => $category->id,
                'is_enabled' => true,
                'order' => 0,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('cameras', [
            'provider_id' => $active->id,
            'stream_id' => 'cam-active-1',
        ]);
    }

    public function test_existing_camera_on_inactive_provider_can_be_edited_but_not_switched_to_inactive(): void
    {
        $inactive = StreamProvider::factory()->create(['is_active' => false]);
        $otherInactive = StreamProvider::factory()->create(['is_active' => false]);
        $category = Category::factory()->create();
        $camera = Camera::factory()->create([
            'provider_id' => $inactive->id,
            'stream_id' => 'cam-inactive-edit',
            'category_id' => $category->id,
        ]);

        Livewire::test(EditCamera::class, ['record' => $camera->getRouteKey()])
            ->fillForm(['name' => 'Renamed Inactive Camera'])
            ->call('save')
            ->assertHasNoFormErrors();

        $camera->refresh();
        $this->assertSame('Renamed Inactive Camera', $camera->name);
        $this->assertSame($inactive->id, $camera->provider_id);

        Livewire::test(EditCamera::class, ['record' => $camera->getRouteKey()])
            ->fillForm(['provider_id' => $otherInactive->id])
            ->call('save')
            ->assertHasFormErrors(['provider_id']);

        $this->assertSame($inactive->id, $camera->fresh()->provider_id);
    }

    public function test_stream_id_is_unique_per_provider(): void
    {
        $first = StreamProvider::factory()->create();
        $second = StreamProvider::factory()->create();
        $category = Category::factory()->create();

        $camera = Camera::factory()->create([
            'provider_id' => $first->id,
            'stream_id' => 'shared-stream-id',
            'category_id' => $category->id,
        ]);

        Camera::factory()->create([
            'provider_id' => $second->id,
            'stream_id' => 'shared-stream-id',
            'category_id' => $category->id,
        ]);

        $this->expectException(QueryException::class);
        Camera::factory()->create([
            'provider_id' => $first->id,
            'stream_id' => 'shared-stream-id',
            'category_id' => $category->id,
        ]);
    }
}
