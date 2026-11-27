<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { dashboard, logout } from '@/routes';
import { index as shortcodesIndex } from '@/routes/shortcodes';
import { index as transactionsIndex } from '@/routes/transactions';
import { index as stkPushIndex } from '@/routes/stk-push';

const page = usePage<{ auth: { user: { name: string; email: string } } }>();
const sidebarOpen = ref(false);
const profileOpen = ref(false);
const user = page.props.auth.user;
const isDashboardActive = computed(() => page.url.startsWith('/dashboard'));
const isShortcodesActive = computed(() => page.url.startsWith('/shortcodes'));
const isTransactionsActive = computed(() => page.url.startsWith('/transactions'));
const isStkPushActive = computed(() => page.url.startsWith('/stk-push'));
</script>

<template>
    <div class="d-flex">
        <div class="sidebar-overlay" :class="{ 'is-open': sidebarOpen }" @click="sidebarOpen = false"></div>
        <aside id="sidebar" class="sidebar-wrapper" :class="{ 'sidebar-open': sidebarOpen }">
            <Link :href="dashboard.url()" class="sidebar-brand"><i class="bi bi-asterisk"></i><span>Advanta Payments</span></Link>
            <div class="flex-grow-1 overflow-y-auto">
                <div class="sidebar-menu-section"><div class="sidebar-menu-title">Menu</div><ul class="sidebar-menu-list"><li class="sidebar-menu-item"><Link :href="dashboard.url()" class="sidebar-menu-link" :class="{ active: isDashboardActive }"><i class="bi bi-grid-fill"></i><span>Dashboard</span></Link></li><li class="sidebar-menu-item"><Link :href="shortcodesIndex.url()" class="sidebar-menu-link" :class="{ active: isShortcodesActive }"><i class="bi bi-hash"></i><span>Shortcodes</span></Link></li><li class="sidebar-menu-item"><Link :href="transactionsIndex.url()" class="sidebar-menu-link" :class="{ active: isTransactionsActive }"><i class="bi bi-receipt"></i><span>Transactions</span></Link></li><li class="sidebar-menu-item"><Link :href="stkPushIndex.url()" class="sidebar-menu-link" :class="{ active: isStkPushActive }"><i class="bi bi-phone-vibrate"></i><span>STK Push</span></Link></li></ul></div>
            </div>
            <div class="sidebar-profile"><div class="sidebar-profile-img d-grid place-items-center bg-success text-white"><i class="bi bi-person-fill"></i></div><div class="sidebar-profile-info"><div class="sidebar-profile-name">{{ user.name }}</div><div class="sidebar-profile-email">{{ user.email }}</div></div></div>
        </aside>
        <div class="main-wrapper app-content">
            <header class="navbar-custom">
                <div class="navbar-left"><button class="sidebar-toggle-btn me-2" aria-label="Toggle navigation" @click="sidebarOpen = !sidebarOpen"><i class="bi bi-list"></i></button><span class="navbar-context">Administration</span></div>
                <div class="navbar-actions position-relative"><button class="navbar-profile-btn" :aria-expanded="profileOpen" @click="profileOpen = !profileOpen"><span class="navbar-profile-name d-none d-md-inline">{{ user.name }}</span><i class="bi bi-chevron-down navbar-profile-caret"></i></button><ul v-if="profileOpen" class="dropdown-menu dropdown-menu-end dropdown-menu-profile show"><li class="dropdown-header">{{ user.email }}</li><li><hr class="dropdown-divider"></li><li><Link :href="logout.url()" method="post" as="button" class="dropdown-item text-danger"><i class="bi bi-box-arrow-right"></i> Sign out</Link></li></ul></div>
            </header>
            <main class="p-3 p-lg-4"><slot /></main>
        </div>
    </div>
</template>

<style scoped>
@media (max-width: 1199px) { .sidebar-wrapper { transform: translateX(-100%); } .sidebar-wrapper.sidebar-open { transform: translateX(0); } .main-wrapper { margin-left: 0; } }
</style>
