<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    locale: { type: String, default: 'tr' },
    hadith: { type: Object, required: true },
    gradings: { type: Array, default: () => [] },
    chains: { type: Array, default: () => [] },
    relatedVerses: { type: Array, default: () => [] },
});
</script>

<template>
    <Head :title="hadith.title || `Hadis #${hadith.public_id}`" />

    <AppLayout :locale="locale" active-nav="hadith">
        <section class="max-w-5xl mx-auto px-page-margin py-gutter-xl flex flex-col gap-gutter-xl">
            <!-- Hadith Main Card -->
            <article class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-xl flex flex-col gap-gutter-md">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-light-outline-variant pb-gutter-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="px-3 py-0.5 rounded-full bg-light-primary text-light-on-primary font-mono text-label-sm">
                            {{ hadith.public_id }}
                        </span>
                        <span
                            v-for="(g, idx) in gradings"
                            :key="idx"
                            class="px-3 py-0.5 rounded-full bg-light-tertiary-container text-light-on-tertiary-container font-label text-label-sm uppercase"
                        >
                            {{ g.label || g.code }}
                        </span>
                    </div>
                    <span v-if="hadith.work_title" class="font-headline italic text-body-md text-light-on-surface-variant">
                        {{ hadith.work_title }}
                    </span>
                </div>

                <!-- Arabic Matn -->
                <p v-if="hadith.arabic_text" dir="rtl" class="font-headline text-headline-sm md:text-headline-md leading-loose text-right text-light-on-surface">
                    {{ hadith.arabic_text }}
                </p>

                <!-- Translation if available -->
                <p v-if="hadith.translated_text" class="font-body text-body-lg text-light-on-surface leading-relaxed">
                    {{ hadith.translated_text }}
                </p>
            </article>

            <!-- Isnad Chains Visualization -->
            <section v-if="chains.length > 0" class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-xl">
                <h2 class="font-headline text-headline-md text-light-on-surface mb-gutter-md">
                    İsnâd Zincirleri ({{ chains.length }} Tarîk)
                </h2>

                <div class="flex flex-col gap-gutter-lg">
                    <div
                        v-for="(chain, cIdx) in chains"
                        :key="chain.id || cIdx"
                        class="rounded-md bg-light-surface-container-low border border-light-outline-variant p-gutter-md"
                    >
                        <div class="flex items-center justify-between mb-gutter-sm">
                            <span class="font-label text-label-sm text-light-primary uppercase tracking-widest">
                                Tarîk #{{ cIdx + 1 }}
                            </span>
                            <span class="font-mono text-label-sm text-light-on-surface-variant">
                                {{ chain.completeness }}
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <template v-for="(node, nIdx) in chain.nodes || []" :key="node.id || nIdx">
                                <span class="px-3 py-1 rounded-full bg-light-surface-bright border border-light-outline-variant font-headline text-body-md text-light-on-surface">
                                    {{ node.name }}
                                </span>
                                <span v-if="nIdx < (chain.nodes || []).length - 1" class="text-accent font-bold" aria-hidden="true">→</span>
                            </template>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Related Verses -->
            <section v-if="relatedVerses.length > 0" class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-xl">
                <h2 class="font-headline text-headline-sm text-light-on-surface mb-gutter-sm">
                    İlişkili Âyet-i Kerîmeler
                </h2>
                <div class="flex flex-wrap gap-gutter-sm">
                    <a
                        v-for="rv in relatedVerses"
                        :key="rv.verse_key"
                        :href="`/${locale}/kuran/sure-${rv.surah_number}#ayet-${rv.verse_number}`"
                        class="px-gutter-md py-1.5 rounded-full border border-light-outline-variant bg-light-surface-container-low font-mono text-body-sm hover:border-light-primary hover:text-light-primary transition-colors"
                    >
                        {{ rv.verse_key }}
                    </a>
                </div>
            </section>
        </section>
    </AppLayout>
</template>
