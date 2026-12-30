<?php

namespace App\Http\Requests\FiscalNote;

use App\Rules\ValidTaxId;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validação da correção do CPF/CNPJ do consumidor (T11.4, D6).
 *
 * A autorização de papel é imposta pelo middleware do grupo `fiscal-note`.
 */
final class AtualizarDocumentoConsumidorRequest extends FormRequest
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

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'customer_document' => ['nullable', 'string', 'max:18', new ValidTaxId],
        ];
    }
}
