<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class SetVenueFiscalCscRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'csc_id' => ['required', 'string', 'max:6', 'regex:/^[A-Za-z0-9]+$/'],
            'csc_codigo' => ['required', 'string', 'min:1', 'max:64'],
        ];
    }
}
