<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, index } from '@/routes/report-filings';
import type { ReportFiling, ReportType } from '@/types';

defineProps<{
    filings: ReportFiling[];
}>();

/*
 * The reports the campaign filed (D-116), in close-of-books order, each with
 * the period it covers. Shown only to operators who may record contributions
 * -- ReportFilingPolicy refuses the request otherwise.
 */

const labels: Record<ReportType, string> = {
    april_quarterly: 'April quarterly',
    july_quarterly: 'July quarterly',
    october_quarterly: 'October quarterly',
    year_end: 'Year-end',
    pre_election: 'Pre-election',
    post_general: 'Post-general',
};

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
            filing date of the report that covers it. This is arithmetic, not
            legal advice.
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
                        class="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border"
                    >
                        <td class="px-4 py-3">
                            {{ labels[filing.report_type] }}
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
                        <td class="px-4 py-3">{{ filing.filed_on }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
