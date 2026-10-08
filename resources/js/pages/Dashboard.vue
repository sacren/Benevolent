<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';
import { index as blastsIndex } from '@/routes/blasts';
import { index as contributionsIndex } from '@/routes/contributions';
import {
    create as addSupporter,
    index as supportersIndex,
} from '@/routes/supporters';
import {
    create as uploadList,
    show as showImport,
} from '@/routes/supporters/imports';
import type { DashboardParts } from '@/types';

/*
 * What is waiting for the operator, what stopped, and where the supporter list
 * stands (D-132 to D-136). A part the operator may not see is absent from the
 * props, so every part is read as possibly missing.
 */
const props = defineProps<DashboardParts>();

const blastStates = {
    queued: 'Queued, not started',
    sending: 'Being sent',
};

const importStates = {
    awaiting_mapping: 'Waiting for you to match its columns',
    pending: 'Queued, not started',
    running: 'Being read',
};

/**
 * An instant to the minute, naming its zone, as the server recorded it.
 */
function instant(value: string): string {
    return `${value.slice(0, 10)} ${value.slice(11, 16)} UTC`;
}

const listIsEmpty = computed(
    () =>
        props.supporters !== undefined &&
        props.supporters.mailable +
            props.supporters.unsubscribed +
            props.supporters.bounced ===
            0,
);

const nothingWaiting = computed(
    () =>
        !props.followUps?.due &&
        !props.blasts?.waiting.length &&
        !props.imports?.waiting.length,
);

const somethingStopped = computed(
    () => !!props.blasts?.stopped.length || !!props.imports?.stopped.length,
);

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});
</script>

<template>
    <Head title="Dashboard" />

    <div class="flex h-full flex-1 flex-col gap-8 p-4">
        <section data-test="waiting">
            <Heading
                variant="small"
                title="Waiting"
                description="What is not finished yet"
            />

            <p v-if="nothingWaiting" class="mt-3 text-sm">
                Nothing is waiting.
            </p>

            <ul
                v-else
                class="mt-3 divide-y divide-sidebar-border/70 rounded-xl border border-sidebar-border/70 text-sm dark:divide-sidebar-border dark:border-sidebar-border"
            >
                <li v-if="followUps?.due" class="px-4 py-3">
                    <Link
                        :href="contributionsIndex()"
                        class="font-medium underline underline-offset-4"
                        >{{
                            followUps.due === 1
                                ? '1 follow-up request is due'
                                : `${followUps.due} follow-up requests are due`
                        }}</Link
                    >
                    <span class="block text-muted-foreground"
                        >Nearest last day: {{ followUps.nearest_due_by }}</span
                    >
                </li>
                <li
                    v-for="list in imports?.waiting"
                    :key="`import-${list.id}`"
                    class="px-4 py-3"
                >
                    <Link
                        :href="showImport(list.id)"
                        class="font-medium underline underline-offset-4"
                        >{{ list.original_filename }}</Link
                    >
                    <span class="block text-muted-foreground"
                        >{{ importStates[list.status] }}. Uploaded
                        {{ instant(list.created_at) }}</span
                    >
                </li>
                <li
                    v-for="blast in blasts?.waiting"
                    :key="`blast-${blast.id}`"
                    class="px-4 py-3"
                >
                    <Link
                        :href="blastsIndex()"
                        class="font-medium underline underline-offset-4"
                        >{{ blast.subject }}</Link
                    >
                    <span class="block text-muted-foreground"
                        >{{ blastStates[blast.status] }}. Queued
                        {{ instant(blast.queued_at) }}</span
                    >
                </li>
            </ul>

            <!--
                Said whether or not any was missed, because knowing costs a
                reading of every contribution ever recorded (D-135).
            -->
            <p
                v-if="followUps"
                class="mt-3 text-sm text-muted-foreground"
                data-test="missed-follow-ups"
            >
                Missed follow-ups are shown on the
                <Link
                    :href="contributionsIndex()"
                    class="underline underline-offset-4"
                    >contributions page</Link
                >.
            </p>
        </section>

        <section v-if="somethingStopped" data-test="stopped">
            <Heading
                variant="small"
                title="Stopped"
                description="What stopped before it finished, in the last 30 days"
            />

            <ul
                class="mt-3 divide-y divide-sidebar-border/70 rounded-xl border border-sidebar-border/70 text-sm dark:divide-sidebar-border dark:border-sidebar-border"
            >
                <li
                    v-for="blast in blasts?.stopped"
                    :key="`blast-${blast.id}`"
                    class="px-4 py-3"
                >
                    <Link
                        :href="blastsIndex()"
                        class="font-medium underline underline-offset-4"
                        >{{ blast.subject }}</Link
                    >
                    <span class="block text-muted-foreground"
                        >Message stopped {{ instant(blast.finished_at) }}. Some
                        supporters may already have their copy, so a new message
                        could reach them twice. The blasts page gives the reason
                        and how many copies went out.</span
                    >
                </li>
                <li
                    v-for="list in imports?.stopped"
                    :key="`import-${list.id}`"
                    class="px-4 py-3"
                >
                    <Link
                        :href="showImport(list.id)"
                        class="font-medium underline underline-offset-4"
                        >{{ list.original_filename }}</Link
                    >
                    <span class="block text-muted-foreground"
                        >List stopped {{ instant(list.finished_at) }}. Its page
                        gives the reason. Upload the list again to finish
                        it.</span
                    >
                </li>
            </ul>
        </section>

        <section v-if="supporters" data-test="supporter-list">
            <Heading
                variant="small"
                title="Supporter list"
                description="Who the campaign may write to"
            />

            <div v-if="listIsEmpty" class="mt-3 space-y-3 text-sm">
                <p>
                    Nobody is on the list yet. Start by uploading a list, or add
                    a supporter.
                </p>
                <div class="flex flex-wrap gap-3">
                    <Button v-if="imports" as-child>
                        <Link :href="uploadList()">Upload a list</Link>
                    </Button>
                    <Button as-child variant="outline">
                        <Link :href="addSupporter()">Add a supporter</Link>
                    </Button>
                </div>
            </div>

            <template v-else>
                <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-muted-foreground">May be mailed</dt>
                        <dd
                            class="text-xl font-semibold"
                            data-test="supporters-mailable"
                        >
                            {{ supporters.mailable }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Asked to leave</dt>
                        <dd class="text-xl font-semibold">
                            {{ supporters.unsubscribed }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Bounced</dt>
                        <dd class="text-xl font-semibold">
                            {{ supporters.bounced }}
                        </dd>
                    </div>
                </dl>
                <p class="mt-3 text-sm">
                    <Link
                        :href="supportersIndex()"
                        class="underline underline-offset-4"
                        >See the supporter list</Link
                    >
                </p>
            </template>
        </section>
    </div>
</template>
