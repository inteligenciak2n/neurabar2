<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Provisionamento idempotente e recuperável do vínculo venue ↔ organização NotaFlows (T2.4).
 */
final class ProvisionarOrganizacaoNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsOrganizacoesApi $api,
        private readonly NotaFlowsTokenManager $tokens,
        private readonly IniciarTransferenciaNotaFlowsAction $iniciarTransferencia,
        private readonly RetomarProvisionamentoPosTransferenciaNotaFlowsAction $retomarTransferencia,
    ) {}

    public function execute(Venue $venue, ?array $usuarioInicial = null): NotaFlowsOrganizacao
    {
        $validado = $this->validarEntrada($venue, $usuarioInicial);
        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $adquiriu = false;
        $resultado = null;
        $despachar = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                throw new NotaFlowsProvisionamentoException(
                    'Provisionamento do vínculo NotaFlows já está em andamento.',
                    'provisionamento_em_andamento',
                );
            }

            $vinculo = $this->obterOuCriarVinculo($venue, $validado);

            if ($vinculo->estado === NotaFlowsVinculoEstado::Ativo) {
                return $vinculo;
            }

            if (in_array($vinculo->estado, [NotaFlowsVinculoEstado::Suspenso, NotaFlowsVinculoEstado::Encerrado], true)) {
                throw new NotaFlowsProvisionamentoException(
                    'Vínculo NotaFlows está em estado inválido para provisionamento.',
                    'vinculo_em_estado_invalido',
                );
            }

            try {
                if ($vinculo->estado === NotaFlowsVinculoEstado::Pendente) {
                    $aberta = NotaFlowsTransferencia::query()
                        ->where('venue_id', $venue->id)
                        ->whereNotNull('venue_aberta_id')
                        ->first();

                    if ($aberta !== null) {
                        if ($aberta->estado === NotaFlowsTransferenciaEstado::Concluida && $aberta->retomada_em === null) {
                            // Retomar pega o lock do vínculo; solta o atual antes de chamá-lo.
                            $lock->release();
                            $adquiriu = false;

                            return $this->retomarTransferencia->execute($aberta);
                        }

                        throw new NotaFlowsProvisionamentoException(
                            'Organization transfer is in progress.',
                            'organizacao_em_transferencia',
                        );
                    }

                    $vinculo = $this->passoOrganizacao($venue, $vinculo, $validado['documento']);
                }

                if ($vinculo->estado === NotaFlowsVinculoEstado::OrganizacaoCriada) {
                    $vinculo = $this->passoCredencial($venue, $vinculo);
                }
            } catch (NotaFlowsException $e) {
                $codigo = $e->codigo() ?? 'erro_desconhecido';
                $this->gravarUltimoErro($vinculo->id, $codigo);

                Log::warning('notaflows.vinculo.erro', [
                    'venue_id' => $venue->id,
                    'etapa' => 'provisionamento',
                    'codigo' => $codigo,
                    'principal' => 'revendedor',
                ]);

                throw $e;
            }

            $resultado = $vinculo;
            $despachar = true;
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }

        if ($despachar && $resultado !== null) {
            RegistrarWebhookNotaFlowsJob::dispatch((string) $resultado->id);
        }

        return $resultado;
    }

    /**
     * @param  array{nome?: mixed, email?: mixed}|null  $usuarioInicial
     * @return array{documento: string, usuario_inicial: array{nome: string, email: string}}
     */
    private function validarEntrada(Venue $venue, ?array $usuarioInicial): array
    {
        if (! $venue->active) {
            throw new NotaFlowsProvisionamentoException('Venue is inactive.', 'venue_inativo');
        }

        $documento = preg_replace('/\D+/', '', (string) ($venue->tax_id ?? '')) ?? '';

        if ($documento === '') {
            throw new NotaFlowsProvisionamentoException('Venue has no document.', 'venue_sem_documento');
        }

        if (! $this->cnpjValido($documento)) {
            throw new NotaFlowsProvisionamentoException('Venue document is invalid.', 'documento_invalido');
        }

        $usuario = $this->resolverUsuarioInicial($venue, $usuarioInicial);

        if ($usuario === null) {
            throw new NotaFlowsProvisionamentoException('Initial user is missing.', 'usuario_inicial_ausente');
        }

        $this->validarDominioEmailRepresentante($usuario['email']);

        return [
            'documento' => $documento,
            'usuario_inicial' => $usuario,
        ];
    }

    /**
     * RD20/D15: falha local antes de qualquer I/O ou escrita quando o domínio
     * do e-mail do titular está na lista de domínios do representante.
     */
    private function validarDominioEmailRepresentante(string $email): void
    {
        $dominios = config('notaflows.dominios_email_representante', []);

        if (! is_array($dominios) || $dominios === []) {
            return;
        }

        $posicao = strrpos($email, '@');

        if ($posicao === false) {
            return;
        }

        $dominioEmail = strtolower(substr($email, $posicao + 1));

        if ($dominioEmail === '') {
            return;
        }

        foreach ($dominios as $dominio) {
            if (is_string($dominio) && strtolower(trim($dominio)) === $dominioEmail) {
                throw new NotaFlowsProvisionamentoException(
                    'Initial user e-mail uses the reseller domain.',
                    'email_dominio_do_representante',
                );
            }
        }
    }

    /**
     * @param  array{nome?: mixed, email?: mixed}|null  $usuarioInicial
     * @return array{nome: string, email: string}|null
     */
    private function resolverUsuarioInicial(Venue $venue, ?array $usuarioInicial): ?array
    {
        if ($usuarioInicial !== null) {
            return $this->normalizarUsuario(
                $usuarioInicial['nome'] ?? null,
                $usuarioInicial['email'] ?? null,
            );
        }

        $owner = $venue->users()
            ->wherePivot('role', UserRole::Owner->value)
            ->orderBy('user_venue.created_at')
            ->orderBy('user_venue.user_id')
            ->first();

        if ($owner === null) {
            return null;
        }

        return $this->normalizarUsuario($owner->name, $owner->email);
    }

    /**
     * @return array{nome: string, email: string}|null
     */
    private function normalizarUsuario(mixed $nome, mixed $email): ?array
    {
        if (! is_string($nome) || ! is_string($email)) {
            return null;
        }

        $nome = trim($nome);
        $email = trim($email);

        if ($nome === '' || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return ['nome' => $nome, 'email' => $email];
    }

    private function cnpjValido(string $documento): bool
    {
        if (strlen($documento) !== 14 || ! ctype_digit($documento)) {
            return false;
        }

        if (preg_match('/^(\d)\1{13}$/', $documento) === 1) {
            return false;
        }

        $digitos = array_map('intval', str_split($documento));

        $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;

        foreach ($pesos1 as $indice => $peso) {
            $soma += $digitos[$indice] * $peso;
        }

        $resto = $soma % 11;
        $dv1 = $resto < 2 ? 0 : 11 - $resto;

        if ($digitos[12] !== $dv1) {
            return false;
        }

        $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;

        foreach ($pesos2 as $indice => $peso) {
            $soma += $digitos[$indice] * $peso;
        }

        $resto = $soma % 11;
        $dv2 = $resto < 2 ? 0 : 11 - $resto;

        return $digitos[13] === $dv2;
    }

    /**
     * @param  array{documento: string, usuario_inicial: array{nome: string, email: string}}  $validado
     */
    private function obterOuCriarVinculo(Venue $venue, array $validado): NotaFlowsOrganizacao
    {
        $escopos = $this->escoposDoVinculo();

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();

        if ($vinculo === null) {
            try {
                $vinculo = NotaFlowsOrganizacao::query()->create([
                    'venue_id' => $venue->id,
                    'estado' => NotaFlowsVinculoEstado::Pendente,
                    'escopos' => $escopos,
                    'tentativa_credencial' => 1,
                ]);
            } catch (UniqueConstraintViolationException) {
                $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
            }
        }

        if ($vinculo->corpo_provisionamento === null) {
            $vinculo->forceFill([
                'corpo_provisionamento' => [
                    'nome' => trim((string) $venue->name),
                    'documento' => $validado['documento'],
                    'usuario_inicial' => $validado['usuario_inicial'],
                ],
            ]);

            if ($vinculo->escopos === null || $vinculo->escopos === []) {
                $vinculo->escopos = $escopos;
            }

            $vinculo->save();
            $vinculo->refresh();
        }

        return $vinculo;
    }

    private function passoOrganizacao(Venue $venue, NotaFlowsOrganizacao $vinculo, string $documento): NotaFlowsOrganizacao
    {
        $corpo = is_array($vinculo->corpo_provisionamento) ? $vinculo->corpo_provisionamento : [];
        $corpo['escopos'] = $vinculo->escopos ?? $this->escoposDoVinculo();
        $tentativa = max(1, (int) ($vinculo->tentativa_organizacao ?? 1));

        try {
            $resposta = $this->api->provisionar($this->chaveOrganizacao($venue, $tentativa), $corpo);
        } catch (NotaFlowsValidacaoException $e) {
            if ($e->codigo() === 'email_dominio_do_representante') {
                // D16: incrementar tentativa e zerar o corpo juntos, na mesma escrita.
                NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update([
                    'tentativa_organizacao' => $tentativa + 1,
                    'corpo_provisionamento' => null,
                    'ultimo_erro_codigo' => 'email_dominio_do_representante',
                ]);
                $vinculo->refresh();
            }

            throw $e;
        } catch (NotaFlowsConflitoException $e) {
            if ($e->codigo() === 'organizacao_documento_duplicado') {
                // RD18/ D1: nunca contornar a unicidade — inicia/acompanha a transferência.
                $this->iniciarTransferencia->execute($venue, $documento);

                throw new NotaFlowsProvisionamentoException(
                    'Organization transfer is in progress.',
                    'organizacao_em_transferencia',
                );
            }

            throw $e;
        }

        if ($resposta['estado'] !== 'ativa') {
            $vinculo->forceFill([
                'estado_remoto' => $this->limitarTexto($resposta['estado'], 24),
                'ultimo_erro_codigo' => 'organizacao_nao_ativa',
            ])->save();

            throw new NotaFlowsProvisionamentoException(
                'Organização remota não está ativa.',
                'organizacao_nao_ativa',
            );
        }

        $vinculo->forceFill([
            'organizacao_uuid' => $resposta['uuid'],
            'estado_remoto' => $this->limitarTexto($resposta['estado'], 24),
            'estado' => NotaFlowsVinculoEstado::OrganizacaoCriada,
            'provisionado_em' => now(),
            'ultimo_erro_codigo' => null,
        ])->save();

        return $vinculo->refresh();
    }

    private function passoCredencial(Venue $venue, NotaFlowsOrganizacao $vinculo): NotaFlowsOrganizacao
    {
        $organizacaoUuid = $vinculo->organizacao_uuid;

        if (! is_string($organizacaoUuid) || ! Str::isUuid($organizacaoUuid)) {
            $this->gravarUltimoErro($vinculo->id, 'organizacao_resposta_invalida');

            throw new NotaFlowsProvisionamentoException(
                'Vínculo sem organização remota válida.',
                'organizacao_resposta_invalida',
            );
        }

        $nomeCredencial = (string) config('notaflows.nome_credencial_delegada', 'neurabar-integracao');
        $tentativaCredencial = $vinculo->tentativa_credencial;
        $chaveCredencial = 'neurabar:cred:'.$venue->id.':'.$tentativaCredencial;
        $criada = null;

        try {
            $criada = $this->api->criarCredencial(
                $organizacaoUuid,
                $chaveCredencial,
                $nomeCredencial,
                $this->escoposDaCredencialDelegada(),
            );
        } catch (NotaFlowsConflitoException $e) {
            if ($e->codigo() === 'chave_idempotencia_reutilizada') {
                $tentativaCredencial++;

                NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update([
                    'tentativa_credencial' => $tentativaCredencial,
                ]);

                $vinculo->tentativa_credencial = $tentativaCredencial;
                $vinculo->syncOriginalAttribute('tentativa_credencial');

                // Reenvia uma única vez com a chave nova; nova falha propaga.
                $criada = $this->api->criarCredencial(
                    $organizacaoUuid,
                    'neurabar:cred:'.$venue->id.':'.$tentativaCredencial,
                    $nomeCredencial,
                    $this->escoposDaCredencialDelegada(),
                );
            } elseif ($e->codigo() !== 'credencial_nome_duplicado') {
                throw $e;
            }
        }

        $clientId = null;
        $segredo = null;
        $rotacionadaEm = null;

        if ($criada !== null
            && $criada['segredo_disponivel']
            && is_string($criada['client_id'])
            && $criada['client_id'] !== ''
            && is_string($criada['client_secret'])
            && $criada['client_secret'] !== '') {
            $clientId = $criada['client_id'];
            $segredo = $criada['client_secret'];
        } else {
            [$clientId, $segredo, $rotacionadaEm] = $this->recuperarCredencialPorRotacao(
                $venue,
                $vinculo,
                $organizacaoUuid,
            );
        }

        try {
            $vinculo->forceFill([
                'credencial_client_id' => $clientId,
                'credencial_secret' => $segredo,
                'rotacao_chave' => null,
                'estado' => NotaFlowsVinculoEstado::Ativo,
                'ultimo_erro_codigo' => null,
            ]);

            if ($rotacionadaEm !== null) {
                $vinculo->credencial_rotacionada_em = $rotacionadaEm;
            }

            $vinculo->save();
        } catch (QueryException $e) {
            Log::critical('notaflows.vinculo.gravar_credencial_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'gravar_credencial',
                'codigo' => 'query_exception',
                'principal' => 'revendedor',
            ]);

            throw $e;
        }

        $vinculo->refresh();

        AuditLogger::record('notaflows.vinculo.provisionado', $vinculo, null, [
            'estado' => $vinculo->estado->value,
            'organizacao_uuid' => $vinculo->organizacao_uuid,
            'credencial_client_id' => $vinculo->credencial_client_id,
        ]);

        Log::info('notaflows.vinculo.provisionado', [
            'venue_id' => $venue->id,
            'etapa' => 'provisionamento',
            'codigo' => 'ok',
            'principal' => 'revendedor',
        ]);

        return $vinculo;
    }

    /**
     * @return array{0: string, 1: string, 2: Carbon}
     */
    private function recuperarCredencialPorRotacao(
        Venue $venue,
        NotaFlowsOrganizacao $vinculo,
        string $organizacaoUuid,
    ): array {
        $nomeCredencial = (string) config('notaflows.nome_credencial_delegada', 'neurabar-integracao');
        $credenciais = $this->api->listarCredenciais($organizacaoUuid);
        $clientId = null;

        foreach ($credenciais as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $item['client_id'] ?? null;

            if (($item['nome'] ?? null) === $nomeCredencial
                && ($item['revogada_em'] ?? null) === null
                && is_string($id)
                && Str::isUuid($id)) {
                $clientId = $id;
                break;
            }
        }

        if ($clientId === null) {
            $tentativa = $vinculo->tentativa_credencial + 1;

            NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update([
                'tentativa_credencial' => $tentativa,
                'ultimo_erro_codigo' => 'credencial_irrecuperavel',
            ]);

            $vinculo->tentativa_credencial = $tentativa;
            $vinculo->ultimo_erro_codigo = 'credencial_irrecuperavel';

            throw new NotaFlowsProvisionamentoException(
                'Credencial delegada não encontrada para recuperação.',
                'credencial_irrecuperavel',
            );
        }

        $chave = $vinculo->rotacao_chave;

        if (! is_string($chave) || $chave === '') {
            $chave = $this->novaChaveRotacao($venue);
            $this->persistirChaveRotacao($vinculo, $chave);
        }

        $resposta = $this->api->rotacionarCredencial($organizacaoUuid, $clientId, $chave);

        if ($this->temSegredo($resposta)) {
            return [$clientId, (string) $resposta['client_secret'], now()];
        }

        $chave = $this->novaChaveRotacao($venue);
        $this->persistirChaveRotacao($vinculo, $chave);

        $resposta = $this->api->rotacionarCredencial($organizacaoUuid, $clientId, $chave);

        if ($this->temSegredo($resposta)) {
            return [$clientId, (string) $resposta['client_secret'], now()];
        }

        $this->gravarUltimoErro($vinculo->id, 'credencial_resposta_invalida');
        $vinculo->ultimo_erro_codigo = 'credencial_resposta_invalida';

        throw new NotaFlowsProvisionamentoException(
            'Resposta de rotação de credencial sem segredo.',
            'credencial_resposta_invalida',
        );
    }

    /**
     * @param  array{client_secret: ?string, segredo_disponivel: bool}  $resposta
     */
    private function temSegredo(array $resposta): bool
    {
        return $resposta['segredo_disponivel'] === true
            && is_string($resposta['client_secret'] ?? null)
            && $resposta['client_secret'] !== '';
    }

    private function novaChaveRotacao(Venue $venue): string
    {
        return 'neurabar:rot:'.$venue->id.':'.(string) Str::ulid();
    }

    private function persistirChaveRotacao(NotaFlowsOrganizacao $vinculo, string $chave): void
    {
        NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update(['rotacao_chave' => $chave]);
        $vinculo->refresh();
    }

    private function gravarUltimoErro(string $vinculoId, string $codigo): void
    {
        NotaFlowsOrganizacao::query()->whereKey($vinculoId)->update([
            'ultimo_erro_codigo' => $this->limitarTexto($codigo, 64),
        ]);
    }

    /**
     * Escopos do vínculo (6): o provedor exige `organizacoes:provisionar` no
     * vínculo para emitir credencial delegada (imutável após a criação).
     *
     * @return list<string>
     */
    private function escoposDoVinculo(): array
    {
        $escopos = config('notaflows.escopos_vinculo', []);

        if (! is_array($escopos)) {
            return [];
        }

        return array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos));
    }

    /**
     * Escopos concedíveis à credencial delegada (5 do MLP, sem `organizacoes:provisionar`).
     *
     * @return list<string>
     */
    private function escoposDaCredencialDelegada(): array
    {
        $escopos = config('notaflows.escopos_credencial_delegada', []);

        if (! is_array($escopos)) {
            return [];
        }

        return array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos));
    }

    /**
     * Chave da organização: tentativa 1 mantém a chave legada (compatível com
     * vínculos já enviados); tentativas seguintes (correção após 422) usam sufixo.
     */
    private function chaveOrganizacao(Venue $venue, int $tentativa): string
    {
        return $tentativa <= 1
            ? 'neurabar:org:'.$venue->id
            : 'neurabar:org:'.$venue->id.':'.$tentativa;
    }

    private function limitarTexto(string $valor, int $limite): string
    {
        return mb_substr($valor, 0, $limite);
    }
}
