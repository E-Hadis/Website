<script setup>
defineProps({
    compact: {
        type: Boolean,
        default: false,
    },
    href: {
        type: String,
        default: '/',
    },
});
</script>

<template>
    <a :href="href" class="flex items-center gap-gutter-sm group shrink-0">
        <svg
            :class="compact ? 'w-8 h-8' : 'w-9 h-9'"
            class="text-light-primary shrink-0"
            viewBox="0 0 40 40"
            fill="none"
            aria-hidden="true"
        >
            <path
                d="M20 4C17.5 9.5 14 13.5 14 19.5C14 23.5 16.7 26.5 20 28C23.3 26.5 26 23.5 26 19.5C26 13.5 22.5 9.5 20 4Z"
                stroke="currentColor"
                stroke-width="1.5"
                fill="#B68B4C"
                :fill-opacity="compact ? '0.25' : '0.22'"
            />
            <path
                d="M20 9C18.5 13 17 16 17 19.5C17 22 18.2 24 20 25.5C21.8 24 23 22 23 19.5C23 16 21.5 13 20 9Z"
                fill="currentColor"
            />
            <path
                d="M8 23C11 23 14.5 25 20 29.5C25.5 25 29 23 32 23V31.5C27.5 31.5 23.5 33 20 35.5C16.5 33 12.5 31.5 8 31.5V23Z"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linejoin="round"
            />
            <path v-if="!compact" d="M20 29.5V35.5" stroke="currentColor" stroke-width="1.5" />
        </svg>
        <div class="flex flex-col">
            <span
                :class="compact ? 'font-title text-title-lg' : 'font-headline text-headline-sm'"
                class="text-light-on-surface leading-none"
            >
                e-Hadis
            </span>
            <span class="font-label text-label-sm text-light-on-surface-variant uppercase tracking-widest">
                İLİM VE SÜNNET KÜTÜPHANESİ
            </span>
        </div>
    </a>
</template>
