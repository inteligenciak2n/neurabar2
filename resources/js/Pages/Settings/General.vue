<script setup>
import SettingsLayout from '@/Layouts/SettingsLayout.vue';
import SettingsSectionHeader from '@/Components/SettingsSectionHeader.vue';
import AppCard from '@/Components/AppCard.vue';
import { useAutosaveForm } from '@/Composables/useAutosaveForm';
import { useSettingsEditing } from '@/Composables/useSettingsEditing';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    settings: Object,
    venue: Object,
    coverChargeOptions: {
        type: Array,
        default: () => [],
    },
    suggestedCoverOptions: {
        type: Array,
        default: () => [],
    },
});

const emptyCoverOption = () => ({ id: null, name: '', amount: '0.00', namedAsText: false });

const form = useForm({
    cover_charge: props.settings?.cover_charge ?? '',
    cover_charge_options: (props.coverChargeOptions ?? []).map((option) => ({
        id: option.id,
        name: option.name,
        amount: option.amount,
        namedAsText: Boolean(String(option.name ?? '').trim()),
    })),
    service_fee_percent: props.settings?.service_fee_percent ?? '',
    checkout_discount_enabled: Boolean(props.settings?.checkout_discount_enabled ?? false),
    checkout_discount_max_amount: props.settings?.checkout_discount_max_amount ?? '',
    checkout_discount_max_percent: props.settings?.checkout_discount_max_percent ?? '',
    table_count: props.settings?.table_count ?? '',
    require_table: props.venue?.require_table ?? false,
    require_tab: props.venue?.require_tab ?? false,
    require_location: props.venue?.require_location ?? false,
    latitude: props.venue?.latitude ?? '',
    longitude: props.venue?.longitude ?? '',
    require_geolocation: props.venue?.require_geolocation ?? false,
});

const submit = () => {
    form.put(route('settings.general.update'), {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
};

const { persist } = useAutosaveForm(form, submit);
const { enableEditing } = useSettingsEditing();

const usedCoverNames = computed(() =>
    form.cover_charge_options
        .map((option) => String(option.name ?? '').trim().toLowerCase())
        .filter(Boolean),
);

const availableCoverSuggestions = computed(() =>
    (props.suggestedCoverOptions ?? []).filter(
        (name) => !usedCoverNames.value.includes(String(name).trim().toLowerCase()),
    ),
);

const addCoverOption = (name = '') => {
    enableEditing();
    form.cover_charge_options.push({
        ...emptyCoverOption(),
        name,
        namedAsText: String(name).trim() !== '',
    });

    if (String(name).trim() !== '') {
        persist();
    }
};

const removeCoverOption = (index) => {
    enableEditing();
    form.cover_charge_options.splice(index, 1);
    persist();
};

const setCheckoutDiscountEnabled = (enabled) => {
    enableEditing();
    form.checkout_discount_enabled = enabled;
    persist();
};
</script>

<template>
    <SettingsLayout :title="__('General Settings')">
        <template #header>
            <SettingsSectionHeader :title="__('General Settings')">
                <span class="block">{{ __('Cover charge and service fee') }}</span>
                <span class="block">{{ __('and how many tables you have') }}</span>
            </SettingsSectionHeader>
        </template>

        <form class="space-y-6" @submit.prevent="submit">
            <AppCard :title="__('Fees and services charged to the customer')">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Cover Charge (R$)') }}</label>
                        <input
                            v-model="form.cover_charge"
                            type="number"
                            step="0.01"
                            min="0"
                            class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                        />
                        <p class="mt-1 text-xs text-muted-foreground dark:text-gray-400">{{ __('Enter the establishment cover charge or entry fee if it applies equally to all customers.') }}</p>
                        <p class="mt-1 text-xs text-muted-foreground dark:text-gray-400">{{ __('This cover is charged per person. Extra options such as buffet are added on top.') }}</p>
                        <p v-if="form.errors.cover_charge" class="mt-1 text-xs text-destructive">{{ form.errors.cover_charge }}</p>
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Service Fee (%)') }}</label>
                        <div class="relative">
                            <input
                                v-model="form.service_fee_percent"
                                type="number"
                                step="0.01"
                                min="0"
                                max="100"
                                class="w-full rounded-md border border-border px-3 py-2 pr-8 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-muted-foreground dark:text-gray-400">%</span>
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground dark:text-gray-400">{{ __('Fee charged on the products from the menu.') }}</p>
                        <p v-if="form.errors.service_fee_percent" class="mt-1 text-xs text-destructive">{{ form.errors.service_fee_percent }}</p>
                    </div>
                </div>

                <div class="mt-6 border-t border-border pt-5 dark:border-gray-700" data-cover-options>
                    <p class="text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Cover options by category') }}</p>
                    <p class="mt-1 text-xs text-muted-foreground dark:text-gray-400">{{ __('Use this for buffet or cover prices that change by person, such as man, woman, child, senior or exempt.') }}</p>

                    <p v-if="availableCoverSuggestions.length" class="mt-3 text-sm text-ocean-deep dark:text-gray-100">
                        <template v-for="(name, index) in availableCoverSuggestions" :key="name">
                            <button
                                type="button"
                                data-enable-editing
                                data-cover-suggestion
                                class="text-sm text-ocean-deep underline-offset-2 hover:underline dark:text-gray-100"
                                @click="addCoverOption(name)"
                            >{{ name }}</button><span v-if="index < availableCoverSuggestions.length - 1" class="text-muted-foreground">, </span>
                        </template>
                    </p>

                    <div v-if="form.cover_charge_options.length" class="mt-4 space-y-2">
                        <div
                            v-for="(option, index) in form.cover_charge_options"
                            :key="option.id || `new-${index}`"
                            data-cover-option-row
                            class="grid grid-cols-[minmax(0,1fr)_7rem_auto] items-center gap-2"
                        >
                            <p
                                v-if="option.namedAsText"
                                data-cover-option-name
                                class="text-sm text-ocean-deep dark:text-gray-100"
                            >
                                {{ option.name }}
                            </p>
                            <input
                                v-else
                                v-model="option.name"
                                type="text"
                                maxlength="80"
                                data-enable-editing
                                :placeholder="__('e.g. Child')"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                            <input
                                v-model="option.amount"
                                type="number"
                                step="0.01"
                                min="0"
                                data-enable-editing
                                :placeholder="__('0.00')"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                            <button
                                type="button"
                                data-enable-editing
                                class="text-sm text-destructive hover:underline"
                                @click="removeCoverOption(index)"
                            >
                                {{ __('Remove') }}
                            </button>
                        </div>
                    </div>
                    <p v-if="form.errors.cover_charge_options" class="mt-2 text-xs text-destructive">{{ form.errors.cover_charge_options }}</p>

                    <button
                        type="button"
                        data-enable-editing
                        data-add-cover-option
                        class="mt-4 text-sm font-medium text-primary hover:underline"
                        @click="addCoverOption()"
                    >
                        + {{ __('Add cover option') }}
                    </button>
                </div>
            </AppCard>

            <AppCard :title="__('Checkout discount')">
                <div class="space-y-4" data-checkout-discount-settings>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-medium text-ocean-deep dark:text-gray-100">
                                {{ __('Allow discount at checkout') }}
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground dark:text-gray-400">
                                {{ __('When enabled, the cashier can apply a discount with a mandatory reason when closing a bill.') }}
                            </p>
                        </div>
                        <div class="inline-flex rounded-lg border border-border bg-muted/40 p-0.5 dark:border-gray-700 dark:bg-gray-800" data-checkout-discount-toggle>
                            <button
                                type="button"
                                data-enable-editing
                                data-discount-yes
                                class="min-w-[64px] rounded-md px-3 py-1.5 text-sm font-semibold transition"
                                :class="form.checkout_discount_enabled
                                    ? 'bg-primary text-white shadow-xs'
                                    : 'text-ocean-deep hover:bg-muted dark:text-gray-300'"
                                @click="setCheckoutDiscountEnabled(true)"
                            >
                                {{ __('Yes') }}
                            </button>
                            <button
                                type="button"
                                data-enable-editing
                                data-discount-no
                                class="min-w-[64px] rounded-md px-3 py-1.5 text-sm font-semibold transition"
                                :class="!form.checkout_discount_enabled
                                    ? 'bg-primary text-white shadow-xs'
                                    : 'text-ocean-deep hover:bg-muted dark:text-gray-300'"
                                @click="setCheckoutDiscountEnabled(false)"
                            >
                                {{ __('No') }}
                            </button>
                        </div>
                    </div>

                    <div v-if="form.checkout_discount_enabled" class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2 dark:border-gray-700" data-checkout-discount-limits>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">
                                {{ __('Maximum discount amount (R$)') }}
                            </label>
                            <input
                                v-model="form.checkout_discount_max_amount"
                                type="number"
                                step="0.01"
                                min="0"
                                :placeholder="__('No limit')"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                            <p v-if="form.errors.checkout_discount_max_amount" class="mt-1 text-xs text-destructive">
                                {{ form.errors.checkout_discount_max_amount }}
                            </p>
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">
                                {{ __('Maximum discount percentage (%)') }}
                            </label>
                            <div class="relative">
                                <input
                                    v-model="form.checkout_discount_max_percent"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    :placeholder="__('No limit')"
                                    class="w-full rounded-md border border-border px-3 py-2 pr-8 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                                />
                                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-muted-foreground dark:text-gray-400">%</span>
                            </div>
                            <p v-if="form.errors.checkout_discount_max_percent" class="mt-1 text-xs text-destructive">
                                {{ form.errors.checkout_discount_max_percent }}
                            </p>
                        </div>

                        <p class="text-xs text-muted-foreground sm:col-span-2 dark:text-gray-400">
                            {{ __('You can set a fixed amount limit, a percentage limit, or both (the lower limit applies). Leave blank for no limit.') }}
                        </p>
                    </div>
                </div>
            </AppCard>

            <AppCard :title="__('Maximum number of tables')">
                <div>
                    <div class="max-w-xs">
                        <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Table Count') }}</label>
                        <input
                            v-model="form.table_count"
                            type="number"
                            min="0"
                            class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                        />
                    </div>
                    <p class="mt-1 max-w-md text-xs text-muted-foreground dark:text-gray-400">{{ __('This information helps the waiter find the table when taking the order.') }}</p>
                    <p v-if="form.errors.table_count" class="mt-1 text-xs text-destructive">{{ form.errors.table_count }}</p>
                </div>
            </AppCard>

            <AppCard :title="__('Operational Requirements')">
                <div class="space-y-3">
                    <label class="flex cursor-pointer items-center gap-3">
                        <input v-model="form.require_table" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus:ring-primary dark:border-gray-700" />
                        <span class="text-sm text-ocean-deep dark:text-gray-100">{{ __('Require table number on orders') }}</span>
                    </label>

                    <label class="flex cursor-pointer items-center gap-3">
                        <input v-model="form.require_tab" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus:ring-primary dark:border-gray-700" />
                        <span class="text-sm text-ocean-deep dark:text-gray-100">{{ __('Require tab (customer name) on orders') }}</span>
                    </label>

                    <label class="flex cursor-pointer items-center gap-3">
                        <input v-model="form.require_location" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus:ring-primary dark:border-gray-700" />
                        <span class="text-sm text-ocean-deep dark:text-gray-100">{{ __('Require service location on orders') }}</span>
                    </label>
                </div>
            </AppCard>

            <AppCard :title="__('Geolocation')">
                <div class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Latitude') }}</label>
                            <input
                                v-model="form.latitude"
                                type="number"
                                step="any"
                                placeholder="-23.5505"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Longitude') }}</label>
                            <input
                                v-model="form.longitude"
                                type="number"
                                step="any"
                                placeholder="-46.6333"
                                class="w-full rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary dark:border-gray-700 dark:bg-gray-700 dark:text-gray-100"
                            />
                        </div>
                    </div>
                    <label class="flex cursor-pointer items-center gap-3">
                        <input v-model="form.require_geolocation" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus:ring-primary dark:border-gray-700" />
                        <span class="text-sm text-ocean-deep dark:text-gray-100">{{ __('Require guest geolocation to place orders') }}</span>
                    </label>
                    <p class="text-xs text-muted-foreground">{{ __('Guests will be asked for their location when accessing via QR code. Only allow orders when within 200m.') }}</p>
                </div>
            </AppCard>
        </form>
    </SettingsLayout>
</template>
