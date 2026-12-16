<script setup>
// A member's badges as small pills. "compact" shows only the icon (cards);
// otherwise icon and name, with the description as a tooltip.
defineProps({
    badges: { type: Array, default: () => [] },
    compact: { type: Boolean, default: false },
});
</script>

<template>
    <span v-if="badges?.length" class="inline-flex flex-wrap items-center gap-1.5">
        <span v-for="badge in badges" :key="badge.key"
            :title="`${badge.name}: ${badge.description}`"
            :aria-label="`${badge.name} badge`"
            :class="compact
                ? 'inline-flex items-center justify-center w-6 h-6 rounded-full bg-amber-100 dark:bg-amber-900/40 text-sm leading-none'
                : 'inline-flex items-center gap-1 text-xs font-semibold px-2.5 py-1 rounded-full bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 ring-1 ring-amber-200 dark:ring-amber-800'">
            <span aria-hidden="true">{{ badge.icon }}</span>
            <span v-if="!compact">{{ badge.name }}</span>
        </span>
    </span>
</template>
