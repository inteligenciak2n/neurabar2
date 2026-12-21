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

    'token_margem_segundos' => 60,

    'cache_store' => env('NOTA_FLOWS_CACHE_STORE'),

];
