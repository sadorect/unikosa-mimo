<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import Breadcrumb from '@/Components/Breadcrumb.vue';
import MemberStrip from '@/Components/MemberStrip.vue';
import MemberBadges from '@/Components/MemberBadges.vue';
import { Head } from '@inertiajs/vue3';
import { formatDate } from '@/lib/date';

const props = defineProps({ member: Object, relatedMembers: { type: Array, default: () => [] } });
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head :title="member.name" />
        <template #header>
            <Breadcrumb :items="[{ label: 'Directory', href: route('directory') }, { label: member.name }]" />
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6">
                    <div class="flex items-center justify-between gap-4 flex-wrap">
                        <div class="flex items-center gap-4">
                            <img v-if="member.avatar" :src="member.avatar" class="w-16 h-16 rounded-full object-cover" />
                            <div v-else class="w-16 h-16 rounded-full bg-accent-100 dark:bg-accent-900/30 flex items-center justify-center text-accent-600 font-bold text-2xl">
                                {{ member.name.charAt(0) }}
                            </div>
                            <div>
                                <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">{{ member.name }}</h1>
                                <p v-if="member.profession" class="text-gray-500">{{ member.profession }}</p>
                                <MemberBadges v-if="member.badges?.length" :badges="member.badges" class="mt-2" />
                            </div>
                        </div>
                        <Link v-if="$page.props.auth.user.id !== member.id" :href="route('messages.show', member.id)"
                            class="inline-flex items-center gap-1.5 bg-accent-500 hover:bg-accent-600 text-white text-sm font-medium px-4 py-2 rounded-lg transition">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" /></svg>
                            Send Message
                        </Link>
                    </div>

                    <div v-if="member.services" class="mt-6 rounded-lg border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-900/20 p-4">
                        <h2 class="text-xs font-semibold uppercase tracking-wide text-emerald-700 dark:text-emerald-300">Available for hire</h2>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <span v-for="category in member.services.categories" :key="category"
                                class="text-xs font-medium px-2.5 py-1 rounded-full bg-white dark:bg-gray-800 text-emerald-800 dark:text-emerald-200">{{ category }}</span>
                        </div>
                        <p class="mt-3 text-sm text-gray-800 dark:text-gray-200 whitespace-pre-line break-words">{{ member.services.description }}</p>
                        <p v-if="member.services.areas" class="mt-2 text-sm text-gray-600 dark:text-gray-400">Works in {{ member.services.areas }}</p>
                        <a v-if="member.services.portfolio_url" :href="member.services.portfolio_url" target="_blank" rel="noopener noreferrer nofollow"
                            class="mt-2 inline-block text-sm text-accent-600 hover:text-accent-700 break-all">View portfolio</a>
                    </div>

                    <p v-if="member.bio" class="mt-6 text-gray-700 dark:text-gray-300">{{ member.bio }}</p>

                    <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                        <div v-if="member.graduating_set">
                            <dt class="font-medium text-gray-500">Set</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ member.graduating_set.name }}</dd>
                        </div>
                        <div v-if="member.chapter">
                            <dt class="font-medium text-gray-500">Chapter</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ member.chapter.name }}</dd>
                        </div>
                        <div v-if="member.city || member.country">
                            <dt class="font-medium text-gray-500">Location</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ member.city ? member.city + ', ' : '' }}{{ member.country }}</dd>
                        </div>
                        <div v-if="member.email">
                            <dt class="font-medium text-gray-500">Email</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ member.email }}</dd>
                        </div>
                        <div v-if="member.phone">
                            <dt class="font-medium text-gray-500">Phone</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ member.phone }}</dd>
                        </div>
                        <div v-if="member.date_of_birth">
                            <dt class="font-medium text-gray-500">Date of Birth</dt>
                            <dd class="text-gray-900 dark:text-gray-100">{{ formatDate(member.date_of_birth) }}</dd>
                        </div>
                    </dl>

                    <div v-if="member.skills?.length" class="mt-6">
                        <dt class="font-medium text-gray-500 text-sm mb-2">Skills</dt>
                        <div class="flex flex-wrap gap-2">
                            <span v-for="skill in member.skills" :key="skill"
                                class="bg-accent-50 dark:bg-accent-900/20 text-accent-700 dark:text-accent-400 text-xs px-2.5 py-1 rounded-full">
                                {{ skill }}
                            </span>
                        </div>
                    </div>

                    <div v-if="member.social_links && Object.keys(member.social_links).length" class="mt-6">
                        <dt class="font-medium text-gray-500 text-sm mb-2">Social Links</dt>
                        <div class="flex flex-wrap gap-3">
                            <a v-for="(url, platform) in member.social_links" :key="platform" :href="url" target="_blank" rel="noopener noreferrer"
                                class="text-accent-600 hover:text-accent-700 text-sm capitalize">{{ platform }}</a>
                        </div>
                    </div>
                </div>

                <div v-if="relatedMembers.length" class="mt-8">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-4">
                        Similar Members
                    </h2>
                    <MemberStrip :members="relatedMembers" :href-for="(rel) => route('members.show', rel.id)" />
                </div>
            </div>
        </div>
    </AuthLayout>
</template>
