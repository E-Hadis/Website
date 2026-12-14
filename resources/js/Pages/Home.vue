<script setup>
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import FeaturedIssueSection from '@/Components/Home/FeaturedIssueSection.vue';
import GuideAndCollectionsSection from '@/Components/Home/GuideAndCollectionsSection.vue';
import HeroSearchSection from '@/Components/Home/HeroSearchSection.vue';
import StatsRibbon from '@/Components/Home/StatsRibbon.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
    stats: {
        type: Object,
        default: () => ({
            verses: '6.236+',
            hadiths: '715.000+',
            works: '425+',
        }),
    },
});

const heroRef = ref(null);

function handleFocusSearch() {
    heroRef.value?.focusSearch();
}
</script>

<template>
    <Head title="İlim ve Sünnet Kütüphanesi" />

    <AppLayout :locale="locale" active-nav="home" @focus-search="handleFocusSearch">
        <HeroSearchSection ref="heroRef" :locale="locale" />
        <StatsRibbon :stats="stats" />
        <FeaturedIssueSection :locale="locale" />
        <GuideAndCollectionsSection :locale="locale" />
    </AppLayout>
</template>
