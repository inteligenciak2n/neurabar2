<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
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
const modalCancelamento = ref(null);
const justificativaCancelamento = ref('');
const cancelando = ref(false);
const modalDocumento = ref(null);
const documentoInput = ref('');
const salvandoDocumento = ref(false);
const erroDocumento = ref('');

function formatarDocumento(value) {
    const digits = String(value ?? '').replace(/\D/g, '').slice(0, 14);

    if (digits.length <= 11) {
        return digits
            .replace(/^(\d{3})(\d)/, '$1.$2')
            .replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3')
            .replace(/\.(\d{3})(\d)/, '.$1-$2');
    }

    return digits
        .replace(/^(\d{2})(\d)/, '$1.$2')
        .replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3')
        .replace(/\.(\d{3})(\d)/, '.$1/$2')
        .replace(/(\d{4})(\d)/, '$1-$2');
}

function abrirDocumento(nota) {
    modalDocumento.value = nota;
    documentoInput.value = '';
    erroDocumento.value = '';
}

function fecharDocumento() {
    if (salvandoDocumento.value) {
        return;
    }

    modalDocumento.value = null;
    documentoInput.value = '';
    erroDocumento.value = '';
}

function salvarDocumento() {
    if (!modalDocumento.value || salvandoDocumento.value) {
        return;
    }

    salvandoDocumento.value = true;
    erroDocumento.value = '';

    const digits = String(documentoInput.value ?? '').replace(/\D/g, '');

    router.patch(
        route('fiscal-note.documento-consumidor', modalDocumento.value.id),
        { customer_document: digits === '' ? null : digits },
        {
            preserveScroll: true,
            onSuccess: () => {
                modalDocumento.value = null;
                documentoInput.value = '';
            },
            onError: (errors) => {
                erroDocumento.value = errors?.fiscal || errors?.customer_document || '';
            },
            onFinish: () => {
                salvandoDocumento.value = false;
            },
        },
    );
}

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
const cancelamentosPendentes = ['solicitando', 'solicitado'];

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

const temNotaViva = computed(() =>
    notasLista.value.some(
        (nota) =>
            estadosVivos.includes(nota.estado) ||
            cancelamentosPendentes.includes(nota.cancelamento?.estado),
    ),
);

const justificativaNormalizada = computed(() => justificativaCancelamento.value.trim());
const justificativaValida = computed(() => {
    const texto = justificativaCancelamento.value;

    return (
        justificativaNormalizada.value.length >= 15 &&
        justificativaNormalizada.value.length <= 255 &&
        !/[\r\n]/.test(texto)
    );
});

const erroJustificativa = computed(() => {
    const erro = page.props.errors?.justificativa;

    if (Array.isArray(erro)) {
        return erro[0] ?? null;
    }

    return erro ?? null;
});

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

function abrirCancelamento(nota) {
    modalCancelamento.value = nota;
    justificativaCancelamento.value = '';
}

function fecharCancelamento() {
    if (cancelando.value) {
        return;
    }

    modalCancelamento.value = null;
    justificativaCancelamento.value = '';
}

function aoDigitarJustificativa(valor) {
    justificativaCancelamento.value = String(valor).replace(/[\r\n]+/g, ' ').slice(0, 255);
}

function confirmarCancelamento() {
    if (!modalCancelamento.value || !justificativaValida.value || cancelando.value) {
        return;
    }

    cancelando.value = true;

    router.post(
        route('fiscal-note.notas.cancelamento', modalCancelamento.value.id),
        { justificativa: justificativaNormalizada.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                modalCancelamento.value = null;
                justificativaCancelamento.value = '';
            },
            onFinish: () => {
                cancelando.value = false;
            },
        },
    );
}

function cancelamentoTexto(nota) {
    const estado = nota.cancelamento?.estado;

    if (estado === 'solicitando') {
        return 'Cancellation requested – confirming…';
    }

    if (estado === 'solicitado') {
        return 'Cancellation requested – waiting for confirmation';
    }

    if (estado === 'confirmado' || nota.estado === 'cancelada') {
        return 'Cancelled';
    }

    if (estado === 'recusado') {
        return 'Cancellation refused';
    }

    if (estado === 'expirado') {
        return 'Cancellation not confirmed – update or try again';
    }

    return null;
}

function cancelamentoCor(nota) {
    const estado = nota.cancelamento?.estado;

    if (estado === 'recusado') {
        return 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200';
    }

    if (estado === 'confirmado' || nota.estado === 'cancelada') {
        return 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-200';
    }

    return 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200';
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
                                <span
                                    v-if="cancelamentoTexto(nota)"
                                    class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                    :class="cancelamentoCor(nota)"
                                    data-cancelamento-estado
                                >
                                    {{ __(cancelamentoTexto(nota), {}, 'FiscalNotes') }}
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
                                v-if="nota.documento_consumidor_mascarado"
                                class="text-xs text-muted-foreground"
                                data-documento-consumidor
                            >
                                {{ __('CPF/CNPJ') }}: {{ nota.documento_consumidor_mascarado }}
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

                            <div
                                v-if="nota.gate_producao"
                                class="rounded-md bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-200"
                                data-gate-producao
                            >
                                <p>{{ __(nota.gate_producao.mensagem, {}, 'FiscalNotes') }}</p>
                                <Link
                                    v-if="nota.gate_producao.tipo === 'venue'"
                                    :href="route('settings.fiscal.edit')"
                                    class="mt-1 inline-block text-xs font-medium underline"
                                >
                                    {{ __('Go to fiscal settings') }}
                                </Link>
                            </div>

                            <p v-if="nota.sincronizacao_expirada" class="text-xs text-amber-700 dark:text-amber-300">
                                {{ __('Synchronization expired') }}
                            </p>

                            <div
                                v-if="nota.cancelamento?.estado === 'recusado'"
                                class="text-sm text-red-700 dark:text-red-300"
                                data-cancelamento-recusa
                            >
                                <p v-if="nota.cancelamento.mensagem">
                                    {{ __(nota.cancelamento.mensagem, {}, 'FiscalNotes') }}
                                </p>
                                <p v-if="nota.cancelamento.motivo" class="text-xs">
                                    {{ nota.cancelamento.motivo }}
                                </p>
                            </div>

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
                                v-if="nota.acoes?.editar_documento"
                                size="sm"
                                variant="secondary"
                                data-editar-documento
                                @click="abrirDocumento(nota)"
                            >
                                {{ __('Correct CPF/CNPJ') }}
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
                            <AppButton
                                v-if="nota.acoes?.cancelar"
                                size="sm"
                                variant="destructive"
                                :disabled="cancelando"
                                @click="abrirCancelamento(nota)"
                            >
                                {{ __('Cancel NFC-e') }}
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

            <AppConfirmModal
                :show="modalCancelamento !== null"
                :title="__('Cancel NFC-e')"
                :message="__('Cancelling an NFC-e is irreversible.')"
                :confirm-label="__('Confirm cancellation')"
                :cancel-label="__('Cancel')"
                variant="destructive"
                :loading="cancelando"
                :confirm-disabled="!justificativaValida"
                @confirm="confirmarCancelamento"
                @cancel="fecharCancelamento"
            >
                <div v-if="modalCancelamento" class="mt-4 space-y-3">
                    <p class="text-xs text-muted-foreground">
                        {{ __('Order') }} {{ modalCancelamento.codigo_comanda ?? '—' }}
                        <span v-if="modalCancelamento.numero">· {{ __('Number') }} {{ modalCancelamento.numero }}</span>
                    </p>
                    <p v-if="modalCancelamento.chave_acesso" class="break-all text-xs text-muted-foreground">
                        {{ __('Access key') }}: {{ modalCancelamento.chave_acesso }}
                    </p>

                    <div
                        class="rounded-md border border-border bg-muted px-3 py-2 text-xs"
                        data-cancelamento-aviso-prazo
                    >
                        {{ __('SEFAZ usually accepts NFC-e cancellation up to 30 minutes after authorization.') }}
                    </div>

                    <div
                        v-if="modalCancelamento.cancelamento?.prazo_aviso_vencido"
                        class="rounded-md border border-amber-400 bg-amber-100 px-3 py-2 text-xs text-amber-800 dark:bg-amber-900 dark:text-amber-200"
                        data-cancelamento-aviso-vencido
                    >
                        {{ __('The usual 30-minute window has passed; the provider may refuse the cancellation.') }}
                    </div>

                    <div class="space-y-1">
                        <div class="flex items-center justify-between">
                            <label for="cancelamento-justificativa" class="text-sm font-medium">
                                {{ __('Justification') }}
                            </label>
                            <span class="text-xs text-muted-foreground">
                                {{ justificativaCancelamento.length }}/255
                            </span>
                        </div>
                        <textarea
                            id="cancelamento-justificativa"
                            :value="justificativaCancelamento"
                            rows="4"
                            maxlength="255"
                            class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                            :placeholder="__('Explain the reason for the cancellation (15 to 255 characters).')"
                            @input="aoDigitarJustificativa($event.target.value)"
                            @keydown.enter.prevent
                        />
                        <p
                            v-if="justificativaCancelamento.length > 0 && justificativaNormalizada.length < 15"
                            class="text-xs text-amber-700 dark:text-amber-300"
                        >
                            {{ __('Minimum 15 characters') }}
                        </p>
                        <p v-if="erroJustificativa" class="text-xs text-destructive" data-cancelamento-erro>
                            {{ __(erroJustificativa, {}, 'FiscalNotes') }}
                        </p>
                        <p v-if="erroFiscal" class="text-xs text-destructive" data-cancelamento-erro-fiscal>
                            {{ __(erroFiscal, {}, 'FiscalNotes') }}
                        </p>
                    </div>
                </div>
            </AppConfirmModal>

            <AppConfirmModal
                :show="modalDocumento !== null"
                :title="__('Correct CPF/CNPJ')"
                :message="__('Leave blank to issue without identification')"
                :confirm-label="__('Save')"
                :cancel-label="__('Cancel')"
                :loading="salvandoDocumento"
                @confirm="salvarDocumento"
                @cancel="fecharDocumento"
            >
                <div v-if="modalDocumento" class="mt-4 space-y-3" data-documento-modal>
                    <p class="text-xs text-muted-foreground">
                        {{ __('Order') }} {{ modalDocumento.codigo_comanda ?? '—' }}
                        <span v-if="modalDocumento.documento_consumidor_mascarado">
                            · {{ __('CPF/CNPJ') }}: {{ modalDocumento.documento_consumidor_mascarado }}
                        </span>
                    </p>
                    <div class="space-y-1">
                        <label for="documento-consumidor" class="text-sm font-medium">
                            {{ __('New CPF/CNPJ') }}
                        </label>
                        <input
                            id="documento-consumidor"
                            :value="documentoInput"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                            :placeholder="__('New CPF/CNPJ')"
                            @input="documentoInput = formatarDocumento($event.target.value)"
                        />
                        <p v-if="erroDocumento" class="text-xs text-destructive" data-documento-erro>
                            {{ __(erroDocumento, {}, 'FiscalNotes') }}
                        </p>
                    </div>
                </div>
            </AppConfirmModal>
        </div>
    </AppLayout>
</template>
