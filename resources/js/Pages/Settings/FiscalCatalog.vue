<script setup>
import SettingsLayout from '@/Layouts/SettingsLayout.vue';
import SettingsSectionHeader from '@/Components/SettingsSectionHeader.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

defineOptions({ name: 'FiscalCatalog' });

const __ = useTranslate();

const props = defineProps({
    padroes: {
        type: Object,
        default: () => ({}),
    },
    crt: {
        type: Number,
        default: null,
    },
    produtos: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, per_page: 50, total: 0 }),
    },
    combos: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, per_page: 50, total: 0 }),
    },
    pendencias: {
        type: Object,
        default: () => ({ total: 0, venue: [] }),
    },
    filtro_pendentes: {
        type: Boolean,
        default: false,
    },
});

const CSOSN_OPTIONS = ['102', '103', '300', '400'];

const defaultsForm = useForm({
    ncm_padrao: props.padroes?.ncm_padrao ?? '',
    cfop_padrao: props.padroes?.cfop_padrao ?? '5102',
    unidade_padrao: props.padroes?.unidade_padrao ?? 'UN',
    origem_padrao: props.padroes?.origem_padrao ?? 0,
    csosn_padrao: props.padroes?.csosn_padrao ?? '102',
    perfil_tributario_padrao: props.padroes?.perfil_tributario_padrao ?? 'padrao',
});

const editForm = useForm({
    ncm: '',
    cfop: '',
    unidade: '',
    origem: '',
    csosn: '',
    perfil_tributario: '',
    gtin: '',
});

const batchForm = useForm({
    ncm: '',
    cfop: '',
    unidade: '',
    origem: '',
    csosn: '',
    perfil_tributario: '',
    gtin: '',
});

const editingKey = ref(null);
const selected = ref([]);

const itemFields = ['ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario', 'gtin'];

const filtroLink = computed(() => (
    props.filtro_pendentes
        ? route('settings.fiscal.catalogo.index')
        : route('settings.fiscal.catalogo.index', { pendentes: 1 })
));

const selectedTargets = computed(() => selected.value.map((chave) => {
    const [tipo, ...rest] = chave.split(':');

    return { tipo, id: rest.join(':') };
}));

function startEdit(tipo, item) {
    editingKey.value = `${tipo}:${item.id}`;
    editForm.clearErrors();

    itemFields.forEach((campo) => {
        const valor = item[campo];
        editForm[campo] = valor === null || valor === undefined ? '' : String(valor);
    });
}

function cancelEdit() {
    editingKey.value = null;
    editForm.reset();
}

function buildCampos(source) {
    const campos = {};

    itemFields.forEach((campo) => {
        const bruto = source[campo];

        if (bruto === '' || bruto === null || bruto === undefined) {
            return;
        }

        if (campo === 'origem') {
            campos[campo] = Number(bruto);
        } else {
            campos[campo] = String(bruto).trim();
        }
    });

    return campos;
}

function submitEdit(tipo, item) {
    const routeName = tipo === 'produto'
        ? 'settings.fiscal.catalogo.produtos.update'
        : 'settings.fiscal.catalogo.combos.update';

    const campos = buildCampos(editForm);
    const payload = {};

    itemFields.forEach((campo) => {
        payload[campo] = Object.prototype.hasOwnProperty.call(campos, campo) ? campos[campo] : null;
    });

    editForm.transform(() => payload).put(route(routeName, item.id), {
        preserveScroll: true,
        onSuccess: () => {
            editingKey.value = null;
            editForm.reset();
        },
    });
}

function submitDefaults() {
    defaultsForm.put(route('settings.fiscal.catalogo.padroes'), {
        preserveScroll: true,
    });
}

function toggleSelection(tipo, id) {
    const chave = `${tipo}:${id}`;

    if (selected.value.includes(chave)) {
        selected.value = selected.value.filter((item) => item !== chave);

        return;
    }

    if (selected.value.length >= 200) {
        return;
    }

    selected.value = [...selected.value, chave];
}

function isSelected(tipo, id) {
    return selected.value.includes(`${tipo}:${id}`);
}

function submitBatch() {
    batchForm.transform(() => ({
        alvos: selectedTargets.value,
        campos: buildCampos(batchForm),
    })).put(route('settings.fiscal.catalogo.lote'), {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = [];
            batchForm.reset();
        },
    });
}

function submitBatchDisabled() {
    return selectedTargets.value.length < 1
        || selectedTargets.value.length > 200
        || Object.keys(buildCampos(batchForm)).length === 0;
}
</script>

<template>
    <SettingsLayout :title="__('Fiscal catalog')">
        <template #header>
            <SettingsSectionHeader :title="__('Fiscal catalog')">
                <span class="block">{{ __('Catalog defaults') }}</span>
                <span class="block">{{ __('Configure the default fiscal values inherited by products and combos.') }}</span>
                <template #actions>
                    <AppButton variant="secondary" :href="route('settings.fiscal.edit')">{{ __('Go to fiscal settings') }}</AppButton>
                </template>
            </SettingsSectionHeader>
        </template>

        <div class="space-y-6">
            <div
                v-if="crt === null"
                class="rounded-md border border-warm-gold bg-warm-gold/20 px-4 py-3 text-sm text-ocean-deep"
            >
                {{ __('Set the tax regime (CRT) in Fiscal settings first') }}
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span :class="pendencias.total > 0 ? 'text-destructive' : 'text-primary'">
                    {{ __('Pending items: :count', { count: pendencias.total }) }}
                </span>
                <Link :href="filtroLink" class="underline">
                    {{ filtro_pendentes ? __('Show all items') : __('Show only pending items') }}
                </Link>
            </div>

            <form class="space-y-6" @submit.prevent="submitDefaults">
                <AppCard :title="__('Catalog defaults')">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('NCM default') }}</label>
                            <input v-model="defaultsForm.ncm_padrao" type="text" maxlength="10" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="defaultsForm.errors.ncm_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.ncm_padrao }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CFOP default') }}</label>
                            <input v-model="defaultsForm.cfop_padrao" type="text" maxlength="4" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="defaultsForm.errors.cfop_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.cfop_padrao }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Unit default') }}</label>
                            <input v-model="defaultsForm.unidade_padrao" type="text" maxlength="6" class="w-full rounded-md border border-border px-3 py-2 text-sm uppercase dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="defaultsForm.errors.unidade_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.unidade_padrao }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Origin default') }}</label>
                            <input v-model.number="defaultsForm.origem_padrao" type="number" min="0" max="8" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                            <p v-if="defaultsForm.errors.origem_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.origem_padrao }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CSOSN default') }}</label>
                            <select v-model="defaultsForm.csosn_padrao" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option v-for="csosn in CSOSN_OPTIONS" :key="csosn" :value="csosn">{{ csosn }}</option>
                            </select>
                            <p v-if="defaultsForm.errors.csosn_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.csosn_padrao }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Tax profile default') }}</label>
                            <select v-model="defaultsForm.perfil_tributario_padrao" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option value="padrao">{{ __('Standard') }}</option>
                                <option value="monofasico_pis_cofins">{{ __('Monophasic PIS/COFINS') }}</option>
                            </select>
                            <p v-if="defaultsForm.errors.perfil_tributario_padrao" class="mt-1 text-xs text-destructive">{{ defaultsForm.errors.perfil_tributario_padrao }}</p>
                        </div>
                    </div>

                    <div class="mt-4 flex justify-end">
                        <AppButton type="submit" :loading="defaultsForm.processing">{{ __('Save defaults') }}</AppButton>
                    </div>
                </AppCard>
            </form>

            <form class="space-y-4" @submit.prevent="submitBatch">
                <AppCard :title="__('Batch update')">
                    <p class="text-sm text-muted-foreground">{{ __('Select items with the checkbox and fill only the fields to change.') }}</p>
                    <p class="mt-1 text-sm font-medium">{{ __('Selected: :count', { count: selectedTargets.length }) }}</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('NCM') }}</label>
                            <input v-model="batchForm.ncm" type="text" maxlength="10" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CFOP') }}</label>
                            <input v-model="batchForm.cfop" type="text" maxlength="4" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Unit') }}</label>
                            <input v-model="batchForm.unidade" type="text" maxlength="6" class="w-full rounded-md border border-border px-3 py-2 text-sm uppercase dark:border-gray-700 dark:bg-gray-700" />
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Origin') }}</label>
                            <input v-model="batchForm.origem" type="number" min="0" max="8" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('CSOSN') }}</label>
                            <select v-model="batchForm.csosn" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option value=""></option>
                                <option v-for="csosn in CSOSN_OPTIONS" :key="csosn" :value="csosn">{{ csosn }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Tax profile') }}</label>
                            <select v-model="batchForm.perfil_tributario" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700">
                                <option value=""></option>
                                <option value="padrao">{{ __('Standard') }}</option>
                                <option value="monofasico_pis_cofins">{{ __('Monophasic PIS/COFINS') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('GTIN') }}</label>
                            <input v-model="batchForm.gtin" type="text" maxlength="14" class="w-full rounded-md border border-border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-700" />
                        </div>
                    </div>
                    <p v-if="batchForm.errors.campos" class="mt-1 text-xs text-destructive">{{ batchForm.errors.campos }}</p>
                    <p v-if="batchForm.errors.alvos" class="mt-1 text-xs text-destructive">{{ batchForm.errors.alvos }}</p>
                    <div class="mt-4 flex justify-end">
                        <AppButton type="submit" :loading="batchForm.processing" :disabled="submitBatchDisabled()">
                            {{ __('Apply in batch') }}
                        </AppButton>
                    </div>
                </AppCard>

                <AppCard :title="__('Products')">
                    <p v-if="produtos.data.length === 0" class="text-sm text-muted-foreground">
                        {{ filtro_pendentes ? __('No pending products found.') : __('No products found.') }}
                    </p>
                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-border text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-muted-foreground">
                                    <th class="px-2 py-2">{{ __('Select') }}</th>
                                    <th class="px-2 py-2">{{ __('Name') }}</th>
                                    <th class="px-2 py-2">{{ __('Category') }}</th>
                                    <th class="px-2 py-2">{{ __('Status') }}</th>
                                    <th class="px-2 py-2">{{ __('NCM') }}</th>
                                    <th class="px-2 py-2">{{ __('CFOP') }}</th>
                                    <th class="px-2 py-2">{{ __('Unit') }}</th>
                                    <th class="px-2 py-2">{{ __('Origin') }}</th>
                                    <th class="px-2 py-2">{{ __('CSOSN') }}</th>
                                    <th class="px-2 py-2">{{ __('Tax profile') }}</th>
                                    <th class="px-2 py-2">{{ __('GTIN') }}</th>
                                    <th class="px-2 py-2">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr v-for="item in produtos.data" :key="item.id">
                                    <td class="px-2 py-2">
                                        <input type="checkbox" :checked="isSelected('produto', item.id)" @change="toggleSelection('produto', item.id)" />
                                    </td>
                                    <td class="px-2 py-2">
                                        <span class="font-medium">{{ item.nome }}</span>
                                        <span v-if="item.campos_pendentes.length > 0" class="ml-2 inline-flex rounded bg-destructive/10 px-2 py-0.5 text-xs text-destructive">
                                            {{ __('Pending') }}: {{ item.campos_pendentes.join(', ') }}
                                        </span>
                                    </td>
                                    <td class="px-2 py-2">{{ item.categoria || '-' }}</td>
                                    <td class="px-2 py-2">{{ item.ativo ? __('Active') : __('Inactive') }}</td>
                                    <template v-if="editingKey === `produto:${item.id}`">
                                        <td class="px-2 py-2"><input v-model="editForm.ncm" type="text" maxlength="10" class="w-28 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.cfop" type="text" maxlength="4" class="w-20 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.unidade" type="text" maxlength="6" class="w-20 rounded border border-border px-2 py-1 text-sm uppercase dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.origem" type="number" min="0" max="8" class="w-16 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2">
                                            <select v-model="editForm.csosn" class="w-24 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700">
                                                <option value=""></option>
                                                <option v-for="csosn in CSOSN_OPTIONS" :key="csosn" :value="csosn">{{ csosn }}</option>
                                            </select>
                                        </td>
                                        <td class="px-2 py-2">
                                            <select v-model="editForm.perfil_tributario" class="w-36 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700">
                                                <option value=""></option>
                                                <option value="padrao">{{ __('Standard') }}</option>
                                                <option value="monofasico_pis_cofins">{{ __('Monophasic PIS/COFINS') }}</option>
                                            </select>
                                        </td>
                                        <td class="px-2 py-2"><input v-model="editForm.gtin" type="text" maxlength="14" class="w-32 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2">
                                            <div class="flex gap-1">
                                                <AppButton size="sm" :loading="editForm.processing" @click="submitEdit('produto', item)">{{ __('Save') }}</AppButton>
                                                <AppButton size="sm" variant="secondary" @click="cancelEdit">{{ __('Cancel') }}</AppButton>
                                            </div>
                                        </td>
                                    </template>
                                    <template v-else>
                                        <td class="px-2 py-2">{{ item.ncm || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.cfop || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.unidade || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.origem ?? '-' }}</td>
                                        <td class="px-2 py-2">{{ item.csosn || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.perfil_tributario || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.gtin || '-' }}</td>
                                        <td class="px-2 py-2">
                                            <AppButton size="sm" variant="secondary" @click="startEdit('produto', item)">{{ __('Edit') }}</AppButton>
                                        </td>
                                    </template>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="editingKey && editForm.errors" class="mt-2 space-y-1 text-xs text-destructive">
                        <p v-for="(erros, campo) in editForm.errors" :key="`produto-${campo}`">{{ erros }}</p>
                    </div>
                </AppCard>

                <AppCard :title="__('Combos')">
                    <p v-if="combos.data.length === 0" class="text-sm text-muted-foreground">
                        {{ filtro_pendentes ? __('No pending combos found.') : __('No combos found.') }}
                    </p>
                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-border text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-muted-foreground">
                                    <th class="px-2 py-2">{{ __('Select') }}</th>
                                    <th class="px-2 py-2">{{ __('Name') }}</th>
                                    <th class="px-2 py-2">{{ __('Status') }}</th>
                                    <th class="px-2 py-2">{{ __('NCM') }}</th>
                                    <th class="px-2 py-2">{{ __('CFOP') }}</th>
                                    <th class="px-2 py-2">{{ __('Unit') }}</th>
                                    <th class="px-2 py-2">{{ __('Origin') }}</th>
                                    <th class="px-2 py-2">{{ __('CSOSN') }}</th>
                                    <th class="px-2 py-2">{{ __('Tax profile') }}</th>
                                    <th class="px-2 py-2">{{ __('GTIN') }}</th>
                                    <th class="px-2 py-2">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr v-for="item in combos.data" :key="item.id">
                                    <td class="px-2 py-2">
                                        <input type="checkbox" :checked="isSelected('combo', item.id)" @change="toggleSelection('combo', item.id)" />
                                    </td>
                                    <td class="px-2 py-2">
                                        <span class="font-medium">{{ item.nome }}</span>
                                        <span v-if="item.campos_pendentes.length > 0" class="ml-2 inline-flex rounded bg-destructive/10 px-2 py-0.5 text-xs text-destructive">
                                            {{ __('Pending') }}: {{ item.campos_pendentes.join(', ') }}
                                        </span>
                                    </td>
                                    <td class="px-2 py-2">{{ item.ativo ? __('Active') : __('Inactive') }}</td>
                                    <template v-if="editingKey === `combo:${item.id}`">
                                        <td class="px-2 py-2"><input v-model="editForm.ncm" type="text" maxlength="10" class="w-28 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.cfop" type="text" maxlength="4" class="w-20 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.unidade" type="text" maxlength="6" class="w-20 rounded border border-border px-2 py-1 text-sm uppercase dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2"><input v-model="editForm.origem" type="number" min="0" max="8" class="w-16 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2">
                                            <select v-model="editForm.csosn" class="w-24 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700">
                                                <option value=""></option>
                                                <option v-for="csosn in CSOSN_OPTIONS" :key="csosn" :value="csosn">{{ csosn }}</option>
                                            </select>
                                        </td>
                                        <td class="px-2 py-2">
                                            <select v-model="editForm.perfil_tributario" class="w-36 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700">
                                                <option value=""></option>
                                                <option value="padrao">{{ __('Standard') }}</option>
                                                <option value="monofasico_pis_cofins">{{ __('Monophasic PIS/COFINS') }}</option>
                                            </select>
                                        </td>
                                        <td class="px-2 py-2"><input v-model="editForm.gtin" type="text" maxlength="14" class="w-32 rounded border border-border px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-700" /></td>
                                        <td class="px-2 py-2">
                                            <div class="flex gap-1">
                                                <AppButton size="sm" :loading="editForm.processing" @click="submitEdit('combo', item)">{{ __('Save') }}</AppButton>
                                                <AppButton size="sm" variant="secondary" @click="cancelEdit">{{ __('Cancel') }}</AppButton>
                                            </div>
                                        </td>
                                    </template>
                                    <template v-else>
                                        <td class="px-2 py-2">{{ item.ncm || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.cfop || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.unidade || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.origem ?? '-' }}</td>
                                        <td class="px-2 py-2">{{ item.csosn || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.perfil_tributario || '-' }}</td>
                                        <td class="px-2 py-2">{{ item.gtin || '-' }}</td>
                                        <td class="px-2 py-2">
                                            <AppButton size="sm" variant="secondary" @click="startEdit('combo', item)">{{ __('Edit') }}</AppButton>
                                        </td>
                                    </template>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </AppCard>
            </form>
        </div>
    </SettingsLayout>
</template>
