<script setup lang="ts">
import { ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import TransactionDetails from '@/components/transactions/TransactionDetails.vue';
import TransactionFilters, { type TransactionFilters as Filters } from '@/components/transactions/TransactionFilters.vue';
import TransactionSummary from '@/components/transactions/TransactionSummary.vue';
import TransactionTable, { type TransactionRow } from '@/components/transactions/TransactionTable.vue';
import { index as transactionsIndex, show as transactionShow } from '@/routes/transactions';

type Props = {
    transactions: { data: TransactionRow[] };
    summary: { total_transactions: number; total_collections: string };
    pagination: { previous_url: string | null; next_url: string | null; has_more_pages: boolean; count: number; per_page: number };
    filters: Filters;
    shortcodes: Array<{ id: number; name: string; shortcode: string; is_active: boolean }>;
    transaction_types: string[];
    errors?: Record<string, string>;
};
type TransactionDetail = {
    TransactionType: string;
    TransID: string;
    TransTime: string;
    TransAmount: string;
    BusinessShortCode: string;
    BillRefNumber: string | null;
    InvoiceNumber: string | null;
    OrgAccountBalance: string | null;
    ThirdPartyTransID: string | null;
    MSISDN: string | null;
    FirstName: string | null;
    shortcode: { name: string | null; value: string };
    actual_payment_time: string;
    system_received_time: string;
};

const props = defineProps<Props>();
const page = usePage<Props>();
const processing = ref(false);
const detailsOpen = ref(false);
const detailsLoading = ref(false);
const detailsError = ref<string | null>(null);
const details = ref<TransactionDetail | null>(null);
const notification = ref<string | null>(null);
const loadError = ref<string | null>(null);

function visitErrorOptions() {
    return {
        onHttpException: () => {
            loadError.value = 'Unable to load transactions. Please try again.';
            processing.value = false;
            return false;
        },
        onNetworkError: () => {
            loadError.value = 'A network error prevented transactions from loading. Please try again.';
            processing.value = false;
        },
    };
}

async function loadDetails(transactionId: number): Promise<TransactionDetail> {
    const response = await fetch(transactionShow.url(transactionId), {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    });

    if (!response.ok) throw new Error('Unable to load transaction details. Please try again.');

    const payload = await response.json() as { data: TransactionDetail };

    return payload.data;
}

async function openDetails(transaction: TransactionRow): Promise<void> {
    detailsOpen.value = true;
    detailsLoading.value = true;
    detailsError.value = null;
    details.value = null;

    try {
        details.value = await loadDetails(transaction.id);
    } catch {
        detailsError.value = 'Unable to load transaction details. Please try again.';
    } finally {
        detailsLoading.value = false;
    }
}

function applyFilters(filters: Filters): void {
    processing.value = true;
    loadError.value = null;
    router.get(transactionsIndex.url(), filters, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => { processing.value = false; },
        ...visitErrorOptions(),
    });
}

function resetFilters(): void {
    processing.value = true;
    loadError.value = null;
    router.get(transactionsIndex.url(), {}, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => { processing.value = false; },
        ...visitErrorOptions(),
    });
}

async function copyIdentifier(value: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(value);
        notification.value = 'Transaction identifier copied.';
        window.setTimeout(() => {
            notification.value = null;
        }, 2200);
    } catch {
        notification.value = 'Could not copy the transaction identifier.';
    }
}
</script>

<template>
    <AdminLayout>
        <div class="page-header mb-4"><div><h1 class="page-title">Transactions</h1><p class="page-subtitle">Review received payments. Payment timestamps are shown in East Africa Time (EAT).</p></div></div>

        <div v-if="notification" class="alert-custom alert-custom-success mb-3" role="status"><i class="bi bi-check-circle alert-custom-icon"></i><span class="alert-custom-content">{{ notification }}</span></div>
        <div v-if="loadError" class="alert-custom alert-custom-danger mb-3" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content">{{ loadError }}</span></div>

        <TransactionSummary :total-transactions="summary.total_transactions" :total-collections="summary.total_collections" />

        <TransactionFilters
            :filters="filters"
            :shortcodes="shortcodes"
            :transaction-types="transaction_types"
            :errors="page.props.errors ?? {}"
            :processing="processing"
            @apply="applyFilters"
            @reset="resetFilters"
        />

        <TransactionTable :transactions="transactions.data" :total-transactions="summary.total_transactions" :is-loading="processing" @details="openDetails" @copy="copyIdentifier">
            <template #pagination>
                <button v-if="pagination.previous_url" type="button" class="btn btn-custom-light btn-sm" :disabled="processing" @click="router.visit(pagination.previous_url, { preserveScroll: true, onStart: () => { processing = true; loadError = null; }, onFinish: () => { processing = false; }, ...visitErrorOptions() })"><i class="bi bi-chevron-left me-1"></i>Previous</button>
                <button v-if="pagination.next_url" type="button" class="btn btn-custom-light btn-sm" :disabled="processing" @click="router.visit(pagination.next_url, { preserveScroll: true, onStart: () => { processing = true; loadError = null; }, onFinish: () => { processing = false; }, ...visitErrorOptions() })">Next<i class="bi bi-chevron-right ms-1"></i></button>
            </template>
        </TransactionTable>

        <TransactionDetails :open="detailsOpen" :loading="detailsLoading" :error="detailsError" :transaction="details" @close="detailsOpen = false" @copy="copyIdentifier" />
    </AdminLayout>
</template>
