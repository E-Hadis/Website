<script setup>
defineProps({
    stats: {
        type: Object,
        default: () => ({
            verses: '6.236+',
            hadiths: '715.000+',
            works: '425+',
        }),
    },
});
</script>

<template>
    <section aria-label="Arşiv İstatistikleri" class="max-w-7xl mx-auto px-page-margin -mt-gutter-md">
        <div class="relative rounded-lg bg-light-surface-container-low border border-light-outline-variant px-gutter-xl py-gutter-lg">
            <div class="grid grid-cols-1 md:grid-cols-3 divide-y md:divide-y-0 md:divide-x divide-light-outline-variant">
                <div class="flex flex-col items-center text-center py-gutter-sm md:py-0 md:px-gutter-lg gap-1">
                    <span class="material-symbols-outlined text-headline-md text-light-tertiary" aria-hidden="true">menu_book</span>
                    <span class="font-headline text-headline-md text-light-on-surface tabular-nums">{{ stats.verses }}</span>
                    <span class="font-body text-body-sm text-light-on-surface-variant">Ayet ve Tefsir</span>
                </div>

                <div class="flex flex-col items-center text-center py-gutter-sm md:py-0 md:px-gutter-lg gap-1">
                    <span class="material-symbols-outlined text-headline-md text-light-tertiary" aria-hidden="true">library_books</span>
                    <span class="font-headline text-headline-md text-light-on-surface tabular-nums">{{ stats.hadiths }}</span>
                    <span class="font-body text-body-sm text-light-on-surface-variant">Hadis-i Şerîf</span>
                </div>

                <div class="flex flex-col items-center text-center py-gutter-sm md:py-0 md:px-gutter-lg gap-1">
                    <span class="material-symbols-outlined text-headline-md text-light-tertiary" aria-hidden="true">mosque</span>
                    <span class="font-headline text-headline-md text-light-on-surface tabular-nums">{{ stats.works }}</span>
                    <span class="font-body text-body-sm text-light-on-surface-variant">Klasik Eser</span>
                </div>
            </div>
        </div>
    </section>
</template>
