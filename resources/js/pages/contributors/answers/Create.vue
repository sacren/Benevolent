<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import ContributorAnswerController from '@/actions/App/Http/Controllers/ContributorAnswerController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/contributions';
import { create } from '@/routes/contributors/answers';
import type { AnswerSubject } from '@/types';

defineProps<{
    contributor: AnswerSubject;
}>();

/**
 * Whether the donor refused. A refusal supplies nothing (D-124), so ticking
 * it takes the other fields away, and a field that does not exist sends
 * nothing. The server refuses the two together as well.
 */
const declined = ref(false);

/**
 * A layout callback, not a static object, for the reason
 * contributions/follow-ups/Create.vue gives.
 */
defineOptions({
    layout: (props: { contributor: AnswerSubject }) => ({
        breadcrumbs: [
            { title: 'Contributions', href: index() },
            {
                title: 'Record an answer',
                href: create(props.contributor.id),
            },
        ],
    }),
});
</script>

<template>
    <Head title="Record an answer" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Record an answer"
            :description="`What ${contributor.name} gave when asked for a missing occupation or employer`"
        />

        <p class="max-w-2xl text-sm text-muted-foreground">
            <template v-if="contributor.missing.length > 0">
                Record what arrived and the day it arrived. One of the two may
                be recorded alone. If they answer again, record it again: the
                later answer stands, and both are kept. What was recorded with
                their first contribution does not change.
            </template>
            <template v-else>
                This contributor gave both occupation and employer when they
                were recorded, so there is nothing to answer.
            </template>
        </p>

        <Form
            v-bind="ContributorAnswerController.store.form(contributor.id)"
            class="max-w-2xl space-y-6"
            v-slot="{ errors, processing }"
        >
            <InputError :message="errors.contributor" />

            <div class="grid gap-2">
                <Label for="received_on">Date received</Label>
                <Input
                    id="received_on"
                    name="received_on"
                    type="date"
                    required
                    :min="contributor.first_received_on ?? undefined"
                />
                <InputError :message="errors.received_on" />
            </div>

            <div class="grid gap-2">
                <Label for="declined" class="flex items-center gap-3">
                    <input
                        id="declined"
                        v-model="declined"
                        type="checkbox"
                        name="declined"
                        value="1"
                        class="size-4 rounded border-input"
                    />
                    <span>They declined to say</span>
                </Label>
                <InputError :message="errors.declined" />
            </div>

            <template v-if="!declined">
                <div
                    v-if="contributor.missing.includes('occupation')"
                    class="grid gap-2"
                >
                    <Label for="occupation">Occupation</Label>
                    <Input
                        id="occupation"
                        name="occupation"
                        maxlength="255"
                        autocomplete="off"
                    />
                    <InputError :message="errors.occupation" />
                </div>

                <div
                    v-if="contributor.missing.includes('employer')"
                    class="grid gap-2"
                >
                    <Label for="employer">Employer</Label>
                    <Input
                        id="employer"
                        name="employer"
                        maxlength="255"
                        autocomplete="off"
                    />
                    <p class="text-sm text-muted-foreground">
                        For somebody without an employer, enter "Not employed".
                    </p>
                    <InputError :message="errors.employer" />
                </div>
            </template>

            <div class="flex items-center gap-3">
                <Button
                    type="submit"
                    :disabled="processing"
                    data-test="record-answer"
                    >Record answer</Button
                >
                <Button as-child variant="outline">
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>
    </div>
</template>
