<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import DashboardChart from '@/components/dashboard/DashboardChart.vue';
import { dashboard as dashboardRoute } from '@/routes';
import { index as transactionsIndex, show as transactionShow } from '@/routes/transactions';
import TransactionDetails from '@/components/transactions/TransactionDetails.vue';
import { formatMoney } from '@/lib/formatMoney';
import type { DashboardAnalytics, DashboardFilters } from '@/types/dashboard';

type Props = { user: { name: string; email: string }; filters: DashboardFilters; analytics: DashboardAnalytics | null; load_error: string | null };
type TransactionDetail = {
    TransactionType: string; TransID: string; TransTime: string; TransAmount: string; BusinessShortCode: string;
    BillRefNumber: string | null; InvoiceNumber: string | null; OrgAccountBalance: string | null; ThirdPartyTransID: string | null;
    MSISDN: string | null; FirstName: string | null; shortcode: { name: string | null; value: string };
    actual_payment_time: string; system_received_time: string;
};
const props = defineProps<Props>();
const page = usePage<{ errors?: Record<string, string> }>();
const submitting = ref(false);
const detailsOpen = ref(false);
const detailsLoading = ref(false);
const detailsError = ref<string | null>(null);
const details = ref<TransactionDetail | null>(null);
const notification = ref<string | null>(null);
const draft = ref({ ...props.filters });
watch(() => props.filters, (filters) => { draft.value = { ...filters }; }, { deep: true });
const periodOptions = [
    { value: 'today', label: 'Today' }, { value: 'yesterday', label: 'Yesterday' },
    { value: 'last_7_days', label: 'Last 7 Days' }, { value: 'last_30_days', label: 'Last 30 Days' },
    { value: 'this_month', label: 'This Month' }, { value: 'last_month', label: 'Last Month' },
    { value: 'custom', label: 'Custom Date Range' },
];
const periodLabel = computed(() => periodOptions.find((item) => item.value === props.filters.period)?.label ?? 'Selected period');
const validationError = computed(() => Object.values(page.props.errors ?? {})[0] ?? null);

function applyFilters(): void {
    submitting.value = true;
    router.get(dashboardRoute.url(), { ...draft.value, shortcode_id: draft.value.shortcode_id ?? undefined }, {
        preserveState: true, preserveScroll: true, replace: true,
        onFinish: () => { submitting.value = false; },
    });
}

function resetFilters(): void {
    draft.value = { period: 'today', start_date: props.filters.start_date, end_date: props.filters.end_date, shortcode_id: null };
    submitting.value = true;
    router.get(dashboardRoute.url(), {}, { preserveState: true, preserveScroll: true, replace: true, onFinish: () => { submitting.value = false; } });
}

function transactionPeriod(shortcodeId?: number) {
    return {
        start_date: props.filters.start_date,
        end_date: props.filters.end_date,
        ...(shortcodeId ? { shortcode_id: shortcodeId } : props.filters.shortcode_id ? { shortcode_id: props.filters.shortcode_id } : {}),
    };
}

function viewAllTransactions(): void {
    router.visit(transactionsIndex.url({ query: transactionPeriod() }));
}

function viewShortcodeTransactions(shortcodeId: number): void {
    router.visit(transactionsIndex.url({ query: transactionPeriod(shortcodeId) }));
}

async function openDetails(transactionId: number): Promise<void> {
    detailsOpen.value = true;
    detailsLoading.value = true;
    detailsError.value = null;
    details.value = null;
    try {
        const response = await fetch(transactionShow.url(transactionId), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error('Unable to load transaction details.');
        const payload = await response.json() as { data: TransactionDetail };
        details.value = payload.data;
    } catch {
        detailsError.value = 'Unable to load transaction details. Please try again.';
    } finally {
        detailsLoading.value = false;
    }
}

async function copyIdentifier(value: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(value);
        notification.value = 'Transaction identifier copied.';
        window.setTimeout(() => { notification.value = null; }, 2200);
    } catch {
        notification.value = 'Could not copy the transaction identifier.';
    }
}

function money(value: string): string { return `KES ${formatMoney(value)}`; }
function number(value: number): string { return new Intl.NumberFormat('en-KE').format(value); }
</script>

<template>
    <AdminLayout>
        <div class="page-header mb-4"><div><h1 class="page-title">Dashboard</h1><p class="page-subtitle">Welcome back, {{ user.name }}. Collections are reported by actual payment time in East Africa Time (EAT).</p></div></div>
        <div v-if="notification" class="alert-custom alert-custom-success mb-3" role="status"><i class="bi bi-check-circle alert-custom-icon"></i><span class="alert-custom-content">{{ notification }}</span></div>
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-12 col-md-4"><label for="dashboard-period" class="form-label">Payment period</label><select id="dashboard-period" v-model="draft.period" class="form-select"><option v-for="option in periodOptions" :key="option.value" :value="option.value">{{ option.label }}</option></select></div>
                    <template v-if="draft.period === 'custom'"><div class="col-6 col-md-2"><label for="dashboard-start" class="form-label">Start date</label><input id="dashboard-start" v-model="draft.start_date" type="date" class="form-control"></div><div class="col-6 col-md-2"><label for="dashboard-end" class="form-label">End date</label><input id="dashboard-end" v-model="draft.end_date" type="date" class="form-control"></div></template>
                    <div :class="draft.period === 'custom' ? 'col-12 col-md-3' : 'col-12 col-md-5'"><label for="dashboard-shortcode" class="form-label">Shortcode</label><select id="dashboard-shortcode" v-model="draft.shortcode_id" class="form-select"><option :value="null">All Shortcodes</option><option v-for="shortcode in analytics?.shortcodes ?? []" :key="shortcode.id" :value="shortcode.id">{{ shortcode.name }} ({{ shortcode.shortcode }}){{ shortcode.is_active ? '' : ' — Inactive' }}</option></select></div>
                    <div class="col-12 col-md-auto d-flex gap-2"><button type="button" class="btn btn-custom-primary" :disabled="submitting" @click="applyFilters"><span v-if="submitting" class="spinner-border spinner-border-sm me-2" role="status"></span>Apply Filters</button><button type="button" class="btn btn-custom-light" :disabled="submitting" @click="resetFilters">Reset</button></div>
                </div>
                <p class="small text-muted mb-0 mt-3">{{ periodLabel }} · {{ filters.start_date }} to {{ filters.end_date }} · All times use EAT.</p>
            </div>
        </section>

        <div v-if="validationError" class="alert-custom alert-custom-danger mb-4" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content">{{ validationError }}</span></div>
        <div v-if="load_error" class="alert-custom alert-custom-danger mb-4" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content">{{ load_error }}</span></div>
        <template v-if="analytics">
            <div class="row g-3 mb-4">
                <div class="col-12 col-sm-6 col-xl-3"><article class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-muted mb-2">Total Collections</div><div class="h4 mb-1">{{ money(analytics.summary.total_collections) }}</div><div class="small text-muted">{{ periodLabel }} · actual payment amounts</div></div></article></div>
                <div class="col-12 col-sm-6 col-xl-3"><article class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-muted mb-2">Total Transactions</div><div class="h4 mb-1">{{ number(analytics.summary.total_transactions) }}</div><div class="small text-muted">{{ periodLabel }}</div></div></article></div>
                <div class="col-12 col-sm-6 col-xl-3"><article class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-muted mb-2">Average Transaction</div><div class="h4 mb-1">{{ money(analytics.summary.average_transaction) }}</div><div class="small text-muted">{{ periodLabel }}</div></div></article></div>
                <div class="col-12 col-sm-6 col-xl-3"><article class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-muted mb-2">Active Shortcodes</div><div class="h4 mb-1">{{ number(analytics.summary.active_shortcodes) }}</div><div class="small text-muted">Current configuration<span v-if="filters.shortcode_id !== null"> · selected shortcode status</span></div></div></article></div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-12 col-xl-7"><section class="card border-0 shadow-sm h-100"><div class="card-header bg-white border-0 pt-4 px-4"><h2 class="h5 mb-1">Collections Trend</h2><p class="small text-muted mb-0">{{ analytics.chart_grouping }} payment buckets · KES</p></div><div class="card-body"><div v-if="analytics.summary.total_transactions === 0" class="text-center text-muted py-5">No collections for this period.</div><DashboardChart v-else :points="analytics.chart_points" kind="collections" :grouping="analytics.chart_grouping" /></div></section></div>
                <div class="col-12 col-xl-5"><section class="card border-0 shadow-sm h-100"><div class="card-header bg-white border-0 pt-4 px-4"><h2 class="h5 mb-1">Transaction Volume</h2><p class="small text-muted mb-0">Count by {{ analytics.chart_grouping }} payment period</p></div><div class="card-body"><div v-if="analytics.summary.total_transactions === 0" class="text-center text-muted py-5">No transactions for this period.</div><DashboardChart v-else :points="analytics.chart_points" kind="volume" :grouping="analytics.chart_grouping" /></div></section></div>
            </div>

            <section class="card border-0 shadow-sm mb-4"><div class="card-header bg-white border-0 d-flex justify-content-between align-items-center pt-4 px-4"><div><h2 class="h5 mb-1">Collections by Shortcode</h2><p class="small text-muted mb-0">{{ periodLabel }} · KES collections</p></div></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Shortcode</th><th>Transactions</th><th>Total Collections</th><th>Average Transaction</th><th class="text-end">Action</th></tr></thead><tbody><tr v-for="row in analytics.shortcode_collections" :key="row.id"><td><strong>{{ row.name }}</strong><small class="d-block text-muted">{{ row.shortcode }}</small></td><td>{{ number(row.transaction_count) }}</td><td>{{ money(row.total_collections) }}</td><td>{{ money(row.average_transaction) }}</td><td class="text-end"><button type="button" class="btn btn-custom-light btn-sm" @click="viewShortcodeTransactions(row.id)">View Transactions</button></td></tr><tr v-if="analytics.shortcode_collections.length === 0"><td colspan="5" class="text-center text-muted py-5">No shortcodes are registered yet.</td></tr></tbody></table></div></section>

            <section class="card border-0 shadow-sm"><div class="card-header bg-white border-0 d-flex flex-wrap justify-content-between align-items-center gap-2 pt-4 px-4"><div><h2 class="h5 mb-1">Recent Transactions</h2><p class="small text-muted mb-0">Latest 10 payments matching {{ periodLabel.toLowerCase() }}</p></div><button type="button" class="btn btn-custom-light btn-sm" @click="viewAllTransactions">View All Transactions<i class="bi bi-arrow-right ms-2"></i></button></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Transaction ID</th><th>Shortcode</th><th>Customer</th><th>Amount</th><th>Payment Time (EAT)</th><th class="text-end">Action</th></tr></thead><tbody><tr v-for="transaction in analytics.recent_transactions" :key="transaction.id"><td><code>{{ transaction.transaction_id }}</code></td><td><strong>{{ transaction.shortcode.name }}</strong><small class="d-block text-muted">{{ transaction.shortcode.value }}</small></td><td>{{ transaction.customer_name || '—' }}</td><td>{{ money(transaction.amount) }}</td><td>{{ transaction.payment_time }} EAT</td><td class="text-end"><button type="button" class="btn btn-custom-light btn-sm" @click="openDetails(transaction.id)">View Details</button></td></tr><tr v-if="analytics.recent_transactions.length === 0"><td colspan="6" class="text-center text-muted py-5">No transactions found for the selected period.</td></tr></tbody></table></div></section>
        </template>
        <TransactionDetails :open="detailsOpen" :loading="detailsLoading" :error="detailsError" :transaction="details" @close="detailsOpen = false" @copy="copyIdentifier" />
    </AdminLayout>
</template>

<style scoped>
</style>
