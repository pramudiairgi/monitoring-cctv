<?php

namespace Tests\Feature;

use App\Filament\Pages\PlaybackSettings;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlaybackSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_stagger_delay_field_is_removed_and_settings_can_be_saved(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(PlaybackSettings::class)
            ->assertFormFieldDoesNotExist('playback_stagger_ms')
            ->assertFormFieldExists('playback_priority_category')
            ->set('data.playback_max_desktop', 12)
            ->set('data.playback_max_mobile_landscape', 6)
            ->set('data.playback_max_mobile_portrait', 4)
            ->set('data.playback_priority_category', 'patroli')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('12', Setting::get('playback_max_desktop'));
        $this->assertNull(Setting::get('playback_stagger_ms'));
    }
}
