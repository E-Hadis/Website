<script setup>
import BrandMark from './BrandMark.vue';

const props = defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

function changeLanguage(event) {
    const nextLocale = event.target.value;
    if (nextLocale && nextLocale !== props.locale) {
        window.location.href = `/${nextLocale}`;
    }
}
</script>

<template>
    <footer class="bg-light-surface-container border-t border-light-outline-variant text-light-on-surface">
        <div class="max-w-7xl mx-auto px-page-margin py-gutter-lg">
            <div class="flex flex-col md:flex-row items-center justify-between gap-gutter-lg">
                <BrandMark :compact="true" :href="`/${locale}`" />

                <!-- Footer Links -->
                <nav aria-label="Alt Menü" class="flex flex-wrap items-center justify-center gap-gutter-lg">
                    <a :href="`/${locale}/dokumantasyon`" class="font-label text-label-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change">
                        Hakkımızda
                    </a>
                    <a :href="`/${locale}/dokumantasyon/rehber/kaynak-ve-lisans`" class="font-label text-label-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change">
                        Kaynak İlkelerimiz
                    </a>
                    <a :href="`/${locale}/dokumantasyon/rehber/arama`" class="font-label text-label-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change">
                        Arama Rehberi
                    </a>
                    <a :href="`/${locale}/dokumantasyon/rehber/hadis-agaci`" class="font-label text-label-md text-light-on-surface-variant hover:text-light-primary transition-colors duration-state-change">
                        Hadis Ağacı
                    </a>
                </nav>

                <!-- Social & Share Actions -->
                <div class="flex items-center gap-gutter-sm">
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

            <!-- Documentation & Site Language Row -->
            <div class="mt-gutter-md pt-gutter-md border-t border-light-outline-variant flex flex-col lg:flex-row items-center justify-between gap-gutter-md">
                <div class="flex flex-wrap items-center justify-center lg:justify-start gap-x-gutter-md gap-y-1.5 text-light-on-surface-variant">
                    <span class="inline-flex items-center gap-1 font-label text-label-sm uppercase tracking-wider text-light-primary">
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">code</span>
                        Dokümantasyon &amp; Şema:
                    </span>
                    <a :href="`/${locale}/dokumantasyon`" class="font-label text-label-sm hover:text-light-primary transition-colors">
                        Kullanım Kılavuzu
                    </a>
                    <a :href="`/${locale}/dokumantasyon/rehber/hadis-agaci`" class="font-label text-label-sm hover:text-light-primary transition-colors">
                        İsnâd &amp; Râvi Veri Şeması
                    </a>
                    <a href="/sitemap.xml" class="font-mono text-label-sm hover:text-light-primary transition-colors">
                        sitemap.xml
                    </a>
                </div>

                <div class="flex items-center gap-2">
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
            </div>

            <div class="mt-gutter-md pt-gutter-md border-t border-light-outline-variant flex flex-col sm:flex-row items-center justify-between gap-gutter-sm text-light-on-surface-variant">
                <span class="font-body text-body-sm">© 2026 e-Hadis — Tüm kaynaklar tahkîk ve isnâd esaslıdır.</span>
                <span class="font-mono text-mono-md">Kütüb-i Sitte • Tefsîr • Klasik Arşiv</span>
            </div>
        </div>
    </footer>
</template>
