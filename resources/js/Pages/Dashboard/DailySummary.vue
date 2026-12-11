<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppButton from '@/Components/AppButton.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

const __ = useTranslate();

const props = defineProps({
    venueName: { type: String, default: '' },
    selectedDate: { type: String, required: true },
    today: { type: String, required: true },
    minFreeDate: { type: String, required: true },
    freeHistoryDays: { type: Number, default: 2 },
    daysAgo: { type: Number, default: 0 },
    hasFullHistoryAccess: { type: Boolean, default: false },
    isLocked: { type: Boolean, default: false },
    canManageSubscription: { type: Boolean, default: false },
    usesTabs: { type: Boolean, default: true },
    usesLocations: { type: Boolean, default: true },
    locationLabel: { type: String, default: null },
    locationLabelPlural: { type: String, default: null },
    isCustomLocationLabel: { type: Boolean, default: false },
    summary: { type: Object, default: null },
});

const dateInput = ref(null);
const pickedDate = ref(props.selectedDate);

const formatCurrency = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(value || 0));

const formatPercent = (value) =>
    `${Number(value || 0).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`;

const parseIsoDate = (iso) => {
    const [year, month, day] = String(iso).split('-').map(Number);
    return new Date(year, (month || 1) - 1, day || 1);
};

const toIsoDate = (dateObj) => {
    const y = dateObj.getFullYear();
    const m = String(dateObj.getMonth() + 1).padStart(2, '0');
    const d = String(dateObj.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
};

const formattedDateHeader = computed(() => {
    const d = parseIsoDate(props.selectedDate);
    const weekday = d.toLocaleDateString('pt-BR', { weekday: 'long' }).replace('-feira', '');
    const dd = String(d.getDate()).padStart(2, '0');
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    return `${weekday}, ${dd}/${mm}`;
});

const activityWindowText = computed(() => {
    if (!props.summary?.first_activity_time || !props.summary?.last_activity_time) {
        return __('no activity yet');
    }
    return __('from :start to :end')
        .replace(':start', props.summary.first_activity_time)
        .replace(':end', props.summary.last_activity_time);
});

const navigateToDate = (isoDate) => {
    if (!isoDate) return;
    pickedDate.value = isoDate;
    router.get(route('dashboard.daily-summary'), { date: isoDate }, { preserveScroll: true });
};

const goPreviousDay = () => {
    const d = parseIsoDate(props.selectedDate);
    d.setDate(d.getDate() - 1);
    navigateToDate(toIsoDate(d));
};

const goNextDay = () => {
    if (props.selectedDate >= props.today) return;
    const d = parseIsoDate(props.selectedDate);
    d.setDate(d.getDate() + 1);
    const nextIso = toIsoDate(d);
    navigateToDate(nextIso > props.today ? props.today : nextIso);
};

const openDatePicker = () => {
    if (dateInput.value?.showPicker) {
        dateInput.value.showPicker();
    } else {
        dateInput.value?.focus();
        dateInput.value?.click();
    }
};

const printSummary = () => {
    window.print();
};

const paymentMethodLabel = (method) => {
    const map = {
        pix: __('Pix'),
        credit_card: __('Credit'),
        debit_card: __('Debit'),
        cash: __('Cash'),
        other: __('Other'),
    };
    return map[method] || method;
};

const openTablesSubtitle = computed(() => {
    const count = props.summary?.kpis?.open_tables_count ?? 0;
    if (!props.usesLocations) {
        if (count === 0) return __('no open attendances');
        if (count === 1) return __('1 open attendance');
        return __(':count open attendances').replace(':count', String(count));
    }
    if (props.isCustomLocationLabel && props.locationLabel) {
        if (count === 0) return __('none open');
        const label = count === 1
            ? props.locationLabel.toLowerCase()
            : (props.locationLabelPlural || props.locationLabel).toLowerCase();
        return __(':count :label open')
            .replace(':count', String(count))
            .replace(':label', label);
    }
    if (count === 0) return __('no open tables');
    if (count === 1) return __('1 table still open');
    return __(':count tables still open').replace(':count', String(count));
});
</script>

<template>
    <Head :title="__('Daily Summary')" />

    <AppLayout :title="__('Daily Summary')">
        <template #header>
            <div class="mx-auto flex w-full max-w-6xl flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="font-heading text-2xl font-extrabold text-[#1E293B] dark:text-gray-100">
                        {{ __('Daily Summary') }}
                    </h1>
                    <p class="mt-0.5 text-sm text-slate-500 dark:text-gray-400" data-daily-summary-subtitle>
                        {{ venueName }} · {{ formattedDateHeader }}
                        <span v-if="!isLocked"> · {{ activityWindowText }}</span>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2 print:hidden">
                    <button
                        type="button"
                        data-daily-prev-day
                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-[#1E293B] shadow-sm transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        @click="goPreviousDay"
                    >
                        <span aria-hidden="true">◀</span>
                        <span>{{ __('Previous day') }}</span>
                    </button>

                    <button
                        v-if="selectedDate < today"
                        type="button"
                        data-daily-next-day
                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-[#1E293B] shadow-sm transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        @click="goNextDay"
                    >
                        <span>{{ __('Next day') }}</span>
                        <span aria-hidden="true">▶</span>
                    </button>

                    <div class="relative inline-flex">
                        <input
                            ref="dateInput"
                            v-model="pickedDate"
                            type="date"
                            :max="today"
                            data-daily-date-input
                            class="sr-only"
                            @change="navigateToDate(pickedDate)"
                        />
                        <button
                            type="button"
                            data-daily-choose-date
                            class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-[#1E293B] shadow-sm transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            @click="openDatePicker"
                        >
                            {{ __('Choose date') }}
                        </button>
                    </div>

                    <button
                        v-if="!isLocked"
                        type="button"
                        data-daily-print
                        class="inline-flex items-center rounded-xl bg-[#263445] px-4 py-2 text-sm font-bold text-white shadow-sm transition hover:bg-[#1b2634]"
                        @click="printSummary"
                    >
                        {{ __('Print / PDF') }}
                    </button>
                </div>
            </div>
        </template>

        <div class="mx-auto w-full max-w-6xl space-y-5 pb-12">
            <!-- ==================== LOCKED STATE (> 2 DAYS ON FREE PLAN) ==================== -->
            <section
                v-if="isLocked"
                data-daily-summary-locked
                class="mx-auto max-w-xl rounded-2xl border-2 border-amber-300 bg-white p-8 text-center shadow-sm dark:border-amber-700 dark:bg-gray-800"
            >
                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300">
                    <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    </svg>
                </div>

                <h2 class="mt-4 font-heading text-xl font-extrabold text-[#1E293B] dark:text-white">
                    {{ __('Full history is available on a paid plan') }}
                </h2>

                <p class="mt-2 text-sm leading-relaxed text-slate-600 dark:text-gray-300">
                    {{ __('On your current plan, the Daily Summary is available for today and up to :days days ago. Upgrade to a paid plan to unlock full access to all historical information.').replace(':days', String(freeHistoryDays)) }}
                </p>

                <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <Link
                        v-if="canManageSubscription"
                        :href="route('settings.subscription.index', { module: 'financial_dashboard' })"
                        data-daily-upgrade-cta
                        class="inline-flex items-center justify-center rounded-xl bg-[#263445] px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#1b2634]"
                    >
                        {{ __('Upgrade to a paid plan') }}
                    </Link>

                    <button
                        type="button"
                        data-daily-back-today
                        class="inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-5 py-3 text-sm font-semibold text-[#1E293B] transition hover:bg-slate-50 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                        @click="navigateToDate(today)"
                    >
                        {{ __('Back to today') }}
                    </button>
                </div>
            </section>

            <!-- ==================== FULL DAILY SUMMARY ==================== -->
            <template v-else-if="summary">
                <!-- Info banner for non-paid users within the 2-day window -->
                <div
                    v-if="!hasFullHistoryAccess"
                    data-daily-free-window-notice
                    class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs text-slate-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 print:hidden"
                >
                    <span>
                        {{ __('Free access includes today and up to :days days ago.').replace(':days', String(freeHistoryDays)) }}
                    </span>
                    <Link
                        v-if="canManageSubscription"
                        :href="route('settings.subscription.index', { module: 'financial_dashboard' })"
                        class="font-bold text-[#263445] underline hover:text-primary dark:text-sky-400"
                    >
                        {{ __('Unlock full history') }}
                    </Link>
                </div>

                <!-- 5 KPI Cards -->
                <div class="grid grid-cols-2 gap-3.5 sm:grid-cols-3 lg:grid-cols-5" data-daily-kpis>
                    <div class="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Sold (net)') }}</p>
                        <p class="mt-1.5 text-2xl font-extrabold tabular-nums text-[#1E293B] dark:text-white" data-kpi-sold-net>
                            {{ formatCurrency(summary.kpis.sold_net) }}
                        </p>
                        <p class="mt-1 text-[11px] leading-snug text-slate-400 dark:text-gray-500">
                            {{ __('items + cover + service - discounts') }}
                        </p>
                    </div>

                    <div class="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Received') }}</p>
                        <p class="mt-1.5 text-2xl font-extrabold tabular-nums text-[#1E293B] dark:text-white" data-kpi-received>
                            {{ formatCurrency(summary.kpis.received_total) }}
                        </p>
                        <p class="mt-1 text-[11px] text-slate-400 dark:text-gray-500">
                            {{ summary.kpis.payments_count === 1 ? __('1 payment') : __(':count payments').replace(':count', String(summary.kpis.payments_count)) }}
                        </p>
                    </div>

                    <div class="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Open') }}</p>
                        <p
                            class="mt-1.5 text-2xl font-extrabold tabular-nums"
                            :class="summary.kpis.open_total > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-[#1E293B] dark:text-white'"
                            data-kpi-open
                        >
                            {{ formatCurrency(summary.kpis.open_total) }}
                        </p>
                        <p class="mt-1 text-[11px] text-slate-400 dark:text-gray-500">
                            {{ openTablesSubtitle }}
                        </p>
                    </div>

                    <div class="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Attendances') }}</p>
                        <p class="mt-1.5 text-2xl font-extrabold tabular-nums text-[#1E293B] dark:text-white" data-kpi-attendances>
                            {{ summary.kpis.attendances_count }}
                        </p>
                        <p class="mt-1 text-[11px] text-slate-400 dark:text-gray-500">
                            {{ __('avg. ticket') }} {{ formatCurrency(summary.kpis.average_ticket) }}
                        </p>
                    </div>

                    <div class="col-span-2 rounded-2xl border border-slate-200/90 bg-white p-4 shadow-sm sm:col-span-1 dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs font-medium text-slate-500 dark:text-gray-400">{{ __('Items sold') }}</p>
                        <p class="mt-1.5 text-2xl font-extrabold tabular-nums text-[#1E293B] dark:text-white" data-kpi-items-sold>
                            {{ summary.kpis.items_sold_quantity }}
                        </p>
                        <p class="mt-1 text-[11px] text-slate-400 dark:text-gray-500">
                            {{ summary.kpis.cancelled_items_count === 1
                                ? __('1 cancelled')
                                : __(':count cancelled').replace(':count', String(summary.kpis.cancelled_items_count)) }}
                        </p>
                    </div>
                </div>

                <!-- Reconciliation Box (Conferência: bateu / não bateu) -->
                <section
                    data-daily-reconciliation
                    :data-reconciliation-matched="summary.reconciliation.matched ? 'true' : 'false'"
                    class="rounded-2xl border-2 p-5 shadow-sm"
                    :class="summary.reconciliation.matched
                        ? 'border-emerald-400 bg-white dark:border-emerald-600 dark:bg-gray-800'
                        : 'border-red-400 bg-red-50/40 dark:border-red-600 dark:bg-red-950/20'"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-white"
                                :class="summary.reconciliation.matched ? 'bg-emerald-500' : 'bg-red-600'"
                            >
                                <svg
                                    v-if="summary.reconciliation.matched"
                                    class="h-5 w-5"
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
                                <svg
                                    v-else
                                    class="h-5 w-5"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2.6"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M12 9v4" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </span>
                            <div>
                                <h2
                                    class="text-base font-extrabold"
                                    :class="summary.reconciliation.matched ? 'text-emerald-800 dark:text-emerald-300' : 'text-red-700 dark:text-red-300'"
                                >
                                    {{ summary.reconciliation.matched ? __('Reconciliation: matched') : __('Reconciliation: mismatch') }}
                                </h2>
                                <p class="text-xs text-slate-600 dark:text-gray-300">
                                    {{ summary.reconciliation.matched
                                        ? __('Everything sold was received or is on an open table.')
                                        : __('There is a difference between what was sold and what was verified.') }}
                                </p>
                            </div>
                        </div>

                        <span
                            data-reconciliation-diff
                            class="rounded-full px-3.5 py-1.5 text-xs font-extrabold tabular-nums"
                            :class="summary.reconciliation.matched
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300'
                                : 'bg-red-100 text-red-800 dark:bg-red-900/50 dark:text-red-300'"
                        >
                            {{ __('Difference') }} {{ formatCurrency(summary.reconciliation.difference) }}
                        </span>
                    </div>

                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <!-- Left: O QUE FOI VENDIDO -->
                        <div class="flex flex-col justify-between rounded-xl bg-slate-50/90 p-4 dark:bg-gray-900/50">
                            <div class="space-y-2 text-sm">
                                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                                    {{ __('WHAT WAS SOLD') }}
                                </p>
                                <div class="flex items-center justify-between text-slate-700 dark:text-gray-200">
                                    <span>{{ __('Items') }}</span>
                                    <span class="font-semibold tabular-nums">{{ formatCurrency(summary.reconciliation.sold.items_total) }}</span>
                                </div>
                                <div class="flex items-center justify-between text-slate-700 dark:text-gray-200">
                                    <span>
                                        {{ __('Cover') }}
                                        <span v-if="summary.reconciliation.sold.cover_people > 0">
                                            ({{ summary.reconciliation.sold.cover_people }} {{ __('people') }})
                                        </span>
                                    </span>
                                    <span class="font-semibold tabular-nums">{{ formatCurrency(summary.reconciliation.sold.cover_charge_total) }}</span>
                                </div>
                                <div class="flex items-center justify-between text-slate-700 dark:text-gray-200">
                                    <span>{{ __('Service fee') }}</span>
                                    <span class="font-semibold tabular-nums">{{ formatCurrency(summary.reconciliation.sold.service_fee_total) }}</span>
                                </div>
                                <div
                                    v-if="summary.reconciliation.sold.delivery_fee_total > 0"
                                    class="flex items-center justify-between text-slate-700 dark:text-gray-200"
                                >
                                    <span>{{ __('Delivery fee') }}</span>
                                    <span class="font-semibold tabular-nums">{{ formatCurrency(summary.reconciliation.sold.delivery_fee_total) }}</span>
                                </div>
                                <div class="flex items-center justify-between font-bold text-[#1E293B] dark:text-white">
                                    <span>{{ __('Discounts') }} ({{ summary.reconciliation.sold.discounts_count }})</span>
                                    <span class="tabular-nums">- {{ formatCurrency(summary.reconciliation.sold.discounts_total) }}</span>
                                </div>
                            </div>

                            <div class="mt-3 flex items-center justify-between border-t border-slate-200 pt-3 text-sm font-extrabold text-[#1E293B] dark:border-gray-700 dark:text-white">
                                <span>{{ __('Total sold') }}</span>
                                <span class="tabular-nums">{{ formatCurrency(summary.reconciliation.sold.total) }}</span>
                            </div>
                        </div>

                        <!-- Right: O QUE ENTROU + O QUE FALTA -->
                        <div class="flex flex-col justify-between rounded-xl bg-slate-50/90 p-4 dark:bg-gray-900/50">
                            <div class="space-y-2 text-sm">
                                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                                    {{ __('WHAT CAME IN + WHAT REMAINS') }}
                                </p>
                                <div class="flex items-center justify-between text-slate-700 dark:text-gray-200">
                                    <span>{{ __('Received (all methods)') }}</span>
                                    <span class="font-semibold tabular-nums">{{ formatCurrency(summary.reconciliation.verified.received_total) }}</span>
                                </div>
                                <div
                                    v-for="row in summary.reconciliation.verified.open_breakdown"
                                    :key="row.label"
                                    class="flex items-center justify-between font-bold text-[#1E293B] dark:text-white"
                                >
                                    <span>{{ __('Open') }} · {{ row.label }}</span>
                                    <span class="tabular-nums">+ {{ formatCurrency(row.amount) }}</span>
                                </div>
                            </div>

                            <div class="mt-3 flex items-center justify-between border-t border-slate-200 pt-3 text-sm font-extrabold text-[#1E293B] dark:border-gray-700 dark:text-white">
                                <span>{{ __('Total verified') }}</span>
                                <span class="tabular-nums">{{ formatCurrency(summary.reconciliation.verified.total) }}</span>
                            </div>
                        </div>
                    </div>

                    <p class="mt-3 text-xs text-slate-500 dark:text-gray-400">
                        {{ __('When it does not match, this box turns red and shows the difference and where to look (payment without order, order without payment, wrong change).') }}
                    </p>
                </section>

                <!-- Sales by category + Payment methods -->
                <div class="grid gap-4 lg:grid-cols-2">
                    <!-- Vendas por categoria -->
                    <section data-daily-sales-by-category class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Sales by category') }}
                            </h3>
                            <span class="text-xs text-slate-400">
                                {{ summary.sales_by_category.total_quantity }} {{ __('items') }}
                            </span>
                        </div>

                        <div v-if="summary.sales_by_category.rows.length === 0" class="py-6 text-center text-sm text-slate-400">
                            {{ __('No sales recorded for this day.') }}
                        </div>

                        <div v-else class="mt-4 overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                        <th class="pb-2 pr-3">{{ __('Category') }}</th>
                                        <th class="pb-2 pr-3 text-right">{{ __('Qty') }}</th>
                                        <th class="pb-2 pr-3 text-right">{{ __('Value') }}</th>
                                        <th class="pb-2 text-right">{{ __('% of total') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                    <tr v-for="row in summary.sales_by_category.rows" :key="row.name">
                                        <td class="py-2.5 pr-3 font-bold text-[#1E293B] dark:text-white">{{ row.name }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-slate-600 dark:text-gray-300">{{ row.quantity }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-slate-700 dark:text-gray-200">{{ formatCurrency(row.total) }}</td>
                                        <td class="py-2.5 text-right">
                                            <div class="inline-flex items-center justify-end gap-2">
                                                <div class="h-2 w-20 overflow-hidden rounded-full bg-slate-100 dark:bg-gray-700">
                                                    <div
                                                        class="h-full rounded-full bg-[#263445] dark:bg-sky-400"
                                                        :style="{ width: `${Math.min(100, Math.max(4, row.share_percent))}%` }"
                                                    />
                                                </div>
                                                <span class="w-11 text-right text-xs tabular-nums text-slate-500 dark:text-gray-400">
                                                    {{ formatPercent(row.share_percent) }}
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="border-t border-slate-200 font-extrabold text-[#1E293B] dark:border-gray-700 dark:text-white">
                                        <td class="pt-3 pr-3">{{ __('Total') }}</td>
                                        <td class="pt-3 pr-3 text-right tabular-nums">{{ summary.sales_by_category.total_quantity }}</td>
                                        <td class="pt-3 pr-3 text-right tabular-nums">{{ formatCurrency(summary.sales_by_category.total_value) }}</td>
                                        <td />
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </section>

                    <!-- Formas de pagamento -->
                    <section data-daily-payment-methods class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Payment methods') }}
                            </h3>
                            <span class="text-xs text-slate-400">
                                {{ __('what entered the register') }}
                            </span>
                        </div>

                        <div v-if="summary.payment_methods.rows.length === 0" class="py-6 text-center text-sm text-slate-400">
                            {{ __('No payments recorded for this day.') }}
                        </div>

                        <div v-else class="mt-4 overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                        <th class="pb-2 pr-3">{{ __('Method') }}</th>
                                        <th class="pb-2 pr-3 text-right">{{ __('Qty') }}</th>
                                        <th class="pb-2 text-right">{{ __('Value') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                    <tr v-for="row in summary.payment_methods.rows" :key="row.method">
                                        <td class="py-2.5 pr-3 font-medium text-[#1E293B] dark:text-white">{{ paymentMethodLabel(row.method) }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-slate-600 dark:text-gray-300">{{ row.count }}</td>
                                        <td class="py-2.5 text-right tabular-nums text-slate-700 dark:text-gray-200">{{ formatCurrency(row.total) }}</td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="border-t border-slate-200 font-extrabold text-[#1E293B] dark:border-gray-700 dark:text-white">
                                        <td class="pt-3 pr-3">{{ __('Total received') }}</td>
                                        <td class="pt-3 pr-3 text-right tabular-nums">{{ summary.payment_methods.total_count }}</td>
                                        <td class="pt-3 text-right tabular-nums">{{ formatCurrency(summary.payment_methods.total_received) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Itens vendidos -->
                <section data-daily-items-sold class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                            {{ __('Items sold') }}
                        </h3>
                        <span class="text-xs text-slate-400">
                            {{ __('from highest revenue to lowest') }}
                        </span>
                    </div>

                    <div v-if="summary.items_sold.length === 0" class="py-6 text-center text-sm text-slate-400">
                        {{ __('No items sold on this day.') }}
                    </div>

                    <div v-else class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                    <th class="pb-2 pr-3">{{ __('Item') }}</th>
                                    <th class="pb-2 pr-3">{{ __('Category') }}</th>
                                    <th class="pb-2 pr-3 text-right">{{ __('Qty') }}</th>
                                    <th class="pb-2 text-right">{{ __('Value') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                <tr v-for="item in summary.items_sold" :key="`${item.name}-${item.category_name}`">
                                    <td class="py-2.5 pr-3 font-medium text-[#1E293B] dark:text-white">{{ item.name }}</td>
                                    <td class="py-2.5 pr-3 text-slate-500 dark:text-gray-400">{{ item.category_name }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-slate-700 dark:text-gray-200">{{ item.quantity }}</td>
                                    <td class="py-2.5 text-right font-semibold tabular-nums text-[#1E293B] dark:text-white">{{ formatCurrency(item.total) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Pedidos cancelados + Descontos realizados -->
                <div class="grid gap-4 lg:grid-cols-2">
                    <!-- Pedidos cancelados -->
                    <section data-daily-cancelled class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Cancelled orders') }}
                            </h3>
                            <span class="text-xs text-slate-400">
                                {{ summary.cancelled_orders.total_items }} {{ __('items') }} · {{ formatCurrency(summary.cancelled_orders.total_value) }} · {{ __('excluded from sold total') }}
                            </span>
                        </div>

                        <div v-if="summary.cancelled_orders.rows.length === 0" class="py-6 text-center text-sm text-slate-400">
                            {{ __('No cancellations on this day.') }}
                        </div>

                        <div v-else class="mt-4 overflow-x-auto">
                            <table class="w-full text-xs sm:text-sm">
                                <thead>
                                    <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                        <th class="pb-2 pr-2">{{ __('Time') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Table · Tab') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Item') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Reason') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Who') }}</th>
                                        <th class="pb-2 text-right">{{ __('Value') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                    <tr v-for="row in summary.cancelled_orders.rows" :key="row.id">
                                        <td class="py-2.5 pr-2 tabular-nums text-slate-500">{{ row.time }}</td>
                                        <td class="py-2.5 pr-2 text-slate-700 dark:text-gray-200">{{ row.location_label }}</td>
                                        <td class="py-2.5 pr-2 font-medium text-[#1E293B] dark:text-white">{{ row.item_label }}</td>
                                        <td class="py-2.5 pr-2 text-slate-500 dark:text-gray-400">{{ row.reason }}</td>
                                        <td class="py-2.5 pr-2 text-slate-600 dark:text-gray-300">{{ row.actor_name }}</td>
                                        <td class="py-2.5 text-right font-semibold tabular-nums text-[#1E293B] dark:text-white">{{ formatCurrency(row.amount) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- Descontos realizados -->
                    <section data-daily-discounts class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                                {{ __('Discounts applied') }}
                            </h3>
                            <span class="text-xs text-slate-400">
                                {{ summary.discounts.total_count }} {{ __('discounts') }} · {{ formatCurrency(summary.discounts.total_value) }}
                            </span>
                        </div>

                        <div v-if="summary.discounts.rows.length === 0" class="py-6 text-center text-sm text-slate-400">
                            {{ __('No discounts applied on this day.') }}
                        </div>

                        <div v-else class="mt-4 overflow-x-auto">
                            <table class="w-full text-xs sm:text-sm">
                                <thead>
                                    <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                        <th class="pb-2 pr-2">{{ __('Time') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Table · Tab') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Reason') }}</th>
                                        <th class="pb-2 pr-2">{{ __('Authorized by') }}</th>
                                        <th class="pb-2 text-right">{{ __('Value') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                    <tr v-for="row in summary.discounts.rows" :key="row.id">
                                        <td class="py-2.5 pr-2 tabular-nums text-slate-500">{{ row.time }}</td>
                                        <td class="py-2.5 pr-2 text-slate-700 dark:text-gray-200">{{ row.location_label }}</td>
                                        <td class="py-2.5 pr-2 text-slate-500 dark:text-gray-400">{{ row.reason }}</td>
                                        <td class="py-2.5 pr-2 text-slate-600 dark:text-gray-300">{{ row.actor_name }}</td>
                                        <td class="py-2.5 text-right font-semibold tabular-nums text-[#1E293B] dark:text-white">{{ formatCurrency(row.amount) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Trocas de comanda, mesa e pedido -->
                <section data-daily-audit-changes class="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-heading text-base font-extrabold text-[#1E293B] dark:text-white">
                            {{ __('Tab, table and order changes') }}
                        </h3>
                        <span class="text-xs text-slate-400">
                            {{ summary.audit_changes.total_count === 1
                                ? __('1 change')
                                : __(':count changes').replace(':count', String(summary.audit_changes.total_count)) }}
                        </span>
                    </div>

                    <div v-if="summary.audit_changes.rows.length === 0" class="py-6 text-center text-sm text-slate-400">
                        {{ __('No tab, table or order changes recorded on this day.') }}
                    </div>

                    <div v-else class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-slate-100 text-left text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:border-gray-700">
                                    <th class="pb-2 pr-3">{{ __('Time') }}</th>
                                    <th class="pb-2 pr-3">{{ __('What changed') }}</th>
                                    <th class="pb-2 pr-3">{{ __('From') }}</th>
                                    <th class="pb-2 pr-3">{{ __('To') }}</th>
                                    <th class="pb-2">{{ __('Who') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-gray-700/60">
                                <tr v-for="row in summary.audit_changes.rows" :key="row.id">
                                    <td class="py-2.5 pr-3 tabular-nums text-slate-500">{{ row.time }}</td>
                                    <td class="py-2.5 pr-3 font-medium text-[#1E293B] dark:text-white">{{ row.summary }}</td>
                                    <td class="py-2.5 pr-3 text-slate-600 dark:text-gray-300">{{ row.from_label }}</td>
                                    <td class="py-2.5 pr-3 text-slate-600 dark:text-gray-300">{{ row.to_label }}</td>
                                    <td class="py-2.5 text-slate-600 dark:text-gray-300">{{ row.actor_name }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>
        </div>
    </AppLayout>
</template>
