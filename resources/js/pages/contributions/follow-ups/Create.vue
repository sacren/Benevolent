<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import FollowUpRequestController from '@/actions/App/Http/Controllers/FollowUpRequestController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/contributions';
import { create } from '@/routes/contributions/follow-ups';
import type { FollowUpMethod, FollowUpSubject } from '@/types';

defineProps<{
    contribution: FollowUpSubject;
    methods: FollowUpMethod[];
}>();

/**
 * How the request was made. The envelope box exists only for a mailed
 * request, and the memorandum is required only for a telephone one, which is
 * what the server enforces too (D-113). An unticked box sends nothing, so a
 * mailed request without it is recorded as sent without an envelope.
 */
const method = ref<FollowUpMethod>('email');

const labels: Record<FollowUpMethod, string> = {
    telephone: 'Telephone',
    mail: 'Mail',
    email: 'Email',
};

const dollars = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
});

/**
 * A layout callback, not a static object: the breadcrumb names the
 * contribution's id, and defineOptions() is hoisted out of <script setup>, so
 * only the callback is handed the props (segments/Edit.vue says why).
 */
defineOptions({
    layout: (props: { contribution: FollowUpSubject }) => ({
        breadcrumbs: [
            { title: 'Contributions', href: index() },
            {
                title: 'Record a follow-up request',
                href: create(props.contribution.id),
            },
        ],
    }),
});
</script>

<template>
    <Head title="Record a follow-up request" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Record a follow-up request"
            :description="`${dollars.format(contribution.amount_cents / 100)} from ${contribution.contributor_name}, received ${contribution.received_on}`"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            <template v-if="contribution.follow_up_due_by !== null">
                A request for the missing occupation or employer meets the rule
                if it is made by {{ contribution.follow_up_due_by }}, 30 days
                after receipt. A mailed request must include a pre-addressed
                envelope for the reply. A late request is still recorded, and
                shown as late. The product records the request; it does not send
                it. This is arithmetic, not legal advice.
            </template>
            <template v-else>
                This contribution owes no follow-up request: its contributor's
                total for the House election cycle is not over $200, or they
                gave both occupation and employer.
            </template>
        </p>

        <Form
            v-bind="FollowUpRequestController.store.form(contribution.id)"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <InputError :message="errors.contribution" />

            <div class="grid gap-2">
                <Label for="requested_on">Date requested</Label>
                <Input
                    id="requested_on"
                    name="requested_on"
                    type="date"
                    required
                    :min="contribution.received_on"
                />
                <InputError :message="errors.requested_on" />
            </div>

            <div class="grid gap-2">
                <Label for="method">How it was made</Label>
                <select
                    id="method"
                    v-model="method"
                    name="method"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                >
                    <option v-for="way in methods" :key="way" :value="way">
                        {{ labels[way] }}
                    </option>
                </select>
                <InputError :message="errors.method" />
            </div>

            <div v-if="method === 'mail'" class="grid gap-2">
                <Label for="envelope_enclosed" class="flex items-center gap-3">
                    <input
                        id="envelope_enclosed"
                        type="checkbox"
                        name="envelope_enclosed"
                        value="1"
                        class="size-4 rounded border-input"
                    />
                    <span>A pre-addressed envelope was enclosed</span>
                </Label>
                <InputError :message="errors.envelope_enclosed" />
            </div>

            <div class="grid gap-2">
                <Label for="memo">{{
                    method === 'telephone'
                        ? 'Memorandum'
                        : 'Memorandum (optional)'
                }}</Label>
                <!--
                    A plain <textarea>, as blasts/Create.vue writes its body,
                    with the Input component's classes.
                -->
                <textarea
                    id="memo"
                    name="memo"
                    rows="5"
                    maxlength="2000"
                    :required="method === 'telephone'"
                    class="w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 md:text-sm dark:bg-input/30 dark:aria-invalid:ring-destructive/40"
                />
                <p class="text-sm text-muted-foreground">
                    A request made by telephone must be documented in a
                    memorandum: who was called, when, and what was asked.
                </p>
                <InputError :message="errors.memo" />
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="record-follow-up"
                    >Record follow-up request</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
