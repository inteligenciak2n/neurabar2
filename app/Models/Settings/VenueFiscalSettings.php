<?php

namespace App\Models\Settings;

use App\Concerns\BelongsToVenue;
use App\Enums\GatilhoEmissao;
use App\Enums\PerfilTributario;
use App\Models\Concerns\HasOperationalConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VenueFiscalSettings extends Model
{
    use BelongsToVenue;
    use HasFactory;
    use HasOperationalConnection;
    use HasUuids;

    // Campos de estado (emitente_*, certificado_*, csc_*) só são gravados
    // pelas Actions via forceFill; nunca por mass assignment do request.
    protected $fillable = [
        'razao_social',
        'nome_fantasia',
        'inscricao_estadual',
        'crt',
        'regime_pis_cofins',
        'uf',
        'codigo_municipio',
        'municipio',
        'logradouro',
        'bairro',
        'numero',
        'complemento',
        'cep',
        'telefone',
        'serie_nfce',
        'ultimo_numero_nfce',
        'ncm_padrao',
        'cfop_padrao',
        'unidade_padrao',
        'origem_padrao',
        'csosn_padrao',
        'perfil_tributario_padrao',
    ];

    protected function casts(): array
    {
        return [
            'crt' => 'integer',
            'serie_nfce' => 'integer',
            'ultimo_numero_nfce' => 'integer',
            'emitente_cadastrado_em' => 'datetime',
            'certificado_valido_ate' => 'date',
            'certificado_enviado_em' => 'datetime',
            'certificado_alerta_vencimento_em' => 'datetime',
            'csc_configurado_em' => 'datetime',
            'origem_padrao' => 'integer',
            'perfil_tributario_padrao' => PerfilTributario::class,
            'nfce_gatilho_salao' => GatilhoEmissao::class,
            'nfce_gatilho_delivery' => GatilhoEmissao::class,
        ];
    }
}
