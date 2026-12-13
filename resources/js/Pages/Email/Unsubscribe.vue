<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    firstName: String,
    category: String,
    label: String,
    canChoose: Boolean,
    action: String,
    done: { type: String, default: null },
});

const busy = ref(false);
const confirm = (scope) => {
    busy.value = true;
    router.post(props.action, { scope }, { onFinish: () => (busy.value = false) });
};
</script>

<template>
    <GuestLayout>
        <Head title="Email settings" />

        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-lg border border-gray-100 dark:border-gray-700 p-8 text-center">
            <template v-if="done">
                <h1 class="text-xl font-bold text-gray-900 dark:text-white">Done</h1>
                <p class="text-sm text-gray-600 dark:text-gray-300 mt-3" v-if="done === 'all'">
                    We will not send you any more of these emails. Sign-in codes and receipts still reach you if you use the site.
                </p>
                <p class="text-sm text-gray-600 dark:text-gray-300 mt-3" v-else>
                    You will no longer get {{ label }}.
                </p>
                <p v-if="canChoose" class="text-sm text-gray-500 mt-4">
                    Change your mind any time in your
                    <Link href="/profile#email-settings" class="text-accent-600 hover:underline">email settings</Link>.
                </p>
            </template>

            <template v-else>
                <h1 class="text-xl font-bold text-gray-900 dark:text-white">Hello {{ firstName }}</h1>
                <p class="text-sm text-gray-600 dark:text-gray-300 mt-3">
                    Stop {{ label }}?
                </p>
                <div class="mt-6 flex flex-col gap-3">
                    <button type="button" :disabled="busy" @click="confirm('category')"
                        class="bg-accent-500 hover:bg-accent-600 text-white font-semibold py-2.5 px-5 rounded-lg transition disabled:opacity-60">
                        {{ canChoose ? 'Stop ' + label : 'Stop these emails' }}
                    </button>
                    <button v-if="canChoose" type="button" :disabled="busy" @click="confirm('all')"
                        class="border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 font-medium py-2.5 px-5 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 transition disabled:opacity-60">
                        Stop all emails except sign-in codes and receipts
                    </button>
                </div>
            </template>
        </div>
    </GuestLayout>
</template>
