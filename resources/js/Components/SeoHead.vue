<script setup>
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    title: { type: String, required: true },
    description: {
        type: String,
        default: 'UNIKOSA is the official global alumni network — connecting graduates for events, mentorship, jobs, and giving back.',
    },
    image: { type: String, default: null },
    type: { type: String, default: 'website' },
    noindex: { type: Boolean, default: false },
    publishedTime: { type: String, default: null },
    modifiedTime: { type: String, default: null },
    author: { type: String, default: null },
    jsonLd: { type: [Object, Array], default: null },
});

const page = usePage();
const siteName = computed(() => page.props.settings?.site_name || 'UNIKOSA');
const fullTitle = computed(() => props.title.includes(siteName.value) ? props.title : `${props.title} · ${siteName.value}`);

// Always the canonical host, never whichever alias the visitor arrived on.
const origin = computed(() => (page.props.settings?.site_url || window.location.origin).replace(/\/$/, ''));
const canonicalUrl = computed(() => {
    const path = page.url.split('?')[0];
    return `${origin.value}${path === '/' ? '' : path}`;
});

const resolvedImage = computed(() => {
    const src = props.image || page.props.settings?.og_image_url || page.props.settings?.logo_url;
    if (!src) return null;
    return src.startsWith('http') ? src : `${origin.value}${src}`;
});
</script>

<template>
    <Head>
        <title>{{ fullTitle }}</title>
        <meta head-key="description" name="description" :content="description" />
        <meta head-key="robots" name="robots" :content="noindex ? 'noindex, nofollow' : 'index, follow, max-image-preview:large'" />
        <link head-key="canonical" rel="canonical" :href="canonicalUrl" />

        <meta head-key="og:type" property="og:type" :content="type" />
        <meta head-key="og:title" property="og:title" :content="fullTitle" />
        <meta head-key="og:description" property="og:description" :content="description" />
        <meta head-key="og:url" property="og:url" :content="canonicalUrl" />
        <meta head-key="og:site_name" property="og:site_name" :content="siteName" />
        <meta v-if="resolvedImage" head-key="og:image" property="og:image" :content="resolvedImage" />
        <meta v-if="publishedTime" property="article:published_time" :content="publishedTime" />
        <meta v-if="modifiedTime" property="article:modified_time" :content="modifiedTime" />
        <meta v-if="author" property="article:author" :content="author" />

        <meta head-key="twitter:card" name="twitter:card" content="summary_large_image" />
        <meta head-key="twitter:title" name="twitter:title" :content="fullTitle" />
        <meta head-key="twitter:description" name="twitter:description" :content="description" />
        <meta v-if="resolvedImage" head-key="twitter:image" name="twitter:image" :content="resolvedImage" />

        <!-- Structured data (JSON-LD) is rendered by the server in app.blade.php. -->
    </Head>
</template>
