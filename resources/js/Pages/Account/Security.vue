<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps({ enabled: Boolean, pending: Boolean });

const busy = ref(false);
const code = ref('');
const codeError = ref('');
const failure = ref('');
const qrSvg = ref('');
const secretKey = ref('');
const recoveryCodes = ref([]);
const flashError = computed(() => usePage().props.flash?.error);

const getJson = async (name) => {
    const response = await fetch(route(name), {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!response.ok) throw new Error(response.status);
    return response.json();
};

// Setup details are fetched only while setting up, never sent with the page.
const loadSetup = async () => {
    try {
        const [qr, key] = await Promise.all([getJson('two-factor.qr-code'), getJson('two-factor.secret-key')]);
        qrSvg.value = qr.svg;
        secretKey.value = key.secretKey;
    } catch (e) {
        failure.value = 'We could not load the setup code. Reload the page to try again.';
    }
};

const showRecoveryCodes = async () => {
    try {
        recoveryCodes.value = await getJson('two-factor.recovery-codes');
    } catch (e) {
        failure.value = 'We could not load your recovery codes. Reload the page to try again.';
    }
};

onMounted(() => props.pending && loadSetup());
watch(() => props.pending, (pending) => pending && loadSetup());

const visit = (method, name, options = {}) => {
    busy.value = true;
    failure.value = '';
    // router.visit, because post() and delete() take their arguments differently.
    router.visit(route(name), {
        method,
        preserveScroll: true,
        preserveState: true,
        ...options,
        onFinish: () => (busy.value = false),
    });
};

const enable = () => visit('post', 'two-factor.enable');

const confirm = () => {
    busy.value = true;
    codeError.value = '';
    router.post(route('two-factor.confirm'), { code: code.value }, {
        errorBag: 'confirmTwoFactorAuthentication',
        preserveScroll: true,
        onSuccess: () => {
            code.value = '';
            showRecoveryCodes();
        },
        onError: (errors) => (codeError.value = errors.code || 'That code did not work.'),
        onFinish: () => (busy.value = false),
    });
};

const regenerate = () => {
    if (!window.confirm('Your current recovery codes will stop working. Continue?')) return;
    visit('post', 'two-factor.regenerate-recovery-codes', { onSuccess: showRecoveryCodes });
};

const disable = () => {
    if (!window.confirm('Turn off two-factor authentication?')) return;
    visit('delete', 'two-factor.disable', { onSuccess: () => (recoveryCodes.value = []) });
};

const primary = 'bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2 px-5 rounded-lg transition disabled:opacity-60';
const secondary = 'border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 font-medium py-2 px-4 rounded-lg disabled:opacity-60';
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head title="Security" />
        <template #header><h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Security</h2></template>

        <div class="py-10">
            <div class="max-w-2xl mx-auto px-4 sm:px-6">
                <p v-if="flashError" role="alert" class="mb-4 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 p-3 text-sm text-amber-800 dark:text-amber-300">{{ flashError }}</p>

                <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6 sm:p-8 space-y-5">
                    <div>
                        <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">Two-factor authentication</h3>
                        <p class="text-sm text-gray-500 mt-1">
                            {{ enabled ? 'On. Signing in asks for a code from your authenticator app.' : 'Off. Turn it on to ask for a code from your phone when you sign in.' }}
                        </p>
                    </div>

                    <p v-if="failure" role="alert" class="text-sm text-red-500">{{ failure }}</p>

                    <button v-if="!enabled && !pending" type="button" :class="primary" :disabled="busy" @click="enable">
                        {{ busy ? 'Starting…' : 'Set up two-factor' }}
                    </button>

                    <form v-if="pending" class="space-y-4" @submit.prevent="confirm">
                        <p class="text-sm text-gray-700 dark:text-gray-300">Scan this with an authenticator app, then enter the 6-digit code it shows.</p>
                        <div v-if="qrSvg" class="inline-block bg-white p-3 rounded-lg" v-html="qrSvg"></div>
                        <p v-else class="text-sm text-gray-500 animate-pulse">Loading setup code…</p>
                        <p v-if="secretKey" class="text-sm text-gray-500">Can't scan? Enter this key: <code class="break-all">{{ secretKey }}</code></p>
                        <div>
                            <label for="code" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Code</label>
                            <input id="code" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required
                                class="w-40 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2 text-center tracking-widest" />
                            <p v-if="codeError" class="mt-1 text-xs text-red-500">{{ codeError }}</p>
                        </div>
                        <div class="flex flex-wrap gap-3">
                            <button type="submit" :class="primary" :disabled="busy">Confirm and turn on</button>
                            <button type="button" :class="secondary" :disabled="busy" @click="disable">Cancel</button>
                        </div>
                    </form>

                    <div v-if="enabled" class="space-y-4">
                        <div v-if="recoveryCodes.length">
                            <p class="text-sm text-gray-700 dark:text-gray-300">Save these recovery codes somewhere safe. Each works once if you lose your phone.</p>
                            <ul class="mt-2 grid sm:grid-cols-2 gap-1 rounded-lg bg-gray-100 dark:bg-gray-700 p-4 font-mono text-sm text-gray-800 dark:text-gray-100">
                                <li v-for="item in recoveryCodes" :key="item">{{ item }}</li>
                            </ul>
                        </div>
                        <div class="flex flex-wrap gap-3">
                            <button v-if="!recoveryCodes.length" type="button" :class="secondary" @click="showRecoveryCodes">Show recovery codes</button>
                            <button type="button" :class="secondary" :disabled="busy" @click="regenerate">New recovery codes</button>
                            <button type="button" class="text-red-600 font-medium py-2 px-4" :disabled="busy" @click="disable">Turn off</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthLayout>
</template>
