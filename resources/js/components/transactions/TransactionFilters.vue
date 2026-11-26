<script setup lang="ts">
import { reactive, watch } from 'vue';

export type TransactionFilters = {
    shortcode_id: number | null;
    transaction_id: string;
    bill_reference: string;
    transaction_type: string;
    start_date: string;
    start_time: string;
    end_date: string;
    end_time: string;
    per_page: number;
};

type ShortcodeOption = { id: number; name: string; shortcode: string; is_active: boolean };

const props = defineProps<{
    filters: TransactionFilters;
    shortcodes: ShortcodeOption[];
    transactionTypes: string[];
    errors: Record<string, string>;
    processing: boolean;
}>();

const emit = defineEmits<{
    apply: [filters: TransactionFilters];
    reset: [];
}>();

const localFilters = reactive<TransactionFilters>({ ...props.filters });

watch(() => props.filters, (filters) => Object.assign(localFilters, filters), { deep: true });

function submit(): void {
    emit('apply', { ...localFilters });
}
</script>

<template>
    <section class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white border-0 px-3 px-lg-4 pt-4"><div class="d-flex align-items-center gap-2"><i class="bi bi-funnel text-success"></i><h2 class="h6 mb-0">Filter Transactions</h2></div><p class="small text-muted mb-0 mt-1">Payment dates and times use East Africa Time (EAT).</p></div>
        <div class="card-body p-3 p-lg-4">
            <form @submit.prevent="submit">
                <div class="row g-3">
                    <div class="col-12 col-md-6 col-xl-3"><label for="filter-shortcode" class="form-label">Shortcode</label><select id="filter-shortcode" v-model="localFilters.shortcode_id" class="form-select form-select-custom"><option :value="null">All shortcodes</option><option v-for="shortcode in shortcodes" :key="shortcode.id" :value="shortcode.id">{{ shortcode.name }} — {{ shortcode.shortcode }}{{ shortcode.is_active ? '' : ' (Inactive)' }}</option></select><small v-if="errors.shortcode_id" class="text-danger">{{ errors.shortcode_id }}</small></div>
                    <div class="col-12 col-md-6 col-xl-3"><label for="filter-transaction-id" class="form-label">Transaction ID</label><input id="filter-transaction-id" v-model="localFilters.transaction_id" class="form-control form-control-custom" type="search" maxlength="50" placeholder="Exact transaction ID"><small v-if="errors.transaction_id" class="text-danger">{{ errors.transaction_id }}</small></div>
                    <div class="col-12 col-md-6 col-xl-3"><label for="filter-bill-reference" class="form-label">Bill Reference Number</label><input id="filter-bill-reference" v-model="localFilters.bill_reference" class="form-control form-control-custom" type="search" maxlength="100" placeholder="Exact bill reference"><small v-if="errors.bill_reference" class="text-danger">{{ errors.bill_reference }}</small></div>
                    <div class="col-12 col-md-6 col-xl-3"><label for="filter-type" class="form-label">Transaction Type</label><select id="filter-type" v-model="localFilters.transaction_type" class="form-select form-select-custom"><option value="">All transaction types</option><option v-for="type in transactionTypes" :key="type" :value="type">{{ type }}</option></select><small v-if="errors.transaction_type" class="text-danger">{{ errors.transaction_type }}</small></div>
                    <div class="col-6 col-md-3 col-xl-2"><label for="filter-start-date" class="form-label">Start Date (EAT)</label><input id="filter-start-date" v-model="localFilters.start_date" class="form-control form-control-custom" type="date"><small v-if="errors.start_date" class="text-danger">{{ errors.start_date }}</small></div>
                    <div class="col-6 col-md-3 col-xl-2"><label for="filter-start-time" class="form-label">Start Time</label><input id="filter-start-time" v-model="localFilters.start_time" class="form-control form-control-custom" type="time"><small v-if="errors.start_time" class="text-danger">{{ errors.start_time }}</small></div>
                    <div class="col-6 col-md-3 col-xl-2"><label for="filter-end-date" class="form-label">End Date (EAT)</label><input id="filter-end-date" v-model="localFilters.end_date" class="form-control form-control-custom" type="date"><small v-if="errors.end_date" class="text-danger">{{ errors.end_date }}</small></div>
                    <div class="col-6 col-md-3 col-xl-2"><label for="filter-end-time" class="form-label">End Time</label><input id="filter-end-time" v-model="localFilters.end_time" class="form-control form-control-custom" type="time"><small v-if="errors.end_time" class="text-danger">{{ errors.end_time }}</small></div>
                    <div class="col-12 col-md-4 col-xl-2"><label for="filter-page-size" class="form-label">Rows per page</label><select id="filter-page-size" v-model.number="localFilters.per_page" class="form-select form-select-custom"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select><small v-if="errors.per_page" class="text-danger">{{ errors.per_page }}</small></div>
                </div>
                <div class="d-flex flex-wrap justify-content-end gap-2 mt-2"><button type="button" class="btn btn-custom-light" :disabled="processing" @click="emit('reset')"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset Filters</button><button type="submit" class="btn btn-custom-primary" :disabled="processing"><span v-if="processing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="bi bi-funnel me-1"></i>{{ processing ? 'Applying…' : 'Apply Filters' }}</button></div>
            </form>
        </div>
    </section>
</template>
