# Benevolent

Benevolent is campaign software for US congressional campaigns: supporters, email blasts, segments by district, and contribution records, with a separate PostgreSQL database for every campaign. It is a Laravel 13 and Vue 3 application, built around one rule: where the data can't settle a question, the screen says so and says why.

[Live landing page](https://app.laravel.de5.net) · [Architecture](#architecture) · [Hard decisions](#hard-decisions) · [Tests](#tests) · [Deployment](#deployment)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="resources/images/landing/supporters-dark.webp">
  <img src="resources/images/landing/supporters-light.webp" alt="The supporter list of a campaign running in MA-07. One person is in the seat. Another may be in it, because their ZIP code crosses MA-05 and MA-07.">
</picture>

*The app itself, filled with generated people. Signing in needs an account on a campaign, so the landing page shows the main screens to everyone else.*

## The problem

Campaign data often looks more certain than it is, and acting on the wrong reading has a cost:

- **A ZIP code is not a district.** 15.2% of the Census Bureau's ZIP code areas are genuinely divided between districts. Guess, and a campaign counts people who can't vote for it.
- **"Sent" is not "arrived".** A mail provider accepts a message first and reports a bounce later, or reports nothing.
- **Some records must be kept, and personal data should not be kept longer than that.** Federal rules require contribution records for three years after the report they relate to.
- **Campaigns are rivals.** One campaign seeing another's list is the worst failure this product could have.

## Architecture

```
 app.example.org                        campaign-one.example.org   campaign-two.example.org
 (the platform)                                    │                          │
        │                                          └──── Host header ─────────┘
        │                                                      │
        │                                       which campaign owns this host?
        ▼                                          │                          │
┌───────────────────┐                              ▼                          ▼
│ central database  │                      ┌───────────────┐          ┌───────────────┐
│ campaigns, hosts, │                      │ campaign one  │          │ campaign two  │
│ sessions, jobs,   │                      │ its operators,│          │ the same      │
│ which campaign    │                      │ supporters,   │          │ tables, none  │
│ sent each message │                      │ blasts, money │          │ of the rows   │
└───────────────────┘                      └───────────────┘          └───────────────┘
```

One codebase serves every campaign. The request's host picks the campaign, and the default database connection is switched to that campaign's database before its routes run ([`routes/tenant.php`](routes/tenant.php)). Operators live in the campaign's database too, so an account on one campaign means nothing on another.

The database is only part of it. These follow the campaign as well ([`config/tenancy.php`](config/tenancy.php)): queued jobs, the cache, stored files, the host in generated links, the sender's name on mail, and password resets.

The platform itself serves three things ([`routes/web.php`](routes/web.php)): the landing page, a page telling campaign staff where to sign in, and the endpoint that receives delivery notices from Amazon SNS.

**Stack:** PHP 8.3+, Laravel 13, Fortify, [stancl/tenancy](https://tenancyforlaravel.com) · Vue 3, TypeScript, Inertia 3, Tailwind CSS 4 · PostgreSQL 18, Redis · Amazon SES and SNS.

## Hard decisions

Each of these had a cheaper answer. The reasoning, with the measurements behind it, is in the comments of the files named.

### A database for every campaign

- **Turned down:** one database with a campaign column, where one forgotten filter shows a rival your list; and a copy of the application per campaign, where every fix is made once per campaign.
- **Chosen:** one application, one database each.
- **Cost:** migrations run once per campaign, and no single query can read across them.
- **Read:** [`config/tenancy.php`](config/tenancy.php), [`tests/Tenancy`](tests/Tenancy)

### A district is named only when it is certain

- **Turned down:** counting someone in every district their ZIP code touches, and assigning them to the district covering most of it. Both put people in seats they don't live in.
- **Chosen:** a district is claimed only when the whole ZIP code area lies inside it. Otherwise the list names the districts it crosses.
- **Cost:** a segment for the median district reaches 69.1% of the people who live there.
- **Read:** [`app/Districts/DistrictClaim.php`](app/Districts/DistrictClaim.php)

### A blast's audience rule is frozen when it is sent

- **Turned down:** reading the segment while the job runs. A long send is retried, so an edit to the segment halfway through changed who received the message.
- **Chosen:** the rule is copied onto the blast by the same `UPDATE` that commits it. Each recipient is then claimed, under a unique index, before their copy is handed over, so a second worker can't write to them twice.
- **Cost:** if a worker dies between the claim and the handover, nobody knows whether that copy went. The app records it that way and doesn't retry it.
- **Read:** [`app/Blasts/SendBlast.php`](app/Blasts/SendBlast.php), [`app/Blasts/BlastAudience.php`](app/Blasts/BlastAudience.php)

### A delivery notice is matched by message ID, never by address

- **Turned down:** finding the copy by the recipient's address. Two campaigns can hold the same person, and one person can receive two blasts.
- **Chosen:** a central table maps each provider message ID to its campaign. A notice enters that one campaign and updates that one copy, after its SNS signature has been verified.
- **Cost:** one central row for every message sent.
- **Read:** [`app/MailOutcomes/RecordNotice.php`](app/MailOutcomes/RecordNotice.php), [`app/Http/Controllers/ProviderNoticeController.php`](app/Http/Controllers/ProviderNoticeController.php)

### A contributor is erased by a person, when the rule allows it

- **Turned down:** erasing on a schedule, where a mistyped filing date would erase someone early with nobody watching; and blanking the name but keeping the amounts, which keeps a record nobody requires.
- **Chosen:** the app works out which filed report covers each contribution and how long that keeps it. After that an owner may delete the rows. The rule is checked again under a row lock at the moment of erasure.
- **Cost:** if no owner acts, the records stay.
- **Read:** [`app/Donations/RecordRetention.php`](app/Donations/RecordRetention.php), [`app/Http/Controllers/ContributorController.php`](app/Http/Controllers/ContributorController.php)

## Tests

1,063 tests and 5,563 assertions, 47 of the tests in a real browser.

- **Isolation is tested against real databases.** The [`Tenancy`](tests/Tenancy) suite creates campaigns with `CREATE DATABASE` and then tries to cross them: over HTTP, in queued jobs, in exports, in rate limits and in delivery notices.
- **The [`Browser`](tests/Browser) suite covers what the server can't see**, such as a page that answers 200 and renders nothing. It refuses to run against a front-end build older than the source.
- **CI** runs every suite but `Browser` on PHP 8.3, 8.4 and 8.5 against PostgreSQL 18, and `Browser` in Chromium in a job of its own. It also runs Larastan, Pint, ESLint and Prettier. See [`.github/workflows`](.github/workflows).

## Deployment

The app runs on one AWS server: PHP-FPM, PostgreSQL, Valkey for the cache, a queue worker under Supervisor, and cron for the scheduler. Mail goes out through Amazon SES, at no more than a set number of copies per second.

A deploy is one script, given a full commit hash. It:

1. checks the server and stops before changing anything if the server isn't as expected;
2. turns on maintenance mode and stops the worker, giving a running job time to finish;
3. checks out the commit, installs PHP dependencies, and migrates the central database, then every campaign's;
4. builds the front end, caches the configuration and routes, reloads PHP-FPM, and starts the worker and the site;
5. compares the running system with what that release was expected to change, and prints each line that differs.

At the last deploy, step 5 compared 43 lines and none differed. The script is not in this repository.

## Limits

- **No real campaign uses it.** Every person, address and amount in it is generated.
- **Districts are those of the 119th Congress.** Several states redrew their maps for the 2026 election, and the shipped Census data predates that.
- **House seats only.** The contribution rules use the House election cycle, and a Senate seat is refused.
- **One server**, with no failover.
- **The contribution rules are arithmetic, not legal advice.** Special elections and contributions designated for another cycle are not modeled. An amended report is recorded by its day alone, not by what it changed.

## Run it locally

You need Docker and Git, with port 80 free.

```bash
git clone https://github.com/sacren/Benevolent.git && cd Benevolent
cp .env.example .env
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/var/www/html -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-req=ext-sockets
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=TenantSeeder
./vendor/bin/sail npm ci
./vendor/bin/sail npm run build
```

`TenantSeeder` creates a demo campaign with generated supporters. Point its host at your machine by adding `127.0.0.1 demo-campaign.test` to `/etc/hosts`, then open `http://demo-campaign.test/login` and sign in with the address and password the seeder printed. Imports and blasts wait in the queue until you run `./vendor/bin/sail artisan queue:work`. Mail is caught by Mailpit at `http://localhost:8025`.

To run the tests, install the browser once with `./vendor/bin/sail npx playwright install chromium`, then run `./vendor/bin/sail artisan test`.

## How it was built

By one engineer, Jean Sacren, working with [Claude Code](https://claude.com/claude-code). [`CLAUDE.md`](CLAUDE.md) holds the working rules the agent is given.

## License

MIT
