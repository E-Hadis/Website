<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    locale: { type: String, default: 'tr' },
    page: { type: Object, required: true },
});
</script>

<template>
    <Head :title="page.title" />

    <AppLayout :locale="locale" active-nav="docs">
        <section class="max-w-7xl mx-auto px-page-margin py-gutter-xl grid grid-cols-1 lg:grid-cols-12 gap-gutter-xl items-start">
            <!-- Left Navigation Sidebar -->
            <aside class="lg:col-span-3 rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-md">
                <div
                    v-for="(section, sIdx) in page.navigation?.sections || []"
                    :key="sIdx"
                    class="mb-gutter-md last:mb-0"
                >
                    <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest mb-gutter-sm">
                        {{ section.title }}
                    </h3>
                    <ul class="flex flex-col gap-1">
                        <li v-for="item in section.items || []" :key="item.slug">
                            <a
                                :href="`/${locale}/${locale === 'tr' ? 'dokumantasyon' : 'docs'}${item.slug === 'index' ? '' : '/' + item.slug}`"
                                :class="
                                    item.slug === page.slug
                                        ? 'bg-light-primary-container text-light-on-primary-container font-semibold'
                                        : 'text-light-on-surface-variant hover:bg-light-surface-container-low hover:text-light-primary'
                                "
                                class="block px-3 py-1.5 rounded-md font-headline text-body-md transition-colors"
                            >
                                {{ item.title }}
                            </a>
                        </li>
                    </ul>
                </div>
            </aside>

            <!-- Center Rendered Markdown Article -->
            <article
                :dir="page.dir || 'ltr'"
                class="lg:col-span-6 rounded-lg bg-light-surface-bright border border-light-outline-variant p-gutter-xl"
            >
                <span class="font-label text-label-sm text-light-tertiary uppercase tracking-widest">
                    DOKÜMANTASYON
                </span>
                <h1 class="mt-1 font-display text-headline-lg text-light-on-surface">
                    {{ page.title }}
                </h1>
                <p v-if="page.description" class="mt-gutter-xs font-headline italic text-body-lg text-light-on-surface-variant">
                    {{ page.description }}
                </p>

                <hr class="my-gutter-lg border-light-outline-variant">

                <div
                    class="space-y-4 font-body text-body-md text-light-on-surface leading-relaxed [&_h1]:font-headline [&_h1]:text-headline-md [&_h1]:mt-6 [&_h2]:font-headline [&_h2]:text-headline-sm [&_h2]:text-light-primary [&_h2]:mt-6 [&_ul]:list-disc [&_ul]:pl-6 [&_code]:font-mono [&_code]:bg-light-surface-container [&_code]:px-1.5 [&_code]:py-0.5 [&_code]:rounded-sm"
                    v-html="page.html"
                />
            </article>

            <!-- Right Table of Contents -->
            <aside class="lg:col-span-3 rounded-lg bg-light-surface-container-low border border-light-outline-variant p-gutter-md">
                <h3 class="font-label text-label-sm text-light-primary uppercase tracking-widest mb-gutter-sm">
                    İçindekiler
                </h3>
                <ul class="flex flex-col gap-1.5">
                    <li v-for="h in page.toc || []" :key="h.anchor">
                        <a
                            :href="`#${h.anchor}`"
                            :class="h.level > 2 ? 'pl-3 text-body-sm' : 'text-body-md'"
                            class="block font-headline text-light-on-surface-variant hover:text-light-primary transition-colors"
                        >
                            {{ h.text }}
                        </a>
                    </li>
                </ul>
            </aside>
        </section>
    </AppLayout>
</template>
