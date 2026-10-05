<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import ContributionController from '@/actions/App/Http/Controllers/ContributionController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index } from '@/routes/contributions';
import type { ContributorChoice } from '@/types';

defineProps<{
    contributors: ContributorChoice[];
}>();

/**
 * The contributor this contribution is from: one already recorded, or ''
 * for a new one.
 *
 * Choosing one already recorded is what adds this contribution to their
 * cycle total; typing the same person in again makes a second contributor
 * whose total starts from nothing (D-101). The new-contributor fields are
 * rendered only when nobody is chosen, and the server ignores them when
 * somebody is.
 */
const contributorId = ref<string>('');

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Contributions', href: index() },
            { title: 'Record a contribution', href: create() },
        ],
    },
});
</script>

<template>
    <Head title="Record a contribution" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Record a contribution"
            description="Money the campaign received from an individual, and who it came from."
        />

        <Form
            v-bind="ContributionController.store.form()"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="contributor_id">Contributor</Label>
                <select
                    id="contributor_id"
                    v-model="contributorId"
                    name="contributor_id"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                    data-test="contributor-choice"
                >
                    <option value="">A new contributor</option>
                    <option
                        v-for="contributor in contributors"
                        :key="contributor.id"
                        :value="String(contributor.id)"
                    >
                        {{ contributor.name }} —
                        {{ contributor.mailing_address }}
                    </option>
                </select>
                <p class="text-sm text-muted-foreground">
                    Choose somebody already recorded so this contribution is
                    added to their total. Recording the same person again makes
                    a second contributor, added up apart. If they have since
                    given a missing occupation or employer, record it as an
                    answer from the contributions list.
                </p>
                <InputError :message="errors.contributor_id" />
            </div>

            <template v-if="contributorId === ''">
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input
                        id="name"
                        name="name"
                        required
                        maxlength="255"
                        autocomplete="off"
                    />
                    <InputError :message="errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="mailing_address">Mailing address</Label>
                    <Input
                        id="mailing_address"
                        name="mailing_address"
                        required
                        maxlength="255"
                        autocomplete="off"
                        placeholder="Street, city, state and ZIP code"
                    />
                    <InputError :message="errors.mailing_address" />
                </div>

                <div class="grid gap-2">
                    <Label for="employer">Employer</Label>
                    <Input
                        id="employer"
                        name="employer"
                        maxlength="255"
                        autocomplete="off"
                    />
                    <InputError :message="errors.employer" />
                </div>

                <div class="grid gap-2">
                    <Label for="occupation">Occupation</Label>
                    <Input
                        id="occupation"
                        name="occupation"
                        maxlength="255"
                        autocomplete="off"
                    />
                    <p class="text-sm text-muted-foreground">
                        Employer and occupation may be left blank if the
                        contributor did not give them. For somebody without an
                        employer, enter "Not employed".
                    </p>
                    <InputError :message="errors.occupation" />
                </div>
            </template>

            <div class="grid gap-2">
                <Label for="amount">Amount in dollars</Label>
                <Input
                    id="amount"
                    name="amount"
                    required
                    inputmode="decimal"
                    autocomplete="off"
                    placeholder="250.00"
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
                />
                <p class="text-sm text-muted-foreground">
                    The date decides which House election cycle the contribution
                    is added up in.
                </p>
                <InputError :message="errors.received_on" />
            </div>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="processing"
                    >Record contribution</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
