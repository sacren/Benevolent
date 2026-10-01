<script lang="ts">
/**
 * The pixel size of every screen, so the page holds each one's place before it
 * loads. `detail` is the close-up a phone gets, where the whole screen would be
 * too small to read.
 */
const screens = {
    supporters: { size: [2352, 1012], detail: [612, 1162] },
    segment: { size: [1672, 1250], detail: [780, 896] },
    blasts: { size: [2352, 668], detail: [708, 666] },
    contributions: { size: [2352, 1206], detail: [630, 798] },
    import: { size: [1272, 1116], detail: null },
    unsubscribe: { size: [780, 1120], detail: null },
} as const;

const files = import.meta.glob<string>('../../../images/landing/*.webp', {
    eager: true,
    query: '?url',
    import: 'default',
});

function urlOf(name: string): string {
    return files[`../../../images/landing/${name}.webp`];
}
</script>

<script setup lang="ts">
defineProps<{
    name: keyof typeof screens;
    alt: string;
    first?: boolean;
}>();
</script>

<template>
    <figure>
        <div class="screen">
            <!--
                Both themes are in the page and CSS shows one. Every image is
                lazy, the first one included, because a lazy image that is not
                displayed is never fetched: a visitor downloads one theme.
            -->
            <picture
                v-for="theme in ['light', 'dark']"
                :key="theme"
                :class="`in-${theme}`"
            >
                <source
                    v-if="screens[name].detail"
                    media="(max-width: 620px)"
                    :width="screens[name].detail?.[0]"
                    :height="screens[name].detail?.[1]"
                    :srcset="urlOf(`${name}-detail-${theme}`)"
                />
                <img
                    :width="screens[name].size[0]"
                    :height="screens[name].size[1]"
                    :alt="alt"
                    loading="lazy"
                    decoding="async"
                    :fetchpriority="first ? 'high' : undefined"
                    :src="urlOf(`${name}-${theme}`)"
                />
            </picture>
        </div>
        <figcaption><slot /></figcaption>
    </figure>
</template>
