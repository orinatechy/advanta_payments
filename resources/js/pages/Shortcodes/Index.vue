<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import { index as shortcodesIndex, regeneratePassword, status as updateStatus, store, update } from '@/routes/shortcodes';
import { index as transactionsIndex } from '@/routes/transactions';

type TransactionType = '' | 'CustomerPayBillOnline' | 'CustomerBuyGoodsOnline';
type MpesaEnvironment = 'production' | 'sandbox';
type Shortcode = {
    id: number;
    name: string;
    shortcode: string;
    username: string;
    is_active: boolean;
    stk_push_enabled: boolean;
    transaction_type: Exclude<TransactionType, ''> | null;
    party_b: string;
    mpesa_environment: MpesaEnvironment;
    consumer_key_configured: boolean;
    consumer_secret_configured: boolean;
    passkey_configured: boolean;
    created_at: string | null;
};
type PaginationLink = { url: string | null; label: string; active: boolean };
type PaginatedShortcodes = { data: Shortcode[]; links: PaginationLink[]; current_page: number; last_page: number; total: number; from: number | null; to: number | null };
type Credentials = { name: string; shortcode: string; username: string; password: string };
type PageProps = { shortcodes: PaginatedShortcodes; filters: { search: string; status: string }; flash?: { credentials?: Credentials; status?: string } };

const props = defineProps<PageProps>();
const page = usePage<PageProps>();
const search = ref(props.filters.search);
const selectedStatus = ref(props.filters.status);
const activeModal = ref<'create' | 'view' | 'edit' | 'regenerate' | 'credentials' | null>(null);
const selectedShortcode = ref<Shortcode | null>(null);
const copied = ref<'username' | 'password' | 'credentials' | null>(null);
const createForm = useForm({
    name: '',
    shortcode: '',
    stk_push_enabled: false,
    consumer_key: '',
    consumer_secret: '',
    passkey: '',
    transaction_type: '' as TransactionType,
    party_b: '',
    mpesa_environment: 'production' as MpesaEnvironment,
});
const editForm = useForm({
    name: '',
    stk_push_enabled: false,
    consumer_key: '',
    consumer_secret: '',
    passkey: '',
    transaction_type: '' as TransactionType,
    party_b: '',
    mpesa_environment: 'production' as MpesaEnvironment,
});
const statusForm = useForm({ is_active: false });
const credentialData = ref<Credentials | null>(null);

watch(() => createForm.shortcode, (shortcode, previousShortcode) => {
    if (!createForm.party_b || createForm.party_b === previousShortcode) {
        createForm.party_b = shortcode;
    }
});

watch(() => page.flash.credentials, (value) => {
    const credentials = value as Credentials | undefined;
    credentialData.value = credentials ?? null;
    if (credentials) {
        activeModal.value = 'credentials';
        copied.value = null;
    }
}, { immediate: true });

function applyFilters(): void {
    router.get(shortcodesIndex.url(), { search: search.value || undefined, status: selectedStatus.value }, { preserveState: true, preserveScroll: true, replace: true });
}

function openEdit(shortcode: Shortcode): void {
    selectedShortcode.value = shortcode;
    editForm.name = shortcode.name;
    editForm.stk_push_enabled = shortcode.stk_push_enabled;
    editForm.consumer_key = '';
    editForm.consumer_secret = '';
    editForm.passkey = '';
    editForm.transaction_type = shortcode.transaction_type ?? '';
    editForm.party_b = shortcode.party_b || shortcode.shortcode;
    editForm.mpesa_environment = shortcode.mpesa_environment ?? 'production';
    editForm.clearErrors();
    activeModal.value = 'edit';
}

function submitCreate(): void {
    if (!createForm.party_b) {
        createForm.party_b = createForm.shortcode;
    }

    createForm.post(store.url(), {
        onSuccess: () => { createForm.reset(); },
    });
}

function submitEdit(): void {
    if (!selectedShortcode.value) return;
    if (!editForm.party_b) {
        editForm.party_b = selectedShortcode.value.shortcode;
    }
    editForm.patch(update.url(selectedShortcode.value.id), { onSuccess: () => { activeModal.value = null; } });
}

function submitStatus(shortcode: Shortcode): void {
    statusForm.is_active = !shortcode.is_active;
    statusForm.patch(updateStatus.url(shortcode.id), { preserveScroll: true });
}

function confirmRegenerate(): void {
    if (!selectedShortcode.value) return;
    router.post(regeneratePassword.url(selectedShortcode.value.id));
}

async function copyCredential(field: 'username' | 'password' | 'credentials'): Promise<void> {
    const credentials = credentialData.value;
    const value = field === 'credentials'
        ? credentials ? `Username: ${credentials.username}\nPassword: ${credentials.password}` : null
        : credentials?.[field];
    if (!value) return;
    await navigator.clipboard.writeText(value);
    copied.value = field;
}

function closeModal(): void {
    activeModal.value = null;
    selectedShortcode.value = null;
    copied.value = null;
    credentialData.value = null;
    router.flash('credentials', null);
}

const selectedName = computed(() => selectedShortcode.value?.name ?? '');
</script>

<template>
    <AdminLayout>
        <div class="page-header mb-4 d-flex flex-wrap align-items-start justify-content-between gap-3">
            <div><h1 class="page-title">Shortcodes</h1><p class="page-subtitle">Manage shortcode access credentials.</p></div>
            <button type="button" class="btn btn-custom-primary" @click="createForm.clearErrors(); activeModal = 'create'"><i class="bi bi-plus-lg me-2"></i>Add Shortcode</button>
        </div>

        <div v-if="page.props.flash?.status" class="alert-custom alert-custom-success mb-3" role="status"><i class="bi bi-check-circle alert-custom-icon"></i><span class="alert-custom-content">{{ page.props.flash.status }}</span></div>

        <section class="card border-0 shadow-sm">
            <div class="card-body p-3 p-lg-4">
                <form class="row g-3 align-items-end mb-4" @submit.prevent="applyFilters">
                    <div class="col-12 col-md-7"><label for="shortcode-search" class="form-label">Search</label><input id="shortcode-search" v-model="search" class="form-control form-control-custom" type="search" placeholder="Name, shortcode or username" @keyup.enter="applyFilters"></div>
                    <div class="col-8 col-md-3"><label for="shortcode-status" class="form-label">Status</label><select id="shortcode-status" v-model="selectedStatus" class="form-select form-select-custom"><option value="all">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                    <div class="col-4 col-md-2 d-grid"><button type="submit" class="btn btn-custom-secondary"><i class="bi bi-search me-1"></i>Filter</button></div>
                </form>

                <div class="table-responsive">
                    <table class="table table-custom align-middle mb-0">
                        <thead><tr><th>Name</th><th>Shortcode</th><th>Username</th><th>Status</th><th>STK Push</th><th>Created</th><th class="text-end">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="item in shortcodes.data" :key="item.id">
                                <td class="fw-semibold">{{ item.name }}</td><td>{{ item.shortcode }}</td><td><code>{{ item.username }}</code></td>
                                <td><span class="status-badge" :class="item.is_active ? 'status-badge-success' : 'status-badge-muted'">{{ item.is_active ? 'Active' : 'Inactive' }}</span></td>
                                <td><span class="status-badge" :class="item.stk_push_enabled ? 'status-badge-success' : 'status-badge-muted'">{{ item.stk_push_enabled ? 'Enabled' : 'Disabled' }}</span></td>
                                <td>{{ item.created_at || '—' }}</td>
                                <td><div class="d-flex justify-content-end gap-1 flex-wrap">
                                    <button type="button" class="btn btn-sm btn-custom-light" aria-label="View shortcode" title="View" @click="selectedShortcode = item; activeModal = 'view'"><i class="bi bi-eye"></i></button>
                                    <button type="button" class="btn btn-sm btn-custom-light" aria-label="Edit shortcode" title="Edit" @click="openEdit(item)"><i class="bi bi-pencil"></i></button>
                                    <button type="button" class="btn btn-sm btn-custom-light" aria-label="Regenerate password" title="Regenerate password" @click="selectedShortcode = item; activeModal = 'regenerate'"><i class="bi bi-arrow-repeat"></i></button>
                                    <button type="button" class="btn btn-sm btn-custom-light" :aria-label="item.is_active ? 'Deactivate shortcode' : 'Activate shortcode'" :title="item.is_active ? 'Deactivate' : 'Activate'" @click="submitStatus(item)"><i :class="item.is_active ? 'bi bi-pause-circle' : 'bi bi-play-circle'"></i></button>
                                    <Link class="btn btn-sm btn-custom-light" :href="transactionsIndex.url({ query: { shortcode_id: item.id } })" :aria-label="`View transactions for ${item.name}`" title="View transactions"><i class="bi bi-receipt"></i></Link>
                                </div></td>
                            </tr>
                            <tr v-if="shortcodes.data.length === 0"><td colspan="7" class="text-center py-5"><div class="dashboard-empty-icon mx-auto mb-3"><i class="bi bi-hash"></i></div><h2 class="h6 mb-1">No shortcodes found</h2><p class="text-muted mb-0">Add a shortcode to create its API credentials.</p></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mt-4">
                    <small class="text-muted">Showing {{ shortcodes.from ?? 0 }}–{{ shortcodes.to ?? 0 }} of {{ shortcodes.total }}</small>
                    <nav v-if="shortcodes.last_page > 1" aria-label="Shortcode pages"><ul class="pagination pagination-sm mb-0"><li v-for="(link, index) in shortcodes.links" :key="index" class="page-item" :class="{ active: link.active, disabled: !link.url }"><button class="page-link" type="button" :disabled="!link.url" @click="link.url && router.visit(link.url, { preserveScroll: true })" v-html="link.label"></button></li></ul></nav>
                </div>
            </div>
        </section>

        <div v-if="activeModal" class="shortcode-modal-backdrop" @click.self="closeModal">
            <section class="card border-0 shadow-lg shortcode-modal" role="dialog" aria-modal="true" :aria-label="activeModal === 'create' ? 'Add shortcode' : 'Shortcode details'">
                <div class="card-header bg-white border-0 d-flex align-items-center justify-content-between pt-4 px-4"><h2 class="h5 mb-0">{{ activeModal === 'create' ? 'Add shortcode' : activeModal === 'edit' ? 'Edit shortcode' : activeModal === 'view' ? 'Shortcode details' : activeModal === 'regenerate' ? 'Regenerate password' : 'Credentials created' }}</h2><button type="button" class="btn-close" aria-label="Close" @click="closeModal"></button></div>
                <div class="card-body px-4 pb-4">
                    <form v-if="activeModal === 'create'" @submit.prevent="submitCreate">
                        <div class="mb-3"><label class="form-label" for="new-name">Shortcode Name</label><input id="new-name" v-model="createForm.name" class="form-control form-control-custom" maxlength="120" required autocomplete="off"><div v-if="createForm.errors.name" class="text-danger small mt-1">{{ createForm.errors.name }}</div></div>
                        <div class="mb-3"><label class="form-label" for="new-shortcode">Shortcode Value</label><input id="new-shortcode" v-model="createForm.shortcode" class="form-control form-control-custom" maxlength="64" required autocomplete="off"><div v-if="createForm.errors.shortcode" class="text-danger small mt-1">{{ createForm.errors.shortcode }}</div><small class="text-muted">Keep the shortcode value as supplied by your provider.</small></div>
                        <fieldset class="border rounded p-3 mb-3">
                            <legend class="float-none w-auto px-2 h6 mb-0">M-Pesa STK Push</legend>
                            <div class="form-check form-switch mb-3">
                                <input id="new-stk-push-enabled" v-model="createForm.stk_push_enabled" class="form-check-input" type="checkbox">
                                <label class="form-check-label" for="new-stk-push-enabled">Enable STK Push</label>
                            </div>
                            <p class="small text-muted">Credentials are optional while STK Push is disabled. They are encrypted when saved.</p>
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label" for="new-consumer-key">Consumer Key</label>
                                    <input id="new-consumer-key" v-model="createForm.consumer_key" class="form-control form-control-custom" type="text" autocomplete="off">
                                    <div v-if="createForm.errors.consumer_key" class="text-danger small mt-1">{{ createForm.errors.consumer_key }}</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="new-consumer-secret">Consumer Secret</label>
                                    <input id="new-consumer-secret" v-model="createForm.consumer_secret" class="form-control form-control-custom" type="password" autocomplete="new-password">
                                    <div v-if="createForm.errors.consumer_secret" class="text-danger small mt-1">{{ createForm.errors.consumer_secret }}</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="new-passkey">Passkey</label>
                                    <input id="new-passkey" v-model="createForm.passkey" class="form-control form-control-custom" type="password" autocomplete="new-password">
                                    <div v-if="createForm.errors.passkey" class="text-danger small mt-1">{{ createForm.errors.passkey }}</div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="new-transaction-type">Transaction Type</label>
                                    <select id="new-transaction-type" v-model="createForm.transaction_type" class="form-select form-select-custom">
                                        <option value="">Select transaction type</option>
                                        <option value="CustomerPayBillOnline">CustomerPayBillOnline</option>
                                        <option value="CustomerBuyGoodsOnline">CustomerBuyGoodsOnline</option>
                                    </select>
                                    <div v-if="createForm.errors.transaction_type" class="text-danger small mt-1">{{ createForm.errors.transaction_type }}</div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="new-party-b">PartyB</label>
                                    <input id="new-party-b" v-model="createForm.party_b" class="form-control form-control-custom" type="text" maxlength="30">
                                    <div v-if="createForm.errors.party_b" class="text-danger small mt-1">{{ createForm.errors.party_b }}</div>
                                    <small class="text-muted">Defaults to the shortcode value; override if required.</small>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="new-mpesa-environment">Environment</label>
                                    <select id="new-mpesa-environment" v-model="createForm.mpesa_environment" class="form-select form-select-custom">
                                        <option value="production">Production</option>
                                        <option value="sandbox">Sandbox</option>
                                    </select>
                                    <div v-if="createForm.errors.mpesa_environment" class="text-danger small mt-1">{{ createForm.errors.mpesa_environment }}</div>
                                </div>
                            </div>
                        </fieldset>
                        <div class="d-flex justify-content-end gap-2 mt-4"><button type="button" class="btn btn-custom-light" @click="closeModal">Cancel</button><button type="submit" class="btn btn-custom-primary" :disabled="createForm.processing"><span v-if="createForm.processing" class="spinner-border spinner-border-sm me-2"></span>{{ createForm.processing ? 'Creating…' : 'Create shortcode' }}</button></div>
                    </form>

                    <form v-else-if="activeModal === 'edit' && selectedShortcode" @submit.prevent="submitEdit">
                        <p class="text-muted">Update the display name and STK Push settings. The shortcode value and username remain unchanged.</p>
                        <div class="mb-3">
                            <label class="form-label" for="edit-name">Shortcode Name</label>
                            <input id="edit-name" v-model="editForm.name" class="form-control form-control-custom" maxlength="120" required>
                            <div v-if="editForm.errors.name" class="text-danger small mt-1">{{ editForm.errors.name }}</div>
                        </div>
                        <fieldset class="border rounded p-3 mb-3">
                            <legend class="float-none w-auto px-2 h6 mb-0">M-Pesa STK Push</legend>
                            <div class="form-check form-switch mb-3">
                                <input id="edit-stk-push-enabled" v-model="editForm.stk_push_enabled" class="form-check-input" type="checkbox">
                                <label class="form-check-label" for="edit-stk-push-enabled">Enable STK Push</label>
                            </div>
                            <p class="small text-muted">Leave credential fields blank to keep the saved values. Credentials are never displayed.</p>
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label" for="edit-consumer-key">Consumer Key</label>
                                    <input id="edit-consumer-key" v-model="editForm.consumer_key" class="form-control form-control-custom" type="text" autocomplete="off" :placeholder="selectedShortcode.consumer_key_configured ? 'Configured; leave blank to keep' : 'Not configured'">
                                    <small v-if="selectedShortcode.consumer_key_configured" class="text-muted">Consumer Key is configured.</small>
                                    <div v-if="editForm.errors.consumer_key" class="text-danger small mt-1">{{ editForm.errors.consumer_key }}</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="edit-consumer-secret">Consumer Secret</label>
                                    <input id="edit-consumer-secret" v-model="editForm.consumer_secret" class="form-control form-control-custom" type="password" autocomplete="new-password" :placeholder="selectedShortcode.consumer_secret_configured ? 'Configured; leave blank to keep' : 'Not configured'">
                                    <small v-if="selectedShortcode.consumer_secret_configured" class="text-muted">Consumer Secret is configured.</small>
                                    <div v-if="editForm.errors.consumer_secret" class="text-danger small mt-1">{{ editForm.errors.consumer_secret }}</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="edit-passkey">Passkey</label>
                                    <input id="edit-passkey" v-model="editForm.passkey" class="form-control form-control-custom" type="password" autocomplete="new-password" :placeholder="selectedShortcode.passkey_configured ? 'Configured; leave blank to keep' : 'Not configured'">
                                    <small v-if="selectedShortcode.passkey_configured" class="text-muted">Passkey is configured.</small>
                                    <div v-if="editForm.errors.passkey" class="text-danger small mt-1">{{ editForm.errors.passkey }}</div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="edit-transaction-type">Transaction Type</label>
                                    <select id="edit-transaction-type" v-model="editForm.transaction_type" class="form-select form-select-custom">
                                        <option value="">Select transaction type</option>
                                        <option value="CustomerPayBillOnline">CustomerPayBillOnline</option>
                                        <option value="CustomerBuyGoodsOnline">CustomerBuyGoodsOnline</option>
                                    </select>
                                    <div v-if="editForm.errors.transaction_type" class="text-danger small mt-1">{{ editForm.errors.transaction_type }}</div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="edit-party-b">PartyB</label>
                                    <input id="edit-party-b" v-model="editForm.party_b" class="form-control form-control-custom" type="text" maxlength="30">
                                    <div v-if="editForm.errors.party_b" class="text-danger small mt-1">{{ editForm.errors.party_b }}</div>
                                    <small class="text-muted">Defaults to the shortcode value; override if required.</small>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="edit-mpesa-environment">Environment</label>
                                    <select id="edit-mpesa-environment" v-model="editForm.mpesa_environment" class="form-select form-select-custom">
                                        <option value="production">Production</option>
                                        <option value="sandbox">Sandbox</option>
                                    </select>
                                    <div v-if="editForm.errors.mpesa_environment" class="text-danger small mt-1">{{ editForm.errors.mpesa_environment }}</div>
                                </div>
                            </div>
                        </fieldset>
                        <div class="d-flex justify-content-end gap-2 mt-4"><button type="button" class="btn btn-custom-light" @click="closeModal">Cancel</button><button type="submit" class="btn btn-custom-primary" :disabled="editForm.processing">Save changes</button></div>
                    </form>

                    <div v-else-if="activeModal === 'view' && selectedShortcode"><dl class="row mb-0"><dt class="col-4">Name</dt><dd class="col-8">{{ selectedShortcode.name }}</dd><dt class="col-4">Shortcode</dt><dd class="col-8">{{ selectedShortcode.shortcode }}</dd><dt class="col-4">Username</dt><dd class="col-8"><code>{{ selectedShortcode.username }}</code></dd><dt class="col-4">Status</dt><dd class="col-8">{{ selectedShortcode.is_active ? 'Active' : 'Inactive' }}</dd><dt class="col-4">STK Push</dt><dd class="col-8">{{ selectedShortcode.stk_push_enabled ? 'Enabled' : 'Disabled' }}</dd><dt class="col-4">M-Pesa Environment</dt><dd class="col-8">{{ selectedShortcode.mpesa_environment }}</dd><dt class="col-4">Created</dt><dd class="col-8">{{ selectedShortcode.created_at || '—' }}</dd><dt class="col-4">Password</dt><dd class="col-8 text-muted">Hidden for security</dd></dl><div class="text-end mt-4"><button type="button" class="btn btn-custom-light" @click="closeModal">Close</button></div></div>

                    <div v-else-if="activeModal === 'regenerate'"><p>Generate a new password for <strong>{{ selectedName }}</strong>? The current password will stop working immediately.</p><div class="d-flex justify-content-end gap-2 mt-4"><button type="button" class="btn btn-custom-light" @click="closeModal">Cancel</button><button type="button" class="btn btn-custom-primary" @click="confirmRegenerate">Regenerate password</button></div></div>

                    <div v-else-if="activeModal === 'credentials' && credentialData"><div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-2"></i>Save these credentials securely. The password will not be displayed again after closing this dialog.</div><p class="mb-1"><strong>{{ credentialData.name }}</strong> <span class="text-muted">({{ credentialData.shortcode }})</span></p><label class="form-label mt-3">Username</label><div class="input-group"><input class="form-control form-control-custom" :value="credentialData.username" readonly><button type="button" class="btn btn-custom-secondary" @click="copyCredential('username')"><i class="bi bi-copy me-1"></i>{{ copied === 'username' ? 'Copied' : 'Copy Username' }}</button></div><label class="form-label mt-3">Password</label><div class="input-group"><input class="form-control form-control-custom" :value="credentialData.password" readonly><button type="button" class="btn btn-custom-secondary" @click="copyCredential('password')"><i class="bi bi-copy me-1"></i>{{ copied === 'password' ? 'Copied' : 'Copy Password' }}</button></div><div class="d-flex flex-wrap justify-content-end gap-2 mt-4"><button type="button" class="btn btn-custom-light" @click="copyCredential('credentials')"><i class="bi bi-copy me-1"></i>{{ copied === 'credentials' ? 'Credentials Copied' : 'Copy Credentials' }}</button><button type="button" class="btn btn-custom-primary" @click="closeModal">Done</button></div></div>
                </div>
            </section>
        </div>
    </AdminLayout>
</template>

<style scoped>
.shortcode-modal-backdrop { position: fixed; inset: 0; z-index: 1080; display: flex; align-items: center; justify-content: center; padding: 1rem; overflow-y: auto; background: rgb(15 23 42 / 55%); }
.shortcode-modal { width: min(100%, 560px); max-height: calc(100vh - 2rem); overflow-y: auto; }
@media (max-width: 575.98px) { .shortcode-modal-backdrop { align-items: flex-end; padding: .5rem; } .shortcode-modal { max-height: calc(100vh - 1rem); } }
</style>
