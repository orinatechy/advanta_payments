<script setup lang="ts">
import { formatMoney } from '@/lib/formatMoney';

defineProps<{ totalTransactions: number; totalCollections: string }>();
</script>

<template>
    <div class="row g-3 mb-4">
        <div class="col-12 col-md-6">
            <section class="card border-0 shadow-sm h-100"><div class="card-body d-flex align-items-center gap-3"><div class="transaction-summary-icon"><i class="bi bi-receipt"></i></div><div><p class="text-muted small mb-1">Total Transactions</p><p class="h4 mb-0">{{ totalTransactions.toLocaleString() }}</p></div></div></section>
        </div>
        <div class="col-12 col-md-6">
            <section class="card border-0 shadow-sm h-100"><div class="card-body d-flex align-items-center gap-3"><div class="transaction-summary-icon"><i class="bi bi-cash-stack"></i></div><div><p class="text-muted small mb-1">Total Collections</p><p class="h4 mb-0">{{ formatMoney(totalCollections) }}</p></div></div></section>
        </div>
    </div>
</template>

<style scoped>
.transaction-summary-icon { display: grid; place-items: center; width: 52px; height: 52px; border-radius: 16px; background: var(--brand-lime-translucent); color: var(--brand-forest-medium); font-size: 1.35rem; flex: 0 0 auto; }
</style>
