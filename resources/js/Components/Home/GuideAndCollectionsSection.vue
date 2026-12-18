<script setup>
import { ref } from 'vue';

defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

const activeDot = ref(0);

const collections = [
    { key: 'quran', title: "Kur'ân-ı Kerîm", image: 'https://lh3.googleusercontent.com/aida/ALJJyrBCkhYWYDCjH7xx1JvtiU0uq99MH8ib1SwvjFk4oJ8eibls6xY4i1cl-HKCpYJylh5LSINtZjGedubiOVwBnk3Pbx_7uJTmNS6kIYYSG3Pv88a5hhjj2ImVpCkPt6sN9Ol5WwFQFJ4XSYgtY1TiBdfNJLfCFI7g9pC-hVDCgOZVRwfWr9M_ZKfnxRI4yw2XrrfyUStbOBs9wNh6f65nf4Rv5rvFYPwrfy0LwwuKmbMmko8', alt: "Rahle üzerinde Kur'ân-ı Kerîm", href: 'kuran/fatiha' },
    { key: 'hadith', title: 'Hadis Külliyatı', image: 'https://lh3.googleusercontent.com/aida/ALJJyrA8IwWjUD14Ac0viw5UMEj3xYgMbtIFT3Jir8VoxenQtjLPt6TjHY2b0ORktYPXguk1LS4APvLW8fwDDytR0G85p-RGkl5drRg6dCNwoaKUSN2qne5_KRKUyZGwRp0jIRE9_UAiCjSwFNwHNTOxD8BH1iNgTp8rcMaoAUOGmiRRb13MA1eq7fi4ct0xOJxD9ez5Nt3jLEb60iamV5IPFu2H17kha20ncTwb-wOIdyvaJcR6', alt: 'Ciltli Hadis Külliyatı kitapları', href: 'ara/tur/hadith' },
    { key: 'sciences', title: 'İslâm İlimleri', image: 'https://lh3.googleusercontent.com/aida/ALJJyrD5CcDZ62m2460vjHaAzqQh5N8Yq2v77cUhJmUgCKdyqKjFBqWVpXnVjy1MsS_AjuVfOLoMwsZudwC6PRLaLRrj1Qxb9UmbDsEln24XkTAvyKKqe3ZMYy4Z_p-26zEhM4IOwtPmNseIfyeQZySNwCC_0x6V0uJrShUFQ8uCSAAT-03fazxvhOJEqSDfHZxh1tpVZoFFSaeucnvwqWGNbXzUNV--7zUxDdFGsq6iSOqBRSlXsps', alt: 'Pirinç usturlab', href: 'dokumantasyon' },
    { key: 'classics', title: 'Klasik Eserler', image: 'https://lh3.googleusercontent.com/aida/ALJJyrBeugHHJ5c1ZWOzQ2-7ObxwzKVl0oT0Zp_f0KqRZSmgqTyFTUdct-hFAcKV6fMNdIX3cn3rqE_XXw1ov-kZx_KJmHN4tL75v7Fx5-1AoJyEVtkpPknNveDv-Xq6KEdoe5I9aY_2XblsvOO7Z36Tx509hYisi6hfK50aj9NEecueiQvy99sboZSFXlVbTyVe8xO16lCzeQobKNVS2DDVy5Sx7MNgR9F0s438IvldLtg0XRe7Cg', alt: 'Mühürlü klasik el yazması tomarları', href: 'ara/tur/work' },
];
</script>

<template>
    <section class="max-w-7xl mx-auto px-page-margin py-gutter-xl border-t border-light-outline-variant">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-start">
            <!-- Left: Nasıl Kullanılır? -->
            <div class="lg:col-span-5 grid grid-cols-1 sm:grid-cols-12 gap-gutter-md items-center">
                <div class="sm:col-span-5 flex justify-center">
                    <img
                        src="https://lh3.googleusercontent.com/aida/ALJJyrDvIYgZMYikgrXb1hm4Z7lqgx0oc-W4oweDg5OTw0fRWmbP_GATsL7FA_hfDjk7x3mCCQmHNsxmb7DPdDeqbwSW5lDBcjKxgh5_RiQrKMoAxJMbspjcvRa9xAHW7eNNi54xG_tgOuyJ0YZFX8x3mPXVh6MistzYAEZP5iZKF_qpeAZxflR-xdzwjpgW3CubVibcQsYW8WshaNURCmaDUGG7WWR-Snr1npSSheV0lK4CbXHTHvHcw33oGOL336wS"
                        alt="Lale tezhipli el yazması sayfalar"
                        referrerpolicy="no-referrer"
                        class="w-40 h-52 object-contain"
                        loading="lazy"
                    >
                </div>
                <div class="sm:col-span-7 flex flex-col items-start gap-gutter-sm">
                    <span class="font-label text-label-sm text-light-primary uppercase tracking-widest">NASIL KULLANILIR?</span>
                    <h2 class="font-headline text-headline-md text-light-on-surface leading-tight text-balance">
                        Sitede Araştırma Yapmak
                    </h2>
                    <p class="font-body text-body-md text-light-on-surface-variant text-pretty">
                        Ayet, hadis, konu ve eserler arasında nasıl etkili araştırma yapabileceğini keşfet.
                    </p>
                    <a
                        :href="`/${locale}/dokumantasyon/rehber/arama`"
                        class="mt-1 inline-flex items-center justify-center gap-gutter-sm px-gutter-md py-1.5 rounded-full border border-light-primary bg-light-surface-bright text-light-primary hover:bg-light-primary-container transition-colors duration-state-change"
                    >
                        <span class="font-label text-label-md">Rehbere Git</span>
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">arrow_forward</span>
                    </a>
                </div>
            </div>

            <!-- Right: Koleksiyonları Keşfet -->
            <div class="lg:col-span-7 flex flex-col gap-gutter-md lg:border-l lg:border-light-outline-variant lg:pl-gutter-xl">
                <a :href="`/${locale}/ara`" class="inline-flex items-center gap-gutter-sm group w-fit">
                    <h2 class="font-headline text-headline-md text-light-on-surface group-hover:text-light-primary transition-colors duration-state-change">
                        Koleksiyonları Keşfet
                    </h2>
                    <span class="material-symbols-outlined text-headline-sm text-light-primary" aria-hidden="true">arrow_forward</span>
                </a>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-gutter-md items-stretch">
                    <a
                        v-for="col in collections"
                        :key="col.key"
                        :href="`/${locale}/${col.href}`"
                        class="h-full rounded-md bg-light-surface-container border border-light-outline-variant p-gutter-sm flex flex-col items-center justify-between text-center gap-gutter-sm hover:bg-light-surface-container-high transition-colors duration-state-change"
                    >
                        <img
                            :src="col.image"
                            :alt="col.alt"
                            referrerpolicy="no-referrer"
                            class="w-full h-24 object-contain"
                            loading="lazy"
                        >
                        <span class="font-title text-title-lg text-light-on-surface leading-tight">
                            {{ col.title }}
                        </span>
                    </a>
                </div>

                <!-- Pagination Dots -->
                <div class="flex items-center justify-center gap-gutter-sm pt-1" role="tablist" aria-label="Koleksiyon sayfaları">
                    <button
                        v-for="n in 5"
                        :key="n"
                        type="button"
                        :aria-label="`Sayfa ${n}`"
                        :class="activeDot === n - 1 ? 'w-2.5 h-2.5 bg-light-primary' : 'w-2 h-2 bg-light-outline-variant hover:bg-light-outline'"
                        class="rounded-full transition-colors duration-state-change"
                        @click="activeDot = n - 1"
                    />
                </div>
            </div>
        </div>
    </section>

    <!-- Historic Istanbul Skyline Panorama -->
    <div class="w-full pt-gutter-md overflow-hidden">
        <div class="w-full max-w-7xl mx-auto px-page-margin">
            <div class="w-full [mask-image:linear-gradient(to_right,transparent_0%,black_4%,black_96%,transparent_100%)]">
                <img
                    src="https://lh3.googleusercontent.com/aida/ALJJyrCJ4u-2TBDdwMlqGHSSWj5KxGMvbXWRk4rRAkkiyjjci3Xu6S6KKyeAUx3_shL78ByzUiEh4BLv3dWMnomUsfcgoZtZ8Hki-TTs4Y-GuVQ4KFqQHLRg7_wFHDPiK3z91W-E_cYTu0WnCpcJ6Wv_5sEqh-tc_LwOr6xt0dyS2f01LOy604CoWQVYTed4dU9SlK4IpKHc2VNXEArx5Fo7jRqrcgl13G6LFIACcFqnp6Oi8IbxzO_U0ddSQFMv3jk3"
                    alt="Tarihi İstanbul silüeti ve Haliç gravürü"
                    referrerpolicy="no-referrer"
                    class="w-full h-52 object-cover object-bottom opacity-65 [mask-image:linear-gradient(to_bottom,transparent_0%,black_40%,black_100%)]"
                    loading="lazy"
                >
            </div>
        </div>
    </div>
</template>
