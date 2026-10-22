<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ReportFilingAmendmentController from '@/actions/App/Http/Controllers/ReportFilingAmendmentController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { reportTypeLabels as labels } from '@/lib/reportTypes';
import { index } from '@/routes/report-filings';
import { create } from '@/routes/report-filings/amendments';
import type { FilingSubject } from '@/types';

defineProps<{
    filing: FilingSubject;
}>();

/**
 * A layout callback, not a static object, for follow-ups/Create.vue's reason:
 * the breadcrumb names the filing's id.
 */
defineOptions({
    layout: (props: { filing: FilingSubject }) => ({
        breadcrumbs: [
            { title: 'Report filings', href: index() },
            {
                title: 'Record an amended report',
                href: create(props.filing.id),
            },
        ],
    }),
});
</script>

<template>
    <Head title="Record an amended report" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Record an amended report"
            :description="`${labels[filing.report_type]}, closing ${filing.close_of_books}, filed ${filing.filed_on}`"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            Record the day this report was filed again to amend it. The filing
            stays as it is, and the day is listed beside it. What was amended is
            not recorded here.
        </p>

        <!--
            Said before the act (D-162), because nothing undoes it (D-161).
        -->
        <p class="max-w-2xl text-sm">
            An amended report can lengthen how long contributors' records are
            kept: they are kept for three years from the latest day the report
            was filed. No FEC rule was found that says whether it must. A date
            typed wrong here cannot be changed or removed. If it was typed too
            early, record the right day as well, and the latest one counts.
        </p>

        <!--
            The regulator's two sentences and no more (D-163; read 2027-01-02).
            The product holds no report's contents, so it cannot say which
            other reports are affected.
        -->
        <p class="max-w-2xl text-sm text-muted-foreground">
            Other reports may have to be amended too. The FEC's
            <a
                href="https://www.fec.gov/help-candidates-and-committees/filing-amendments/"
                class="underline underline-offset-4"
                >Filing amendments</a
            >
            page says: “If there is a change in the committee’s amended report,
            such as increased or decreased activity that affects cash on hand,
            aggregate or election cycle-to-date figures, the committee must also
            amend any subsequent reports affected by the change.” When a
            contributor's information arrives late,
            <a
                href="https://www.ecfr.gov/current/title-11/section-104.7"
                class="underline underline-offset-4"
                >11 CFR 104.7(b)(4)(ii)</a
            >
            says: “Amendments must be filed for all reports that cover the
            two-year election cycle in which the contribution was received and
            that disclose itemizable contributions from the same contributor.”
            Which reports those are is not worked out here.
        </p>

        <Form
            v-bind="ReportFilingAmendmentController.store.form(filing.id)"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="filed_on">Date filed again</Label>
                <Input id="filed_on" name="filed_on" type="date" required />
                <InputError :message="errors.filed_on" />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="record-amendment"
                    >Record amended report</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
