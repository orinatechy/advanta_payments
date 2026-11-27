<script setup lang="ts">
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import { formatMoney } from '@/lib/formatMoney';
import { details as detailsRoute, index as indexRoute, initiate as initiateRoute, verify as verifyRoute } from '@/routes/stk-push';

type Shortcode = { id: number; name: string; shortcode: string; is_active?: boolean };
type Attempt = {
    id: number; created_at: string | null; shortcode: { name: string; value: string; is_active: boolean };
    mobile: string; amount: string; account_reference: string; checkout_request_id: string | null;
    receipt_number: string | null; status: CustomerStatus; can_verify: boolean;
};
type CustomerStatus = 'PROCESSING' | 'VERIFYING' | 'SUCCESS' | 'FAILED' | 'CANCELLED' | 'UNKNOWN';
type Filters = {
    start_date: string; end_date: string; shortcode_id: number | null; mobile: string | null; status: CustomerStatus | null;
    account_reference: string | null; checkout_request_id: string | null; mpesa_receipt_number: string | null; per_page: number;
};
type Details = {
    request: { id: number; shortcode: { name: string; value: string; is_active: boolean }; mobile: string; amount: string; account_reference: string; description: string; created_at: string | null; status: CustomerStatus; internal_status: string };
    can_verify: boolean;
    initiation: Record<string, string | null>;
    callback: { result_code: string | null; result_description: string | null; amount: string | null; mobile: string | null; receipt_number: string | null; transaction_date: string | null; received_at: string | null };
    verification: { state: string; result_code: string | null; result_description: string | null; attempt_count: number; last_attempt_at: string | null; next_attempt_at: string | null };
    reconciliation: { state: string; reconciled_at: string | null; payment_transaction: { transaction_id: string; url: string } | null; investigation_reason: string | null };
    callbacks: Array<{ received_at: string | null; checkout_request_id: string | null; merchant_request_id: string | null; processing_status: string; result_code: string | null; result_description: string | null; amount: string | null; mobile: string | null; receipt_number: string | null; transaction_date: string | null; duplicate_count: number; investigation: boolean; investigation_reason: string | null }>;
};
type Props = {
    filters: Filters; summary: { total_requests: number; successful: number; processing: number; verifying: number; failed: number; cancelled: number; unknown: number };
    attempts: { data: Attempt[]; links: Array<{ url: string | null; label: string; active: boolean }>; from: number | null; to: number | null; total: number };
    shortcodes: Shortcode[]; eligibleShortcodes: Shortcode[];
    flash?: { status?: string }; errors?: Record<string, string>;
};

const props = defineProps<Props>();
const page = usePage<Props>();
const filterForm = ref<Filters>({ ...props.filters });
const filtering = ref(false);
const initiating = ref(false);
const modalOpen = ref(false);
const detailsOpen = ref(false);
const detailsLoading = ref(false);
const detailsError = ref('');
const detail = ref<Details | null>(null);
const actionMessage = ref('');
const form = useForm({ shortcode_id: null as number | null, phone_number: '', amount: '', account_reference: 'Payment', description: '', idempotency_key: '' });
const statusOptions: CustomerStatus[] = ['PROCESSING', 'VERIFYING', 'SUCCESS', 'FAILED', 'CANCELLED', 'UNKNOWN'];
const summaryCards = computed(() => [
    ['Total Requests', props.summary.total_requests, 'bi-list-ul'], ['Successful', props.summary.successful, 'bi-check-circle'],
    ['Processing', props.summary.processing, 'bi-arrow-repeat'], ['Verifying', props.summary.verifying, 'bi-search'],
    ['Failed', props.summary.failed, 'bi-x-circle'], ['Cancelled', props.summary.cancelled, 'bi-slash-circle'], ['Unknown', props.summary.unknown, 'bi-question-circle'],
] as const);

function applyFilters(): void {
    filtering.value = true;
    router.get(indexRoute.url(), filterForm.value, { preserveState: true, preserveScroll: true, replace: true, onFinish: () => { filtering.value = false; } });
}

function resetFilters(): void {
    filtering.value = true;
    router.get(indexRoute.url(), {}, { preserveState: true, preserveScroll: true, replace: true, onFinish: () => { filtering.value = false; } });
}

function openInitiation(): void {
    form.reset();
    form.clearErrors();
    form.idempotency_key = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
    actionMessage.value = '';
    modalOpen.value = true;
}

function submitInitiation(): void {
    if (initiating.value || form.processing) return;
    initiating.value = true;
    form.post(initiateRoute.url(), {
        preserveScroll: true,
        onSuccess: () => { modalOpen.value = false; form.reset(); },
        onFinish: () => { initiating.value = false; },
    });
}

async function openDetails(attempt: Attempt): Promise<void> {
    detailsOpen.value = true;
    detailsLoading.value = true;
    detailsError.value = '';
    detail.value = null;
    try {
        const response = await fetch(detailsRoute.url(attempt.id), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
        if (!response.ok) throw new Error('Unable to load request details.');
        const payload = await response.json() as { data: Details };
        detail.value = payload.data;
    } catch {
        detailsError.value = 'Unable to load request details. Please try again.';
    } finally {
        detailsLoading.value = false;
    }
}

function verifyStatus(attempt: Attempt): void {
    if (initiating.value) return;
    initiating.value = true;
    router.post(verifyRoute.url(attempt.id), {}, {
        preserveScroll: true,
        onSuccess: () => { if (detailsOpen.value) void openDetails(attempt); },
        onFinish: () => { initiating.value = false; },
    });
}

function statusClass(status: CustomerStatus): string {
    return ({ SUCCESS: 'text-bg-success', FAILED: 'text-bg-danger', CANCELLED: 'text-bg-secondary', PROCESSING: 'text-bg-primary', VERIFYING: 'text-bg-warning', UNKNOWN: 'text-bg-dark' })[status];
}

function displayDate(value: string | null): string { return value ? `${value} EAT` : '—'; }
function asDisplay(value: string | number | null | undefined): string { return value === null || value === undefined || value === '' ? '—' : String(value); }
</script>

<template>
    <AdminLayout>
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
            <div><h1 class="page-title">STK Push</h1><p class="page-subtitle mb-0">Monitor request outcomes. Accepted requests are not confirmed payments.</p></div>
            <button class="btn btn-custom-primary" type="button" :disabled="eligibleShortcodes.length === 0" @click="openInitiation"><i class="bi bi-phone-vibrate me-2"></i>Initiate STK Push</button>
        </div>
        <div v-if="flash?.status" class="alert alert-success" role="status">{{ flash.status }}</div>
        <div v-if="errors?.initiation" class="alert alert-danger" role="alert">{{ errors.initiation }}</div>
        <div class="row g-3 mb-4">
            <div v-for="card in summaryCards" :key="card[0]" class="col-6 col-md-4 col-xl-3"><section class="card border-0 shadow-sm h-100"><div class="card-body d-flex justify-content-between align-items-center"><div><div class="small text-muted">{{ card[0] }}</div><div class="h4 mb-0 mt-1">{{ card[1].toLocaleString() }}</div></div><i class="bi text-success fs-4" :class="card[2]"></i></div></section></div>
        </div>

        <section class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 px-3 px-lg-4 pt-4"><h2 class="h6 mb-1"><i class="bi bi-funnel text-success me-2"></i>Filter requests</h2><p class="small text-muted mb-0">Request creation dates use East Africa Time (EAT).</p></div>
            <div class="card-body p-3 p-lg-4"><form @submit.prevent="applyFilters"><div class="row g-3">
                <div class="col-6 col-xl-2"><label class="form-label" for="stk-start">Start date</label><input id="stk-start" v-model="filterForm.start_date" type="date" class="form-control form-control-custom"></div>
                <div class="col-6 col-xl-2"><label class="form-label" for="stk-end">End date</label><input id="stk-end" v-model="filterForm.end_date" type="date" class="form-control form-control-custom"></div>
                <div class="col-12 col-md-6 col-xl-2"><label class="form-label" for="stk-shortcode">Shortcode</label><select id="stk-shortcode" v-model="filterForm.shortcode_id" class="form-select form-select-custom"><option :value="null">All shortcodes</option><option v-for="code in shortcodes" :key="code.id" :value="code.id">{{ code.name }} — {{ code.shortcode }}{{ code.is_active ? '' : ' (Inactive)' }}</option></select></div>
                <div class="col-12 col-md-6 col-xl-2"><label class="form-label" for="stk-mobile">Mobile number</label><input id="stk-mobile" v-model="filterForm.mobile" class="form-control form-control-custom" placeholder="2547…"></div>
                <div class="col-12 col-md-6 col-xl-2"><label class="form-label" for="stk-status">Status</label><select id="stk-status" v-model="filterForm.status" class="form-select form-select-custom"><option :value="null">All statuses</option><option v-for="status in statusOptions" :key="status" :value="status">{{ status }}</option></select></div>
                <div class="col-12 col-md-6 col-xl-2"><label class="form-label" for="stk-reference">Account reference</label><input id="stk-reference" v-model="filterForm.account_reference" class="form-control form-control-custom"></div>
                <div class="col-12 col-md-6"><label class="form-label" for="stk-checkout">CheckoutRequestID</label><input id="stk-checkout" v-model="filterForm.checkout_request_id" class="form-control form-control-custom"></div>
                <div class="col-12 col-md-6"><label class="form-label" for="stk-receipt">M-Pesa receipt number</label><input id="stk-receipt" v-model="filterForm.mpesa_receipt_number" class="form-control form-control-custom"></div>
                <div class="col-12 col-md-4"><label class="form-label" for="stk-pagesize">Rows per page</label><select id="stk-pagesize" v-model.number="filterForm.per_page" class="form-select form-select-custom"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select></div>
            </div><div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-custom-light" :disabled="filtering" @click="resetFilters">Reset filters</button><button class="btn btn-custom-primary" :disabled="filtering"><span v-if="filtering" class="spinner-border spinner-border-sm me-2"></span>Apply filters</button></div></form></div>
        </section>

        <section class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Requested</th><th>Shortcode</th><th>Mobile</th><th>Amount</th><th>Reference</th><th>CheckoutRequestID</th><th>Receipt</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <tr v-for="attempt in attempts.data" :key="attempt.id"><td class="text-nowrap">{{ displayDate(attempt.created_at) }}</td><td><div class="fw-semibold">{{ attempt.shortcode.name }}</div><small class="text-muted">{{ attempt.shortcode.value }}{{ attempt.shortcode.is_active ? '' : ' · Inactive' }}</small></td><td class="text-nowrap">{{ attempt.mobile }}</td><td class="text-nowrap">KES {{ formatMoney(attempt.amount) }}</td><td>{{ attempt.account_reference }}</td><td class="small">{{ attempt.checkout_request_id ?? '—' }}</td><td>{{ attempt.receipt_number ?? '—' }}</td><td><span class="badge" :class="statusClass(attempt.status)">{{ attempt.status }}</span></td><td class="text-nowrap"><button class="btn btn-sm btn-custom-light me-1" @click="openDetails(attempt)">Details</button><button v-if="attempt.can_verify" class="btn btn-sm btn-outline-success" :disabled="initiating" @click="verifyStatus(attempt)">Check status</button></td></tr>
            <tr v-if="attempts.data.length === 0"><td colspan="9" class="text-center text-muted py-5">No STK Push requests match these filters.</td></tr>
        </tbody></table></div><div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3"><small class="text-muted">Showing {{ attempts.from ?? 0 }}–{{ attempts.to ?? 0 }} of {{ attempts.total }} requests</small><nav aria-label="STK Push request pages" class="d-flex gap-2"><button v-for="link in attempts.links" :key="link.label" class="btn btn-sm" :class="link.active ? 'btn-custom-primary' : 'btn-custom-light'" :disabled="!link.url || filtering" @click="link.url && router.visit(link.url, { preserveScroll: true })" v-html="link.label"></button></nav></div></div></section>

        <div v-if="modalOpen" class="modal-backdrop-custom" role="presentation" @click.self="modalOpen = false"><section class="modal-panel card border-0 shadow-lg" role="dialog" aria-modal="true" aria-labelledby="initiate-title"><div class="card-header bg-white d-flex justify-content-between align-items-center"><h2 id="initiate-title" class="h5 mb-0">Initiate STK Push</h2><button class="btn-close" aria-label="Close" @click="modalOpen = false"></button></div><form @submit.prevent="submitInitiation"><div class="card-body"><p class="small text-muted">Requests are sent once. A timeout or unknown outcome must be checked before you submit another prompt.</p><label class="form-label" for="init-shortcode">Shortcode</label><select id="init-shortcode" v-model="form.shortcode_id" class="form-select mb-3" required><option :value="null" disabled>Select shortcode</option><option v-for="code in eligibleShortcodes" :key="code.id" :value="code.id">{{ code.name }} — {{ code.shortcode }}</option></select><div v-if="form.errors.shortcode_id" class="text-danger small mb-2">{{ form.errors.shortcode_id }}</div>
                <label class="form-label" for="init-phone">Mobile number</label><input id="init-phone" v-model="form.phone_number" class="form-control mb-3" placeholder="0712345678" required>
                <label class="form-label" for="init-amount">Amount (KES)</label><input id="init-amount" v-model="form.amount" type="number" min="1" max="150000" step="1" class="form-control mb-3" required>
                <label class="form-label" for="init-reference">Account reference (optional)</label><input id="init-reference" v-model="form.account_reference" maxlength="12" class="form-control mb-3" placeholder="Defaults to Payment">
                <label class="form-label" for="init-description">Description</label><input id="init-description" v-model="form.description" maxlength="13" class="form-control" required>
                <div v-for="field in ['phone_number', 'amount', 'account_reference', 'description', 'idempotency_key'] as const" :key="field" class="text-danger small mt-1">{{ form.errors[field] }}</div>
                <div v-if="page.props.errors?.idempotency_key" class="text-danger small mt-2">{{ page.props.errors.idempotency_key }}</div>
            </div><div class="card-footer bg-white d-flex justify-content-end gap-2"><button type="button" class="btn btn-custom-light" :disabled="form.processing" @click="modalOpen = false">Cancel</button><button class="btn btn-custom-primary" :disabled="form.processing || initiating"><span v-if="form.processing" class="spinner-border spinner-border-sm me-2"></span>Send STK prompt</button></div></form></section></div>

        <div v-if="detailsOpen" class="drawer-backdrop" role="presentation" @click.self="detailsOpen = false"><aside class="details-drawer" role="dialog" aria-modal="true" aria-labelledby="details-title"><div class="d-flex justify-content-between align-items-start border-bottom p-3"><div><h2 id="details-title" class="h5 mb-1">STK Push request</h2><span v-if="detail" class="badge" :class="statusClass(detail.request.status)">{{ detail.request.status }}</span></div><button class="btn-close" aria-label="Close" @click="detailsOpen = false"></button></div><div class="p-3">
            <div v-if="detailsLoading" class="text-center py-5"><span class="spinner-border text-success"></span></div><div v-else-if="detailsError" class="alert alert-danger">{{ detailsError }}</div><template v-else-if="detail">
                <div class="d-flex justify-content-end mb-3"><button v-if="detail.can_verify" class="btn btn-sm btn-outline-success" :disabled="initiating" @click="verifyStatus({ id: detail.request.id } as Attempt)">Check status</button></div>
                <section class="detail-section"><h3>Request information</h3><dl><dt>Shortcode</dt><dd>{{ detail.request.shortcode.name }} — {{ detail.request.shortcode.value }}</dd><dt>Mobile</dt><dd>{{ detail.request.mobile }}</dd><dt>Amount</dt><dd>KES {{ formatMoney(detail.request.amount) }}</dd><dt>Account reference</dt><dd>{{ detail.request.account_reference }}</dd><dt>Description</dt><dd>{{ detail.request.description }}</dd><dt>Created</dt><dd>{{ displayDate(detail.request.created_at) }}</dd><dt>Internal state</dt><dd>{{ detail.request.internal_status }}</dd></dl></section>
                <section class="detail-section"><h3>M-Pesa initiation response</h3><dl><dt>MerchantRequestID</dt><dd>{{ asDisplay(detail.initiation.MerchantRequestID) }}</dd><dt>CheckoutRequestID</dt><dd class="text-break">{{ asDisplay(detail.initiation.CheckoutRequestID) }}</dd><dt>ResponseCode</dt><dd>{{ asDisplay(detail.initiation.ResponseCode) }}</dd><dt>Response description</dt><dd>{{ asDisplay(detail.initiation.ResponseDescription) }}</dd><dt>Customer message</dt><dd>{{ asDisplay(detail.initiation.CustomerMessage) }}</dd></dl></section>
                <section class="detail-section"><h3>Callback information</h3><dl><dt>Result code</dt><dd>{{ asDisplay(detail.callback.result_code) }}</dd><dt>Result description</dt><dd>{{ asDisplay(detail.callback.result_description) }}</dd><dt>Amount</dt><dd>{{ detail.callback.amount ? `KES ${formatMoney(detail.callback.amount)}` : '—' }}</dd><dt>Mobile</dt><dd>{{ asDisplay(detail.callback.mobile) }}</dd><dt>Receipt</dt><dd>{{ asDisplay(detail.callback.receipt_number) }}</dd><dt>Transaction date</dt><dd>{{ displayDate(detail.callback.transaction_date) }}</dd><dt>Callback received</dt><dd>{{ displayDate(detail.callback.received_at) }}</dd></dl></section>
                <section class="detail-section"><h3>Verification information</h3><dl><dt>State</dt><dd>{{ detail.verification.state }}</dd><dt>Result code</dt><dd>{{ asDisplay(detail.verification.result_code) }}</dd><dt>Description</dt><dd>{{ asDisplay(detail.verification.result_description) }}</dd><dt>Attempts</dt><dd>{{ detail.verification.attempt_count }}</dd><dt>Last checked</dt><dd>{{ displayDate(detail.verification.last_attempt_at) }}</dd><dt>Next check</dt><dd>{{ displayDate(detail.verification.next_attempt_at) }}</dd></dl></section>
                <section class="detail-section"><h3>Reconciliation information</h3><dl><dt>State</dt><dd>{{ detail.reconciliation.state }}</dd><dt>Reconciled</dt><dd>{{ displayDate(detail.reconciliation.reconciled_at) }}</dd><dt>Linked payment</dt><dd><a v-if="detail.reconciliation.payment_transaction" :href="detail.reconciliation.payment_transaction.url">{{ detail.reconciliation.payment_transaction.transaction_id }} · View transaction</a><span v-else>—</span></dd><dt>Investigation</dt><dd>{{ detail.reconciliation.investigation_reason ?? '—' }}</dd></dl></section>
                <section class="detail-section"><h3>Callback history</h3><p v-if="detail.callbacks.length === 0" class="text-muted small">No callback evidence received.</p><article v-for="(callback, index) in detail.callbacks" :key="`${callback.received_at}-${index}`" class="callback-item"><div class="d-flex justify-content-between"><strong>{{ displayDate(callback.received_at) }}</strong><span class="badge" :class="callback.investigation ? 'text-bg-danger' : 'text-bg-light'">{{ callback.processing_status }}<template v-if="callback.duplicate_count"> · {{ callback.duplicate_count }} duplicate(s)</template></span></div><div class="small mt-2">Result {{ asDisplay(callback.result_code) }} — {{ asDisplay(callback.result_description) }}</div><div v-if="callback.investigation" class="small text-danger mt-1">{{ callback.investigation_reason }}</div><div v-if="callback.receipt_number" class="small">Receipt: {{ callback.receipt_number }}</div></article></section>
            </template></div></aside></div>
    </AdminLayout>
</template>

<style scoped>
.modal-backdrop-custom, .drawer-backdrop { position: fixed; inset: 0; z-index: 1050; background: rgb(12 26 45 / 48%); display: flex; align-items: center; justify-content: center; padding: 1rem; }
.modal-panel { width: min(100%, 560px); max-height: 92vh; overflow-y: auto; }
.drawer-backdrop { justify-content: flex-end; padding: 0; }
.details-drawer { width: min(100%, 650px); height: 100%; overflow-y: auto; background: #fff; box-shadow: -8px 0 30px rgb(12 26 45 / 15%); }
.detail-section { border-bottom: 1px solid #e9ecef; padding: 1rem 0; }
.detail-section h3 { font-size: .95rem; font-weight: 700; margin-bottom: .75rem; }
.detail-section dl { display: grid; grid-template-columns: minmax(130px, .8fr) minmax(0, 1.4fr); gap: .45rem .75rem; margin: 0; font-size: .875rem; }
.detail-section dt { color: #6c757d; font-weight: 500; }
.detail-section dd { margin: 0; overflow-wrap: anywhere; }
.callback-item { border: 1px solid #e9ecef; border-radius: .5rem; padding: .75rem; margin-bottom: .6rem; }
</style>
