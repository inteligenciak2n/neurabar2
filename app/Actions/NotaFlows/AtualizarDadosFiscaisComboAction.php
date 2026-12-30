<?php

namespace App\Actions\NotaFlows;

use App\Models\Menu\Combo;
use App\Services\Audit\AuditLogger;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Única escrita dos 7 campos fiscais do combo (T4.7, D9, D13).
 */
final class AtualizarDadosFiscaisComboAction
{
    /**
     * @param  array<string, mixed>  $dados
     */
    public function execute(Combo $combo, array $dados): Combo
    {
        $before = $this->valoresFiscais($combo);

        $atributos = $this->filtrados($dados);

        if ($atributos !== []) {
            $combo->forceFill($atributos)->save();
            $combo = $combo->refresh();
        }

        $after = $this->valoresFiscais($combo);

        AuditLogger::record('notaflows.catalogo_fiscal.combo_atualizado', $combo, $before, $after);

        return $combo;
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function filtrados(array $dados): array
    {
        $atributos = [];

        foreach (CatalogoFiscalRegras::CAMPOS_ITEM as $campo) {
            if (array_key_exists($campo, $dados)) {
                $atributos[$campo] = $dados[$campo];
            }
        }

        return $atributos;
    }

    /**
     * @return array<string, mixed>
     */
    private function valoresFiscais(Model $model): array
    {
        $atributos = $model->getAttributes();
        $valores = [
            'id' => (string) $model->getKey(),
            'nome' => (string) $model->getAttribute('name'),
        ];

        foreach (CatalogoFiscalRegras::CAMPOS_ITEM as $campo) {
            $valor = $atributos[$campo] ?? null;

            if ($valor instanceof BackedEnum) {
                $valor = $valor->value;
            }

            $valores[$campo] = $valor;
        }

        return $valores;
    }
}
