<?php

namespace App\Http\Requests\Payment;

use App\Enums\PaymentMethod;
use App\Models\Settings\CoverChargeOption;
use App\Rules\ValidTaxId;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('customer_document')) {
            return;
        }

        $valor = $this->input('customer_document');

        if (is_string($valor) && trim($valor) === '') {
            $this->merge(['customer_document' => null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer_document' => ['nullable', 'string', 'max:18', new ValidTaxId],
            'scope' => ['sometimes', 'in:table,tab'],
            'attendance_ids' => ['sometimes', 'array', 'min:1'],
            'attendance_ids.*' => ['required', 'uuid'],
            'return_attendance_id' => ['nullable', 'uuid'],
            'party_size' => ['nullable', 'integer', 'min:0'],
            'tab_party_sizes' => ['sometimes', 'array'],
            'tab_party_sizes.*' => ['integer', 'min:0'],
            'apply_cover' => ['sometimes', 'boolean'],
            'apply_service_fee' => ['sometimes', 'boolean'],
            'cover_quantities' => ['nullable', 'array'],
            'cover_quantities.*.id' => [
                'required',
                'uuid',
                Rule::exists(CoverChargeOption::class, 'id')->where('venue_id', app('tenant')->id),
            ],
            'cover_quantities.*.quantity' => ['required', 'integer', 'min:0'],
            'tab_cover_quantities' => ['sometimes', 'array'],
            'tab_cover_quantities.*' => ['array'],
            'tab_cover_quantities.*.*.id' => [
                'required',
                'uuid',
                Rule::exists(CoverChargeOption::class, 'id')->where('venue_id', app('tenant')->id),
            ],
            'tab_cover_quantities.*.*.quantity' => ['required', 'integer', 'min:0'],
            'tab_cover_amounts' => ['sometimes', 'array'],
            'tab_cover_amounts.*' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_reason' => ['nullable', 'string', 'max:255'],
            'methods' => ['present', 'array'],
            'methods.*.type' => ['required', Rule::enum(PaymentMethod::class)],
            'methods.*.amount' => ['required', 'numeric', 'min:0.01'],
            'methods.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
