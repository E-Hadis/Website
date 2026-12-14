<script setup>
import BrandMark from './BrandMark.vue';
import PrayerTimesBar from './PrayerTimesBar.vue';

const props = defineProps({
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
    <header class="relative z-20 border-b border-light-outline-variant bg-light-surface-bright">
        <div class="max-w-7xl mx-auto px-page-margin py-gutter-md flex items-center justify-between gap-gutter-lg">
            <BrandMark :href="`/${locale}`" />

            <!-- Primary Navigation -->
            <nav aria-label="Ana Menü" class="hidden lg:flex items-center gap-gutter-lg">
                <a
                    :href="`/${locale}`"
                    :class="
                        activeNav === 'home'
                            ? 'border-b-2 border-light-primary text-light-primary font-semibold'
                            : 'text-light-on-surface hover:text-light-primary'
                    "
                    class="py-1 font-headline text-body-lg transition-colors duration-state-change"
                >
                    Ana Sayfa
                </a>
                <a
                    :href="`/${locale}/kuran/fatiha`"
                    class="inline-flex items-center gap-1 py-1 text-light-on-surface hover:text-light-primary transition-colors duration-state-change"
                >
                    <span class="font-headline text-body-lg">Kur'ân-ı Kerîm</span>
                    <span class="material-symbols-outlined text-body-sm" aria-hidden="true">expand_more</span>
                </a>
                <a
                    :href="`/${locale}/ara/tur/hadith`"
                    class="inline-flex items-center gap-1 py-1 text-light-on-surface hover:text-light-primary transition-colors duration-state-change"
                >
                    <span class="font-headline text-body-lg">Hadis-i Şerîf</span>
                    <span class="material-symbols-outlined text-body-sm" aria-hidden="true">expand_more</span>
                </a>
                <a
                    :href="`/${locale}/dokumantasyon`"
                    class="inline-flex items-center gap-1 py-1 text-light-on-surface hover:text-light-primary transition-colors duration-state-change"
                >
                    <span class="font-headline text-body-lg">İslâm İlimleri</span>
                    <span class="material-symbols-outlined text-body-sm" aria-hidden="true">expand_more</span>
                </a>
                <a
                    :href="`/${locale}/ara`"
                    class="py-1 font-headline text-body-lg text-light-on-surface hover:text-light-primary transition-colors duration-state-change"
                >
                    Kütüphane
                </a>
            </nav>

            <!-- Utility Actions -->
            <div class="flex items-center gap-gutter-sm shrink-0">
                <button
                    type="button"
                    aria-label="Hızlı Arama"
                    class="inline-flex items-center justify-center w-9 h-9 rounded-full text-light-on-surface hover:bg-light-surface-container transition-colors duration-state-change focus-visible:outline-2 focus-visible:outline-light-primary"
                    @click="emit('focus-search')"
                >
                    <span class="material-symbols-outlined text-title-lg" aria-hidden="true">search</span>
                </button>

                <a
                    :href="`/${locale}/hesap/yer-imleri`"
                    aria-label="Kaydedilenler"
                    class="inline-flex items-center justify-center w-9 h-9 rounded-full text-light-on-surface hover:bg-light-surface-container transition-colors duration-state-change focus-visible:outline-2 focus-visible:outline-light-primary"
                >
                    <span class="material-symbols-outlined text-title-lg" aria-hidden="true">bookmark</span>
                </a>

                <a
                    :href="`/${locale}/giris`"
                    class="inline-flex items-center justify-center gap-gutter-sm px-gutter-md py-2 rounded-full bg-light-primary text-light-on-primary hover:bg-light-on-primary-container transition-colors duration-state-change focus-visible:outline-2 focus-visible:outline-light-primary"
                >
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">person</span>
                    <span class="font-label text-label-lg">Giriş Yap</span>
                </a>
            </div>
        </div>

        <PrayerTimesBar :locale="locale" />
    </header>
</template>
