<?php

namespace App\Http\Requests\FiscalNote;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validação da justificativa de cancelamento de NFC-e (T7.5, D6).
 *
 * A autorização de papel é imposta pelo middleware do grupo `fiscal-note`.
 */
final class CancelarNfceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $justificativa = $this->input('justificativa');

        if (is_string($justificativa)) {
            $this->merge(['justificativa' => trim($justificativa)]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'justificativa' => ['required', 'string', 'min:15', 'max:255', 'regex:/^[^\r\n]+$/'],
        ];
    }
}
