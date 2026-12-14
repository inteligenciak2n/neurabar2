<?php

namespace Database\Factories\Payment;

use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Payment\TableCreditEntry;
use App\Models\Settings\ServiceLocation;
use App\Models\Tenant\Venue;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TableCreditEntry>
 */
class TableCreditEntryFactory extends Factory
{
    protected $model = TableCreditEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'service_location_id' => ServiceLocation::factory(),
            'attendance_id' => Attendance::factory(),
            'payment_id' => Payment::factory(),
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => fake()->randomFloat(2, 5, 50),
            'created_by' => User::factory(),
        ];
    }
}
