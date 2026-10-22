<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { reportTypeLabels as labels } from '@/lib/reportTypes';
import { create, index } from '@/routes/report-filings';
import { create as recordAmendment } from '@/routes/report-filings/amendments';
import { create as correctFiling } from '@/routes/report-filings/corrections';
import type { ReportFiling } from '@/types';

defineProps<{
    filings: ReportFiling[];
}>();

/*
 * The reports the campaign filed (D-116), in close-of-books order, each with
 * the period it covers. Shown only to operators who may record contributions
 * -- ReportFilingPolicy refuses the request otherwise.
 */

/**
 * One earlier set of values as a line of text. Built here rather than in the
 * template, for contributions/Index.vue's reason. The list is in the order
 * they were replaced, so its first is what was first typed (D-150).
 */
function describeCorrection(
    correction: ReportFiling['corrections'][number],
    position: number,
): string {
    const label = position === 0 ? 'First typed' : 'Then';

    return `${label}: ${labels[correction.report_type]}, closing ${correction.close_of_books}, filed ${correction.filed_on}, corrected ${correction.corrected_on}`;
}

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Report filings', href: index() }],
    },
});
</script>

<template>
    <Head title="Report filings" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Report filings"
                :description="
                    filings.length === 1
                        ? '1 report this campaign has recorded filing'
                        : `${filings.length} reports this campaign has recorded filing`
                "
            />

            <Button as-child>
                <Link :href="create()">Record a filing</Link>
            </Button>
        </div>

        <p class="max-w-3xl text-sm text-muted-foreground">
            A report covers the contributions received from the day after the
            previous report's close of books through its own. The earliest
            recorded report covers everything received before its close of
            books. A contribution's records are kept for three years from the
            latest day the report that covers it was filed, whether first or
            again to amend it. A corrected filing is read by its right values,
            and the earlier ones stay beside it. A correction never shortens how
            long records are kept: they are kept for the longest these filings,
            as they ever stood, would require. This is arithmetic, not legal
            advice.
        </p>

        <div
            v-if="filings.length === 0"
            class="rounded-xl border border-sidebar-border/70 p-8 text-center dark:border-sidebar-border"
        >
            <p class="text-sm text-muted-foreground">No filings yet.</p>
        </div>

        <div
            v-else
            class="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border"
        >
            <table class="w-full text-left text-sm">
                <thead
                    class="border-b border-sidebar-border/70 dark:border-sidebar-border"
                >
                    <tr
                        class="text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <th scope="col" class="px-4 py-3 font-medium">
                            Report
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">
                            Covers
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">Filed</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="filing in filings"
                        :key="filing.id"
                        class="border-b border-sidebar-border/70 align-top last:border-0 dark:border-sidebar-border"
                    >
                        <td class="px-4 py-3">
                            {{ labels[filing.report_type] }}
                            <!--
                                Every set of values it held before, the one
                                first typed first (D-153).
                            -->
                            <ul
                                v-if="filing.corrections.length > 0"
                                class="mt-1 text-muted-foreground"
                                :data-test="`filing-corrections-${filing.id}`"
                            >
                                <li
                                    v-for="(
                                        correction, position
                                    ) in filing.corrections"
                                    :key="correction.id"
                                >
                                    {{
                                        describeCorrection(correction, position)
                                    }}
                                </li>
                            </ul>
                            <div>
                                <Link
                                    :href="correctFiling(filing.id)"
                                    class="text-sm underline underline-offset-4"
                                    :data-test="`correct-filing-${filing.id}`"
                                    >Correct</Link
                                >
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <template v-if="filing.covers_from === null">
                                Everything through
                                {{ filing.close_of_books }}
                            </template>
                            <template v-else>
                                {{ filing.covers_from }} to
                                {{ filing.close_of_books }}
                            </template>
                        </td>
                        <td class="px-4 py-3">
                            {{ filing.filed_on }}
                            <!--
                                Every day it was filed again, beside the first
                                filing, which stays as it was (D-156).
                            -->
                            <ul
                                v-if="filing.amended_on.length > 0"
                                class="mt-1 text-muted-foreground"
                                :data-test="`filing-amendments-${filing.id}`"
                            >
                                <li v-for="day in filing.amended_on" :key="day">
                                    Filed again {{ day }} to amend it
                                </li>
                            </ul>
                            <div>
                                <Link
                                    :href="recordAmendment(filing.id)"
                                    class="text-sm underline underline-offset-4"
                                    :data-test="`amend-filing-${filing.id}`"
                                    >Record an amended report</Link
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
