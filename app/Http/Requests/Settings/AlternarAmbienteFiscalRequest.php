<?php

namespace App\Http\Requests\Settings;

use App\Support\NotaFlowsMensagensFiscais;
use Illuminate\Foundation\Http\FormRequest;

class AlternarAmbienteFiscalRequest extends FormRequest
{
    /**
     * O papel é garantido pelo middleware `role:owner,general_manager` do grupo.
     */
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
            'ambiente' => ['required', 'string', 'in:homologacao,producao'],
            'confirmar' => ['required_if:ambiente,producao', 'accepted_if:ambiente,producao'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ambiente.required' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_invalido'),
            'ambiente.in' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_invalido'),
            'confirmar.required_if' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_confirmacao_ausente'),
            'confirmar.accepted_if' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_confirmacao_ausente'),
        ];
    }
}
