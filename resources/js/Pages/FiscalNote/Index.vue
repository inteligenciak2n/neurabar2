<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppPagination from '@/Components/AppPagination.vue';
import { Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

defineOptions({ name: 'FiscalNotes' });

const __ = useTranslate();
const page = usePage();

const props = defineProps({
    notas: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    semNota: {
        type: Array,
        default: () => [],
    },
    contagens: {
        type: Object,
        default: () => ({}),
    },
    filtro: {
        type: String,
        default: null,
    },
    certificadoAlerta: {
        type: String,
        default: null,
    },
});

const aba = ref('notas');
const estadoFiltro = ref(props.filtro ?? '');
const acaoEmAndamento = ref(null);

const estados = [
    'aguardando',
    'enviando',
    'pendente',
    'bloqueada',
    'bloqueada_provedor',
    'recusada',
    'falhou',
    'autorizada',
    'rejeitada',
    'denegada',
    'cancelada',
    'erro',
    'em_contingencia',
    'indeterminada',
];
const estadosComMensagem = ['bloqueada', 'bloqueada_provedor', 'recusada', 'falhou'];
const estadosVivos = ['aguardando', 'enviando', 'pendente', 'bloqueada_provedor', 'falhou', 'em_contingencia', 'indeterminada'];

const estadoTexto = {
    aguardando: 'Waiting',
    enviando: 'Sending',
    pendente: 'Pending',
    bloqueada: 'Blocked',
    bloqueada_provedor: 'Blocked by provider',
    recusada: 'Rejected',
    falhou: 'Failed',
    autorizada: 'Authorized',
    rejeitada: 'Rejected by SEFAZ',
    denegada: 'Denied',
    cancelada: 'Cancelled',
    erro: 'Error',
    em_contingencia: 'In contingency',
    indeterminada: 'Indeterminate',
};

const estadoCores = {
    aguardando: 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
    enviando: 'bg-blue-100 text-blue-700 dark:bg-blue-900 dark:text-blue-200',
    pendente: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
    bloqueada: 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-200',
    bloqueada_provedor: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    recusada: 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-200',
    falhou: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    autorizada: 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    rejeitada: 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-200',
    denegada: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    cancelada: 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-200',
    erro: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    em_contingencia: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
    indeterminada: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
};

const notasLista = computed(() => props.notas?.data ?? []);
const semNotaLista = computed(() => props.semNota ?? []);
const linksPaginacao = computed(() => props.notas?.links ?? []);

const temNotaViva = computed(() => notasLista.value.some((nota) => estadosVivos.includes(nota.estado)));

const { start, stop } = usePoll(5000, {
    only: ['notas', 'contagens', 'semNota'],
}, { autoStart: false });

const chaveCopiada = ref(null);
const erroFiscal = computed(() => {
    const erro = page.props.errors?.fiscal;

    if (Array.isArray(erro)) {
        return erro[0] ?? null;
    }

    return erro ?? null;
});

onMounted(() => {
    if (temNotaViva.value) {
        start();
    } else {
        stop();
    }
});

watch(temNotaViva, (vivo) => {
    if (vivo) {
        start();
    } else {
        stop();
    }
});

function estadoLabel(estado) {
    return __(estadoTexto[estado] ?? estado, {}, 'FiscalNotes');
}

function corEstado(estado) {
    return estadoCores[estado] ?? estadoCores.aguardando;
}

function canalLabel(canal) {
    return canal === 'delivery' ? __('Delivery', {}, 'FiscalNotes') : __('Table', {}, 'FiscalNotes');
}

function mostrarMensagem(estado) {
    return estadosComMensagem.includes(estado);
}

function aplicarFiltro() {
    router.get(
        route('fiscal-note.index'),
        estadoFiltro.value ? { estado: estadoFiltro.value } : {},
        { preserveState: true, replace: true },
    );
}

function formatarData(valor) {
    if (! valor) {
        return '—';
    }

    return new Date(valor).toLocaleString();
}

function emitir(item) {
    acaoEmAndamento.value = item.id;
    router.post(route('fiscal-note.emitir', item.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            acaoEmAndamento.value = null;
        },
    });
}

function reenviar(nota) {
    acaoEmAndamento.value = nota.id;
    router.post(route('fiscal-note.reenviar', nota.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            acaoEmAndamento.value = null;
        },
    });
}

function reemitir(nota) {
    acaoEmAndamento.value = nota.id;
    router.post(route('fiscal-note.reemitir', nota.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            acaoEmAndamento.value = null;
        },
    });
}

function sincronizar(nota) {
    acaoEmAndamento.value = nota.id;
    router.post(route('fiscal-note.notas.sincronizar', nota.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            acaoEmAndamento.value = null;
        },
    });
}

async function copiarChave(chave) {
    if (!chave) {
        return;
    }

    try {
        await navigator.clipboard?.writeText(chave);
        chaveCopiada.value = chave;
        setTimeout(() => {
            if (chaveCopiada.value === chave) {
                chaveCopiada.value = null;
            }
        }, 2000);
    } catch {
        chaveCopiada.value = null;
    }
}
</script>

<template>
    <AppLayout :title="__('Fiscal Notes')">
        <div class="space-y-4 p-4 sm:p-6">
            <div
                v-if="certificadoAlerta"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-warm-gold bg-warm-gold/20 px-4 py-3 text-sm text-ocean-deep"
                data-certificado-alerta
            >
                <span>{{ __('Digital certificate expiring') }}</span>
                <Link :href="route('settings.fiscal.edit')" class="font-medium underline">
                    {{ __('Go to fiscal settings') }}
                </Link>
            </div>

            <div
                v-if="erroFiscal"
                class="rounded-md border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
            >
                {{ __(erroFiscal, {}, 'FiscalNotes') }}
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="font-heading text-2xl font-bold text-ocean-deep dark:text-gray-100">
                        {{ __('Fiscal Notes') }}
                    </h1>
                </div>
                <div class="flex items-center gap-2">
                    <label class="text-sm text-muted-foreground" for="fiscal-estado-filtro">
                        {{ __('Filter') }}
                    </label>
                    <select
                        id="fiscal-estado-filtro"
                        v-model="estadoFiltro"
                        class="rounded-lg border border-border px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                        @change="aplicarFiltro"
                    >
                        <option value="">{{ __('All states') }}</option>
                        <option v-for="estado in estados" :key="estado" :value="estado">
                            {{ estadoLabel(estado) }} ({{ contagens[estado] ?? 0 }})
                        </option>
                    </select>
                </div>
            </div>

            <div class="flex gap-2 border-b border-border">
                <button
                    type="button"
                    class="px-4 py-2 text-sm font-medium"
                    :class="aba === 'notas' ? 'border-b-2 border-primary text-primary' : 'text-muted-foreground'"
                    @click="aba = 'notas'"
                >
                    {{ __('Notes') }} ({{ notas?.data?.length ?? 0 }})
                </button>
                <button
                    type="button"
                    class="px-4 py-2 text-sm font-medium"
                    :class="aba === 'sem_nota' ? 'border-b-2 border-primary text-primary' : 'text-muted-foreground'"
                    @click="aba = 'sem_nota'"
                >
                    {{ __('Without a note') }} ({{ semNotaLista.length }})
                </button>
            </div>

            <AppCard v-if="aba === 'notas'">
                <AppEmptyState
                    v-if="notasLista.length === 0"
                    :title="__('No fiscal notes found.')"
                />

                <div v-else class="divide-y divide-border">
                    <div
                        v-for="nota in notasLista"
                        :key="nota.id"
                        class="flex flex-wrap items-start justify-between gap-3 py-3"
                    >
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                    :class="corEstado(nota.estado)"
                                    data-fiscal-note-estado
                                >
                                    {{ estadoLabel(nota.estado) }}
                                </span>
                                <span class="text-sm font-medium text-ocean-deep dark:text-gray-100">
                                    {{ __('Order') }} {{ nota.codigo_comanda ?? '—' }}
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    {{ __('Attempt') }} {{ nota.tentativa }}
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    {{ __('Channel') }}: {{ canalLabel(nota.canal) }}
                                </span>
                            </div>

                            <p class="text-xs text-muted-foreground">
                                {{ __('Value') }}: {{ nota.valor_total }}
                                · {{ __('Created at') }}: {{ formatarData(nota.created_at) }}
                            </p>

                            <p
                                v-if="mostrarMensagem(nota.estado) && nota.mensagem"
                                class="text-sm text-red-700 dark:text-red-300"
                            >
                                {{ __(nota.mensagem, {}, 'FiscalNotes') }}
                            </p>

                            <ul
                                v-if="nota.motivo_detalhe?.pendencias?.length"
                                class="list-disc pl-5 text-xs text-muted-foreground"
                            >
                                <li v-for="(pendencia, idx) in nota.motivo_detalhe.pendencias" :key="idx">
                                    {{ pendencia.nome ?? pendencia.origem }}: {{ (pendencia.campos ?? []).join(', ') }}
                                </li>
                                <li>
                                    <Link
                                        :href="route('settings.fiscal.catalogo.index')"
                                        class="text-primary hover:underline"
                                    >
                                        {{ __('Fix fiscal catalog') }}
                                    </Link>
                                </li>
                            </ul>

                            <ul
                                v-if="nota.motivo_detalhe?.erros?.length"
                                class="list-disc pl-5 text-xs text-muted-foreground"
                            >
                                <li v-for="(erro, idx) in nota.motivo_detalhe.erros" :key="idx">
                                    {{ erro.campo }}: {{ erro.mensagem }}
                                </li>
                            </ul>

                            <p v-if="nota.numero" class="text-xs text-muted-foreground">
                                {{ __('Number') }}: {{ nota.numero }}
                            </p>

                            <p v-if="nota.chave_acesso" class="break-all text-xs text-muted-foreground">
                                {{ __('Access key') }}: {{ nota.chave_acesso }}
                                <button
                                    type="button"
                                    class="ml-1 underline"
                                    @click="copiarChave(nota.chave_acesso)"
                                >
                                    {{ chaveCopiada === nota.chave_acesso ? __('Copied') : __('Copy') }}
                                </button>
                            </p>

                            <p
                                v-if="nota.motivo_provedor"
                                class="text-sm text-red-700 dark:text-red-300"
                                data-motivo-provedor
                            >
                                {{ __('Provider reason') }}: {{ nota.motivo_provedor }}
                            </p>

                            <p v-if="nota.sincronizacao_expirada" class="text-xs text-amber-700 dark:text-amber-300">
                                {{ __('Synchronization expired') }}
                            </p>

                            <p v-if="nota.referencia" class="text-xs text-muted-foreground">
                                {{ __('Reference') }}: {{ nota.referencia }}
                                <span v-if="nota.ambiente">· {{ __('Environment') }}: {{ nota.ambiente }}</span>
                            </p>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            <a
                                v-if="nota.acoes?.baixar && nota.documentos?.xml"
                                :href="route('fiscal-note.notas.xml', nota.id)"
                                download
                                class="inline-flex items-center rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                                :aria-label="__('Download XML')"
                            >
                                XML
                            </a>
                            <a
                                v-if="nota.acoes?.baixar && nota.documentos?.pdf"
                                :href="route('fiscal-note.notas.pdf', nota.id)"
                                download
                                class="inline-flex items-center rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                                :aria-label="__('Download PDF')"
                            >
                                PDF
                            </a>
                            <AppButton
                                v-if="nota.acoes?.sincronizar"
                                size="sm"
                                variant="secondary"
                                :loading="acaoEmAndamento === nota.id"
                                :disabled="acaoEmAndamento === nota.id"
                                @click="sincronizar(nota)"
                            >
                                {{ __('Update') }}
                            </AppButton>
                            <AppButton
                                v-if="nota.acoes?.reenviar"
                                size="sm"
                                variant="secondary"
                                :loading="acaoEmAndamento === nota.id"
                                :disabled="acaoEmAndamento === nota.id"
                                @click="reenviar(nota)"
                            >
                                {{ __('Resend') }}
                            </AppButton>
                            <AppButton
                                v-if="nota.acoes?.reemitir"
                                size="sm"
                                variant="accent"
                                :loading="acaoEmAndamento === nota.id"
                                :disabled="acaoEmAndamento === nota.id"
                                @click="reemitir(nota)"
                            >
                                {{ __('Re-issue') }}
                            </AppButton>
                        </div>
                    </div>
                </div>

                <AppPagination v-if="linksPaginacao.length > 0" :links="linksPaginacao" />
            </AppCard>

            <AppCard v-else>
                <AppEmptyState
                    v-if="semNotaLista.length === 0"
                    :title="__('No closed orders without a fiscal note.')"
                />

                <div v-else class="divide-y divide-border">
                    <div
                        v-for="item in semNotaLista"
                        :key="item.id"
                        class="flex flex-wrap items-center justify-between gap-3 py-3"
                    >
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-medium text-ocean-deep dark:text-gray-100">
                                    {{ __('Order') }} {{ item.codigo_comanda ?? '—' }}
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    {{ __('Channel') }}: {{ canalLabel(item.canal) }}
                                </span>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                {{ __('Value') }}: {{ item.grand_total }}
                                · {{ __('Created at') }}: {{ formatarData(item.closed_at) }}
                            </p>
                        </div>

                        <AppButton
                            size="sm"
                            :loading="acaoEmAndamento === item.id"
                            :disabled="acaoEmAndamento === item.id"
                            @click="emitir(item)"
                        >
                            {{ __('Issue NFC-e') }}
                        </AppButton>
                    </div>
                </div>
            </AppCard>
        </div>
    </AppLayout>
</template>
