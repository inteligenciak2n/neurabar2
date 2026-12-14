<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppButton from '@/Components/AppButton.vue';
import Modal from '@/Components/Modal.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';
import { useCheckRole } from '@/Composables/useCheckRole';

const __ = useTranslate();
const { hasRole } = useCheckRole();

const props = defineProps({
    openAttendances: { type: Array, default: () => [] },
    recentClosedAttendances: { type: Array, default: () => [] },
    tabs: { type: Array, default: () => [] },
    serviceLocations: { type: Array, default: () => [] },
    channels: { type: Array, default: () => [] },
    tableCredits: { type: Object, default: () => ({}) },
    orders: { type: Array, default: () => [] },
    usesTabs: { type: Boolean, default: true },
    usesTables: { type: Boolean, default: true },
    locationLabel: { type: String, default: null },
    locationLabelPlural: { type: String, default: null },
    isCustomLocationLabel: { type: Boolean, default: false },
    initialTab: { type: String, default: 'tab' },
    initialQuery: { type: String, default: '' },
});

const locationTerm = computed(() =>
    props.isCustomLocationLabel && props.locationLabel ? props.locationLabel : __('Table')
);

const visibleTabs = computed(() => {
    const list = [];
    if (props.usesTabs) list.push({ key: 'tab', label: __('Tab') });
    if (props.usesTables) list.push({ key: 'table', label: locationTerm.value });
    list.push({ key: 'order', label: __('Order') });
    return list;
});

const defaultActiveTab = () => {
    const allowed = visibleTabs.value.map((t) => t.key);
    return allowed.includes(props.initialTab) ? props.initialTab : allowed[0];
};

const activeTab = ref(defaultActiveTab());
const tabQuery = ref(activeTab.value === 'tab' ? props.initialQuery : '');
const tableQuery = ref(activeTab.value === 'table' ? props.initialQuery : '');

const visibleOrderSearchModes = computed(() => {
    const modes = [];
    if (props.usesTabs) modes.push({ key: 'tab', label: __('Tab') });
    if (props.usesTables) modes.push({ key: 'table', label: locationTerm.value });
    modes.push({ key: 'order_number', label: __('Order #') });
    return modes;
});

const orderSearchBy = ref(props.usesTables ? 'table' : (props.usesTabs ? 'tab' : 'order_number'));
const orderQuery = ref(activeTab.value === 'order' ? props.initialQuery : '');
const orderStatusFilter = ref('undelivered'); // 'all' | 'undelivered' | 'in_preparation' | 'ready' | 'delivered'

// Live ticker so elapsed minutes ("1h20", "pronto há 6 min", "18 min") stay fresh
const nowMs = ref(Date.now());
let ticker = null;
onMounted(() => {
    ticker = setInterval(() => {
        nowMs.value = Date.now();
    }, 30000);
});
onBeforeUnmount(() => {
    if (ticker) clearInterval(ticker);
});

// Action states & modals
const processingKey = ref('');
const nudgedOrderIds = ref({});
const showChangeTableModal = ref(false);
const changeTableAttendance = ref(null);
const showOpenTabModal = ref(false);
const openTabTarget = ref(null); // { id, code }
const showNewTabOnTableModal = ref(false);
const newTabTargetLocation = ref(null); // { id, name }
const showOpenTableModal = ref(false);
const openTableTargetLocation = ref(null); // { id, name, default_attendance_channel_id }

const normalize = (value) => String(value ?? '').trim().toLowerCase();

const extractDigits = (value) => {
    const match = String(value ?? '').match(/\d+/);
    return match ? match[0] : '';
};

const formatCurrency = (value) => {
    const num = Number(value || 0);
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(num);
};

const formatElapsedShort = (iso) => {
    if (!iso) return '0 min';
    const diffMin = Math.max(0, Math.floor((nowMs.value - new Date(iso).getTime()) / 60000));
    if (diffMin < 60) {
        return `${diffMin} min`;
    }
    const hours = Math.floor(diffMin / 60);
    const mins = String(diffMin % 60).padStart(2, '0');
    return `${hours}h${mins}`;
};

const formatMinutesOnly = (iso) => {
    if (!iso) return 0;
    return Math.max(0, Math.floor((nowMs.value - new Date(iso).getTime()) / 60000));
};

const formatTimeHM = (iso) => {
    if (!iso) return '--:--';
    const d = new Date(iso);
    return d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
};

const formatRelativeDay = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    const today = new Date(nowMs.value);
    const startOfToday = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    const startOfDate = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const diffDays = Math.round((startOfToday - startOfDate) / 86400000);
    if (diffDays === 0) return `${__('today')} ${formatTimeHM(iso)}`;
    if (diffDays === 1) return __('yesterday');
    return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
};

const openTabIds = computed(() => new Set(
    props.openAttendances.map((a) => a.tab_id).filter(Boolean)
));

const freeTabs = computed(() =>
    props.tabs.filter((t) => !openTabIds.value.has(t.id))
);

const occupiedLocationIds = computed(() => new Set(
    props.openAttendances.map((a) => a.service_location_id).filter(Boolean)
));

// Pick default channel for opening tab / table
const defaultTabChannel = computed(() =>
    props.channels.find((c) => c.requires_tab && c.uses_service_location)
    || props.channels.find((c) => c.requires_tab)
    || props.channels[0]
    || null
);

const channelForLocation = (location) => {
    if (location?.default_attendance_channel_id) {
        const matched = props.channels.find((c) => c.id === location.default_attendance_channel_id);
        if (matched) return matched;
    }
    return props.channels.find((c) => c.uses_service_location && !c.requires_tab)
        || props.channels.find((c) => c.uses_service_location)
        || props.channels[0]
        || null;
};

// ===================== TAB 1: COMANDA =====================
const quickOpenTabs = computed(() =>
    props.openAttendances
        .filter((a) => a.tab_code)
        .slice(0, 12)
);

const tabSearchResult = computed(() => {
    const q = normalize(tabQuery.value);
    if (!q) {
        return { state: 'empty', openAttendance: null, freeTab: null, closedHistory: [] };
    }

    const openMatch =
        props.openAttendances.find((a) => normalize(a.tab_code) === q)
        || props.openAttendances.find((a) => normalize(a.tab_code).startsWith(q))
        || props.openAttendances.find((a) => normalize(a.tab_code).includes(q))
        || null;

    const freeMatch = !openMatch
        ? (freeTabs.value.find((t) => normalize(t.code) === q)
            || freeTabs.value.find((t) => normalize(t.code).startsWith(q))
            || null)
        : null;

    const targetCode = normalize(openMatch?.tab_code ?? freeMatch?.code ?? q);
    const closedHistory = props.recentClosedAttendances
        .filter((row) => normalize(row.tab_code) === targetCode)
        .slice(0, 5);

    if (openMatch) {
        return { state: 'open', openAttendance: openMatch, freeTab: null, closedHistory };
    }
    if (freeMatch) {
        return { state: 'free', openAttendance: null, freeTab: freeMatch, closedHistory };
    }
    return { state: 'not_found', openAttendance: null, freeTab: null, closedHistory };
});

const openTabCompanionCount = computed(() => {
    const att = tabSearchResult.value.openAttendance;
    if (!att || !att.service_location_id) return 0;
    return props.openAttendances.filter(
        (other) => other.service_location_id === att.service_location_id && other.id !== att.id
    ).length;
});

const openChangeTableFor = (attendance) => {
    changeTableAttendance.value = attendance;
    showChangeTableModal.value = true;
};

const confirmChangeTable = (locationId) => {
    if (!changeTableAttendance.value) return;
    processingKey.value = `move-${locationId}`;
    router.put(
        route('attendances.update', changeTableAttendance.value.id),
        { service_location_id: locationId, stay: true },
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
                showChangeTableModal.value = false;
                changeTableAttendance.value = null;
            },
        }
    );
};

const openFreeTabModal = (tab) => {
    openTabTarget.value = tab;
    showOpenTabModal.value = true;
};

const confirmOpenFreeTabAtTable = (location) => {
    if (!openTabTarget.value) return;
    const channel = defaultTabChannel.value;
    if (!channel) return;
    processingKey.value = `open-tab-${location.id}`;
    router.post(
        route('attendances.store'),
        {
            attendance_channel_id: channel.id,
            tab_id: openTabTarget.value.id,
            service_location_id: location.id,
            stay: true,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
                showOpenTabModal.value = false;
                openTabTarget.value = null;
            },
        }
    );
};

// ===================== TAB 2: MESA =====================
const quickOccupiedTables = computed(() =>
    props.serviceLocations
        .filter((loc) => occupiedLocationIds.value.has(loc.id))
        .slice(0, 12)
);

const matchServiceLocation = (query) => {
    const q = normalize(query);
    if (!q) return null;
    const qDigits = extractDigits(q);

    return (
        props.serviceLocations.find((loc) => normalize(loc.name) === q)
        || (qDigits ? props.serviceLocations.find((loc) => extractDigits(loc.name) === qDigits) : null)
        || props.serviceLocations.find((loc) => normalize(loc.name).includes(q))
        || null
    );
};

const tableSearchResult = computed(() => {
    const q = normalize(tableQuery.value);
    if (!q) {
        return { state: 'empty', location: null, attendances: [], totalRemaining: 0, oldestCreatedAt: null };
    }

    const location = matchServiceLocation(q);
    if (!location) {
        return { state: 'not_found', location: null, attendances: [], totalRemaining: 0, oldestCreatedAt: null };
    }

    const attendances = props.openAttendances
        .filter((a) => a.service_location_id === location.id)
        .sort((a, b) => String(a.tab_code ?? '').localeCompare(String(b.tab_code ?? ''), undefined, { numeric: true }));

    if (attendances.length === 0) {
        return { state: 'free', location, attendances: [], totalRemaining: 0, oldestCreatedAt: null };
    }

    const grossConsumption = attendances.reduce((sum, a) => sum + Number(a.consumption_total || 0), 0);
    const directPaid = attendances.reduce((sum, a) => sum + Number(a.paid_amount || 0), 0);
    const sharedCredit = Number(props.tableCredits[String(location.id)] || 0);
    const totalRemaining = Math.max(0, Number((grossConsumption - directPaid - sharedCredit).toFixed(2)));

    const oldestCreatedAt = attendances
        .map((a) => a.created_at)
        .filter(Boolean)
        .sort()[0] || null;

    return {
        state: 'occupied',
        location,
        attendances,
        totalRemaining,
        oldestCreatedAt,
    };
});

const inspectTabFromTable = (attendance) => {
    if (attendance.tab_code) {
        tabQuery.value = attendance.tab_code;
        activeTab.value = 'tab';
        return;
    }
    router.visit(route('attendances.show', attendance.id));
};

const jumpToTableFromTab = (locationName) => {
    if (!locationName) return;
    tableQuery.value = extractDigits(locationName) || locationName;
    activeTab.value = 'table';
};

const openNewTabOnTable = (location) => {
    newTabTargetLocation.value = location;
    showNewTabOnTableModal.value = true;
};

const confirmNewTabOnTable = (tab) => {
    if (!newTabTargetLocation.value) return;
    const channel = defaultTabChannel.value;
    if (!channel) return;
    processingKey.value = `add-tab-${tab.id}`;
    router.post(
        route('attendances.store'),
        {
            attendance_channel_id: channel.id,
            tab_id: tab.id,
            service_location_id: newTabTargetLocation.value.id,
            stay: true,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
                showNewTabOnTableModal.value = false;
                newTabTargetLocation.value = null;
            },
        }
    );
};

const handleOpenFreeTable = (location) => {
    const channel = channelForLocation(location);
    if (!channel) return;
    if (channel.requires_tab) {
        openTableTargetLocation.value = location;
        showOpenTableModal.value = true;
        return;
    }
    processingKey.value = `open-table-${location.id}`;
    router.post(
        route('attendances.store'),
        {
            attendance_channel_id: channel.id,
            service_location_id: location.id,
            stay: true,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
            },
        }
    );
};

const confirmOpenFreeTableWithTab = (tab) => {
    if (!openTableTargetLocation.value) return;
    const channel = channelForLocation(openTableTargetLocation.value);
    if (!channel) return;
    processingKey.value = `open-table-tab-${tab.id}`;
    router.post(
        route('attendances.store'),
        {
            attendance_channel_id: channel.id,
            service_location_id: openTableTargetLocation.value.id,
            tab_id: tab.id,
            stay: true,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
                showOpenTableModal.value = false;
                openTableTargetLocation.value = null;
            },
        }
    );
};

// ===================== TAB 3: PEDIDO =====================
const orderSearchPrefix = computed(() => {
    if (orderSearchBy.value === 'tab') return __('Tab');
    if (orderSearchBy.value === 'table') return locationTerm.value;
    return '#';
});

const orderSearchPlaceholder = computed(() => {
    if (orderSearchBy.value === 'tab') return '24';
    if (orderSearchBy.value === 'table') return '2';
    return '15';
});

const filteredOrders = computed(() => {
    const q = normalize(orderQuery.value);
    const qDigits = extractDigits(q);

    return props.orders.filter((card) => {
        if (orderStatusFilter.value === 'undelivered' && card.status_stage === 'delivered') {
            return false;
        }
        if (orderStatusFilter.value === 'in_preparation' && !['received', 'in_preparation'].includes(card.status_stage)) {
            return false;
        }
        if (orderStatusFilter.value === 'ready' && card.status_stage !== 'ready') {
            return false;
        }
        if (orderStatusFilter.value === 'delivered' && card.status_stage !== 'delivered') {
            return false;
        }

        if (!q) return true;

        if (orderSearchBy.value === 'tab') {
            const code = normalize(card.tab_code);
            return code === q || code.includes(q);
        }
        if (orderSearchBy.value === 'table') {
            const name = normalize(card.service_location_name);
            const locDigits = extractDigits(name);
            return name === q || (qDigits && locDigits === qDigits) || name.includes(q);
        }
        const num = String(card.order_number ?? '');
        return num === q || (qDigits && num === qDigits) || num.includes(q);
    });
});

const orderSteps = [
    { key: 'received', label: 'Received' },
    { key: 'in_preparation', label: 'Preparing' },
    { key: 'ready', label: 'Ready' },
    { key: 'delivered', label: 'Delivered' },
];

const stageIndex = (stage) => {
    const idx = orderSteps.findIndex((s) => s.key === stage);
    return idx >= 0 ? idx : 0;
};

const deliverOrder = (card) => {
    processingKey.value = `deliver-${card.order_id}`;
    router.put(
        route('attendances.search.deliver-order', card.order_id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                processingKey.value = '';
            },
        }
    );
};

const nudgeOrder = (card) => {
    processingKey.value = `nudge-${card.order_id}`;
    router.post(
        route('attendances.search.nudge-order', card.order_id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                nudgedOrderIds.value = { ...nudgedOrderIds.value, [card.order_id]: true };
            },
            onFinish: () => {
                processingKey.value = '';
            },
        }
    );
};

const isOrderNudged = (card) => {
    if (nudgedOrderIds.value[card.order_id]) return true;
    if (!card.nudged_at) return false;
    return (nowMs.value - new Date(card.nudged_at).getTime()) < 5 * 60 * 1000;
};
</script>

<template>
    <Head :title="__('Search')" />

    <AppLayout :title="__('Search')">
        <template #header>
            <div class="mx-auto flex w-full max-w-md items-center justify-between gap-3">
                <h2 class="font-heading text-2xl font-extrabold text-[#1E293B] dark:text-gray-100">
                    {{ __('Search') }}
                </h2>
                <div class="flex items-center gap-2">
                    <Link
                        v-if="hasRole(['owner', 'general_manager', 'section_manager'])"
                        :href="route('attendances.correct')"
                        data-search-open-correct
                        class="inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#1E293B] hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
                    >
                        {{ __('Correct attendance') }}
                    </Link>
                    <Link
                        :href="route('attendances.index')"
                        class="inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
                    >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m15 18-6-6 6-6" />
                        </svg>
                        {{ __('Attendances') }}
                    </Link>
                </div>
            </div>
        </template>

        <div class="mx-auto w-full max-w-md space-y-4 pb-10">
            <!-- Top segmented switcher (adapts to venue's tabs/tables setup) -->
            <div
                v-if="visibleTabs.length > 1"
                class="grid gap-1 rounded-2xl bg-[#E5E9F0] p-1 dark:bg-gray-800"
                :class="visibleTabs.length === 3 ? 'grid-cols-3' : 'grid-cols-2'"
                role="tablist"
                data-search-tabs
            >
                <button
                    v-for="tab in visibleTabs"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-search-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    class="rounded-xl py-2.5 text-sm transition"
                    :class="activeTab === tab.key
                        ? 'bg-white font-bold text-[#1E293B] shadow-sm dark:bg-gray-700 dark:text-white'
                        : 'font-semibold text-[#334155] hover:text-[#1E293B] dark:text-gray-300'"
                    @click="activeTab = tab.key"
                >
                    {{ tab.label }}
                </button>
            </div>

            <!-- ==================== TAB 1: COMANDA ==================== -->
            <div v-if="activeTab === 'tab'" class="space-y-4" data-search-panel="tab">
                <div class="flex items-center gap-2.5 rounded-2xl border-2 border-[#263445] bg-white px-3.5 py-2.5 shadow-sm dark:border-slate-500 dark:bg-gray-800">
                    <svg class="h-5 w-5 shrink-0 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8" />
                        <path d="m21 21-4.3-4.3" />
                    </svg>
                    <input
                        v-model="tabQuery"
                        type="text"
                        inputmode="search"
                        data-search-tab-input
                        :placeholder="__('Tab number...')"
                        class="w-full border-0 bg-transparent p-0 text-lg font-bold text-[#1E293B] placeholder:font-normal placeholder:text-slate-400 focus:outline-none focus:ring-0 dark:text-white"
                    />
                    <button
                        v-if="tabQuery"
                        type="button"
                        class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-500 hover:bg-slate-200 dark:bg-gray-700 dark:text-gray-300"
                        :aria-label="__('Clear')"
                        @click="tabQuery = ''"
                    >
                        ×
                    </button>
                </div>

                <!-- Quick chips when empty -->
                <div v-if="tabSearchResult.state === 'empty'" class="space-y-3">
                    <div v-if="quickOpenTabs.length > 0" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="mb-2.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                            {{ __('Open tabs') }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="att in quickOpenTabs"
                                :key="att.id"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-amber-200 bg-amber-50 px-3 py-1.5 text-sm font-bold text-amber-950 hover:bg-amber-100"
                                @click="tabQuery = att.tab_code"
                            >
                                <span>{{ att.tab_code }}</span>
                                <span v-if="att.service_location_name" class="text-[11px] font-medium text-amber-800/80">· {{ att.service_location_name }}</span>
                            </button>
                        </div>
                    </div>
                    <p class="px-1 text-xs leading-relaxed text-slate-500 dark:text-gray-400">
                        {{ __('Free tabs show as "Free" with an "Open at a table" button. Non-existent numbers show as "Tab not found".') }}
                    </p>
                </div>

                <!-- Open tab result card -->
                <div
                    v-else-if="tabSearchResult.state === 'open'"
                    data-tab-result-open
                    class="space-y-3.5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div class="flex items-center gap-3">
                        <div class="min-w-[76px] rounded-2xl border border-amber-200 bg-amber-100/90 px-3 py-2 text-center">
                            <div class="text-[10px] font-bold uppercase tracking-wider text-amber-800">
                                {{ __('Tab') }}
                            </div>
                            <div class="text-xl font-extrabold leading-tight text-amber-950">
                                {{ tabSearchResult.openAttendance.tab_code }}
                            </div>
                        </div>

                        <span class="text-lg font-medium text-slate-400" aria-hidden="true">→</span>

                        <div class="min-w-0 flex-1">
                            <div class="text-xs text-slate-500 dark:text-gray-400">
                                {{ tabSearchResult.openAttendance.service_location_name ? __('is at') : __('channel') }}
                            </div>
                            <div class="truncate text-2xl font-extrabold leading-tight text-[#1E293B] dark:text-white">
                                {{ tabSearchResult.openAttendance.service_location_name || tabSearchResult.openAttendance.channel_name || __('No table') }}
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <div class="rounded-xl bg-[#F8FAFC] px-3 py-2.5 dark:bg-gray-900/60">
                            <div class="text-[11px] font-medium text-slate-500 dark:text-gray-400">{{ __('Items') }}</div>
                            <div class="mt-0.5 text-base font-extrabold tabular-nums text-[#1E293B] dark:text-white">
                                {{ tabSearchResult.openAttendance.items_count }}
                            </div>
                        </div>
                        <div class="rounded-xl bg-[#F8FAFC] px-3 py-2.5 dark:bg-gray-900/60">
                            <div class="text-[11px] font-medium text-slate-500 dark:text-gray-400">{{ __('Consumption') }}</div>
                            <div class="mt-0.5 text-base font-extrabold tabular-nums text-[#1E293B] dark:text-white">
                                {{ formatCurrency(tabSearchResult.openAttendance.consumption_total) }}
                            </div>
                        </div>
                        <div class="rounded-xl bg-[#F8FAFC] px-3 py-2.5 dark:bg-gray-900/60">
                            <div class="text-[11px] font-medium text-slate-500 dark:text-gray-400">{{ __('Open for') }}</div>
                            <div class="mt-0.5 text-base font-extrabold tabular-nums text-[#1E293B] dark:text-white">
                                {{ formatElapsedShort(tabSearchResult.openAttendance.created_at) }}
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div>
                            <span class="text-slate-500 dark:text-gray-400">{{ __('Status:') }} </span>
                            <span
                                class="font-bold"
                                :class="{
                                    'text-amber-700 dark:text-amber-400': tabSearchResult.openAttendance.payment_status === 'open' || tabSearchResult.openAttendance.payment_status === 'partial',
                                    'text-emerald-700 dark:text-emerald-400': tabSearchResult.openAttendance.payment_status === 'paid',
                                }"
                            >
                                {{ tabSearchResult.openAttendance.payment_status === 'partial'
                                    ? __('Partial')
                                    : tabSearchResult.openAttendance.payment_status === 'paid'
                                        ? __('Paid')
                                        : __('Open') }}
                            </span>
                        </div>
                        <button
                            v-if="openTabCompanionCount > 0 && tabSearchResult.openAttendance.service_location_name"
                            type="button"
                            class="text-right text-slate-500 underline-offset-2 hover:text-[#1E293B] hover:underline dark:text-gray-400"
                            @click="jumpToTableFromTab(tabSearchResult.openAttendance.service_location_name)"
                        >
                            {{ tabSearchResult.openAttendance.service_location_name }}
                            {{ openTabCompanionCount === 1
                                ? __('has 1 more tab')
                                : __('has :count more tabs').replace(':count', String(openTabCompanionCount)) }}
                        </button>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5 pt-1">
                        <Link
                            :href="route('orders.take', tabSearchResult.openAttendance.id)"
                            data-tab-action-place-order
                            class="flex items-center justify-center rounded-xl bg-[#263445] px-3 py-3 text-center text-sm font-bold text-white transition hover:bg-[#1b2634]"
                        >
                            {{ __('Place order') }}
                        </Link>
                        <Link
                            :href="route('attendances.show', tabSearchResult.openAttendance.id)"
                            data-tab-action-view-items
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                            {{ __('View items') }}
                        </Link>
                        <button
                            type="button"
                            data-tab-action-change-table
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            @click="openChangeTableFor(tabSearchResult.openAttendance)"
                        >
                            {{ __('Change table') }}
                        </button>
                        <Link
                            :href="route('payment.show', tabSearchResult.openAttendance.id)"
                            data-tab-action-payment
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                            {{ __('Payment') }}
                        </Link>
                    </div>
                </div>

                <!-- Free tab result card -->
                <div
                    v-else-if="tabSearchResult.state === 'free'"
                    data-tab-result-free
                    class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <div class="min-w-[76px] rounded-2xl border border-amber-200 bg-amber-100/90 px-3 py-2 text-center">
                                <div class="text-[10px] font-bold uppercase tracking-wider text-amber-800">{{ __('Tab') }}</div>
                                <div class="text-xl font-extrabold leading-tight text-amber-950">{{ tabSearchResult.freeTab.code }}</div>
                            </div>
                            <div>
                                <div class="text-base font-extrabold text-[#1E293B] dark:text-white">
                                    {{ __('Tab') }} {{ tabSearchResult.freeTab.code }}
                                </div>
                                <span class="mt-1 inline-flex rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-bold text-emerald-800">
                                    {{ __('Free') }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        data-tab-action-open-at-table
                        class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634]"
                        @click="openFreeTabModal(tabSearchResult.freeTab)"
                    >
                        {{ __('Open at a table') }}
                    </button>
                </div>

                <!-- Tab not found -->
                <div
                    v-else
                    data-tab-result-not-found
                    class="rounded-2xl border border-slate-200 bg-white p-5 text-center shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <p class="text-base font-bold text-[#1E293B] dark:text-white">{{ __('Tab not found') }}</p>
                    <p class="mt-1 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Check the tab number or register it in settings.') }}
                    </p>
                </div>

                <!-- Other results (recent closed history) -->
                <div v-if="tabSearchResult.closedHistory.length > 0" class="space-y-2 pt-1" data-tab-other-results>
                    <p class="px-1 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                        {{ __('Other results') }}
                    </p>
                    <div
                        v-for="row in tabSearchResult.closedHistory"
                        :key="row.id"
                        class="flex items-center justify-between gap-2 rounded-2xl border border-slate-200/80 bg-white px-4 py-3 text-xs shadow-sm dark:border-gray-700 dark:bg-gray-800"
                    >
                        <div class="truncate">
                            <span class="font-bold text-[#1E293B] dark:text-white">{{ __('Tab') }} {{ row.tab_code }}</span>
                            <span class="text-slate-500 dark:text-gray-400"> · {{ formatRelativeDay(row.closed_at) }}</span>
                        </div>
                        <div class="shrink-0 font-medium text-slate-500 dark:text-gray-400">
                            {{ __('Paid') }}<span v-if="row.service_location_name"> · {{ row.service_location_name }}</span>
                        </div>
                    </div>
                </div>

                <p v-if="tabSearchResult.state !== 'empty'" class="px-1 text-xs leading-relaxed text-slate-500 dark:text-gray-400">
                    {{ __('Free tabs show as "Free" with an "Open at a table" button. Non-existent numbers show as "Tab not found".') }}
                </p>
            </div>

            <!-- ==================== TAB 2: MESA ==================== -->
            <div v-else-if="activeTab === 'table'" class="space-y-4" data-search-panel="table">
                <div class="flex items-center gap-2.5 rounded-2xl border-2 border-[#263445] bg-white px-3.5 py-2.5 shadow-sm dark:border-slate-500 dark:bg-gray-800">
                    <svg class="h-5 w-5 shrink-0 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8" />
                        <path d="m21 21-4.3-4.3" />
                    </svg>
                    <input
                        v-model="tableQuery"
                        type="text"
                        inputmode="search"
                        data-search-table-input
                        :placeholder="__('Table number...')"
                        class="w-full border-0 bg-transparent p-0 text-lg font-bold text-[#1E293B] placeholder:font-normal placeholder:text-slate-400 focus:outline-none focus:ring-0 dark:text-white"
                    />
                    <button
                        v-if="tableQuery"
                        type="button"
                        class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-500 hover:bg-slate-200 dark:bg-gray-700 dark:text-gray-300"
                        :aria-label="__('Clear')"
                        @click="tableQuery = ''"
                    >
                        ×
                    </button>
                </div>

                <!-- Quick chips when empty -->
                <div v-if="tableSearchResult.state === 'empty'" class="space-y-3">
                    <div v-if="quickOccupiedTables.length > 0" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="mb-2.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                            {{ __('Occupied tables') }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="loc in quickOccupiedTables"
                                :key="loc.id"
                                type="button"
                                class="rounded-xl border border-slate-200 bg-[#F8FAFC] px-3 py-1.5 text-sm font-bold text-[#1E293B] hover:border-[#263445] hover:bg-white dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                @click="tableQuery = extractDigits(loc.name) || loc.name"
                            >
                                {{ loc.name }}
                            </button>
                        </div>
                    </div>
                    <p class="px-1 text-xs leading-relaxed text-slate-500 dark:text-gray-400">
                        {{ __('Free tables show as "Free table" with an "Open table" button. Tapping a tab opens its details.') }}
                    </p>
                </div>

                <!-- Occupied table result card -->
                <div
                    v-else-if="tableSearchResult.state === 'occupied'"
                    data-table-result-occupied
                    class="space-y-3.5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="text-xs text-slate-500 dark:text-gray-400">
                                {{ __('Occupied') }} · {{ __('open for') }} {{ formatElapsedShort(tableSearchResult.oldestCreatedAt) }}
                            </div>
                            <h3 class="truncate text-2xl font-extrabold leading-tight text-[#1E293B] dark:text-white">
                                {{ tableSearchResult.location.name }}
                            </h3>
                        </div>
                        <div class="shrink-0 text-right">
                            <div class="text-xs text-slate-500 dark:text-gray-400">{{ __('Remaining') }}</div>
                            <div class="text-xl font-extrabold tabular-nums text-[#1E293B] dark:text-white" data-table-remaining>
                                {{ formatCurrency(tableSearchResult.totalRemaining) }}
                            </div>
                        </div>
                    </div>

                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                        {{ tableSearchResult.attendances.length === 1
                            ? __('1 tab at this table')
                            : __(':count tabs at this table').replace(':count', String(tableSearchResult.attendances.length)) }}
                    </div>

                    <div class="space-y-2">
                        <button
                            v-for="att in tableSearchResult.attendances"
                            :key="att.id"
                            type="button"
                            data-table-tab-row
                            class="flex w-full items-center gap-3 rounded-xl border border-slate-200/80 bg-[#F8FAFC] p-3 text-left transition hover:border-slate-300 hover:bg-white dark:border-gray-700 dark:bg-gray-900/50"
                            @click="inspectTabFromTable(att)"
                        >
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-amber-200 bg-amber-100/90 text-sm font-extrabold text-amber-950">
                                {{ att.tab_code || '#' }}
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-sm font-bold text-[#1E293B] dark:text-white">
                                    <span>{{ att.tab_code ? `${__('Tab')} ${att.tab_code}` : (att.customer_identifier || __('Table')) }}</span>
                                    <span v-if="att.paid_amount > 0" class="font-semibold text-slate-600 dark:text-gray-300">
                                        · {{ __('already paid') }} {{ formatCurrency(att.paid_amount) }}
                                    </span>
                                </div>
                                <div class="text-xs text-slate-500 dark:text-gray-400">
                                    {{ att.items_count === 1 ? __('1 item') : __(':count items').replace(':count', String(att.items_count)) }}
                                    · {{ formatCurrency(att.consumption_total) }}
                                </div>
                            </div>
                            <span
                                class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                                :class="{
                                    'bg-amber-100 text-amber-800': att.payment_status === 'partial',
                                    'bg-emerald-100 text-emerald-800': att.payment_status === 'paid',
                                    'bg-slate-200/80 text-slate-700 dark:bg-gray-700 dark:text-gray-200': att.payment_status === 'open',
                                }"
                            >
                                {{ att.payment_status === 'partial'
                                    ? __('Partial')
                                    : att.payment_status === 'paid'
                                        ? __('Paid')
                                        : __('Open') }}
                            </span>
                        </button>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5 pt-1">
                        <Link
                            :href="route('orders.take', tableSearchResult.attendances[0].id)"
                            data-table-action-place-order
                            class="flex items-center justify-center rounded-xl bg-[#263445] px-3 py-3 text-center text-sm font-bold text-white transition hover:bg-[#1b2634]"
                        >
                            {{ __('Place order') }}
                        </Link>
                        <button
                            type="button"
                            data-table-action-new-tab
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            @click="openNewTabOnTable(tableSearchResult.location)"
                        >
                            + {{ __('New tab') }}
                        </button>
                        <Link
                            :href="route('attendances.show', tableSearchResult.attendances[0].id)"
                            data-table-action-view-order
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                            {{ __('View order') }}
                        </Link>
                        <Link
                            :href="route('payment.show', tableSearchResult.attendances[0].id)"
                            data-table-action-payment
                            class="flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-3 text-center text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                            {{ __('Payment') }}
                        </Link>
                    </div>
                </div>

                <!-- Free table result card -->
                <div
                    v-else-if="tableSearchResult.state === 'free'"
                    data-table-result-free
                    class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-2xl font-extrabold text-[#1E293B] dark:text-white">
                            {{ tableSearchResult.location.name }}
                        </h3>
                        <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">
                            {{ __('Free table') }}
                        </span>
                    </div>

                    <button
                        type="button"
                        data-table-action-open
                        :disabled="processingKey.startsWith('open-table')"
                        class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634] disabled:opacity-50"
                        @click="handleOpenFreeTable(tableSearchResult.location)"
                    >
                        {{ __('Open table') }}
                    </button>
                </div>

                <!-- Table not found -->
                <div
                    v-else
                    data-table-result-not-found
                    class="rounded-2xl border border-slate-200 bg-white p-5 text-center shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <p class="text-base font-bold text-[#1E293B] dark:text-white">{{ __('Table not found') }}</p>
                    <p class="mt-1 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Check the table number or register it in settings.') }}
                    </p>
                </div>

                <p v-if="tableSearchResult.state !== 'empty'" class="px-1 text-xs leading-relaxed text-slate-500 dark:text-gray-400">
                    {{ __('Free tables show as "Free table" with an "Open table" button. Tapping a tab opens its details.') }}
                </p>
            </div>

            <!-- ==================== TAB 3: PEDIDO ==================== -->
            <div v-else class="space-y-3.5" data-search-panel="order">
                <div v-if="visibleOrderSearchModes.length > 1">
                    <p class="mb-1.5 text-xs font-medium text-slate-500 dark:text-gray-400">
                        {{ __('Find order by:') }}
                    </p>
                    <div
                        class="grid gap-2"
                        :class="visibleOrderSearchModes.length === 3 ? 'grid-cols-3' : 'grid-cols-2'"
                    >
                        <button
                            v-for="mode in visibleOrderSearchModes"
                            :key="mode.key"
                            type="button"
                            :data-order-by="mode.key"
                            class="rounded-xl py-2 text-xs transition"
                            :class="orderSearchBy === mode.key
                                ? 'border-2 border-[#263445] bg-white font-bold text-[#1E293B] dark:border-white dark:bg-gray-800 dark:text-white'
                                : 'border border-slate-200 bg-white font-semibold text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300'"
                            @click="orderSearchBy = mode.key"
                        >
                            {{ mode.label }}
                        </button>
                    </div>
                </div>

                <!-- Order search box with contextual prefix -->
                <div class="flex items-center gap-2 rounded-2xl border-2 border-[#263445] bg-white px-3.5 py-2.5 shadow-sm dark:border-slate-500 dark:bg-gray-800">
                    <svg class="h-5 w-5 shrink-0 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8" />
                        <path d="m21 21-4.3-4.3" />
                    </svg>
                    <span class="shrink-0 text-sm font-medium text-slate-500 dark:text-gray-400">
                        {{ orderSearchPrefix }}
                    </span>
                    <input
                        v-model="orderQuery"
                        type="text"
                        inputmode="search"
                        data-search-order-input
                        :placeholder="orderSearchPlaceholder"
                        class="w-full border-0 bg-transparent p-0 text-lg font-bold text-[#1E293B] placeholder:font-normal placeholder:text-slate-300 focus:outline-none focus:ring-0 dark:text-white"
                    />
                    <button
                        v-if="orderQuery"
                        type="button"
                        class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-500 hover:bg-slate-200 dark:bg-gray-700 dark:text-gray-300"
                        :aria-label="__('Clear')"
                        @click="orderQuery = ''"
                    >
                        ×
                    </button>
                </div>

                <!-- Status filter pills -->
                <div class="flex gap-2 overflow-x-auto pb-0.5" data-order-status-filters>
                    <button
                        v-for="pill in [
                            { key: 'all', label: __('All') },
                            { key: 'undelivered', label: __('Not delivered') },
                            { key: 'in_preparation', label: __('Preparing') },
                            { key: 'ready', label: __('Ready orders') },
                            { key: 'delivered', label: __('Delivered orders') },
                        ]"
                        :key="pill.key"
                        type="button"
                        :data-order-filter="pill.key"
                        class="shrink-0 rounded-full px-3.5 py-1.5 text-xs transition"
                        :class="orderStatusFilter === pill.key
                            ? 'bg-[#263445] font-bold text-white'
                            : 'border border-slate-200 bg-white font-semibold text-slate-700 hover:bg-slate-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200'"
                        @click="orderStatusFilter = pill.key"
                    >
                        {{ pill.label }}
                    </button>
                </div>

                <!-- Order cards -->
                <div v-if="filteredOrders.length === 0" class="rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <p class="text-sm font-semibold text-slate-600 dark:text-gray-300">
                        {{ __('No orders found for this filter.') }}
                    </p>
                </div>

                <div v-else class="space-y-3">
                    <article
                        v-for="card in filteredOrders"
                        :key="card.key"
                        data-search-order-card
                        :data-order-stage="card.status_stage"
                        class="space-y-3 rounded-2xl bg-white p-4 shadow-sm dark:bg-gray-800"
                        :class="card.status_stage === 'ready'
                            ? 'border-2 border-red-400/90'
                            : 'border border-slate-200/80 dark:border-gray-700'"
                    >
                        <!-- Card header -->
                        <div class="flex items-center justify-between gap-2">
                            <div class="truncate">
                                <span class="text-base font-extrabold text-[#1E293B] dark:text-white">
                                    {{ __('Order') }} #{{ card.order_number }}
                                </span>
                                <span v-if="card.station_name" class="text-sm font-medium text-slate-500 dark:text-gray-400">
                                    · {{ card.station_name }}
                                </span>
                            </div>

                            <span
                                v-if="card.status_stage === 'ready'"
                                class="shrink-0 rounded-full bg-red-50 px-2.5 py-1 text-xs font-bold text-red-700"
                            >
                                {{ formatMinutesOnly(card.ready_at) > 0
                                    ? __('ready :min min ago').replace(':min', String(formatMinutesOnly(card.ready_at)))
                                    : __('ready now') }}
                            </span>
                            <span
                                v-else-if="card.status_stage === 'delivered'"
                                class="shrink-0 rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800"
                            >
                                {{ __('delivered') }}
                            </span>
                            <span
                                v-else
                                class="shrink-0 rounded-full bg-amber-100/90 px-2.5 py-1 text-xs font-bold text-amber-800"
                            >
                                {{ formatElapsedShort(card.created_at) }}
                            </span>
                        </div>

                        <!-- Meta row -->
                        <div class="text-xs text-slate-500 dark:text-gray-400">
                            <span v-if="card.service_location_name">{{ card.service_location_name }}</span>
                            <span v-if="card.tab_code">
                                <span v-if="card.service_location_name"> · </span>{{ __('Tab') }} {{ card.tab_code }}
                            </span>
                            <span v-if="card.status_stage === 'delivered'">
                                · {{ __('delivered at') }} {{ formatTimeHM(card.delivered_at) }}
                            </span>
                            <span v-else-if="card.waiter_name">
                                · {{ __('waiter') }} {{ card.waiter_name }}
                            </span>
                        </div>

                        <!-- Items list -->
                        <ul class="space-y-1.5">
                            <li
                                v-for="item in card.items"
                                :key="item.id"
                                class="flex items-center gap-2 text-sm"
                            >
                                <span
                                    v-if="card.status_stage === 'ready'"
                                    class="inline-flex shrink-0 items-center justify-center rounded-md bg-blue-600 px-2 py-0.5 text-xs font-extrabold text-white"
                                >
                                    {{ item.quantity }}×
                                </span>
                                <span v-else class="shrink-0 font-extrabold text-[#1E293B] dark:text-white">
                                    {{ item.quantity }}×
                                </span>
                                <span class="font-bold text-[#1E293B] dark:text-gray-100">{{ item.name }}</span>
                            </li>
                        </ul>

                        <!-- 4-step progress bar -->
                        <div class="grid grid-cols-4 gap-1.5 pt-1" data-order-progress>
                            <div v-for="(step, idx) in orderSteps" :key="step.key" class="flex flex-col items-center">
                                <div
                                    class="h-1.5 w-full rounded-full transition-colors"
                                    :class="idx <= stageIndex(card.status_stage) ? 'bg-[#263445] dark:bg-sky-400' : 'bg-slate-200 dark:bg-gray-700'"
                                />
                                <span
                                    class="mt-1 text-center text-[11px]"
                                    :class="idx === stageIndex(card.status_stage)
                                        ? 'font-bold text-[#1E293B] dark:text-white'
                                        : 'text-slate-400 dark:text-gray-500'"
                                >
                                    {{ __(step.label) }}
                                </span>
                            </div>
                        </div>

                        <!-- Contextual CTA -->
                        <button
                            v-if="card.status_stage === 'ready'"
                            type="button"
                            data-order-action-deliver
                            :disabled="processingKey === `deliver-${card.order_id}`"
                            class="w-full rounded-xl bg-[#263445] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#1b2634] disabled:opacity-50"
                            @click="deliverOrder(card)"
                        >
                            {{ __('Take to table · mark delivered') }}
                        </button>

                        <button
                            v-else-if="card.status_stage === 'received' || card.status_stage === 'in_preparation'"
                            type="button"
                            data-order-action-nudge
                            :disabled="processingKey === `nudge-${card.order_id}`"
                            class="w-full rounded-xl px-4 py-3 text-sm font-bold transition disabled:opacity-50"
                            :class="isOrderNudged(card)
                                ? 'bg-emerald-600 text-white hover:bg-emerald-700'
                                : 'bg-[#263445] text-white hover:bg-[#1b2634]'"
                            @click="nudgeOrder(card)"
                        >
                            {{ isOrderNudged(card) ? __('Reminder sent to kitchen') : __('Nudge kitchen') }}
                        </button>
                    </article>
                </div>
            </div>
        </div>

        <!-- Modal: Change table for an open tab -->
        <Modal :show="showChangeTableModal" max-width="sm" @close="showChangeTableModal = false">
            <div class="space-y-4 p-5">
                <div>
                    <h3 class="font-heading text-base font-bold text-[#1E293B] dark:text-white">
                        {{ __('Change table') }}
                    </h3>
                    <p v-if="changeTableAttendance" class="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Choose the new table for Tab :code').replace(':code', changeTableAttendance.tab_code || '') }}
                    </p>
                </div>
                <div class="grid max-h-64 grid-cols-3 gap-2 overflow-y-auto">
                    <button
                        v-for="loc in serviceLocations"
                        :key="loc.id"
                        type="button"
                        :disabled="processingKey.startsWith('move-')"
                        class="rounded-xl border px-3 py-2.5 text-sm font-bold transition"
                        :class="changeTableAttendance?.service_location_id === loc.id
                            ? 'border-[#263445] bg-[#263445] text-white'
                            : 'border-slate-200 bg-white text-[#1E293B] hover:border-[#263445] dark:border-gray-600 dark:bg-gray-800 dark:text-white'"
                        @click="confirmChangeTable(loc.id)"
                    >
                        {{ loc.name }}
                    </button>
                </div>
                <div class="flex justify-end">
                    <AppButton variant="ghost" size="sm" @click="showChangeTableModal = false">
                        {{ __('Cancel') }}
                    </AppButton>
                </div>
            </div>
        </Modal>

        <!-- Modal: Open free tab at a table -->
        <Modal :show="showOpenTabModal" max-width="sm" @close="showOpenTabModal = false">
            <div class="space-y-4 p-5">
                <div>
                    <h3 class="font-heading text-base font-bold text-[#1E293B] dark:text-white">
                        {{ __('Open at a table') }}
                    </h3>
                    <p v-if="openTabTarget" class="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Select a table for Tab :code').replace(':code', openTabTarget.code) }}
                    </p>
                </div>
                <div class="grid max-h-64 grid-cols-3 gap-2 overflow-y-auto">
                    <button
                        v-for="loc in serviceLocations"
                        :key="loc.id"
                        type="button"
                        :disabled="processingKey.startsWith('open-tab-')"
                        class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-bold text-[#1E293B] transition hover:border-[#263445] dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                        @click="confirmOpenFreeTabAtTable(loc)"
                    >
                        {{ loc.name }}
                    </button>
                </div>
                <div class="flex justify-end">
                    <AppButton variant="ghost" size="sm" @click="showOpenTabModal = false">
                        {{ __('Cancel') }}
                    </AppButton>
                </div>
            </div>
        </Modal>

        <!-- Modal: Add new tab to occupied table -->
        <Modal :show="showNewTabOnTableModal" max-width="sm" @close="showNewTabOnTableModal = false">
            <div class="space-y-4 p-5">
                <div>
                    <h3 class="font-heading text-base font-bold text-[#1E293B] dark:text-white">
                        {{ __('New tab') }}
                    </h3>
                    <p v-if="newTabTargetLocation" class="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Choose a free tab for :table').replace(':table', newTabTargetLocation.name) }}
                    </p>
                </div>
                <p v-if="freeTabs.length === 0" class="text-sm text-slate-500">
                    {{ __('No free tabs.') }}
                </p>
                <div v-else class="grid max-h-64 grid-cols-4 gap-2 overflow-y-auto">
                    <button
                        v-for="tab in freeTabs"
                        :key="tab.id"
                        type="button"
                        :disabled="processingKey.startsWith('add-tab-')"
                        class="rounded-xl border border-amber-200 bg-amber-50 px-2 py-2.5 text-sm font-extrabold text-amber-950 transition hover:bg-amber-100"
                        @click="confirmNewTabOnTable(tab)"
                    >
                        {{ tab.code }}
                    </button>
                </div>
                <div class="flex justify-end">
                    <AppButton variant="ghost" size="sm" @click="showNewTabOnTableModal = false">
                        {{ __('Cancel') }}
                    </AppButton>
                </div>
            </div>
        </Modal>

        <!-- Modal: Open free table (when venue channel requires a tab) -->
        <Modal :show="showOpenTableModal" max-width="sm" @close="showOpenTableModal = false">
            <div class="space-y-4 p-5">
                <div>
                    <h3 class="font-heading text-base font-bold text-[#1E293B] dark:text-white">
                        {{ __('Open table') }}
                    </h3>
                    <p v-if="openTableTargetLocation" class="mt-0.5 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('Choose a free tab for :table').replace(':table', openTableTargetLocation.name) }}
                    </p>
                </div>
                <p v-if="freeTabs.length === 0" class="text-sm text-slate-500">
                    {{ __('No free tabs.') }}
                </p>
                <div v-else class="grid max-h-64 grid-cols-4 gap-2 overflow-y-auto">
                    <button
                        v-for="tab in freeTabs"
                        :key="tab.id"
                        type="button"
                        :disabled="processingKey.startsWith('open-table-tab-')"
                        class="rounded-xl border border-amber-200 bg-amber-50 px-2 py-2.5 text-sm font-extrabold text-amber-950 transition hover:bg-amber-100"
                        @click="confirmOpenFreeTableWithTab(tab)"
                    >
                        {{ tab.code }}
                    </button>
                </div>
                <div class="flex justify-end">
                    <AppButton variant="ghost" size="sm" @click="showOpenTableModal = false">
                        {{ __('Cancel') }}
                    </AppButton>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
