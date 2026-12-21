<?php

namespace App\Services\NotaFlows;

use LogicException;

/**
 * Principal OAuth2 da NotaFlows: revendedor (lido da config) ou credencial
 * delegada de um venue (fornecida pela fase-2 por chamada; nunca persistida aqui).
 *
 * O client_secret nunca sai por debug/serialização; `__serialize()` é bloqueado
 * porque o principal não pode ir para a fila (a fase-2 serializa venue_id).
 */
final readonly class NotaFlowsPrincipal
{
    /**
     * @param  list<string>|null  $escopos
     */
    public function __construct(
        private NotaFlowsPrincipalTipo $tipo,
        private string $clientId,
        private string $clientSecret,
        private ?array $escopos = null,
    ) {}

    public static function revendedor(): self
    {
        return new self(
            NotaFlowsPrincipalTipo::Revendedor,
            (string) config('notaflows.client_id'),
            (string) config('notaflows.client_secret'),
        );
    }

    /**
     * @param  list<string>|null  $escopos
     */
    public static function delegado(string $clientId, string $clientSecret, ?array $escopos = null): self
    {
        return new self(NotaFlowsPrincipalTipo::Delegado, $clientId, $clientSecret, $escopos);
    }

    public function tipo(): NotaFlowsPrincipalTipo
    {
        return $this->tipo;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function clientSecret(): string
    {
        return $this->clientSecret;
    }

    /**
     * @return list<string>|null
     */
    public function escopos(): ?array
    {
        return $this->escopos;
    }

    public function rotulo(): string
    {
        if ($this->tipo === NotaFlowsPrincipalTipo::Revendedor) {
            return 'revendedor';
        }

        return 'delegado:'.substr(hash('sha256', $this->clientId), 0, 8);
    }

    public function chaveCache(): string
    {
        $baseUrl = rtrim((string) config('notaflows.base_url'), '/');

        return 'notaflows:token:'.hash('sha256', $baseUrl.'|'.$this->clientId);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'tipo' => $this->tipo->value,
            'clientId' => $this->clientId,
            'clientSecret' => '***',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('NotaFlowsPrincipal não pode ser serializado: contém credencial secreta.');
    }
}
