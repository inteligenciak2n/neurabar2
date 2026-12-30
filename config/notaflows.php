<?php

$baseUrl = rtrim((string) env('NOTA_FLOWS_BASE_URL', 'https://api.nota-flows.com'), '/');
$tokenUrl = env('NOTA_FLOWS_TOKEN_URL');

return [

    /*
    |--------------------------------------------------------------------------
    | Nota Flows API
    |--------------------------------------------------------------------------
    |
    | driver: null -> fake em local/testing, real nos demais ambientes.
    | base_url é o host sem /api; api_prefix é o prefixo das rotas /v1/...
    | token_url fica fora do prefixo /api (derivado de base_url quando vazio).
    | contract_version é pinada contra docs/plans/notaflows/contracts/.
    |
    */

    'driver' => env('NOTA_FLOWS_DRIVER'),

    'base_url' => $baseUrl,

    'api_prefix' => '/api',

    'token_url' => $tokenUrl !== null && $tokenUrl !== ''
        ? (string) $tokenUrl
        : ($baseUrl !== '' ? $baseUrl.'/oauth/token' : ''),

    'client_id' => env('NOTA_FLOWS_CLIENT_ID_REVENDEDOR'),

    'client_secret' => env('NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR'),

    // Escopos pedidos no POST /oauth/token (separados por espaço). Vazio/ausente omite o campo.
    'oauth_scope' => env('NOTA_FLOWS_OAUTH_SCOPE', 'organizacoes:provisionar notas:emitir notas:consultar certificados:gerir organizacoes:gerir webhooks:gerir'),

    // Escopos do vínculo e da credencial delegada (RD16 + pré-condição do provedor:
    // o vínculo precisa conter organizacoes:provisionar para emitir credencial delegada).
    'escopos_vinculo' => [
        'organizacoes:provisionar',
        'notas:emitir',
        'notas:consultar',
        'certificados:gerir',
        'organizacoes:gerir',
        'webhooks:gerir',
    ],

    // Escopos concedíveis à credencial delegada (RD16; sem organizacoes:provisionar,
    // que é pré-condição do vínculo mas não é concedível à credencial: 422 escopo_nao_permitido).
    'escopos_credencial_delegada' => [
        'notas:emitir',
        'notas:consultar',
        'certificados:gerir',
        'organizacoes:gerir',
        'webhooks:gerir',
    ],

    'nome_credencial_delegada' => 'neurabar-integracao',

    'contract_version' => '2.0.0',

    'timeout_segundos' => (int) env('NOTA_FLOWS_TIMEOUT', 30),

    'connect_timeout_segundos' => (int) env('NOTA_FLOWS_CONNECT_TIMEOUT', 5),

    'retry_tentativas' => (int) env('NOTA_FLOWS_RETRY_TENTATIVAS', 3),

    'retry_base_ms' => (int) env('NOTA_FLOWS_RETRY_BASE_MS', 200),

    'retry_max_ms' => (int) env('NOTA_FLOWS_RETRY_MAX_MS', 5000),

    // tPag do credito de mesa (D5/RD12): 05 = Credito Loja (escape sem deploy).
    'tpag_table_credit' => env('NOTA_FLOWS_TPAG_TABLE_CREDIT', '05'),

    'token_margem_segundos' => 60,

    'cache_store' => env('NOTA_FLOWS_CACHE_STORE'),

    // Domínios de e-mail do representante (RD20/D15): e-mail do titular nesses
    // domínios falha localmente com email_dominio_do_representante. Vazio = desligado.
    'dominios_email_representante' => array_values(array_filter(array_map(
        'trim',
        explode(',', strtolower((string) env('NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE', ''))),
    ))),

    // Webhook público por vínculo/transferência (fase-6, D1-D4, D12).
    'webhook' => [
        'base_url' => env('NOTA_FLOWS_WEBHOOK_BASE_URL'),

        'eventos' => [
            'nota.autorizada',
            'nota.rejeitada',
            'nota.denegada',
            'nota.cancelada',
            'nota.erro',
            'nota.em_contingencia',
            'certificado.vencendo',
        ],

        'tolerancia_segundos' => 300,

        'max_corpo_bytes' => 262144,

        'limite_por_minuto' => 600,
    ],

    // Polling de reconciliação de notas (fase-6, D9).
    'sincronizacao' => [
        'lote_venues' => 20,
        'lote_notas' => 15,
        'intervalo_base' => 60,
        'primeira_consulta' => 120,
        'teto_sem_webhook' => 300,
        'teto_com_webhook' => 3600,
        'teto_contingencia' => 1800,
        'teto_indeterminada' => 3600,
        'vida_maxima_segundos' => 604800,
    ],

    // Download de XML/PDF sob demanda (fase-6, D6).
    'documentos' => [
        'max_bytes' => 5242880,
        'max_redirects' => 2,
    ],

    // Cancelamento de NFC-e (fase-7, D5, D7).
    'cancelamento' => [
        'prazo_aviso_minutos' => (int) env('NOTA_FLOWS_CANCELAMENTO_PRAZO_AVISO_MINUTOS', 30),
        'vida_maxima_segundos' => (int) env('NOTA_FLOWS_CANCELAMENTO_VIDA_MAXIMA_SEGUNDOS', 86400),
        'intervalo_base' => (int) env('NOTA_FLOWS_CANCELAMENTO_INTERVALO_BASE', 15),
        'teto_intervalo' => (int) env('NOTA_FLOWS_CANCELAMENTO_TETO_INTERVALO', 300),
    ],

    // Polling de pedidos de transferência (D8/D7).
    'transferencia' => [
        'intervalo_solicitada' => 300,
        'intervalo_consentida' => 1800,
        'intervalo_arbitragem' => 21600,
        'intervalo_conversao_manual' => 21600,
        'intervalo_cota_minimo' => 3600,
        'intervalo_retomada' => 600,
        'backoff_max' => 3600,
        'lote' => 50,
    ],

];
