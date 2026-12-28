<?php

namespace App\Http\Requests\Settings;

use App\Support\NotaFlows\CatalogoFiscalRegras;
use Illuminate\Foundation\Http\FormRequest;

class AtualizarPadroesCatalogoFiscalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $dados = $this->all();
        $presentes = array_intersect(CatalogoFiscalRegras::CAMPOS_PADROES, array_keys($dados));

        $this->merge(CatalogoFiscalRegras::normalizar(
            array_intersect_key($dados, array_flip($presentes)),
        ));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return CatalogoFiscalRegras::regrasPadroes();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return CatalogoFiscalRegras::mensagens();
    }
}
