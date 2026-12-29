<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class AtualizarGatilhosNfceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nfce_gatilho_salao' => ['required', 'string', 'in:manual,automatico'],
            'nfce_gatilho_delivery' => ['required', 'string', 'in:manual,automatico'],
        ];
    }
}
