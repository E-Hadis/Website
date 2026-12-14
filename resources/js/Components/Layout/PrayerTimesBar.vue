<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    locale: {
        type: String,
        default: 'tr',
    },
});

const prayerLabels = ['İmsak', 'Güneş', 'Öğle', 'İkindi', 'Akşam', 'Yatsı'];

const prayerCities = [
    { slug: 'istanbul', country: 'tr', name: 'İstanbul', region: 'Türkiye', lat: 41.01, lon: 28.97, next: 'İkindi', times: ['06:18', '07:49', '13:02', '15:38', '18:04', '19:29'] },
    { slug: 'ankara', country: 'tr', name: 'Ankara', region: 'Türkiye', lat: 39.93, lon: 32.85, next: 'İkindi', times: ['06:02', '07:31', '12:46', '15:24', '17:51', '19:15'] },
    { slug: 'izmir', country: 'tr', name: 'İzmir', region: 'Türkiye', lat: 38.42, lon: 27.14, next: 'İkindi', times: ['06:22', '07:48', '13:09', '15:49', '18:18', '19:40'] },
    { slug: 'bursa', country: 'tr', name: 'Bursa', region: 'Türkiye', lat: 40.18, lon: 29.06, next: 'İkindi', times: ['06:16', '07:45', '13:01', '15:39', '18:06', '19:30'] },
    { slug: 'konya', country: 'tr', name: 'Konya', region: 'Türkiye', lat: 37.87, lon: 32.48, next: 'İkindi', times: ['06:00', '07:25', '12:47', '15:29', '17:58', '19:19'] },
    { slug: 'trabzon', country: 'tr', name: 'Trabzon', region: 'Türkiye', lat: 41.0, lon: 39.72, next: 'İkindi', times: ['05:35', '07:06', '12:19', '14:55', '17:21', '18:46'] },
    { slug: 'gaziantep', country: 'tr', name: 'Gaziantep', region: 'Türkiye', lat: 37.06, lon: 37.38, next: 'İkindi', times: ['05:39', '07:02', '12:27', '15:11', '17:41', '19:01'] },
    { slug: 'mekke', country: 'sa', name: 'Mekke', region: 'Suudi Arabistan', lat: 21.42, lon: 39.82, next: 'İkindi', times: ['05:24', '06:43', '12:18', '15:31', '17:52', '19:22'] },
    { slug: 'medine', country: 'sa', name: 'Medine', region: 'Suudi Arabistan', lat: 24.47, lon: 39.61, next: 'İkindi', times: ['05:27', '06:49', '12:19', '15:27', '17:48', '19:18'] },
    { slug: 'kudus', country: 'ps', name: 'Kudüs', region: 'Filistin', lat: 31.77, lon: 35.21, next: 'İkindi', times: ['04:56', '06:24', '11:37', '14:26', '16:49', '18:09'] },
];

const isExpanded = ref(true);
const activeCity = ref({ ...prayerCities[0] });
const cityQuery = ref(prayerCities[0].name);
const dropdownOpen = ref(false);
const selectedMethod = ref('diyanet');
const wrapRef = ref(null);

const todayLabel = computed(() => {
    try {
        return new Intl.DateTimeFormat(props.locale === 'ar' ? 'ar-SA' : props.locale === 'en' ? 'en-US' : 'tr-TR', {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        }).format(new Date());
    } catch {
        return '';
    }
});

function normalizeTr(str) {
    return str.toLocaleLowerCase('tr-TR').replace(/â/g, 'a').replace(/î/g, 'i').replace(/û/g, 'u');
}

const filteredCities = computed(() => {
    const q = normalizeTr(cityQuery.value.trim());
    if (!q) return prayerCities;
    return prayerCities.filter((c) => normalizeTr(`${c.name} ${c.region}`).includes(q));
});

const ribbonSummary = computed(() =>
    prayerLabels.map((label, idx) => `${label} ${activeCity.value.times[idx]}`).join('  •  ')
);

async function fetchPrayerTimes() {
    const city = activeCity.value;
    const now = new Date();
    const ym = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
    const todayStr = `${ym}-${String(now.getDate()).padStart(2, '0')}`;

    try {
        const res = await fetch(`/${props.locale}/namaz-vakitleri/${city.country}/${city.slug}/${selectedMethod.value}/${ym}`, {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) return;
        const json = await res.json();
        const today = (json.days || []).find((d) => d.date === todayStr) || (json.days || [])[0];
        if (today) {
            activeCity.value = {
                ...city,
                times: [today.fajr, today.sunrise, today.dhuhr, today.asr, today.maghrib, today.isha],
            };
        }
    } catch {
        // Keep local fallback timings cleanly
    }
}

function selectCity(city) {
    activeCity.value = { ...city };
    cityQuery.value = city.name;
    dropdownOpen.value = false;
    fetchPrayerTimes();
}

function detectLocation() {
    if (!navigator.geolocation) {
        selectCity(prayerCities[0]);
        return;
    }
    cityQuery.value = 'Konum alınıyor...';
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const { latitude: lat, longitude: lon } = pos.coords;
            let closest = prayerCities[0];
            let minD = Infinity;
            for (const c of prayerCities) {
                const d = (c.lat - lat) ** 2 + (c.lon - lon) ** 2;
                if (d < minD) {
                    minD = d;
                    closest = c;
                }
            }
            selectCity(closest);
        },
        () => {
            cityQuery.value = activeCity.value.name;
        },
        { timeout: 4000 }
    );
}

function onDocClick(e) {
    if (wrapRef.value && !wrapRef.value.contains(e.target)) {
        dropdownOpen.value = false;
    }
}

onMounted(() => {
    document.addEventListener('click', onDocClick);
});

onBeforeUnmount(() => {
    document.removeEventListener('click', onDocClick);
});
</script>

<template>
    <div id="prayer-bar" class="border-t border-light-outline-variant bg-light-surface-container-low">
        <div class="max-w-7xl mx-auto px-page-margin">
            <!-- Expanded View -->
            <div v-show="isExpanded" class="py-2 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-1.5">
                <div class="flex flex-wrap items-center gap-1.5">
                    <div class="inline-flex items-center gap-1 text-light-primary">
                        <span class="material-symbols-outlined text-body-md" aria-hidden="true">schedule</span>
                        <span class="font-headline text-body-md text-light-on-surface">Namaz Vakitleri</span>
                    </div>

                    <span class="text-light-outline-variant" aria-hidden="true">•</span>

                    <!-- City Search Input + Dropdown -->
                    <div ref="wrapRef" class="relative">
                        <div class="flex items-center rounded-full bg-light-surface-bright border border-light-outline-variant px-2 py-0.5 gap-1 focus-within:border-light-primary transition-colors duration-state-change">
                            <span class="material-symbols-outlined text-body-sm text-light-on-surface-variant" aria-hidden="true">location_on</span>
                            <input
                                v-model="cityQuery"
                                type="text"
                                aria-label="Şehir ara"
                                placeholder="Şehir ara..."
                                class="w-24 bg-transparent border-none p-0 focus:outline-none focus:ring-0 font-headline text-body-sm text-light-on-surface placeholder:text-light-on-surface-variant"
                                @focus="dropdownOpen = true"
                                @input="dropdownOpen = true"
                            >
                            <span class="material-symbols-outlined text-body-sm text-light-on-surface-variant" aria-hidden="true">search</span>
                        </div>

                        <div
                            v-show="dropdownOpen"
                            class="absolute left-0 top-full mt-1 w-56 max-h-56 overflow-y-auto rounded-md bg-light-surface-bright border border-light-outline-variant shadow-md z-50 divide-y divide-light-outline-variant"
                        >
                            <div v-if="filteredCities.length === 0" class="px-3 py-2 font-headline italic text-body-sm text-light-on-surface-variant">
                                Şehir bulunamadı.
                            </div>
                            <button
                                v-for="c in filteredCities"
                                :key="c.slug"
                                type="button"
                                class="w-full text-left px-3 py-1.5 hover:bg-light-surface-container-low flex items-center justify-between gap-2 transition-colors duration-state-change"
                                @click="selectCity(c)"
                            >
                                <span class="font-headline text-body-md text-light-on-surface">{{ c.name }}</span>
                                <span class="font-headline italic text-body-sm text-light-on-surface-variant">{{ c.region }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Use Current Location -->
                    <button
                        type="button"
                        title="Konuma göre vakitleri getir"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        @click="detectLocation"
                    >
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">my_location</span>
                        <span class="font-headline text-body-sm">Konumum</span>
                    </button>

                    <!-- Method Selector -->
                    <div class="inline-flex items-center gap-1 rounded-full border border-light-outline-variant bg-light-surface-bright px-2 py-0.5">
                        <span class="material-symbols-outlined text-body-sm text-light-tertiary" aria-hidden="true">api</span>
                        <select
                            v-model="selectedMethod"
                            aria-label="Namaz vakti hesaplama kaynağı"
                            class="bg-transparent border-none p-0 pr-4 focus:outline-none focus:ring-0 font-headline text-body-sm text-light-on-surface cursor-pointer"
                            @change="fetchPrayerTimes"
                        >
                            <option value="diyanet">Diyanet İşleri</option>
                            <option value="aladhan-mwl">MWL (Dünya İslâm Birliği)</option>
                            <option value="aladhan-makkah">Ümmü'l-Kurâ</option>
                        </select>
                    </div>

                    <span class="hidden 2xl:inline font-headline italic text-body-sm text-light-on-surface-variant">
                        {{ todayLabel }}
                    </span>
                </div>

                <!-- Right: 6 Prayer Times + Collapse -->
                <div class="flex flex-wrap items-center justify-between lg:justify-end gap-1.5">
                    <div class="flex flex-wrap items-center gap-1">
                        <div
                            v-for="(label, idx) in prayerLabels"
                            :key="label"
                            :class="
                                label === activeCity.next
                                    ? 'border-light-primary bg-light-primary-container text-light-on-primary-container'
                                    : 'border-light-outline-variant bg-light-surface-bright text-light-on-surface'
                            "
                            class="px-2.5 py-0.5 rounded-md border flex items-center gap-1.5"
                        >
                            <span
                                :class="label === activeCity.next ? 'text-light-primary font-semibold' : 'text-light-on-surface-variant'"
                                class="font-headline text-body-sm"
                            >
                                {{ label }}
                            </span>
                            <span class="font-headline text-body-sm font-semibold tabular-nums">
                                {{ activeCity.times[idx] }}
                            </span>
                        </div>
                    </div>

                    <button
                        type="button"
                        aria-label="Namaz vakitlerini şerit haline küçült"
                        title="Şerit olarak küçült"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-on-surface-variant hover:text-light-primary hover:border-light-primary transition-colors duration-state-change"
                        @click="isExpanded = false"
                    >
                        <span class="font-headline text-body-sm">Şerit</span>
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">expand_less</span>
                    </button>
                </div>
            </div>

            <!-- Collapsed Slim Ribbon View -->
            <div v-show="!isExpanded" class="py-1.5 flex items-center justify-between gap-gutter-md">
                <div class="flex items-center gap-gutter-sm min-w-0 overflow-hidden">
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-light-primary text-light-on-primary shrink-0">
                        <span class="material-symbols-outlined text-body-sm" aria-hidden="true">schedule</span>
                        <span class="font-headline text-body-sm">{{ activeCity.name }}</span>
                    </span>
                    <p class="font-headline text-body-sm text-light-on-surface truncate tabular-nums">
                        {{ ribbonSummary }}
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Namaz vakitlerini genişlet"
                    class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full border border-light-outline-variant bg-light-surface-bright text-light-primary hover:bg-light-primary-container transition-colors duration-state-change shrink-0"
                    @click="isExpanded = true"
                >
                    <span class="font-headline text-body-sm">Vakitleri Aç</span>
                    <span class="material-symbols-outlined text-body-sm" aria-hidden="true">expand_more</span>
                </button>
            </div>
        </div>
    </div>
</template>
