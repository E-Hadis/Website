<script setup>
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    locale: { type: String, default: 'tr' },
    canonical_path: { type: String, default: '/tr/ara' },
    query: { type: Object, required: true },
    result: { type: Object, required: true },
});

const termInput = ref(props.query.term || '');
const activeFilters = ref({ ...(props.query.filters || {}) });
const mode = ref(props.query.mode || 'default');
const sort = ref(props.query.sort || 'relevance');

const facetLabels = {
    type: 'İçerik Türü',
    grade: 'Sıhhat Derecesi',
    meal: 'Meal / Edisyon',
    topic: 'Konu',
    author: 'Müellif',
    narrator: 'Râvi',
};

const segmentMap = {
    tr: { root: 'ara', type: 'tur', grade: 'derece', meal: 'meal', topic: 'konu', author: 'muellif', narrator: 'ravi', mode: 'mod', sort: 'sirala', page: 'sayfa' },
    en: { root: 'search', type: 'type', grade: 'grade', meal: 'translation', topic: 'topic', author: 'author', narrator: 'narrator', mode: 'mode', sort: 'sort', page: 'page' },
    ar: { root: 'search', type: 'type', grade: 'grade', meal: 'translation', topic: 'topic', author: 'author', narrator: 'narrator', mode: 'mode', sort: 'sort', page: 'page' },
};

function navigateSearch(nextPage = 1) {
    const dict = segmentMap[props.locale] || segmentMap.tr;
    const parts = ['', props.locale, dict.root];
    const cleanTerm = termInput.value.trim();
    if (cleanTerm) {
        parts.push(encodeURIComponent(cleanTerm));
    }
    for (const key of ['type', 'grade', 'meal', 'topic', 'author', 'narrator']) {
        const vals = activeFilters.value[key];
        if (Array.isArray(vals) && vals.length > 0) {
            parts.push(dict[key], vals.map(encodeURIComponent).join(','));
        }
    }
    if (mode.value && mode.value !== 'default') {
        parts.push(dict.mode, mode.value);
    }
    if (sort.value && sort.value !== 'relevance') {
        parts.push(dict.sort, sort.value);
    }
    if (nextPage > 1) {
        parts.push(dict.page, String(nextPage));
    }
    router.visit(parts.join('/'));
}

function toggleFacet(key, value) {
    const cur = Array.isArray(activeFilters.value[key]) ? [...activeFilters.value[key]] : [];
    const idx = cur.indexOf(value);
    if (idx >= 0) {
        cur.splice(idx, 1);
    } else {
        cur.push(value);
    }
    activeFilters.value = { ...activeFilters.value, [key]: cur };
    navigateSearch(1);
}

function isFacetActive(key, value) {
    return Array.isArray(activeFilters.value[key]) && activeFilters.value[key].includes(value);
}

function entityLink(hit) {
    if (hit.entity_type === 'hadith') {
        return `/${props.locale}/hadis/${hit.public_id}`;
    }
    if (hit.entity_type === 'quran_verse') {
        const parts = String(hit.public_id || '1:1').split(':');
        return `/${props.locale}/kuran/sure-${parts[0]}/${parts[1] || 1}`;
    }
    return `/${props.locale}/ara/${encodeURIComponent(hit.public_id || hit.title)}`;
}
</script>

<template>
    <Head :title="query.term ? `Arama: ${query.term}` : 'Kütüphanede Ara'" />

    <AppLayout :locale="locale" active-nav="search">
        <section class="max-w-7xl mx-auto px-page-margin py-gutter-xl">
            <!-- Top Search Bar -->
            <div class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-lg shadow-xs">
                <form class="flex flex-col md:flex-row items-stretch md:items-center gap-gutter-sm" @submit.prevent="navigateSearch(1)">
                    <div class="flex-1 flex items-center rounded-full bg-light-surface border border-light-outline-variant px-gutter-md py-2 gap-gutter-sm focus-within:border-light-primary">
                        <span class="material-symbols-outlined text-light-on-surface-variant" aria-hidden="true">search</span>
                        <input
                            v-model="termInput"
                            type="search"
                            placeholder="Ayet, hadis, râvi, konu veya referans (örn. 2:255) ara..."
                            class="flex-1 bg-transparent border-none focus:outline-none font-body text-body-md text-light-on-surface"
                        >
                    </div>

                    <div class="flex items-center gap-gutter-sm">
                        <select
                            v-model="mode"
                            aria-label="Arama modu"
                            class="rounded-full border border-light-outline-variant bg-light-surface px-3 py-2 font-label text-label-sm text-light-on-surface cursor-pointer"
                            @change="navigateSearch(1)"
                        >
                            <option value="default">Normal Arama</option>
                            <option value="exact">Tam Eşleşme</option>
                        </select>

                        <select
                            v-model="sort"
                            aria-label="Sıralama"
                            class="rounded-full border border-light-outline-variant bg-light-surface px-3 py-2 font-label text-label-sm text-light-on-surface cursor-pointer"
                            @change="navigateSearch(1)"
                        >
                            <option value="relevance">Alaka Düzeyi</option>
                            <option value="popularity">Popülerlik</option>
                            <option value="recent">En Yeni</option>
                        </select>

                        <button
                            type="submit"
                            class="px-gutter-lg py-2 rounded-full bg-light-primary text-light-on-primary font-label text-label-lg hover:bg-light-on-primary-container transition-colors duration-state-change"
                        >
                            Ara
                        </button>
                    </div>
                </form>

                <div class="mt-gutter-sm flex flex-wrap items-center justify-between gap-2 text-light-on-surface-variant">
                    <span class="font-mono text-mono-md tabular-nums">
                        {{ result.found }} sonuç bulundu
                        <span v-if="result.cache_hit" class="ml-2 px-2 py-0.5 rounded-full bg-light-tertiary-container text-light-on-tertiary-container text-label-sm">
                            L1 Cache
                        </span>
                    </span>
                    <span class="font-mono text-body-sm">{{ canonical_path }}</span>
                </div>
            </div>

            <!-- Main Content Grid: Facets Sidebar + Results -->
            <div class="mt-gutter-xl grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-start">
                <!-- Disjunctive Facets Sidebar -->
                <aside class="lg:col-span-3 flex flex-col gap-gutter-md">
                    <div
                        v-for="(label, key) in facetLabels"
                        :key="key"
                        class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-md"
                    >
                        <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest mb-gutter-sm">
                            {{ label }}
                        </h3>
                        <div v-if="(result.facets?.[key] || []).length === 0" class="font-body text-body-sm text-light-on-surface-variant italic">
                            Kayıt yok
                        </div>
                        <div v-else class="flex flex-col gap-1.5">
                            <button
                                v-for="f in result.facets[key]"
                                :key="f.value"
                                type="button"
                                :class="
                                    isFacetActive(key, f.value)
                                        ? 'bg-light-primary-container border-light-primary text-light-on-primary-container font-semibold'
                                        : 'bg-light-surface border-light-outline-variant text-light-on-surface hover:border-light-primary'
                                "
                                class="w-full flex items-center justify-between px-2.5 py-1.5 rounded-md border text-body-sm transition-colors duration-state-change"
                                @click="toggleFacet(key, f.value)"
                            >
                                <span class="truncate">{{ f.value }}</span>
                                <span class="font-mono text-label-sm tabular-nums opacity-75">{{ f.count }}</span>
                            </button>
                        </div>
                    </div>
                </aside>

                <!-- Search Hits -->
                <div class="lg:col-span-9 flex flex-col gap-gutter-md">
                    <div
                        v-if="(result.hits || []).length === 0"
                        class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-section text-center flex flex-col items-center gap-gutter-sm"
                    >
                        <span class="material-symbols-outlined text-display-lg text-accent" aria-hidden="true">menu_book</span>
                        <h2 class="font-headline text-headline-md text-light-on-surface">Kayıt bulunamadı</h2>
                        <p class="font-body text-body-md text-light-on-surface-variant max-w-md">
                            Arama motorumuz yüksek hassasiyetli skorlama kullandığı için alakasız sonuçları eler. Farklı bir kelime deneyin veya aktif filtreleri daraltın.
                        </p>
                    </div>

                    <article
                        v-for="hit in result.hits || []"
                        :key="hit.id"
                        class="rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-lg hover:border-light-primary transition-colors duration-state-change"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-gutter-xs">
                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-0.5 rounded-full bg-light-primary-container text-light-on-primary-container font-label text-label-sm uppercase">
                                    {{ hit.entity_type }}
                                </span>
                                <span
                                    v-for="g in hit.grade_codes || []"
                                    :key="g"
                                    class="px-2.5 py-0.5 rounded-full bg-light-tertiary-container text-light-on-tertiary-container font-label text-label-sm uppercase"
                                >
                                    {{ g }}
                                </span>
                            </div>
                            <span class="font-mono text-mono-md text-light-on-surface-variant">
                                {{ hit.public_id }}
                            </span>
                        </div>

                        <a :href="entityLink(hit)" class="block group">
                            <h2 class="font-headline text-headline-sm text-light-on-surface group-hover:text-light-primary transition-colors">
                                {{ hit.title }}
                            </h2>
                        </a>

                        <p
                            v-if="hit.snippet"
                            class="mt-gutter-sm font-headline text-body-lg text-light-on-surface-variant leading-relaxed [&_mark]:bg-accent-soft/50 [&_mark]:text-light-on-surface [&_mark]:px-1 [&_mark]:rounded-sm"
                            v-html="hit.snippet"
                        />
                    </article>

                    <!-- Pagination -->
                    <div v-if="result.found > result.per_page" class="flex items-center justify-between pt-gutter-md">
                        <button
                            type="button"
                            :disabled="result.page <= 1"
                            class="px-gutter-md py-2 rounded-full border border-light-outline-variant bg-light-surface-bright font-label text-label-md disabled:opacity-40 hover:border-light-primary"
                            @click="navigateSearch(result.page - 1)"
                        >
                            ← Önceki Sayfa
                        </button>
                        <span class="font-mono text-mono-md text-light-on-surface-variant">
                            Sayfa {{ result.page }}
                        </span>
                        <button
                            type="button"
                            :disabled="result.page * result.per_page >= result.found"
                            class="px-gutter-md py-2 rounded-full border border-light-outline-variant bg-light-surface-bright font-label text-label-md disabled:opacity-40 hover:border-light-primary"
                            @click="navigateSearch(result.page + 1)"
                        >
                            Sonraki Sayfa →
                        </button>
                    </div>
                </div>
            </div>
        </section>
    </AppLayout>
</template>
