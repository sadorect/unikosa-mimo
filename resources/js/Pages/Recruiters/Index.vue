<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import Breadcrumb from '@/Components/Breadcrumb.vue';
import MemberBadges from '@/Components/MemberBadges.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    sets: { type: Array, default: () => [] },
    tiers: { type: Array, default: () => [] },
    me: { type: Object, required: true },
});

const setId = ref(props.filters.set_id ?? '');
watch(setId, (value) => {
    router.get(route('recruiters'), value ? { set_id: value } : {}, { preserveState: true, preserveScroll: true, replace: true });
});

const medal = (rank) => ({ 1: '🥇', 2: '🥈', 3: '🥉' }[rank] ?? null);
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head title="Top recruiters" />
        <template #header>
            <Breadcrumb :items="[{ label: 'Directory', href: route('directory') }, { label: 'Top recruiters' }]" />
        </template>

        <div class="py-12">
            <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
                <!-- Your standing -->
                <div class="bg-white dark:bg-gray-800 rounded-xl p-6 shadow-sm">
                    <h1 class="text-xl font-bold text-gray-900 dark:text-gray-100">Top recruiters</h1>
                    <p class="text-sm text-gray-500 mt-1">
                        Members who brought classmates onto the platform. Only invitees whose membership was approved count.
                    </p>

                    <div class="mt-5 rounded-lg bg-accent-50 dark:bg-accent-900/20 p-4 flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm text-gray-800 dark:text-gray-200">
                                You have brought in <strong>{{ me.brought_in }}</strong> {{ me.brought_in === 1 ? 'classmate' : 'classmates' }}.
                                <span v-if="me.next">{{ me.next.needed }} more to reach {{ me.next.name }} {{ me.next.icon }}.</span>
                                <span v-else>You hold the top badge. Thank you!</span>
                            </p>
                            <MemberBadges :badges="me.badges" class="mt-2" />
                            <p v-if="!me.on_board" class="text-xs text-gray-500 mt-2">
                                You are not shown on this board.
                                <Link :href="route('profile.edit') + '#privacy'" class="text-accent-600 hover:underline">Switch it on in your privacy settings</Link>.
                            </p>
                        </div>
                        <Link :href="route('dashboard') + '#invite'"
                            class="shrink-0 bg-accent-500 hover:bg-accent-600 text-white text-sm font-semibold px-4 py-2 rounded-lg transition">
                            Invite a classmate
                        </Link>
                    </div>

                    <ul class="mt-5 grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <li v-for="tier in tiers" :key="tier.key"
                            class="rounded-lg border border-gray-100 dark:border-gray-700 p-3 text-center">
                            <div class="text-2xl" aria-hidden="true">{{ tier.icon }}</div>
                            <div class="text-sm font-semibold text-gray-900 dark:text-gray-100 mt-1">{{ tier.name }}</div>
                            <div class="text-xs text-gray-500">{{ tier.threshold }} {{ tier.threshold === 1 ? 'classmate' : 'classmates' }}</div>
                        </li>
                    </ul>
                </div>

                <!-- The board -->
                <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3 p-4 border-b border-gray-100 dark:border-gray-700">
                        <h2 class="font-semibold text-gray-900 dark:text-gray-100">Leaderboard</h2>
                        <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                            <span>Set</span>
                            <select v-model="setId"
                                class="border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg text-sm py-1.5">
                                <option value="">All sets</option>
                                <option v-for="set in sets" :key="set.id" :value="set.id">{{ set.name }}</option>
                            </select>
                        </label>
                    </div>

                    <ol v-if="rows.length" class="divide-y divide-gray-100 dark:divide-gray-700">
                        <li v-for="row in rows" :key="row.id" class="flex items-center gap-3 px-4 py-3">
                            <span class="w-8 text-center font-semibold text-gray-500 dark:text-gray-400 shrink-0">
                                <span v-if="medal(row.rank)" class="text-xl" :aria-label="`Place ${row.rank}`">{{ medal(row.rank) }}</span>
                                <span v-else>{{ row.rank }}</span>
                            </span>
                            <img v-if="row.avatar" :src="row.avatar" :alt="row.name" class="w-10 h-10 rounded-full object-cover shrink-0" />
                            <div v-else class="w-10 h-10 rounded-full bg-accent-100 dark:bg-accent-900/30 text-accent-600 font-bold flex items-center justify-center shrink-0">
                                {{ row.name.charAt(0) }}
                            </div>
                            <div class="min-w-0 flex-1">
                                <Link :href="route('members.show', row.id)" class="font-medium text-gray-900 dark:text-gray-100 hover:text-accent-600 truncate block">
                                    {{ row.name }}
                                </Link>
                                <div class="text-xs text-gray-500 truncate">{{ row.set }}</div>
                            </div>
                            <MemberBadges :badges="row.badges" compact class="shrink-0" />
                            <span class="shrink-0 text-right">
                                <span class="text-lg font-bold text-gray-900 dark:text-gray-100">{{ row.brought_in }}</span>
                                <span class="block text-[11px] text-gray-500">brought in</span>
                            </span>
                        </li>
                    </ol>
                    <p v-else class="p-6 text-sm text-gray-500 text-center">
                        Nobody is on the board{{ filters.set_id ? ' for this set' : '' }} yet. Members choose to appear here in their privacy settings.
                    </p>
                </div>
            </div>
        </div>
    </AuthLayout>
</template>
