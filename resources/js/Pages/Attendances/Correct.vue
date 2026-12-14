<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

const __ = useTranslate();

const props = defineProps({
    openAttendances: { type: Array, default: () => [] },
    tabs: { type: Array, default: () => [] },
    serviceLocations: { type: Array, default: () => [] },
    usesTabs: { type: Boolean, default: true },
    usesTables: { type: Boolean, default: true },
    locationLabel: { type: String, default: null },
    locationLabelPlural: { type: String, default: null },
    isCustomLocationLabel: { type: Boolean, default: false },
    initialBy: { type: String, default: 'table' },
    initialQuery: { type: String, default: '' },
});

const locationTerm = computed(() =>
    props.isCustomLocationLabel && props.locationLabel ? props.locationLabel : __('Table')
);

const visibleLookupModes = computed(() => {
    const modes = [];
    if (props.usesTables) modes.push({ key: 'table', label: locationTerm.value });
    if (props.usesTabs) modes.push({ key: 'tab', label: __('Tab') });
    modes.push({ key: 'order', label: __('Order') });
    return modes;
});

const initialLookupMode = () => {
    const keys = visibleLookupModes.value.map((m) => m.key);
    return keys.includes(props.initialBy) ? props.initialBy : keys[0];
};

const step = ref(1);
const lookupMode = ref(initialLookupMode());
const lookupQuery = ref(props.initialQuery || '');
const selectedItemIds = ref([]);
const selectedAction = ref(props.usesTabs ? 'move_to_tab' : (props.usesTables ? 'move_to_table' : 'cancel_items'));
const destinationSelection = ref(null); // { kind: 'attendance'|'free_tab'|'table', id, label, sublabel }
const reason = ref('');

const form = useForm({
    action: '',
    item_ids: [],
    target_attendance_id: null,
    target_tab_id: null,
    target_service_location_id: null,
    reason: '',
});

const normalize = (value) => String(value ?? '').trim().toLowerCase();

const extractDigits = (value) => {
    const match = String(value ?? '').match(/\d+/);
    return match ? match[0] : '';
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(value || 0));

const formatTimeHM = (iso) => {
    if (!iso) return '';
    return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
};

const stageLabel = (stage) => {
    if (stage === 'delivered') return __('delivered');
    if (stage === 'ready') return __('ready');
    if (stage === 'in_preparation') return __('in preparation');
    return __('pending');
};

// ===================== STEP 1: FIND SOURCE =====================
const lookupInputLabel = computed(() => {
    if (lookupMode.value === 'table') {
        return props.isCustomLocationLabel && props.locationLabel
            ? __(':location number').replace(':location', props.locationLabel)
            : __('Table number');
    }
    if (lookupMode.value === 'tab') return __('Tab number');
    return __('Order number');
});

const lookupInputPlaceholder = computed(() => {
    if (lookupMode.value === 'table') return '2';
    if (lookupMode.value === 'tab') return '24';
    return '15';
});

const quickSuggestions = computed(() => {
    if (lookupMode.value === 'table') {
        const seen = new Map();
        for (const att of props.openAttendances) {
            if (att.service_location_id && att.service_location_name && !seen.has(att.service_location_id)) {
                seen.set(att.service_location_id, {
                    key: att.service_location_id,
                    label: att.service_location_name,
                    value: extractDigits(att.service_location_name) || att.service_location_name,
                });
            }
        }
        return Array.from(seen.values()).slice(0, 10);
    }

    if (lookupMode.value === 'tab') {
        return props.openAttendances
            .filter((att) => att.tab_code)
            .slice(0, 10)
            .map((att) => ({
                key: att.id,
                label: `${__('Tab')} ${att.tab_code}`,
                value: att.tab_code,
            }));
    }

    const ordersSeen = new Map();
    for (const att of props.openAttendances) {
        for (const item of att.items) {
            if (!ordersSeen.has(item.order_id)) {
                ordersSeen.set(item.order_id, {
                    key: item.order_id,
                    label: `#${item.order_number}`,
                    value: String(item.order_number),
                });
            }
        }
    }
    return Array.from(ordersSeen.values()).slice(0, 10);
});

const matchedSource = computed(() => {
    const q = normalize(lookupQuery.value);
    if (!q) return null;
    const qDigits = extractDigits(q);

    if (lookupMode.value === 'table') {
        const loc =
            props.serviceLocations.find((l) => normalize(l.name) === q)
            || (qDigits ? props.serviceLocations.find((l) => extractDigits(l.name) === qDigits) : null)
            || props.serviceLocations.find((l) => normalize(l.name).includes(q));

        if (!loc) return null;

        const atts = props.openAttendances
            .filter((a) => a.service_location_id === loc.id)
            .sort((a, b) => String(a.tab_code ?? '').localeCompare(String(b.tab_code ?? ''), undefined, { numeric: true }));

        if (atts.length === 0) return null;

        const totalItems = atts.reduce((sum, a) => sum + a.items.length, 0);
        return {
            mode: 'table',
            location: loc,
            attendances: atts,
            groups: atts.map((a) => ({
                key: a.id,
                attendance: a,
                heading: a.tab_code ? `${__('Tab')} ${a.tab_code}` : (a.customer_identifier || loc.name),
                items: a.items,
            })),
            totalItems,
            foundHeadline: loc.name,
            foundMeta: atts.length === 1
                ? `${__('1 tab')} · ${totalItems === 1 ? __('1 item') : __(':count items').replace(':count', String(totalItems))}`
                : `${__(':count tabs').replace(':count', String(atts.length))} · ${totalItems === 1 ? __('1 item') : __(':count items').replace(':count', String(totalItems))}`,
            step1Summary: `${loc.name} · ${atts.length === 1 ? __('1 tab') : __(':count tabs').replace(':count', String(atts.length))}`,
        };
    }

    if (lookupMode.value === 'tab') {
        const att =
            props.openAttendances.find((a) => normalize(a.tab_code) === q)
            || props.openAttendances.find((a) => normalize(a.tab_code).startsWith(q));

        if (!att) return null;

        const totalItems = att.items.length;
        return {
            mode: 'tab',
            location: att.service_location_id
                ? props.serviceLocations.find((l) => l.id === att.service_location_id) || null
                : null,
            attendances: [att],
            groups: [{
                key: att.id,
                attendance: att,
                heading: `${__('Tab')} ${att.tab_code}`,
                items: att.items,
            }],
            totalItems,
            foundHeadline: `${__('Tab')} ${att.tab_code}`,
            foundMeta: [
                att.service_location_name || null,
                totalItems === 1 ? __('1 item') : __(':count items').replace(':count', String(totalItems)),
            ].filter(Boolean).join(' · '),
            step1Summary: [
                `${__('Tab')} ${att.tab_code}`,
                att.service_location_name || null,
            ].filter(Boolean).join(' · '),
        };
    }

    // Order number lookup
    const matchingGroups = [];
    let totalItems = 0;
    const matchedAttendances = [];

    for (const att of props.openAttendances) {
        const matchingItems = att.items.filter((item) => {
            const num = String(item.order_number);
            return num === q || (qDigits && num === qDigits);
        });
        if (matchingItems.length > 0) {
            matchedAttendances.push(att);
            totalItems += matchingItems.length;
            matchingGroups.push({
                key: att.id,
                attendance: att,
                heading: att.tab_code
                    ? `${__('Tab')} ${att.tab_code}`
                    : (att.service_location_name || att.customer_identifier || `${__('Order')} #${matchingItems[0].order_number}`),
                items: matchingItems,
            });
        }
    }

    if (totalItems === 0) return null;

    const firstAtt = matchedAttendances[0];
    return {
        mode: 'order',
        location: firstAtt?.service_location_id
            ? props.serviceLocations.find((l) => l.id === firstAtt.service_location_id) || null
            : null,
        attendances: matchedAttendances,
        groups: matchingGroups,
        totalItems,
        foundHeadline: `${__('Order')} #${qDigits || q}`,
        foundMeta: [
            firstAtt?.service_location_name || null,
            firstAtt?.tab_code ? `${__('Tab')} ${firstAtt.tab_code}` : null,
            totalItems === 1 ? __('1 item') : __(':count items').replace(':count', String(totalItems)),
        ].filter(Boolean).join(' · '),
        step1Summary: `${__('Order')} #${qDigits || q} · ${totalItems === 1 ? __('1 item') : __(':count items').replace(':count', String(totalItems))}`,
    };
});

// Reset downstream selections when Step 1 source changes
watch([lookupMode, lookupQuery], () => {
    selectedItemIds.value = [];
    destinationSelection.value = null;
});

const allMatchedItems = computed(() =>
    (matchedSource.value?.groups ?? []).flatMap((g) => g.items)
);

const selectedItems = computed(() => {
    const idSet = new Set(selectedItemIds.value);
    return allMatchedItems.value.filter((item) => idSet.has(item.id));
});

const toggleItem = (itemId) => {
    if (selectedItemIds.value.includes(itemId)) {
        selectedItemIds.value = selectedItemIds.value.filter((id) => id !== itemId);
    } else {
        selectedItemIds.value = [...selectedItemIds.value, itemId];
    }
};

const step2Summary = computed(() => {
    const count = selectedItems.value.length;
    const names = selectedItems.value.map((i) => i.name).slice(0, 2).join(', ');
    const more = count > 2 ? ` +${count - 2}` : '';
    const countText = count === 1 ? __('1 item') : __(':count items').replace(':count', String(count));
    return `${countText} · ${names}${more}`;
});

// ===================== STEP 3: ACTION =====================
const visibleActions = computed(() => {
    const list = [];
    if (props.usesTabs) {
        list.push({
            key: 'move_to_tab',
            title: __('Move to another tab'),
            subtitle: __('Placed on the wrong tab'),
            danger: false,
        });
    }
    if (props.usesTables) {
        const customLoc = props.isCustomLocationLabel && props.locationLabel ? props.locationLabel.toLowerCase() : null;
        list.push({
            key: 'move_to_table',
            title: customLoc
                ? __('Move to another :location').replace(':location', customLoc)
                : __('Move to another table'),
            subtitle: customLoc
                ? __('Placed on the wrong :location').replace(':location', customLoc)
                : __('Placed on the wrong table'),
            danger: false,
        });
    }
    list.push({
        key: 'cancel_items',
        title: __('Cancel items'),
        subtitle: __('Should not have been placed'),
        danger: true,
    });
    return list;
});

const selectedActionObj = computed(() =>
    visibleActions.value.find((a) => a.key === selectedAction.value) || visibleActions.value[0]
);

watch(selectedAction, () => {
    destinationSelection.value = null;
});

// ===================== STEP 4: DESTINATION =====================
const sourceAttendanceIds = computed(() =>
    new Set(selectedItems.value.map((i) => i.attendance_id))
);

const singleSourceAttendance = computed(() => {
    if (sourceAttendanceIds.value.size !== 1) return null;
    const [onlyId] = Array.from(sourceAttendanceIds.value);
    return props.openAttendances.find((a) => a.id === onlyId) || null;
});

const sourceLocationId = computed(() => {
    const locIds = new Set(selectedItems.value.map((i) => i.service_location_id).filter(Boolean));
    if (locIds.size === 1) return Array.from(locIds)[0];
    return matchedSource.value?.location?.id ?? null;
});

const openTabIds = computed(() => new Set(
    props.openAttendances.map((a) => a.tab_id).filter(Boolean)
));

const tabDestinationGroups = computed(() => {
    const soleSourceId = sourceAttendanceIds.value.size === 1
        ? Array.from(sourceAttendanceIds.value)[0]
        : null;

    const sameTable = props.openAttendances
        .filter((a) => a.tab_code && a.service_location_id && a.service_location_id === sourceLocationId.value && a.id !== soleSourceId)
        .sort((a, b) => String(a.tab_code).localeCompare(String(b.tab_code), undefined, { numeric: true }))
        .map((a) => ({
            kind: 'attendance',
            id: a.id,
            code: a.tab_code,
            sublabel: a.service_location_name || __('Open'),
            summaryLabel: a.service_location_name
                ? `${__('Tab')} ${a.tab_code} (${a.service_location_name})`
                : `${__('Tab')} ${a.tab_code}`,
            shortName: `${__('Tab')} ${a.tab_code}`,
        }));

    const free = props.tabs
        .filter((t) => !openTabIds.value.has(t.id))
        .map((t) => ({
            kind: 'free_tab',
            id: t.id,
            code: t.code,
            sublabel: __('free'),
            summaryLabel: `${__('Tab')} ${t.code} (${__('free')})`,
            shortName: `${__('Tab')} ${t.code}`,
        }));

    const otherTables = props.openAttendances
        .filter((a) => a.tab_code && a.id !== soleSourceId && (!sourceLocationId.value || a.service_location_id !== sourceLocationId.value))
        .sort((a, b) => String(a.tab_code).localeCompare(String(b.tab_code), undefined, { numeric: true }))
        .map((a) => ({
            kind: 'attendance',
            id: a.id,
            code: a.tab_code,
            sublabel: a.service_location_name || a.channel_name || __('Open'),
            summaryLabel: a.service_location_name
                ? `${__('Tab')} ${a.tab_code} (${a.service_location_name})`
                : `${__('Tab')} ${a.tab_code}`,
            shortName: `${__('Tab')} ${a.tab_code}`,
        }));

    return { sameTable, free, otherTables };
});

const tableDestinationGroups = computed(() => {
    const openByLocation = new Map();
    for (const att of props.openAttendances) {
        if (att.service_location_id) {
            const count = openByLocation.get(att.service_location_id) || 0;
            openByLocation.set(att.service_location_id, count + 1);
        }
    }

    const occupied = [];
    const free = [];

    for (const loc of props.serviceLocations) {
        if (loc.id === sourceLocationId.value) continue;
        const tabCount = openByLocation.get(loc.id) || 0;
        if (tabCount > 0) {
            occupied.push({
                kind: 'table',
                id: loc.id,
                code: loc.name,
                sublabel: tabCount === 1 ? __('1 tab') : __(':count tabs').replace(':count', String(tabCount)),
                summaryLabel: loc.name,
                shortName: loc.name,
            });
        } else {
            free.push({
                kind: 'table',
                id: loc.id,
                code: loc.name,
                sublabel: __('free'),
                summaryLabel: `${loc.name} (${__('free')})`,
                shortName: loc.name,
            });
        }
    }

    return { occupied, free };
});

// ===================== STEP 5: CONFIRMATION =====================
const originLabel = computed(() => {
    if (selectedAction.value === 'move_to_table') {
        const locName = singleSourceAttendance.value?.service_location_name || matchedSource.value?.location?.name;
        return locName || __('Current table');
    }
    if (singleSourceAttendance.value?.tab_code) {
        return `${__('Tab')} ${singleSourceAttendance.value.tab_code}`;
    }
    if (sourceAttendanceIds.value.size > 1) {
        return __(':count tabs').replace(':count', String(sourceAttendanceIds.value.size));
    }
    return singleSourceAttendance.value?.service_location_name || __('Current attendance');
});

const step4Skipped = computed(() => selectedAction.value === 'cancel_items');

const goToStep = (targetStep) => {
    if (targetStep === 4 && step4Skipped.value) {
        step.value = 3;
        return;
    }
    step.value = targetStep;
};

const continueFromStep1 = () => {
    if (!matchedSource.value || matchedSource.value.totalItems === 0) return;
    step.value = 2;
};

const continueFromStep2 = () => {
    if (selectedItems.value.length === 0) return;
    step.value = 3;
};

const continueFromStep3 = () => {
    if (selectedAction.value === 'cancel_items') {
        step.value = 5;
        return;
    }
    step.value = 4;
};

const continueFromStep4 = () => {
    if (!destinationSelection.value) return;
    step.value = 5;
};

const submitCorrection = () => {
    form.action = selectedAction.value;
    form.item_ids = selectedItems.value.map((i) => i.id);
    form.target_attendance_id = destinationSelection.value?.kind === 'attendance' ? destinationSelection.value.id : null;
    form.target_tab_id = destinationSelection.value?.kind === 'free_tab' ? destinationSelection.value.id : null;
    form.target_service_location_id = destinationSelection.value?.kind === 'table' ? destinationSelection.value.id : null;
    form.reason = reason.value.trim();

    form.post(route('attendances.correct.store'), {
        preserveScroll: true,
    });
};

const stepSegmentClass = (num) => {
    if (num < step.value) return 'bg-emerald-500';
    if (num === step.value) return 'bg-[#263445] dark:bg-sky-400';
    return 'bg-slate-200 dark:bg-gray-700';
};
</script>

<template>
    <Head :title="__('Correct attendance')" />

    <AppLayout :title="__('Correct attendance')">
        <template #header>
            <div class="mx-auto flex w-full max-w-md items-center justify-between gap-3">
                <h1 class="font-heading text-xl font-extrabold text-[#1E293B] dark:text-gray-100">
                    {{ __('Correct attendance') }}
                </h1>
                <span class="text-xs font-semibold text-slate-500 dark:text-gray-400" data-wizard-step-indicator>
                    {{ __('Step :current of 5').replace(':current', String(step)) }}
                </span>
            </div>
        </template>

        <div class="mx-auto w-full max-w-md space-y-3 pb-10">
            <!-- 5-segment progress bar -->
            <div class="grid grid-cols-5 gap-1.5" data-wizard-progress>
                <div
                    v-for="num in 5"
                    :key="num"
                    class="h-1.5 rounded-full transition-colors"
                    :class="stepSegmentClass(num)"
                />
            </div>

            <!-- ==================== STEP 1 ==================== -->
            <div
                v-if="step > 1 && matchedSource"
                data-step-summary="1"
                class="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">1. {{ __('Find the table or tab') }}</div>
                        <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">{{ matchedSource.step1Summary }}</div>
                    </div>
                </div>
                <button
                    type="button"
                    data-step-edit="1"
                    class="shrink-0 text-xs font-bold text-blue-600 hover:underline dark:text-blue-400"
                    @click="goToStep(1)"
                >
                    {{ __('Change') }}
                </button>
            </div>

            <section
                v-else-if="step === 1"
                data-step-active="1"
                class="space-y-4 rounded-2xl border-2 border-[#263445] bg-white p-4 shadow-sm dark:border-slate-400 dark:bg-gray-800"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#263445] text-sm font-extrabold text-white">1</span>
                    <div>
                        <h2 class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ __('Find the table or tab') }}</h2>
                        <p class="text-xs text-slate-500 dark:text-gray-400">{{ __('Choose one and type the number') }}</p>
                    </div>
                </div>

                <div v-if="visibleLookupModes.length > 1" class="space-y-2">
                    <p class="text-xs font-semibold text-[#1E293B] dark:text-gray-200">{{ __('What do you have on hand?') }}</p>
                    <div
                        class="grid gap-2"
                        :class="visibleLookupModes.length === 3 ? 'grid-cols-3' : 'grid-cols-2'"
                    >
                        <button
                            v-for="mode in visibleLookupModes"
                            :key="mode.key"
                            type="button"
                            :data-lookup-mode="mode.key"
                            class="rounded-xl py-2.5 text-sm transition"
                            :class="lookupMode === mode.key
                                ? 'border-2 border-[#263445] bg-slate-50 font-bold text-[#1E293B] dark:border-white dark:bg-gray-700 dark:text-white'
                                : 'border border-slate-200 bg-white font-semibold text-slate-600 hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300'"
                            @click="lookupMode = mode.key; lookupQuery = ''"
                        >
                            {{ mode.label }}
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <label class="block text-xs font-semibold text-[#1E293B] dark:text-gray-200">
                        {{ lookupInputLabel }}
                    </label>
                    <input
                        v-model="lookupQuery"
                        type="text"
                        inputmode="search"
                        data-correct-lookup-input
                        :placeholder="lookupInputPlaceholder"
                        class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-lg font-extrabold text-[#1E293B] focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/20 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                    />
                </div>

                <!-- Quick open chips when input is empty -->
                <div v-if="!lookupQuery && quickSuggestions.length > 0" class="flex flex-wrap gap-1.5">
                    <button
                        v-for="chip in quickSuggestions"
                        :key="chip.key"
                        type="button"
                        class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:border-[#263445] hover:bg-white dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200"
                        @click="lookupQuery = chip.value"
                    >
                        {{ chip.label }}
                    </button>
                </div>

                <!-- Match status banner -->
                <div
                    v-if="matchedSource && matchedSource.totalItems > 0"
                    data-correct-match-banner
                    class="rounded-xl bg-emerald-50 px-3.5 py-2.5 text-xs text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300"
                >
                    <span class="font-extrabold">{{ matchedSource.foundHeadline }}</span>
                    <span> {{ __('found') }} · {{ matchedSource.foundMeta }}</span>
                </div>
                <div
                    v-else-if="matchedSource && matchedSource.totalItems === 0"
                    class="rounded-xl bg-amber-50 px-3.5 py-2.5 text-xs font-medium text-amber-800"
                >
                    {{ __('No items placed on this attendance yet.') }}
                </div>
                <div
                    v-else-if="lookupQuery.trim() !== ''"
                    class="rounded-xl bg-red-50 px-3.5 py-2.5 text-xs font-medium text-red-700"
                >
                    {{ __('No open attendance found for this number.') }}
                </div>

                <button
                    type="button"
                    data-step-continue="1"
                    :disabled="!matchedSource || matchedSource.totalItems === 0"
                    class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634] disabled:cursor-not-allowed disabled:opacity-40"
                    @click="continueFromStep1"
                >
                    {{ __('Continue') }}
                </button>
            </section>

            <!-- ==================== STEP 2 ==================== -->
            <div
                v-if="step > 2"
                data-step-summary="2"
                class="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">2. {{ __('Mark what is wrong') }}</div>
                        <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">{{ step2Summary }}</div>
                    </div>
                </div>
                <button
                    type="button"
                    data-step-edit="2"
                    class="shrink-0 text-xs font-bold text-blue-600 hover:underline dark:text-blue-400"
                    @click="goToStep(2)"
                >
                    {{ __('Change') }}
                </button>
            </div>

            <section
                v-else-if="step === 2 && matchedSource"
                data-step-active="2"
                class="space-y-4 rounded-2xl border-2 border-[#263445] bg-white p-4 shadow-sm dark:border-slate-400 dark:bg-gray-800"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#263445] text-sm font-extrabold text-white">2</span>
                    <div>
                        <h2 class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ __('Mark what is wrong') }}</h2>
                        <p class="text-xs text-slate-500 dark:text-gray-400">{{ __('Tap the items. You can select more than one.') }}</p>
                    </div>
                </div>

                <div class="space-y-4">
                    <div v-for="group in matchedSource.groups" :key="group.key" class="space-y-2">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                            {{ group.heading }}
                        </p>
                        <div class="space-y-2">
                            <button
                                v-for="item in group.items"
                                :key="item.id"
                                type="button"
                                data-correct-item-row
                                :aria-pressed="selectedItemIds.includes(item.id)"
                                class="flex w-full items-center gap-3 rounded-xl px-3.5 py-3 text-left transition"
                                :class="selectedItemIds.includes(item.id)
                                    ? 'border-2 border-[#263445] bg-slate-50/70 dark:border-white dark:bg-gray-700/60'
                                    : 'border border-slate-200 bg-white hover:border-slate-300 dark:border-gray-700 dark:bg-gray-900/40'"
                                @click="toggleItem(item.id)"
                            >
                                <span
                                    class="flex h-5 w-5 shrink-0 items-center justify-center rounded-md border transition"
                                    :class="selectedItemIds.includes(item.id)
                                        ? 'border-[#263445] bg-[#263445] text-white'
                                        : 'border-slate-300 bg-white dark:border-gray-500 dark:bg-gray-800'"
                                >
                                    <svg
                                        v-if="selectedItemIds.includes(item.id)"
                                        class="h-3.5 w-3.5"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="3"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        aria-hidden="true"
                                    >
                                        <path d="M20 6 9 17l-5-5" />
                                    </svg>
                                </span>
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">
                                        {{ item.quantity }}× {{ item.name }}
                                    </div>
                                    <div class="text-xs text-slate-500 dark:text-gray-400">
                                        {{ stageLabel(item.status_stage) }}<span v-if="item.created_at"> · {{ formatTimeHM(item.created_at) }}</span>
                                    </div>
                                </div>
                                <span class="shrink-0 text-sm font-bold tabular-nums text-[#1E293B] dark:text-gray-100">
                                    {{ formatCurrency(item.total_price) }}
                                </span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="text-xs font-bold text-[#1E293B] dark:text-gray-200">
                    {{ selectedItems.length === 1
                        ? __('1 item selected')
                        : __(':count items selected').replace(':count', String(selectedItems.length)) }}
                </div>

                <button
                    type="button"
                    data-step-continue="2"
                    :disabled="selectedItems.length === 0"
                    class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634] disabled:cursor-not-allowed disabled:opacity-40"
                    @click="continueFromStep2"
                >
                    {{ selectedItems.length === 1
                        ? __('Continue with 1 item')
                        : __('Continue with :count items').replace(':count', String(selectedItems.length)) }}
                </button>
            </section>

            <div
                v-else
                data-step-locked="2"
                class="flex items-center justify-between rounded-xl bg-slate-100/90 px-4 py-3 text-slate-400 dark:bg-gray-800/60 dark:text-gray-500"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full border border-slate-300 text-xs font-bold dark:border-gray-600">2</span>
                    <span class="text-sm font-medium">{{ __('Mark what is wrong') }}</span>
                </div>
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
            </div>

            <!-- ==================== STEP 3 ==================== -->
            <div
                v-if="step > 3"
                data-step-summary="3"
                class="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">3. {{ __('What do you want to do?') }}</div>
                        <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">{{ selectedActionObj?.title }}</div>
                    </div>
                </div>
                <button
                    type="button"
                    data-step-edit="3"
                    class="shrink-0 text-xs font-bold text-blue-600 hover:underline dark:text-blue-400"
                    @click="goToStep(3)"
                >
                    {{ __('Change') }}
                </button>
            </div>

            <section
                v-else-if="step === 3"
                data-step-active="3"
                class="space-y-4 rounded-2xl border-2 border-[#263445] bg-white p-4 shadow-sm dark:border-slate-400 dark:bg-gray-800"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#263445] text-sm font-extrabold text-white">3</span>
                    <div>
                        <h2 class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ __('What do you want to do?') }}</h2>
                        <p class="text-xs text-slate-500 dark:text-gray-400">{{ __('Choose an option') }}</p>
                    </div>
                </div>

                <div class="space-y-2.5">
                    <button
                        v-for="opt in visibleActions"
                        :key="opt.key"
                        type="button"
                        :data-correct-action="opt.key"
                        class="w-full rounded-xl px-4 py-3 text-left transition"
                        :class="selectedAction === opt.key
                            ? (opt.danger
                                ? 'border-2 border-red-600 bg-red-50/50 dark:bg-red-950/30'
                                : 'border-2 border-[#263445] bg-slate-50/80 dark:border-white dark:bg-gray-700/60')
                            : 'border border-slate-200 bg-white hover:border-slate-300 dark:border-gray-700 dark:bg-gray-900/40'"
                        @click="selectedAction = opt.key"
                    >
                        <div
                            class="text-sm font-extrabold"
                            :class="opt.danger ? 'text-red-700 dark:text-red-400' : 'text-[#1E293B] dark:text-white'"
                        >
                            {{ opt.title }}
                        </div>
                        <div class="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                            {{ opt.subtitle }}
                        </div>
                    </button>
                </div>

                <button
                    type="button"
                    data-step-continue="3"
                    class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634]"
                    @click="continueFromStep3"
                >
                    {{ __('Continue') }}
                </button>
            </section>

            <div
                v-else
                data-step-locked="3"
                class="flex items-center justify-between rounded-xl bg-slate-100/90 px-4 py-3 text-slate-400 dark:bg-gray-800/60 dark:text-gray-500"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full border border-slate-300 text-xs font-bold dark:border-gray-600">3</span>
                    <span class="text-sm font-medium">{{ __('What do you want to do?') }}</span>
                </div>
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
            </div>

            <!-- ==================== STEP 4 ==================== -->
            <div
                v-if="step > 4 && !step4Skipped && destinationSelection"
                data-step-summary="4"
                class="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">4. {{ __('Where is it going?') }}</div>
                        <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">{{ destinationSelection.summaryLabel }}</div>
                    </div>
                </div>
                <button
                    type="button"
                    data-step-edit="4"
                    class="shrink-0 text-xs font-bold text-blue-600 hover:underline dark:text-blue-400"
                    @click="goToStep(4)"
                >
                    {{ __('Change') }}
                </button>
            </div>

            <section
                v-else-if="step === 4 && !step4Skipped"
                data-step-active="4"
                class="space-y-4 rounded-2xl border-2 border-[#263445] bg-white p-4 shadow-sm dark:border-slate-400 dark:bg-gray-800"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#263445] text-sm font-extrabold text-white">4</span>
                    <div>
                        <h2 class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ __('Where is it going?') }}</h2>
                        <p class="text-xs text-slate-500 dark:text-gray-400">
                            {{ selectedAction === 'move_to_tab'
                                ? __('Tap the tab that will receive the items')
                                : __('Tap the table that will receive the items') }}
                        </p>
                    </div>
                </div>

                <!-- Destination: Tabs -->
                <div v-if="selectedAction === 'move_to_tab'" class="space-y-4">
                    <div v-if="tabDestinationGroups.sameTable.length > 0" class="space-y-2">
                        <p class="text-xs font-bold text-emerald-700 dark:text-emerald-400">{{ __('From this table') }}</p>
                        <div class="grid grid-cols-4 gap-2">
                            <button
                                v-for="dest in tabDestinationGroups.sameTable"
                                :key="`${dest.kind}-${dest.id}`"
                                type="button"
                                data-destination-option
                                class="rounded-xl px-2 py-2.5 text-center transition"
                                :class="destinationSelection?.id === dest.id && destinationSelection?.kind === dest.kind
                                    ? 'border-2 border-[#263445] bg-emerald-100 text-emerald-950 shadow-sm'
                                    : 'border border-emerald-200 bg-emerald-50/90 text-emerald-900 hover:border-emerald-400'"
                                @click="destinationSelection = dest"
                            >
                                <div class="text-base font-extrabold leading-tight">{{ dest.code }}</div>
                                <div class="truncate text-[10px] font-medium text-emerald-800/80">{{ dest.sublabel }}</div>
                            </button>
                        </div>
                    </div>

                    <div v-if="tabDestinationGroups.free.length > 0" class="space-y-2">
                        <p class="text-xs font-bold text-blue-700 dark:text-blue-400">{{ __('Free') }}</p>
                        <div class="grid max-h-40 grid-cols-4 gap-2 overflow-y-auto pr-0.5">
                            <button
                                v-for="dest in tabDestinationGroups.free"
                                :key="`${dest.kind}-${dest.id}`"
                                type="button"
                                data-destination-option
                                class="rounded-xl px-2 py-2.5 text-center transition"
                                :class="destinationSelection?.id === dest.id && destinationSelection?.kind === dest.kind
                                    ? 'border-2 border-[#263445] bg-blue-100 text-blue-950 shadow-sm'
                                    : 'border border-blue-200 bg-blue-50/80 text-[#1E293B] hover:border-blue-400'"
                                @click="destinationSelection = dest"
                            >
                                <div class="text-base font-extrabold leading-tight">{{ dest.code }}</div>
                                <div class="truncate text-[10px] font-medium text-slate-500">{{ dest.sublabel }}</div>
                            </button>
                        </div>
                    </div>

                    <div v-if="tabDestinationGroups.otherTables.length > 0" class="space-y-2">
                        <p class="text-xs font-bold text-amber-700 dark:text-amber-400">{{ __('At other tables') }}</p>
                        <div class="grid max-h-40 grid-cols-4 gap-2 overflow-y-auto pr-0.5">
                            <button
                                v-for="dest in tabDestinationGroups.otherTables"
                                :key="`${dest.kind}-${dest.id}`"
                                type="button"
                                data-destination-option
                                class="rounded-xl px-2 py-2.5 text-center transition"
                                :class="destinationSelection?.id === dest.id && destinationSelection?.kind === dest.kind
                                    ? 'border-2 border-[#263445] bg-amber-200/80 text-amber-950 shadow-sm'
                                    : 'border border-amber-200 bg-amber-100/70 text-amber-950 hover:border-amber-400'"
                                @click="destinationSelection = dest"
                            >
                                <div class="text-base font-extrabold leading-tight">{{ dest.code }}</div>
                                <div class="truncate text-[10px] font-medium text-amber-900/80">{{ dest.sublabel }}</div>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Destination: Tables -->
                <div v-else class="space-y-4">
                    <div v-if="tableDestinationGroups.occupied.length > 0" class="space-y-2">
                        <p class="text-xs font-bold text-amber-700 dark:text-amber-400">{{ __('Occupied tables') }}</p>
                        <div class="grid max-h-40 grid-cols-3 gap-2 overflow-y-auto pr-0.5">
                            <button
                                v-for="dest in tableDestinationGroups.occupied"
                                :key="`${dest.kind}-${dest.id}`"
                                type="button"
                                data-destination-option
                                class="rounded-xl px-2.5 py-2.5 text-center transition"
                                :class="destinationSelection?.id === dest.id
                                    ? 'border-2 border-[#263445] bg-amber-200/80 text-amber-950 shadow-sm'
                                    : 'border border-amber-200 bg-amber-100/70 text-amber-950 hover:border-amber-400'"
                                @click="destinationSelection = dest"
                            >
                                <div class="truncate text-sm font-extrabold leading-tight">{{ dest.code }}</div>
                                <div class="truncate text-[10px] font-medium text-amber-900/80">{{ dest.sublabel }}</div>
                            </button>
                        </div>
                    </div>

                    <div v-if="tableDestinationGroups.free.length > 0" class="space-y-2">
                        <p class="text-xs font-bold text-blue-700 dark:text-blue-400">{{ __('Free tables') }}</p>
                        <div class="grid max-h-40 grid-cols-3 gap-2 overflow-y-auto pr-0.5">
                            <button
                                v-for="dest in tableDestinationGroups.free"
                                :key="`${dest.kind}-${dest.id}`"
                                type="button"
                                data-destination-option
                                class="rounded-xl px-2.5 py-2.5 text-center transition"
                                :class="destinationSelection?.id === dest.id
                                    ? 'border-2 border-[#263445] bg-blue-100 text-blue-950 shadow-sm'
                                    : 'border border-blue-200 bg-blue-50/80 text-[#1E293B] hover:border-blue-400'"
                                @click="destinationSelection = dest"
                            >
                                <div class="truncate text-sm font-extrabold leading-tight">{{ dest.code }}</div>
                                <div class="truncate text-[10px] font-medium text-slate-500">{{ dest.sublabel }}</div>
                            </button>
                        </div>
                    </div>
                </div>

                <button
                    type="button"
                    data-step-continue="4"
                    :disabled="!destinationSelection"
                    class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634] disabled:cursor-not-allowed disabled:opacity-40"
                    @click="continueFromStep4"
                >
                    {{ __('Continue') }}
                </button>
            </section>

            <div
                v-else-if="!step4Skipped"
                data-step-locked="4"
                class="flex items-center justify-between rounded-xl bg-slate-100/90 px-4 py-3 text-slate-400 dark:bg-gray-800/60 dark:text-gray-500"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full border border-slate-300 text-xs font-bold dark:border-gray-600">4</span>
                    <span class="text-sm font-medium">{{ __('Where is it going?') }}</span>
                </div>
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
            </div>

            <!-- ==================== STEP 5 ==================== -->
            <section
                v-if="step === 5"
                data-step-active="5"
                class="space-y-4 rounded-2xl border-2 border-[#263445] bg-white p-4 shadow-sm dark:border-slate-400 dark:bg-gray-800"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#263445] text-sm font-extrabold text-white">5</span>
                    <div>
                        <h2 class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ __('Review and confirm') }}</h2>
                        <p class="text-xs text-slate-500 dark:text-gray-400">{{ __('Check if everything is right') }}</p>
                    </div>
                </div>

                <!-- Transfer or Cancellation summary banner -->
                <div
                    v-if="selectedAction !== 'cancel_items' && destinationSelection"
                    data-correct-transfer-summary
                    class="flex items-center justify-center gap-4 rounded-xl bg-slate-50 px-4 py-3.5 text-center dark:bg-gray-900/60"
                >
                    <div>
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">{{ __('leaves') }}</div>
                        <div class="text-base font-extrabold text-[#1E293B] dark:text-white">{{ originLabel }}</div>
                    </div>
                    <span class="text-lg font-bold text-slate-400" aria-hidden="true">→</span>
                    <div>
                        <div class="text-[11px] text-slate-500 dark:text-gray-400">{{ __('goes to') }}</div>
                        <div class="text-base font-extrabold text-emerald-700 dark:text-emerald-400">{{ destinationSelection.shortName }}</div>
                    </div>
                </div>

                <div
                    v-else
                    data-correct-cancel-summary
                    class="rounded-xl bg-red-50 px-4 py-3 text-center text-sm font-bold text-red-700 dark:bg-red-950/40 dark:text-red-300"
                >
                    {{ __('Cancelling items from') }} {{ originLabel }}
                </div>

                <!-- Selected items recap -->
                <ul class="divide-y divide-slate-100 border-y border-slate-100 py-1 dark:divide-gray-700 dark:border-gray-700">
                    <li
                        v-for="item in selectedItems"
                        :key="item.id"
                        class="flex items-center justify-between gap-2 py-2 text-sm"
                    >
                        <span class="truncate font-medium text-[#1E293B] dark:text-gray-100">
                            {{ item.quantity }}× {{ item.name }}
                        </span>
                        <span class="shrink-0 font-bold tabular-nums text-[#1E293B] dark:text-gray-100">
                            {{ formatCurrency(item.total_price) }}
                        </span>
                    </li>
                </ul>

                <!-- Optional reason -->
                <div class="space-y-1.5">
                    <label class="block text-xs font-bold text-[#1E293B] dark:text-gray-200">
                        {{ __('Reason') }} <span class="font-normal text-slate-400">({{ __('optional') }})</span>
                    </label>
                    <input
                        v-model="reason"
                        type="text"
                        data-correct-reason-input
                        :placeholder="selectedAction === 'cancel_items'
                            ? __('e.g. customer changed their mind')
                            : __('e.g. placed on the wrong tab')"
                        class="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-[#1E293B] placeholder:text-slate-400 focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/20 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                    />
                </div>

                <p class="text-xs text-slate-500 dark:text-gray-400">
                    {{ selectedAction === 'move_to_tab'
                        ? __('Orders stay in preparation. Only the tab changes.')
                        : selectedAction === 'move_to_table'
                            ? __('Orders stay in preparation. Only the table changes.')
                            : __('Selected items will be removed from this attendance.') }}
                </p>

                <p v-if="Object.keys(form.errors).length > 0" class="rounded-xl bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">
                    {{ Object.values(form.errors)[0] }}
                </p>

                <button
                    type="button"
                    data-correct-confirm
                    :disabled="form.processing"
                    class="w-full rounded-xl px-4 py-3.5 text-sm font-extrabold text-white transition disabled:opacity-50"
                    :class="selectedAction === 'cancel_items'
                        ? 'bg-red-600 hover:bg-red-700'
                        : 'bg-[#0B7A4B] hover:bg-[#09643d]'"
                    @click="submitCorrection"
                >
                    {{ selectedAction === 'cancel_items' ? __('Confirm cancellation') : __('Confirm change') }}
                </button>
            </section>

            <div
                v-else
                data-step-locked="5"
                class="flex items-center justify-between rounded-xl bg-slate-100/90 px-4 py-3 text-slate-400 dark:bg-gray-800/60 dark:text-gray-500"
            >
                <div class="flex items-center gap-3">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full border border-slate-300 text-xs font-bold dark:border-gray-600">5</span>
                    <span class="text-sm font-medium">{{ __('Review and confirm') }}</span>
                </div>
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
            </div>

            <!-- Footer cancel link -->
            <div class="pt-2 text-center">
                <Link
                    :href="route('attendances.index')"
                    data-correct-cancel-exit
                    class="inline-block text-xs font-semibold text-slate-500 hover:text-[#1E293B] hover:underline dark:text-gray-400 dark:hover:text-white"
                >
                    {{ __('Cancel and exit without changing anything') }}
                </Link>
            </div>
        </div>
    </AppLayout>
</template>
