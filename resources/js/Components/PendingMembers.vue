<script setup>
import { ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

defineProps({
    members: { type: Array, required: true },
    total: { type: Number, required: true },
});

const page = usePage();
const busy = ref(null);
// The member whose rejection is waiting to be confirmed.
const confirming = ref(null);

const decide = (member, decision) => {
    if (busy.value) return;
    busy.value = member.id;
    router.post(route(`members.review.${decision}`, member.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = null;
            confirming.value = null;
        },
    });
};
</script>

<template>
    <section id="pending-approvals" class="scroll-mt-24 bg-white dark:bg-gray-800 rounded-2xl shadow-sm p-6">
        <h3 class="font-semibold text-gray-900 dark:text-gray-100">
            Members awaiting approval <span v-if="total" class="text-purple-600">({{ total }})</span>
        </h3>

        <p v-if="page.props.flash?.success" role="status" class="mt-3 rounded-lg bg-green-50 dark:bg-green-900/20 px-3 py-2 text-sm text-green-800 dark:text-green-300">
            {{ page.props.flash.success }}
        </p>
        <p v-if="page.props.flash?.error" role="alert" class="mt-3 rounded-lg bg-yellow-50 dark:bg-yellow-900/20 px-3 py-2 text-sm text-yellow-800 dark:text-yellow-300">
            {{ page.props.flash.error }}
        </p>

        <ul v-if="members.length" class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
            <li v-for="member in members" :key="member.id" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <p class="font-medium text-gray-900 dark:text-gray-100 break-words">{{ member.name }}</p>
                    <p class="text-sm text-gray-500 break-all">{{ member.email }}</p>
                    <p class="text-xs text-gray-500">
                        {{ member.set || 'No set' }}<span v-if="member.chapter"> · {{ member.chapter }}</span> · registered {{ member.registered }}
                    </p>
                    <p v-if="member.joined" class="text-xs text-gray-500">How they joined: {{ member.joined }}</p>
                </div>
                <div v-if="confirming === member.id" class="shrink-0" role="group" :aria-label="`Confirm rejecting ${member.name}`">
                    <p class="mb-2 text-sm text-gray-700 dark:text-gray-300">Reject this request? They will be emailed.</p>
                    <div class="flex gap-2 sm:justify-end">
                        <button type="button" :disabled="busy !== null" @click="decide(member, 'reject')" :aria-label="`Yes, reject ${member.name}`"
                            class="min-h-10 flex-1 sm:flex-none rounded-lg bg-red-700 hover:bg-red-800 px-4 text-sm font-semibold text-white disabled:opacity-50">
                            Yes, reject
                        </button>
                        <button type="button" :disabled="busy !== null" @click="confirming = null"
                            class="min-h-10 flex-1 sm:flex-none rounded-lg border border-gray-300 dark:border-gray-600 px-4 text-sm font-semibold text-gray-700 dark:text-gray-300 disabled:opacity-50">
                            Cancel
                        </button>
                    </div>
                </div>
                <div v-else class="flex shrink-0 gap-2">
                    <button type="button" :disabled="busy !== null" @click="decide(member, 'approve')" :aria-label="`Approve ${member.name}`"
                        class="min-h-10 flex-1 sm:flex-none rounded-lg bg-green-700 hover:bg-green-800 px-4 text-sm font-semibold text-white disabled:opacity-50">
                        Approve
                    </button>
                    <button type="button" :disabled="busy !== null" @click="confirming = member.id" :aria-label="`Reject ${member.name}`"
                        class="min-h-10 flex-1 sm:flex-none rounded-lg border border-red-300 dark:border-red-700 px-4 text-sm font-semibold text-red-700 dark:text-red-300 hover:bg-red-50 dark:hover:bg-red-900/20 disabled:opacity-50">
                        Reject
                    </button>
                </div>
            </li>
        </ul>
        <p v-else class="mt-3 text-sm text-gray-500">Nobody is waiting for approval.</p>

        <p v-if="total > members.length" class="mt-3 text-sm text-gray-500">
            Showing the {{ members.length }} who have waited longest. The rest appear as you work through these.
        </p>
    </section>
</template>
