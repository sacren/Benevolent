<script setup lang="ts">
defineProps<{
    filled?: boolean;
}>();
</script>

<template>
    <svg class="oval" viewBox="0 0 44 24" aria-hidden="true">
        <ellipse cx="22" cy="12" rx="20" ry="10" />
        <path
            v-if="filled"
            pathLength="1"
            d="M7 13 11 7 12 17 17 5 18 19 23 5 24 19 29 5 30 18 34 7 35 16 38 11"
        />
    </svg>
</template>
