<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import CaptchaField from '@/Components/CaptchaField.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    sets: { type: Array, default: () => [] },
    chapters: { type: Array, default: () => [] },
    preselectedSet: { type: Number, default: null },
    inviterName: { type: String, default: null },
    inviterSetId: { type: Number, default: null },
});

const captcha = ref(null);
const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    phone: '',
    graduating_set_id: props.sets.some((s) => s.id === props.preselectedSet) ? props.preselectedSet : '',
    chapter_id: '',
    captcha_id: '',
    captcha_answer: '',
    set_confirmed: false,
});

// Invite links start on the inviter's set. Keeping it must be a deliberate
// "yes, that's my set", so classmates from other years don't land in it.
const keepsInvitersSet = computed(() => props.inviterName && props.inviterSetId
    && Number(form.graduating_set_id) === props.inviterSetId);
const invitersSetName = computed(() => props.sets.find((s) => s.id === props.inviterSetId)?.name);

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
        onError: () => captcha.value?.refresh(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Join the Network" />

        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-gray-100 dark:border-gray-700 p-8">
            <div class="text-center mb-8">
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Create your account</h1>
                <p class="text-sm text-gray-500 mt-1">Join the {{ $page.props.settings?.site_name || 'UNIKOSA' }} alumni network</p>
                <p v-if="inviterName" class="mt-3 text-sm text-accent-700 dark:text-accent-300 bg-accent-50 dark:bg-accent-900/20 rounded-lg px-3 py-2">
                    {{ inviterName }} invited you.
                </p>
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    Filled in the alumni registration form? Your profile may already exist:
                    <Link :href="route('claim-profile.show')" class="text-accent-600 hover:underline">claim it instead</Link>.
                </p>
            </div>

            <form @submit.prevent="submit" class="space-y-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Full name</label>
                    <input v-model="form.name" type="text" autocomplete="name"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                        required autofocus placeholder="Your full name" />
                    <p v-if="form.errors.name" class="mt-1 text-xs text-red-500">{{ form.errors.name }}</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Email address</label>
                    <input v-model="form.email" type="email" autocomplete="email"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                        required placeholder="you@example.com" />
                    <p v-if="form.errors.email" class="mt-1 text-xs text-red-500">{{ form.errors.email }}</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Phone <span class="text-gray-400 font-normal">(optional)</span></label>
                    <input v-model="form.phone" type="tel"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                        placeholder="+234 800 0000 000" />
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Graduating set</label>
                    <select v-model="form.graduating_set_id" required
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition">
                        <option value="" disabled>Select your graduating set</option>
                        <option v-for="set in sets" :key="set.id" :value="set.id">{{ set.name }}</option>
                    </select>
                    <div v-if="keepsInvitersSet" class="mt-2 rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 px-3 py-2">
                        <p class="text-sm text-amber-900 dark:text-amber-200">
                            This is {{ inviterName }}'s set. Only keep {{ invitersSetName }} if you graduated in that year too; otherwise choose your own year above.
                        </p>
                        <label class="mt-2 flex items-start gap-2 text-sm font-medium text-gray-900 dark:text-gray-100">
                            <input v-model="form.set_confirmed" type="checkbox" class="mt-0.5 rounded border-gray-300 text-accent-600 focus:ring-accent-500" />
                            <span>Yes, {{ invitersSetName }} is my graduating set</span>
                        </label>
                        <p v-if="form.errors.set_confirmed" class="mt-1 text-xs text-red-500">{{ form.errors.set_confirmed }}</p>
                    </div>
                    <p v-if="form.errors.graduating_set_id" class="mt-1 text-xs text-red-500">{{ form.errors.graduating_set_id }}</p>
                    <p v-else class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        Your set's coordinator reviews and approves your membership, so please pick the right year.
                    </p>
                </div>

                <div v-if="chapters.length">
                    <label for="chapter" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Chapter <span class="text-gray-400 font-normal">(optional)</span></label>
                    <select id="chapter" v-model="form.chapter_id"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition">
                        <option value="">No chapter</option>
                        <option v-for="chapter in chapters" :key="chapter.id" :value="chapter.id">{{ chapter.name }}</option>
                    </select>
                    <p v-if="form.errors.chapter_id" class="mt-1 text-xs text-red-500">{{ form.errors.chapter_id }}</p>
                    <p v-else class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        Once your account is approved, only an administrator can change your set or chapter.
                    </p>
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Password</label>
                        <PasswordInput v-model="form.password" autocomplete="new-password"
                            class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                            required placeholder="••••••••" />
                        <p v-if="form.errors.password" class="mt-1 text-xs text-red-500">{{ form.errors.password }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Confirm</label>
                        <PasswordInput v-model="form.password_confirmation" autocomplete="new-password"
                            class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-accent-500 focus:border-transparent transition"
                            required placeholder="••••••••" />
                    </div>
                </div>

                <div class="bg-accent-50 dark:bg-accent-900/20 border border-accent-200 dark:border-accent-800 rounded-lg p-3 text-xs text-accent-800 dark:text-accent-300">
                    Your registration will be reviewed by your set's coordinator or an administrator before your profile
                    becomes visible in the directory. We'll email you once it has been reviewed.
                </div>

                <CaptchaField ref="captcha" form="register" v-model:id="form.captcha_id" v-model:answer="form.captcha_answer" :error="form.errors.captcha_answer" />

                <button type="submit"
                    class="w-full bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2.5 px-4 rounded-lg transition disabled:opacity-60"
                    :disabled="form.processing">
                    {{ form.processing ? 'Creating account…' : 'Create Account' }}
                </button>
            </form>

            <p class="mt-6 text-center text-sm text-gray-500 dark:text-gray-400">
                Already have an account?
                <Link :href="route('login')" class="text-accent-600 hover:text-accent-700 font-medium">Sign in</Link>
            </p>
        </div>
    </GuestLayout>
</template>
