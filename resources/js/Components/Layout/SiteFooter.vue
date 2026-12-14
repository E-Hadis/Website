<script setup>
import BrandMark from './BrandMark.vue';

const props = defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

const libraryLinks = [
    { label: "Kur'ân-ı Kerîm", path: 'kuran/fatiha', icon: 'menu_book' },
    { label: 'Hadis Külliyatı', path: 'ara/tur/hadith', icon: 'library_books' },
    { label: 'Klasik Eserler', path: 'ara/tur/work', icon: 'history_edu' },
    { label: 'Râviler & İsnâd', path: 'dokumantasyon/rehber/hadis-agaci', icon: 'account_tree' },
    { label: 'Kütüphanede Ara', path: 'ara', icon: 'search' },
];

const toolLinks = [
    { label: 'Meal Karşılaştırma', path: 'mealler/karsilastir/1/1/1,2' },
    { label: 'Ortak Çoklu Okuyucu', path: 'okuyucu/ayet/1/1/t-1' },
    { label: 'Namaz Vakitleri', path: 'namaz-vakitleri/tr/istanbul/diyanet/2026-12' },
    { label: 'Kaydedilenler', path: 'hesap/yer-imleri' },
    { label: 'Okuma Tercihleri', path: 'hesap/okuma-tercihleri' },
];

const guideLinks = [
    { label: 'Dokümantasyon', path: 'dokumantasyon' },
    { label: 'Arama Rehberi', path: 'dokumantasyon/rehber/arama' },
    { label: 'Hadis Ağacı & İsnâd', path: 'dokumantasyon/rehber/hadis-agaci' },
    { label: 'Kaynak & Lisans İlkeleri', path: 'dokumantasyon/rehber/kaynak-ve-lisans' },
];

function changeLanguage(event) {
    const nextLocale = event.target.value;
    if (nextLocale && nextLocale !== props.locale) {
        window.location.href = `/${nextLocale}`;
    }
}

function scrollToTop() {
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
</script>

<template>
    <footer class="relative bg-light-surface-container border-t border-light-outline-variant text-light-on-surface mt-section">
        <!-- Subtle Ornamental Gold Top Crest -->
        <div class="max-w-7xl mx-auto px-page-margin">
            <div class="flex items-center justify-center gap-gutter-md -mt-3" aria-hidden="true">
                <span class="px-gutter-md py-0.5 rounded-full bg-light-surface-bright border border-light-outline-variant text-accent font-headline text-body-sm shadow-xs">
                    ❖
                </span>
            </div>
        </div>

        <div class="max-w-7xl mx-auto px-page-margin pt-gutter-xl pb-gutter-lg">
            <!-- Main 4-Column Library Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-gutter-xl">
                <!-- Col 1: Brand & Scholarly Pledge -->
                <div class="lg:col-span-4 flex flex-col gap-gutter-md">
                    <BrandMark :compact="true" :href="`/${locale}`" />

                    <p class="font-body text-body-sm text-light-on-surface-variant leading-relaxed text-pretty max-w-sm">
                        Kur'ân-ı Kerîm, hadis rivâyetleri, isnâd zincirleri, tefsîr ve şerhleri kaynak atfı ve ilmî tahkîk ilkeleri korunarak sunan çok dilli dijital kütüphane.
                    </p>

                    <!-- Scholarly Integrity Badge -->
                    <div class="inline-flex items-center gap-gutter-sm px-gutter-md py-1.5 rounded-md bg-light-surface-container-low border border-light-outline-variant w-fit">
                        <span class="material-symbols-outlined text-body-md text-light-tertiary" aria-hidden="true">verified</span>
                        <span class="font-label text-label-sm text-light-on-surface-variant">
                            Kaynak Atıflı • İsnâd Esaslı • Çok Dilli
                        </span>
                    </div>

                    <!-- Social, GitHub & Share Actions -->
                    <div class="flex items-center gap-gutter-sm pt-1">
                        <a
                            href="https://github.com/E-Hadis/Website"
                            target="_blank"
                            rel="noopener noreferrer"
                            aria-label="GitHub"
                            title="GitHub — E-Hadis"
                            class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        >
                            <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M12 2C6.477 2 2 6.484 2 12.017c0 4.425 2.865 8.18 6.839 9.504.5.092.682-.217.682-.483 0-.237-.008-.868-.013-1.703-2.782.605-3.369-1.343-3.369-1.343-.454-1.158-1.11-1.466-1.11-1.466-.908-.62.069-.608.069-.608 1.003.07 1.53 1.032 1.53 1.032.892 1.53 2.341 1.088 2.91.832.092-.647.35-1.088.636-1.338-2.22-.253-4.555-1.113-4.555-4.951 0-1.093.39-1.988 1.029-2.688-.103-.253-.446-1.272.098-2.65 0 0 .84-.27 2.75 1.026A9.564 9.564 0 0 1 12 6.844a9.59 9.59 0 0 1 2.504.337c1.909-1.296 2.747-1.027 2.747-1.027.546 1.379.202 2.398.1 2.651.64.7 1.028 1.595 1.028 2.688 0 3.848-2.339 4.695-4.566 4.943.359.309.678.92.678 1.855 0 1.338-.012 2.419-.012 2.747 0 .268.18.58.688.482A10.02 10.02 0 0 0 22 12.017C22 6.484 17.522 2 12 2Z" />
                            </svg>
                        </a>
                        <a href="#youtube" aria-label="YouTube" class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change">
                            <span class="material-symbols-outlined text-body-md" aria-hidden="true">play_circle</span>
                        </a>
                        <a href="#galeri" aria-label="Galeri" class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change">
                            <span class="material-symbols-outlined text-body-md" aria-hidden="true">photo_camera</span>
                        </a>
                        <a href="#paylas" aria-label="Paylaş" class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change">
                            <span class="material-symbols-outlined text-body-md" aria-hidden="true">share</span>
                        </a>
                        <a href="#bulten" aria-label="Bülten" class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change">
                            <span class="material-symbols-outlined text-body-md" aria-hidden="true">send</span>
                        </a>
                    </div>
                </div>

                <!-- Col 2: Kütüphane -->
                <div class="lg:col-span-3 flex flex-col gap-gutter-sm">
                    <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest">
                        Kütüphane
                    </h3>
                    <ul class="flex flex-col gap-2">
                        <li v-for="item in libraryLinks" :key="item.path">
                            <a
                                :href="`/${locale}/${item.path}`"
                                class="inline-flex items-center gap-gutter-sm font-headline text-body-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change"
                            >
                                <span class="material-symbols-outlined text-body-sm text-light-tertiary" aria-hidden="true">{{ item.icon }}</span>
                                <span>{{ item.label }}</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Col 3: Araştırma Araçları -->
                <div class="lg:col-span-2 flex flex-col gap-gutter-sm">
                    <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest">
                        Araçlar
                    </h3>
                    <ul class="flex flex-col gap-2">
                        <li v-for="item in toolLinks" :key="item.path">
                            <a
                                :href="`/${locale}/${item.path}`"
                                class="font-headline text-body-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change"
                            >
                                {{ item.label }}
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Col 4: Rehber & İlkeler -->
                <div class="lg:col-span-3 flex flex-col gap-gutter-sm">
                    <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest">
                        Rehber &amp; İlkeler
                    </h3>
                    <ul class="flex flex-col gap-2">
                        <li v-for="item in guideLinks" :key="item.path">
                            <a
                                :href="`/${locale}/${item.path}`"
                                class="font-headline text-body-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change"
                            >
                                {{ item.label }}
                            </a>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- Middle Strip: Open Data / Docs + Language Switcher + Back to Top -->
            <div class="mt-gutter-xl pt-gutter-md border-t border-light-outline-variant flex flex-col lg:flex-row items-center justify-between gap-gutter-md">
                <div class="flex flex-wrap items-center justify-center lg:justify-start gap-x-gutter-md gap-y-1.5 text-light-on-surface-variant">
                    <span class="inline-flex items-center gap-1 font-label text-label-sm uppercase tracking-wider text-light-primary">
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">code</span>
                        Açık Veri &amp; Teknik:
                    </span>
                    <a
                        href="https://github.com/E-Hadis/Website"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center gap-1 font-label text-label-sm hover:text-light-primary transition-colors"
                    >
                        <span>GitHub</span>
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">open_in_new</span>
                    </a>
                    <a :href="`/${locale}/dokumantasyon`" class="font-label text-label-sm hover:text-light-primary transition-colors">
                        Dokümantasyon
                    </a>
                    <a :href="`/${locale}/dokumantasyon/rehber/hadis-agaci`" class="font-label text-label-sm hover:text-light-primary transition-colors">
                        İsnâd Veri Şeması
                    </a>
                    <a href="/sitemap.xml" class="font-mono text-label-sm hover:text-light-primary transition-colors">
                        sitemap.xml
                    </a>
                </div>

                <div class="flex flex-wrap items-center justify-center gap-gutter-sm">
                    <div class="inline-flex items-center gap-2">
                        <span class="material-symbols-outlined text-body-sm text-light-on-surface-variant" aria-hidden="true">language</span>
                        <label for="site-lang-select" class="font-label text-label-sm text-light-on-surface-variant">Site Dili:</label>
                        <select
                            id="site-lang-select"
                            :value="locale"
                            aria-label="Site Dili"
                            class="rounded-full border border-light-outline-variant bg-light-surface-bright px-3 py-1 font-label text-label-sm text-light-on-surface focus:border-light-primary focus:outline-none cursor-pointer"
                            @change="changeLanguage"
                        >
                            <option value="tr">Türkçe</option>
                            <option value="ar">العربية (Arapça)</option>
                            <option value="en">English</option>
                        </select>
                    </div>

                    <button
                        type="button"
                        aria-label="Yukarı çık"
                        class="inline-flex items-center gap-1 px-3 py-1 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change font-label text-label-sm"
                        @click="scrollToTop"
                    >
                        <span>Yukarı</span>
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">arrow_upward</span>
                    </button>
                </div>
            </div>

            <!-- Bottom Copyright & Colophon -->
            <div class="mt-gutter-md pt-gutter-md border-t border-light-outline-variant flex flex-col sm:flex-row items-center justify-between gap-gutter-sm text-light-on-surface-variant">
                <span class="font-body text-body-sm">© 2026 e-Hadis — Tüm kaynaklar tahkîk, isnâd ve telif atfı esaslıdır.</span>
                <span class="font-mono text-mono-md">Kütüb-i Sitte • Kur'ân &amp; Tefsîr • İsnâd Grafiği</span>
            </div>
        </div>
    </footer>
</template>
