<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction;
use App\Actions\NotaFlows\SolicitarEmissaoNfceAction;
use App\Enums\AttendanceStatus;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsEmissaoApi;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Throwable;

/**
 * Smoke manual de emissão de NFC-e em homologação (T5.9, D5, D10, G2).
 *
 * Só console; recusa produção; nunca imprime segredo, token ou payload.
 */
class NotaFlowsSmokeEmissaoCommand extends Command
{
    protected $signature = 'notaflows:smoke-emissao
                            {venue : UUID do venue}
                            {--confirmo-homologacao : Confirma a execução em homologação}
                            {--attendance= : UUID de uma comanda existente (opcional)}
                            {--tpag-table-credit= : Código tPag alternativo para crédito de mesa (ex.: 99)}';

    protected $description = 'Smoke manual da emissão de NFC-e em homologação (emitir + confirmar replay).';

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            return $this->falharLocal('ambiente_proibido', 'Emission smoke cannot run in production.');
        }

        if (! $this->option('confirmo-homologacao')) {
            return $this->falharLocal('confirmacao_obrigatoria', 'Pass --confirmo-homologacao to run the emission smoke in homologation.');
        }

        $venueId = (string) $this->argument('venue');

        if (! Str::isUuid($venueId)) {
            return $this->falharLocal('venue_invalido', 'Invalid venue UUID.');
        }

        $venue = Venue::query()->find($venueId);

        if ($venue === null) {
            return $this->falharLocal('venue_invalido', 'Venue not found.');
        }

        $tpagAnterior = config('notaflows.tpag_table_credit');
        $tpagOpcao = $this->option('tpag-table-credit');

        if (is_string($tpagOpcao) && trim($tpagOpcao) !== '') {
            $tpag = trim($tpagOpcao);

            if (preg_match('/^[0-9]{2}$/', $tpag) !== 1 || $tpag === '90') {
                return $this->falharLocal('tpag_invalido', 'Invalid --tpag-table-credit (use two digits other than 90).');
            }

            Config::set('notaflows.tpag_table_credit', $tpag);
        }

        try {
            return (int) app(ExecutarNoContextoDoVenue::class)->executar(
                $venue,
                fn (): int => $this->executarNoVenue($venue),
            );
        } finally {
            Config::set('notaflows.tpag_table_credit', $tpagAnterior);
        }
    }

    private function executarNoVenue(Venue $venue): int
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();
        $emitente = $settings?->emitente_referencia;

        if ($settings === null || ! is_string($emitente) || trim($emitente) === '') {
            return $this->falharLocal(
                'emitente_ausente',
                'No active fiscal issuer found for this venue. Configure the issuer in homologation first.',
            );
        }

        $certificado = $settings->certificado_referencia;

        if (! is_string($certificado) || trim($certificado) === '' || $settings->csc_configurado_em === null) {
            return $this->falharLocal(
                'certificado_ausente',
                'The venue has no active certificate or CSC for homologation. Finish the fiscal configuration first.',
            );
        }

        $principalResolver = app(NotaFlowsCredencialResolver::class);

        try {
            $principalResolver->principalDoVenue($venue);
        } catch (NotaFlowsProvisionamentoException $e) {
            return $this->falharLocal('vinculo_indisponivel', 'The fiscal link is not operational for this venue.');
        }

        $situacao = app(ConsultarSituacaoFiscalNotaFlowsAction::class)->execute($venue);

        if (($situacao['indisponivel'] ?? false) === true) {
            return $this->falharLocal('situacao_indisponivel', 'The fiscal provider is unavailable to confirm homologation.');
        }

        if (($situacao['emitente']['configurado'] ?? false) !== true) {
            return $this->falharLocal('emitente_ausente', 'No active fiscal issuer found for this venue.');
        }

        if (($situacao['emitente']['ambiente'] ?? null) !== 'homologacao') {
            return $this->falharLocal('ambiente_nao_homologacao', 'The fiscal issuer is not in homologation; refusing to emit.');
        }

        if (($situacao['pronto'] ?? false) !== true) {
            $pendencias = implode(',', array_map('strval', $situacao['pendencias'] ?? []));

            return $this->falharLocal('venue_fiscal_incompleto', 'Fiscal configuration is incomplete: '.$pendencias);
        }

        try {
            $atendimento = $this->atendimentoParaSmoke($venue, (string) ($this->option('attendance') ?? ''));
        } catch (Throwable $e) {
            return $this->falharLocal($e instanceof \RuntimeException ? $e->getMessage() : 'comanda_invalida', 'Could not prepare the NFC-e test order.');
        }

        try {
            $nota = app(SolicitarEmissaoNfceAction::class)->criarSemDespacho($atendimento, 'manual');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            return $this->falharLocal($e->codigo(), 'Could not create the NFC-e test note.');
        }

        try {
            EmitirNfceJob::dispatchSync($venue->id, $nota->id);
        } catch (NotaFlowsException $e) {
            return $this->falharNotaFlows($e);
        }

        $nota = $nota->fresh();

        if ($nota === null || $nota->estado !== FiscalNoteEstado::Pendente) {
            $estado = $nota?->estado?->value ?? 'desconhecido';
            $motivo = $nota?->motivo_codigo;

            $this->line('estado: '.$estado);

            if (is_string($motivo) && $motivo !== '') {
                $this->line('motivo: '.$motivo);
            }

            return self::FAILURE;
        }

        $payload = $nota->payload;

        if (! is_array($payload)) {
            return $this->falharLocal('payload_ausente', 'The emission did not persist a payload.');
        }

        try {
            $replay = app(NotaFlowsEmissaoApi::class)->emitirNfce(
                $principalResolver->principalDoVenue($venue),
                $nota->chave_idempotencia,
                $payload,
            );
        } catch (NotaFlowsProvisionamentoException) {
            return $this->falharLocal('vinculo_indisponivel', 'The fiscal link is not operational for this venue.');
        } catch (NotaFlowsException $e) {
            return $this->falharNotaFlows($e);
        }

        $this->line('estado: '.$nota->estado->value);
        $this->line('referencia: '.$nota->referencia);
        $this->line('ambiente: '.($nota->ambiente ?? '-'));
        $this->line('replay: '.($replay['replay'] ? 'true' : 'false'));

        if (! $replay['replay']) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function atendimentoParaSmoke(Venue $venue, string $attendanceId): Attendance
    {
        if ($attendanceId !== '') {
            if (! Str::isUuid($attendanceId)) {
                throw new \RuntimeException('comanda_invalida');
            }

            $existente = Attendance::query()->whereKey($attendanceId)->first();

            if ($existente === null) {
                throw new \RuntimeException('comanda_invalida');
            }

            return $existente;
        }

        $produto = Product::query()
            ->whereHas('category.menu', fn ($query) => $query->where('venue_id', $venue->id))
            ->where('price', '>', 0)
            ->orderBy('created_at')
            ->first();

        if ($produto === null) {
            throw new \RuntimeException('catalogo_ausente');
        }

        $preco = (string) $produto->price;

        $atendimento = Attendance::query()->create([
            'venue_id' => $venue->id,
            'code' => 'SMOKE-'.Str::upper(Str::random(6)),
            'status' => AttendanceStatus::Closed,
            'party_size' => 0,
            'closed_at' => now(),
        ]);

        $pedido = Order::query()->create([
            'attendance_id' => $atendimento->id,
            'order_number' => 1,
            'status' => 'delivered',
        ]);

        OrderItem::query()->create([
            'order_id' => $pedido->id,
            'product_id' => $produto->id,
            'quantity' => 1,
            'unit_price' => $preco,
        ]);

        $payment = Payment::query()->create([
            'attendance_id' => $atendimento->id,
            'items_total' => $preco,
            'cover_charge_total' => '0.00',
            'service_fee_total' => '0.00',
            'delivery_fee_total' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $preco,
            'change_amount' => '0.00',
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
        ]);

        $payment->paymentItems()->create([
            'method' => 'cash',
            'amount' => $preco,
        ]);

        return $atendimento->fresh();
    }

    private function falharNotaFlows(NotaFlowsException $e): int
    {
        $this->line('codigo: '.($e->codigo() ?? 'erro_desconhecido'));
        $this->line('status: '.($e->status() ?? '-'));

        return self::FAILURE;
    }

    private function falharLocal(string $codigo, string $mensagem): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }
}
