<?php

namespace App\Http\Requests\Payment;

use App\Enums\PaymentMethod;
use App\Models\Settings\CoverChargeOption;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope' => ['sometimes', 'in:table,tab'],
            'return_attendance_id' => ['nullable', 'uuid'],
            'party_size' => ['nullable', 'integer', 'min:0'],
            'apply_cover' => ['sometimes', 'boolean'],
            'apply_service_fee' => ['sometimes', 'boolean'],
            'cover_quantities' => ['nullable', 'array'],
            'cover_quantities.*.id' => [
                'required',
                'uuid',
                Rule::exists(CoverChargeOption::class, 'id')->where('venue_id', app('tenant')->id),
            ],
            'cover_quantities.*.quantity' => ['required', 'integer', 'min:0'],
            'methods' => ['required', 'array', 'min:1'],
            'methods.*.type' => ['required', Rule::enum(PaymentMethod::class)],
            'methods.*.amount' => ['required', 'numeric', 'min:0.01'],
            'methods.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
