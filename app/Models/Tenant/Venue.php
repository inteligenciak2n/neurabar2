<?php

namespace App\Models\Tenant;

use App\Enums\ModuleStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Menu\Menu;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Orders\Attendance;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\DeliveryFeeZone;
use App\Models\Settings\KitchenStation;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Settings\TabSeries;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Settings\VenueSettings;
use App\Models\User;
use App\Models\UserVenue;
use App\Services\VenueModuleCache;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class Venue extends Model
{
    use HasFactory;
    use HasUuids;

    protected $connection = 'saas';

    protected $fillable = [
        'corporation_id',
        'affiliate_code_id',
        'name',
        'description',
        'tax_id',
        'phone',
        'whatsapp_agent',
        'street',
        'number',
        'complement',
        'neighborhood',
        'city',
        'state',
        'zip_code',
        'timezone',
        'active',
        'require_table',
        'require_tab',
        'require_location',
        'evolution_api_url',
        'evolution_api_key',
        'evolution_api_instance',
        'logo_url',
        'latitude',
        'longitude',
        'require_geolocation',
        'billing_address_json',
        'billing_email',
        'billing_phone',
    ];

    protected $hidden = [
        'evolution_api_key',
        'evolution_api_instance',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'require_table' => 'boolean',
            'require_tab' => 'boolean',
            'require_location' => 'boolean',
            'require_geolocation' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_venue')
            ->using(UserVenue::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function settings(): HasOne
    {
        return $this->hasOne(VenueSettings::class);
    }

    public function fiscalSettings(): HasOne
    {
        return $this->hasOne(VenueFiscalSettings::class);
    }

    public function notaFlowsOrganizacao(): HasOne
    {
        return $this->hasOne(NotaFlowsOrganizacao::class);
    }

    public function kitchenStations(): HasMany
    {
        return $this->hasMany(KitchenStation::class);
    }

    public function preparationStatuses(): HasMany
    {
        return $this->hasMany(PreparationStatus::class)->orderBy('sort_order');
    }

    public function initialStatus(): HasOne
    {
        return $this->hasOne(PreparationStatus::class)->where('is_initial', true);
    }

    public function finalStatus(): HasOne
    {
        return $this->hasOne(PreparationStatus::class)->where('is_final', true);
    }

    public function serviceLocations(): HasMany
    {
        return $this->hasMany(ServiceLocation::class);
    }

    public function attendanceChannels(): HasMany
    {
        return $this->hasMany(AttendanceChannel::class)->orderBy('sort_order')->orderBy('name');
    }

    public function tabSeries(): HasMany
    {
        return $this->hasMany(TabSeries::class)->orderBy('prefix');
    }

    public function tabs(): HasMany
    {
        return $this->hasMany(Tab::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(VenueSubscription::class)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trial, SubscriptionStatus::PastDue])
            ->where(function ($query): void {
                $query->whereNull('ended_at')->orWhere('ended_at', '>=', now());
            })
            ->latest('started_at');
    }

    public function modules(): HasMany
    {
        return $this->hasMany(VenueModule::class);
    }

    public function activeModules(): array
    {
        return VenueModuleCache::remember($this, function (): array {
            return $this->modules()
                ->whereIn('status', [ModuleStatus::Active, ModuleStatus::Trial])
                ->where(function ($query): void {
                    $query->whereNull('ended_at')->orWhere('ended_at', '>=', now());
                })
                ->pluck('module_code')
                ->all();
        });
    }

    public function activeModuleCodes(): Collection
    {
        return collect($this->activeModules());
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(VenueUsageRecord::class);
    }

    public function planAssignments(): HasMany
    {
        return $this->hasMany(VenuePlanAssignment::class);
    }

    public function planChangeRequests(): HasMany
    {
        return $this->hasMany(VenuePlanChangeRequest::class);
    }

    public function menus(): HasMany
    {
        return $this->hasMany(Menu::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function deliveryFeeZones(): HasMany
    {
        return $this->hasMany(DeliveryFeeZone::class);
    }

    public function storedLogoPath(): ?string
    {
        $value = $this->getRawOriginal('logo_url');

        if (! is_string($value) || $value === '') {
            return null;
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, '/')) {
            return null;
        }

        return $value;
    }

    public function logoFileContents(): ?string
    {
        $path = $this->storedLogoPath();

        if ($path !== null) {
            if (! Storage::disk('public')->exists($path)) {
                return null;
            }

            return Storage::disk('public')->get($path);
        }

        $url = $this->getRawOriginal('logo_url');

        if (! is_string($url) || $url === '') {
            return null;
        }

        $contents = @file_get_contents($url);

        return $contents === false ? null : $contents;
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(function (?string $value): ?string {
            if ($value === null || $value === '') {
                return null;
            }

            if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, '/')) {
                return $value;
            }

            return Storage::disk('public')->url($value);
        });
    }
}
