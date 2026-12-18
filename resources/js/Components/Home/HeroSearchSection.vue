<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

const searchInputRef = ref(null);
const wrapperRef = ref(null);
const query = ref('');
const panelOpen = ref(false);
const activeCat = ref('all');
const filterSahih = ref(false);
const filterTefsir = ref(false);
const loading = ref(false);
const liveHits = ref([]);
const totalFound = ref(0);
let debounceTimer = null;

const popularTerms = ['İlim', 'Niyet', 'Oruç', 'Ramazan', 'Tevekkül', 'Ahlâk'];

const categories = [
    { key: 'all', label: 'Tümü', typeParam: '' },
    { key: 'ayet', label: 'Ayetler', typeParam: 'quran_verse' },
    { key: 'hadis', label: 'Hadisler', typeParam: 'hadith' },
    { key: 'ilim', label: 'İslâm İlimleri', typeParam: 'topic' },
    { key: 'eser', label: 'Klasik Eserler', typeParam: 'work' },
];

function focusSearch() {
    searchInputRef.value?.focus();
    openPanel();
}

defineExpose({ focusSearch });

function buildSearchUrl() {
    const root = props.locale === 'tr' ? 'ara' : 'search';
    const typeKey = props.locale === 'tr' ? 'tur' : 'type';
    const gradeKey = props.locale === 'tr' ? 'derece' : 'grade';
    const parts = ['', props.locale, root];

    const trimmed = query.value.trim();
    if (trimmed) {
        parts.push(encodeURIComponent(trimmed));
    }

    const catObj = categories.find((c) => c.key === activeCat.value);
    if (catObj && catObj.typeParam) {
        parts.push(typeKey, catObj.typeParam);
    }

    if (filterSahih.value) {
        parts.push(gradeKey, 'sahih');
    }

    return parts.join('/');
}

async function runLiveSearch() {
    const url = buildSearchUrl();
    loading.value = true;
    try {
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!res.ok) {
            liveHits.value = [];
            totalFound.value = 0;
            return;
        }
        const json = await res.json();
        const result = json.result || {};
        liveHits.value = Array.isArray(result.hits) ? result.hits : [];
        totalFound.value = Number(result.found || 0);
    } catch {
        liveHits.value = [];
        totalFound.value = 0;
    } finally {
        loading.value = false;
    }
}

function scheduleSearch() {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => {
        runLiveSearch();
    }, 180);
}

function openPanel() {
    panelOpen.value = true;
    scheduleSearch();
}

function closePanel() {
    panelOpen.value = false;
}

function selectPopular(term) {
    query.value = term;
    openPanel();
    searchInputRef.value?.focus();
}

function selectCategory(catKey) {
    activeCat.value = catKey;
    scheduleSearch();
}

function toggleSahih() {
    filterSahih.value = !filterSahih.value;
    scheduleSearch();
}

function toggleTefsir() {
    filterTefsir.value = !filterTefsir.value;
    scheduleSearch();
}

function onDocClick(e) {
    if (wrapperRef.value && !wrapperRef.value.contains(e.target)) {
        closePanel();
    }
}

function onKeydown(e) {
    if (e.key === 'Escape') {
        closePanel();
    }
}

onMounted(() => {
    document.addEventListener('click', onDocClick);
    document.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    clearTimeout(debounceTimer);
    document.removeEventListener('click', onDocClick);
    document.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <section class="relative overflow-visible bg-light-surface pt-gutter-md pb-section">
        <!-- Flanking Atmospheric Engravings -->
        <div class="pointer-events-none hidden md:block absolute inset-y-0 left-1/2 -translate-x-1/2 w-full max-w-7xl">
            <div class="absolute left-0 top-0 w-72 h-full opacity-90 [mask-image:linear-gradient(to_right,black_65%,transparent_100%)]">
                <img
                    src="https://lh3.googleusercontent.com/aida/ALJJyrDk9HYdc28tYUrAQFZ7HzDhLN8ALFpCmMhUXjuaObFPOmgcC3_UADQdJ9emvAwfA_yXmrrpyN4ij7CrdKuTGcn9jhTbo2IutvwyYiajY79Gvc4uZ1LkPAhCsYfWcvOKQZvHfOqNym4RHGgKyUSEzll3gU3WT7qRXtgwe7GNpHYXaQa0ptLV4asY_oVCso7UifThS72Z3L72QMIuC03ujGvysoyZFAdds5srVdDwsDAydg9HwXh9YSgg4Hw"
                    alt="Selvi ağaçları ve taş duvar gravürü"
                    referrerpolicy="no-referrer"
                    class="w-full h-full object-contain object-left-top [mask-image:linear-gradient(to_bottom,black_80%,transparent_100%)]"
                >
            </div>
            <div class="absolute right-0 top-0 w-80 h-full opacity-90 [mask-image:linear-gradient(to_left,black_65%,transparent_100%)]">
                <img
                    src="https://lh3.googleusercontent.com/aida/ALJJyrB9jo4VqyOxG5swyGAnZseKifMRuoH0e4J0uktrgdD0qBzaLpik-LOPa6lH_ZDCWlvZqFqGYhOEwlHXasXdegYv8YCSeTKSKvfIjq4WFmQdNK_02eYwjHugUNJnUqFj6N3NNKuhgBIKDjXxcRKfxtdDi6u-hGqSah7nXVm-Oa79dfS1gHhRdAUVduf4giUohr6hR_UvYoG_ktM39f2xBWkngUc36jFcmNR5xWyJeKNvbFJPWDLJd82R_lU"
                    alt="Osmanlı camii silüeti gravürü"
                    referrerpolicy="no-referrer"
                    class="w-full h-full object-contain object-right-top [mask-image:linear-gradient(to_bottom,black_80%,transparent_100%)]"
                >
            </div>
        </div>

        <!-- Enlarged Ottoman Tezhip Arch Background -->
        <div class="pointer-events-none absolute top-0 left-1/2 -translate-x-1/2 w-full max-w-3xl z-0">
            <img
                src="https://lh3.googleusercontent.com/aida/ALJJyrBIQHUGK3RCWFJ0ii3gPF0rxlx8sZYyd6TgsSh6JZf-wc3DSw1oj1No-nlx2kvo9NQa1VrWKOrZLn0UgPCoRKCqhdgXPk03ppB57SjvU8UhD-q9v2KAAolXpt08T66oz2LjyQ10hNS_UgnfGKKuajVNETd6R6xfzirQUPm1Zu2pySOmIkH_boJZQ7m1WOGxD-JiLOUYrsXSr3W5jxirHArjsU71uUt9FPE_AopHWeSvUZTxgNKslZV7kQ"
                alt="Klasik Osmanlı tezhip kemer süslemesi"
                referrerpolicy="no-referrer"
                class="w-full h-72 object-contain object-top mx-auto opacity-35 [mask-image:linear-gradient(to_bottom,black_55%,transparent_100%)]"
            >
        </div>

        <div class="relative z-10 max-w-4xl mx-auto px-page-margin pt-20 flex flex-col items-center text-center">
            <h1 class="font-display text-display-lg-mobile md:text-display-lg text-light-on-surface text-balance">
                İlim Kütüphanesi
            </h1>

            <p class="font-headline italic text-body-lg text-light-on-surface-variant max-w-xl mt-gutter-xs text-pretty">
                Kur'ân, sünnet ve İslâm ilimlerine dair güvenilir, kaynaklı ve sistemli bilgi arşivi.
            </p>

            <!-- Ornamental Gold Divider -->
            <div class="flex items-center justify-center gap-gutter-sm my-gutter-md w-48" aria-hidden="true">
                <span class="h-px flex-1 bg-accent-soft" />
                <span class="text-accent font-headline text-body-md">❖</span>
                <span class="h-px flex-1 bg-accent-soft" />
            </div>

            <!-- Hero Search Bar + Live Detailed Search Panel -->
            <div ref="wrapperRef" class="relative w-full max-w-2xl z-30">
                <form
                    role="search"
                    class="flex items-center w-full rounded-full bg-light-surface-bright border border-light-outline-variant p-1.5 pl-gutter-md shadow-sm focus-within:border-light-primary transition-colors duration-state-change"
                    @submit.prevent="openPanel"
                >
                    <span class="material-symbols-outlined text-light-on-surface-variant mr-gutter-sm" aria-hidden="true">search</span>
                    <input
                        ref="searchInputRef"
                        v-model="query"
                        type="search"
                        aria-label="Kütüphanede ara"
                        :aria-expanded="panelOpen"
                        aria-controls="live-search-panel"
                        placeholder="Ayet, hadis, konu veya eser ara..."
                        class="flex-1 bg-transparent border-none focus:outline-none focus:ring-0 font-body text-body-md text-light-on-surface placeholder:text-light-on-surface-variant"
                        @focus="openPanel"
                        @input="scheduleSearch"
                    >
                    <button
                        type="submit"
                        aria-label="Ara"
                        class="px-gutter-lg py-2 rounded-full bg-light-primary text-light-on-primary font-label text-label-lg hover:bg-light-on-primary-container transition-colors duration-state-change"
                    >
                        Ara
                    </button>
                </form>

                <!-- Live Detailed Search Dropdown Panel -->
                <div
                    v-show="panelOpen"
                    id="live-search-panel"
                    class="absolute left-0 right-0 top-full mt-gutter-sm rounded-lg bg-light-surface-bright border border-light-outline-variant shadow-lg text-left overflow-hidden z-40"
                >
                    <!-- Category Tabs & Close -->
                    <div class="flex items-center justify-between gap-gutter-sm px-gutter-md py-gutter-sm bg-light-surface-container-low border-b border-light-outline-variant flex-wrap">
                        <div class="flex flex-wrap items-center gap-1.5" role="tablist" aria-label="Arama kategorileri">
                            <button
                                v-for="cat in categories"
                                :key="cat.key"
                                type="button"
                                :class="
                                    activeCat === cat.key
                                        ? 'bg-light-primary text-light-on-primary'
                                        : 'bg-light-surface-bright border border-light-outline-variant text-light-on-surface-variant hover:text-light-primary'
                                "
                                class="px-3 py-1 rounded-full font-label text-label-sm transition-colors duration-state-change"
                                @click="selectCategory(cat.key)"
                            >
                                {{ cat.label }}
                            </button>
                        </div>
                        <button
                            type="button"
                            aria-label="Arama panelini kapat"
                            class="inline-flex items-center justify-center w-7 h-7 rounded-full text-light-on-surface-variant hover:bg-light-surface-container hover:text-light-on-surface transition-colors duration-state-change"
                            @click="closePanel"
                        >
                            <span class="material-symbols-outlined text-body-md" aria-hidden="true">close</span>
                        </button>
                    </div>

                    <!-- Detailed Filter Strip -->
                    <div class="flex items-center justify-between gap-gutter-md px-gutter-md py-2 border-b border-light-outline-variant bg-light-surface">
                        <div class="flex flex-wrap items-center gap-gutter-sm">
                            <span class="font-label text-label-sm text-light-on-surface-variant">Detay:</span>
                            <button
                                type="button"
                                :class="
                                    filterSahih
                                        ? 'border-light-primary bg-light-primary-container text-light-on-primary-container'
                                        : 'border-light-outline-variant bg-light-surface-bright text-light-on-surface-variant hover:border-light-primary'
                                "
                                class="px-2.5 py-0.5 rounded-full border font-label text-label-sm transition-colors duration-state-change"
                                @click="toggleSahih"
                            >
                                Sadece Sahîh
                            </button>
                            <button
                                type="button"
                                :class="
                                    filterTefsir
                                        ? 'border-light-primary bg-light-primary-container text-light-on-primary-container'
                                        : 'border-light-outline-variant bg-light-surface-bright text-light-on-surface-variant hover:border-light-primary'
                                "
                                class="px-2.5 py-0.5 rounded-full border font-label text-label-sm transition-colors duration-state-change"
                                @click="toggleTefsir"
                            >
                                Tefsirli
                            </button>
                        </div>
                        <span class="font-mono text-mono-md text-light-on-surface-variant tabular-nums">
                            {{ loading ? 'Aranıyor...' : `${totalFound} sonuç` }}
                        </span>
                    </div>

                    <!-- Live Results Container -->
                    <div class="max-h-80 overflow-y-auto divide-y divide-light-outline-variant">
                        <div v-if="!loading && liveHits.length === 0" class="p-gutter-lg text-center flex flex-col items-center gap-gutter-xs">
                            <span class="material-symbols-outlined text-headline-sm text-light-on-surface-variant" aria-hidden="true">menu_book</span>
                            <p class="font-headline text-body-lg text-light-on-surface">
                                Aradığınız ölçüte uygun kayıt bulunamadı.
                            </p>
                            <p class="font-headline italic text-body-md text-light-on-surface-variant">
                                Farklı bir kelime deneyin veya kategori filtresini “Tümü” yapın.
                            </p>
                        </div>

                        <a
                            v-for="hit in liveHits"
                            :key="hit.id"
                            :href="buildSearchUrl()"
                            class="block px-gutter-md py-gutter-sm hover:bg-light-surface-container-low transition-colors duration-state-change"
                        >
                            <div class="flex items-center justify-between gap-gutter-sm mb-1">
                                <span class="font-label text-label-sm text-light-primary uppercase tracking-wider">
                                    {{ hit.entity_type }}
                                </span>
                                <span class="font-mono text-body-sm text-light-on-surface-variant">
                                    {{ hit.public_id }}
                                </span>
                            </div>
                            <h4 class="font-headline text-title-lg text-light-on-surface leading-snug">
                                {{ hit.title }}
                            </h4>
                            <p
                                v-if="hit.snippet"
                                class="font-headline text-body-md text-light-on-surface-variant mt-0.5 leading-snug"
                                v-html="hit.snippet"
                            />
                        </a>
                    </div>
                </div>
            </div>

            <!-- Popular Searches -->
            <div class="flex flex-wrap items-center justify-center gap-gutter-sm mt-gutter-md">
                <span class="font-body text-body-sm text-light-on-surface-variant mr-1">Popüler Aramalar:</span>
                <button
                    v-for="term in popularTerms"
                    :key="term"
                    type="button"
                    class="inline-flex items-center px-gutter-md py-1 rounded-full bg-light-surface-bright border border-light-outline-variant text-light-on-surface hover:bg-light-surface-container transition-colors duration-state-change font-label text-label-md"
                    @click.stop="selectPopular(term)"
                >
                    {{ term }}
                </button>
            </div>
        </div>
    </section>
</template>
