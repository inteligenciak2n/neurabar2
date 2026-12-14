<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Events\Orders\OrderPlaced;
use App\Http\Requests\Orders\StoreAttendantOrderRequest;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\VenueCustomer;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use App\Support\OperationalConnection;
use App\Support\PhoneDigits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TakeAttendantOrderAction
{
    public function __construct(
        private PlaceOrderAction $placeOrder,
        private ResolveVenueCustomerAction $resolveCustomer,
        private PersistVenueCustomerAddressAction $persistAddress,
    ) {}

    public function execute(Venue $venue, StoreAttendantOrderRequest $request): Order
    {
        return $this->executeBatch($venue, $request)->last();
    }

    /**
     * @return Collection<int, Order>
     */
    public function executeBatch(Venue $venue, StoreAttendantOrderRequest $request): Collection
    {
        $entries = $this->normalizeEntries($request);
        $channel = AttendanceChannel::query()->findOrFail($request->validated('attendance_channel_id'));
        $requiresTab = VenueSettings::tabsEnabledForVenue($venue->id) && (bool) $channel->requires_tab;
        $catalogCache = $this->placeOrder->buildCatalogCache($entries);

        $orders = DB::connection(OperationalConnection::current())->transaction(
            function () use ($venue, $request, $entries, $channel, $requiresTab, $catalogCache): Collection {
                $attendanceIds = collect($entries)
                    ->pluck('attendance_id')
                    ->filter()
                    ->unique()
                    ->values();

                $tabIds = collect($entries)
                    ->pluck('tab_id')
                    ->filter()
                    ->unique()
                    ->values();

                $openById = $attendanceIds->isNotEmpty()
                    ? Attendance::query()->open()->whereIn('id', $attendanceIds)->get()->keyBy('id')
                    : collect();

                $openByTab = ($requiresTab && $tabIds->isNotEmpty())
                    ? Attendance::query()->open()->whereIn('tab_id', $tabIds)->get()->keyBy('tab_id')
                    : collect();

                $resolvedCustomer = null;
                $createdOrders = collect();

                foreach ($entries as $entry) {
                    $attendance = $this->resolveAttendanceForEntry(
                        venue: $venue,
                        channel: $channel,
                        requiresTab: $requiresTab,
                        request: $request,
                        attendanceId: $entry['attendance_id'],
                        tabId: $entry['tab_id'],
                        openById: $openById,
                        openByTab: $openByTab,
                        resolvedCustomer: $resolvedCustomer,
                    );

                    $this->syncDeliveryAddress($venue, $attendance, $channel, $request);

                    $order = $this->placeOrder->createOrder(
                        attendance: $attendance,
                        items: $entry['items'],
                        combos: $entry['combos'],
                        createdBy: $request->user()?->id,
                        dispatchEvent: false,
                        catalogCache: $catalogCache,
                        withinTransaction: true,
                    );

                    $order->setRelation('attendance', $attendance);
                    $createdOrders->push($order);
                }

                return $createdOrders;
            },
        );

        foreach ($orders as $order) {
            event(new OrderPlaced($order->loadMissing('attendance')));
        }

        return $orders;
    }

    /**
     * @return array<int, array{
     *     attendance_id: string|null,
     *     tab_id: string|null,
     *     items: array<int, array<string, mixed>>,
     *     combos: array<int, array<string, mixed>>
     * }>
     */
    private function normalizeEntries(StoreAttendantOrderRequest $request): array
    {
        if (! $request->isBatch()) {
            return [[
                'attendance_id' => $request->validated('attendance_id'),
                'tab_id' => $request->validated('tab_id'),
                'items' => $request->validated('items') ?? [],
                'combos' => $request->validated('combos') ?? [],
            ]];
        }

        return collect($request->validated('orders') ?? [])
            ->map(fn (array $entry): array => [
                'attendance_id' => $entry['attendance_id'] ?? null,
                'tab_id' => $entry['tab_id'] ?? null,
                'items' => $entry['items'] ?? [],
                'combos' => $entry['combos'] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, Attendance>  $openById
     * @param  Collection<string, Attendance>  $openByTab
     * @param  array{0: VenueCustomer|null, 1: string|null}|null  $resolvedCustomer
     */
    private function resolveAttendanceForEntry(
        Venue $venue,
        AttendanceChannel $channel,
        bool $requiresTab,
        StoreAttendantOrderRequest $request,
        ?string $attendanceId,
        ?string $tabId,
        Collection $openById,
        Collection $openByTab,
        ?array &$resolvedCustomer,
    ): Attendance {
        if ($attendanceId && $openById->has($attendanceId)) {
            $existing = $openById->get($attendanceId);

            if (! $requiresTab || ! $tabId || (string) $existing->tab_id === (string) $tabId) {
                return $existing;
            }
        }

        $serviceLocationId = $request->validated('service_location_id');

        if ($requiresTab) {
            if (! $tabId) {
                throw ValidationException::withMessages([
                    'tab_id' => 'A tab is required for this channel.',
                ]);
            }

            if ($openByTab->has($tabId)) {
                $openOnTab = $openByTab->get($tabId);

                if ($openOnTab->service_location_id === null && $serviceLocationId && $channel->uses_service_location) {
                    $openOnTab->update(['service_location_id' => $serviceLocationId]);
                }

                return $openOnTab;
            }
        }

        if ($resolvedCustomer === null) {
            $resolvedCustomer = $this->resolveCustomerPayload($venue, $channel, $request);
        }

        [$customer, $identifier] = $resolvedCustomer;

        $attendance = Attendance::query()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'tab_id' => $requiresTab ? $tabId : null,
            'customer_identifier' => $identifier,
            'venue_customer_id' => $customer?->id,
            'service_location_id' => $serviceLocationId,
            'party_size' => $request->validated('party_size') ?? 1,
            'status' => AttendanceStatus::Open,
            'created_by' => $request->user()->id,
        ]);

        if ($requiresTab && $tabId) {
            $openByTab->put($tabId, $attendance);
        }

        return $attendance;
    }

    /**
     * @return array{0: VenueCustomer|null, 1: string|null}
     */
    private function resolveCustomerPayload(
        Venue $venue,
        AttendanceChannel $channel,
        StoreAttendantOrderRequest $request,
    ): array {
        $name = trim((string) ($request->validated('customer_name') ?? ''));
        $phone = PhoneDigits::normalize($request->validated('customer_phone'));

        if ($channel->requires_customer_identifier) {
            if ($name === '') {
                throw ValidationException::withMessages([
                    'customer_name' => 'Name is required for this channel.',
                ]);
            }

            if (! PhoneDigits::isValid($phone)) {
                throw ValidationException::withMessages([
                    'customer_phone' => 'Phone with area code is required for this channel.',
                ]);
            }
        }

        if ($name === '' || ! PhoneDigits::isValid($phone)) {
            $fallback = trim((string) ($request->validated('customer_identifier') ?? ''));

            return [null, $fallback !== '' ? $fallback : null];
        }

        $customer = $this->resolveCustomer->execute($venue, $name, $phone);

        return [$customer, $name];
    }

    private function syncDeliveryAddress(
        Venue $venue,
        Attendance $attendance,
        AttendanceChannel $channel,
        StoreAttendantOrderRequest $request,
    ): void {
        $payload = $request->validated('delivery_address') ?? [];
        $this->assertDeliveryAddress($channel, is_array($payload) ? $payload : []);

        $customer = $attendance->venueCustomer;
        $name = trim((string) ($request->validated('customer_name') ?? ''));
        $phone = PhoneDigits::normalize($request->validated('customer_phone'));

        if (! $customer && $name !== '' && PhoneDigits::isValid($phone)) {
            $customer = $this->resolveCustomer->execute($venue, $name, $phone);
            $attendance->forceFill([
                'venue_customer_id' => $customer->id,
                'customer_identifier' => $name,
            ])->save();
        }

        if (! $customer) {
            return;
        }

        $zip = preg_replace('/\D+/', '', (string) ($payload['zip_code'] ?? '')) ?? '';
        $street = trim((string) ($payload['street'] ?? ''));
        $number = trim((string) ($payload['number'] ?? ''));

        if (strlen($zip) !== 8 || $street === '' || $number === '') {
            return;
        }

        $this->persistAddress->execute($customer, $attendance, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertDeliveryAddress(AttendanceChannel $channel, array $payload): void
    {
        if ($channel->uses_service_location || ! $channel->requires_customer_identifier) {
            return;
        }

        $zip = preg_replace('/\D+/', '', (string) ($payload['zip_code'] ?? '')) ?? '';
        $street = trim((string) ($payload['street'] ?? ''));
        $number = trim((string) ($payload['number'] ?? ''));

        if (strlen($zip) !== 8) {
            throw ValidationException::withMessages([
                'delivery_address.zip_code' => 'ZIP code is required for this channel.',
            ]);
        }

        if ($street === '') {
            throw ValidationException::withMessages([
                'delivery_address.street' => 'Street is required for this channel.',
            ]);
        }

        if ($number === '') {
            throw ValidationException::withMessages([
                'delivery_address.number' => 'Number is required for this channel.',
            ]);
        }

        if (trim((string) ($payload['neighborhood'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'delivery_address.neighborhood' => 'Neighborhood is required for this channel.',
            ]);
        }
    }
}
