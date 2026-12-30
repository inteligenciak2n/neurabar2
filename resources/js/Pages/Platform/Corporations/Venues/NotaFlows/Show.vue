<script setup>
import PlatformLayout from '@/Layouts/PlatformLayout.vue';
import { useForm, usePage, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

const props = defineProps({
    corporation: Object,
    venue: Object,
    estado: { type: String, default: null },
    estado_remoto: { type: String, default: null },
    organizacao_uuid: { type: String, default: null },
    credencial_client_id: { type: String, default: null },
    escopos: { type: Array, default: () => [] },
    credencial_rotacionada_em: { type: String, default: null },
    ultima_reconciliacao_em: { type: String, default: null },
    ultimo_erro_codigo: { type: String, default: null },
    provisionado_em: { type: String, default: null },
    encerrado_em: { type: String, default: null },
    transferencia: { type: Object, default: null },
    pode_provisionar: Boolean,
    pode_rotacionar: Boolean,
    pode_encerrar: Boolean,
    pode_verificar_transferencia: Boolean,
});

const __ = useTranslate();

const form = useForm({
    usuario_nome: '',
    usuario_email: '',
});

const alertaRevendedor = computed(() => {
    if (props.ultimo_erro_codigo === 'revendedor_suspenso') {
        return __('NotaFlows reseller suspended');
    }

    if (props.ultimo_erro_codigo === 'revendedor_encerrado') {
        return __('NotaFlows reseller closed');
    }

    return null;
});

const estadoTransferencia = computed(() => {
    if (! props.transferencia) {
        return null;
    }

    const rotulos = {
        pendente: __('Pending request'),
        solicitada: __('Waiting for holder consent'),
        consentida: __('Holder consented'),
        aprovada: __('Approved by origin reseller'),
        recusada: __('Rejected'),
        expirada: __('Expired'),
        cancelada: __('Cancelled'),
        em_arbitragem: __('In arbitration'),
        concluida: __('Completed'),
        aguardando_cota: __('Waiting for monthly quota'),
        aguardando_conversao_manual: __('Waiting for wholesale conversion'),
        bloqueada: __('Blocked'),
    };

    return rotulos[props.transferencia.estado] ?? __('Unknown state');
});

const motivoRecusaTraduzido = computed(() => {
    const motivo = props.transferencia?.motivo_recusa;

    if (! motivo) {
        return null;
    }

    const rotulos = {
        pendencias_contratuais: __('Contractual pending issues'),
        contrato_em_vigor: __('Contract still in force'),
        solicitacao_indevida: __('Improper request'),
        outro: __('Other reason'),
    };

    return rotulos[motivo] ?? __('Other reason');
});

const avisoTransferencia = computed(() => {
    const transferencia = props.transferencia;

    if (! transferencia) {
        return null;
    }

    switch (transferencia.estado) {
        case 'solicitada':
            return __('The holder must consent in the NotaFlows app within 72 hours');
        case 'aguardando_conversao_manual':
            return __('Waiting for NotaFlows to convert the organization to wholesale (manual step)');
        case 'aguardando_cota':
            return __('Monthly transfer quota reached; waiting to retry');
        case 'em_arbitragem':
            return __('Waiting for NotaFlows support arbitration');
        case 'bloqueada':
            return __('The transfer request is blocked; check the last error code');
        case 'concluida':
            return transferencia.retomada ? null : __('Transfer completed; waiting for the link to resume');
        default:
            return null;
    }
});

const verificarTransferencia = () => {
    router.post(route('platform.corporations.venues.notaflows.transferencia.verificar', [props.corporation.id, props.venue.id]), {}, { preserveScroll: true });
};

const provisionar = () => {
    form.post(route('platform.corporations.venues.notaflows.provisionar', [props.corporation.id, props.venue.id]), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const rotacionar = () => {
    if (confirm(__('Rotate the NotaFlows credential? The previous secret will stop working.'))) {
        router.post(route('platform.corporations.venues.notaflows.rotacionar', [props.corporation.id, props.venue.id]), {}, { preserveScroll: true });
    }
};

const encerrar = () => {
    if (confirm(__('Close the NotaFlows link for this venue?'))) {
        router.post(route('platform.corporations.venues.notaflows.encerrar', [props.corporation.id, props.venue.id]), {}, { preserveScroll: true });
    }
};
</script>

<template>
    <PlatformLayout :title="__('NotaFlows')">
        <template #header>
            <div class="flex min-w-0 items-center gap-3 text-sm">
                <span class="text-muted-foreground">{{ corporation.name }}</span>
                <span class="text-muted-foreground">/</span>
                <h1 class="truncate font-heading text-xl font-bold text-ocean-deep dark:text-gray-100">
                    {{ venue.name }} — {{ __('NotaFlows') }}
                </h1>
            </div>
        </template>

        <div class="max-w-3xl space-y-6">
            <div
                v-if="alertaRevendedor"
                role="alert"
                class="rounded-xl border border-destructive/40 bg-destructive/10 p-4 text-sm font-medium text-destructive"
            >
                {{ alertaRevendedor }}
            </div>

            <section v-if="transferencia" class="space-y-4 rounded-xl bg-white p-6 shadow-card dark:bg-gray-800">
                <div class="flex items-center justify-between gap-3 border-b pb-2 dark:border-gray-700">
                    <h2 class="font-heading font-semibold text-ocean-deep dark:text-gray-100">
                        {{ __('Transfer request') }}
                    </h2>
                    <button
                        v-if="pode_verificar_transferencia"
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm font-medium text-ocean-deep hover:bg-muted dark:border-gray-600 dark:text-gray-100"
                        @click="verificarTransferencia"
                    >
                        {{ __('Check now') }}
                    </button>
                </div>

                <div
                    v-if="avisoTransferencia"
                    role="status"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                >
                    {{ avisoTransferencia }}
                </div>

                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-muted-foreground">{{ __('Transfer state') }}</dt>
                        <dd class="font-medium text-ocean-deep dark:text-gray-100">{{ estadoTransferencia }}</dd>
                    </div>
                    <div v-if="motivoRecusaTraduzido">
                        <dt class="text-muted-foreground">{{ __('Rejection reason') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ motivoRecusaTraduzido }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Attempt') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ transferencia.tentativa }}</dd>
                    </div>
                    <div v-if="transferencia.expira_em">
                        <dt class="text-muted-foreground">{{ __('Consent expires at') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ transferencia.expira_em }}</dd>
                    </div>
                    <div v-if="transferencia.ultima_consulta_em">
                        <dt class="text-muted-foreground">{{ __('Last check') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ transferencia.ultima_consulta_em }}</dd>
                    </div>
                    <div v-if="transferencia.proxima_consulta_em">
                        <dt class="text-muted-foreground">{{ __('Next check') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ transferencia.proxima_consulta_em }}</dd>
                    </div>
                    <div v-if="transferencia.ultimo_erro_codigo">
                        <dt class="text-muted-foreground">{{ __('Last error') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ transferencia.ultimo_erro_codigo }}</dd>
                    </div>
                </dl>
            </section>

            <section class="space-y-4 rounded-xl bg-white p-6 shadow-card dark:bg-gray-800">
                <h2 class="border-b pb-2 font-heading font-semibold text-ocean-deep dark:border-gray-700 dark:text-gray-100">
                    {{ __('Provisioning status') }}
                </h2>

                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-muted-foreground">{{ __('State') }}</dt>
                        <dd class="font-medium text-ocean-deep dark:text-gray-100">{{ estado ?? __('Not provisioned') }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Remote state') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ estado_remoto ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Organization UUID') }}</dt>
                        <dd class="break-all text-ocean-deep dark:text-gray-100">{{ organizacao_uuid ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Credential client ID') }}</dt>
                        <dd class="break-all text-ocean-deep dark:text-gray-100">{{ credencial_client_id ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Scopes') }}</dt>
                        <dd class="flex flex-wrap gap-1">
                            <span
                                v-for="escopo in escopos"
                                :key="escopo"
                                class="rounded-full bg-muted px-2 py-0.5 text-xs text-ocean-deep dark:bg-gray-700 dark:text-gray-100"
                            >
                                {{ escopo }}
                            </span>
                            <span v-if="! escopos.length" class="text-ocean-deep dark:text-gray-100">—</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Last error') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ ultimo_erro_codigo ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Provisioned at') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ provisionado_em ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Credential rotated at') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ credencial_rotacionada_em ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Last reconciliation') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ ultima_reconciliacao_em ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">{{ __('Closed at') }}</dt>
                        <dd class="text-ocean-deep dark:text-gray-100">{{ encerrado_em ?? '—' }}</dd>
                    </div>
                </dl>
            </section>

            <section v-if="pode_provisionar" class="space-y-4 rounded-xl bg-white p-6 shadow-card dark:bg-gray-800">
                <h2 class="border-b pb-2 font-heading font-semibold text-ocean-deep dark:border-gray-700 dark:text-gray-100">
                    {{ __('Provision NotaFlows') }}
                </h2>

                <form class="space-y-4" @submit.prevent="provisionar">
                    <p class="text-sm text-muted-foreground">
                        {{ __('Leave the initial user blank to use the venue owner.') }}
                    </p>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-300">{{ __('Initial user name') }}</label>
                            <input v-model="form.usuario_nome" type="text" class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                            <p v-if="form.errors.usuario_nome" class="mt-1 text-xs text-destructive">{{ form.errors.usuario_nome }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-300">{{ __('Initial user email') }}</label>
                            <input v-model="form.usuario_email" type="email" class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                            <p v-if="form.errors.usuario_email" class="mt-1 text-xs text-destructive">{{ form.errors.usuario_email }}</p>
                        </div>
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" :disabled="form.processing" class="rounded-md bg-primary px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary/90 disabled:opacity-60">
                            {{ __('Provision') }}
                        </button>
                    </div>
                </form>
            </section>

            <section v-if="pode_rotacionar || pode_encerrar" class="flex flex-wrap justify-end gap-3 rounded-xl bg-white p-6 shadow-card dark:bg-gray-800">
                <button
                    v-if="pode_rotacionar"
                    type="button"
                    class="rounded-md border border-border px-4 py-2 text-sm font-medium text-ocean-deep hover:bg-muted dark:border-gray-600 dark:text-gray-100"
                    @click="rotacionar"
                >
                    {{ __('Rotate credential') }}
                </button>
                <button
                    v-if="pode_encerrar"
                    type="button"
                    class="rounded-md bg-destructive px-4 py-2 text-sm font-medium text-white hover:bg-destructive/90"
                    @click="encerrar"
                >
                    {{ __('Close link') }}
                </button>
            </section>
        </div>
    </PlatformLayout>
</template>
