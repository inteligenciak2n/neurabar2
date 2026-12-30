<?php

namespace App\Actions\NotaFlows;

use App\Models\Menu\Product;
use App\Services\Audit\AuditLogger;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Única escrita dos 7 campos fiscais do produto (T4.7, D9, D13).
 */
final class AtualizarDadosFiscaisProdutoAction
{
    /**
     * @param  array<string, mixed>  $dados
     */
    public function execute(Product $product, array $dados): Product
    {
        $before = $this->valoresFiscais($product);

        $atributos = $this->filtrados($dados);

        if ($atributos !== []) {
            $product->forceFill($atributos)->save();
            $product = $product->refresh();
        }

        $after = $this->valoresFiscais($product);

        AuditLogger::record('notaflows.catalogo_fiscal.produto_atualizado', $product, $before, $after);

        return $product;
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
