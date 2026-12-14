<script setup>
import SiteFooter from '@/Components/Layout/SiteFooter.vue';
import SiteHeader from '@/Components/Layout/SiteHeader.vue';

defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
    activeNav: {
        type: String,
        default: 'home',
    },
});

const emit = defineEmits(['focus-search']);
</script>

<template>
    <div id="top" class="min-h-screen flex flex-col bg-light-surface text-light-on-surface overflow-x-hidden">
        <SiteHeader :locale="locale" :active-nav="activeNav" @focus-search="emit('focus-search')" />

        <main class="flex-1">
            <slot />
        </main>

        <SiteFooter :locale="locale" />
    </div>
</template>
