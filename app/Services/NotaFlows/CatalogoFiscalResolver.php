<?php

namespace App\Services\NotaFlows;

use App\Enums\PerfilTributario;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use App\Support\NotaFlows\DadosFiscaisItem;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Resolve os dados fiscais efetivos de um item pela ordem item → padrão do venue (T4.3, D2).
 *
 * Classe pura: recebe os padrões por parâmetro e nunca lê `app('tenant')`.
 */
final class CatalogoFiscalResolver
{
    /**
     * @var list<string>
     */
    private const CAMPOS_RESOLVIDOS = [
        'ncm',
        'cfop',
        'unidade',
        'origem',
        'perfil_tributario',
        'csosn',
    ];

    /**
     * @var array<string, string>
     */
    private const CHAVE_PADRAO = [
        'ncm' => 'ncm_padrao',
        'cfop' => 'cfop_padrao',
        'unidade' => 'unidade_padrao',
        'origem' => 'origem_padrao',
        'perfil_tributario' => 'perfil_tributario_padrao',
        'csosn' => 'csosn_padrao',
    ];

    public function resolver(Product|Combo $fonte, ?VenueFiscalSettings $padroes): DadosFiscaisItem
    {
        $tipo = $fonte instanceof Combo ? 'combo' : 'produto';
        $crt = $this->crtDe($padroes);
        $crtValido = in_array($crt, [1, 3], true);

        $resolvidos = [];
        $fontes = [];
        $pendentes = [];

        foreach (self::CAMPOS_RESOLVIDOS as $campo) {
            if ($campo === 'csosn' && $crt === 3) {
                // CRT 3 ignora CSOSN (D4).
                continue;
            }

            $resolvido = $this->resolverCampo($campo, $fonte, $padroes);

            if ($resolvido !== null) {
                $resolvidos[$campo] = $resolvido['valor'];
                $fontes[$campo] = $resolvido['fonte'];

                continue;
            }

            if ($campo === 'csosn' && $crt !== 1) {
                // CSOSN só é exigido no CRT 1 (D4).
                continue;
            }

            $pendentes[] = $campo;
        }

        $gtin = null;
        $gtinItem = CatalogoFiscalRegras::normalizarCampo('gtin', $this->atributo($fonte, 'gtin'));

        if (is_string($gtinItem) && CatalogoFiscalRegras::gtinValido($gtinItem)) {
            $gtin = $gtinItem;
        }

        $pendencias = [];

        if ($pendentes !== []) {
            $pendencias[] = [
                'origem' => $tipo,
                'id' => (string) $fonte->getKey(),
                'nome' => $fonte->name,
                'campos' => array_values($pendentes),
            ];
        }

        if (! $crtValido) {
            $pendencias[] = [
                'origem' => 'venue',
                'id' => null,
                'nome' => null,
                'campos' => ['crt'],
            ];
        }

        if ($pendencias !== []) {
            throw new CatalogoFiscalIncompletoException($pendencias);
        }

        return new DadosFiscaisItem(
            ncm: (string) $resolvidos['ncm'],
            cfop: (string) $resolvidos['cfop'],
            unidade: (string) $resolvidos['unidade'],
            origem: (int) $resolvidos['origem'],
            csosn: isset($resolvidos['csosn']) ? (string) $resolvidos['csosn'] : null,
            perfilTributario: PerfilTributario::from((string) $resolvidos['perfil_tributario']),
            gtin: $gtin,
            fontes: $fontes,
        );
    }

    public function resolverParaOrderItem(OrderItem $item, ?VenueFiscalSettings $padroes): DadosFiscaisItem
    {
        if ($item->combo_id !== null) {
            $combo = Combo::query()->whereKey($item->combo_id)->first();

            if ($combo !== null) {
                return $this->resolver($combo, $padroes);
            }

            throw $this->itemSemOrigem($item);
        }

        if ($item->product_id !== null) {
            $produto = Product::query()->whereKey($item->product_id)->first();

            if ($produto !== null) {
                return $this->resolver($produto, $padroes);
            }
        }

        throw $this->itemSemOrigem($item);
    }

    /**
     * @return array{valor: mixed, fonte: 'item'|'padrao_venue'}|null
     */
    private function resolverCampo(string $campo, Product|Combo $fonte, ?VenueFiscalSettings $padroes): ?array
    {
        $valorItem = CatalogoFiscalRegras::normalizarCampo($campo, $this->atributo($fonte, $campo));

        if ($valorItem !== null && CatalogoFiscalRegras::valorValido($campo, $valorItem)) {
            return ['valor' => $valorItem, 'fonte' => 'item'];
        }

        if ($padroes !== null) {
            $chavePadrao = self::CHAVE_PADRAO[$campo];
            $valorPadrao = CatalogoFiscalRegras::normalizarCampo($campo, $this->atributo($padroes, $chavePadrao));

            if ($valorPadrao !== null && CatalogoFiscalRegras::valorValido($campo, $valorPadrao)) {
                return ['valor' => $valorPadrao, 'fonte' => 'padrao_venue'];
            }
        }

        return null;
    }

    private function atributo(Model $modelo, string $campo): mixed
    {
        $atributos = $modelo->getAttributes();

        if (array_key_exists($campo, $atributos)) {
            $valor = $atributos[$campo];
        } else {
            $valor = $modelo->getAttribute($campo);
        }

        if ($valor instanceof BackedEnum) {
            return $valor->value;
        }

        return $valor;
    }

    private function crtDe(?VenueFiscalSettings $padroes): ?int
    {
        if ($padroes === null) {
            return null;
        }

        $atributos = $padroes->getAttributes();
        $crt = array_key_exists('crt', $atributos) ? $atributos['crt'] : $padroes->getAttribute('crt');

        if ($crt instanceof BackedEnum) {
            $crt = $crt->value;
        }

        return $crt === null ? null : (int) $crt;
    }

    private function itemSemOrigem(OrderItem $item): CatalogoFiscalIncompletoException
    {
        return new CatalogoFiscalIncompletoException([
            [
                'origem' => 'item',
                'id' => (string) $item->getKey(),
                'nome' => null,
                'campos' => ['item_sem_origem'],
            ],
        ]);
    }
}
