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

                    <!-- Social, GitHub & Share Actions (Unified Original Brand SVGs) -->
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
                        <a
                            href="#youtube"
                            aria-label="YouTube"
                            title="YouTube"
                            class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        >
                            <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814ZM9.545 15.568V8.432L15.818 12l-6.273 3.568Z" />
                            </svg>
                        </a>
                        <a
                            href="#instagram"
                            aria-label="Instagram"
                            title="Instagram"
                            class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        >
                            <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069ZM12 0C8.741 0 8.333.014 7.053.072 2.695.272.273 2.69.073 7.052.014 8.333 0 8.741 0 12c0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98C8.333 23.986 8.741 24 12 24c3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98C15.668.014 15.259 0 12 0Zm0 5.838a6.162 6.162 0 1 0 0 12.324 6.162 6.162 0 0 0 0-12.324ZM12 16a4 4 0 1 1 0-8 4 4 0 0 1 0 8Zm6.406-11.845a1.44 1.44 0 1 0 0 2.881 1.44 1.44 0 0 0 0-2.881Z" />
                            </svg>
                        </a>
                        <a
                            href="#x"
                            aria-label="X"
                            title="X"
                            class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        >
                            <svg class="w-3.5 h-3.5 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z" />
                            </svg>
                        </a>
                        <a
                            href="#telegram"
                            aria-label="Telegram"
                            title="Telegram"
                            class="w-8 h-8 rounded-full border border-light-outline-variant bg-light-surface-bright inline-flex items-center justify-center text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        >
                            <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0Zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635Z" />
                            </svg>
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
