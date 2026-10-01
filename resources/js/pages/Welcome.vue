<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AppScreen from '@/components/landing/AppScreen.vue';
import BallotOption from '@/components/landing/BallotOption.vue';
import BallotOval from '@/components/landing/BallotOval.vue';
import { useAppearance } from '@/composables/useAppearance';
import { dashboard, login } from '@/routes';
import '../../css/landing.css';

const repository = 'https://github.com/sacren/Benevolent';

const { updateAppearance } = useAppearance();

/**
 * Asks the page which theme it shows, as the button's word does in CSS, so the
 * two agree even after the system changes theme while the page is open.
 */
function toggleTheme(): void {
    const isDark = document.documentElement.classList.contains('dark');

    updateAppearance(isDark ? 'light' : 'dark');
}
</script>

<template>
    <Head>
        <meta
            head-key="description"
            name="description"
            content="Campaign software for US congressional campaigns, built with Laravel, Vue and PostgreSQL."
        />
    </Head>

    <div class="landing">
        <a class="skip" href="#main">Skip to content</a>
        <div class="ballot">
            <div class="sheet">
                <header>
                    <b>Benevolent</b>
                    <a :href="repository">Source code</a>
                    <Link v-if="$page.props.auth.user" :href="dashboard()"
                        >Dashboard</Link
                    >
                    <Link v-else :href="login()" data-test="landing-sign-in"
                        >Sign in</Link
                    >
                    <button
                        type="button"
                        data-test="landing-theme"
                        @click="toggleTheme"
                    >
                        <span class="in-light"
                            >Dark<span class="sr-only"> mode</span></span
                        >
                        <span class="in-dark"
                            >Light<span class="sr-only"> mode</span></span
                        >
                    </button>
                </header>
                <main id="main">
                    <section class="hero">
                        <h1>
                            Campaign software that says when it doesn’t know
                        </h1>
                        <div>
                            <p>
                                Benevolent keeps a US congressional campaign’s
                                supporters, email and contributions. Where the
                                data can’t settle a question, the screen says so
                                and says why.
                            </p>
                            <div class="actions">
                                <a class="button" :href="repository"
                                    >Read the source</a
                                ><a class="button" href="#decisions"
                                    >See the decisions</a
                                >
                            </div>
                        </div>
                    </section>
                    <AppScreen
                        name="supporters"
                        first
                        alt="The supporter list. One person is in MA-07, the campaign’s seat. The next may be in MA-07, because ZIP code 02139 crosses MA-05 and MA-07. Another has the ZIP code 2139, and the page says a spreadsheet may have dropped its leading zero."
                        >The supporter list for a campaign running in MA-07.
                        Every screen on this page is the app itself, filled with
                        generated people.</AppScreen
                    >

                    <div class="key" id="decisions">
                        <BallotOval filled />
                        <p>
                            <strong>How to read this ballot.</strong> Each box
                            is a question the app had to settle. The filled oval
                            is the answer it ships. The empty ones were turned
                            down, for the reason given.
                        </p>
                    </div>

                    <section class="contest beside">
                        <h2>
                            A ZIP code crosses two districts. Which one is the
                            supporter in?
                        </h2>
                        <div class="contest-body">
                            <div>
                                <ul class="options">
                                    <BallotOption
                                        answer="Every district it touches"
                                        >Some people would be counted as
                                        constituents of a seat they don’t live
                                        in.</BallotOption
                                    >
                                    <BallotOption
                                        answer="The one that covers most of it"
                                        >15.2% of ZIP code areas are genuinely
                                        divided, and it would be confidently
                                        wrong there.</BallotOption
                                    >
                                    <BallotOption
                                        answer="Ask everyone for a street address"
                                        >Accurate, and one more piece of
                                        personal data to hold.</BallotOption
                                    >
                                    <BallotOption
                                        chosen
                                        answer="Neither, unless it lies wholly inside one"
                                        >The list names the districts it crosses
                                        instead.</BallotOption
                                    >
                                </ul>
                                <p class="note">
                                    <b>What it costs.</b> A segment for the
                                    median district reaches 69% of the people
                                    who live there. By the 2020 Census count,
                                    nobody in the ZIP codes it uses lives
                                    outside the district.
                                </p>
                                <p class="note source">
                                    app/Districts/DistrictClaim.php
                                </p>
                            </div>
                            <AppScreen
                                name="segment"
                                alt="The same list narrowed to the seat. The page says 17 ZIP codes lie wholly inside MA-07, and that supporters in the 26 ZIP codes crossing its boundary are not shown, because their ZIP code cannot say which side of it they live on."
                                >The list narrowed to the seat, with what the
                                narrowing leaves out written above the
                                rows.</AppScreen
                            >
                        </div>
                    </section>

                    <section class="contest stacked">
                        <h2>
                            The mail provider accepted the message. Did it
                            arrive?
                        </h2>
                        <div class="contest-body">
                            <div class="answers">
                                <ul class="options">
                                    <BallotOption
                                        answer="Yes, count it as reached"
                                        >An accepted message can still bounce.
                                        An early version of this page said
                                        “reached”, and it was wrong
                                        to.</BallotOption
                                    >
                                    <BallotOption
                                        chosen
                                        answer="Not known, until the provider reports a delivery"
                                        >Handed over, delivered, bounced and not
                                        known are counted apart.</BallotOption
                                    >
                                </ul>
                                <div>
                                    <p class="note">
                                        Amazon SES reports each outcome through
                                        a signed SNS notice. The app checks the
                                        signature, then finds the one copy the
                                        notice names. A permanent bounce or a
                                        spam complaint takes that person off the
                                        next send.
                                    </p>
                                    <p class="note source">
                                        app/MailOutcomes/RecordNotice.php
                                    </p>
                                </div>
                            </div>
                            <AppScreen
                                name="blasts"
                                alt="The blast list. One message shows 53 copies handed to the mail provider and reads: Not known, the mail provider has reported nothing for these copies. Another shows 244 handed over, with 237 delivered, 4 bounced and 3 not known."
                                >Four messages. The provider has said nothing
                                yet about the second, so the page claims
                                nothing.</AppScreen
                            >
                        </div>
                    </section>

                    <section class="contest stacked">
                        <h2>When may a contributor’s records be erased?</h2>
                        <div class="contest-body">
                            <div class="answers">
                                <ul class="options">
                                    <BallotOption
                                        answer="On a schedule, with nobody asking"
                                        >A mistyped filing date would erase
                                        someone early, with nobody
                                        watching.</BallotOption
                                    >
                                    <BallotOption
                                        answer="Blank the name and keep the amounts"
                                        >That keeps a record nobody is required
                                        to keep.</BallotOption
                                    >
                                    <BallotOption
                                        chosen
                                        answer="When every report covering them is three years old, and an owner says so"
                                        >The person’s rows are then
                                        deleted.</BallotOption
                                    >
                                </ul>
                                <div>
                                    <p class="note">
                                        The app works out which filed report
                                        covers each contribution, and how long
                                        that keeps the record. It also tracks
                                        the $200 itemization line and the 30-day
                                        follow-up for a missing employer. The
                                        page itself says: “This is arithmetic,
                                        not legal advice.”
                                    </p>
                                    <p class="note source">
                                        app/Donations/RecordRetention.php
                                    </p>
                                </div>
                            </div>
                            <AppScreen
                                name="contributions"
                                alt="The contributions list. The first contributor’s records are kept because no recorded report covers them yet, and a follow-up is due by December 30, 2026. The second is kept through December 2, 2029, by the post-general report."
                                >Each contributor shows the date their records
                                are kept through, and the report that sets
                                it.</AppScreen
                            >
                        </div>
                    </section>

                    <div class="pair">
                        <section class="contest">
                            <h2>What do this spreadsheet’s columns mean?</h2>
                            <div class="contest-body">
                                <div>
                                    <ul class="options">
                                        <BallotOption
                                            answer="Guess from the headings"
                                            >A wrong guess rewrites real
                                            people’s names.</BallotOption
                                        >
                                        <BallotOption
                                            chosen
                                            answer="Ask whoever uploaded it"
                                            >The import waits until they
                                            answer.</BallotOption
                                        >
                                    </ul>
                                    <p class="note source">
                                        app/Supporters/ColumnMapping.php
                                    </p>
                                </div>
                                <AppScreen
                                    name="import"
                                    alt="The import page for town-hall-sign-in.csv, marked Waiting for you. It asks which column holds the email address, how the file carries names, and which column holds the ZIP code."
                                    >An uploaded list, waiting for its
                                    answers.</AppScreen
                                >
                            </div>
                        </section>
                        <section class="contest">
                            <h2>What does opening an unsubscribe link do?</h2>
                            <div class="contest-body">
                                <div>
                                    <ul class="options">
                                        <BallotOption
                                            answer="Unsubscribes the person"
                                            >Mail scanners open every link in a
                                            message.</BallotOption
                                        >
                                        <BallotOption
                                            chosen
                                            answer="Nothing, until they press the button"
                                            >No account needed, and no way to
                                            opt anyone back in.</BallotOption
                                        >
                                    </ul>
                                    <p class="note source">
                                        app/Http/Controllers/UnsubscribeController.php
                                    </p>
                                </div>
                                <div class="phone">
                                    <AppScreen
                                        name="unsubscribe"
                                        alt="The unsubscribe page on a phone. It names the campaign and the address, asks whether to stop receiving email, and has one Unsubscribe button."
                                        >The page a supporter sees, at phone
                                        width.</AppScreen
                                    >
                                </div>
                            </div>
                        </section>
                    </div>

                    <section class="contest beside">
                        <h2>How far apart should two campaigns be?</h2>
                        <div class="contest-body">
                            <div>
                                <ul class="options">
                                    <BallotOption
                                        answer="A copy of the code for each"
                                        >Every fix would have to be made once
                                        per campaign.</BallotOption
                                    >
                                    <BallotOption
                                        answer="One database, with a campaign column"
                                        >One forgotten filter shows a rival your
                                        list.</BallotOption
                                    >
                                    <BallotOption
                                        chosen
                                        answer="One codebase, and a database for each"
                                        >The address in the browser picks the
                                        database.</BallotOption
                                    >
                                </ul>
                                <p class="note">
                                    <b>What it costs.</b> A migration runs once
                                    per campaign, and no single query can read
                                    across them.
                                </p>
                                <p class="note source">config/tenancy.php</p>
                            </div>
                            <figure>
                                <ul class="databases">
                                    <li>
                                        <div>
                                            <b>Campaign one’s address</b>Its own
                                            sign-in
                                        </div>
                                        <i></i>
                                        <div>
                                            <b>Campaign one’s database</b
                                            >Supporters, blasts, segments,
                                            contributions, operators, audit
                                            trail
                                        </div>
                                    </li>
                                    <li>
                                        <div>
                                            <b>Campaign two’s address</b>Its own
                                            sign-in
                                        </div>
                                        <i></i>
                                        <div>
                                            <b>Campaign two’s database</b>The
                                            same tables, and none of the same
                                            rows
                                        </div>
                                    </li>
                                    <li>
                                        <div>
                                            <b>The platform’s address</b>No
                                            campaign, and nobody to sign in
                                        </div>
                                        <i></i>
                                        <div>
                                            <b>Central database</b>The campaign
                                            register, sessions, the job queue,
                                            and which campaign sent each message
                                        </div>
                                    </li>
                                </ul>
                                <figcaption>
                                    Queued jobs, the cache, uploaded files,
                                    password resets and the sender’s name follow
                                    the campaign too.
                                </figcaption>
                            </figure>
                        </div>
                    </section>

                    <section class="facts" aria-label="How it is built and run">
                        <div>
                            <h2>What it is built with</h2>
                            <p>
                                Laravel 13 on PHP, with Vue 3, TypeScript,
                                Inertia and Tailwind CSS in front, and
                                PostgreSQL 18 behind.
                            </p>
                        </div>
                        <div>
                            <h2>How it is tested</h2>
                            <p>
                                More than 1,000 tests. The ones about isolation
                                create real campaign databases and try to cross
                                them. CI runs the suite on PHP 8.3, 8.4 and 8.5,
                                and drives the main pages in Chromium.
                            </p>
                        </div>
                        <div>
                            <h2>Where it runs</h2>
                            <p>
                                On one AWS server, with a supervised queue
                                worker and a scheduler, sending through Amazon
                                SES. Each deploy is checked line by line against
                                what it was expected to change.
                            </p>
                        </div>
                    </section>
                </main>
                <footer>
                    <p>
                        Designed and built by Jean Sacren. The people, addresses
                        and amounts on this page are generated; none are real.
                    </p>
                    <a :href="repository">github.com/sacren/Benevolent</a>
                </footer>
            </div>
        </div>
    </div>
</template>
