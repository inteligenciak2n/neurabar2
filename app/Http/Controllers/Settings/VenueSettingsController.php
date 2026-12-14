<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Settings\UpdateVenueSettingsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateVenueSettingsRequest;
use App\Models\Settings\CoverChargeOption;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class VenueSettingsController extends Controller
{
    public function edit(): Response
    {
        $venue = app('tenant');

        return Inertia::render('Settings/General', [
            'settings' => $venue->settings,
            'coverChargeOptions' => CoverChargeOption::query()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'amount']),
            'suggestedCoverOptions' => CoverChargeOption::SUGGESTED_NAMES,
            'venue' => $venue->only([
                'require_table',
                'require_tab',
                'require_location',
                'latitude',
                'longitude',
                'require_geolocation',
            ]),
        ]);
    }

    public function update(UpdateVenueSettingsRequest $request, UpdateVenueSettingsAction $action): RedirectResponse
    {
        $venue = app('tenant');

        $action->execute($venue, $request);

        return back()->with('success', 'Settings updated successfully.');
    }
}
