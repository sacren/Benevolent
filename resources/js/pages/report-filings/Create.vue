<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ReportFilingController from '@/actions/App/Http/Controllers/ReportFilingController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index } from '@/routes/report-filings';
import type { ReportType } from '@/types';

defineProps<{
    report_types: ReportType[];
}>();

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
        breadcrumbs: [
            { title: 'Report filings', href: index() },
            { title: 'Record a filing', href: create() },
        ],
    },
});
</script>

<template>
    <Head title="Record a filing" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Record a filing"
            description="A report the campaign has filed, with its close of books and the date it was filed"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            The close of books is the last day the report covers. A filing
            cannot be edited or removed once recorded, so check both dates: the
            records of the contributions it covers are kept for three years from
            the date filed.
        </p>

        <Form
            v-bind="ReportFilingController.store.form()"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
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
                />
                <InputError :message="errors.close_of_books" />
            </div>

            <div class="grid gap-2">
                <Label for="filed_on">Date filed</Label>
                <Input id="filed_on" name="filed_on" type="date" required />
                <InputError :message="errors.filed_on" />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="record-filing"
                    >Record filing</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
