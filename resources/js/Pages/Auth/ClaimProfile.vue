<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import { Head, Link } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

const props = defineProps({
    sets: Array,
});

const step = ref('search'); // search, verify, complete
const searchQuery = ref('');
const selectedSet = ref('');
const searchResults = ref([]);
const selectedUser = ref(null);
const otp = ref('');
const otpSent = ref(false);
const otpError = ref('');

const form = reactive({
    user_id: '',
    graduating_set_id: '',
    otp: '',
    password: '',
    password_confirmation: '',
    errors: {},
});

// What is in flight, so every button can show it and refuse a second click.
const searching = ref(false);
const sending = ref(false);
const claiming = ref(false);
// The term the shown results belong to. Null until a search has come back, so
// "No profiles found" never appears while someone is still typing.
const searchedFor = ref(null);
const searchError = ref('');
const sendError = ref('');

// All three endpoints answer in JSON, so they are called with fetch.
const postJson = async (url, body) => {
    const token = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '';
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': decodeURIComponent(token),
        },
        body: JSON.stringify(body),
    });

    return { response, data: await response.json().catch(() => ({})) };
};

const failureMessage = (response, data, fallback) => {
    if (response?.status === 429) {
        return data.message && data.message !== 'Too Many Attempts.'
            ? data.message
            : 'Too many attempts. Please wait a minute and try again.';
    }
    if (response?.status === 419) {
        return 'This page has expired. Please reload it and try again.';
    }

    return fallback;
};

const searchProfiles = async () => {
    const term = searchQuery.value.trim();
    if (searching.value) return;
    if (term.length < 2) {
        searchError.value = 'Enter at least 2 characters.';
        return;
    }

    searching.value = true;
    searchError.value = '';
    searchedFor.value = null;
    searchResults.value = [];

    try {
        const { response, data } = await postJson('/api/v1/claim-profile/search', {
            query: term,
            set_id: selectedSet.value || null,
        });
        if (!response.ok) {
            searchError.value = failureMessage(response, data, 'The search did not work. Please try again.');
            return;
        }
        searchResults.value = data.results || [];
        searchedFor.value = term;
    } catch (e) {
        searchError.value = 'We could not reach the server. Check your connection and try again.';
    } finally {
        searching.value = false;
    }
};

// "The Pioneers" says nothing about the year; "Set of 1992" already does.
const setLabel = (s) => (String(s.name).includes(String(s.year)) ? s.name : `${s.name} (${s.year})`);

const selectProfile = (user) => {
    selectedUser.value = user;
    form.user_id = user.id;
    // Starts on the set the record was imported with; the member decides.
    form.graduating_set_id = user.graduating_set?.id || '';
    form.errors = {};
    otp.value = '';
    otpSent.value = false;
    otpError.value = '';
    sendError.value = '';
    step.value = 'verify';
};

const sendOtp = async () => {
    if (sending.value) return;
    sending.value = true;
    sendError.value = '';

    try {
        const { response, data } = await postJson('/api/v1/claim-profile/send-otp', { user_id: selectedUser.value.id });
        if (!response.ok) {
            sendError.value = failureMessage(response, data, 'We could not send the code. Please try again.');
            return;
        }
        otpSent.value = true;
    } catch (e) {
        sendError.value = 'We could not reach the server. Check your connection and try again.';
    } finally {
        sending.value = false;
    }
};

const verifyAndClaim = async () => {
    if (claiming.value) return;
    claiming.value = true;
    otpError.value = '';
    form.errors = {};
    form.otp = otp.value;

    try {
        const { response, data } = await postJson('/claim-profile/verify', {
            user_id: form.user_id,
            otp: form.otp,
            graduating_set_id: form.graduating_set_id || null,
            password: form.password,
            password_confirmation: form.password_confirmation,
        });
        if (response.ok) {
            step.value = 'complete';
            return;
        }
        form.errors = Object.fromEntries(Object.entries(data.errors || {}).map(([key, value]) => [key, value[0]]));
        if (!form.errors.password && !form.errors.graduating_set_id) {
            otpError.value = form.errors.otp || failureMessage(response, data, data.message || 'We could not verify that code.');
        }
    } catch (e) {
        otpError.value = 'We could not reach the server. Check your connection and try again.';
    } finally {
        claiming.value = false;
    }
};
</script>

<template>
    <GuestLayout>
        <Head title="Claim Your Profile" />

        <div class="max-w-lg mx-auto">
            <h1 class="text-2xl font-bold text-center mb-6">Claim Your Profile</h1>
            <p class="text-gray-600 text-center mb-8">We have pre-loaded alumni profiles. Search for yours below.</p>

            <!-- Step 1: Search -->
            <div v-if="step === 'search'" class="space-y-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Search by name or full email address</label>
                    <input v-model="searchQuery" type="text" placeholder="Your name, or your full email address"
                        class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        @keyup.enter="searchProfiles" />
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Graduating Set (optional)</label>
                    <select v-model="selectedSet" class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500">
                        <option value="">All Sets</option>
                        <option v-for="s in sets" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </div>
                <button @click="searchProfiles" :disabled="searching"
                    class="w-full flex items-center justify-center gap-2 bg-accent-500 hover:bg-accent-600 text-white font-bold py-2 px-4 rounded disabled:opacity-70 disabled:cursor-wait">
                    <svg v-if="searching" class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                    {{ searching ? 'Searching…' : 'Search' }}
                </button>
                <p class="text-xs text-gray-400 text-center">Searches are recorded and can be seen by site administrators.</p>

                <p v-if="searchError" role="alert" class="text-sm text-red-500">{{ searchError }}</p>

                <p class="sr-only" role="status">
                    {{ searching ? 'Searching profiles' : searchedFor !== null ? `${searchResults.length} profiles found` : '' }}
                </p>

                <!-- Placeholder rows in the shape of the results to come. -->
                <div v-if="searching" class="mt-6 space-y-3" aria-hidden="true">
                    <div v-for="n in 3" :key="n" class="border rounded-lg p-4 animate-pulse motion-reduce:animate-none">
                        <div class="h-4 w-2/5 rounded bg-gray-200 dark:bg-gray-700"></div>
                        <div class="mt-2 h-3 w-3/5 rounded bg-gray-200 dark:bg-gray-700"></div>
                        <div class="mt-2 h-2 w-1/4 rounded bg-gray-100 dark:bg-gray-700/60"></div>
                    </div>
                </div>

                <div v-if="searchResults.length > 0" class="mt-6 space-y-3">
                    <h3 class="font-medium text-gray-700">Select your profile:</h3>
                    <div v-for="result in searchResults" :key="result.id"
                        @click="selectProfile(result)"
                        class="border rounded-lg p-4 cursor-pointer hover:border-accent-500 hover:bg-accent-50 transition">
                        <div class="font-semibold">{{ result.name }}</div>
                        <div class="text-sm text-gray-500">{{ result.email }}</div>
                        <div v-if="result.graduating_set" class="text-xs text-gray-400">{{ result.graduating_set.name }}</div>
                    </div>
                </div>

                <div v-if="searchedFor !== null && searchResults.length === 0" class="mt-4 text-center text-gray-500">
                    No profiles found for "{{ searchedFor }}". To search by email, type the full address. <Link :href="route('register')" class="text-accent-600 hover:text-accent-700">Register as a new member</Link>
                </div>
            </div>

            <!-- Step 2: Verify -->
            <div v-if="step === 'verify'" class="space-y-4">
                <div class="bg-accent-50 border border-accent-200 rounded-lg p-4">
                    <div class="font-semibold">{{ selectedUser.name }}</div>
                    <div class="text-sm text-gray-500">{{ selectedUser.email }}</div>
                </div>

                <div v-if="!otpSent" class="space-y-2">
                    <button @click="sendOtp" :disabled="sending"
                        class="w-full flex items-center justify-center gap-2 bg-accent-500 hover:bg-accent-600 text-white font-bold py-2 px-4 rounded disabled:opacity-70 disabled:cursor-wait">
                        <svg v-if="sending" class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                        {{ sending ? 'Sending code…' : 'Send Verification Code' }}
                    </button>
                    <p v-if="sendError" role="alert" class="text-sm text-red-500">{{ sendError }}</p>
                </div>

                <div v-else class="space-y-4">
                    <p class="text-sm text-gray-600">A verification code has been sent to {{ selectedUser.email }}</p>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Verification Code</label>
                        <input v-model="otp" type="text" maxlength="6" placeholder="Enter 6-digit code"
                            class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500 text-center text-2xl tracking-widest" />
                        <div v-if="otpError" class="text-red-500 text-sm mt-1">{{ otpError }}</div>
                    </div>
                    <div>
                        <label for="claim-set" class="block text-sm font-medium text-gray-700 mb-1">Which set do you belong to?</label>
                        <select id="claim-set" v-model="form.graduating_set_id"
                            class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500">
                            <option value="" disabled>Choose your set</option>
                            <option v-for="s in sets" :key="s.id" :value="s.id">{{ setLabel(s) }}</option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">
                            We filled this in from the graduation year on your registration form. If you identify with a different set,
                            for example the one you entered school with, choose it here. After this, only an administrator can change it.
                        </p>
                        <div v-if="form.errors.graduating_set_id" class="text-red-500 text-sm mt-1">{{ form.errors.graduating_set_id }}</div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Set Password</label>
                        <PasswordInput v-model="form.password" placeholder="Choose a password"
                            class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500" />
                        <div v-if="form.errors.password" class="text-red-500 text-sm mt-1">{{ form.errors.password }}</div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Confirm Password</label>
                        <PasswordInput v-model="form.password_confirmation" placeholder="Confirm password"
                            class="w-full border-gray-300 rounded-md shadow-sm focus:border-accent-500 focus:ring-accent-500" />
                    </div>
                    <button @click="verifyAndClaim"
                        :disabled="claiming"
                        class="w-full flex items-center justify-center gap-2 bg-green-500 hover:bg-green-600 text-white font-bold py-2 px-4 rounded disabled:opacity-50">
                        <svg v-if="claiming" class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                        {{ claiming ? 'Claiming…' : 'Claim Profile' }}
                    </button>
                </div>

                <button @click="step = 'search'" class="text-sm text-gray-500 hover:text-gray-700">← Back to search</button>
            </div>

            <!-- Step 3: Complete -->
            <div v-if="step === 'complete'" class="text-center py-8">
                <div class="text-6xl mb-4">🎉</div>
                <h2 class="text-xl font-bold mb-2">Profile Claimed!</h2>
                <p class="text-gray-600 mb-6">Your profile has been verified and activated.</p>
                <Link :href="route('dashboard')"
                    class="bg-accent-500 hover:bg-accent-600 text-white font-bold py-2 px-6 rounded inline-block">
                    Go to Dashboard
                </Link>
            </div>
        </div>
    </GuestLayout>
</template>
