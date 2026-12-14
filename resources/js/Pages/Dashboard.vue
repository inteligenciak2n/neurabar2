<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppButton from '@/Components/AppButton.vue';
import { router, usePage, Link } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';
import { useCheckRole } from '@/Composables/useCheckRole';

const __ = useTranslate();
const { hasRole } = useCheckRole();

const props = defineProps({
    open_attendances_count: Number,
    items_in_preparation: Number,
    todays_revenue: Number,
    attendances_list: Array,
    stations_summary: Array,
    control_panel: {
        type: Object,
        required: true,
    },
});

const page = usePage();
const venueId = computed(() => page.props.defs?.venue?.id);

const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const nudgingOrderId = ref(null);
const nudgedOrderIds = ref({});

const handleOnline = () => { isOnline.value = true; };
const handleOffline = () => { isOnline.value = false; };

const formatCurrency = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(value || 0));

const formatDurationShort = (minutes) => {
    const m = Math.max(0, Number(minutes || 0));
    if (m < 60) return `${m} min`;
    const hours = Math.floor(m / 60);
    const rem = m % 60;
    return rem > 0 ? `${hours}h${String(rem).padStart(2, '0')}` : `${hours}h`;
};

const roleLabel = (role) => {
    const map = {
        owner: __('Owner'),
        general_manager: __('Manager'),
        section_manager: __('Section manager'),
        attendant: __('Waiter'),
        station_tablet: __('Station tablet'),
    };
    return map[role] || role;
};

const locationsSectionTitle = computed(() => {
    if (props.control_panel?.is_custom_location_label && props.control_panel?.location_label_plural) {
        return props.control_panel.location_label_plural;
    }
    return __('Tables');
});

const viewLocationActionLabel = computed(() => {
    if (props.control_panel?.is_custom_location_label && props.control_panel?.location_label) {
        return __('View :location').replace(':location', props.control_panel.location_label.toLowerCase());
    }
    return __('View table');
});

const memberHandledLabel = (count) => {
    if (props.control_panel?.uses_locations === false) {
        return count === 1
            ? __('1 attendance')
            : __(':count attendances').replace(':count', String(count));
    }
    if (props.control_panel?.is_custom_location_label && props.control_panel?.location_label) {
        const singular = props.control_panel.location_label.toLowerCase();
        const plural = (props.control_panel.location_label_plural || props.control_panel.location_label).toLowerCase();
        return `${count} ${count === 1 ? singular : plural}`;
    }
    return count === 1
        ? __('1 table')
        : __(':count tables').replace(':count', String(count));
};

const openTablesSubtitle = computed(() => {
    const count = props.control_panel?.money?.open_tables_count ?? 0;
    if (props.control_panel?.uses_locations === false) {
        if (count === 0) return __('no open attendances');
        if (count === 1) return __('1 open attendance');
        return __(':count open attendances').replace(':count', String(count));
    }
    if (props.control_panel?.is_custom_location_label && props.control_panel?.location_label) {
        const singular = props.control_panel.location_label.toLowerCase();
        const plural = (props.control_panel.location_label_plural || props.control_panel.location_label).toLowerCase();
        if (count === 0) return __('none open');
        return __(':count :label open')
            .replace(':count', String(count))
            .replace(':label', count === 1 ? singular : plural);
    }
    if (count === 0) return __('no open tables');
    if (count === 1) return __('1 open table');
    return __(':count open tables').replace(':count', String(count));
});

const maxHourlyTotal = computed(() => {
    const bars = props.control_panel?.sales_by_hour ?? [];
    return Math.max(1, ...bars.map((b) => Number(b.total || 0)));
});

const barHeightPercent = (total) => {
    const val = Number(total || 0);
    if (val <= 0) return 6;
    return Math.max(10, Math.round((val / maxHourlyTotal.value) * 100));
};

const nowGridColsClass = computed(() => {
    const totalCards = (props.control_panel?.now?.stations?.length ?? 0) + 2;
    if (totalCards <= 2) return 'sm:grid-cols-2';
    if (totalCards === 3) return 'sm:grid-cols-3';
    return 'sm:grid-cols-2 lg:grid-cols-4';
});

const stationCardClasses = (severity) => {
    if (severity === 'danger') {
        return 'border-red-300 bg-red-50/70 dark:border-red-700 dark:bg-red-950/30';
    }
    if (severity === 'warning') {
        return 'border-amber-300 bg-amber-50/70 dark:border-amber-700 dark:bg-amber-950/30';
    }
    return 'border-slate-200/80 bg-slate-50/80 dark:border-gray-700 dark:bg-gray-900/40';
};

const stationTextClasses = (severity) => {
    if (severity === 'danger') return 'text-red-700 dark:text-red-400';
    if (severity === 'warning') return 'text-amber-700 dark:text-amber-400';
    return 'text-[#1E293B] dark:text-white';
};

const tableTileClasses = (status) => {
    if (status === 'attention') {
        return 'border-red-300 bg-red-100/90 text-red-800 hover:border-red-500 dark:border-red-700 dark:bg-red-950/60 dark:text-red-200';
    }
    if (status === 'occupied') {
        return 'border-amber-300 bg-amber-100/90 text-amber-900 hover:border-amber-500 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200';
    }
    return 'border-slate-200 bg-slate-100/90 text-slate-500 hover:border-slate-300 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400';
};

const alertMessage = (alert) => {
    if (alert.type === 'ready_undelivered') {
        return __('Order #:number ready :min min ago and not delivered')
            .replace(':number', String(alert.order_number))
            .replace(':min', String(alert.minutes));
    }
    if (alert.type === 'overdue_order') {
        return __(':station: Order #:number waiting for :min min')
            .replace(':station', alert.station_name)
            .replace(':number', String(alert.order_number))
            .replace(':min', String(alert.minutes));
    }
    if (alert.type === 'waiter_call') {
        return __(':table calling waiter for :min min')
            .replace(':table', alert.table_name)
            .replace(':min', String(alert.minutes));
    }
    if (alert.type === 'idle_table') {
        return __(':table open for :open, no order for :idle')
            .replace(':table', alert.table_name)
            .replace(':open', formatDurationShort(alert.open_minutes))
            .replace(':idle', formatDurationShort(alert.idle_minutes));
    }
    if (alert.type === 'digital_menu_empty') {
        return __('Digital menu has no active products');
    }
    return '';
};

const nudgeFromAlert = (orderId) => {
    if (!orderId) return;
    nudgingOrderId.value = orderId;
    router.post(
        route('attendances.search.nudge-order', orderId),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                nudgedOrderIds.value = { ...nudgedOrderIds.value, [orderId]: true };
            },
            onFinish: () => {
                nudgingOrderId.value = null;
            },
        },
    );
};

const reloadMetrics = () => {
    router.reload({
        only: [
            'open_attendances_count',
            'items_in_preparation',
            'todays_revenue',
            'attendances_list',
            'stations_summary',
            'control_panel',
        ],
    });
};

let kitchenChannel = null;
let autoRefreshTimer = null;

onMounted(() => {
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);

    autoRefreshTimer = setInterval(reloadMetrics, 30000);

    if (venueId.value && window.Echo) {
        kitchenChannel = window.Echo.private(`venue.${venueId.value}.kitchen`)
            .listen('.OrderPlaced', reloadMetrics)
            .listen('.ItemStatusUpdated', reloadMetrics)
            .listen('.OrderStatusUpdated', reloadMetrics);
    }
});

onUnmounted(() => {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);

    if (autoRefreshTimer) {
        clearInterval(autoRefreshTimer);
    }

    if (venueId.value && kitchenChannel && window.Echo) {
        window.Echo.leaveChannel(`venue.${venueId.value}.kitchen`);
    }
});
</script>

<template>
    <AppLayout :title="__('Control Panel')">
        <template #header>
            <div class="mx-auto flex w-full max-w-7xl flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h1 class="font-heading text-2xl font-extrabold text-[#1E293B] dark:text-gray-100">
                        {{ __('Control Panel') }}
                    </h1>
                    <p class="mt-0.5 text-xs text-slate-500 dark:text-gray-400" data-control-panel-subtitle>
                        {{ control_panel.venue_name }} · {{ __('today') }}, {{ control_panel.current_time }} · {{ __('auto-updates') }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2.5">
                    <!-- System Health Strip -->
                    <div
                        data-system-health-strip
                        class="flex flex-wrap items-center gap-x-3.5 gap-y-1.5 rounded-full border border-slate-200 bg-white px-4 py-1.5 text-xs font-semibold shadow-sm dark:border-gray-700 dark:bg-gray-800"
                    >
                        <span class="inline-flex items-center gap-1.5" :class="isOnline ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400'">
                            <span class="h-2 w-2 rounded-full" :class="isOnline ? 'bg-emerald-500' : 'bg-red-500'" />
                            <span>{{ isOnline ? __('Internet') : __('Internet · offline') }}</span>
                        </span>

                        <span
                            v-for="check in control_panel.system_checks"
                            :key="check.key"
                            class="inline-flex items-center gap-1.5"
                            :class="check.ok ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400'"
                        >
                            <span class="h-2 w-2 rounded-full" :class="check.ok ? 'bg-emerald-500' : 'bg-red-500'" />
                            <span>
                                {{ check.ok ? __('Digital menu') : __('Digital menu · no active items') }}
                            </span>
                        </span>

                        <span
                            v-if="control_panel.has_direct_print"
                            class="inline-flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400"
                        >
                            <span class="h-2 w-2 rounded-full bg-emerald-500" />
                            <span>{{ __('Direct print') }}</span>
                        </span>
                    </div>

                    <AppButton
                        v-if="hasRole(['owner', 'general_manager'])"
                        :href="route('dashboard.daily-summary')"
                        data-open-daily-summary
                        variant="primary"
                        size="md"
                        class="rounded-xl px-4 py-2 text-sm font-bold shadow-sm"
                    >
                        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                            <path d="M14 2v6h6" />
                            <path d="M16 13H8" />
                            <path d="M16 17H8" />
                            <path d="M10 9H8" />
                        </svg>
                        <span>{{ __('Daily Summary') }}</span>
                    </AppButton>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-5 px-4 py-5 sm:px-6">
            <!-- ==================== ROW 1: MONEY (3 BIG KPI CARDS) ==================== -->
            <section class="grid gap-4 sm:grid-cols-3" data-panel-money-kpis>
                <!-- Card 1: Dark Navy Sold Today -->
                <div class="rounded-2xl bg-[#263445] p-5 text-white shadow-sm" data-kpi-sold-today>
                    <p class="text-xs font-medium text-slate-300">{{ __('Sold today') }}</p>
                    <p class="mt-2 text-3xl font-extrabold tracking-tight tabular-nums">
                        {{ formatCurrency(control_panel.money.sold_today) }}
                    </p>
                    <p class="mt-2 text-xs text-slate-300">
                        {{ control_panel.money.attendances_count === 1
                            ? __('1 attendance')
                            : __(':count attendances').replace(':count', String(control_panel.money.attendances_count)) }}
                        · {{ __('avg. ticket') }} {{ formatCurrency(control_panel.money.average_ticket) }}
                    </p>
                </div>

                <!-- Card 2: Received -->
                <div class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800" data-kpi-received-today>
                    <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Received') }}</p>
                    <p class="mt-2 text-3xl font-extrabold tracking-tight tabular-nums text-emerald-700 dark:text-emerald-400">
                        {{ formatCurrency(control_panel.money.received_today) }}
                    </p>
                    <p class="mt-2 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('already in the register') }}
                    </p>
                </div>

                <!-- Card 3: Receivable -->
                <div class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800" data-kpi-receivable-today>
                    <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Receivable') }}</p>
                    <p class="mt-2 text-3xl font-extrabold tracking-tight tabular-nums text-amber-700 dark:text-amber-400">
                        {{ formatCurrency(control_panel.money.receivable_today) }}
                    </p>
                    <p class="mt-2 text-xs text-slate-500 dark:text-gray-400">
                        {{ openTablesSubtitle }}
                    </p>
                </div>
            </section>

            <!-- ==================== ROW 2: HAPPENING NOW ==================== -->
            <section
                data-panel-happening-now
                class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <h2 class="mb-3.5 font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                    {{ __('What is happening now') }}
                </h2>

                <div class="grid gap-3" :class="nowGridColsClass">
                    <!-- Dynamic Station Queues -->
                    <Link
                        v-for="station in control_panel.now.stations"
                        :key="station.id"
                        :href="route('kitchen.kds')"
                        data-now-station-card
                        class="block rounded-2xl border p-4 transition hover:shadow-sm"
                        :class="stationCardClasses(station.severity)"
                    >
                        <p class="text-xs font-bold" :class="stationTextClasses(station.severity)">
                            {{ __('Orders at :station').replace(':station', station.name) }}
                        </p>
                        <p class="mt-1.5 text-3xl font-extrabold tabular-nums" :class="stationTextClasses(station.severity)">
                            {{ station.count }}
                        </p>
                        <p class="mt-1 text-xs text-slate-600 dark:text-gray-400">
                            {{ station.oldest_minutes !== null
                                ? __('oldest: :min min').replace(':min', String(station.oldest_minutes))
                                : __('no orders waiting') }}
                        </p>
                    </Link>

                    <!-- Ready Not Delivered -->
                    <Link
                        :href="route('attendances.search', { tab: 'order' })"
                        data-now-ready-card
                        class="block rounded-2xl border p-4 transition hover:shadow-sm"
                        :class="stationCardClasses(control_panel.now.ready_undelivered.severity)"
                    >
                        <p class="text-xs font-bold" :class="stationTextClasses(control_panel.now.ready_undelivered.severity)">
                            {{ __('Ready not delivered') }}
                        </p>
                        <p class="mt-1.5 text-3xl font-extrabold tabular-nums" :class="stationTextClasses(control_panel.now.ready_undelivered.severity)">
                            {{ control_panel.now.ready_undelivered.count }}
                        </p>
                        <p class="mt-1 text-xs text-slate-600 dark:text-gray-400">
                            <template v-if="control_panel.now.ready_undelivered.oldest_order_number !== null">
                                {{ __('Order #:number · :min min ago')
                                    .replace(':number', String(control_panel.now.ready_undelivered.oldest_order_number))
                                    .replace(':min', String(control_panel.now.ready_undelivered.oldest_minutes ?? 0)) }}
                            </template>
                            <template v-else>
                                {{ __('all delivered') }}
                            </template>
                        </p>
                    </Link>

                    <!-- Waiter Calls -->
                    <Link
                        :href="route('attendances.index')"
                        data-now-waiter-calls-card
                        class="block rounded-2xl border p-4 transition hover:shadow-sm"
                        :class="stationCardClasses(control_panel.now.waiter_calls.severity)"
                    >
                        <p class="text-xs font-bold" :class="stationTextClasses(control_panel.now.waiter_calls.severity)">
                            {{ __('Waiter calls') }}
                        </p>
                        <p class="mt-1.5 text-3xl font-extrabold tabular-nums" :class="stationTextClasses(control_panel.now.waiter_calls.severity)">
                            {{ control_panel.now.waiter_calls.count }}
                        </p>
                        <p class="mt-1 text-xs text-slate-600 dark:text-gray-400">
                            <template v-if="control_panel.now.waiter_calls.count > 0">
                                {{ control_panel.now.waiter_calls.oldest_table_name || __('Table') }}
                                · {{ __(':min min ago').replace(':min', String(control_panel.now.waiter_calls.oldest_minutes ?? 0)) }}
                            </template>
                            <template v-else>
                                {{ __('no calls') }}
                            </template>
                        </p>
                    </Link>
                </div>
            </section>

            <!-- ==================== ROW 3: TABLES MAP + TEAM + ATTENTION ==================== -->
            <section class="grid gap-4 lg:grid-cols-3">
                <!-- Left: Tables Map -->
                <div
                    data-panel-tables-map
                    class="flex flex-col justify-between rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ locationsSectionTitle }}
                            </h2>
                            <span class="text-xs font-medium text-slate-500 dark:text-gray-400">
                                {{ __(':occupied of :total occupied')
                                    .replace(':occupied', String(control_panel.tables.occupied_count))
                                    .replace(':total', String(control_panel.tables.total_count)) }}
                            </span>
                        </div>

                        <div v-if="control_panel.tables.items.length === 0" class="py-8 text-center text-xs text-slate-400">
                            {{ control_panel.uses_locations === false ? __('No locations enabled.') : __('No tables configured.') }}
                        </div>

                        <div v-else class="mt-4 grid grid-cols-5 gap-2">
                            <Link
                                v-for="table in control_panel.tables.items"
                                :key="table.id"
                                :href="route('attendances.search', { tab: 'table', q: table.short_label })"
                                data-table-map-tile
                                :data-table-status="table.status"
                                :title="table.name"
                                class="flex h-10 items-center justify-center rounded-xl border px-1 font-extrabold transition"
                                :class="[
                                    tableTileClasses(table.status),
                                    String(table.short_label).length > 4 ? 'text-[10px]' : 'text-xs',
                                ]"
                            >
                                <span class="truncate">{{ table.short_label }}</span>
                            </Link>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3 text-[11px] font-medium text-slate-500 dark:border-gray-700 dark:text-gray-400">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-sm border border-slate-300 bg-slate-100" />
                            {{ __('free') }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-sm bg-amber-400" />
                            {{ __('occupied') }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-sm bg-red-500" />
                            {{ __('needs attention') }}
                        </span>
                    </div>
                </div>

                <!-- Middle: Two Stacked Cards (Team in System + Prep Stations) -->
                <div class="flex flex-col gap-4">
                    <!-- Top: Team in System (Logged-in Staff) -->
                    <div
                        data-panel-team
                        class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Team in system') }}
                            </h2>
                            <span class="text-xs font-medium text-slate-500 dark:text-gray-400">
                                {{ control_panel.team.online_count }} {{ __('online') }}
                            </span>
                        </div>

                        <div v-if="control_panel.team.members.length === 0" class="py-6 text-center text-xs text-slate-400">
                            {{ __('No team members found.') }}
                        </div>

                        <ul v-else class="mt-3 divide-y divide-slate-100 dark:divide-gray-700/60">
                            <li
                                v-for="member in control_panel.team.members"
                                :key="member.id"
                                data-team-member-row
                                class="flex items-center justify-between gap-3 py-2.5"
                                :class="!member.online ? 'opacity-60' : ''"
                            >
                                <div class="flex min-w-0 items-center gap-3">
                                    <div class="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-extrabold text-[#1E293B] dark:bg-gray-700 dark:text-gray-100">
                                        {{ member.initials }}
                                        <span
                                            class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-white dark:border-gray-800"
                                            :class="member.online ? 'bg-emerald-500' : 'bg-slate-400'"
                                        />
                                    </div>
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-bold text-[#1E293B] dark:text-white">
                                            {{ member.name }}
                                        </p>
                                        <p class="truncate text-xs text-slate-500 dark:text-gray-400">
                                            {{ roleLabel(member.role) }}
                                        </p>
                                    </div>
                                </div>

                                <span class="shrink-0 text-xs font-medium text-slate-500 dark:text-gray-400">
                                    <template v-if="member.online && member.handled_tables > 0">
                                        {{ memberHandledLabel(member.handled_tables) }}
                                    </template>
                                    <template v-else-if="member.online">
                                        {{ __('online') }}
                                    </template>
                                    <template v-else-if="member.left_at">
                                        {{ __('left at :time').replace(':time', member.left_at) }}
                                    </template>
                                    <template v-else>
                                        {{ __('offline') }}
                                    </template>
                                </span>
                            </li>
                        </ul>
                    </div>

                    <!-- Bottom: Prep Stations (Kitchen / Bar Tablets) -->
                    <div
                        data-panel-prep-stations
                        class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Prep stations') }}
                            </h2>
                            <span class="text-xs font-medium text-slate-500 dark:text-gray-400">
                                {{ control_panel.prep_stations.active_count === 1
                                    ? __('1 active')
                                    : __(':count active').replace(':count', String(control_panel.prep_stations.active_count)) }}
                            </span>
                        </div>

                        <div v-if="control_panel.prep_stations.stations.length === 0" class="py-6 text-center text-xs text-slate-400">
                            {{ __('No kitchen stations configured.') }}
                        </div>

                        <ul v-else class="mt-3 divide-y divide-slate-100 dark:divide-gray-700/60">
                            <li
                                v-for="station in control_panel.prep_stations.stations"
                                :key="station.id"
                                data-prep-station-row
                            >
                                <Link
                                    :href="route('kitchen.kds')"
                                    class="flex items-center justify-between gap-3 py-2.5 transition hover:opacity-80"
                                >
                                    <div class="flex min-w-0 items-center gap-3">
                                        <div class="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-extrabold text-[#1E293B] dark:bg-gray-700 dark:text-gray-100">
                                            {{ station.initials }}
                                            <span
                                                class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-white dark:border-gray-800"
                                                :class="station.severity === 'danger'
                                                    ? 'bg-red-500'
                                                    : (station.severity === 'warning' ? 'bg-amber-500' : 'bg-emerald-500')"
                                            />
                                        </div>
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-bold text-[#1E293B] dark:text-white">
                                                {{ station.name }}
                                            </p>
                                            <p class="truncate text-xs text-slate-500 dark:text-gray-400">
                                                {{ __('Station tablet') }}
                                            </p>
                                        </div>
                                    </div>

                                    <span
                                        class="shrink-0 text-xs font-semibold"
                                        :class="station.pending_orders > 0
                                            ? (station.severity === 'danger'
                                                ? 'text-red-600 dark:text-red-400'
                                                : (station.severity === 'warning'
                                                    ? 'text-amber-600 dark:text-amber-400'
                                                    : 'text-slate-700 dark:text-gray-300'))
                                            : 'text-slate-400 dark:text-gray-500'"
                                    >
                                        <template v-if="station.pending_orders === 0">
                                            {{ __('no orders') }}
                                        </template>
                                        <template v-else-if="station.pending_orders === 1">
                                            {{ __('1 order') }}
                                        </template>
                                        <template v-else>
                                            {{ __(':count orders').replace(':count', String(station.pending_orders)) }}
                                        </template>
                                    </span>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Right: Needs Attention -->
                <div
                    data-panel-attention
                    class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                            {{ __('Needs attention') }}
                        </h2>
                        <span class="text-xs font-medium text-slate-500 dark:text-gray-400">
                            {{ control_panel.alerts.length === 1
                                ? __('1 alert')
                                : __(':count alerts').replace(':count', String(control_panel.alerts.length)) }}
                        </span>
                    </div>

                    <div
                        v-if="control_panel.alerts.length === 0"
                        class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 text-center text-xs font-semibold text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/30 dark:text-emerald-300"
                    >
                        {{ __('Everything under control. No alerts right now.') }}
                    </div>

                    <div v-else class="mt-3 space-y-2.5">
                        <div
                            v-for="alert in control_panel.alerts"
                            :key="alert.key"
                            data-panel-alert-row
                            class="flex items-center justify-between gap-3 rounded-xl px-3.5 py-3"
                            :class="alert.severity === 'danger'
                                ? 'bg-red-50/90 text-red-900 dark:bg-red-950/40 dark:text-red-200'
                                : 'bg-amber-50/90 text-amber-950 dark:bg-amber-950/40 dark:text-amber-200'"
                        >
                            <div class="flex min-w-0 items-center gap-2.5">
                                <span
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="alert.severity === 'danger' ? 'bg-red-600' : 'bg-amber-600'"
                                />
                                <p class="text-xs font-semibold leading-snug">
                                    {{ alertMessage(alert) }}
                                </p>
                            </div>

                            <Link
                                v-if="alert.type === 'ready_undelivered'"
                                :href="route('attendances.search', { tab: 'order', q: String(alert.order_number) })"
                                class="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#1E293B] shadow-sm hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                            >
                                {{ __('View order') }}
                            </Link>

                            <button
                                v-else-if="alert.type === 'overdue_order'"
                                type="button"
                                :disabled="nudgingOrderId === alert.order_id"
                                class="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#1E293B] shadow-sm hover:bg-slate-50 disabled:opacity-50 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                                @click="nudgeFromAlert(alert.order_id)"
                            >
                                {{ nudgedOrderIds[alert.order_id] ? __('Sent') : __('Nudge') }}
                            </button>

                            <Link
                                v-else-if="alert.type === 'waiter_call' || alert.type === 'idle_table'"
                                :href="route('attendances.search', { tab: 'table', q: alert.table_query })"
                                class="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#1E293B] shadow-sm hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                            >
                                {{ viewLocationActionLabel }}
                            </Link>

                            <Link
                                v-else-if="alert.type === 'digital_menu_empty'"
                                :href="route('menu.index')"
                                class="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#1E293B] shadow-sm hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                            >
                                {{ __('View') }}
                            </Link>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ==================== ROW 4: SALES BY HOUR ==================== -->
            <section
                data-panel-sales-by-hour
                class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                        {{ __('Sales by hour') }}
                    </h2>
                    <span class="text-xs text-slate-500 dark:text-gray-400">
                        {{ __('today · current hour (:hour) is still in progress').replace(':hour', `${String(control_panel.current_hour).padStart(2, '0')}h`) }}
                    </span>
                </div>

                <div class="mt-5 flex h-36 items-end gap-2 sm:gap-3">
                    <div
                        v-for="bar in control_panel.sales_by_hour"
                        :key="bar.hour"
                        data-hourly-bar
                        class="group flex h-full flex-1 flex-col items-center justify-end gap-1.5"
                        :title="`${bar.label} · ${formatCurrency(bar.total)}`"
                    >
                        <span class="hidden text-[10px] font-bold tabular-nums text-slate-500 group-hover:block dark:text-gray-300">
                            {{ formatCurrency(bar.total) }}
                        </span>
                        <div class="flex w-full flex-1 items-end">
                            <div
                                class="w-full rounded-t-md transition-all"
                                :class="bar.is_current
                                    ? 'bg-slate-400/75 dark:bg-slate-500'
                                    : (bar.total > 0 ? 'bg-[#263445] dark:bg-sky-400' : 'bg-slate-200/70 dark:bg-gray-700')"
                                :style="{ height: `${barHeightPercent(bar.total)}%` }"
                            />
                        </div>
                        <span class="text-[11px] font-medium tabular-nums text-slate-500 dark:text-gray-400">
                            {{ bar.label }}
                        </span>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
