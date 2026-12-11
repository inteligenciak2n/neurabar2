<?php

namespace App\Actions\Settings;

use App\Http\Requests\Settings\UpdateVenueSettingsRequest;
use App\Models\Settings\CoverChargeOption;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use App\Support\OperationalConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateVenueSettingsAction
{
    public function execute(Venue $venue, UpdateVenueSettingsRequest $request): VenueSettings
    {
        $validated = $request->validated();

        $settingsAttributes = Arr::only($validated, [
            'cover_charge',
            'service_fee_percent',
            'checkout_discount_enabled',
            'checkout_discount_max_amount',
            'checkout_discount_max_percent',
            'table_count',
        ]);

        $venueAttributes = Arr::only($validated, [
            'require_table',
            'require_tab',
            'require_location',
            'latitude',
            'longitude',
            'require_geolocation',
        ]);

        // Venue (saas) and VenueSettings (operational) live on different connections, so they can't share
        // a transaction; the Venue write goes first as it's the one that can fail on validation-level data.
        if ($venueAttributes !== []) {
            $venue->update($venueAttributes);
        }

        $settings = $settingsAttributes === []
            ? VenueSettings::firstOrNew(['venue_id' => $venue->id])
            : VenueSettings::updateOrCreate(['venue_id' => $venue->id], $settingsAttributes);

        if (array_key_exists('cover_charge_options', $validated)) {
            $this->syncCoverChargeOptions($venue, $validated['cover_charge_options'] ?? []);
        }

        return $settings;
    }

    /**
     * @param  list<array{id?: string|null, name?: string|null, amount?: mixed}>  $rows
     */
    private function syncCoverChargeOptions(Venue $venue, array $rows): void
    {
        $options = [];
        $seen = [];

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $key = mb_strtolower($name);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $options[] = [
                'id' => $row['id'] ?? null,
                'name' => $name,
                'amount' => $row['amount'] ?? 0,
            ];
        }

        DB::connection(OperationalConnection::current())->transaction(function () use ($venue, $options): void {
            $keepIds = [];

            foreach ($options as $index => $option) {
                $payload = [
                    'venue_id' => $venue->id,
                    'name' => $option['name'],
                    'amount' => $option['amount'],
                    'sort_order' => $index,
                ];

                $existing = $option['id']
                    ? CoverChargeOption::query()->whereKey($option['id'])->first()
                    : null;

                if ($existing) {
                    $existing->update($payload);
                    $keepIds[] = $existing->id;

                    continue;
                }

                $created = CoverChargeOption::query()->create($payload);
                $keepIds[] = $created->id;
            }

            $query = CoverChargeOption::query()->where('venue_id', $venue->id);

            if ($keepIds !== []) {
                $query->whereNotIn('id', $keepIds);
            }

            $query->delete();
        });
    }
}
