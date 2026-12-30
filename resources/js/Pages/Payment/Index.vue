<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppBadge from '@/Components/AppBadge.vue';
import Modal from '@/Components/Modal.vue';
import { useForm, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useTranslate } from '@/Composables/useTranslate';
import { useCheckRole } from '@/Composables/useCheckRole';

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
    checkoutDiscountEnabled: {
        type: Boolean,
        default: false,
    },
    checkoutDiscountMaxAmount: {
        type: Number,
        default: null,
    },
    checkoutDiscountMaxPercent: {
        type: Number,
        default: null,
    },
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
    usesTabs: {
        type: Boolean,
        default: true,
    },
    locationLabel: {
        type: String,
        default: null,
    },
    fiscalNote: {
        type: Object,
        default: null,
    },
});

const __ = useTranslate();
const { hasRole } = useCheckRole();

const fiscalNoteEstadoTexto = {
    aguardando: 'Waiting',
    enviando: 'Sending',
    pendente: 'Pending',
    bloqueada: 'Blocked',
    bloqueada_provedor: 'Blocked by provider',
    recusada: 'Rejected',
    falhou: 'Failed',
};

const fiscalNoteLabel = computed(() => {
    const estado = props.fiscalNote?.estado;

    if (! estado) {
        return '';
    }

    return __(fiscalNoteEstadoTexto[estado] ?? estado, {}, 'FiscalNotes');
});

const showConfirm = ref(false);
const showOrderDetails = ref(false);
const showCoverEditor = ref(false);
const actingItemId = ref('');
const itemToDelete = ref(null);
const concurrencyBanner = ref('');
const scoreboardRef = ref(null);
const step1Ref = ref(null);
const showCompactStickyBar = ref(false);

const updateCompactStickyBar = () => {
    const scoreboardEl = scoreboardRef.value;

    if (!scoreboardEl) {
        showCompactStickyBar.value = false;
        return;
    }

    const pageHeader = document.querySelector('[data-page-header]');
    const headerBottom = pageHeader ? pageHeader.getBoundingClientRect().bottom : 80;
    const scoreboardBottom = scoreboardEl.getBoundingClientRect().bottom;

    if (!showCompactStickyBar.value && scoreboardBottom < headerBottom - 16) {
        showCompactStickyBar.value = true;
    } else if (showCompactStickyBar.value && scoreboardBottom > headerBottom + 48) {
        showCompactStickyBar.value = false;
    }
};

const scrollToStep1 = () => {
    const target = step1Ref.value;

    if (!target) {
        return;
    }

    const pageHeader = document.querySelector('[data-page-header]');
    const offset = (pageHeader ? pageHeader.getBoundingClientRect().bottom : 120) + 12;
    const top = window.scrollY + target.getBoundingClientRect().top - offset;

    window.scrollTo({ top: Math.max(top, 0), behavior: 'smooth' });
};

onMounted(() => {
    updateCompactStickyBar();
    window.addEventListener('scroll', updateCompactStickyBar, { passive: true });
    window.addEventListener('resize', updateCompactStickyBar, { passive: true });
});

onUnmounted(() => {
    window.removeEventListener('scroll', updateCompactStickyBar);
    window.removeEventListener('resize', updateCompactStickyBar);
});

const billAttendances = computed(() => {
    const listed = props.tableAttendances ?? [];

    return listed.length ? listed : [props.attendance];
});

const tabCodeOf = (attendance) => String(attendance?.tab?.code ?? attendance?.code ?? '').trim();

const tabDisplayName = (attendance) => {
    const code = tabCodeOf(attendance);

    if (code) {
        return `${__('Tab')} ${code}`;
    }

    return attendance?.customer_identifier || __('Tab');
};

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
        ?? (attendance.id === props.attendance?.id ? props.registeredPayment : null);
};

const openAttendances = computed(() =>
    billAttendances.value.filter((attendance) => !isAttendanceSettled(attendance)),
);

const paidAttendances = computed(() =>
    billAttendances.value.filter((attendance) => isAttendanceSettled(attendance)),
);

const orderedAttendances = computed(() => [
    ...openAttendances.value,
    ...paidAttendances.value,
]);

const attendanceItems = (attendance) =>
    (attendance?.orders ?? []).flatMap((order) => order.items ?? []);

const attendanceItemsCount = (attendance) =>
    attendanceItems(attendance).reduce((sum, item) => sum + (parseInt(item.quantity, 10) || 0), 0);

const itemLineTotal = (item) => {
    const modifiers = (item?.modifiers ?? []).reduce(
        (sum, modifier) => sum + Number(modifier.extra_price_snapshot ?? 0),
        0,
    );

    return (Number(item?.unit_price ?? 0) + modifiers) * (parseInt(item?.quantity, 10) || 0);
};

const attendanceItemsTotal = (attendance) =>
    Math.round(attendanceItems(attendance).reduce((sum, item) => sum + itemLineTotal(item), 0) * 100) / 100;

const itemIsPending = (item) => !item?.ready_at && !item?.preparation_status?.is_final;

const itemName = (item) => item?.product?.name ?? item?.combo?.name ?? __('Item');

const tableLocationName = computed(() =>
    String(props.attendance?.service_location?.name ?? '').trim(),
);

const accountTitle = computed(() => {
    if (tableLocationName.value) {
        return __('Bill for :table', { table: tableLocationName.value });
    }

    const first = billAttendances.value[0];
    const tab = tabCodeOf(first);

    if (tab) {
        return `${__('Payment')} · ${__('Tab')} ${tab}`;
    }

    return `${__('Payment')}${first?.customer_identifier ? ` · ${first.customer_identifier}` : ''}`;
});

const attendanceHeading = (attendance) => {
    const parts = [];
    const tab = tabCodeOf(attendance);
    const table = String(attendance?.service_location?.name ?? '').trim();

    if (tab) {
        parts.push(`${__('Tab')} ${tab}`);
    }

    if (table) {
        parts.push(table);
    }

    return parts.join(' · ') || attendance?.customer_identifier || __('Order');
};

const pricedCoverOptions = computed(() =>
    (props.coverChargeOptions ?? []).filter((option) => Number(option?.amount ?? 0) > 0),
);
const hasBaseCover = computed(() => Number(props.coverChargePerPerson ?? 0) > 0);
const hasCoverOptions = computed(() => pricedCoverOptions.value.length > 0);
const hasCoverFeature = computed(() => hasBaseCover.value || hasCoverOptions.value);

const applyCover = ref(hasCoverFeature.value);
const applyServiceFee = ref(Number(props.serviceFeePercent ?? 0) > 0);

const defaultPartySizeFor = (attendance) => {
    const parsed = parseInt(attendance?.party_size, 10);

    return Number.isFinite(parsed) && parsed > 0 ? parsed : 1;
};

const buildTabPartySizes = () => {
    const map = {};

    for (const attendance of billAttendances.value) {
        const saved = registeredPaymentFor(attendance);
        const savedSize = saved?.party_size;
        map[attendance.id] = savedSize !== undefined && savedSize !== null
            ? Math.max(parseInt(savedSize, 10) || 0, 0)
            : (hasBaseCover.value ? defaultPartySizeFor(attendance) : 0);
    }

    return map;
};

const buildTabCoverQuantities = () => {
    const map = {};

    for (const attendance of billAttendances.value) {
        const saved = registeredPaymentFor(attendance)?.cover_quantities ?? [];
        map[attendance.id] = pricedCoverOptions.value.map((option) => {
            const match = saved.find((row) => String(row.id) === String(option.id));

            return {
                id: option.id,
                quantity: Math.max(parseInt(match?.quantity, 10) || 0, 0),
            };
        });
    }

    return map;
};

const buildTabCoverAmountOverrides = (partySizesMap, coverQuantitiesMap) => {
    const map = {};

    for (const attendance of billAttendances.value) {
        const saved = registeredPaymentFor(attendance);

        if (!saved || !saved.apply_cover) {
            continue;
        }

        const size = hasBaseCover.value ? Math.max(parseInt(partySizesMap[attendance.id], 10) || 0, 0) : 0;
        const baseTotal = size > 0 ? Number(props.coverChargePerPerson || 0) * size : 0;
        let optionsTotal = 0;

        if (hasCoverOptions.value) {
            const rows = coverQuantitiesMap[attendance.id] ?? [];
            for (const option of pricedCoverOptions.value) {
                const match = rows.find((row) => String(row.id) === String(option.id));
                const qty = parseInt(match?.quantity, 10) || 0;
                if (qty > 0) {
                    optionsTotal += Number(option.amount ?? 0) * qty;
                }
            }
        }

        const computedDefault = Math.round((baseTotal + optionsTotal) * 100) / 100;
        const savedCover = Math.round(Number(saved.cover_charge_total ?? 0) * 100) / 100;

        if (Math.abs(savedCover - computedDefault) > 0.009) {
            map[attendance.id] = savedCover.toFixed(2);
        }
    }

    return map;
};

const tabPartySizes = ref(buildTabPartySizes());
const tabCoverQuantities = ref(buildTabCoverQuantities());
const tabCoverAmountOverrides = ref(buildTabCoverAmountOverrides(tabPartySizes.value, tabCoverQuantities.value));
const selectedTabIds = ref(openAttendances.value.map((attendance) => attendance.id));

watch(
    () => props.tableAttendances,
    () => {
        const nextSizes = buildTabPartySizes();
        for (const [id, value] of Object.entries(nextSizes)) {
            if (tabPartySizes.value[id] === undefined) {
                tabPartySizes.value[id] = value;
            }
        }

        const nextCover = buildTabCoverQuantities();
        for (const [id, rows] of Object.entries(nextCover)) {
            if (tabCoverQuantities.value[id] === undefined) {
                tabCoverQuantities.value[id] = rows;
            }
        }

        const nextOverrides = buildTabCoverAmountOverrides(nextSizes, nextCover);
        for (const [id, amount] of Object.entries(nextOverrides)) {
            if (tabCoverAmountOverrides.value[id] === undefined) {
                tabCoverAmountOverrides.value[id] = amount;
            }
        }

        selectedTabIds.value = openAttendances.value.map((attendance) => attendance.id);
    },
    { deep: true },
);

const isTabSelected = (attendanceId) => selectedTabIds.value.includes(attendanceId);

const toggleTabSelection = (attendance) => {
    if (!attendance?.id || isAttendanceSettled(attendance)) {
        return;
    }

    if (isTabSelected(attendance.id)) {
        selectedTabIds.value = selectedTabIds.value.filter((id) => id !== attendance.id);
    } else {
        selectedTabIds.value = [...selectedTabIds.value, attendance.id];
    }
};

const selectAllRemainingTabs = () => {
    selectedTabIds.value = openAttendances.value.map((attendance) => attendance.id);
};

const clearSelectedTabs = () => {
    selectedTabIds.value = [];
};

const selectedOpenAttendances = computed(() =>
    openAttendances.value.filter((attendance) => isTabSelected(attendance.id)),
);

const unselectedOpenAttendances = computed(() =>
    openAttendances.value.filter((attendance) => !isTabSelected(attendance.id)),
);

const coverRowForTab = (attendanceId, optionId) => {
    if (!tabCoverQuantities.value[attendanceId]) {
        tabCoverQuantities.value[attendanceId] = pricedCoverOptions.value.map((option) => ({
            id: option.id,
            quantity: 0,
        }));
    }

    let row = tabCoverQuantities.value[attendanceId].find((entry) => String(entry.id) === String(optionId));

    if (!row) {
        row = { id: optionId, quantity: 0 };
        tabCoverQuantities.value[attendanceId].push(row);
    }

    return row;
};

const changeTabPartySize = (attendanceId, delta) => {
    const current = parseInt(tabPartySizes.value[attendanceId], 10) || 0;
    tabPartySizes.value[attendanceId] = Math.max(0, current + delta);
    delete tabCoverAmountOverrides.value[attendanceId];
};

const changeTabCoverOptionQty = (attendanceId, optionId, delta) => {
    const row = coverRowForTab(attendanceId, optionId);
    row.quantity = Math.max(0, (parseInt(row.quantity, 10) || 0) + delta);
    delete tabCoverAmountOverrides.value[attendanceId];
};

const onTabCoverAmountInput = (attendanceId, value) => {
    tabCoverAmountOverrides.value[attendanceId] = value;
};

const resetTabCoverAmount = (attendanceId) => {
    delete tabCoverAmountOverrides.value[attendanceId];
};

const tabCoverDetails = (attendance) => {
    if (!applyCover.value) {
        return { people: 0, total: 0, defaultTotal: 0, isCustom: false };
    }

    const size = hasBaseCover.value ? Math.max(parseInt(tabPartySizes.value[attendance.id], 10) || 0, 0) : 0;
    const baseTotal = size > 0 ? Number(props.coverChargePerPerson || 0) * size : 0;

    let optionsPeople = 0;
    let optionsTotal = 0;

    if (hasCoverOptions.value) {
        for (const option of pricedCoverOptions.value) {
            const qty = parseInt(coverRowForTab(attendance.id, option.id)?.quantity, 10) || 0;
            if (qty > 0) {
                optionsPeople += qty;
                optionsTotal += Number(option.amount ?? 0) * qty;
            }
        }
    }

    const people = hasBaseCover.value ? (size + optionsPeople) : optionsPeople;
    const defaultTotal = Math.round((baseTotal + optionsTotal) * 100) / 100;
    const override = tabCoverAmountOverrides.value[attendance.id];

    if (override !== undefined) {
        const parsed = parseFloat(override);
        const total = Number.isFinite(parsed) && parsed >= 0
            ? Math.round(parsed * 100) / 100
            : 0;

        return {
            people,
            total,
            defaultTotal,
            isCustom: Math.abs(total - defaultTotal) > 0.009,
        };
    }

    return {
        people,
        total: defaultTotal,
        defaultTotal,
        isCustom: false,
    };
};

const tabCoverInputValue = (attendance) => {
    const override = tabCoverAmountOverrides.value[attendance.id];

    if (override !== undefined) {
        return override;
    }

    return tabCoverDetails(attendance).defaultTotal.toFixed(2);
};

const tabTotals = (attendance) => {
    const items = attendanceItemsTotal(attendance);
    const saved = registeredPaymentFor(attendance);

    if (isAttendanceSettled(attendance)) {
        const cover = Number(saved?.cover_charge_total ?? 0);
        const serviceFee = Number(saved?.service_fee_total ?? 0);
        const total = Number(saved?.grand_total ?? saved?.paid_amount ?? attendance?.paid_amount ?? items);

        return {
            items,
            cover,
            coverPeople: Number(saved?.party_size ?? 0),
            serviceFee,
            total: Math.round(total * 100) / 100,
            alreadyPaid: Number(saved?.paid_amount ?? total),
            remaining: 0,
        };
    }

    const coverInfo = tabCoverDetails(attendance);
    const serviceFee = applyServiceFee.value
        ? Math.round((items + coverInfo.total) * (Number(props.serviceFeePercent ?? 0) / 100) * 100) / 100
        : 0;
    const total = Math.round((items + coverInfo.total + serviceFee) * 100) / 100;
    const alreadyPaid = Math.round(Number(saved?.paid_amount ?? 0) * 100) / 100;
    const remaining = Math.round(Math.max(total - alreadyPaid, 0) * 100) / 100;

    return {
        items,
        cover: coverInfo.total,
        coverPeople: coverInfo.people,
        serviceFee,
        total,
        alreadyPaid,
        remaining,
    };
};

const ledgerTableCredit = computed(() => Math.round(Number(props.tableCreditBalance || 0) * 100) / 100);

const unselectedOpenPartialCredit = computed(() =>
    Math.round(
        unselectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).alreadyPaid, 0) * 100,
    ) / 100,
);

const tablePaidAmount = computed(() =>
    Math.round(
        (billAttendances.value.reduce((sum, attendance) => {
            if (isAttendanceSettled(attendance)) {
                return sum + tabTotals(attendance).total;
            }

            return sum + tabTotals(attendance).alreadyPaid;
        }, 0) + ledgerTableCredit.value) * 100,
    ) / 100,
);

const openTabsRemainingAmount = computed(() =>
    Math.round(
        Math.max(
            openAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).remaining, 0) - appliedDiscountAmount.value,
            0,
        ) * 100,
    ) / 100,
);

const tableRemainingAmount = computed(() =>
    Math.round(Math.max(openTabsRemainingAmount.value - ledgerTableCredit.value, 0) * 100) / 100,
);

const isPaymentInProgress = computed(() =>
    openAttendances.value.length > 0 && (paidAttendances.value.length > 0 || tablePaidAmount.value > 0.009),
);

const tableGrandTotal = computed(() =>
    Math.round(
        billAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).total, 0) * 100,
    ) / 100,
);

const tableNetGrandTotal = computed(() =>
    Math.round(Math.max(tableGrandTotal.value - appliedDiscountAmount.value, 0) * 100) / 100,
);

const scoreboardProgressPercent = computed(() => {
    if (tableNetGrandTotal.value <= 0) {
        return paidAttendances.value.length > 0 ? 100 : 0;
    }

    return Math.min(100, Math.max(0, Math.round((tablePaidAmount.value / tableNetGrandTotal.value) * 100)));
});

const selectedItemsCount = computed(() =>
    selectedOpenAttendances.value.reduce((sum, attendance) => sum + attendanceItemsCount(attendance), 0),
);

const selectedItemsTotal = computed(() =>
    Math.round(selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).items, 0) * 100) / 100,
);

const selectedCoverPeople = computed(() =>
    selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).coverPeople, 0),
);

const selectedCoverTotal = computed(() =>
    Math.round(selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).cover, 0) * 100) / 100,
);

const selectedServiceFeeTotal = computed(() =>
    Math.round(selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).serviceFee, 0) * 100) / 100,
);

const selectedAlreadyPaid = computed(() =>
    Math.round(selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).alreadyPaid, 0) * 100) / 100,
);

const selectedGrossTotal = computed(() =>
    Math.round(selectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).total, 0) * 100) / 100,
);

const initialSavedDiscount = () => {
    const total = openAttendances.value.reduce(
        (sum, attendance) => sum + Number(registeredPaymentFor(attendance)?.discount_amount ?? 0),
        0,
    );
    const reason = openAttendances.value
        .map((attendance) => registeredPaymentFor(attendance)?.discount_reason ?? '')
        .find((text) => String(text).trim() !== '') ?? '';

    return {
        amount: Math.round(total * 100) / 100,
        reason: String(reason),
    };
};

const savedDiscountInit = initialSavedDiscount();
const showDiscountEditor = ref(false);
const discountMode = ref('amount');
const discountInput = ref(savedDiscountInit.amount > 0.009 ? savedDiscountInit.amount.toFixed(2) : '');
const discountReason = ref(savedDiscountInit.reason);

const toggleDiscountEditor = () => {
    showDiscountEditor.value = !showDiscountEditor.value;
};

const clearDiscount = () => {
    discountInput.value = '';
    discountReason.value = '';
    discountMode.value = 'amount';
    showDiscountEditor.value = false;
};

const rawDiscountAmount = computed(() => {
    if (!props.checkoutDiscountEnabled || !selectedOpenAttendances.value.length) {
        return 0;
    }

    const parsed = parseFloat(discountInput.value);

    if (!Number.isFinite(parsed) || parsed <= 0) {
        return 0;
    }

    if (discountMode.value === 'percent') {
        return Math.round(selectedGrossTotal.value * (parsed / 100) * 100) / 100;
    }

    return Math.round(parsed * 100) / 100;
});

const maxAllowedDiscountAmount = computed(() => {
    let limit = selectedGrossTotal.value;

    if (props.checkoutDiscountMaxAmount !== null && props.checkoutDiscountMaxAmount !== undefined) {
        limit = Math.min(limit, Number(props.checkoutDiscountMaxAmount));
    }

    if (props.checkoutDiscountMaxPercent !== null && props.checkoutDiscountMaxPercent !== undefined) {
        const pctLimit = Math.round(selectedGrossTotal.value * (Number(props.checkoutDiscountMaxPercent) / 100) * 100) / 100;
        limit = Math.min(limit, pctLimit);
    }

    return Math.round(Math.max(limit, 0) * 100) / 100;
});

const discountLimitHint = computed(() => {
    const hasAmount = props.checkoutDiscountMaxAmount !== null && props.checkoutDiscountMaxAmount !== undefined;
    const hasPercent = props.checkoutDiscountMaxPercent !== null && props.checkoutDiscountMaxPercent !== undefined;

    if (hasAmount && hasPercent) {
        return __('Limit: up to :amount or :percent% (max :effective)', {
            amount: formatCurrency(props.checkoutDiscountMaxAmount),
            percent: props.checkoutDiscountMaxPercent,
            effective: formatCurrency(maxAllowedDiscountAmount.value),
        });
    }

    if (hasAmount) {
        return __('Limit: up to :amount', { amount: formatCurrency(maxAllowedDiscountAmount.value) });
    }

    if (hasPercent) {
        return __('Limit: up to :percent% (:amount)', {
            percent: props.checkoutDiscountMaxPercent,
            amount: formatCurrency(maxAllowedDiscountAmount.value),
        });
    }

    return '';
});

const discountExceedsLimit = computed(() =>
    props.checkoutDiscountEnabled
    && rawDiscountAmount.value > maxAllowedDiscountAmount.value + 0.01,
);

const discountMissingReason = computed(() =>
    props.checkoutDiscountEnabled
    && rawDiscountAmount.value > 0.009
    && !String(discountReason.value ?? '').trim(),
);

const discountLocked = computed(() =>
    selectedOpenAttendances.value.length > 0
    && selectedOpenAttendances.value.every((attendance) => Number(registeredPaymentFor(attendance)?.paid_amount ?? 0) > 0.009),
);

const lockedDiscountAmount = computed(() =>
    Math.round(
        selectedOpenAttendances.value.reduce(
            (sum, attendance) => sum + Number(registeredPaymentFor(attendance)?.discount_amount ?? 0),
            0,
        ) * 100,
    ) / 100,
);

const appliedDiscountAmount = computed(() => {
    if (discountLocked.value) {
        return lockedDiscountAmount.value;
    }

    if (!props.checkoutDiscountEnabled || rawDiscountAmount.value <= 0.009) {
        return 0;
    }

    return Math.round(Math.min(rawDiscountAmount.value, selectedGrossTotal.value) * 100) / 100;
});

const selectedPartialPaymentsCount = computed(() =>
    selectedOpenAttendances.value.reduce((count, attendance) => {
        const payment = registeredPaymentFor(attendance);
        const itemsCount = (payment?.items ?? []).length;

        if (itemsCount > 0) {
            return count + itemsCount;
        }

        return count + (tabTotals(attendance).alreadyPaid > 0.009 ? 1 : 0);
    }, 0),
);

const selectedTotalDeductions = computed(() =>
    Math.round((appliedDiscountAmount.value + selectedAlreadyPaid.value) * 100) / 100,
);

const chargeNow = computed(() =>
    Math.round(Math.max(selectedGrossTotal.value - appliedDiscountAmount.value - selectedAlreadyPaid.value, 0) * 100) / 100,
);

const priorSurplusOnSelected = computed(() =>
    Math.round(Math.max(selectedAlreadyPaid.value - Math.max(selectedGrossTotal.value - appliedDiscountAmount.value, 0), 0) * 100) / 100,
);

const unselectedRemainingAmount = computed(() =>
    Math.round(unselectedOpenAttendances.value.reduce((sum, attendance) => sum + tabTotals(attendance).remaining, 0) * 100) / 100,
);

const pendingItemsTotalQuantity = computed(() =>
    openAttendances.value.reduce(
        (sum, attendance) => sum + attendanceItems(attendance)
            .filter(itemIsPending)
            .reduce((qty, item) => qty + (parseInt(item.quantity, 10) || 0), 0),
        0,
    ),
);

const hasPendingOrders = computed(() => pendingItemsTotalQuantity.value > 0);

const methodButtons = computed(() => {
    const allowed = new Set(props.paymentMethods ?? ['pix', 'credit_card', 'debit_card', 'cash']);
    const ordered = [
        { type: 'pix', label: __('Pix') },
        { type: 'credit_card', label: __('Credit') },
        { type: 'debit_card', label: __('Debit') },
        { type: 'cash', label: __('Cash') },
    ];

    return ordered.filter((entry) => allowed.has(entry.type));
});

const methodLabels = {
    pix: __('Pix'),
    credit_card: __('Credit Card'),
    debit_card: __('Debit Card'),
    cash: __('Cash'),
    other: __('Other'),
    table_credit: __('Table credit'),
};

const shortMethodLabels = {
    pix: __('Pix'),
    credit_card: __('Credit'),
    debit_card: __('Debit'),
    cash: __('Cash'),
    other: __('Other'),
    table_credit: __('Table credit'),
};

const defaultPaymentRows = () => {
    if (chargeNow.value <= 0.009) {
        return [];
    }

    if (ledgerTableCredit.value > 0.01 && ledgerTableCredit.value >= openTabsRemainingAmount.value - 0.01) {
        return [{ id: nextMethodRowId++, type: 'table_credit', amount: chargeNow.value.toFixed(2) }];
    }

    return [];
};

let nextMethodRowId = 1;
const localMethods = ref(defaultPaymentRows());

const activeMethodTypes = computed(() => new Set(localMethods.value.map((row) => row.type)));

const methodsSum = computed(() =>
    Math.round(localMethods.value.reduce((sum, row) => sum + (parseFloat(row.amount) || 0), 0) * 100) / 100,
);

const creditUsedSum = computed(() =>
    Math.round(
        localMethods.value
            .filter((row) => row.type === 'table_credit')
            .reduce((sum, row) => sum + (parseFloat(row.amount) || 0), 0) * 100,
    ) / 100,
);

const availableTableCredit = computed(() =>
    Math.round((ledgerTableCredit.value + unselectedOpenPartialCredit.value) * 100) / 100,
);

const addPaymentMethod = (type) => {
    if (!selectedOpenAttendances.value.length) {
        return;
    }

    const remaining = Math.round(Math.max(chargeNow.value - methodsSum.value, 0) * 100) / 100;

    if (!localMethods.value.length) {
        localMethods.value = [{ id: nextMethodRowId++, type, amount: chargeNow.value.toFixed(2) }];
        return;
    }

    localMethods.value.push({
        id: nextMethodRowId++,
        type,
        amount: remaining.toFixed(2),
    });
};

const removePaymentMethod = (id) => {
    localMethods.value = localMethods.value.filter((row) => row.id !== id);
};

const useTableCredit = () => {
    const amount = Math.round(Math.min(availableTableCredit.value, chargeNow.value) * 100) / 100;

    if (amount <= 0.009) {
        return;
    }

    const existing = localMethods.value.find((row) => row.type === 'table_credit');

    if (existing) {
        existing.amount = amount.toFixed(2);
    } else {
        localMethods.value.unshift({ id: nextMethodRowId++, type: 'table_credit', amount: amount.toFixed(2) });
    }

    const tenderRows = localMethods.value.filter((row) => row.type !== 'table_credit');
    const leftover = Math.round(Math.max(chargeNow.value - amount, 0) * 100) / 100;

    if (tenderRows.length === 1) {
        if (leftover <= 0.009) {
            localMethods.value = localMethods.value.filter((row) => row.type === 'table_credit');
        } else {
            tenderRows[0].amount = leftover.toFixed(2);
        }
    }
};

watch(chargeNow, (newCharge, oldCharge) => {
    if (oldCharge === undefined || Math.abs(newCharge - oldCharge) <= 0.009) {
        return;
    }

    if (newCharge <= 0.009) {
        localMethods.value = [];
        return;
    }

    if (!localMethods.value.length) {
        return;
    }

    const creditRow = localMethods.value.find((row) => row.type === 'table_credit');
    const previousCredit = creditUsedSum.value;

    if (creditRow && (parseFloat(creditRow.amount) || 0) > newCharge) {
        creditRow.amount = newCharge.toFixed(2);
    }

    const tenderRows = localMethods.value.filter((row) => row.type !== 'table_credit');

    if (tenderRows.length !== 1) {
        return;
    }

    const currentTender = parseFloat(tenderRows[0].amount) || 0;
    const wasSynced = Math.abs((previousCredit + currentTender) - oldCharge) <= 0.01;

    if (wasSynced) {
        tenderRows[0].amount = Math.max(newCharge - creditUsedSum.value, 0).toFixed(2);
    }
});

const missingAmount = computed(() =>
    Math.round(Math.max(chargeNow.value - methodsSum.value, 0) * 100) / 100,
);

const isPartialPayment = computed(() =>
    selectedOpenAttendances.value.length > 0
    && chargeNow.value > 0.01
    && methodsSum.value > 0.009
    && missingAmount.value > 0.01,
);

const hasOtherOpenTabs = computed(() =>
    Boolean(props.canIssueTableCredit) && unselectedOpenAttendances.value.length > 0,
);

const hasPriorPaymentOnTable = computed(() =>
    paidAttendances.value.length > 0 || ledgerTableCredit.value > 0.01 || tablePaidAmount.value > 0.01,
);

const creditAlreadyCoversTable = computed(() =>
    ledgerTableCredit.value > 0.01 && ledgerTableCredit.value >= openTabsRemainingAmount.value - 0.01,
);

const newTenderSum = computed(() =>
    Math.round(Math.max(methodsSum.value - creditUsedSum.value, 0) * 100) / 100,
);

const ledgerCreditUsed = computed(() =>
    Math.round(Math.min(creditUsedSum.value, ledgerTableCredit.value) * 100) / 100,
);

const overpaymentChangeAmount = computed(() => {
    if (
        chargeNow.value <= 0.01
        || creditUsedSum.value - availableTableCredit.value > 0.01
        || creditUsedSum.value - chargeNow.value > 0.01
    ) {
        return 0;
    }

    return Math.round(Math.max(methodsSum.value - chargeNow.value, 0) * 100) / 100;
});

const willIssueTableCredit = computed(() =>
    !isPartialPayment.value && hasOtherOpenTabs.value && overpaymentChangeAmount.value > 0.01,
);

const creditAfterPayment = computed(() =>
    Math.round((ledgerTableCredit.value - ledgerCreditUsed.value + (willIssueTableCredit.value ? overpaymentChangeAmount.value : 0)) * 100) / 100,
);

const creditCapBlockReason = computed(() => {
    if (creditAlreadyCoversTable.value && newTenderSum.value > 0.009) {
        return 'already_covers';
    }

    if (
        hasPriorPaymentOnTable.value
        && willIssueTableCredit.value
        && creditAfterPayment.value > unselectedRemainingAmount.value + 0.01
    ) {
        return 'exceeds_remaining';
    }

    return '';
});

const willCloseTable = computed(() =>
    selectedOpenAttendances.value.length > 0
    && unselectedOpenAttendances.value.length === 0
    && !isPartialPayment.value,
);

const creditChangeOnTableClose = computed(() => {
    if (!willCloseTable.value || ledgerTableCredit.value <= 0.01) {
        return 0;
    }

    return Math.round(Math.max(ledgerTableCredit.value - ledgerCreditUsed.value, 0) * 100) / 100;
});

const totalChangeAmount = computed(() => {
    if (willIssueTableCredit.value) {
        return Math.round((overpaymentChangeAmount.value + priorSurplusOnSelected.value) * 100) / 100;
    }

    return Math.round((overpaymentChangeAmount.value + priorSurplusOnSelected.value + creditChangeOnTableClose.value) * 100) / 100;
});

const hasSurplus = computed(() => overpaymentChangeAmount.value > 0.01 || priorSurplusOnSelected.value > 0.01);
const surplusConfirmed = ref(false);

const amountBeingRegistered = computed(() => {
    if (isPartialPayment.value) {
        return methodsSum.value;
    }

    return chargeNow.value;
});

const remainingTableAfterPayment = computed(() => {
    if (willCloseTable.value) {
        return 0;
    }

    if (isPartialPayment.value) {
        const appliedNewCredit = Math.max(methodsSum.value - creditUsedSum.value, 0);

        return Math.round(Math.max(tableRemainingAmount.value - appliedNewCredit, 0) * 100) / 100;
    }

    return Math.round(Math.max(unselectedRemainingAmount.value - creditAfterPayment.value, 0) * 100) / 100;
});

const paymentStatus = computed(() => {
    if (!selectedOpenAttendances.value.length) {
        return 'none';
    }

    if (creditUsedSum.value - availableTableCredit.value > 0.01) {
        return 'credit_exceeded';
    }

    if (creditUsedSum.value - chargeNow.value > 0.01) {
        return 'credit_over_due';
    }

    if (creditCapBlockReason.value) {
        return 'credit_cap_blocked';
    }

    if (chargeNow.value <= 0.01) {
        return 'ok';
    }

    if (methodsSum.value <= 0.009) {
        return 'missing';
    }

    if (isPartialPayment.value) {
        return 'partial';
    }

    if (willIssueTableCredit.value) {
        return 'credit_surplus';
    }

    if (overpaymentChangeAmount.value > 0.01) {
        return 'change';
    }

    return 'ok';
});

const canSubmit = computed(() =>
    selectedOpenAttendances.value.length > 0
    && !discountExceedsLimit.value
    && !discountMissingReason.value
    && (
        paymentStatus.value === 'ok'
        || paymentStatus.value === 'partial'
        || paymentStatus.value === 'change'
        || paymentStatus.value === 'credit_surplus'
    ),
);

const formatCodeList = (codes) => {
    if (codes.length <= 1) {
        return codes[0] ?? '';
    }

    return `${codes.slice(0, -1).join(', ')} ${__('and')} ${codes[codes.length - 1]}`;
};

const selectedTabsSubtitle = computed(() => {
    if (!selectedOpenAttendances.value.length) {
        return '';
    }

    const codes = selectedOpenAttendances.value
        .map((attendance) => tabCodeOf(attendance))
        .filter(Boolean);

    if (codes.length === 1) {
        return `${__('Tab')} ${codes[0]}`;
    }

    if (codes.length > 1) {
        return `${__('Tabs')} ${formatCodeList(codes)}`;
    }

    return selectedOpenAttendances.value.map(tabDisplayName).join(', ');
});

const confirmContextSubtitle = computed(() => {
    const parts = [];

    if (tableLocationName.value) {
        parts.push(tableLocationName.value);
    }

    if (selectedTabsSubtitle.value) {
        parts.push(selectedTabsSubtitle.value);
    }

    return parts.join(' · ');
});

const unpaidTabDetailLine = (attendance) => {
    const totals = tabTotals(attendance);
    const count = attendanceItemsCount(attendance);
    const parts = [`${count} ${count === 1 ? __('item') : __('items')}`];

    if (totals.cover > 0.009) {
        parts.push(__('cover'));
    }

    if (totals.serviceFee > 0.009) {
        parts.push(__('service'));
    }

    if (totals.alreadyPaid > 0.009) {
        parts.push(__('paid :amount', { amount: formatCurrency(totals.alreadyPaid) }));
    }

    return parts.join(' · ');
};

const paidTabDetailLine = (attendance) => {
    const payment = registeredPaymentFor(attendance);
    const parts = [];

    const methods = [...new Set(
        (payment?.items ?? [])
            .map((item) => shortMethodLabels[item.method] ?? item.method)
            .filter(Boolean),
    )];

    if (methods.length) {
        parts.push(methods.join(' + '));
    }

    if (payment?.paid_at_time) {
        parts.push(payment.paid_at_time);
    }

    if (payment?.created_by_name) {
        parts.push(__('by :name', { name: payment.created_by_name }));
    }

    return parts.join(' · ');
};

const confirmMethodLines = computed(() =>
    localMethods.value
        .map((row) => ({
            id: row.id,
            type: row.type,
            label: methodLabels[row.type] ?? row.type,
            amount: Math.round((parseFloat(row.amount) || 0) * 100) / 100,
        }))
        .filter((line) => line.amount > 0.009),
);

const confirmModalProgressPercent = computed(() => {
    if (willCloseTable.value) {
        return 100;
    }

    if (tableNetGrandTotal.value <= 0) {
        return 0;
    }

    const paidAfter = tableNetGrandTotal.value - remainingTableAfterPayment.value;

    return Math.min(100, Math.max(0, Math.round((paidAfter / tableNetGrandTotal.value) * 100)));
});

const splitTranslatedTarget = (template, target) => {
    const [before = '', after = ''] = template.split(':target');

    return { before, target, after };
};

const confirmStatusBanner = computed(() => {
    const target = tableLocationName.value;

    if (!willCloseTable.value) {
        if (target) {
            return splitTranslatedTarget(
                __('The :target stays open until the rest is paid.'),
                target,
            );
        }

        return {
            before: __('This attendance stays open until the rest is paid.'),
            target: '',
            after: '',
        };
    }

    if (target) {
        return splitTranslatedTarget(
            __('Bill settled. :target will be closed and freed.'),
            target,
        );
    }

    return {
        before: __('Bill settled. This attendance will be closed.'),
        target: '',
        after: '',
    };
});

const form = useForm({
    attendance_ids: [],
    tab_party_sizes: {},
    tab_cover_quantities: {},
    tab_cover_amounts: {},
    discount_amount: 0,
    discount_reason: '',
    apply_cover: true,
    apply_service_fee: true,
    customer_document: null,
    methods: [],
});

const customerDocument = ref('');

function formatCustomerDocument(value) {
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

const openConfirmModal = () => {
    if (!canSubmit.value) {
        return;
    }

    concurrencyBanner.value = '';
    surplusConfirmed.value = false;
    showConfirm.value = true;
};

const closeConfirmModal = () => {
    surplusConfirmed.value = false;
    showConfirm.value = false;
};

const submitPayment = () => {
    if (!canSubmit.value || form.processing || (hasSurplus.value && !surplusConfirmed.value)) {
        return;
    }

    const ids = selectedOpenAttendances.value.map((attendance) => attendance.id);
    const partySizesPayload = {};
    const coverQuantitiesPayload = {};
    const coverAmountsPayload = {};

    for (const attendance of selectedOpenAttendances.value) {
        partySizesPayload[attendance.id] = hasBaseCover.value
            ? Math.max(parseInt(tabPartySizes.value[attendance.id], 10) || 0, 0)
            : 0;

        if (hasCoverOptions.value) {
            coverQuantitiesPayload[attendance.id] = pricedCoverOptions.value.map((option) => ({
                id: option.id,
                quantity: Math.max(parseInt(coverRowForTab(attendance.id, option.id)?.quantity, 10) || 0, 0),
            }));
        }

        if (applyCover.value && tabCoverAmountOverrides.value[attendance.id] !== undefined) {
            coverAmountsPayload[attendance.id] = tabCoverDetails(attendance).total;
        }
    }

    form.attendance_ids = ids;
    form.tab_party_sizes = partySizesPayload;
    form.tab_cover_quantities = coverQuantitiesPayload;
    form.tab_cover_amounts = coverAmountsPayload;
    form.discount_amount = appliedDiscountAmount.value;
    form.discount_reason = appliedDiscountAmount.value > 0.009 ? String(discountReason.value ?? '').trim() : '';
    form.apply_cover = applyCover.value;
    form.apply_service_fee = applyServiceFee.value;
    form.customer_document = customerDocument.value.replace(/\D/g, '') || null;
    form.methods = localMethods.value
        .map((row) => ({
            type: row.type,
            amount: Math.round((parseFloat(row.amount) || 0) * 100) / 100,
            notes: '',
        }))
        .filter((row) => row.amount > 0.009);

    const targetId = selectedOpenAttendances.value[0]?.id ?? props.attendance.id;

    form.post(route('payment.store', targetId), {
        preserveScroll: false,
        onSuccess: () => {
            showConfirm.value = false;
            surplusConfirmed.value = false;
            const syncedDiscount = initialSavedDiscount();
            discountMode.value = 'amount';
            discountInput.value = syncedDiscount.amount > 0.009 ? syncedDiscount.amount.toFixed(2) : '';
            discountReason.value = syncedDiscount.reason;
            showDiscountEditor.value = false;
            customerDocument.value = '';
            form.customer_document = null;
            localMethods.value = defaultPaymentRows();
        },
        onError: (errors) => {
            showConfirm.value = false;

            if (errors.concurrency_tab) {
                concurrencyBanner.value = __('Tab :tab was already paid by :user at :time', {
                    tab: errors.concurrency_tab,
                    user: errors.concurrency_user || '',
                    time: errors.concurrency_time || '',
                });
                reloadPaymentBoard();
            } else if (errors.attendance) {
                concurrencyBanner.value = errors.attendance;
                reloadPaymentBoard();
            }
        },
    });
};

const reloadPaymentBoard = () => {
    router.reload({
        only: [
            'attendance',
            'tableAttendances',
            'totals',
            'pendingItemsCount',
            'pendingItemsQuantity',
            'registeredPayment',
            'registeredPayments',
            'tableCreditBalance',
            'canIssueTableCredit',
        ],
        preserveScroll: true,
    });
};

const markItemReady = (item) => {
    if (!item?.id || !itemIsPending(item)) {
        return;
    }

    actingItemId.value = item.id;
    router.put(route('orders.items.ready', item.id), {}, {
        preserveScroll: true,
        onSuccess: reloadPaymentBoard,
        onFinish: () => { actingItemId.value = ''; },
    });
};

const confirmDeleteItem = (item) => {
    itemToDelete.value = item;
};

const deleteConfirmedItem = () => {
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
};

function formatCurrency(value) {
    return Number(value ?? 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}
</script>

<template>
    <AppLayout :title="accountTitle">
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <Link
                        :href="route('attendances.index')"
                        class="inline-flex min-h-[44px] items-center text-sm font-medium text-primary hover:underline"
                    >
                        ← {{ __('Attendances') }}
                    </Link>
                    <h2 class="font-heading text-xl font-bold text-[#263445] dark:text-gray-100" data-payment-title>
                        {{ accountTitle }}
                    </h2>
                    <span
                        v-if="fiscalNote && attendance?.status === 'closed'"
                        data-fiscal-note-seal
                        class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-slate-700 dark:text-slate-100"
                    >
                        {{ __('NFC-e', {}, 'FiscalNotes') }}: {{ fiscalNoteLabel }}
                        <template v-if="fiscalNote.mensagem">
                            — {{ __(fiscalNote.mensagem, {}, 'FiscalNotes') }}
                        </template>
                    </span>
                </div>
                <button
                    type="button"
                    data-view-order
                    class="inline-flex min-h-[44px] items-center rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-[#263445] shadow-xs transition hover:bg-slate-50 touch-manipulation dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100"
                    @click="showOrderDetails = true"
                >
                    {{ __('View order') }}
                </button>
            </div>

            <Transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="opacity-0 -translate-y-1"
                enter-to-class="opacity-100 translate-y-0"
                leave-active-class="transition duration-150 ease-in"
                leave-from-class="opacity-100 translate-y-0"
                leave-to-class="opacity-0 -translate-y-1"
            >
                <div
                    v-if="showCompactStickyBar"
                    data-sticky-payment-bar
                    class="mx-auto mt-3 max-w-xl rounded-xl bg-[#263445] px-3.5 py-2.5 text-white shadow-sm font-heading"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <div>
                                <p class="text-[10px] font-medium uppercase tracking-wide text-slate-300">
                                    {{ __('Remaining to pay') }}
                                </p>
                                <p class="text-base font-bold leading-tight tabular-nums" data-sticky-remaining>
                                    {{ formatCurrency(tableRemainingAmount) }}
                                </p>
                            </div>
                            <div class="hidden h-1.5 w-14 overflow-hidden rounded-full bg-white/15 sm:block" aria-hidden="true">
                                <div
                                    class="h-full rounded-full bg-emerald-400 transition-all duration-300"
                                    :style="{ width: `${scoreboardProgressPercent}%` }"
                                />
                            </div>
                        </div>

                        <button
                            type="button"
                            data-sticky-selected-tabs
                            class="flex min-w-0 max-w-full items-center gap-1.5 rounded-lg bg-white/10 px-2.5 py-1.5 text-left transition hover:bg-white/15 touch-manipulation"
                            @click="scrollToStep1"
                        >
                            <template v-if="selectedOpenAttendances.length">
                                <span class="flex flex-wrap items-center gap-1">
                                    <span
                                        v-for="tab in selectedOpenAttendances"
                                        :key="tab.id"
                                        data-sticky-tab-chip
                                        class="inline-flex items-center rounded-md bg-white/15 px-1.5 py-0.5 text-[11px] font-bold leading-none text-white"
                                    >
                                        {{ tabDisplayName(tab) }}
                                    </span>
                                </span>
                                <span class="shrink-0 pl-1 text-xs font-bold tabular-nums text-emerald-300" data-sticky-charge-now>
                                    {{ formatCurrency(chargeNow) }}
                                </span>
                            </template>
                            <span v-else class="text-xs font-semibold text-amber-300">
                                {{ __('No tab selected') }}
                            </span>
                        </button>
                    </div>
                </div>
            </Transition>
        </template>

        <div
            class="-mx-4 -mt-6 min-h-[calc(100vh-8rem)] bg-[#EEF0F2] px-4 py-5 font-heading sm:-mx-6 sm:px-6 dark:bg-slate-950"
            data-payment-page
        >
            <div class="mx-auto max-w-xl space-y-4">
                <!-- Concurrency conflict alert -->
                <div
                    v-if="concurrencyBanner"
                    data-concurrency-error
                    class="flex items-start gap-3 rounded-[16px] border border-amber-300 bg-amber-50 px-4 py-3.5 text-sm text-amber-950 shadow-xs"
                >
                    <svg class="mt-0.5 h-5 w-5 shrink-0 text-amber-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="9" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01" />
                    </svg>
                    <p class="font-medium">{{ concurrencyBanner }}</p>
                </div>

                <!-- 2. Payment in progress notice -->
                <div
                    v-if="isPaymentInProgress"
                    data-payment-in-progress
                    class="flex items-start gap-3 rounded-[16px] border border-blue-200 bg-blue-50/95 px-4 py-3.5 text-blue-950 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100"
                >
                    <div class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900 dark:text-blue-200">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                        </svg>
                    </div>
                    <div class="min-w-0">
                        <p class="text-sm font-bold text-blue-900 dark:text-blue-100">
                            {{ __('This payment has already started') }}
                        </p>
                        <p class="mt-0.5 text-xs leading-relaxed text-blue-800/90 dark:text-blue-200/90">
                            <template v-if="paidAttendances.length > 0">
                                {{ paidAttendances.length === 1
                                    ? __('1 tab has already been paid. Continue from here: just charge the white ones.')
                                    : __(':count tabs have already been paid. Continue from here: just charge the white ones.', { count: paidAttendances.length }) }}
                            </template>
                            <template v-else>
                                {{ __('A partial payment of :amount is already registered. Continue from here to settle the rest.', { amount: formatCurrency(tablePaidAmount) }) }}
                            </template>
                        </p>
                    </div>
                </div>

                <!-- 3. Table scoreboard -->
                <section
                    ref="scoreboardRef"
                    data-table-scoreboard
                    class="rounded-[16px] bg-[#263445] p-5 text-white shadow-sm"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-xs font-medium text-slate-300">{{ __('Remaining to pay') }}</p>
                            <p class="mt-1 text-3xl font-bold leading-none tabular-nums" data-scoreboard-remaining>
                                {{ formatCurrency(tableRemainingAmount) }}
                            </p>
                        </div>
                        <div class="text-right">
                            <p class="text-xs font-medium text-slate-300">
                                {{ locationLabel && !['mesa', 'mesas', 'table', 'tables'].includes(String(locationLabel).toLowerCase())
                                    ? `${__('Total')} (${locationLabel})`
                                    : __('Table total') }}
                            </p>
                            <p class="mt-1 text-lg font-bold leading-none tabular-nums" data-scoreboard-total>
                                {{ formatCurrency(tableGrandTotal) }}
                            </p>
                        </div>
                    </div>

                    <div
                        data-scoreboard-progress
                        class="mt-4 h-2.5 w-full overflow-hidden rounded-full bg-white/15"
                    >
                        <div
                            class="h-full rounded-full bg-emerald-400 transition-all duration-300"
                            :style="{ width: `${scoreboardProgressPercent}%` }"
                        />
                    </div>

                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-300">
                        <span>
                            {{ __('Already paid') }}:
                            <strong class="font-semibold tabular-nums text-white" data-scoreboard-paid>
                                {{ formatCurrency(tablePaidAmount) }}
                            </strong>
                        </span>
                        <span
                            v-if="ledgerTableCredit > 0.01"
                            data-scoreboard-credit
                            class="inline-flex items-center rounded-md bg-emerald-500/20 px-2 py-0.5 text-[11px] font-bold text-emerald-200"
                        >
                            {{ __('Table credit') }}: {{ formatCurrency(ledgerTableCredit) }}
                        </span>
                        <span class="font-medium" data-scoreboard-count>
                            <strong class="font-semibold text-white">{{ paidAttendances.length }}</strong>
                            {{ __('of') }}
                            <strong class="font-semibold text-white">{{ billAttendances.length }}</strong>
                            <template v-if="usesTabs">
                                {{ billAttendances.length === 1 ? __('tab paid') : __('tabs paid') }}
                            </template>
                            <template v-else>
                                {{ billAttendances.length === 1 ? __('attendance paid') : __('attendances paid') }}
                            </template>
                        </span>
                    </div>
                </section>

                <!-- 4. Step 1: Select tabs to pay -->
                <section
                    ref="step1Ref"
                    data-step-1
                    class="rounded-[16px] border border-slate-200/80 bg-white p-5 shadow-xs dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="flex items-start gap-3">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#263445] text-xs font-bold text-white">
                            1
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-bold leading-tight text-[#263445] dark:text-gray-100">
                                {{ __('What are you paying now?') }}
                            </h3>
                            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                                {{ usesTabs
                                    ? __('Check the tabs. To pay everything, use the button below.')
                                    : __('Review the consumption below before confirming payment.') }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 space-y-2.5" data-tab-list>
                        <template v-for="tabAttendance in orderedAttendances" :key="tabAttendance.id">
                            <!-- Unpaid tab (selectable) -->
                            <button
                                v-if="!isAttendanceSettled(tabAttendance)"
                                type="button"
                                data-tab-row
                                data-tab-status="unpaid"
                                :data-tab-selected="isTabSelected(tabAttendance.id) ? 'true' : 'false'"
                                class="flex min-h-[64px] w-full items-center justify-between gap-3 rounded-xl px-4 py-3 text-left transition touch-manipulation"
                                :class="isTabSelected(tabAttendance.id)
                                    ? 'border-2 border-[#263445] bg-white shadow-xs dark:border-slate-300 dark:bg-slate-800'
                                    : 'border border-slate-200 bg-white hover:border-slate-300 dark:border-slate-700 dark:bg-slate-900'"
                                @click="toggleTabSelection(tabAttendance)"
                            >
                                <div class="flex min-w-0 items-center gap-3">
                                    <span
                                        class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg transition"
                                        :class="isTabSelected(tabAttendance.id)
                                            ? 'bg-[#263445] text-white'
                                            : 'border-2 border-slate-300 bg-white dark:border-slate-600 dark:bg-slate-800'"
                                        aria-hidden="true"
                                    >
                                        <svg
                                            v-if="isTabSelected(tabAttendance.id)"
                                            class="h-4 w-4"
                                            fill="none"
                                            viewBox="0 0 24 24"
                                            stroke="currentColor"
                                            stroke-width="3"
                                        >
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                        </svg>
                                    </span>
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-bold text-[#263445] dark:text-gray-100">
                                            {{ tabDisplayName(tabAttendance) }}
                                        </p>
                                        <p class="mt-0.5 truncate text-xs text-slate-500 dark:text-slate-400">
                                            {{ unpaidTabDetailLine(tabAttendance) }}
                                        </p>
                                    </div>
                                </div>
                                <span class="shrink-0 text-base font-bold tabular-nums text-[#263445] dark:text-gray-100" data-tab-row-amount>
                                    {{ formatCurrency(tabTotals(tabAttendance).remaining) }}
                                </span>
                            </button>

                            <!-- Paid tab (read-only green card) -->
                            <div
                                v-else
                                data-tab-row
                                data-tab-status="paid"
                                class="flex min-h-[64px] w-full items-center justify-between gap-3 rounded-xl border border-emerald-200/80 bg-[#ECFDF3] px-4 py-3 dark:border-emerald-800 dark:bg-emerald-950/40"
                            >
                                <div class="flex min-w-0 items-center gap-3">
                                    <span
                                        class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900 dark:text-emerald-300"
                                        aria-hidden="true"
                                    >
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                        </svg>
                                    </span>
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-bold text-emerald-900 dark:text-emerald-200">
                                            {{ tabDisplayName(tabAttendance) }} · {{ __('PAID') }}
                                        </p>
                                        <p
                                            v-if="paidTabDetailLine(tabAttendance)"
                                            class="mt-0.5 truncate text-xs text-emerald-800/80 dark:text-emerald-300/80"
                                        >
                                            {{ paidTabDetailLine(tabAttendance) }}
                                        </p>
                                    </div>
                                </div>
                                <span class="shrink-0 text-base font-bold tabular-nums text-emerald-900 dark:text-emerald-200" data-tab-row-amount>
                                    {{ formatCurrency(tabTotals(tabAttendance).total) }}
                                </span>
                            </div>
                        </template>
                    </div>

                    <div v-if="openAttendances.length" class="mt-3.5 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-select-all-tabs
                            class="inline-flex min-h-[44px] items-center justify-center rounded-xl border-2 border-[#263445] bg-white px-4 text-xs font-bold text-[#263445] transition hover:bg-slate-50 touch-manipulation dark:border-slate-300 dark:bg-slate-800 dark:text-gray-100"
                            @click="selectAllRemainingTabs"
                        >
                            {{ __('Check all remaining') }}
                        </button>
                        <button
                            type="button"
                            data-clear-selected-tabs
                            class="inline-flex min-h-[44px] items-center justify-center rounded-xl border border-slate-200 bg-white px-4 text-xs font-semibold text-slate-600 transition hover:bg-slate-50 touch-manipulation dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300"
                            @click="clearSelectedTabs"
                        >
                            {{ __('Uncheck') }}
                        </button>
                    </div>

                    <div
                        v-if="hasPendingOrders"
                        data-pending-orders
                        class="mt-3.5 flex items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900"
                    >
                        <div class="flex items-center gap-2">
                            <svg class="h-4 w-4 shrink-0 text-amber-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="9" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01" />
                            </svg>
                            <span>{{ __('This table has undelivered orders. Check before charging.') }}</span>
                        </div>
                        <button
                            type="button"
                            class="shrink-0 font-bold text-amber-900 underline hover:text-amber-950"
                            @click="showOrderDetails = true"
                        >
                            {{ __('View') }}
                        </button>
                    </div>
                </section>

                <!-- 5. Step 2: Review amount -->
                <section
                    data-step-2
                    class="rounded-[16px] border border-slate-200/80 bg-white p-5 shadow-xs dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="flex items-start gap-3">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#263445] text-xs font-bold text-white">
                            2
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-bold leading-tight text-[#263445] dark:text-gray-100">
                                {{ __('Review the amount') }}
                            </h3>
                            <p v-if="selectedTabsSubtitle" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                                {{ selectedTabsSubtitle }}
                            </p>
                        </div>
                    </div>

                    <div
                        v-if="!selectedOpenAttendances.length"
                        data-no-tabs-selected
                        class="mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-4 text-center text-sm font-medium text-slate-500 dark:border-slate-700 dark:bg-slate-800/50 dark:text-slate-400"
                    >
                        {{ __('Check at least one tab') }}
                    </div>

                    <div v-else class="mt-4 space-y-4 text-sm">
                        <div
                            class="grid gap-3"
                            :class="selectedTotalDeductions > 0.009 ? 'grid-cols-2 items-start' : 'grid-cols-1'"
                        >
                            <!-- Left: Consumption -->
                            <div
                                data-consumption-card
                                class="rounded-2xl bg-slate-50/90 p-4 dark:bg-slate-800/60"
                            >
                                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                    {{ __('CONSUMPTION') }}
                                </p>

                                <div class="mt-3 divide-y divide-slate-200/70 dark:divide-slate-700/70">
                                    <div class="pb-2.5">
                                        <p class="text-xs text-slate-600 dark:text-slate-300">
                                            {{ __('Items (:count)', { count: selectedItemsCount }) }}
                                        </p>
                                        <p class="mt-0.5 text-sm font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                            {{ formatCurrency(selectedItemsTotal) }}
                                        </p>
                                    </div>

                                    <div v-if="hasCoverFeature" class="py-2.5">
                                        <p class="text-xs text-slate-600 dark:text-slate-300">
                                            {{ selectedCoverPeople === 1
                                                ? __('Cover · 1 person')
                                                : __('Cover · :count people', { count: selectedCoverPeople }) }}
                                        </p>
                                        <p class="mt-0.5 text-sm font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                            {{ formatCurrency(selectedCoverTotal) }}
                                        </p>
                                    </div>

                                    <div v-if="Number(serviceFeePercent ?? 0) > 0" class="py-2.5">
                                        <div class="flex items-center gap-2">
                                            <span class="text-xs text-slate-600 dark:text-slate-300">
                                                {{ __('Service :percent%', { percent: serviceFeePercent }) }}
                                            </span>
                                            <button
                                                type="button"
                                                role="switch"
                                                data-service-fee-toggle
                                                :aria-checked="applyServiceFee"
                                                :aria-label="__('Service fee')"
                                                class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-[#067647] focus:ring-offset-2"
                                                :class="applyServiceFee ? 'bg-[#067647]' : 'bg-slate-300 dark:bg-slate-600'"
                                                @click="applyServiceFee = !applyServiceFee"
                                            >
                                                <span
                                                    class="inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform"
                                                    :class="applyServiceFee ? 'translate-x-[18px]' : 'translate-x-1'"
                                                />
                                            </button>
                                        </div>
                                        <p class="mt-0.5 text-sm font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                            {{ formatCurrency(selectedServiceFeeTotal) }}
                                        </p>
                                    </div>

                                    <div class="pt-2.5">
                                        <p class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                                            {{ __('Total') }}
                                        </p>
                                        <p class="mt-0.5 text-lg font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                            {{ formatCurrency(selectedGrossTotal) }}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Right: Deductions (shown when discount or partial payments exist) -->
                            <div
                                v-if="selectedTotalDeductions > 0.009"
                                data-deductions-card
                                class="rounded-2xl border border-dashed border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900/50"
                            >
                                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                    {{ __('DEDUCTIONS') }}
                                </p>

                                <div class="mt-3 divide-y divide-slate-200/70 dark:divide-slate-700/70">
                                    <div v-if="appliedDiscountAmount > 0.009" class="pb-2.5" data-discount-summary-line>
                                        <p class="text-xs leading-snug text-slate-600 dark:text-slate-300">
                                            {{ __('Discount') }}<template v-if="discountReason.trim()"> · {{ discountReason.trim() }}</template>
                                        </p>
                                        <p class="mt-1 text-sm font-semibold tabular-nums text-[#263445] dark:text-gray-100">
                                            − {{ formatCurrency(appliedDiscountAmount) }}
                                        </p>
                                    </div>

                                    <div v-if="selectedAlreadyPaid > 0.009" class="py-2.5" :class="appliedDiscountAmount <= 0.009 ? 'pt-0' : ''">
                                        <p class="text-xs leading-snug text-slate-600 dark:text-slate-300">
                                            {{ selectedPartialPaymentsCount === 1
                                                ? __('Already paid (1 partial)')
                                                : selectedPartialPaymentsCount > 1
                                                    ? __('Already paid (:count partials)', { count: selectedPartialPaymentsCount })
                                                    : __('Already paid') }}
                                        </p>
                                        <p class="mt-1 text-sm font-semibold tabular-nums text-[#263445] dark:text-gray-100">
                                            − {{ formatCurrency(selectedAlreadyPaid) }}
                                        </p>
                                    </div>

                                    <div class="pt-2.5">
                                        <p class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                                            {{ __('Total') }}
                                        </p>
                                        <p class="mt-1 text-base font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                            − {{ formatCurrency(selectedTotalDeductions) }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Centered equation -->
                        <p
                            v-if="selectedTotalDeductions > 0.009"
                            data-charge-equation
                            class="text-center text-sm font-medium tabular-nums text-slate-600 dark:text-slate-300"
                        >
                            {{ formatCurrency(selectedGrossTotal) }} &nbsp;−&nbsp; {{ formatCurrency(selectedTotalDeductions) }} &nbsp;=
                        </p>

                        <!-- Dark "Charge now" highlight bar -->
                        <div
                            data-charge-now-bar
                            class="flex items-center justify-between gap-3 rounded-2xl bg-[#263445] px-5 py-4 text-white shadow-xs"
                        >
                            <span class="text-base font-bold">
                                {{ __('Charge now') }}
                            </span>
                            <span class="text-2xl font-bold tabular-nums" data-charge-now>
                                {{ formatCurrency(chargeNow) }}
                            </span>
                        </div>

                        <!-- Quick edit buttons (cover & discount) -->
                        <div v-if="hasCoverFeature || checkoutDiscountEnabled" class="flex flex-wrap items-center gap-2.5">
                            <button
                                v-if="hasCoverFeature"
                                type="button"
                                data-edit-cover
                                class="inline-flex min-h-[44px] items-center rounded-xl border border-slate-200 bg-white px-4 text-sm font-bold text-[#263445] transition hover:border-slate-300 hover:bg-slate-50 touch-manipulation dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100"
                                @click="showCoverEditor = true"
                            >
                                {{ __('Edit cover') }}
                            </button>

                            <button
                                v-if="checkoutDiscountEnabled && !discountLocked"
                                type="button"
                                data-add-discount-btn
                                class="inline-flex min-h-[44px] items-center rounded-xl border px-4 text-sm font-bold transition touch-manipulation"
                                :class="showDiscountEditor
                                    ? 'border-[#263445] bg-slate-100 text-[#263445] dark:border-slate-400 dark:bg-slate-800 dark:text-gray-100'
                                    : 'border-slate-200 bg-white text-[#263445] hover:border-slate-300 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100'"
                                @click="toggleDiscountEditor"
                            >
                                {{ appliedDiscountAmount > 0.009 ? __('Edit discount') : __('Add discount') }}
                            </button>
                        </div>

                        <!-- Inline discount editor (toggled via button above) -->
                        <div
                            v-if="checkoutDiscountEnabled && !discountLocked && (showDiscountEditor || discountExceedsLimit || discountMissingReason || form.errors.discount_amount || form.errors.discount_reason)"
                            data-discount-section
                            class="space-y-3 rounded-xl border border-slate-200 bg-slate-50/80 p-3.5 dark:border-slate-700 dark:bg-slate-800/50"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-bold uppercase tracking-wide text-[#263445] dark:text-gray-100">
                                    {{ __('Discount') }}
                                </span>
                                <div class="flex items-center gap-3">
                                    <button
                                        v-if="discountInput || discountReason"
                                        type="button"
                                        data-remove-discount-btn
                                        class="text-xs font-semibold text-red-600 hover:underline"
                                        @click="clearDiscount"
                                    >
                                        {{ __('Remove') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="text-xs font-semibold text-[#263445] hover:underline dark:text-gray-200"
                                        @click="showDiscountEditor = false"
                                    >
                                        {{ __('Done') }}
                                    </button>
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                <div class="inline-flex shrink-0 rounded-xl border border-slate-200 bg-white p-0.5 dark:border-slate-700 dark:bg-slate-900">
                                    <button
                                        type="button"
                                        data-discount-mode-amount
                                        class="min-h-[38px] rounded-lg px-3 text-xs font-bold transition"
                                        :class="discountMode === 'amount'
                                            ? 'bg-[#263445] text-white'
                                            : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300'"
                                        @click="discountMode = 'amount'"
                                    >
                                        R$
                                    </button>
                                    <button
                                        type="button"
                                        data-discount-mode-percent
                                        class="min-h-[38px] rounded-lg px-3 text-xs font-bold transition"
                                        :class="discountMode === 'percent'
                                            ? 'bg-[#263445] text-white'
                                            : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300'"
                                        @click="discountMode = 'percent'"
                                    >
                                        %
                                    </button>
                                </div>

                                <div class="relative flex-1">
                                    <span
                                        v-if="discountMode === 'amount'"
                                        class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-xs font-semibold text-slate-400"
                                    >
                                        R$
                                    </span>
                                    <input
                                        v-model="discountInput"
                                        type="number"
                                        min="0"
                                        :max="discountMode === 'percent' ? 100 : undefined"
                                        step="0.01"
                                        inputmode="decimal"
                                        data-discount-amount-input
                                        :placeholder="discountMode === 'percent' ? '0' : '0,00'"
                                        :aria-label="__('Discount')"
                                        class="min-h-[42px] w-full rounded-xl border border-slate-200 bg-white text-sm font-bold tabular-nums text-[#263445] focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/15 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-100"
                                        :class="discountMode === 'amount' ? 'pl-9 pr-3' : 'pl-3 pr-8'"
                                    />
                                    <span
                                        v-if="discountMode === 'percent'"
                                        class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs font-semibold text-slate-400"
                                    >
                                        %
                                    </span>
                                </div>
                            </div>

                            <div>
                                <input
                                    v-model="discountReason"
                                    type="text"
                                    maxlength="255"
                                    data-discount-reason-input
                                    :placeholder="__('Reason for discount (e.g. loyalty, manager courtesy)')"
                                    :aria-label="__('Reason for discount')"
                                    class="min-h-[42px] w-full rounded-xl border border-slate-200 bg-white px-3 text-sm text-[#263445] placeholder:text-slate-400 focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/15 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-100"
                                />
                            </div>

                            <div
                                v-if="(discountLimitHint && !discountExceedsLimit) || appliedDiscountAmount > 0.009"
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <p v-if="discountLimitHint && !discountExceedsLimit" class="text-[11px] text-slate-500 dark:text-slate-400">
                                    {{ discountLimitHint }}
                                </p>
                                <p
                                    v-if="appliedDiscountAmount > 0.009"
                                    data-discount-applied-preview
                                    class="ml-auto text-xs font-bold tabular-nums text-amber-700 dark:text-amber-400"
                                >
                                    {{ __('Discount') }}: - {{ formatCurrency(appliedDiscountAmount) }}
                                </p>
                            </div>
                            <p v-if="discountExceedsLimit" data-discount-limit-error class="text-xs font-semibold text-red-600">
                                {{ __('Discount exceeds the maximum allowed (:amount).', { amount: formatCurrency(maxAllowedDiscountAmount) }) }}
                            </p>
                            <p v-else-if="discountMissingReason" data-discount-reason-error class="text-xs font-semibold text-amber-700">
                                {{ __('Please enter a reason for the discount to continue.') }}
                            </p>
                            <p v-if="form.errors.discount_amount" class="text-xs font-semibold text-red-600">
                                {{ __(form.errors.discount_amount) }}
                            </p>
                            <p v-if="form.errors.discount_reason" class="text-xs font-semibold text-red-600">
                                {{ __(form.errors.discount_reason) }}
                            </p>
                        </div>
                    </div>
                </section>

                <!-- 6. Step 3: Payment methods -->
                <section
                    data-step-3
                    class="rounded-[16px] border border-slate-200/80 bg-white p-5 shadow-xs transition dark:border-slate-800 dark:bg-slate-900"
                    :class="!selectedOpenAttendances.length ? 'pointer-events-none opacity-50' : ''"
                >
                    <div class="flex items-start gap-3">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#263445] text-xs font-bold text-white">
                            3
                        </span>
                        <h3 class="pt-0.5 text-base font-bold leading-tight text-[#263445] dark:text-gray-100">
                            {{ __('How will the customer pay?') }}
                        </h3>
                    </div>

                    <div
                        v-if="availableTableCredit > 0.01 && chargeNow > 0.01"
                        data-table-credit
                        class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-[#ECFDF3] px-3.5 py-2.5 text-xs text-emerald-900"
                    >
                        <span>{{ __('Available table credit: :amount', { amount: formatCurrency(availableTableCredit) }) }}</span>
                        <button
                            type="button"
                            data-use-table-credit
                            class="font-bold text-emerald-800 underline"
                            @click="useTableCredit"
                        >
                            {{ __('Use table credit') }}
                        </button>
                    </div>

                    <div class="mt-4 space-y-1" data-customer-document>
                        <label
                            for="payment-customer-document"
                            class="block text-xs font-medium text-slate-600 dark:text-slate-300"
                        >
                            {{ __('CPF/CNPJ on the invoice (optional)') }}
                        </label>
                        <input
                            id="payment-customer-document"
                            :value="customerDocument"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            data-customer-document-input
                            class="box-border w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-[#263445] focus:outline-none dark:border-slate-700 dark:bg-slate-900"
                            :placeholder="__('CPF/CNPJ on the invoice (optional)')"
                            @input="customerDocument = formatCustomerDocument($event.target.value)"
                        />
                        <p class="text-xs text-slate-500 dark:text-slate-400" data-customer-document-hint>
                            {{ __('Without a CPF/CNPJ the invoice is issued without identification') }}
                        </p>
                        <p v-if="form.errors.customer_document" class="text-xs font-medium text-red-600">
                            {{ __(form.errors.customer_document) }}
                        </p>
                    </div>

                    <div v-if="chargeNow > 0.01" class="mt-4 space-y-3">
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4" data-method-buttons>
                            <button
                                v-for="btn in methodButtons"
                                :key="btn.type"
                                type="button"
                                :data-add-method="btn.type"
                                class="flex min-h-[44px] items-center justify-center rounded-xl px-3 text-sm font-semibold transition touch-manipulation"
                                :class="activeMethodTypes.has(btn.type)
                                    ? 'border-2 border-[#263445] bg-slate-50 font-bold text-[#263445] dark:border-slate-300 dark:bg-slate-800 dark:text-gray-100'
                                    : 'border border-slate-200 bg-white text-slate-700 hover:border-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200'"
                                @click="addPaymentMethod(btn.type)"
                            >
                                {{ btn.label }}
                            </button>
                        </div>

                        <div v-if="localMethods.length" class="space-y-2.5 pt-1">
                            <div
                                v-for="row in localMethods"
                                :key="row.id"
                                data-payment-method-row
                                class="flex items-center gap-3"
                            >
                                <span class="w-28 shrink-0 text-sm font-bold text-[#263445] dark:text-gray-100">
                                    {{ methodLabels[row.type] ?? row.type }}
                                </span>
                                <div class="relative flex-1">
                                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-xs font-semibold text-slate-400">
                                        R$
                                    </span>
                                    <input
                                        v-model="row.amount"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        inputmode="decimal"
                                        :aria-label="methodLabels[row.type] ?? row.type"
                                        class="min-h-[44px] w-full rounded-xl border border-slate-200 bg-white pl-9 pr-3 text-sm font-bold tabular-nums text-[#263445] focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/15 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100"
                                    />
                                </div>
                                <button
                                    type="button"
                                    data-remove-method
                                    class="flex min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-xl text-slate-400 transition hover:bg-red-50 hover:text-red-600 touch-manipulation dark:hover:bg-red-950/30"
                                    :aria-label="__('Remove')"
                                    @click="removePaymentMethod(row.id)"
                                >
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            {{ localMethods.length
                                ? __('Paying with two methods? Tap another method above to split.')
                                : __('Select a payment method above.') }}
                        </p>

                        <!-- Status bar -->
                        <div
                            v-if="paymentStatus === 'ok'"
                            data-payment-status-bar
                            data-payment-status="ok"
                            class="flex items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-[#ECFDF3] px-3.5 py-2.5 text-xs font-bold text-emerald-800"
                        >
                            <span>{{ __('Full amount received') }}</span>
                            <span class="tabular-nums">{{ __('Remaining :amount', { amount: formatCurrency(0) }) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'partial'"
                            data-payment-status-bar
                            data-payment-status="partial"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs font-bold text-amber-800"
                        >
                            <span>{{ __('Partial payment · Remaining :amount', { amount: formatCurrency(missingAmount) }) }}</span>
                            <span class="tabular-nums">{{ __('Sum') }}: {{ formatCurrency(methodsSum) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'missing'"
                            data-payment-status-bar
                            data-payment-status="missing"
                            class="flex items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs font-bold text-amber-800"
                        >
                            <span>{{ __('Remaining :amount', { amount: formatCurrency(missingAmount) }) }}</span>
                            <span class="tabular-nums">{{ __('Sum') }}: {{ formatCurrency(methodsSum) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'credit_surplus'"
                            data-payment-status-bar
                            data-payment-status="credit"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-blue-200 bg-blue-50 px-3.5 py-2.5 text-xs font-bold text-blue-800"
                        >
                            <span>{{ __('Payment above total · Table credit: :amount', { amount: formatCurrency(overpaymentChangeAmount) }) }}</span>
                            <span class="tabular-nums">{{ __('Sum') }}: {{ formatCurrency(methodsSum) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'change'"
                            data-payment-status-bar
                            data-payment-status="change"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-blue-200 bg-blue-50 px-3.5 py-2.5 text-xs font-bold text-blue-800"
                        >
                            <span>{{ __('Payment above total · Change: :amount', { amount: formatCurrency(overpaymentChangeAmount) }) }}</span>
                            <span class="tabular-nums">{{ __('Sum') }}: {{ formatCurrency(methodsSum) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'credit_cap_blocked'"
                            data-payment-status-bar
                            data-payment-status="error"
                            class="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-700"
                        >
                            {{ creditCapBlockReason === 'already_covers'
                                ? __('Table credit already covers the remaining table total. Use the available credit instead of adding more.')
                                : __('Table credit cannot exceed the remaining table total. Only the first payment can leave excess credit.') }}
                        </div>
                        <div
                            v-else-if="paymentStatus === 'credit_over_due'"
                            data-payment-status-bar
                            data-payment-status="error"
                            class="flex items-center justify-between gap-2 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-700"
                        >
                            <span>{{ __('Table credit cannot exceed the remaining amount.') }}</span>
                            <span class="tabular-nums">{{ formatCurrency(creditUsedSum) }}</span>
                        </div>
                        <div
                            v-else-if="paymentStatus === 'credit_exceeded'"
                            data-payment-status-bar
                            data-payment-status="error"
                            class="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-700"
                        >
                            {{ __('There is not enough table credit for this payment.') }}
                        </div>
                    </div>

                    <div
                        v-else-if="selectedOpenAttendances.length"
                        data-payment-status-bar
                        data-payment-status="ok"
                        class="mt-4 space-y-1.5 rounded-xl border border-emerald-200 bg-[#ECFDF3] px-3.5 py-3 text-xs font-semibold text-emerald-900"
                    >
                        <p>{{ __('Registered payments already cover this bill. Confirm to close.') }}</p>
                        <p v-if="priorSurplusOnSelected > 0.01" class="text-blue-800">
                            {{ __('Change: :amount', { amount: formatCurrency(priorSurplusOnSelected) }) }}
                        </p>
                    </div>

                    <p v-if="form.errors.methods" class="mt-2.5 text-xs font-medium text-red-600">{{ __(form.errors.methods) }}</p>
                </section>

                <!-- 7. Main action button -->
                <div class="space-y-2 pt-1">
                    <button
                        type="button"
                        data-submit-payment
                        :disabled="!canSubmit || form.processing"
                        class="flex min-h-[60px] w-full items-center justify-center gap-2 rounded-xl bg-[#067647] px-5 text-base font-bold text-white shadow-sm transition hover:bg-[#05603a] disabled:cursor-not-allowed disabled:opacity-45 touch-manipulation"
                        @click="openConfirmModal"
                    >
                        <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                        </svg>
                        <span v-if="willCloseTable">
                            {{ chargeNow > 0.01
                                ? __('Receive :amount and close table', { amount: formatCurrency(chargeNow) })
                                : __('Confirm and close table') }}
                        </span>
                        <span v-else-if="isPartialPayment">
                            {{ __('Receive :amount (partial payment)', { amount: formatCurrency(methodsSum) }) }}
                        </span>
                        <span v-else>
                            {{ __('Receive :amount and continue', { amount: formatCurrency(chargeNow) }) }}
                        </span>
                    </button>

                    <p v-if="selectedOpenAttendances.length" class="text-center text-xs text-slate-500 dark:text-slate-400" data-submit-caption>
                        <template v-if="willCloseTable">
                            {{ tableLocationName
                                ? __('After this payment nothing else is due. :table becomes free.', { table: tableLocationName })
                                : __('After this payment nothing else is due.') }}
                        </template>
                        <template v-else-if="isPartialPayment">
                            {{ __('Partial payment. :amount will still remain and can be paid later.', { amount: formatCurrency(remainingTableAfterPayment) }) }}
                        </template>
                        <template v-else>
                            {{ unselectedOpenAttendances.length === 1
                                ? __('1 tab will still remain (:amount).', { amount: formatCurrency(remainingTableAfterPayment) })
                                : __(':count tabs will still remain (:amount).', { count: unselectedOpenAttendances.length, amount: formatCurrency(remainingTableAfterPayment) }) }}
                        </template>
                    </p>
                </div>

                <!-- 8. Secondary exit link -->
                <div class="pt-1 text-center">
                    <Link
                        :href="route('attendances.index')"
                        data-exit-payment
                        class="inline-flex min-h-[44px] items-center justify-center px-4 text-sm font-medium text-slate-600 transition hover:text-[#263445] hover:underline dark:text-slate-400"
                    >
                        {{ __('Exit (what was already paid stays saved)') }}
                    </Link>
                </div>
            </div>
        </div>

        <!-- Confirmation modal (closes ONLY via buttons) -->
        <Modal :show="showConfirm" max-width="md" :closeable="false">
            <div
                class="p-6 font-heading"
                data-payment-confirm-modal
                :data-payment-confirm-state="willCloseTable ? 'full' : 'partial'"
            >
                <div class="flex items-center gap-3.5">
                    <div
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl"
                        :class="!willCloseTable
                            ? 'bg-amber-100 text-amber-700'
                            : 'bg-[#ECFDF3] text-[#067647]'"
                    >
                        <svg v-if="!willCloseTable" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                            <circle cx="12" cy="12" r="9" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01" />
                        </svg>
                        <svg v-else class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <div class="min-w-0">
                        <h2
                            data-confirm-title
                            class="text-lg font-bold leading-tight text-[#263445] dark:text-gray-100"
                        >
                            {{ willCloseTable ? __('Full payment') : __('Partial payment') }}
                        </h2>
                        <p
                            v-if="confirmContextSubtitle"
                            data-confirm-subtitle
                            class="mt-0.5 truncate text-xs text-slate-500 dark:text-slate-400"
                        >
                            {{ confirmContextSubtitle }}
                        </p>
                    </div>
                </div>

                <div
                    data-confirm-summary
                    class="mt-5 rounded-xl bg-slate-50 p-4 dark:bg-slate-800/60"
                >
                    <div class="space-y-2.5 text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-slate-500 dark:text-slate-400">{{ __('Table total') }}</span>
                            <span class="font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                {{ formatCurrency(tableGrandTotal) }}
                            </span>
                        </div>
                        <div v-if="appliedDiscountAmount > 0.009" class="flex items-center justify-between gap-3 text-amber-700 dark:text-amber-400" data-confirm-discount-line>
                            <span class="truncate">
                                {{ __('Discount') }}<template v-if="discountReason.trim()"> · {{ discountReason.trim() }}</template>
                            </span>
                            <span class="shrink-0 font-semibold tabular-nums">
                                - {{ formatCurrency(appliedDiscountAmount) }}
                            </span>
                        </div>
                        <div v-if="tablePaidAmount > 0.009" class="flex items-center justify-between gap-3">
                            <span class="text-slate-500 dark:text-slate-400">{{ __('Already paid') }}</span>
                            <span class="font-semibold tabular-nums text-slate-600 dark:text-slate-300">
                                {{ formatCurrency(tablePaidAmount) }}
                            </span>
                        </div>
                        <template v-if="!willCloseTable && confirmMethodLines.length === 1">
                            <div class="flex items-center justify-between gap-3" data-confirm-method-line>
                                <span class="text-slate-500 dark:text-slate-400">
                                    {{ __('Paying now · :method', { method: confirmMethodLines[0].label }) }}
                                </span>
                                <span class="font-bold tabular-nums text-emerald-700 dark:text-emerald-400">
                                    {{ formatCurrency(confirmMethodLines[0].amount) }}
                                </span>
                            </div>
                        </template>
                        <template v-else>
                            <div
                                v-for="line in confirmMethodLines"
                                :key="line.id"
                                data-confirm-method-line
                                class="flex items-center justify-between gap-3"
                            >
                                <span class="text-slate-500 dark:text-slate-400">{{ line.label }}</span>
                                <span class="font-bold tabular-nums text-[#263445] dark:text-gray-100">
                                    {{ formatCurrency(line.amount) }}
                                </span>
                            </div>
                        </template>
                    </div>

                    <div class="mt-3.5 border-t border-slate-200/80 pt-3.5 dark:border-slate-700">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="text-sm font-bold text-[#263445] dark:text-gray-100">
                                {{ __('Remaining to pay') }}
                            </span>
                            <span
                                data-confirm-remaining
                                class="text-2xl font-bold tabular-nums"
                                :class="!willCloseTable ? 'text-amber-700' : 'text-[#067647]'"
                            >
                                {{ formatCurrency(remainingTableAfterPayment) }}
                            </span>
                        </div>
                        <div
                            data-confirm-progress
                            class="mt-3 h-2 w-full overflow-hidden rounded-full bg-slate-200/80 dark:bg-slate-700"
                        >
                            <div
                                class="h-full rounded-full transition-all duration-300"
                                :class="!willCloseTable ? 'bg-amber-500' : 'bg-[#067647]'"
                                :style="{ width: `${confirmModalProgressPercent}%` }"
                            />
                        </div>
                    </div>
                </div>

                <div
                    v-if="hasSurplus"
                    data-confirm-change-box
                    class="mt-3 space-y-3 rounded-xl border border-amber-300 bg-amber-50/90 px-4 py-3.5 text-amber-950"
                >
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-bold">
                                {{ willIssueTableCredit
                                    ? __('Payment above total · Table credit')
                                    : __('Payment above total · Change') }}
                            </p>
                            <p class="mt-0.5 text-xs leading-relaxed text-amber-900/90">
                                {{ willIssueTableCredit
                                    ? __('The amount entered exceeds the selected tabs by :amount and will stay available as table credit for the remaining tabs.', { amount: formatCurrency(totalChangeAmount) })
                                    : __('The amount entered exceeds the bill by :amount and will be recorded as change due to the customer.', { amount: formatCurrency(totalChangeAmount) }) }}
                            </p>
                        </div>
                        <p class="shrink-0 text-xl font-bold tabular-nums text-amber-900" data-confirm-change-amount>
                            {{ formatCurrency(totalChangeAmount) }}
                        </p>
                    </div>

                    <label
                        data-confirm-surplus-checkbox
                        class="flex min-h-[44px] cursor-pointer items-center gap-2.5 rounded-lg border border-amber-300/90 bg-white px-3 py-2 text-xs font-semibold text-[#263445] touch-manipulation"
                    >
                        <input
                            v-model="surplusConfirmed"
                            type="checkbox"
                            class="h-4 w-4 shrink-0 rounded border-amber-400 text-[#067647] focus:ring-[#067647]"
                        />
                        <span>
                            {{ willIssueTableCredit
                                ? __('I confirm there is a surplus of :amount (table credit)', { amount: formatCurrency(totalChangeAmount) })
                                : __('I confirm there is a surplus of :amount (change due to the customer)', { amount: formatCurrency(totalChangeAmount) }) }}
                        </span>
                    </label>
                </div>

                <div
                    v-else-if="creditChangeOnTableClose > 0.01"
                    data-confirm-credit-change-box
                    class="mt-3 flex items-center justify-between gap-3 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-blue-950"
                >
                    <div>
                        <p class="text-sm font-bold">{{ __('Table credit change') }}</p>
                        <p class="mt-0.5 text-xs text-blue-800/90">
                            {{ __('Remaining table credit of :amount will be recorded as change due to the customer.', { amount: formatCurrency(creditChangeOnTableClose) }) }}
                        </p>
                    </div>
                    <p class="shrink-0 text-xl font-bold tabular-nums text-blue-900">
                        {{ formatCurrency(creditChangeOnTableClose) }}
                    </p>
                </div>

                <div
                    data-confirm-status-banner
                    class="mt-4 flex items-center gap-2 rounded-xl border px-3.5 py-2.5 text-xs leading-relaxed"
                    :class="!willCloseTable
                        ? 'border-amber-200 bg-amber-50 text-amber-900'
                        : 'border-emerald-200 bg-[#ECFDF3] text-emerald-900'"
                >
                    <svg
                        v-if="!willCloseTable"
                        class="h-4 w-4 shrink-0 text-amber-700"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2"
                    >
                        <rect x="4" y="11" width="16" height="9" rx="2" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 11V7a4 4 0 017.4-2.1" />
                    </svg>
                    <p>
                        {{ confirmStatusBanner.before }}<strong v-if="confirmStatusBanner.target" class="font-bold">{{ confirmStatusBanner.target }}</strong>{{ confirmStatusBanner.after }}
                    </p>
                </div>

                <div class="mt-5 flex items-center gap-3">
                    <button
                        type="button"
                        data-confirm-back
                        :disabled="form.processing"
                        class="min-h-[44px] rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-[#263445] transition hover:bg-slate-50 disabled:opacity-50 touch-manipulation dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100"
                        @click="closeConfirmModal"
                    >
                        {{ __('Back and adjust') }}
                    </button>
                    <button
                        type="button"
                        data-confirm-submit
                        :disabled="form.processing || (hasSurplus && !surplusConfirmed)"
                        class="min-h-[44px] flex-1 rounded-xl px-4 text-sm font-bold text-white transition disabled:cursor-not-allowed disabled:opacity-50 touch-manipulation"
                        :class="!willCloseTable
                            ? 'bg-[#263445] hover:bg-[#1e2a3a]'
                            : 'bg-[#067647] hover:bg-[#05603a]'"
                        @click="submitPayment"
                    >
                        {{ !willCloseTable
                            ? __('Register :amount', { amount: formatCurrency(amountBeingRegistered) })
                            : __('Confirm and close table') }}
                    </button>
                </div>
            </div>
        </Modal>

        <!-- View full table order modal -->
        <Modal :show="showOrderDetails" max-width="lg" @close="showOrderDetails = false">
            <div class="max-h-[85vh] overflow-y-auto p-6 font-heading" data-order-details data-status-board>
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 pb-3 dark:border-slate-700">
                    <div>
                        <h3 class="text-lg font-bold text-[#263445] dark:text-gray-100">{{ __('Order Summary') }}</h3>
                        <p class="text-xs text-slate-500">{{ accountTitle }}</p>
                    </div>
                    <button
                        type="button"
                        class="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-xl bg-slate-100 text-slate-600 hover:bg-slate-200"
                        :aria-label="__('Close')"
                        @click="showOrderDetails = false"
                    >
                        ✕
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <article
                        v-for="openAttendance in orderedAttendances"
                        :key="openAttendance.id"
                        class="rounded-xl border border-slate-200 bg-slate-50 p-3.5 dark:border-slate-700 dark:bg-slate-800/50"
                        data-status-summary
                    >
                        <div class="mb-2 flex items-start justify-between gap-2">
                            <p class="text-sm font-bold text-[#263445] dark:text-gray-100">{{ attendanceHeading(openAttendance) }}</p>
                            <div class="flex shrink-0 items-center gap-2">
                                <span class="text-xs font-bold tabular-nums text-[#263445] dark:text-gray-100" data-status-summary-total>
                                    {{ formatCurrency(attendanceItemsTotal(openAttendance)) }}
                                </span>
                                <AppBadge
                                    :label="isAttendanceSettled(openAttendance) ? __('Paid') : __('Open')"
                                    :color="isAttendanceSettled(openAttendance) ? '#067647' : '#22c55e'"
                                />
                            </div>
                        </div>

                        <p v-if="!attendanceItems(openAttendance).length" class="text-xs text-slate-500">
                            {{ __('No orders yet') }}
                        </p>
                        <div v-else class="space-y-3">
                            <section v-if="attendanceItems(openAttendance).filter(itemIsPending).length" data-undelivered-items>
                                <h4 class="mb-1 text-[11px] font-bold uppercase tracking-wide text-amber-700">{{ __('Not delivered') }}</h4>
                                <div class="divide-y divide-slate-200/70">
                                    <div
                                        v-for="item in attendanceItems(openAttendance).filter(itemIsPending)"
                                        :key="item.id"
                                        class="flex items-center justify-between gap-2 py-2"
                                        data-status-item
                                    >
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-medium text-[#263445] dark:text-gray-100">{{ item.quantity }}× {{ itemName(item) }}</p>
                                            <p class="text-xs text-slate-500">{{ formatCurrency(itemLineTotal(item)) }}</p>
                                        </div>
                                        <div v-if="!isAttendanceSettled(openAttendance)" class="flex shrink-0 items-center gap-1.5">
                                            <AppBadge
                                                v-if="item.preparation_status"
                                                :label="item.preparation_status.name"
                                                :color="item.preparation_status.color"
                                            />
                                            <button
                                                type="button"
                                                data-mark-ready
                                                class="min-h-[36px] rounded-lg bg-[#067647] px-2.5 text-[11px] font-semibold text-white disabled:opacity-50"
                                                :disabled="actingItemId === item.id"
                                                @click="markItemReady(item)"
                                            >
                                                {{ __('Ready') }}
                                            </button>
                                            <button
                                                v-if="hasRole(['owner', 'general_manager', 'section_manager'])"
                                                type="button"
                                                data-delete-item
                                                class="min-h-[36px] rounded-lg bg-red-600 px-2.5 text-[11px] font-semibold text-white disabled:opacity-50"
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
                                <h4 class="mb-1 text-[11px] font-bold uppercase tracking-wide text-emerald-700">{{ __('Delivered') }}</h4>
                                <div class="divide-y divide-slate-200/70">
                                    <div
                                        v-for="item in attendanceItems(openAttendance).filter((item) => !itemIsPending(item))"
                                        :key="item.id"
                                        class="flex items-center justify-between gap-2 py-2"
                                        data-status-item
                                    >
                                        <div class="min-w-0">
                                            <p class="truncate text-sm text-slate-500 line-through">{{ item.quantity }}× {{ itemName(item) }}</p>
                                            <p class="text-xs text-slate-400">{{ formatCurrency(itemLineTotal(item)) }}</p>
                                        </div>
                                        <div v-if="!isAttendanceSettled(openAttendance)" class="flex shrink-0 items-center gap-1.5">
                                            <AppBadge
                                                v-if="item.preparation_status"
                                                :label="item.preparation_status.name"
                                                :color="item.preparation_status.color"
                                            />
                                            <button
                                                v-if="hasRole(['owner', 'general_manager', 'section_manager'])"
                                                type="button"
                                                data-delete-item
                                                class="min-h-[36px] rounded-lg bg-red-600 px-2.5 text-[11px] font-semibold text-white disabled:opacity-50"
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
            </div>
        </Modal>

        <!-- Edit cover modal (per-tab people & categories) -->
        <Modal :show="showCoverEditor" max-width="lg" @close="showCoverEditor = false">
            <div class="max-h-[85vh] overflow-y-auto p-6 font-heading" data-cover-editor-modal>
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 pb-3 dark:border-slate-700">
                    <div>
                        <h3 class="text-lg font-bold text-[#263445] dark:text-gray-100">{{ __('Cover / cover charge') }}</h3>
                        <p class="text-xs text-slate-500">
                            {{ hasCoverOptions ? __('Charged per person, separated by category') : __('Charged per person') }}
                        </p>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        data-cover-toggle
                        :aria-checked="applyCover"
                        :aria-label="__('Cover / cover charge')"
                        class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-[#067647] focus:ring-offset-2"
                        :class="applyCover ? 'bg-[#067647]' : 'bg-slate-300 dark:bg-slate-600'"
                        @click="applyCover = !applyCover"
                    >
                        <span
                            class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
                            :class="applyCover ? 'translate-x-6' : 'translate-x-1'"
                        />
                    </button>
                </div>

                <div v-if="applyCover" class="mt-4 space-y-4" data-cover-option-quantities>
                    <div
                        v-for="tabAttendance in selectedOpenAttendances"
                        :key="tabAttendance.id"
                        class="rounded-xl border border-slate-200 bg-slate-50 p-4 dark:border-slate-700 dark:bg-slate-800/50"
                    >
                        <div class="mb-3 flex items-center justify-between gap-3">
                            <div>
                                <p class="text-sm font-bold text-[#263445] dark:text-gray-100">{{ tabDisplayName(tabAttendance) }}</p>
                                <p v-if="tabCoverDetails(tabAttendance).isCustom" class="mt-0.5 text-[11px] text-slate-500">
                                    {{ __('Original: :amount', { amount: formatCurrency(tabCoverDetails(tabAttendance).defaultTotal) }) }}
                                    ·
                                    <button
                                        type="button"
                                        data-reset-cover-amount
                                        class="font-semibold text-primary hover:underline"
                                        @click="resetTabCoverAmount(tabAttendance.id)"
                                    >
                                        {{ __('reset') }}
                                    </button>
                                </p>
                            </div>
                            <div class="relative w-32 shrink-0">
                                <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-xs font-semibold text-slate-400">
                                    R$
                                </span>
                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    inputmode="decimal"
                                    data-cover-amount-input
                                    :aria-label="`${__('Cover / cover charge')} - ${tabDisplayName(tabAttendance)}`"
                                    :value="tabCoverInputValue(tabAttendance)"
                                    class="min-h-[40px] w-full rounded-xl border border-slate-300 bg-white pl-9 pr-2.5 text-right text-sm font-bold tabular-nums text-[#263445] focus:border-[#263445] focus:outline-none focus:ring-2 focus:ring-[#263445]/15 dark:border-slate-600 dark:bg-slate-900 dark:text-gray-100"
                                    @input="onTabCoverAmountInput(tabAttendance.id, $event.target.value)"
                                />
                            </div>
                        </div>

                        <div class="divide-y divide-slate-200/80 dark:divide-slate-700">
                            <div
                                v-if="hasBaseCover"
                                data-cover-people-row
                                class="flex items-center justify-between gap-3 py-2.5"
                            >
                                <div>
                                    <p class="text-sm font-medium text-[#263445] dark:text-gray-100">{{ __('Number of people') }}</p>
                                    <p class="text-xs text-slate-500">{{ formatCurrency(coverChargePerPerson) }}</p>
                                </div>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        class="flex h-11 w-11 items-center justify-center rounded-full border border-[#263445] text-lg font-bold text-[#263445] hover:bg-slate-100 touch-manipulation"
                                        @click="changeTabPartySize(tabAttendance.id, -1)"
                                    >−</button>
                                    <span class="w-7 text-center text-sm font-bold tabular-nums">{{ tabPartySizes[tabAttendance.id] || 0 }}</span>
                                    <button
                                        type="button"
                                        class="flex h-11 w-11 items-center justify-center rounded-full border border-[#263445] text-lg font-bold text-[#263445] hover:bg-slate-100 touch-manipulation"
                                        @click="changeTabPartySize(tabAttendance.id, 1)"
                                    >+</button>
                                </div>
                            </div>

                            <div
                                v-for="option in pricedCoverOptions"
                                :key="option.id"
                                class="flex items-center justify-between gap-3 py-2.5"
                            >
                                <div>
                                    <p class="text-sm font-medium text-[#263445] dark:text-gray-100">{{ option.name }}</p>
                                    <p class="text-xs text-slate-500">{{ formatCurrency(option.amount) }}</p>
                                </div>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        class="flex h-11 w-11 items-center justify-center rounded-full border border-[#263445] text-lg font-bold text-[#263445] hover:bg-slate-100 touch-manipulation"
                                        @click="changeTabCoverOptionQty(tabAttendance.id, option.id, -1)"
                                    >−</button>
                                    <span class="w-7 text-center text-sm font-bold tabular-nums">{{ coverRowForTab(tabAttendance.id, option.id).quantity || 0 }}</span>
                                    <button
                                        type="button"
                                        class="flex h-11 w-11 items-center justify-center rounded-full border border-[#263445] text-lg font-bold text-[#263445] hover:bg-slate-100 touch-manipulation"
                                        @click="changeTabCoverOptionQty(tabAttendance.id, option.id, 1)"
                                    >+</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mt-5 flex justify-end">
                    <button
                        type="button"
                        class="min-h-[44px] rounded-xl bg-[#263445] px-5 text-sm font-bold text-white hover:bg-[#1e2a3a] touch-manipulation"
                        @click="showCoverEditor = false"
                    >
                        {{ __('Close') }}
                    </button>
                </div>
            </div>
        </Modal>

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
