<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import CaptchaField from '@/Components/CaptchaField.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ canResetPassword: Boolean, status: String, loginCodeEnabled: Boolean });

const captcha = ref(null);
const form = useForm({ email: '', password: '', captcha_id: '', captcha_answer: '' });

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
        onError: () => captcha.value?.refresh(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Sign In" />

        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-gray-100 dark:border-gray-700 p-8">
            <div class="text-center mb-8">
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Welcome back</h1>
                <p class="text-sm text-gray-500 mt-1">Sign in to your alumni account</p>
            </div>

            <div v-if="status" class="mb-4 bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-300 text-sm rounded-lg px-4 py-3">
                {{ status }}
            </div>

            <form @submit.prevent="submit" class="space-y-5">
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Email address</label>
                    <input v-model="form.email" type="email" autocomplete="email"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                        required autofocus placeholder="you@example.com" />
                    <p v-if="form.errors.email" class="mt-1 text-xs text-red-500">{{ form.errors.email }}</p>
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Password</label>
                        <Link v-if="canResetPassword" :href="route('password.request')" class="text-xs text-accent-600 hover:text-accent-700 font-medium">
                            Forgot your password?
                        </Link>
                    </div>
                    <PasswordInput v-model="form.password" autocomplete="current-password"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                        required placeholder="••••••••" />
                    <p v-if="form.errors.password" class="mt-1 text-xs text-red-500">{{ form.errors.password }}</p>
                </div>

                <CaptchaField ref="captcha" form="login" v-model:id="form.captcha_id" v-model:answer="form.captcha_answer" :error="form.errors.captcha_answer" />

                <button type="submit"
                    class="w-full bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2.5 px-4 rounded-lg transition disabled:opacity-60"
                    :disabled="form.processing">
                    {{ form.processing ? 'Signing in…' : 'Sign In' }}
                </button>
            </form>

            <div v-if="loginCodeEnabled" class="mt-5">
                <div class="flex items-center gap-3 text-xs text-gray-400 dark:text-gray-500 mb-5">
                    <span class="flex-1 border-t border-gray-200 dark:border-gray-700"></span>or<span class="flex-1 border-t border-gray-200 dark:border-gray-700"></span>
                </div>
                <Link :href="route('login-code.show')"
                    class="block w-full text-center border border-accent-500 text-accent-600 dark:text-accent-400 hover:bg-accent-50 dark:hover:bg-gray-700 font-semibold py-2.5 px-4 rounded-lg transition">
                    Email me a sign-in code
                </Link>
                <p class="mt-2 text-xs text-center text-gray-500 dark:text-gray-400">No password needed. Handy if you've forgotten yours.</p>
            </div>

            <div class="mt-6 space-y-2 text-center text-sm text-gray-500 dark:text-gray-400">
                <p>
                    Don't have an account?
                    <Link :href="route('register')" class="text-accent-600 hover:text-accent-700 font-medium">Join the network</Link>
                </p>
                <p>
                    Have a pre-loaded profile?
                    <Link :href="route('claim-profile.show')" class="text-accent-600 hover:text-accent-700 font-medium">Claim it here</Link>
                </p>
            </div>
        </div>
    </GuestLayout>
</template>
