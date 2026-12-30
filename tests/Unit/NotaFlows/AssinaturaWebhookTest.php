<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlows\AssinaturaWebhook;
use Tests\TestCase;

/**
 * Parse e verificação fail-closed da assinatura HMAC (T6.4, D12).
 *
 * Referência do plano: AssinaturaWebhookTest.
 */
class AssinaturaWebhookTest extends TestCase
{
    private function assinar(string $t, string $corpo, string $segredo): string
    {
        return hash_hmac('sha256', $t.'.'.$corpo, $segredo);
    }

    public function test_multiplos_v1_aceita_se_algum_bate_e_formato_ruim_false(): void
    {
        $segredo = 'SEGREDO-HMAC-XYZ';
        $corpo = '{"evento":"nota.autorizada"}';
        $agora = 1_800_000_000;
        $t = (string) $agora;
        $valida = $this->assinar($t, $corpo, $segredo);
        $errada = str_repeat('a', 64);

        $this->assertTrue(AssinaturaWebhook::verificar("t={$t},v1={$errada},v1={$valida}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1={$errada}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1={$valida}", $corpo, 'outro-segredo', $agora, 300));

        $this->assertFalse(AssinaturaWebhook::verificar('', $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar('lixo', $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t=abc,v1={$valida}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t=0,v1={$valida}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1=xyz", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},outro={$valida}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t}", $corpo, $segredo, $agora, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1={$valida}", $corpo, '', $agora, 300));

        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1={$valida}", $corpo, $segredo, $agora + 301, 300));
        $this->assertFalse(AssinaturaWebhook::verificar("t={$t},v1={$valida}", $corpo, $segredo, $agora - 301, 300));
        $this->assertTrue(AssinaturaWebhook::verificar("t={$t},v1={$valida}", $corpo, $segredo, $agora + 300, 300));
    }
}
