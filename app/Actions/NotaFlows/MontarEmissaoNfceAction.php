<?php

namespace App\Actions\NotaFlows;

use App\Enums\AttendanceStatus;
use App\Enums\CanalFiscal;
use App\Enums\FulfillmentType;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Exceptions\NotaFlows\EmissaoNfceBloqueadaException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Rules\ValidTaxId;
use App\Support\NotaFlows\MontagemEmissao;
use App\Support\NotaFlows\RateioFiscal;
use App\Support\NotaFlows\SnapshotFiscalItem;
use App\Support\NotaFlows\TPagMapeamento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Mapper comanda -> EmissaoRequest `POST /v1/nfce` (T5.3, D1, D6, D7).
 *
 * Função pura: não persiste, não lê `app('tenant')` e não chama HTTP.
 */
final class MontarEmissaoNfceAction
{
    public function __construct(
        private readonly MontarSnapshotFiscalItemAction $montarSnapshot,
    ) {}

    public function execute(Attendance $attendance, VenueFiscalSettings $settings): MontagemEmissao
    {
        $attendance->loadMissing([
            'orders.items.modifiers',
            'payment.paymentItems',
            'deliveryOrder',
        ]);

        $payment = $attendance->payment;

        if ($attendance->status !== AttendanceStatus::Closed) {
            throw new EmissaoNfceBloqueadaException('comanda_nao_fechada');
        }

        if ($payment === null || ! $payment->isSettled()) {
            throw new EmissaoNfceBloqueadaException('pagamento_nao_liquidado');
        }

        $emitente = $settings->emitente_referencia;

        if (! is_string($emitente) || trim($emitente) === '' || ! Str::isUuid($emitente)
            || $settings->serie_nfce === null) {
            throw new EmissaoNfceBloqueadaException('venue_fiscal_incompleto');
        }

        $itens = $this->itensOrdenados($attendance);

        if ($itens->isEmpty()) {
            throw new EmissaoNfceBloqueadaException('comanda_sem_itens');
        }

        try {
            $snapshots = $this->montarSnapshot->executeParaTodos($itens, $settings);
        } catch (CatalogoFiscalIncompletoException $e) {
            throw new EmissaoNfceBloqueadaException(
                'catalogo_fiscal_incompleto',
                ['pendencias' => $e->pendencias()],
                $e,
            );
        }

        $brutos = [];
        $quantidades = [];

        foreach ($itens as $item) {
            $quantidades[(string) $item->getKey()] = (int) $item->quantity;
            $unitario = SnapshotFiscalItem::valorUnitarioComAdicionais($item);
            $brutoReais = bcmul($unitario, (string) $item->quantity, SnapshotFiscalItem::ESCALA_VALOR);
            $brutos[] = RateioFiscal::centavosDe($brutoReais);
        }

        $itemsTotalCentavos = RateioFiscal::centavosDe((string) $payment->items_total);

        if (array_sum($brutos) !== $itemsTotalCentavos) {
            throw new EmissaoNfceBloqueadaException('pagamento_consolidado');
        }

        $ajusteCentavos = RateioFiscal::centavosDe((string) $payment->cover_charge_total)
            + RateioFiscal::centavosDe((string) $payment->service_fee_total)
            + RateioFiscal::centavosDe((string) $payment->delivery_fee_total)
            - RateioFiscal::centavosDe((string) $payment->discount_amount);

        try {
            $linhas = RateioFiscal::ratear($brutos, $ajusteCentavos);
        } catch (InvalidArgumentException $e) {
            throw new EmissaoNfceBloqueadaException('item_sem_valor', [], $e);
        }

        $grandTotalCentavos = RateioFiscal::centavosDe((string) $payment->grand_total);

        if (array_sum($linhas) !== $grandTotalCentavos) {
            throw new EmissaoNfceBloqueadaException('totais_inconsistentes');
        }

        foreach ($linhas as $linha) {
            if ($linha <= 0) {
                throw new EmissaoNfceBloqueadaException('item_sem_valor');
            }
        }

        $itensPayload = [];

        foreach ($itens->values() as $indice => $item) {
            $id = (string) $item->getKey();
            $snapshot = $snapshots[$id] ?? null;

            if (! is_array($snapshot)) {
                throw new EmissaoNfceBloqueadaException('catalogo_fiscal_incompleto');
            }

            $linha = RateioFiscal::linhaDeEmissao($linhas[$indice], $quantidades[$id]);

            $itensPayload[] = SnapshotFiscalItem::paraItemEmissao(
                $snapshot,
                $quantidades[$id],
                RateioFiscal::formatarCentavos($linha['valorUnitarioCentavos'], SnapshotFiscalItem::ESCALA_VALOR),
                RateioFiscal::formatarCentavos($linha['descontoCentavos'], SnapshotFiscalItem::ESCALA_DESCONTO),
            );
        }

        try {
            $grupos = TPagMapeamento::agrupar($payment->paymentItems);
        } catch (InvalidArgumentException $e) {
            throw new EmissaoNfceBloqueadaException('forma_pagamento_sem_tpag', [], $e);
        }

        if ($grupos === []) {
            throw new EmissaoNfceBloqueadaException('pagamento_insuficiente');
        }

        $trocoCentavos = RateioFiscal::centavosDe((string) ($payment->change_amount ?? '0'));
        $somaPagamentos = array_sum(array_column($grupos, 'centavos'));
        $liquido = $somaPagamentos - $trocoCentavos;

        if ($liquido > $grandTotalCentavos) {
            throw new EmissaoNfceBloqueadaException('pagamento_excede_total');
        }

        if ($liquido < $grandTotalCentavos) {
            throw new EmissaoNfceBloqueadaException('pagamento_insuficiente');
        }

        if ($trocoCentavos > 0) {
            $dinheiro = 0;

            foreach ($grupos as $grupo) {
                if ($grupo['dinheiro']) {
                    $dinheiro += $grupo['centavos'];
                }
            }

            if ($dinheiro < $trocoCentavos) {
                throw new EmissaoNfceBloqueadaException('troco_sem_pagamento_dinheiro');
            }
        }

        [$canal, $presenca] = $this->canalEPresenca($attendance);

        $payload = [
            'emitente' => $emitente,
            'serie' => (int) $settings->serie_nfce,
            'natureza_operacao' => FiscalNote::NATUREZA_OPERACAO,
            'itens' => $itensPayload,
            'pagamentos' => array_map(
                static fn (array $grupo): array => [
                    'forma' => $grupo['forma'],
                    'valor' => RateioFiscal::formatarCentavos($grupo['centavos'], 2),
                ],
                $grupos,
            ),
            'valor_total' => RateioFiscal::formatarCentavos($grandTotalCentavos, 2),
            'troco' => RateioFiscal::formatarCentavos($trocoCentavos, 2),
            'presenca' => $presenca,
        ];

        if ($attendance->customer_document !== null) {
            $payload['destinatario'] = $this->destinatario($attendance, $canal);
        }

        return new MontagemEmissao(
            payload: $payload,
            snapshots: $snapshots,
            valorTotal: RateioFiscal::formatarCentavos($grandTotalCentavos, 2),
            canal: $canal,
        );
    }

    /**
     * Destinatário NFC-e (D4): documento + indicador_ie=9, nome só no delivery e 2–60 chars.
     *
     * @return array{documento: string, indicador_ie: int, nome?: string}
     */
    private function destinatario(Attendance $attendance, CanalFiscal $canal): array
    {
        $documento = $attendance->customer_document;

        if (! is_string($documento)) {
            throw new EmissaoNfceBloqueadaException('documento_consumidor_invalido');
        }

        $validador = Validator::make(
            ['documento' => $documento],
            ['documento' => [new ValidTaxId]],
        );

        if ($validador->fails()) {
            throw new EmissaoNfceBloqueadaException('documento_consumidor_invalido');
        }

        $destinatario = [
            'documento' => $documento,
            'indicador_ie' => 9,
        ];

        if ($canal === CanalFiscal::Delivery) {
            $nome = trim((string) $attendance->customer_identifier);
            $tamanho = mb_strlen($nome);

            if ($tamanho >= 2 && $tamanho <= 60) {
                $destinatario['nome'] = mb_substr($nome, 0, 60);
            }
        }

        return $destinatario;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    private function itensOrdenados(Attendance $attendance): Collection
    {
        return $attendance->orders
            ->flatMap(static fn ($order): Collection => $order->items)
            ->sort(static function (OrderItem $a, OrderItem $b): int {
                $porData = strcmp(
                    (string) $a->created_at?->format('Y-m-d H:i:s.u'),
                    (string) $b->created_at?->format('Y-m-d H:i:s.u'),
                );

                return $porData !== 0 ? $porData : strcmp((string) $a->getKey(), (string) $b->getKey());
            })
            ->values();
    }

    /**
     * @return array{0: CanalFiscal, 1: string}
     */
    private function canalEPresenca(Attendance $attendance): array
    {
        $deliveryOrder = $attendance->deliveryOrder;

        if ($deliveryOrder === null) {
            return [CanalFiscal::Salao, 'presencial'];
        }

        $presenca = $deliveryOrder->fulfillment_type === FulfillmentType::Delivery
            ? 'entrega'
            : 'presencial';

        return [CanalFiscal::Delivery, $presenca];
    }
}
