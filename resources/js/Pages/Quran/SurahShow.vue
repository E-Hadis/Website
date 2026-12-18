<script setup>
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    locale: { type: String, default: 'tr' },
    surah: { type: Object, required: true },
    verses: { type: Array, default: () => [] },
    editions: { type: Array, default: () => [] },
    selectedEditionId: { type: Number, default: null },
});

const showArabic = ref(true);
const showTransliteration = ref(true);
const activeEditionId = ref(props.selectedEditionId || props.editions[0]?.id || null);
const fontSize = ref('lg');

function activeTranslation(verse) {
    if (!activeEditionId.value) return verse.translations?.[0] || null;
    return (verse.translations || []).find((t) => t.edition_id === activeEditionId.value) || verse.translations?.[0] || null;
}
</script>

<template>
    <Head :title="`${surah.number}. ${surah.name_tr || surah.name_ar} Sûresi`" />

    <AppLayout :locale="locale" active-nav="quran">
        <!-- Surah Header Banner -->
        <section class="border-b border-light-outline-variant bg-light-surface-bright">
            <div class="max-w-5xl mx-auto px-page-margin py-gutter-xl text-center flex flex-col items-center gap-gutter-sm">
                <span class="font-label text-label-sm text-light-tertiary uppercase tracking-widest">
                    {{ surah.number }}. SÛRE • {{ surah.revelation_type === 'medinan' ? 'MEDENÎ' : 'MEKKÎ' }} • {{ surah.canonical_verse_count }} ÂYET
                </span>
                <h1 class="font-display text-display-lg-mobile md:text-display-lg text-light-on-surface">
                    {{ surah.name_tr || surah.name_ar }} Sûresi
                </h1>
                <p v-if="surah.name_ar" dir="rtl" class="font-headline text-headline-md text-light-primary">
                    {{ surah.name_ar }}
                </p>

                <!-- Reader Controls Bar -->
                <div class="mt-gutter-md flex flex-wrap items-center justify-center gap-gutter-sm">
                    <select
                        v-if="editions.length > 0"
                        v-model="activeEditionId"
                        aria-label="Meal seçimi"
                        class="rounded-full border border-light-outline-variant bg-light-surface px-gutter-md py-1.5 font-label text-label-md text-light-on-surface cursor-pointer"
                    >
                        <option v-for="ed in editions" :key="ed.id" :value="ed.id">
                            {{ ed.title }}
                        </option>
                    </select>

                    <button
                        type="button"
                        :class="showArabic ? 'bg-light-primary text-light-on-primary border-light-primary' : 'bg-light-surface border-light-outline-variant text-light-on-surface-variant'"
                        class="px-3 py-1.5 rounded-full border font-label text-label-sm transition-colors"
                        @click="showArabic = !showArabic"
                    >
                        Arapça Metin
                    </button>

                    <button
                        type="button"
                        :class="showTransliteration ? 'bg-light-primary text-light-on-primary border-light-primary' : 'bg-light-surface border-light-outline-variant text-light-on-surface-variant'"
                        class="px-3 py-1.5 rounded-full border font-label text-label-sm transition-colors"
                        @click="showTransliteration = !showTransliteration"
                    >
                        Türkçe Okunuş
                    </button>

                    <div class="inline-flex items-center rounded-full border border-light-outline-variant bg-light-surface p-0.5">
                        <button type="button" :class="fontSize === 'md' ? 'bg-light-primary-container text-light-primary' : ''" class="px-2.5 py-1 rounded-full font-label text-label-sm" @click="fontSize = 'md'">A-</button>
                        <button type="button" :class="fontSize === 'lg' ? 'bg-light-primary-container text-light-primary' : ''" class="px-2.5 py-1 rounded-full font-label text-label-sm" @click="fontSize = 'lg'">A</button>
                        <button type="button" :class="fontSize === 'xl' ? 'bg-light-primary-container text-light-primary' : ''" class="px-2.5 py-1 rounded-full font-label text-label-sm" @click="fontSize = 'xl'">A+</button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Verses List -->
        <section class="max-w-5xl mx-auto px-page-margin py-gutter-xl flex flex-col gap-gutter-lg">
            <article
                v-for="v in verses"
                :key="v.id"
                :id="`ayet-${v.verse_number}`"
                class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-xl flex flex-col gap-gutter-md"
            >
                <div class="flex items-center justify-between gap-2 border-b border-light-outline-variant pb-gutter-sm">
                    <span class="inline-flex items-center gap-2 font-mono text-mono-md text-light-primary font-semibold">
                        <span class="w-8 h-8 rounded-full bg-light-primary-container inline-flex items-center justify-center">
                            {{ v.verse_number }}
                        </span>
                        <span>{{ surah.number }}:{{ v.verse_number }}</span>
                    </span>

                    <div class="flex items-center gap-2">
                        <a
                            :href="`/${locale}/mealler/karsilastir/${surah.number}/${v.verse_number}/${editions.slice(0, 4).map(e => e.id).join(',')}`"
                            class="px-2.5 py-1 rounded-full border border-light-outline-variant text-label-sm font-label text-light-on-surface-variant hover:border-light-primary hover:text-light-primary transition-colors"
                        >
                            Mealleri Karşılaştır
                        </a>
                    </div>
                </div>

                <!-- Arabic Uthmani Text -->
                <p
                    v-if="showArabic && v.arabic_text"
                    dir="rtl"
                    :class="fontSize === 'xl' ? 'text-headline-lg leading-loose' : fontSize === 'md' ? 'text-headline-sm leading-relaxed' : 'text-headline-md leading-loose'"
                    class="font-headline text-right text-light-on-surface"
                >
                    {{ v.arabic_text }}
                </p>

                <!-- Latin Transliteration -->
                <p
                    v-if="showTransliteration && v.transliteration"
                    class="font-headline italic text-body-md text-light-tertiary bg-light-surface-container-low rounded-md px-gutter-md py-2"
                >
                    {{ v.transliteration }}
                </p>

                <!-- Selected Meal -->
                <div v-if="activeTranslation(v)" class="flex flex-col gap-1">
                    <p
                        :class="fontSize === 'xl' ? 'text-title-lg' : fontSize === 'md' ? 'text-body-md' : 'text-body-lg'"
                        class="font-body text-light-on-surface leading-relaxed"
                    >
                        {{ activeTranslation(v).text }}
                    </p>
                    <span class="font-label text-label-sm text-light-on-surface-variant">
                        — {{ activeTranslation(v).edition_title }}
                    </span>
                </div>
            </article>
        </section>
    </AppLayout>
</template>
