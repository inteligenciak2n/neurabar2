<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Nota Flows API Key
    |--------------------------------------------------------------------------
    |
    | This value is the API key used to authenticate with the Nota Flows service.
    | It is retrieved from the environment variable 'NOTA_FLOWS_API_KEY_REVENDEDOR'.
    |
    */

    'base_url' => env('NOTA_FLOWS_BASE_URL', 'https://api.nota-flows.com'),
    'client_id' => env('NOTA_FLOWS_CLIENT_ID_REVENDEDOR', null),
    'client_secret' => env('NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR', null),

];