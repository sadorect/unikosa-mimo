<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import CaptchaField from '@/Components/CaptchaField.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    sentTo: String,
    email: String,
    minutes: Number,
    digits: Number,
    status: String,
});

const inputClass = 'w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition';

// Step 1: ask for a code.
const captcha = ref(null);
const request = useForm({ email: props.email || '', captcha_id: '', captcha_answer: '' });
const send = () => {
    request.post(route('login-code.send'), {
        preserveScroll: true,
        onError: () => captcha.value?.refresh(),
    });
};

// Step 2: type the code.
const entry = useForm({ code: '' });
const verify = () => {
    entry.post(route('login-code.verify'), {
        preserveScroll: true,
        onError: () => entry.reset('code'),
    });
};
const onCodeInput = (e) => {
    entry.code = e.target.value.replace(/\D/g, '').slice(0, props.digits);
    if (entry.code.length === props.digits && !entry.processing) verify();
};

// "Send a new code" waits a minute so people don't cancel a code that is still on its way.
// Inertia reuses this component when step 1 turns into step 2, so start the wait on a new status.
const wait = ref(props.status ? 60 : 0);
watch(() => props.status, (status) => { if (status) wait.value = 60; });
let timer = null;
onMounted(() => {
    timer = setInterval(() => { if (wait.value > 0) wait.value--; }, 1000);
});
onBeforeUnmount(() => clearInterval(timer));

const resend = useForm({ email: '', captcha_id: '', captcha_answer: '' });
const resendCaptcha = ref(null);
const sendAgain = () => {
    resend.email = props.sentTo;
    resend.post(route('login-code.send'), {
        preserveScroll: true,
        onSuccess: () => { wait.value = 60; entry.reset(); },
        onError: () => resendCaptcha.value?.refresh(),
    });
};

const startOver = () => router.post(route('login-code.restart'));
</script>

<template>
    <GuestLayout>
        <Head title="Sign in with a code" />

        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-gray-100 dark:border-gray-700 p-8">
            <div class="text-center mb-8">
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Sign in with a code</h1>
                <p class="text-sm text-gray-500 mt-1">No password needed: we'll email you a one-time code</p>
            </div>

            <!-- Step 1 -->
            <form v-if="!sentTo" @submit.prevent="send" class="space-y-5">
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Email address</label>
                    <input v-model="request.email" type="email" autocomplete="email" :class="inputClass"
                        required autofocus placeholder="you@example.com" />
                    <p v-if="request.errors.email" class="mt-1 text-xs text-red-500">{{ request.errors.email }}</p>
                </div>

                <CaptchaField ref="captcha" form="login" v-model:id="request.captcha_id" v-model:answer="request.captcha_answer" :error="request.errors.captcha_answer" />

                <button type="submit" :disabled="request.processing"
                    class="w-full bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2.5 px-4 rounded-lg transition disabled:opacity-60">
                    {{ request.processing ? 'Sending…' : 'Email me a code' }}
                </button>
            </form>

            <!-- Step 2 -->
            <div v-else class="space-y-5">
                <div v-if="status" class="bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-300 text-sm rounded-lg px-4 py-3">
                    {{ status }}
                </div>
                <p v-else class="text-sm text-gray-600 dark:text-gray-300">
                    Enter the code we emailed to <span class="font-medium break-all">{{ sentTo }}</span>.
                </p>

                <form @submit.prevent="verify" class="space-y-4">
                    <div>
                        <label for="code" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ digits }}-digit code</label>
                        <input id="code" :value="entry.code" @input="onCodeInput" type="text" inputmode="numeric"
                            autocomplete="one-time-code" :maxlength="digits" required autofocus
                            :class="[inputClass, 'text-center text-2xl tracking-[0.5em] font-semibold']" placeholder="••••••" />
                        <p v-if="entry.errors.code" class="mt-1 text-xs text-red-500">{{ entry.errors.code }}</p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">The code expires {{ minutes }} minutes after it was sent and works only in this browser.</p>
                    </div>

                    <button type="submit" :disabled="entry.processing || entry.code.length !== digits"
                        class="w-full bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2.5 px-4 rounded-lg transition disabled:opacity-60">
                        {{ entry.processing ? 'Checking…' : 'Sign in' }}
                    </button>
                </form>

                <div class="border-t border-gray-100 dark:border-gray-700 pt-4 space-y-3 text-sm">
                    <p class="text-gray-500 dark:text-gray-400">Nothing arrived? Check your spam folder.</p>
                    <form @submit.prevent="sendAgain" class="space-y-3">
                        <CaptchaField v-if="wait === 0" ref="resendCaptcha" form="login" v-model:id="resend.captcha_id" v-model:answer="resend.captcha_answer" :error="resend.errors.captcha_answer" />
                        <p v-if="resend.errors.email" class="text-xs text-red-500">{{ resend.errors.email }}</p>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <button type="submit" :disabled="wait > 0 || resend.processing"
                                class="text-accent-600 hover:text-accent-700 font-medium disabled:text-gray-400 disabled:cursor-not-allowed">
                                {{ wait > 0 ? `Send a new code in ${wait}s` : (resend.processing ? 'Sending…' : 'Send a new code') }}
                            </button>
                            <button type="button" @click="startOver" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                                Use a different email
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="mt-6 text-center text-sm text-gray-500 dark:text-gray-400">
                <Link :href="route('login')" class="text-accent-600 hover:text-accent-700 font-medium">Sign in with your password instead</Link>
            </div>
        </div>
    </GuestLayout>
</template>
