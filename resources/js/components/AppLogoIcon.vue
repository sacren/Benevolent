<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 40 40"
        :class="className"
        v-bind="$attrs"
    >
        <!-- A ballot's oval, marked. -->
        <ellipse
            cx="20"
            cy="20"
            rx="18"
            ry="11"
            fill="none"
            stroke="currentColor"
            stroke-width="3"
        />
        <path
            fill="none"
            stroke="currentColor"
            stroke-width="4.5"
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M9 21 14 14 16 26 21 13 24 27 28 14 31 22"
        />
    </svg>
</template>
