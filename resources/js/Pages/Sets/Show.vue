<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import Breadcrumb from '@/Components/Breadcrumb.vue';
import Celebrations from '@/Components/Celebrations.vue';
import Pagination from '@/Components/Pagination.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    set: Object,
    members: Object,
    progress: { type: Object, default: () => ({ joined: 0, total: 0 }) },
    mayRemind: { type: Boolean, default: false },
    celebrations: { type: Array, default: () => [] },
});

const percent = computed(() => (props.progress.total ? Math.round((props.progress.joined / props.progress.total) * 100) : 0));
const sending = ref(null);

const remind = (member) => {
    sending.value = member.id;
    router.post(route('sets.remind', { set: props.set.id, member: member.id }), {}, {
        preserveScroll: true,
        onFinish: () => (sending.value = null),
    });
};
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head :title="set.name" />
        <template #header>
            <Breadcrumb :items="[{ label: 'Sets', href: route('sets.index') }, { label: set.name }]" />
        </template>
        <div class="py-12">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6 mb-6">
                    <h1 class="text-3xl font-bold text-accent-500 mb-2">{{ set.name }}</h1>
                    <p class="text-gray-600 dark:text-gray-400">{{ set.description }}</p>
                    <div v-if="set.rep" class="mt-3 text-sm text-gray-500">
                        Representative: <span class="font-medium text-gray-700 dark:text-gray-300">{{ set.rep.name }}</span>
                    </div>
                    <div v-if="progress.total" class="mt-4">
                        <div class="flex justify-between text-sm text-gray-600 dark:text-gray-400 mb-1">
                            <span>{{ progress.joined }} of {{ progress.total }} have joined</span>
                            <span>{{ percent }}%</span>
                        </div>
                        <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-700 overflow-hidden">
                            <div class="h-2 bg-accent-500 rounded-full" :style="{ width: percent + '%' }"></div>
                        </div>
                        <p v-if="mayRemind && progress.joined < progress.total" class="mt-2 text-xs text-gray-500">
                            Classmates marked "Not joined yet" have a profile waiting for them. Tap Remind and we will email them for you.
                        </p>
                    </div>
                </div>
                <div v-if="$page.props.flash?.success" class="mb-6 rounded-lg bg-green-50 dark:bg-green-900/20 text-green-800 dark:text-green-300 text-sm px-4 py-3">{{ $page.props.flash.success }}</div>
                <div v-if="$page.props.flash?.error" class="mb-6 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300 text-sm px-4 py-3">{{ $page.props.flash.error }}</div>
                <Celebrations :items="celebrations" title="Celebrations in this set" class="mb-6" />
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100 mb-4">Members</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div v-for="member in members.data" :key="member.id"
                        class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-4 flex items-center gap-3">
                        <div class="w-10 h-10 shrink-0 rounded-full bg-accent-100 dark:bg-accent-900/30 flex items-center justify-center text-accent-600 font-bold">
                            {{ member.name.charAt(0) }}
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="font-medium text-gray-900 dark:text-gray-100 text-sm truncate">{{ member.name }}</div>
                            <div v-if="member.account_claimed === false" class="text-xs text-gray-400">Not joined yet</div>
                            <div v-else class="text-xs text-gray-500">{{ member.profession || 'Alumni' }}</div>
                        </div>
                        <button v-if="member.can_remind" type="button" @click="remind(member)" :disabled="sending === member.id"
                            class="shrink-0 text-xs font-medium text-accent-600 border border-accent-300 dark:border-accent-700 rounded-lg px-2.5 py-1 hover:bg-accent-50 dark:hover:bg-accent-900/20 disabled:opacity-60">
                            {{ sending === member.id ? 'Sending…' : 'Remind' }}
                        </button>
                    </div>
                </div>

                <Pagination :paginator="members" />
            </div>
        </div>
    </AuthLayout>
</template>
