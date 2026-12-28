<?php

namespace App\Http\Controllers\Settings;

use App\Actions\NotaFlows\AtualizarDadosFiscaisComboAction;
use App\Actions\NotaFlows\AtualizarDadosFiscaisEmLoteAction;
use App\Actions\NotaFlows\AtualizarDadosFiscaisProdutoAction;
use App\Actions\NotaFlows\AtualizarPadroesCatalogoFiscalAction;
use App\Actions\NotaFlows\ConsultarPendenciasCatalogoFiscalAction;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AtualizarDadosFiscaisEmLoteRequest;
use App\Http\Requests\Settings\AtualizarDadosFiscaisItemRequest;
use App\Http\Requests\Settings\AtualizarPadroesCatalogoFiscalRequest;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\CatalogoFiscalResolver;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VenueFiscalCatalogController extends Controller
{
    private const POR_PAGINA = 50;

    public function index(
        Request $request,
        ConsultarPendenciasCatalogoFiscalAction $pendenciasAction,
        CatalogoFiscalResolver $resolver,
    ): Response {
        /** @var Venue $venue */
        $venue = app('tenant');

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();
        $filtroPendentes = $request->boolean('pendentes');
        $pagina = max(1, (int) $request->integer('page', 1));

        $pendencias = $pendenciasAction->execute($settings);

        return Inertia::render('Settings/FiscalCatalog', [
            'padroes' => $this->propsPadroes($settings),
            'crt' => $settings?->crt,
            'produtos' => $this->paginar($this->produtosDoVenue($venue, $settings, $resolver, $filtroPendentes), $pagina),
            'combos' => $this->paginar($this->combosDoVenue($venue, $settings, $resolver, $filtroPendentes), $pagina),
            'pendencias' => [
                'total' => $pendencias['total'],
                'venue' => $pendencias['venue'],
            ],
            'filtro_pendentes' => $filtroPendentes,
        ]);
    }

    public function padroes(
        AtualizarPadroesCatalogoFiscalRequest $request,
        AtualizarPadroesCatalogoFiscalAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $action->execute($venue, $request->validated());

        return back()->with('success', 'Catalog defaults saved.');
    }

    public function atualizarProduto(
        AtualizarDadosFiscaisItemRequest $request,
        Product $product,
        AtualizarDadosFiscaisProdutoAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        if (! $this->produtoPertenceAoVenue($product, $venue)) {
            abort(404);
        }

        $action->execute($product, $request->validated());

        return back()->with('success', 'Product fiscal data saved.');
    }

    public function atualizarCombo(
        AtualizarDadosFiscaisItemRequest $request,
        Combo $combo,
        AtualizarDadosFiscaisComboAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        if ($combo->venue_id !== $venue->id) {
            abort(404);
        }

        $action->execute($combo, $request->validated());

        return back()->with('success', 'Combo fiscal data saved.');
    }

    public function lote(
        AtualizarDadosFiscaisEmLoteRequest $request,
        AtualizarDadosFiscaisEmLoteAction $action,
    ): RedirectResponse {
        /** @var Venue $venue */
        $venue = app('tenant');

        $validated = $request->validated();

        foreach ($validated['alvos'] as $alvo) {
            if ($alvo['tipo'] === 'produto') {
                $existe = Product::query()
                    ->whereKey($alvo['id'])
                    ->whereHas('category', fn (Builder $q) => $q->whereHas('menu', fn (Builder $m) => $m->where('venue_id', $venue->id)))
                    ->exists();

                if (! $existe) {
                    throw (new ModelNotFoundException)->setModel(Product::class, [$alvo['id']]);
                }
            } else {
                $existe = Combo::query()
                    ->whereKey($alvo['id'])
                    ->where('venue_id', $venue->id)
                    ->exists();

                if (! $existe) {
                    throw (new ModelNotFoundException)->setModel(Combo::class, [$alvo['id']]);
                }
            }
        }

        $action->execute($validated['alvos'], $validated['campos']);

        return back()->with('success', 'Catalog fiscal data updated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function propsPadroes(?VenueFiscalSettings $settings): array
    {
        $perfil = $settings?->perfil_tributario_padrao;
        $perfilValor = $perfil instanceof BackedEnum ? $perfil->value : 'padrao';

        return [
            'ncm_padrao' => $settings?->ncm_padrao,
            'cfop_padrao' => $settings?->cfop_padrao ?? '5102',
            'unidade_padrao' => $settings?->unidade_padrao ?? 'UN',
            'origem_padrao' => $settings?->origem_padrao ?? 0,
            'csosn_padrao' => $settings?->csosn_padrao ?? '102',
            'perfil_tributario_padrao' => $perfilValor,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function produtosDoVenue(
        Venue $venue,
        ?VenueFiscalSettings $settings,
        CatalogoFiscalResolver $resolver,
        bool $filtroPendentes,
    ): array {
        $produtos = Product::query()
            ->whereHas('category', fn (Builder $q) => $q->whereHas('menu', fn (Builder $m) => $m->where('venue_id', $venue->id)))
            ->with(['category:id,name'])
            ->orderBy('name')
            ->get();

        $linhas = [];

        foreach ($produtos as $produto) {
            $pendencia = $this->pendenciaDe($produto, $settings, $resolver);

            if ($filtroPendentes && ! $pendencia['bloqueado']) {
                continue;
            }

            $linha = [
                'id' => (string) $produto->id,
                'nome' => (string) $produto->name,
                'categoria' => $produto->category?->name,
                'ativo' => (bool) $produto->active,
                'campos_pendentes' => $pendencia['campos'],
            ];

            $linhas[] = array_merge($linha, $this->camposFiscais($produto));
        }

        return $linhas;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function combosDoVenue(
        Venue $venue,
        ?VenueFiscalSettings $settings,
        CatalogoFiscalResolver $resolver,
        bool $filtroPendentes,
    ): array {
        $combos = Combo::query()
            ->where('venue_id', $venue->id)
            ->orderBy('name')
            ->get();

        $linhas = [];

        foreach ($combos as $combo) {
            $pendencia = $this->pendenciaDe($combo, $settings, $resolver);

            if ($filtroPendentes && ! $pendencia['bloqueado']) {
                continue;
            }

            $linha = [
                'id' => (string) $combo->id,
                'nome' => (string) $combo->name,
                'categoria' => null,
                'ativo' => (bool) $combo->active,
                'campos_pendentes' => $pendencia['campos'],
            ];

            $linhas[] = array_merge($linha, $this->camposFiscais($combo));
        }

        return $linhas;
    }

    /**
     * @return array<string, mixed>
     */
    private function camposFiscais(Model $model): array
    {
        $atributos = $model->getAttributes();
        $campos = [];

        foreach (CatalogoFiscalRegras::CAMPOS_ITEM as $campo) {
            $valor = $atributos[$campo] ?? null;

            if ($valor instanceof BackedEnum) {
                $valor = $valor->value;
            }

            $campos[$campo] = $valor;
        }

        return $campos;
    }

    /**
     * @return array{campos: list<string>, bloqueado: bool}
     */
    private function pendenciaDe(
        Product|Combo $modelo,
        ?VenueFiscalSettings $settings,
        CatalogoFiscalResolver $resolver,
    ): array {
        try {
            $resolver->resolver($modelo, $settings);

            return ['campos' => [], 'bloqueado' => false];
        } catch (CatalogoFiscalIncompletoException $e) {
            $campos = [];

            foreach ($e->pendencias() as $pendencia) {
                if ($pendencia['origem'] === 'venue') {
                    continue;
                }

                foreach ($pendencia['campos'] as $campo) {
                    if (! in_array($campo, $campos, true)) {
                        $campos[] = $campo;
                    }
                }
            }

            return ['campos' => $campos, 'bloqueado' => true];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @return array{data: list<array<string, mixed>>, current_page: int, last_page: int, per_page: int, total: int}
     */
    private function paginar(array $linhas, int $pagina): array
    {
        $total = count($linhas);

        return [
            'data' => array_values(array_slice($linhas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA)),
            'current_page' => $pagina,
            'last_page' => max(1, (int) ceil($total / self::POR_PAGINA)),
            'per_page' => self::POR_PAGINA,
            'total' => $total,
        ];
    }

    private function produtoPertenceAoVenue(Product $product, Venue $venue): bool
    {
        return $product->category()
            ->whereHas('menu', fn (Builder $q) => $q->where('venue_id', $venue->id))
            ->exists();
    }
}
