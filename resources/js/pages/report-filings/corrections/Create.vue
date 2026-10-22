<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ReportFilingCorrectionController from '@/actions/App/Http/Controllers/ReportFilingCorrectionController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { reportTypeLabels as labels } from '@/lib/reportTypes';
import { index } from '@/routes/report-filings';
import { create as recordAmendment } from '@/routes/report-filings/amendments';
import { create } from '@/routes/report-filings/corrections';
import type { FilingSubject, ReportType } from '@/types';

defineProps<{
    filing: FilingSubject;
    report_types: ReportType[];
}>();

/**
 * A layout callback, not a static object, for follow-ups/Create.vue's reason:
 * the breadcrumb names the filing's id.
 */
defineOptions({
    layout: (props: { filing: FilingSubject }) => ({
        breadcrumbs: [
            { title: 'Report filings', href: index() },
            { title: 'Correct a filing', href: create(props.filing.id) },
        ],
    }),
});
</script>

<template>
    <Head title="Correct a filing" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Correct a filing"
            :description="`${labels[filing.report_type]}, closing ${filing.close_of_books}, filed ${filing.filed_on}`"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            Put right a report, a close of books or a date filed that was typed
            wrong. The values it holds now stay on the list as earlier ones,
            with today's date.
        </p>

        <!--
            Said before the act (D-152), because a correction to a wrong later
            date binds too, and a second correction does not undo it (D-151).
        -->
        <p class="max-w-2xl text-sm">
            A correction can lengthen how long contributors' records are kept,
            and never shortens it. A report filed again to amend it is not
            entered here, but as
            <Link
                :href="recordAmendment(filing.id)"
                class="underline underline-offset-4"
                >an amended report</Link
            >.
        </p>

        <Form
            v-bind="ReportFilingCorrectionController.store.form(filing.id)"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <InputError :message="errors.filing" />

            <div class="grid gap-2">
                <Label for="report_type">Report</Label>
                <select
                    id="report_type"
                    name="report_type"
                    required
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                >
                    <option
                        v-for="type in report_types"
                        :key="type"
                        :value="type"
                        :selected="type === filing.report_type"
                    >
                        {{ labels[type] }}
                    </option>
                </select>
                <InputError :message="errors.report_type" />
            </div>

            <div class="grid gap-2">
                <Label for="close_of_books">Close of books</Label>
                <Input
                    id="close_of_books"
                    name="close_of_books"
                    type="date"
                    required
                    :default-value="filing.close_of_books"
                />
                <InputError :message="errors.close_of_books" />
            </div>

            <div class="grid gap-2">
                <Label for="filed_on">Date filed</Label>
                <Input
                    id="filed_on"
                    name="filed_on"
                    type="date"
                    required
                    :default-value="filing.filed_on"
                />
                <InputError :message="errors.filed_on" />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="correct-filing"
                    >Correct filing</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
