<?php

namespace App\Http\Requests\Platform;

use App\Enums\ProfileEnum;
use Illuminate\Foundation\Http\FormRequest;

class ProvisionarNotaFlowsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->profile === ProfileEnum::SuperAdmin;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'usuario_nome' => ['nullable', 'string', 'max:255', 'required_with:usuario_email'],
            'usuario_email' => ['nullable', 'email', 'max:255', 'required_with:usuario_nome'],
        ];
    }
}
