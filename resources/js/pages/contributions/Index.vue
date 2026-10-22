<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ContributorController from '@/actions/App/Http/Controllers/ContributorController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import { reportTypeLabels } from '@/lib/reportTypes';
import { create, index } from '@/routes/contributions';
import { create as correctContribution } from '@/routes/contributions/corrections';
import { create as recordFollowUp } from '@/routes/contributions/follow-ups';
import { create as recordAnswer } from '@/routes/contributors/answers';
import { index as reportFilings } from '@/routes/report-filings';
import type {
    Contribution,
    FollowUpMethod,
    FollowUpStatus,
    ReportType,
} from '@/types';

defineProps<{
    contributions: Contribution[];
}>();

/*
 * The money the campaign received (D-101). Shown only to operators who may
 * record it -- ContributionPolicy refuses the request otherwise -- so nothing
 * here is hidden behind a permission check.
 */

const { can } = usePermissions();

const dollars = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
});

function money(cents: number): string {
    return dollars.format(cents / 100);
}

const followUpLabels: Record<FollowUpStatus, string> = {
    not_owed: 'Not owed',
    due: 'Due',
    met: 'Met',
    answered: 'Answered',
    missed: 'Missed',
};

const methodLabels: Record<FollowUpMethod, string> = {
    telephone: 'Telephone',
    mail: 'Mail',
    email: 'Email',
};

/**
 * One follow-up request as a line of text. Built here rather than in the
 * template, where the line breaks between its parts print as stray spaces
 * before the punctuation.
 */
function describeFollowUp(
    request: Contribution['follow_up_requests'][number],
): string {
    const envelope = request.envelope_enclosed === false ? ', no envelope' : '';
    const verdict = request.meets_rule
        ? 'meets the rule'
        : 'does not meet the rule';

    return `${request.requested_on}, ${methodLabels[request.method]}${envelope}: ${verdict}`;
}

/**
 * One answer as a line of text, for describeFollowUp()'s reason.
 */
function describeAnswer(
    answer: Contribution['contributor']['answers'][number],
): string {
    const gave = [answer.occupation, answer.employer]
        .filter((disclosure) => disclosure !== null)
        .join(', ');

    return `${answer.received_on}: ${answer.declined ? 'declined' : gave}`;
}

/**
 * One earlier pair of values as a line of text, for describeFollowUp()'s
 * reason. The list is in the order they were replaced, so its first is what
 * was first typed (D-140).
 */
function describeCorrection(
    correction: Contribution['corrections'][number],
    position: number,
): string {
    const label = position === 0 ? 'First typed' : 'Then';

    return `${label}: ${money(correction.amount_cents)}, received ${correction.received_on}, corrected ${correction.corrected_on}`;
}

/**
 * The reports filed before a correction as one phrase, for the same reason.
 */
function describeReports(
    reports: NonNullable<Contribution['filed_before_correction']>['reports'],
): string {
    return reports
        .map(
            (report) =>
                `the ${reportTypeLabels[report.report_type]} report filed ${report.filed_on}`,
        )
        .join(' and ');
}

/**
 * The days a report was filed again to amend it, as the start of a sentence,
 * for the same reason. Never what was amended: the product holds no report's
 * contents (D-160).
 */
function describeAmended(
    report: { report_type: ReportType; filed_on: string },
    days: string[],
): string {
    return `The ${reportTypeLabels[report.report_type]} report filed ${report.filed_on} was filed again on ${days.join(' and ')} to amend it`;
}

/**
 * The report filing since corrected that keeps a contributor's records, for
 * the same reason (D-152).
 */
function describeEarlierFiling(
    filing: NonNullable<
        Contribution['contributor']['retention']['earlier_filing']
    >,
): string {
    const report = `The ${reportTypeLabels[filing.report_type]} report was recorded as closing ${filing.close_of_books}`;

    return filing.covered
        ? `${report} and filed ${filing.filed_on} until it was corrected ${filing.corrected_on}, which is what keeps them this long.`
        : `${report} until it was corrected ${filing.corrected_on}, which left a contribution covered by no recorded report and keeps them until a later report is recorded.`;
}

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Contributions', href: index() }],
    },
});
</script>

<template>
    <Head title="Contributions" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Contributions"
                :description="
                    contributions.length === 1
                        ? '1 contribution this campaign has recorded'
                        : `${contributions.length} contributions this campaign has recorded`
                "
            />

            <div class="flex flex-wrap items-center gap-3">
                <Button as-child variant="outline">
                    <Link :href="reportFilings()">Report filings</Link>
                </Button>
                <Button as-child>
                    <Link :href="create()">Record a contribution</Link>
                </Button>
            </div>
        </div>

        <!--
            Said once, above the list, because it is the one thing an owner
            reading "itemized" needs and cannot see: the aggregate is per
            contributor as recorded here, so one person entered twice is
            aggregated as two.
        -->
        <p class="max-w-3xl text-sm text-muted-foreground">
            Itemized means the contributor's total for the House election cycle,
            this contribution included, is over $200. Identify means their total
            for the calendar year is over $200, so the records must give their
            occupation and employer. Contributions are added up per contributor
            as recorded here, so a person recorded twice is added up as two. An
            itemized contribution whose occupation or employer is missing owes a
            follow-up request within 30 days of receipt, and a mailed one needs
            a pre-addressed envelope. The follow-up goes by the election cycle
            and Identify by the calendar year. Answered means the donor gave
            what was missing within the 30 days, before a request met the rule.
            The two totals part on January 1 and the day after election day, so
            a contribution can owe a follow-up without having to be identified,
            or the reverse. A corrected contribution is read everywhere by its
            right amount and date, and what was first typed stays beside it. A
            correction can change what the same contributor's other
            contributions read here. This is arithmetic, not legal advice.
        </p>

        <div
            v-if="contributions.length === 0"
            class="rounded-xl border border-sidebar-border/70 p-8 text-center dark:border-sidebar-border"
        >
            <p class="text-sm text-muted-foreground">No contributions yet.</p>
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
                            Received
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">
                            Contributor
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-3 text-right font-medium"
                        >
                            Amount
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-3 text-right font-medium"
                        >
                            Cycle to date
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">
                            Itemized
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-3 text-right font-medium"
                        >
                            Year to date
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">
                            Identify
                        </th>
                        <th scope="col" class="px-4 py-3 font-medium">
                            Follow-up
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="contribution in contributions"
                        :key="contribution.id"
                        class="border-b border-sidebar-border/70 align-top last:border-0 dark:border-sidebar-border"
                    >
                        <td class="px-4 py-3 whitespace-nowrap">
                            {{ contribution.received_on }}
                        </td>
                        <td class="px-4 py-3">
                            <div>{{ contribution.contributor.name }}</div>
                            <div class="text-muted-foreground">
                                {{ contribution.contributor.mailing_address }}
                            </div>
                            <div class="text-muted-foreground">
                                {{
                                    contribution.contributor.occupation ??
                                    'Occupation not given'
                                }},
                                {{
                                    contribution.contributor.employer ??
                                    'employer not given'
                                }}
                            </div>
                            <!--
                                What they answered when asked, kept whole
                                (D-123): the line above shows what stands.
                            -->
                            <ul
                                v-if="
                                    contribution.contributor.answers.length > 0
                                "
                                class="text-muted-foreground"
                            >
                                <li
                                    v-for="answer in contribution.contributor
                                        .answers"
                                    :key="answer.id"
                                >
                                    Answer of {{ describeAnswer(answer) }}
                                </li>
                            </ul>
                            <Link
                                v-if="contribution.contributor.answerable"
                                :href="
                                    recordAnswer(contribution.contributor.id)
                                "
                                class="text-sm underline underline-offset-4"
                                :data-test="`record-answer-${contribution.id}`"
                                >Record an answer</Link
                            >
                            <!--
                                How long the records are kept (deferral 37),
                                from every contribution of this contributor,
                                so it reads the same on each of their rows.
                            -->
                            <div
                                class="text-muted-foreground"
                                :data-test="`contributor-retention-${contribution.id}`"
                            >
                                <template
                                    v-if="
                                        contribution.contributor.retention
                                            .kept_by === null
                                    "
                                    >Kept: no recorded report covers it
                                    yet</template
                                >
                                <template
                                    v-else-if="
                                        contribution.contributor.retention
                                            .erasable
                                    "
                                    >No longer required: kept through
                                    {{
                                        contribution.contributor.retention
                                            .kept_through
                                    }}</template
                                >
                                <template v-else
                                    >Kept through
                                    {{
                                        contribution.contributor.retention
                                            .kept_through
                                    }}, by the
                                    {{
                                        reportTypeLabels[
                                            contribution.contributor.retention
                                                .kept_by.report_type
                                        ]
                                    }}
                                    report filed
                                    {{
                                        contribution.contributor.retention
                                            .kept_by.filed_on
                                    }}</template
                                >
                                <!--
                                    The day above is then three years from the
                                    amended report and not from the filing date
                                    beside it (D-162).
                                -->
                                <div
                                    v-if="
                                        contribution.contributor.retention
                                            .kept_by !== null &&
                                        contribution.contributor.retention
                                            .amended_on !== null
                                    "
                                    class="max-w-xs"
                                    :data-test="`contributor-amended-${contribution.id}`"
                                >
                                    {{
                                        describeAmended(
                                            contribution.contributor.retention
                                                .kept_by,
                                            [
                                                contribution.contributor
                                                    .retention.amended_on,
                                            ],
                                        )
                                    }}, which is what sets that day.
                                </div>
                                <!--
                                    What keeps them when the dates or the
                                    filings that stand would not (D-142,
                                    D-151), and what was looked for and not
                                    found.
                                -->
                                <div
                                    v-if="
                                        contribution.contributor.retention
                                            .earlier_date !== null
                                    "
                                    class="max-w-xs"
                                    :data-test="`contributor-earlier-date-${contribution.id}`"
                                >
                                    An earlier date of receipt,
                                    {{
                                        contribution.contributor.retention
                                            .earlier_date.received_on
                                    }},
                                    {{
                                        contribution.contributor.retention
                                            .earlier_date.covered
                                            ? 'is what keeps them this long.'
                                            : 'keeps them until a recorded report covers it.'
                                    }}
                                </div>
                                <div
                                    v-if="
                                        contribution.contributor.retention
                                            .earlier_filing !== null
                                    "
                                    class="max-w-xs"
                                    :data-test="`contributor-earlier-filing-${contribution.id}`"
                                >
                                    {{
                                        describeEarlierFiling(
                                            contribution.contributor.retention
                                                .earlier_filing,
                                        )
                                    }}
                                </div>
                                <div
                                    v-if="
                                        contribution.contributor.retention
                                            .amendment_unread
                                    "
                                    class="max-w-xs"
                                    :data-test="`contributor-amendment-unread-${contribution.id}`"
                                >
                                    A corrected contribution was covered by a
                                    report already filed. No FEC rule was found
                                    that says whether an amended report starts
                                    the three years again. An FEC workshop paper
                                    suggests that it does: “Retain each record
                                    for three years from the date of the report
                                    on which it was last disclosed.” An amended
                                    report recorded here is
                                    {{
                                        contribution.contributor.retention
                                            .amended_since.length === 0
                                            ? 'counted, and none filed on or after the day of the correction is recorded.'
                                            : `counted. Filed on or after the day of the correction: ${contribution.contributor.retention.amended_since.join(' and ')}.`
                                    }}
                                </div>
                            </div>
                            <!--
                                Offered only once the records are no longer
                                required, and only to an operator who may
                                erase; ContributorController refuses either
                                way. Erasing deletes the contributor with
                                every contribution and follow-up (D-118).
                            -->
                            <Form
                                v-if="
                                    contribution.contributor.retention
                                        .erasable && can('erase-contributors')
                                "
                                v-bind="
                                    ContributorController.destroy.form(
                                        contribution.contributor.id,
                                    )
                                "
                                v-slot="{ processing, errors }"
                                :options="{ preserveScroll: true }"
                            >
                                <button
                                    type="submit"
                                    :disabled="processing"
                                    class="text-sm text-destructive underline underline-offset-4 disabled:opacity-50"
                                    :data-test="`erase-contributor-${contribution.id}`"
                                >
                                    Erase this contributor and every
                                    contribution
                                </button>
                                <InputError :message="errors.contributor" />
                            </Form>
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            {{ money(contribution.amount_cents) }}
                            <!--
                                Every value it held before, the one first typed
                                first (D-140).
                            -->
                            <ul
                                v-if="contribution.corrections.length > 0"
                                class="mt-1 text-muted-foreground"
                                :data-test="`contribution-corrections-${contribution.id}`"
                            >
                                <li
                                    v-for="(
                                        correction, position
                                    ) in contribution.corrections"
                                    :key="correction.id"
                                >
                                    {{
                                        describeCorrection(correction, position)
                                    }}
                                </li>
                            </ul>
                            <div>
                                <Link
                                    :href="correctContribution(contribution.id)"
                                    class="text-sm underline underline-offset-4"
                                    :data-test="`correct-contribution-${contribution.id}`"
                                    >Correct</Link
                                >
                            </div>
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            {{ money(contribution.aggregate_cents) }}
                            <span class="text-muted-foreground"
                                >({{ contribution.cycle }})</span
                            >
                        </td>
                        <td
                            class="px-4 py-3"
                            :data-test="`contribution-itemized-${contribution.id}`"
                        >
                            {{ contribution.itemized ? 'Yes' : 'No' }}
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            {{
                                money(
                                    contribution.calendar_year_aggregate_cents,
                                )
                            }}
                            <span class="text-muted-foreground"
                                >({{
                                    contribution.received_on.slice(0, 4)
                                }})</span
                            >
                        </td>
                        <td
                            class="px-4 py-3"
                            :data-test="`contribution-identification-${contribution.id}`"
                        >
                            {{
                                contribution.identification_required
                                    ? 'Yes'
                                    : 'No'
                            }}
                            <div
                                v-if="contribution.identification_incomplete"
                                class="font-medium text-destructive"
                            >
                                Occupation or employer missing
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <div
                                :data-test="`contribution-follow-up-${contribution.id}`"
                                :class="
                                    contribution.follow_up === 'missed'
                                        ? 'font-medium text-destructive'
                                        : ''
                                "
                            >
                                {{ followUpLabels[contribution.follow_up] }}
                            </div>
                            <div
                                v-if="contribution.follow_up_due_by !== null"
                                class="whitespace-nowrap text-muted-foreground"
                            >
                                by {{ contribution.follow_up_due_by }}
                            </div>
                            <ul
                                v-if="
                                    contribution.follow_up_requests.length > 0
                                "
                                class="mt-1 space-y-1 text-muted-foreground"
                            >
                                <li
                                    v-for="request in contribution.follow_up_requests"
                                    :key="request.id"
                                >
                                    {{ describeFollowUp(request) }}
                                    <div v-if="request.memo !== null">
                                        {{ request.memo }}
                                    </div>
                                </li>
                            </ul>
                            <Link
                                v-if="contribution.follow_up !== 'not_owed'"
                                :href="recordFollowUp(contribution.id)"
                                class="text-sm underline underline-offset-4"
                                >Record a request</Link
                            >
                            <!--
                                A dated fact, not a task (D-125, D-128): the
                                product does not record that the information was
                                then reported, so nothing takes this away, and
                                an amended report adds its day (D-160).
                            -->
                            <div
                                v-if="contribution.filed_before_answer !== null"
                                class="mt-1 max-w-xs text-muted-foreground"
                                :data-test="`filed-before-answer-${contribution.id}`"
                            >
                                The
                                {{
                                    reportTypeLabels[
                                        contribution.filed_before_answer
                                            .report_type
                                    ]
                                }}
                                report covering this was filed
                                {{ contribution.filed_before_answer.filed_on }},
                                before information arrived
                                {{
                                    contribution.filed_before_answer.arrived_on.join(
                                        ' and ',
                                    )
                                }}. For that, 11 CFR 104.7(b)(4) asks for a memo
                                Schedule A with the next regularly scheduled
                                report, or an amendment to the one filed.
                                <template
                                    v-if="
                                        contribution.filed_before_answer
                                            .amended_on.length > 0
                                    "
                                >
                                    {{
                                        describeAmended(
                                            contribution.filed_before_answer,
                                            contribution.filed_before_answer
                                                .amended_on,
                                        )
                                    }}. What was amended is not recorded here.
                                </template>
                            </div>
                            <div
                                v-if="
                                    contribution.first_typed_follow_up !== null
                                "
                                class="mt-1 max-w-xs text-muted-foreground"
                                :data-test="`first-typed-follow-up-${contribution.id}`"
                            >
                                As first typed:
                                {{
                                    followUpLabels[
                                        contribution.first_typed_follow_up
                                            .follow_up
                                    ]
                                }}, read on the day it was corrected,
                                {{ contribution.first_typed_follow_up.read_on }}
                            </div>
                            <!--
                                A dated fact, not a task (D-144), in the FEC's
                                two sentences and no more (Filing amendments,
                                read 2026-12-28): the product holds no report's
                                contents, so it cannot say one was wrong or what
                                an amended one put right, and nothing takes this
                                away. An amended report adds its day (D-160).
                            -->
                            <div
                                v-if="
                                    contribution.filed_before_correction !==
                                    null
                                "
                                class="mt-1 max-w-xs text-muted-foreground"
                                :data-test="`filed-before-correction-${contribution.id}`"
                            >
                                Corrected
                                {{
                                    contribution.filed_before_correction
                                        .corrected_on
                                }}, after
                                {{
                                    describeReports(
                                        contribution.filed_before_correction
                                            .reports,
                                    )
                                }}, covering a date it had. The FEC's
                                <a
                                    href="https://www.fec.gov/help-candidates-and-committees/filing-amendments/"
                                    class="underline underline-offset-4"
                                    >Filing amendments</a
                                >
                                page says: “The committee must file an amended
                                report if it: Discovers that an earlier report
                                contained erroneous information”. “If there is a
                                change in the committee’s amended report, such
                                as increased or decreased activity that affects
                                cash on hand, aggregate or election
                                cycle-to-date figures, the committee must also
                                amend any subsequent reports affected by the
                                change.”
                                <template
                                    v-for="(report, position) in contribution
                                        .filed_before_correction.reports"
                                    :key="position"
                                >
                                    <template
                                        v-if="report.amended_on.length > 0"
                                    >
                                        {{
                                            describeAmended(
                                                report,
                                                report.amended_on,
                                            )
                                        }}. What was amended is not recorded
                                        here.
                                    </template>
                                </template>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
