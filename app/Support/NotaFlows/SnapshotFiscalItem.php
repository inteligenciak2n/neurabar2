<?php

namespace App\Support\NotaFlows;

use App\Models\Orders\OrderItem;
use InvalidArgumentException;

/**
 * Contrato do snapshot fiscal por item (T4.5, D6, D8, D10).
 */
final class SnapshotFiscalItem
{
    public const VERSAO = 1;

    public const ESCALA_VALOR = 4;

    public const ESCALA_DESCONTO = 2;

    /**
     * `unit_price` + soma de `extra_price_snapshot` dos adicionais (por unidade).
     */
    public static function valorUnitarioComAdicionais(OrderItem $item): string
    {
        $item->loadMissing('modifiers');

        $total = $item->unit_price === null ? '0' : (string) $item->unit_price;

        foreach ($item->modifiers as $modificador) {
            $total = bcadd($total, (string) $modificador->extra_price_snapshot, self::ESCALA_VALOR);
        }

        return bcadd($total, '0', self::ESCALA_VALOR);
    }

    /**
     * Monta o item do payload `POST /v1/nfce` a partir do snapshot gravado.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function paraItemEmissao(
        array $snapshot,
        int $quantidade,
        string $valorUnitario,
        string $desconto = '0.00',
    ): array {
        if (($snapshot['versao'] ?? null) !== self::VERSAO) {
            throw new InvalidArgumentException('Unsupported fiscal snapshot version.');
        }

        if ($quantidade < 1) {
            throw new InvalidArgumentException('The quantity must be at least 1.');
        }

        $item = [
            'codigo' => (string) $snapshot['codigo'],
            'descricao' => (string) $snapshot['descricao'],
            'ncm' => (string) $snapshot['ncm'],
            'cfop' => (string) $snapshot['cfop'],
            'unidade' => (string) $snapshot['unidade'],
            'quantidade' => $quantidade.'.0000',
            'valor_unitario' => bcadd($valorUnitario === '' ? '0' : $valorUnitario, '0', self::ESCALA_VALOR),
            'desconto' => bcadd($desconto === '' ? '0' : $desconto, '0', self::ESCALA_DESCONTO),
        ];

        if (isset($snapshot['gtin']) && is_string($snapshot['gtin']) && $snapshot['gtin'] !== '') {
            $item['gtin'] = $snapshot['gtin'];
        }

        $item['tributacao'] = $snapshot['tributacao'];

        return $item;
    }
}
