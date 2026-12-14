<script setup>
import { computed, ref } from 'vue';

defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

const issues = [
    {
        tag: 'İLİM',
        title: 'İLİM TALEBİNİN FAZÎLETİ',
        desc: 'İlmin değeri, âlimin fazîleti ve ilim yolcusunun uyması gereken esaslar...',
        href: 'dokumantasyon',
    },
    {
        tag: 'HADİS USÛLÜ',
        title: 'RİVÂYET VE İSNÂD ÂDÂBI',
        desc: 'Sünnet-i seniyyenin muhafazası, râvi tenkidi ve sahîh rivâyetlerin nakil ilkeleri...',
        href: 'dokumantasyon/rehber/hadis-agaci',
    },
    {
        tag: 'AHLÂK',
        title: 'NİYET VE İHLÂS ÖLÇÜSÜ',
        desc: 'Amellerin niyetlere göre değer kazanması ve kalbî istikametin muhafazası...',
        href: 'dokumantasyon/rehber/kaynak-ve-lisans',
    },
];

const currentIndex = ref(0);
const currentIssue = computed(() => issues[currentIndex.value]);

function cycleIssue(dir) {
    currentIndex.value = (currentIndex.value + dir + issues.length) % issues.length;
}
</script>

<template>
    <section class="max-w-7xl mx-auto px-page-margin pt-section pb-gutter-xl">
        <div class="flex flex-col items-center text-center mb-gutter-xl">
            <div class="flex items-center justify-center gap-gutter-md w-72 mb-gutter-xs">
                <span class="h-px flex-1 bg-accent-soft" aria-hidden="true" />
                <span class="font-label text-label-sm text-light-tertiary uppercase tracking-widest">BUGÜNÜN MESELESİ</span>
                <span class="h-px flex-1 bg-accent-soft" aria-hidden="true" />
            </div>

            <a :href="`/${locale}/${currentIssue.href}`" class="inline-flex items-center gap-gutter-sm group">
                <h2 class="font-headline text-headline-lg-mobile md:text-headline-lg text-light-on-surface group-hover:text-light-primary transition-colors duration-state-change">
                    İlim Talebinin Fazîleti
                </h2>
                <span class="material-symbols-outlined text-headline-md text-light-primary" aria-hidden="true">arrow_forward</span>
            </a>

            <p class="font-headline italic text-body-lg text-light-on-surface-variant max-w-2xl mt-gutter-xs text-pretty">
                Kur'ân ve sünnet ışığında ilim öğrenmenin fazîleti, âdâbı ve mü'minin hayatındaki yeri.
            </p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-12 items-center gap-gutter-lg">
            <!-- Vertical Carousel Controls -->
            <div class="hidden md:flex md:col-span-1 flex-col items-center justify-center gap-gutter-sm">
                <button
                    type="button"
                    aria-label="Önceki mesele"
                    class="inline-flex items-center justify-center w-9 h-9 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-on-surface hover:bg-light-surface-container transition-colors duration-state-change"
                    @click="cycleIssue(-1)"
                >
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">arrow_upward</span>
                </button>
                <button
                    type="button"
                    aria-label="Sonraki mesele"
                    class="inline-flex items-center justify-center w-9 h-9 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-on-surface hover:bg-light-surface-container transition-colors duration-state-change"
                    @click="cycleIssue(1)"
                >
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">arrow_downward</span>
                </button>
            </div>

            <!-- Editorial Artwork Placeholder (Ready for local asset) -->
            <div class="md:col-span-7">
                <div class="rounded-lg overflow-hidden border border-light-outline-variant bg-light-surface-container h-72 md:h-80 flex flex-col items-center justify-center p-gutter-xl text-center">
                    <span class="material-symbols-outlined text-display-lg text-accent mb-gutter-sm" aria-hidden="true">auto_stories</span>
                    <p class="font-headline italic text-title-lg text-light-on-surface-variant max-w-md">
                        “Kim ilim elde etmek için bir yola girerse, Allah ona cennete giden yolu kolaylaştırır.”
                    </p>
                    <span class="font-mono text-body-sm text-light-tertiary mt-gutter-sm">Sahîh-i Müslim • Zikir 38</span>
                </div>
            </div>

            <!-- Editorial Copy -->
            <div class="md:col-span-4 flex flex-col items-start gap-gutter-md md:pl-gutter-md">
                <span class="font-label text-label-sm text-light-primary uppercase tracking-widest">
                    {{ currentIssue.tag }}
                </span>
                <h3 class="font-headline text-headline-md text-light-on-surface uppercase leading-tight text-balance">
                    {{ currentIssue.title }}
                </h3>
                <p class="font-body text-body-md text-light-on-surface-variant text-pretty">
                    {{ currentIssue.desc }}
                </p>
                <a
                    :href="`/${locale}/${currentIssue.href}`"
                    class="inline-flex items-center justify-center gap-gutter-sm px-gutter-lg py-2 rounded-full border border-light-primary bg-light-surface-bright text-light-primary hover:bg-light-primary-container transition-colors duration-state-change"
                >
                    <span class="font-label text-label-lg">İncele</span>
                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">arrow_forward</span>
                </a>
            </div>
        </div>
    </section>
</template>
