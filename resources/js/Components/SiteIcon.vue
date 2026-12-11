<script setup>
// The small site icon beside the site name. Hidden when an admin switches it
// off (Site Settings > Branding), in which case the server sends no URL.
</script>

<template>
    <img v-if="$page.props.settings?.header_icon_url"
        :src="$page.props.settings.header_icon_url"
        alt=""
        aria-hidden="true"
        width="32" height="32"
        class="h-8 w-8 shrink-0 rounded-lg object-cover" />
</template>
