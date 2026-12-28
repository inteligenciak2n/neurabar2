<?php

namespace App\Actions\NotaFlows;

use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Services\Audit\AuditLogger;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Aplica os campos fiscais em lote na conexão operacional com atomicidade (T4.7, D14).
 */
final class AtualizarDadosFiscaisEmLoteAction
{
    /**
     * @param  list<array{tipo: string, id: string}>  $alvos
     * @param  array<string, mixed>  $campos
     */
    public function execute(array $alvos, array $campos): int
    {
        $filtrados = $this->filtrados($campos);

        if ($alvos === [] || $filtrados === []) {
            return 0;
        }

        $conexao = OperationalConnection::current();

        $alterados = DB::connection($conexao)->transaction(function () use ($alvos, $filtrados): int {
            $alterados = 0;

            foreach ($alvos as $alvo) {
                $tipo = (string) ($alvo['tipo'] ?? '');
                $id = (string) ($alvo['id'] ?? '');

                $modelo = match ($tipo) {
                    'produto' => Product::query()->findOrFail($id),
                    'combo' => Combo::query()->findOrFail($id),
                    default => throw new InvalidArgumentException("Unknown target type: {$tipo}."),
                };

                $modelo->forceFill($filtrados)->save();
                $alterados++;
            }

            return $alterados;
        });

        $ids = array_slice(array_map(
            static fn (array $alvo): ?string => isset($alvo['id']) ? (string) $alvo['id'] : null,
            $alvos,
        ), 0, 50);

        AuditLogger::record('notaflows.catalogo_fiscal.lote_atualizado', null, null, [
            'campos' => $filtrados,
            'quantidade' => $alterados,
            'ids' => $ids,
        ]);

        return $alterados;
    }

    /**
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    private function filtrados(array $campos): array
    {
        $atributos = [];

        foreach (CatalogoFiscalRegras::CAMPOS_ITEM as $campo) {
            if (array_key_exists($campo, $campos)) {
                $atributos[$campo] = $campos[$campo];
            }
        }

        return $atributos;
    }
}
