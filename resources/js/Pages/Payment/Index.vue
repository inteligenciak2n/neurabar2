<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppBadge from '@/Components/AppBadge.vue';
import { useForm, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';

const props = defineProps({
    attendance: Object,
    totals: Object,
    perPerson: Number,
    paymentMethods: Array,
    coverChargePerPerson: Number,
    coverChargeOptions: {
        type: Array,
        default: () => [],
    },
    serviceFeePercent: Number,
    registeredPayment: {
        type: Object,
        default: null,
    },
    tableAttendances: {
        type: Array,
        default: () => [],
    },
    pendingItemsCount: {
        type: Number,
        default: 0,
    },
    pendingItemsQuantity: {
        type: Number,
        default: 0,
    },
    registeredPayments: {
        type: Object,
        default: () => ({}),
    },
    tableCreditBalance: {
        type: Number,
        default: 0,
    },
    canIssueTableCredit: {
        type: Boolean,
        default: false,
    },
});

const showConfirm = ref(false);
const showOrderDetails = ref(false);
const actingItemId = ref('');
const itemToDelete = ref(null);
const initialPaymentMode = () => {
    try {
        return new URL(window.location.href).searchParams.get('mode') === 'tab' ? 'tab' : 'table';
    } catch {
        return 'table';
    }
};

const paymentMode = ref(initialPaymentMode());
const selectedAttendanceId = ref(props.attendance?.id);
const __ = useTranslate();

const billAttendances = computed(() => {
    const listed = props.tableAttendances ?? [];

    return listed.length ? listed : [props.attendance];
});

const canPayByTab = computed(() => billAttendances.value.length > 1);

const tabCodeOf = (attendance) => String(attendance?.tab?.code ?? attendance?.code ?? '').trim();

const isAttendanceSettled = (attendance) => {
    if (!attendance) {
        return false;
    }

    if (attendance.is_settled) {
        return true;
    }

    const status = attendance.status?.value ?? attendance.status;

    return status === 'closed';
};

const registeredPaymentFor = (attendance) => {
    if (!attendance?.id) {
        return null;
    }

    return props.registeredPayments?.[attendance.id]
        ?? (attendance.id === props.attendance.id ? props.registeredPayment : null);
};

const selectedAttendance = computed(() =>
    billAttendances.value.find((attendance) => attendance.id === selectedAttendanceId.value)
    ?? billAttendances.value.find((attendance) => !isAttendanceSettled(attendance))
    ?? billAttendances.value[0]
    ?? props.attendance,
);

const scopedAttendances = computed(() => {
    if (paymentMode.value === 'tab') {
        return selectedAttendance.value ? [selectedAttendance.value] : [];
    }

    return billAttendances.value.filter((attendance) => !isAttendanceSettled(attendance));
});

const orderBoardAttendances = computed(() => (
    paymentMode.value === 'tab'
        ? (selectedAttendance.value ? [selectedAttendance.value] : [])
        : billAttendances.value
));

const activeRegisteredPayment = computed(() => {
    if (paymentMode.value === 'tab') {
        return registeredPaymentFor(selectedAttendance.value);
    }

    return props.registeredPayment ?? registeredPaymentFor(props.attendance);
});

const selectedTabCode = computed(() => tabCodeOf(selectedAttendance.value));

const paidTabCount = computed(() => billAttendances.value.filter((attendance) => isAttendanceSettled(attendance)).length);

const attendanceItems = (attendance) =>
    (attendance?.orders ?? []).flatMap((order) => order.items ?? []);

const itemLineTotal = (item) => {
    const modifiers = (item?.modifiers ?? []).reduce((sum, modifier) => sum + Number(modifier.extra_price_snapshot ?? 0), 0);

    return (Number(item?.unit_price ?? 0) + modifiers) * (parseInt(item?.quantity) || 0);
};

const attendanceItemsTotal = (attendance) =>
    attendanceItems(attendance).reduce((sum, item) => sum + itemLineTotal(item), 0);

const itemIsPending = (item) => !item?.ready_at && !item?.preparation_status?.is_final;

const itemName = (item) => item?.product?.name ?? item?.combo?.name ?? __('Item');

const attendanceHeading = (attendance) => {
    const parts = [];
    const tab = String(attendance?.tab?.code ?? attendance?.code ?? '').trim();
    const table = String(attendance?.service_location?.name ?? '').trim();

    if (tab) {
        parts.push(`${__('Tab')} ${tab}`);
    }

    if (table) {
        parts.push(table);
    }

    return parts.join(' · ') || attendance?.customer_identifier || __('Order');
};

const methodLabels = {
    cash: __('Cash'),
    credit_card: __('Credit Card'),
    debit_card: __('Debit Card'),
    pix: __('Pix'),
    other: __('Other'),
    table_credit: __('Table credit'),
};

const tenderPaymentMethods = computed(() =>
    (props.paymentMethods ?? []).filter((method) => method !== 'table_credit'),
);

const hasCoverOptions = computed(() => (props.coverChargeOptions ?? []).length > 0);
const savedCoverQuantities = props.registeredPayment?.cover_quantities ?? [];

const applyCover = ref(
    props.registeredPayment
        ? Boolean(props.registeredPayment.apply_cover)
        : (props.coverChargePerPerson > 0 || (props.coverChargeOptions ?? []).length > 0),
);
const applyServiceFee = ref(
    props.registeredPayment
        ? Boolean(props.registeredPayment.apply_service_fee)
        : props.serviceFeePercent > 0,
);

const form = useForm({
    scope: 'table',
    return_attendance_id: props.attendance.id,
    party_size: props.registeredPayment?.party_size ?? props.attendance.party_size ?? 1,
    cover_quantities: [],
    apply_cover: applyCover.value,
    apply_service_fee: applyServiceFee.value,
    methods: [],
});

const coverQuantities = ref(
    (props.coverChargeOptions ?? []).map((option) => {
        const saved = savedCoverQuantities.find((row) => String(row.id) === String(option.id));

        return {
            id: option.id,
            quantity: parseInt(saved?.quantity) || 0,
            hidden: false,
        };
    }),
);

const alreadyPaid = computed(() =>
    (activeRegisteredPayment.value?.items ?? []).reduce((sum, item) => sum + parseFloat(item.amount || 0), 0),
);

const itemsTotal = computed(() =>
    scopedAttendances.value.reduce((sum, attendance) => sum + attendanceItemsTotal(attendance), 0),
);

const coverQuantityFor = (optionId) => {
    const existing = coverQuantities.value.find((row) => String(row.id) === String(optionId));

    if (existing) {
        return existing;
    }

    const created = { id: optionId, quantity: 0, hidden: false };
    coverQuantities.value.push(created);

    return created;
};

const visibleCoverOptions = computed(() =>
    (props.coverChargeOptions ?? []).filter((option) => !coverQuantityFor(option.id).hidden),
);

const hiddenCoverOptions = computed(() =>
    (props.coverChargeOptions ?? []).filter((option) => coverQuantityFor(option.id).hidden),
);

const coverChargeTotal = computed(() => {
    if (!applyCover.value) {
        return 0;
    }

    if (hasCoverOptions.value) {
        return visibleCoverOptions.value.reduce((sum, option) => {
            const quantity = parseInt(coverQuantityFor(option.id)?.quantity) || 0;
            return sum + Number(option.amount ?? 0) * quantity;
        }, 0);
    }

    const size = parseInt(form.party_size) || 0;
    return size > 0 ? props.coverChargePerPerson * size : 0;
});

const coverPeopleCount = computed(() => {
    if (!applyCover.value) {
        return 0;
    }

    if (hasCoverOptions.value) {
        return coverQuantities.value.reduce((sum, row) => {
            if (row.hidden) {
                return sum;
            }

            return sum + (parseInt(row.quantity) || 0);
        }, 0);
    }

    return parseInt(form.party_size) || 0;
});

const serviceFeeTotal = computed(() => {
    if (!applyServiceFee.value) {
        return 0;
    }

    const subtotal = itemsTotal.value + coverChargeTotal.value;
    return Math.round(subtotal * (props.serviceFeePercent / 100) * 100) / 100;
});

const grandTotal = computed(() =>
    Math.round((itemsTotal.value + coverChargeTotal.value + serviceFeeTotal.value) * 100) / 100,
);

const remainingBeforeNew = computed(() =>
    Math.round(Math.max(grandTotal.value - alreadyPaid.value, 0) * 100) / 100,
);

const initialMethodAmount = remainingBeforeNew.value;

const localMethods = ref([{ type: 'pix', amount: initialMethodAmount.toFixed(2), notes: '' }]);

function addMethod() {
    const restValue = remainingBeforeNew.value - localMethods.value.reduce((sum, method) => sum + parseFloat(method.amount || 0), 0);
    localMethods.value.push({ type: 'pix', amount: Math.max(restValue, 0).toFixed(2), notes: '' });
}

function removeMethod(index) {
    localMethods.value.splice(index, 1);
}

function useTableCredit() {
    const available = Number(props.tableCreditBalance || 0);
    const amount = Math.min(available, remainingBeforeNew.value);

    if (amount <= 0.009) {
        return;
    }

    const existing = localMethods.value.find((method) => method.type === 'table_credit');

    if (existing) {
        existing.amount = amount.toFixed(2);
    } else {
        localMethods.value.unshift({ type: 'table_credit', amount: amount.toFixed(2), notes: '' });
    }

    const tenderMethods = localMethods.value.filter((method) => method.type !== 'table_credit');

    if (tenderMethods.length === 1) {
        tenderMethods[0].amount = Math.max(remainingBeforeNew.value - amount, 0).toFixed(2);
    }

    localMethods.value = localMethods.value.filter((method) => parseFloat(method.amount || 0) > 0.009);

    if (!localMethods.value.length) {
        localMethods.value = [{ type: 'table_credit', amount: amount.toFixed(2), notes: '' }];
    }
}

const methodsSum = computed(() =>
    localMethods.value.reduce((sum, method) => sum + parseFloat(method.amount || 0), 0),
);

const tenderedSum = computed(() =>
    localMethods.value
        .filter((method) => method.type !== 'table_credit')
        .reduce((sum, method) => sum + parseFloat(method.amount || 0), 0),
);

const creditUsedSum = computed(() =>
    localMethods.value
        .filter((method) => method.type === 'table_credit')
        .reduce((sum, method) => sum + parseFloat(method.amount || 0), 0),
);

const remainingAfterNew = computed(() =>
    Math.round((remainingBeforeNew.value - methodsSum.value) * 100) / 100,
);

const creditToIssue = computed(() => {
    if (!props.canIssueTableCredit) {
        return 0;
    }

    const remainingAfterCredit = Math.max(remainingBeforeNew.value - creditUsedSum.value, 0);

    return Math.round(Math.max(tenderedSum.value - remainingAfterCredit, 0) * 100) / 100;
});

const isPartial = computed(() => remainingAfterNew.value > 0.01);
const exceedsCredit = computed(() =>
    creditUsedSum.value - Number(props.tableCreditBalance || 0) > 0.01
    || creditUsedSum.value - remainingBeforeNew.value > 0.01,
);
const exceedsRemaining = computed(() =>
    remainingAfterNew.value < -0.01 && (!props.canIssueTableCredit || creditToIssue.value <= 0),
);
const canSubmit = computed(() =>
    methodsSum.value > 0.009
    && !exceedsRemaining.value
    && !exceedsCredit.value
    && !(paymentMode.value === 'tab' && isAttendanceSettled(selectedAttendance.value)),
);

const perPersonAmount = computed(() => {
    const size = coverPeopleCount.value;
    if (size <= 0) {
        return null;
    }

    return Math.round((grandTotal.value / size) * 100) / 100;
});

const itemCount = computed(() =>
    scopedAttendances.value.reduce(
        (sum, attendance) => sum + attendanceItems(attendance).reduce(
            (itemSum, item) => itemSum + (parseInt(item.quantity) || 0),
            0,
        ),
        0,
    ),
);

const scopedPendingQuantity = computed(() =>
    scopedAttendances.value.reduce(
        (sum, attendance) => sum + attendanceItems(attendance)
            .filter(itemIsPending)
            .reduce((quantity, item) => quantity + (parseInt(item.quantity) || 0), 0),
        0,
    ),
);

const hasPendingOrders = computed(() => scopedPendingQuantity.value > 0);

const isSelectedSettled = computed(() =>
    paymentMode.value === 'tab' && isAttendanceSettled(selectedAttendance.value),
);

const submitLabel = computed(() => {
    if (paymentMode.value === 'tab' && selectedTabCode.value) {
        return __('Close tab :tab', { tab: selectedTabCode.value });
    }

    return __('Confirm Payment');
});

const orderSummaryTitle = computed(() => {
    if (paymentMode.value === 'tab' && selectedTabCode.value) {
        return __('Tab :tab - Items', { tab: selectedTabCode.value });
    }

    return __('Order Summary');
});

const totalsTitle = computed(() => {
    if (paymentMode.value === 'tab' && selectedTabCode.value) {
        return __('Tab :tab totals', { tab: selectedTabCode.value });
    }

    return __('Totals');
});

const paymentMethodsTitle = computed(() => {
    if (paymentMode.value === 'tab' && selectedTabCode.value) {
        return __('Tab :tab payment', { tab: selectedTabCode.value });
    }

    return __('Payment Methods');
});

const headingLabel = computed(() => {
    const table = String(props.attendance?.service_location?.name ?? '').trim();
    if (table) {
        return table;
    }

    const tab = String(props.attendance?.tab?.code ?? props.attendance?.code ?? '').trim();
    if (tab) {
        return `${__('Tab')} ${tab}`;
    }

    return props.attendance.customer_identifier ?? props.attendance.channel ?? '';
});

const tabSummary = computed(() => {
    const sources = paymentMode.value === 'tab' ? scopedAttendances.value : billAttendances.value;
    const codes = [...new Set(sources
        .map((attendance) => tabCodeOf(attendance))
        .filter(Boolean))];

    if (!codes.length) {
        return '';
    }

    return `${__('Tab')} ${codes.join(', ')}`;
});

const orderSummaryLine = computed(() => {
    const parts = [];

    if (tabSummary.value) {
        parts.push(tabSummary.value);
    }

    const count = itemCount.value;
    parts.push(`${count} ${count === 1 ? __('item') : __('items')}`);
    parts.push(formatCurrency(itemsTotal.value));

    return parts.join(' · ');
});

const confirmMessage = computed(() => {
    if (isPartial.value) {
        return __('Register this partial payment of :amount? Remaining: :remaining. The attendance will stay open.', {
            amount: formatCurrency(methodsSum.value),
            remaining: formatCurrency(remainingAfterNew.value),
        });
    }

    let message = paymentMode.value === 'tab'
        ? __('Register payment of') + ' ' + formatCurrency(grandTotal.value) + ' ' + __('and close this tab?')
        : __('Register payment of') + ' ' + formatCurrency(grandTotal.value) + ' ' + __('and close this attendance?');

    if (creditToIssue.value > 0.01) {
        message += ' ' + __('The extra :amount will be table credit and can be used by anyone at this table.', {
            amount: formatCurrency(creditToIssue.value),
        });
    }

    if (creditUsedSum.value > 0.01) {
        message += ' ' + __('This uses :amount of table credit.', {
            amount: formatCurrency(creditUsedSum.value),
        });
    }

    return message;
});

function changeCoverQty(optionId, delta) {
    const row = coverQuantityFor(optionId);
    row.quantity = Math.max(0, (parseInt(row.quantity) || 0) + delta);
}

function changePartySize(delta) {
    form.party_size = Math.max(0, (parseInt(form.party_size) || 0) + delta);
}

function hideCoverOption(optionId) {
    const row = coverQuantityFor(optionId);
    row.quantity = 0;
    row.hidden = true;
}

function addCoverCategory() {
    const next = hiddenCoverOptions.value[0];
    if (!next) {
        return;
    }

    coverQuantityFor(next.id).hidden = false;
}

function hydrateFromSelected() {
    const source = paymentMode.value === 'tab' ? selectedAttendance.value : props.attendance;
    const saved = paymentMode.value === 'tab'
        ? registeredPaymentFor(source)
        : (props.registeredPayment ?? registeredPaymentFor(source));

    applyCover.value = saved
        ? Boolean(saved.apply_cover)
        : (props.coverChargePerPerson > 0 || (props.coverChargeOptions ?? []).length > 0);
    applyServiceFee.value = saved
        ? Boolean(saved.apply_service_fee)
        : props.serviceFeePercent > 0;

    form.party_size = saved?.party_size ?? source?.party_size ?? 1;
    form.scope = paymentMode.value === 'tab' ? 'tab' : 'table';
    form.return_attendance_id = props.attendance.id;

    const savedCover = saved?.cover_quantities ?? [];
    coverQuantities.value = (props.coverChargeOptions ?? []).map((option) => {
        const row = savedCover.find((item) => String(item.id) === String(option.id));

        return {
            id: option.id,
            quantity: parseInt(row?.quantity) || 0,
            hidden: false,
        };
    });
}

async function resetMethodsToRemaining() {
    await nextTick();
    localMethods.value = [{ type: 'pix', amount: remainingBeforeNew.value.toFixed(2), notes: '' }];
}

function selectTab(attendance) {
    if (!attendance?.id) {
        return;
    }

    selectedAttendanceId.value = attendance.id;
}

function setPaymentMode(mode) {
    paymentMode.value = mode;

    if (mode === 'tab' && isAttendanceSettled(selectedAttendance.value)) {
        const openTab = billAttendances.value.find((attendance) => !isAttendanceSettled(attendance));
        if (openTab) {
            selectedAttendanceId.value = openTab.id;
        }
    }
}

function reloadPaymentBoard() {
    router.reload({
        only: ['attendance', 'tableAttendances', 'totals', 'pendingItemsCount', 'pendingItemsQuantity', 'registeredPayment', 'registeredPayments', 'tableCreditBalance', 'canIssueTableCredit'],
        preserveScroll: true,
    });
}

function markItemReady(item) {
    if (!item?.id || !itemIsPending(item)) {
        return;
    }

    actingItemId.value = item.id;
    router.put(route('orders.items.ready', item.id), {}, {
        preserveScroll: true,
        onSuccess: reloadPaymentBoard,
        onFinish: () => { actingItemId.value = ''; },
    });
}

function confirmDeleteItem(item) {
    itemToDelete.value = item;
}

function deleteConfirmedItem() {
    const item = itemToDelete.value;
    itemToDelete.value = null;

    if (!item?.id) {
        return;
    }

    actingItemId.value = item.id;
    router.delete(route('orders.items.destroy', item.id), {
        preserveScroll: true,
        onSuccess: reloadPaymentBoard,
        onFinish: () => { actingItemId.value = ''; },
    });
}

function confirmPayment() {
    showConfirm.value = true;
}

function submitPayment() {
    form.apply_cover = applyCover.value;
    form.apply_service_fee = applyServiceFee.value;
    form.scope = paymentMode.value === 'tab' ? 'tab' : 'table';
    form.return_attendance_id = props.attendance.id;

    if (hasCoverOptions.value) {
        form.cover_quantities = coverQuantities.value.map((row) => ({
            id: row.id,
            quantity: row.hidden ? 0 : (parseInt(row.quantity) || 0),
        }));
        form.party_size = coverPeopleCount.value;
    }

    const targetId = paymentMode.value === 'tab'
        ? selectedAttendance.value?.id
        : props.attendance.id;

    form.methods = localMethods.value.map((method) => ({ ...method }));
    form.post(route('payment.store', targetId), {
        onSuccess: () => { showConfirm.value = false; },
        onError: () => { showConfirm.value = false; },
    });
}

function formatCurrency(value) {
    return Number(value ?? 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

watch([paymentMode, selectedAttendanceId], async () => {
    hydrateFromSelected();
    await resetMethodsToRemaining();
});
</script>

<template>
    <AppLayout :title="__('Payment')">
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('attendances.index')" class="text-sm font-medium text-primary hover:underline">
                    ← {{ __('Attendances') }}
                </Link>
                <h2 class="font-heading text-xl font-semibold text-ocean-deep dark:text-gray-100">
                    {{ __('Payment') }}{{ headingLabel ? ` - ${headingLabel}` : '' }}
                </h2>
            </div>
        </template>

        <div class="mx-auto max-w-3xl space-y-6 px-4 py-6 sm:px-6" data-payment-page>
            <div v-if="canPayByTab" class="flex justify-center" data-payment-mode>
                <div class="inline-flex rounded-full bg-slate-100 p-1 dark:bg-slate-800">
                    <button
                        type="button"
                        data-mode-table
                        class="rounded-full px-5 py-2 text-sm font-semibold transition"
                        :class="paymentMode === 'table'
                            ? 'bg-white text-ocean-deep shadow-sm dark:bg-slate-700 dark:text-gray-100'
                            : 'text-muted-foreground'"
                        @click="setPaymentMode('table')"
                    >
                        {{ __('Whole table') }}
                    </button>
                    <button
                        type="button"
                        data-mode-tab
                        class="rounded-full px-5 py-2 text-sm font-semibold transition"
                        :class="paymentMode === 'tab'
                            ? 'bg-white text-ocean-deep shadow-sm dark:bg-slate-700 dark:text-gray-100'
                            : 'text-muted-foreground'"
                        @click="setPaymentMode('tab')"
                    >
                        {{ __('By tab') }}
                    </button>
                </div>
            </div>

            <div v-if="paymentMode === 'tab' && canPayByTab" class="space-y-3" data-tab-list>
                <p class="text-center text-sm text-muted-foreground" data-tab-progress>
                    {{ __(':paid of :total paid', { paid: paidTabCount, total: billAttendances.length }) }}
                </p>
                <button
                    v-for="tabAttendance in billAttendances"
                    :key="tabAttendance.id"
                    type="button"
                    data-tab-card
                    class="w-full rounded-xl border bg-white px-4 py-3 text-left shadow-sm transition dark:bg-slate-900"
                    :class="selectedAttendance?.id === tabAttendance.id
                        ? 'border-primary border-t-4 ring-1 ring-primary'
                        : 'border-border'"
                    @click="selectTab(tabAttendance)"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-heading text-sm font-semibold text-ocean-deep dark:text-gray-100">
                                {{ __('Tab') }} {{ tabCodeOf(tabAttendance) || tabAttendance.customer_identifier }}
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                {{ attendanceItems(tabAttendance).reduce((sum, item) => sum + (parseInt(item.quantity) || 0), 0) }}
                                {{ attendanceItems(tabAttendance).reduce((sum, item) => sum + (parseInt(item.quantity) || 0), 0) === 1 ? __('item') : __('items') }}
                                · {{ formatCurrency(tabAttendance.items_total ?? attendanceItemsTotal(tabAttendance)) }}
                            </p>
                        </div>
                        <div class="text-right">
                            <p class="font-heading text-sm font-semibold text-ocean-deep dark:text-gray-100">
                                {{ formatCurrency(isAttendanceSettled(tabAttendance) ? (registeredPaymentFor(tabAttendance)?.paid_amount ?? tabAttendance.paid_amount) : (tabAttendance.items_total ?? attendanceItemsTotal(tabAttendance))) }}
                            </p>
                            <AppBadge
                                v-if="isAttendanceSettled(tabAttendance)"
                                class="mt-1"
                                :label="__('Paid')"
                                color="#64748b"
                            />
                            <p v-else-if="selectedAttendance?.id === tabAttendance.id" class="mt-1 text-xs font-semibold text-primary">
                                {{ __('Selected') }}
                            </p>
                        </div>
                    </div>
                </button>
            </div>

            <AppCard>
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="font-heading text-base font-semibold text-ocean-deep dark:text-gray-100">{{ orderSummaryTitle }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground" data-order-summary-line>{{ orderSummaryLine }}</p>
                    </div>
                    <button
                        type="button"
                        data-view-order
                        class="shrink-0 text-sm font-medium text-primary hover:underline"
                        @click="showOrderDetails = !showOrderDetails"
                    >
                        {{ showOrderDetails ? __('Hide order') : __('View order') }}
                    </button>
                </div>

                <div
                    v-if="hasPendingOrders"
                    data-pending-orders
                    class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                >
                    {{ __('There are pending orders. Open the order to decide if you can charge.') }}
                    <span class="font-semibold"> ({{ scopedPendingQuantity }})</span>
                </div>

                <div v-if="showOrderDetails" class="mt-4 space-y-3 border-t border-border pt-4" data-order-details data-status-board>
                    <article
                        v-for="openAttendance in orderBoardAttendances"
                        :key="openAttendance.id"
                        class="rounded-xl border border-border bg-slate-50 p-3"
                        data-status-summary
                    >
                        <div class="mb-2 flex items-start justify-between gap-2">
                            <p class="font-heading text-sm font-bold leading-tight text-ocean-deep">{{ attendanceHeading(openAttendance) }}</p>
                            <AppBadge :label="__('Open')" color="#22c55e" />
                        </div>
                        <p v-if="!attendanceItems(openAttendance).length" class="text-xs text-muted-foreground">
                            {{ __('No orders yet') }}
                        </p>
                        <div v-else class="space-y-3">
                            <section v-if="attendanceItems(openAttendance).filter(itemIsPending).length" data-undelivered-items>
                                <h3 class="mb-1 text-[11px] font-bold uppercase tracking-wide text-amber-700">{{ __('Not delivered') }}</h3>
                                <div class="divide-y divide-muted">
                                    <div
                                        v-for="item in attendanceItems(openAttendance).filter(itemIsPending)"
                                        :key="item.id"
                                        class="flex items-center justify-between gap-2 py-1.5"
                                        data-status-item
                                    >
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-medium text-ocean-deep">{{ item.quantity }}× {{ itemName(item) }}</p>
                                            <p class="text-xs text-muted-foreground">{{ formatCurrency((item.unit_price ?? 0) * (item.quantity ?? 0)) }}</p>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-2">
                                            <AppBadge
                                                v-if="item.preparation_status"
                                                :label="item.preparation_status.name"
                                                :color="item.preparation_status.color"
                                            />
                                            <button
                                                type="button"
                                                data-mark-ready
                                                class="rounded-md bg-emerald-600 px-2 py-1 text-[11px] font-semibold text-white disabled:opacity-50"
                                                :disabled="actingItemId === item.id"
                                                @click="markItemReady(item)"
                                            >
                                                {{ __('Ready') }}
                                            </button>
                                            <button
                                                type="button"
                                                data-delete-item
                                                class="rounded-md bg-red-600 px-2 py-1 text-[11px] font-semibold text-white disabled:opacity-50"
                                                :disabled="actingItemId === item.id"
                                                @click="confirmDeleteItem(item)"
                                            >
                                                {{ __('Delete') }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </section>
                            <section v-if="attendanceItems(openAttendance).filter((item) => !itemIsPending(item)).length" data-delivered-items>
                                <h3 class="mb-1 text-[11px] font-bold uppercase tracking-wide text-emerald-700">{{ __('Delivered') }}</h3>
                                <div class="divide-y divide-muted">
                                    <div
                                        v-for="item in attendanceItems(openAttendance).filter((item) => !itemIsPending(item))"
                                        :key="item.id"
                                        class="flex items-center justify-between gap-2 py-1.5"
                                        data-status-item
                                    >
                                        <div class="min-w-0">
                                            <p class="truncate text-sm text-muted-foreground line-through">{{ item.quantity }}× {{ itemName(item) }}</p>
                                            <p class="text-xs text-muted-foreground">{{ formatCurrency((item.unit_price ?? 0) * (item.quantity ?? 0)) }}</p>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-2">
                                            <AppBadge
                                                v-if="item.preparation_status"
                                                :label="item.preparation_status.name"
                                                :color="item.preparation_status.color"
                                            />
                                            <button
                                                type="button"
                                                data-delete-item
                                                class="rounded-md bg-red-600 px-2 py-1 text-[11px] font-semibold text-white disabled:opacity-50"
                                                :disabled="actingItemId === item.id"
                                                @click="confirmDeleteItem(item)"
                                            >
                                                {{ __('Delete') }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </article>
                </div>
            </AppCard>

            <AppCard>
                <div class="mb-4 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="font-heading text-base font-semibold text-ocean-deep dark:text-gray-100">{{ __('Cover / cover charge') }}</h2>
                        <p class="mt-0.5 text-xs text-muted-foreground">{{ __('Charged per person, separated by category') }}</p>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        data-cover-toggle
                        :aria-checked="applyCover"
                        :aria-label="__('Cover / cover charge')"
                        class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-2"
                        :class="applyCover ? 'bg-primary' : 'bg-gray-300 dark:bg-gray-600'"
                        @click="applyCover = !applyCover"
                    >
                        <span
                            class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
                            :class="applyCover ? 'translate-x-6' : 'translate-x-1'"
                        />
                    </button>
                </div>

                <div v-if="applyCover" data-cover-option-quantities>
                    <div class="hidden grid-cols-[minmax(0,1.2fr)_8rem_7rem_6rem_2rem] gap-2 px-1 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground sm:grid">
                        <span>{{ __('Category') }}</span>
                        <span class="text-center">{{ __('People') }}</span>
                        <span class="text-right">{{ __('Unit price') }}</span>
                        <span class="text-right">{{ __('Total') }}</span>
                        <span />
                    </div>

                    <div v-if="hasCoverOptions" class="mt-2 divide-y divide-border">
                        <div
                            v-for="option in visibleCoverOptions"
                            :key="option.id"
                            class="grid items-center gap-2 py-3 sm:grid-cols-[minmax(0,1.2fr)_8rem_7rem_6rem_2rem]"
                        >
                            <p class="text-sm font-medium text-ocean-deep dark:text-gray-100">{{ option.name }}</p>
                            <div class="flex items-center justify-center gap-2">
                                <button
                                    type="button"
                                    class="flex h-8 w-8 items-center justify-center rounded-full border border-primary text-lg font-semibold text-primary hover:bg-primary/10"
                                    @click="changeCoverQty(option.id, -1)"
                                >−</button>
                                <span class="w-6 text-center text-sm font-semibold">{{ coverQuantityFor(option.id).quantity || 0 }}</span>
                                <button
                                    type="button"
                                    class="flex h-8 w-8 items-center justify-center rounded-full border border-primary text-lg font-semibold text-primary hover:bg-primary/10"
                                    @click="changeCoverQty(option.id, 1)"
                                >+</button>
                            </div>
                            <p class="text-right text-sm text-muted-foreground">{{ formatCurrency(option.amount) }}</p>
                            <p class="text-right text-sm font-medium text-ocean-deep dark:text-gray-100">
                                {{ formatCurrency((coverQuantityFor(option.id).quantity || 0) * Number(option.amount ?? 0)) }}
                            </p>
                            <button
                                type="button"
                                class="justify-self-end text-muted-foreground hover:text-destructive"
                                :aria-label="__('Remove')"
                                @click="hideCoverOption(option.id)"
                            >
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div v-else class="mt-2 grid items-center gap-2 py-3 sm:grid-cols-[minmax(0,1.2fr)_8rem_7rem_6rem_2rem]">
                        <p class="text-sm font-medium text-ocean-deep dark:text-gray-100">{{ __('Cover charge') }}</p>
                        <div class="flex items-center justify-center gap-2">
                            <button
                                type="button"
                                class="flex h-8 w-8 items-center justify-center rounded-full border border-primary text-lg font-semibold text-primary hover:bg-primary/10"
                                @click="changePartySize(-1)"
                            >−</button>
                            <span class="w-6 text-center text-sm font-semibold">{{ form.party_size || 0 }}</span>
                            <button
                                type="button"
                                class="flex h-8 w-8 items-center justify-center rounded-full border border-primary text-lg font-semibold text-primary hover:bg-primary/10"
                                @click="changePartySize(1)"
                            >+</button>
                        </div>
                        <p class="text-right text-sm text-muted-foreground">{{ formatCurrency(coverChargePerPerson) }}</p>
                        <p class="text-right text-sm font-medium text-ocean-deep dark:text-gray-100">{{ formatCurrency(coverChargeTotal) }}</p>
                        <span />
                    </div>

                    <div class="mt-2 flex items-center justify-between">
                        <button
                            v-if="hasCoverOptions && hiddenCoverOptions.length"
                            type="button"
                            data-add-category
                            class="text-sm font-medium text-primary hover:underline"
                            @click="addCoverCategory"
                        >
                            + {{ __('Add category') }}
                        </button>
                        <span v-else />
                        <p class="text-sm text-muted-foreground">
                            {{ coverPeopleCount }} {{ __('people') }}
                            <span class="ml-3 font-semibold text-ocean-deep dark:text-gray-100">{{ formatCurrency(coverChargeTotal) }}</span>
                        </p>
                    </div>
                </div>
            </AppCard>

            <AppCard :title="totalsTitle">
                <div class="space-y-3">
                    <div class="flex justify-between text-sm">
                        <span class="text-muted-foreground">{{ __('Items total') }}</span>
                        <span>{{ formatCurrency(itemsTotal) }}</span>
                    </div>
                    <div class="flex justify-between text-sm">
                        <span class="text-muted-foreground">{{ __('Cover (:count people)', { count: coverPeopleCount }) }}</span>
                        <span>{{ formatCurrency(coverChargeTotal) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm">
                        <span class="text-muted-foreground">{{ __('Service fee (:percent%)', { percent: serviceFeePercent }) }}</span>
                        <div class="flex items-center gap-3">
                            <button
                                type="button"
                                role="switch"
                                data-service-fee-toggle
                                :aria-checked="applyServiceFee"
                                :aria-label="__('Service fee')"
                                class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-2"
                                :class="applyServiceFee ? 'bg-primary' : 'bg-gray-300 dark:bg-gray-600'"
                                @click="applyServiceFee = !applyServiceFee"
                            >
                                <span
                                    class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
                                    :class="applyServiceFee ? 'translate-x-6' : 'translate-x-1'"
                                />
                            </button>
                            <span>{{ formatCurrency(serviceFeeTotal) }}</span>
                        </div>
                    </div>
                    <div class="flex justify-between border-t border-border pt-3 font-heading text-base font-semibold">
                        <span class="text-ocean-deep dark:text-gray-100">{{ __('Grand Total') }}</span>
                        <span class="text-primary">{{ formatCurrency(grandTotal) }}</span>
                    </div>
                    <p v-if="perPersonAmount" class="text-right text-sm text-muted-foreground">
                        {{ __('Divided by :count people', { count: coverPeopleCount }) }} · {{ formatCurrency(perPersonAmount) }}
                    </p>
                </div>
            </AppCard>

            <AppCard :title="paymentMethodsTitle">
                <div
                    v-if="tableCreditBalance > 0.01"
                    data-table-credit
                    class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900"
                >
                    <p>
                        {{ __('Available table credit: :amount', { amount: formatCurrency(tableCreditBalance) }) }}
                    </p>
                    <button
                        v-if="!isSelectedSettled"
                        type="button"
                        data-use-table-credit
                        class="font-semibold text-emerald-800 hover:underline"
                        @click="useTableCredit"
                    >
                        {{ __('Use table credit') }}
                    </button>
                </div>
                <div
                    v-if="activeRegisteredPayment?.items?.length"
                    class="mb-4 space-y-2 rounded-md border border-border bg-muted/40 p-3"
                    data-registered-payments
                >
                    <p class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ __('Registered payments') }}</p>
                    <div
                        v-for="item in activeRegisteredPayment.items"
                        :key="item.id"
                        class="flex items-center justify-between text-sm"
                    >
                        <span class="text-ocean-deep dark:text-gray-100">{{ methodLabels[item.method] ?? item.method }}</span>
                        <span class="font-medium">{{ formatCurrency(item.amount) }}</span>
                    </div>
                    <p class="text-xs font-medium text-primary">{{ __('Partial payment registered') }} · {{ formatCurrency(alreadyPaid) }}</p>
                </div>

                <div v-if="isSelectedSettled" class="rounded-md border border-border bg-muted/40 p-3 text-sm text-muted-foreground">
                    {{ __('This tab is already paid.') }}
                </div>
                <div v-else class="space-y-3">
                    <div
                        v-for="(method, index) in localMethods"
                        :key="index"
                        class="grid gap-2 sm:grid-cols-[10rem_7rem_minmax(0,1fr)_2rem]"
                    >
                        <select
                            v-model="method.type"
                            :disabled="method.type === 'table_credit'"
                            class="rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary disabled:bg-muted"
                        >
                            <option v-if="method.type === 'table_credit'" value="table_credit">{{ methodLabels.table_credit }}</option>
                            <option v-for="available in tenderPaymentMethods" :key="available" :value="available">{{ methodLabels[available] ?? available }}</option>
                        </select>
                        <input
                            v-model="method.amount"
                            type="number"
                            min="0"
                            step="0.01"
                            placeholder="0.00"
                            class="rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
                        />
                        <input
                            v-model="method.notes"
                            type="text"
                            :placeholder="__('Observation (optional)')"
                            class="rounded-md border border-border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
                        />
                        <button
                            v-if="localMethods.length > 1"
                            type="button"
                            class="text-muted-foreground hover:text-destructive"
                            :aria-label="__('Remove')"
                            @click="removeMethod(index)"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>
                    </div>
                </div>

                <template v-if="!isSelectedSettled">
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                        <AppButton variant="ghost" size="sm" @click="addMethod">+ {{ __('Add method') }}</AppButton>
                        <div class="text-sm">
                            <span class="text-muted-foreground">{{ __('Sum') }}: </span>
                            <span class="font-semibold text-ocean-deep dark:text-gray-100">{{ formatCurrency(methodsSum) }}</span>
                            <span class="ml-3 text-muted-foreground">{{ __('Remaining') }}:</span>
                            <span
                                data-remaining
                                class="ml-1 font-semibold"
                                :class="remainingAfterNew > 0.01 ? 'text-destructive' : 'text-primary'"
                            >
                                {{ formatCurrency(Math.max(remainingAfterNew, 0)) }}
                            </span>
                        </div>
                    </div>

                    <p v-if="creditToIssue > 0.01" class="mt-2 text-xs font-medium text-primary" data-table-credit-issue>
                        {{ __(':amount will be registered as table credit.', { amount: formatCurrency(creditToIssue) }) }}
                    </p>

                    <p v-if="exceedsRemaining" class="mt-2 text-xs text-destructive">
                        {{ __('The sum of payment methods cannot exceed the remaining amount.') }}
                    </p>
                    <p v-if="exceedsCredit" class="mt-2 text-xs text-destructive">
                        {{ __('There is not enough table credit for this payment.') }}
                    </p>
                </template>

                <p v-if="form.errors.methods" class="mt-2 text-xs text-destructive">{{ __(form.errors.methods) }}</p>
                <p v-if="form.errors.attendance" class="mt-2 text-xs text-destructive">{{ __(form.errors.attendance) }}</p>
            </AppCard>

            <div class="flex justify-end gap-3">
                <Link :href="route('attendances.index')">
                    <AppButton variant="ghost">{{ __('Cancel') }}</AppButton>
                </Link>
                <AppButton
                    v-if="!isSelectedSettled"
                    data-close-tab
                    :disabled="!canSubmit || form.processing"
                    @click="confirmPayment"
                >
                    {{ submitLabel }}
                </AppButton>
            </div>
        </div>

        <AppConfirmModal
            :show="showConfirm"
            :title="__('Confirm Payment')"
            :message="confirmMessage"
            :confirm-label="__('Confirm')"
            :loading="form.processing"
            @confirm="submitPayment"
            @cancel="showConfirm = false"
        />
        <AppConfirmModal
            :show="Boolean(itemToDelete)"
            :title="__('Delete')"
            :message="__('Delete this item from the order?')"
            :confirm-label="__('Delete')"
            variant="destructive"
            @confirm="deleteConfirmedItem"
            @cancel="itemToDelete = null"
        />
    </AppLayout>
</template>
