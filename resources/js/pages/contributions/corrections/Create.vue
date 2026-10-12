<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ContributionCorrectionController from '@/actions/App/Http/Controllers/ContributionCorrectionController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/contributions';
import { create } from '@/routes/contributions/corrections';
import type { CorrectionSubject } from '@/types';

defineProps<{
    contribution: CorrectionSubject;
}>();

const dollars = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
});

/**
 * A layout callback, not a static object, for follow-ups/Create.vue's reason:
 * the breadcrumb names the contribution's id.
 */
defineOptions({
    layout: (props: { contribution: CorrectionSubject }) => ({
        breadcrumbs: [
            { title: 'Contributions', href: index() },
            {
                title: 'Correct a contribution',
                href: create(props.contribution.id),
            },
        ],
    }),
});
</script>

<template>
    <Head title="Correct a contribution" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Correct a contribution"
            :description="`${dollars.format(contribution.amount_cents / 100)} from ${contribution.contributor_name}, received ${contribution.received_on}`"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            Put right an amount or a date received that was typed wrong. The
            values it holds now stay on the list as earlier ones, with today's
            date. Every total, follow-up and date the records are kept through
            is then read from the right values, so this contributor's other
            contributions can read differently too. This is arithmetic, not
            legal advice.
        </p>

        <Form
            v-bind="
                ContributionCorrectionController.store.form(contribution.id)
            "
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <InputError :message="errors.contribution" />

            <div class="grid gap-2">
                <Label for="amount">Amount in dollars</Label>
                <Input
                    id="amount"
                    name="amount"
                    inputmode="decimal"
                    required
                    :default-value="
                        (contribution.amount_cents / 100).toFixed(2)
                    "
                />
                <InputError :message="errors.amount" />
            </div>

            <div class="grid gap-2">
                <Label for="received_on">Date received</Label>
                <Input
                    id="received_on"
                    name="received_on"
                    type="date"
                    required
                    :default-value="contribution.received_on"
                />
                <InputError :message="errors.received_on" />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="correct-contribution"
                    >Correct contribution</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
