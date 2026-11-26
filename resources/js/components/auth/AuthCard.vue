<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { login } from '@/routes';

defineProps<{ title: string; subtitle: string }>();
</script>

<template>
    <div class="login-wrapper auth-page">
        <div class="login-bg-shape login-bg-shape-1"></div>
        <div class="login-bg-shape login-bg-shape-2"></div>
        <section class="login-card">
            <Link :href="login.url()" class="login-brand text-decoration-none"><i class="bi bi-asterisk"></i><span>Advanta Payments</span></Link>
            <h1 class="login-title">{{ title }}</h1>
            <p class="login-subtitle">{{ subtitle }}</p>
            <slot />
        </section>
    </div>
</template>
