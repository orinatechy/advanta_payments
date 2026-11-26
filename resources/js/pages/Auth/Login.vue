<script setup lang="ts">
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AuthCard from '@/components/auth/AuthCard.vue';
import { store } from '@/routes/login';

const showPassword = ref(false);
const form = useForm({ email: '', password: '' });

function submit() {
    form.post(store.url(), { onFinish: () => form.reset('password') });
}
</script>

<template>
    <AuthCard title="Sign in" subtitle="Please sign in to access your dashboard">
        <form @submit.prevent="submit" novalidate>
            <div v-if="form.errors.email === 'The provided credentials are incorrect.'" class="alert-custom alert-custom-danger py-2" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content">{{ form.errors.email }}</span></div>
            <div class="login-form-group">
                <label class="login-form-label" for="email">Email address</label>
                <div class="login-input-group"><i class="bi bi-envelope input-icon"></i><input id="email" v-model="form.email" class="login-input" type="email" autocomplete="username" placeholder="name@company.com" required></div>
                <span v-if="form.errors.email && form.errors.email !== 'The provided credentials are incorrect.'" class="auth-error">{{ form.errors.email }}</span>
            </div>
            <div class="login-form-group">
                <label class="login-form-label" for="password">Password</label>
                <div class="login-input-group"><i class="bi bi-shield-lock input-icon"></i><input id="password" v-model="form.password" class="login-input login-input-password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" required><button class="password-toggle-btn" type="button" :aria-label="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword"><i :class="showPassword ? 'bi bi-eye-slash' : 'bi bi-eye'"></i></button></div>
                <span v-if="form.errors.password" class="auth-error">{{ form.errors.password }}</span>
            </div>
            <button type="submit" class="btn-login" :disabled="form.processing"><span>{{ form.processing ? 'Signing in…' : 'Sign In' }}</span><i v-if="!form.processing" class="bi bi-arrow-right"></i><span v-else class="spinner-border spinner-border-sm" aria-hidden="true"></span></button>
        </form>
    </AuthCard>
</template>
