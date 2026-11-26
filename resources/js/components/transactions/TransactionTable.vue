<script setup lang="ts">
import { formatMoney } from '@/lib/formatMoney';

export type TransactionRow = {
    id: number;
    transaction_id: string;
    shortcode: { id: number; name: string; value: string };
    customer_name: string | null;
    bill_reference: string | null;
    transaction_type: string;
    amount: string;
    payment_time: string;
};

defineProps<{ transactions: TransactionRow[]; isLoading: boolean; totalTransactions: number }>();
const emit = defineEmits<{ details: [transaction: TransactionRow]; copy: [value: string] }>();

function display(value: string | null): string {
    return value === null || value === '' ? '—' : value;
}
</script>

<template>
    <section class="card border-0 shadow-sm">
        <div class="card-header bg-white border-0 px-3 px-lg-4 pt-4 d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="h6 mb-1">Payment Transactions</h2><p class="small text-muted mb-0">{{ totalTransactions.toLocaleString() }} matching transactions</p></div><span class="small text-muted">Payment time shown in EAT</span></div>
        <div class="card-body p-0 position-relative">
            <div v-if="isLoading" class="transaction-loading" role="status"><span class="spinner-border spinner-border-sm text-success me-2"></span>Loading transactions…</div>
            <div class="table-responsive">
                <table class="table table-custom align-middle mb-0">
                    <thead><tr><th>Transaction ID</th><th>Shortcode</th><th>Customer Name</th><th>Bill Reference</th><th>Transaction Type</th><th class="text-end">Amount</th><th>Payment Time (EAT)</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                        <tr v-for="transaction in transactions" :key="transaction.id">
                            <td><div class="d-flex align-items-center gap-2"><code class="text-break">{{ transaction.transaction_id }}</code><button type="button" class="btn btn-sm btn-custom-light py-1 px-2" title="Copy transaction ID" :aria-label="`Copy transaction ID ${transaction.transaction_id}`" @click="emit('copy', transaction.transaction_id)"><i class="bi bi-copy"></i></button></div></td>
                            <td><span class="fw-semibold">{{ transaction.shortcode.name }}</span><small class="d-block text-muted">{{ transaction.shortcode.value }}</small></td>
                            <td>{{ display(transaction.customer_name) }}</td><td>{{ display(transaction.bill_reference) }}</td><td>{{ transaction.transaction_type }}</td>
                            <td class="text-end fw-semibold text-nowrap">{{ formatMoney(transaction.amount) }}</td><td class="text-nowrap">{{ transaction.payment_time }}</td>
                            <td class="text-end"><button type="button" class="btn btn-sm btn-custom-light" :aria-label="`View details for ${transaction.transaction_id}`" title="View details" @click="emit('details', transaction)"><i class="bi bi-eye"></i><span class="d-none d-lg-inline ms-1">Details</span></button></td>
                        </tr>
                        <tr v-if="transactions.length === 0 && !isLoading"><td colspan="8"><div class="empty-state py-5"><div class="dashboard-empty-icon"><i class="bi bi-receipt"></i></div><h3 class="h6">No transactions found</h3><p class="mb-0">Try adjusting the filters or check back when payments have been received.</p></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="transactions.length > 0" class="d-flex justify-content-between align-items-center p-3 border-top gap-3"><small class="text-muted">Showing {{ transactions.length }} transaction{{ transactions.length === 1 ? '' : 's' }} on this page</small><div class="d-flex gap-2"><slot name="pagination" /></div></div>
        </div>
    </section>
</template>

<style scoped>
.transaction-loading { position: absolute; z-index: 2; inset: 0 0 auto; display: flex; align-items: center; justify-content: center; padding: .8rem; background: rgb(255 255 255 / 92%); color: var(--text-muted-green); font-size: .85rem; }
</style>
