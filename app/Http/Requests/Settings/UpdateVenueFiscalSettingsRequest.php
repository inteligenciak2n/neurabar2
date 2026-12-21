<?php

namespace App\Http\Requests\Settings;

use App\Rules\CodigoMunicipioDaUf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateVenueFiscalSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('cep') || ! is_string($this->input('cep'))) {
            return;
        }

        $this->merge([
            'cep' => preg_replace('/\D+/', '', (string) $this->input('cep')) ?? '',
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'razao_social' => ['required', 'string', 'max:255'],
            'nome_fantasia' => ['nullable', 'string', 'max:255'],
            'inscricao_estadual' => ['required', 'string', 'max:20', 'regex:/^(\d{2,14}|ISENTO)$/'],
            'crt' => ['required', 'integer', 'in:1,3'],
            'regime_pis_cofins' => ['nullable', 'required_if:crt,3', 'in:cumulativo,nao_cumulativo'],
            'uf' => ['required', 'string', Rule::in(CodigoMunicipioDaUf::ufs())],
            'codigo_municipio' => ['required', 'digits:7', new CodigoMunicipioDaUf],
            'municipio' => ['required', 'string', 'max:120'],
            'logradouro' => ['required', 'string', 'max:255'],
            'numero' => ['required', 'string', 'max:20'],
            'bairro' => ['required', 'string', 'max:120'],
            'complemento' => ['nullable', 'string', 'max:120'],
            'cep' => ['required', 'digits:8'],
            'telefone' => ['nullable', 'digits_between:8,13'],
            'serie_nfce' => ['sometimes', 'integer', 'min:0', 'max:889'],
            'ultimo_numero_nfce' => ['sometimes', 'integer', 'min:0', 'max:999999999'],
        ];
    }
}
