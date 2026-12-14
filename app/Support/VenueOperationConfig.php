<?php

namespace App\Support;

use App\Models\Orders\Attendance;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Settings\VenueSettings;
use Illuminate\Support\Collection;

class VenueOperationConfig
{
    public function __construct(
        public readonly bool $tabsEnabled,
        public readonly bool $usesTabs,
        public readonly bool $usesLocations,
        public readonly ?string $locationLabel,
        public readonly ?string $locationLabelPlural,
        public readonly bool $isCustomLocationLabel,
    ) {}

    /**
     * @param  Collection<int, AttendanceChannel>|null  $channels
     * @param  Collection<int, ServiceLocation>|null  $serviceLocations
     * @param  Collection<int, Tab>|null  $tabs
     * @param  Collection<int, Attendance>|null  $openAttendances
     */
    public static function forVenue(
        string $venueId,
        ?Collection $channels = null,
        ?Collection $serviceLocations = null,
        ?Collection $tabs = null,
        ?Collection $openAttendances = null,
    ): self {
        $tabsEnabled = VenueSettings::tabsEnabledForVenue($venueId);

        $channels ??= AttendanceChannel::withoutGlobalScopes()
            ->where('venue_id', $venueId)
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'requires_tab', 'uses_service_location']);

        $serviceLocations ??= ServiceLocation::withoutGlobalScopes()
            ->where('venue_id', $venueId)
            ->where('active', true)
            ->get(['id', 'name', 'default_attendance_channel_id']);

        $hasActiveTabs = $tabs !== null
            ? $tabs->isNotEmpty()
            : Tab::query()->where('venue_id', $venueId)->where('active', true)->exists();

        $hasOpenTabs = $openAttendances !== null
            && $openAttendances->contains(fn (Attendance $attendance): bool => $attendance->hasTab());

        $hasOpenLocations = $openAttendances !== null
            && $openAttendances->contains(fn (Attendance $attendance): bool => $attendance->service_location_id !== null);

        $usesTabs = ($tabsEnabled && ($hasActiveTabs || $channels->contains('requires_tab', true)))
            || $hasOpenTabs;

        $locationChannels = $channels->filter(fn (AttendanceChannel $ch): bool => (bool) $ch->uses_service_location)->values();

        $usesLocations = $serviceLocations->isNotEmpty()
            || $locationChannels->isNotEmpty()
            || $hasOpenLocations;

        [$label, $plural, $isCustom] = self::resolveLocationLabels($locationChannels, $serviceLocations, $usesLocations);

        return new self(
            tabsEnabled: $tabsEnabled,
            usesTabs: $usesTabs,
            usesLocations: $usesLocations,
            locationLabel: $label,
            locationLabelPlural: $plural,
            isCustomLocationLabel: $isCustom,
        );
    }

    /**
     * @param  Collection<int, AttendanceChannel>  $locationChannels
     * @param  Collection<int, ServiceLocation>  $serviceLocations
     * @return array{0: string|null, 1: string|null, 2: bool}
     */
    private static function resolveLocationLabels(
        Collection $locationChannels,
        Collection $serviceLocations,
        bool $usesLocations,
    ): array {
        if (! $usesLocations) {
            return [null, null, false];
        }

        $channelIdsWithLocations = $serviceLocations
            ->pluck('default_attendance_channel_id')
            ->filter()
            ->map(fn ($id): string => (string) $id)
            ->unique()
            ->values();

        $populatedChannels = $locationChannels
            ->filter(fn (AttendanceChannel $ch): bool => $channelIdsWithLocations->contains((string) $ch->id))
            ->values();

        $candidates = $populatedChannels->isNotEmpty() ? $populatedChannels : $locationChannels;

        if ($candidates->count() === 1) {
            $rawName = trim((string) $candidates->first()->name);
            if ($rawName !== '') {
                $plural = self::pluralizePortugueseLabel($rawName);
                $lower = mb_strtolower($rawName);
                $isCustom = ! in_array($lower, ['mesa', 'mesas', 'table', 'tables'], true);

                return [$rawName, $plural, $isCustom];
            }
        }

        if ($candidates->count() > 1) {
            return ['Local', 'Locais', true];
        }

        return ['Mesa', 'Mesas', false];
    }

    public static function pluralizePortugueseLabel(string $label): string
    {
        $trimmed = trim($label);
        if ($trimmed === '') {
            return '';
        }

        $lower = mb_strtolower($trimmed);

        if (str_ends_with($lower, 's')) {
            return $trimmed;
        }

        if (str_ends_with($lower, 'ão')) {
            return mb_substr($trimmed, 0, -2).'ões';
        }

        if (str_ends_with($lower, 'al') || str_ends_with($lower, 'el') || str_ends_with($lower, 'ol') || str_ends_with($lower, 'ul')) {
            return mb_substr($trimmed, 0, -1).'is';
        }

        if (str_ends_with($lower, 'r') || str_ends_with($lower, 'z')) {
            return $trimmed.'es';
        }

        return $trimmed.'s';
    }
}
