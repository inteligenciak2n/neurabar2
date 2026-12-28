<?php

namespace App\Http\Requests\Settings;

use App\Support\NotaFlows\CatalogoFiscalRegras;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AtualizarDadosFiscaisEmLoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $dados = $this->all();

        if (isset($dados['campos']) && is_array($dados['campos'])) {
            $dados['campos'] = CatalogoFiscalRegras::normalizar($dados['campos']);
        }

        $this->replace($dados);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $regras = [
            'alvos' => ['required', 'array', 'min:1', 'max:200'],
            'alvos.*.tipo' => ['required', 'string', Rule::in(['produto', 'combo'])],
            'alvos.*.id' => ['required', 'uuid'],
            'campos' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value)) {
                    $fail('Unknown fiscal field.');

                    return;
                }

                if (array_diff(array_keys($value), CatalogoFiscalRegras::CAMPOS_ITEM) !== []) {
                    $fail('Unknown fiscal field.');
                }
            }],
        ];

        foreach (CatalogoFiscalRegras::regrasItem() as $campo => $regrasCampo) {
            $regras['campos.'.$campo] = $regrasCampo;
        }

        return $regras;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return array_merge(
            CatalogoFiscalRegras::mensagens(),
            CatalogoFiscalRegras::mensagens('campos.'),
            [
                'alvos.required' => 'Select at least one item.',
                'alvos.min' => 'Select at least one item.',
                'alvos.max' => 'You can update at most 200 items at once.',
                'alvos.*.tipo.in' => 'Invalid item type.',
            ],
        );
    }
}
