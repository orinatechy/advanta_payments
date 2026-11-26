<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AuthCard from '@/components/auth/AuthCard.vue';
import { resend, verify } from '@/routes/otp';
import { login } from '@/routes';

const props = defineProps<{ email: string; resendAvailableAt: number }>();
const page = usePage<{ flash: { status?: string } }>();
const digits = ref(['', '', '', '', '', '']);
const inputs = ref<HTMLInputElement[]>([]);
const remaining = ref(0);
let timer: number;
const code = computed(() => digits.value.join(''));
const form = useForm({ code: '' });
const resendForm = useForm({});

onMounted(() => {
    remaining.value = Math.max(0, props.resendAvailableAt - Math.floor(Date.now() / 1000));
    inputs.value[0]?.focus();
    timer = window.setInterval(() => { remaining.value = Math.max(0, props.resendAvailableAt - Math.floor(Date.now() / 1000)); }, 1000);
});
onUnmounted(() => window.clearInterval(timer));

function onInput(index: number, event: Event) {
    const input = event.target as HTMLInputElement;
    const value = input.value.replace(/\D/g, '');
    if (value.length > 1) {
        const pasted = value.slice(0, 6);
        digits.value = [...pasted, ...Array(6 - pasted.length).fill('')];
        inputs.value[Math.min(pasted.length, 5)]?.focus();
    } else {
        digits.value[index] = value;
        if (value && index < 5) inputs.value[index + 1]?.focus();
    }
}

function onKeydown(index: number, event: KeyboardEvent) {
    if (event.key === 'Backspace' && !digits.value[index] && index > 0) inputs.value[index - 1]?.focus();
}

function onPaste(event: ClipboardEvent) {
    const pasted = event.clipboardData?.getData('text').replace(/\D/g, '').slice(0, 6) ?? '';
    if (!pasted) return;
    event.preventDefault();
    digits.value = [...pasted, ...Array(6 - pasted.length).fill('')];
    inputs.value[Math.min(pasted.length, 5)]?.focus();
}

function submit() { form.code = code.value; form.post(verify.url()); }
</script>

<template>
    <AuthCard title="Verify your email" :subtitle="`Enter the six-digit code sent to ${email}`">
        <form @submit.prevent="submit">
            <div v-if="page.props.flash.status" class="alert-custom alert-custom-success py-2" role="status"><i class="bi bi-check-circle alert-custom-icon"></i><span class="alert-custom-content">{{ page.props.flash.status }}</span></div>
            <div class="otp-inputs" @paste="onPaste">
                <input v-for="(_, index) in digits" :key="index" ref="inputs" v-model="digits[index]" class="otp-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" :aria-label="`Digit ${index + 1}`" @input="onInput(index, $event)" @keydown="onKeydown(index, $event)">
            </div>
            <div v-if="form.errors.code" class="alert-custom alert-custom-danger py-2" role="alert"><i class="bi bi-exclamation-circle alert-custom-icon"></i><span class="alert-custom-content text-center">{{ form.errors.code }}</span></div>
            <button type="submit" class="btn-login" :disabled="form.processing || code.length !== 6"><span>{{ form.processing ? 'Verifying…' : 'Verify code' }}</span><span v-if="form.processing" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-arrow-right"></i></button>
        </form>
        <div class="text-center mt-4 small" style="color:var(--text-muted-green)"><button type="button" class="btn btn-link p-0" :disabled="remaining > 0 || resendForm.processing" @click="resendForm.post(resend.url())">{{ resendForm.processing ? 'Sending…' : 'Resend code' }}</button><span v-if="remaining > 0"> in {{ Math.floor(remaining / 60) }}:{{ String(remaining % 60).padStart(2, '0') }}</span></div>
        <div class="text-center mt-3"><Link :href="login.url()" class="small" style="color:var(--text-muted-green)"><i class="bi bi-arrow-left me-1"></i>Back to sign in</Link></div>
    </AuthCard>
</template>
