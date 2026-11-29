<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
defineOptions({ inheritAttrs: false });
defineProps<{ className?: HTMLAttributes['class'] }>();
</script>
<template>
    <svg
        viewBox="0 0 32 32"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
        :class="className"
        v-bind="$attrs"
        aria-hidden="true"
    >
        <path
            d="M6 7h8l4 5h8M6 16h20M6 25h8l4-5h8"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
        />
        <circle cx="6" cy="7" r="2" fill="currentColor" />
        <circle cx="26" cy="16" r="2" fill="currentColor" />
        <circle cx="6" cy="25" r="2" fill="currentColor" />
    </svg>
</template>
