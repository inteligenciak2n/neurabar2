<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class SendVenueFiscalCertificateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'arquivo' => ['required', 'file', 'extensions:pfx,p12', 'max:100'],
            'senha' => ['required', 'string', 'min:1', 'max:128'],
        ];
    }
}
