<?php

namespace App\Http\Requests\Orders;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttendanceCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['move_to_tab', 'move_to_table', 'cancel_items'])],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['required', 'uuid'],
            'target_attendance_id' => ['nullable', 'uuid'],
            'target_tab_id' => ['nullable', 'uuid'],
            'target_service_location_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
