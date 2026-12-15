<?php

namespace Tests\Feature\Orders;

use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class VenueConfigurationAdaptationTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_disabling_tabs_globally_hides_tab_flows_and_allows_orders_without_tabs_everywhere(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        VenueSettings::updateOrCreate(
            ['venue_id' => $venue->id],
            ['tabs_enabled' => false],
        );

        // Even with stale tabs in DB and a channel previously marked requires_tab = true
        $channel = AttendanceChannel::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Quarto',
            'requires_tab' => true,
            'uses_service_location' => true,
        ]);

        $location = ServiceLocation::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Quarto 101',
            'default_attendance_channel_id' => $channel->id,
        ]);

        Tab::factory()->create(['venue_id' => $venue->id, 'code' => '10', 'active' => true]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id, 'active' => true]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 25.00, 'active' => true]);

        // 1. Atendimentos Abertos hides tabs & uses custom location label
        $this->get(route('attendances.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', true)
                ->where('locationLabel', 'Quarto')
                ->where('locationLabelPlural', 'Quartos')
                ->where('isCustomLocationLabel', true)
                ->has('tabs', 0)
                ->where('channels.0.requires_tab', false)
            );

        // 2. Buscar hides Comanda tab & uses custom location label
        $this->get(route('attendances.search'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', true)
                ->where('locationLabel', 'Quarto')
                ->where('locationLabelPlural', 'Quartos')
                ->where('isCustomLocationLabel', true)
                ->has('tabs', 0)
            );

        // 3. Corrigir atendimento hides Comanda options & uses custom location label
        $this->get(route('attendances.correct'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', true)
                ->where('locationLabel', 'Quarto')
                ->where('isCustomLocationLabel', true)
                ->has('tabs', 0)
            );

        // 4. Novo Pedido (PreviewAttendant) masks requires_tab and sends empty tabs
        $this->get(route('attendances.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tabsEnabled', false)
                ->has('tabs', 0)
                ->where('channels.0.requires_tab', false)
            );

        // 5. Opening attendance without tab succeeds even though channel.requires_tab was true
        $this->post(route('attendances.store'), [
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $location->id,
            'stay' => true,
        ])->assertRedirect();

        $attendance = Attendance::query()->latest()->firstOrFail();
        $this->assertNull($attendance->tab_id);

        // 6. Taking an attendant order without tab succeeds
        $this->post(route('attendances.take-order'), [
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $location->id,
            'attendance_id' => $attendance->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertRedirect();

        // 7. Payment screen receives usesTabs = false and custom locationLabel
        $this->get(route('payment.show', $attendance))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('locationLabel', 'Quarto')
            );

        // 8. Dashboard & Daily Summary expose custom location label
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('control_panel.uses_tabs', false)
                ->where('control_panel.uses_locations', true)
                ->where('control_panel.location_label', 'Quarto')
                ->where('control_panel.location_label_plural', 'Quartos')
                ->where('control_panel.is_custom_location_label', true)
            );

        $this->get(route('dashboard.daily-summary'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('usesLocations', true)
                ->where('locationLabel', 'Quarto')
                ->where('locationLabelPlural', 'Quartos')
                ->where('isCustomLocationLabel', true)
            );
    }

    public function test_multiple_location_channels_use_generic_locais_and_distinct_map_tile_labels(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $mesaChannel = AttendanceChannel::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Mesa',
            'uses_service_location' => true,
        ]);
        $balcaoChannel = AttendanceChannel::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Balcão',
            'uses_service_location' => true,
        ]);

        ServiceLocation::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Mesa 1',
            'default_attendance_channel_id' => $mesaChannel->id,
        ]);
        ServiceLocation::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Balcão 1',
            'default_attendance_channel_id' => $balcaoChannel->id,
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('control_panel.location_label', 'Local')
                ->where('control_panel.location_label_plural', 'Locais')
                ->where('control_panel.is_custom_location_label', true)
                ->has('control_panel.tables.items', 2)
                ->where('control_panel.tables.items.0.short_label', 'Mesa 1')
                ->where('control_panel.tables.items.1.short_label', 'Balcão 1')
            );
    }

    public function test_venue_without_locations_or_tabs_disables_both_across_screens(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        VenueSettings::updateOrCreate(
            ['venue_id' => $venue->id],
            ['tabs_enabled' => false],
        );

        AttendanceChannel::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Delivery',
            'requires_tab' => false,
            'uses_service_location' => false,
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('control_panel.uses_tabs', false)
                ->where('control_panel.uses_locations', false)
                ->where('control_panel.location_label', null)
            );

        $this->get(route('attendances.search'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', false)
                ->where('initialTab', 'order')
            );
    }
}
