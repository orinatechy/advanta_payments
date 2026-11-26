<script setup lang="ts">
type TransactionDetails = {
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

defineProps<{
    open: boolean;
    loading: boolean;
    error: string | null;
    transaction: TransactionDetails | null;
}>();

const emit = defineEmits<{ close: []; copy: [value: string] }>();

function display(value: string | null): string {
    return value === null || value === '' ? '—' : value;
}
</script>

<template>
    <div v-if="open" class="transaction-modal-backdrop" @click.self="emit('close')">
        <section class="card border-0 shadow-lg transaction-modal" role="dialog" aria-modal="true" aria-labelledby="transaction-details-heading">
            <div class="card-header bg-white border-0 d-flex justify-content-between align-items-center px-4 pt-4"><div><h2 id="transaction-details-heading" class="h5 mb-1">Transaction Details</h2><p class="small text-muted mb-0">Provider payment fields and receipt timestamps</p></div><button type="button" class="btn-close" aria-label="Close details" @click="emit('close')"></button></div>
            <div class="card-body px-4 pb-4">
                <div v-if="loading" class="text-center py-5"><span class="spinner-border text-success" role="status"></span><p class="small text-muted mt-3 mb-0">Loading transaction details…</p></div>
                <div v-else-if="error" class="alert-custom alert-custom-danger" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content">{{ error }}</span></div>
                <div v-else-if="transaction">
                    <div class="transaction-time-summary mb-4"><div><small>Actual payment time (EAT)</small><strong>{{ transaction.actual_payment_time }} EAT</strong></div><div><small>System received time (EAT)</small><strong>{{ transaction.system_received_time }} EAT</strong></div></div>
                    <dl class="row transaction-detail-list mb-0">
                        <dt class="col-sm-5">Shortcode Name</dt><dd class="col-sm-7">{{ transaction.shortcode.name || '—' }}</dd>
                        <dt class="col-sm-5">TransactionType</dt><dd class="col-sm-7">{{ transaction.TransactionType }}</dd>
                        <dt class="col-sm-5">TransID</dt><dd class="col-sm-7"><span class="d-inline-flex align-items-center gap-2"><code>{{ transaction.TransID }}</code><button type="button" class="btn btn-sm btn-custom-light py-1 px-2" aria-label="Copy transaction ID" @click="emit('copy', transaction.TransID)"><i class="bi bi-copy"></i></button></span></dd>
                        <dt class="col-sm-5">TransTime (EAT)</dt><dd class="col-sm-7">{{ transaction.TransTime }} EAT</dd>
                        <dt class="col-sm-5">TransAmount</dt><dd class="col-sm-7">{{ transaction.TransAmount }}</dd>
                        <dt class="col-sm-5">BusinessShortCode</dt><dd class="col-sm-7">{{ transaction.BusinessShortCode }}</dd>
                        <dt class="col-sm-5">BillRefNumber</dt><dd class="col-sm-7">{{ display(transaction.BillRefNumber) }}</dd>
                        <dt class="col-sm-5">InvoiceNumber</dt><dd class="col-sm-7">{{ display(transaction.InvoiceNumber) }}</dd>
                        <dt class="col-sm-5">OrgAccountBalance</dt><dd class="col-sm-7">{{ display(transaction.OrgAccountBalance) }}</dd>
                        <dt class="col-sm-5">ThirdPartyTransID</dt><dd class="col-sm-7">{{ display(transaction.ThirdPartyTransID) }}</dd>
                        <dt class="col-sm-5">MSISDN</dt><dd class="col-sm-7"><code class="text-break">{{ display(transaction.MSISDN) }}</code><small class="d-block text-muted">Displayed exactly as stored. No phone-number interpretation is applied.</small></dd>
                        <dt class="col-sm-5">FirstName</dt><dd class="col-sm-7">{{ display(transaction.FirstName) }}</dd>
                    </dl>
                </div>
                <div class="text-end mt-4"><button type="button" class="btn btn-custom-light" @click="emit('close')">Close</button></div>
            </div>
        </section>
    </div>
</template>

<style scoped>
.transaction-modal-backdrop { position: fixed; inset: 0; z-index: 1080; display: flex; justify-content: flex-end; background: rgb(15 23 42 / 55%); }
.transaction-modal { width: min(100%, 640px); height: 100%; overflow-y: auto; border-radius: 0; }
.transaction-time-summary { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; }
.transaction-time-summary > div { display: grid; gap: .3rem; padding: .9rem; border-radius: var(--radius-md); background: #f7faf8; }
.transaction-time-summary small { color: var(--text-muted-green); }
.transaction-time-summary strong { font-size: .86rem; }
.transaction-detail-list dt { color: var(--text-muted-green); font-weight: 600; }
.transaction-detail-list dd { overflow-wrap: anywhere; }
@media (max-width: 575.98px) { .transaction-time-summary { grid-template-columns: 1fr; } .transaction-detail-list dt { margin-bottom: .25rem; } }
</style>
