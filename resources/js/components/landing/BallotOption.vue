<script setup lang="ts">
import BallotOval from '@/components/landing/BallotOval.vue';

defineProps<{
    answer: string;
    chosen?: boolean;
}>();
</script>

<template>
    <li :class="{ chosen }">
        <BallotOval :filled="chosen" />
        <strong>
            <span class="sr-only">{{
                chosen ? 'Chosen: ' : 'Turned down: '
            }}</span>{{ answer }}
        </strong>
        <span class="reason"><slot /></span>
    </li>
</template>
