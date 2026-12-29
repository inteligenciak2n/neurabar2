<script setup>
import SettingsLayout from '@/Layouts/SettingsLayout.vue';
import SettingsSectionHeader from '@/Components/SettingsSectionHeader.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

defineOptions({ name: 'Fiscal' });

const __ = useTranslate();
const page = usePage();

const props = defineProps({
    settings: {
        type: Object,
        default: () => ({}),
    },
    cnpj: {
        type: String,
        default: null,
    },
    emitente_cadastrado: {
        type: Boolean,
        default: false,
    },
    certificado_valido_ate: {
        type: String,
        default: null,
    },
    certificadoAlerta: {
        type: String,
        default: null,
    },
    csc_configurado: {
        type: Boolean,
        default: false,
    },
    situacao: {
        type: Object,
        default: () => ({
            pronto: false,
            indisponivel: false,
            emitente: { configurado: false, ativo: null, ambiente: null },
            serie_nfce: { configurada: false, ultima: null },
            csc: { configurado: false },
            certificado: { ativo: false, titular_cnpj: null, valido_ate: null, vencido: false },
            pendencias: [],
        }),
    },
    vinculo_operavel: {
        type: Boolean,
        default: false,
    },
    catalogo_pendencias: {
        type: Object,
        default: () => ({ total: 0, venue: [] }),
    },
});

const fiscalForm = useForm({
    razao_social: props.settings?.razao_social ?? '',
    nome_fantasia: props.settings?.nome_fantasia ?? '',
    inscricao_estadual: props.settings?.inscricao_estadual ?? '',
    crt: props.settings?.crt ?? 1,
    regime_pis_cofins: props.settings?.regime_pis_cofins ?? '',
    uf: props.settings?.uf ?? '',
    codigo_municipio: props.settings?.codigo_municipio ?? '',
    municipio: props.settings?.municipio ?? '',
    logradouro: props.settings?.logradouro ?? '',
    numero: props.settings?.numero ?? '',
    bairro: props.settings?.bairro ?? '',
    complemento: props.settings?.complemento ?? '',
    cep: props.settings?.cep ?? '',
    telefone: props.settings?.telefone ?? '',
    serie_nfce: props.settings?.serie_nfce ?? 1,
    ultimo_numero_nfce: props.settings?.ultimo_numero_nfce ?? 0,
});

const emitenteForm = useForm({});
const certificateForm = useForm({
    arquivo: null,
    senha: '',
});
const cscForm = useForm({
    csc_id: '',
    csc_codigo: '',
});

const fileInput = ref(null);

const generalError = computed(() => {
    const erro = page.props.errors?.fiscal;

    if (Array.isArray(erro)) {
        return erro[0] ?? '';
    }

    return erro ?? '';
});

const emitenteOk = computed(
    () => Boolean(props.situacao?.emitente?.configurado) && props.situacao?.emitente?.ativo === true,
);
const serieOk = computed(() => Boolean(props.situacao?.serie_nfce?.configurada));
const cscOk = computed(() => Boolean(props.situacao?.csc?.configurado));
const certificadoOk = computed(
    () => Boolean(props.situacao?.certificado?.ativo) && props.situacao?.certificado?.vencido !== true,
);
const catalogoOk = computed(
    () => (props.catalogo_pendencias?.total ?? 0) === 0
        && (props.catalogo_pendencias?.venue?.length ?? 0) === 0,
);

const submitFiscal = () => {
    fiscalForm.put(route('settings.fiscal.update'), {
        preserveScroll: true,
        onSuccess: () => fiscalForm.defaults(),
    });
};

const registerIssuer = () => {
    emitenteForm.post(route('settings.fiscal.emitente'), {
        preserveScroll: true,
    });
};

const submitCertificate = () => {
    certificateForm.post(route('settings.fiscal.certificado'), {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => {
            certificateForm.arquivo = null;
            certificateForm.senha = '';
            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
};

const onCertificateFile = (event) => {
    certificateForm.arquivo = event.target.files?.[0] ?? null;
};

const submitCsc = () => {
    cscForm.put(route('settings.fiscal.csc'), {
        preserveScroll: true,
        onFinish: () => {
            cscForm.csc_codigo = '';
        },
    });
};
</script>

<template>
    <SettingsLayout :title="__('Fiscal')">
        <template #header>
            <SettingsSectionHeader :title="__('Fiscal')">
                <span class="block">{{ __('Issuer and certificate setup') }}</span>
                <span class="block">{{ __('Configure the fiscal issuer, A1 certificate and CSC.') }}</span>
            </SettingsSectionHeader>
        </template>

        <div class="space-y-6">
            <div
                v-if="generalError"
                class="rounded-md border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
            >
                {{ generalError }}
            </div>

            <div
                v-if="certificadoAlerta"
                class="rounded-md border border-warm-gold bg-warm-gold/20 px-4 py-3 text-sm text-ocean-deep"
                data-certificado-alerta
            >
                {{ __('Digital certificate expiring') }}
            </div>

            <div
                v-if="!vinculo_operavel"
                class="rounded-md border border-warm-gold bg-warm-gold/20 px-4 py-3 text-sm text-ocean-deep"
            >
                {{ __('The fiscal link is not operational. Please contact support.') }}
            </div>

            <AppCard :title="__('Fiscal checklist')">
                <ul class="space-y-2 text-sm">
                    <li class="flex items-center justify-between gap-2">
                        <span>{{ __('Issuer') }}</span>
                        <span :class="emitenteOk ? 'text-primary' : 'text-destructive'">
                            {{ emitenteOk ? __('OK') : __('Pending') }}
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-2">
                        <span>{{ __('NFC-e series') }}</span>
                        <span :class="serieOk ? 'text-primary' : 'text-destructive'">
                            {{ serieOk ? __('OK') : __('Pending') }}
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-2">
                        <span>{{ __('CSC') }}</span>
                        <span :class="cscOk ? 'text-primary' : 'text-destructive'">
                            {{ cscOk ? __('OK') : __('Pending') }}
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-2">
                        <span>{{ __('Certificate') }}</span>
                        <span :class="certificadoOk ? 'text-primary' : 'text-destructive'">
                            {{ certificadoOk ? __('OK') : __('Pending') }}
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-2">
                        <span>{{ __('Catalog fiscal') }}</span>
                        <Link
                            :href="route('settings.fiscal.catalogo.index')"
                            :class="catalogoOk ? 'text-primary underline' : 'text-destructive underline'"
                        >
                            {{ catalogoOk
                                ? __('OK')
                                : ((props.catalogo_pendencias?.total ?? 0) > 0
                                    ? __('Catalog fiscal: :count items pending', { count: props.catalogo_pendencias.total })
                                    : __('Pending')) }}
                        </Link>
                    </li>
                </ul>

                <p v-if="situacao?.indisponivel" class="mt-3 text-xs text-destructive">
                    {{ __('Service unavailable. Showing local state only.') }}
                </p>
                <p v-else-if="situacao?.pronto" class="mt-3 text-sm text-primary">
                    {{ __('All fiscal steps are complete.') }}
                </p>
                <ul v-if="!situacao?.indisponivel && (situacao?.pendencias?.length ?? 0) > 0" class="mt-3 list-disc pl-5 text-xs text-muted-foreground">
                    <li v-for="pendencia in situacao.pendencias" :key="pendencia">{{ pendencia }}</li>
                </ul>

                <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-xs text-muted-foreground">{{ __('CNPJ') }}</dt>
                        <dd class="font-medium">{{ cnpj || '-' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">{{ __('Issuer registered') }}</dt>
                        <dd class="font-medium">{{ emitente_cadastrado ? __('Yes') : __('No') }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">{{ __('Certificate valid until') }}</dt>
                        <dd class="font-medium">{{ certificado_valido_ate || '-' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">{{ __('CSC configured') }}</dt>
                        <dd class="font-medium">{{ csc_configurado ? __('Yes') : __('No') }}</dd>
                    </div>
                </dl>
            </AppCard>

            <form class="space-y-6" @submit.prevent="submitFiscal">
                <AppCard :title="__('Fiscal data')">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Legal name') }}</label>
                            <input v-model="fiscalForm.razao_social" type="text" maxlength="255" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.razao_social" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.razao_social }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Trade name') }}</label>
                            <input v-model="fiscalForm.nome_fantasia" type="text" maxlength="255" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.nome_fantasia" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.nome_fantasia }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('State registration') }}</label>
                            <input v-model="fiscalForm.inscricao_estadual" type="text" maxlength="20" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.inscricao_estadual" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.inscricao_estadual }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Tax regime (CRT)') }}</label>
                            <select v-model="fiscalForm.crt" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option :value="1">{{ __('CRT 1 - Simples Nacional') }}</option>
                                <option :value="3">{{ __('CRT 3 - Normal') }}</option>
                            </select>
                            <p v-if="fiscalForm.errors.crt" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.crt }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('PIS/COFINS regime') }}</label>
                            <select v-model="fiscalForm.regime_pis_cofins" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option value="">{{ __('None') }}</option>
                                <option value="cumulativo">{{ __('Cumulative') }}</option>
                                <option value="nao_cumulativo">{{ __('Non-cumulative') }}</option>
                            </select>
                            <p v-if="fiscalForm.errors.regime_pis_cofins" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.regime_pis_cofins }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('State (UF)') }}</label>
                            <input v-model="fiscalForm.uf" type="text" maxlength="2" class="w-full rounded-md border border-border px-3 py-2 text-sm uppercase dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.uf" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.uf }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Municipality code (IBGE)') }}</label>
                            <input v-model="fiscalForm.codigo_municipio" type="text" maxlength="7" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.codigo_municipio" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.codigo_municipio }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Municipality') }}</label>
                            <input v-model="fiscalForm.municipio" type="text" maxlength="120" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.municipio" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.municipio }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Street') }}</label>
                            <input v-model="fiscalForm.logradouro" type="text" maxlength="255" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.logradouro" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.logradouro }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Number') }}</label>
                            <input v-model="fiscalForm.numero" type="text" maxlength="20" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.numero" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.numero }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Neighborhood') }}</label>
                            <input v-model="fiscalForm.bairro" type="text" maxlength="120" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.bairro" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.bairro }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Complement') }}</label>
                            <input v-model="fiscalForm.complemento" type="text" maxlength="120" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.complemento" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.complemento }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('ZIP code') }}</label>
                            <input v-model="fiscalForm.cep" type="text" maxlength="9" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.cep" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.cep }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Phone') }}</label>
                            <input v-model="fiscalForm.telefone" type="text" maxlength="13" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.telefone" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.telefone }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('NFC-e series') }}</label>
                            <input v-model.number="fiscalForm.serie_nfce" type="number" min="0" max="889" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.serie_nfce" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.serie_nfce }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Last NFC-e number') }}</label>
                            <input v-model.number="fiscalForm.ultimo_numero_nfce" type="number" min="0" max="999999999" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="fiscalForm.errors.ultimo_numero_nfce" class="mt-1 text-xs text-destructive">{{ fiscalForm.errors.ultimo_numero_nfce }}</p>
                        </div>
                    </div>

                    <div class="mt-4 flex justify-end">
                        <AppButton type="submit" :loading="fiscalForm.processing">{{ __('Save fiscal data') }}</AppButton>
                    </div>
                </AppCard>
            </form>

            <AppCard :title="__('Issuer')">
                <p class="text-sm text-muted-foreground">{{ __('Register the issuer with the series defined above.') }}</p>
                <p v-if="emitenteForm.errors.fiscal" class="mt-1 text-xs text-destructive">{{ emitenteForm.errors.fiscal }}</p>
                <div class="mt-4 flex justify-end">
                    <AppButton type="button" :loading="emitenteForm.processing" :disabled="!vinculo_operavel" @click="registerIssuer">
                        {{ __('Register issuer') }}
                    </AppButton>
                </div>
            </AppCard>

            <form class="space-y-4" @submit.prevent="submitCertificate">
                <AppCard :title="__('Certificate A1 (PFX/P12)')">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('File') }}</label>
                            <input
                                ref="fileInput"
                                type="file"
                                accept=".pfx,.p12"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700"
                                @change="onCertificateFile"
                            />
                            <p v-if="certificateForm.errors.arquivo" class="mt-1 text-xs text-destructive">{{ certificateForm.errors.arquivo }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Password') }}</label>
                            <input
                                v-model="certificateForm.senha"
                                type="password"
                                autocomplete="off"
                                maxlength="128"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700"
                            />
                            <p v-if="certificateForm.errors.senha" class="mt-1 text-xs text-destructive">{{ certificateForm.errors.senha }}</p>
                        </div>
                    </div>
                    <div class="mt-4 flex justify-end">
                        <AppButton type="submit" :loading="certificateForm.processing" :disabled="!vinculo_operavel">
                            {{ __('Send certificate') }}
                        </AppButton>
                    </div>
                </AppCard>
            </form>

            <form class="space-y-4" @submit.prevent="submitCsc">
                <AppCard :title="__('CSC')">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CSC ID') }}</label>
                            <input v-model="cscForm.csc_id" type="text" maxlength="6" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="cscForm.errors.csc_id" class="mt-1 text-xs text-destructive">{{ cscForm.errors.csc_id }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CSC code') }}</label>
                            <input
                                v-model="cscForm.csc_codigo"
                                type="password"
                                autocomplete="off"
                                maxlength="64"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700"
                            />
                            <p v-if="cscForm.errors.csc_codigo" class="mt-1 text-xs text-destructive">{{ cscForm.errors.csc_codigo }}</p>
                        </div>
                    </div>
                    <div class="mt-4 flex justify-end">
                        <AppButton type="submit" :loading="cscForm.processing" :disabled="!vinculo_operavel">
                            {{ __('Set CSC') }}
                        </AppButton>
                    </div>
                </AppCard>
            </form>
        </div>
    </SettingsLayout>
</template>
