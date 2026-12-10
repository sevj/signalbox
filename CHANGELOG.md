# Changelog

## [Unreleased]

## [1.7.0] - 2026-12-10

### Added
- Signalbox gives a **Partners** section to the suite's digests (Flagman), through switchyard-contracts'
  `Digest\DigestSectionProviderInterface`: the calls and the failures of each partner over the period, the worst
  first, the calls held back by a rate limit counted apart, the problems opened during the period (the open ones
  first) and the credentials refused, failing to renew or about to expire. A quiet period is left out of the digest.
  It is registered when switchyard-contracts 1.8 is installed.

## [1.6.0] - 2026-12-09

### Added
- With switchyard-kit 1.10, the suite's MCP server offers coding agents two Signalbox tools, read-only and limited to
  what the dashboard shows: `signalbox_list_partners` (each partner API's credentials, last hour, error rate, quota
  left and sends held, then the open problems with the partner's message) and `signalbox_list_sends` (the sends of
  every channel, filtered by partner, channel, result, category, problem, cause or window, with the later answer's
  state). They never return a body, a query string, a recipient or a subject. They come with the dashboard; nothing
  to configure.

## [1.5.0] - 2026-12-06

### Added
- Every route of Signalbox carries the suite's route zone in its defaults, `_zone: Switchyard` and `_subzone: Signalbox`, so a tool
  that groups the application's routes, such as Hotbox, files them under Switchyard › Signalbox with nothing for the host to declare.
- A send records the declared end its cause belongs to (`origin` column), when the product that started it names one
  through switchyard-contracts 1.7's `CurrentOriginProviderInterface`: the Fluxx workflow of a step, the Headway job of an
  execution, the Tollbooth API of a call.

### Changed
- Signalbox's home page tells the day, in the form every Switchyard product now shares: the verdict with the day's
  sends and those whose partner's answer is still in progress, the sends hour by hour since midnight with the failures
  in red (a send held back is not one; switchyard-ui's `sy_pulse()`), the open problems and critical checks to handle
  (five, then a link to the problems; when there are none, whether the day's failed sends left a problem open) and,
  under "Right now", the sends still waiting for the partner's answer then the latest. The day is read in one query
  grouped by hour; the sends waiting and the latest in two.

### Fixed
- The open problems are counted once per request: the menu's badge and the home page no longer count them each.
- The sends page no longer reads the duration of every send of the period (up to 20,000) to show each group's and each
  line's 95th percentile: the database ranks them and returns one row per group and line. The percentile now covers
  every send of the period, not only the latest 20,000.
- The suite's link activity counts a client's calls on the workflow, job or API that made them, one row per origin,
  instead of one row per run or execution: on a busy day, the query that fed the plan of tracks returned thousands of rows.
  Sends recorded before this version, or whose product names no origin, keep counting on their cause.
- The partners list, a partner's page and the suite's partner page count each client's last hour in the database
  (calls, failures, the five-minute sparkline, one ordered read for the 95th percentile) instead of reading every send
  of the hour: some 1 700 rows on a busy demo.
- A partner's page counts its minute-by-minute chart in the database, by category, instead of reading every send of
  the hour.

### Upgrade notes
- Run `bin/console switchyard:setup` (or `signalbox:setup`) to add the `origin` column to `signalbox_send`.
- The home page needs switchyard-ui 1.8 (`sy_pulse()`, `Switchyard\Ui\Chart\DayPulse`).

## [1.4.1] - 2026-12-04

### Changed
- The number of queries no longer grows with the number of partners. The health checks, on the suite's general page, its
  alert signals and Signalbox's home, take one query instead of three per partner; the partners list and the suite's
  partners page take a handful instead of seven or more per partner. No new index or table.

## [1.4.0] - 2026-12-04

### Added
- `expected_statuses` on a partner: the 4xx statuses that are normal answers (404 when it does not know an object) are
  logged as answered, out of the failure rate and the problems. Reading the response still throws.

### Changed
- A call that carries its own `Authorization` (the header, `auth_bearer` or `auth_basic`) keeps it instead of having it
  replaced by the partner's credentials, and is not replayed after a 401. An API called as the application and with its
  users' tokens needs one partner instead of two.

### Upgrade notes
- If your code still sets an `Authorization` on a partner's calls and counted on Signalbox to replace it, remove it.

## [1.3.1] - 2026-12-04

### Changed
- Fewer queries on the screens and on the suite's pages. The causes of a list of sends, problems or callers are read
  together instead of one by one, as are the callers of the problems listed, what several causes sent, and the facts
  of the suite's activity page (switchyard-kit 1.7.1). The health checks run once when several parts of a page ask for
  them.
- Requires switchyard-kit 1.7.1.

## [1.3.0] - 2026-12-01

### Added
- Each send records its unit of work next to its cause: the run of a Fluxx step, or the cause itself when its
  product names none (a Tollbooth call, a Headway execution). The cause provider that answered names it, through
  switchyard-contracts' `CurrentWorkProviderInterface`: Signalbox never reads another product's ids.
- The sends page groups the sends by what caused them, by default: one row per unit of work with how many sends,
  to which partners, how they ended (answered, held by the quota, failed), the failure rate, the p95 and when,
  and the cause written small with its product's mark and state ("efficy_sync #412 · running"). Unfolded, one
  line per request with its step, the answers it got and the last error in the partner's words, linking to those
  sends. "Group by request" swaps the two levels; "none" is the list as before, and the list a request's link
  lands on. Unfolded groups stay unfolded across live refreshes.
- The sends can be filtered on a unit of work (`work`), an endpoint and a method.
- `Signalbox\Dashboard\Suite\SignalboxCausedWork`, tagged `switchyard.caused_facts_provider` and
  `switchyard.object_section_provider`: for a unit of work of another product, a few facts (failures with the
  most frequent status, open problems, held sends, sends per partner) for the suite's activity page, and the
  "Partner calls" section of its page (a card per partner with its figures and its sends over time, the held ones
  highlighted, and a table by cause and partner). Both stay empty for a viewer who may not see Signalbox.

### Changed
- A problem on the suite's activity page belongs to the unit of work whose sends opened it: it shows as a chip of
  that run's line when both are on the page.
- The sentences that name a product (Fluxx deciding the retries, Tollbooth receiving the answers) and the cause a
  list is filtered on show the product's mark.

### Upgrade notes
- Run `switchyard:setup`: it adds the `work` column and its index to `signalbox_send`. Sends recorded before are
  grouped by their cause, so an old run shows one group per step until retention removes it.
- Requires switchyard-kit 1.6, switchyard-contracts 1.6 and switchyard-ui 1.7.

## [1.2.1] - 2026-12-01

### Fixed
- The sends page shows its durations on one line and its partners and causes in full more often: its columns
  were narrower than a duration, a mail transport's name or a workflow's step, and the duration and attempts
  headers ran into each other. The partner's full name shows on hover when it is still cut.
- No column header is cut anymore on the problems, callers, blocked addresses, outbound and partner APIs pages, in
  English or French: the narrowest columns are as wide as their header.

## [1.2.0] - 2026-12-01

### Added
- The partner APIs, sends and callers pages refresh themselves live, as the home page does: the live indicator
  in their header reloads the figures, the subtitle and the list every 5 seconds, and pauses on demand. The
  filters of the sends page are kept as they are while the list under them is refreshed. It needs
  switchyard-ui 1.6.1, whose page filter keeps filtering the rows a refresh puts in place.

### Fixed
- The partner APIs page shows each partner's call count in full: the calls column was narrower than its
  sparkline and the count beside it, so the count was cut to its first digit.

## [1.1.0] - 2026-12-01

### Added
- The sends another product's object caused are listed for that object's page: Signalbox registers
  `Signalbox\Dashboard\Suite\SignalboxCausedSends`, tagged `switchyard.caused_objects_provider`
  (switchyard-contracts' `CausedObjectsProviderInterface`). Asked for a Fluxx step, a Headway execution or a
  Tollbooth call, it returns the sends of every channel (partner calls, mails and messages, file operations)
  whose recorded cause is exactly that object, newest first, as `signalbox:send:<id>` references, which
  Signalbox's own resolver turns into links to each send. The lookup reads the existing index on the `cause`
  column: nothing to run on the database. Answers that came later and were matched to a send are not listed:
  they belong to their send, not to its cause.

### Changed
- A send linked from another product's page (`signalbox:send:<id>`) is named after what it was instead of its
  short id: the partner, then the method and endpoint of a call or a file operation (`loopline · PUT
  /stock/{sku} · 200`), or the channel and the template of a mail (`brevo · mail · invoice`), then its HTTP
  status, "held" when a quota kept it back, or the failure's category. The endpoint is the one the sends list
  shows, already redacted; a recipient, a subject or a body never appears. Each name is one read of the send by
  its key; a send purged by the retention keeps its link under its short id. The partner is called by its name
  under `switchyard.partners` ("Loopline CRM"), as on Signalbox's own screens, and by its key without one.
- In switchyard-kit's "Started" block, the identical calls a step or a job made are one line with their count, and
  "See them all" opens the sends list filtered on that cause.

### Upgrade notes
- Needs switchyard-kit 1.5.

## [1.0.0] - 2026-11-30

### Fixed
- A partner's failure rate (its health check, and the `signalbox.partner.failure_rate` state Flagman reads)
  counts only what went wrong on the partner's side: network, authentication, server errors and unexpected
  responses. A call held by a quota no longer counts at all (the partner never got it), and a refused content
  (`rejected`) or a partner asking to wait (`quota`) no longer counts as a failure: a quota respected and a few
  invalid emails left the whole suite's health in warning.

### Upgrade notes
- **Typed columns** (switchyard docs/storage.md): times move from text (`Y-m-d H:i:s.v`) to date columns
  (switchyard-kit's `utc_datetime_immutable`), to the second; `tags`, `recipients`, `attachments` and
  `timeline` move from text to `json`; foreign keys tie a message, a file and an answer to their send
  (`ON DELETE CASCADE`) and a send to its problem (`ON DELETE SET NULL`). `bin/console switchyard:setup` (or
  `signalbox:setup`) converts an existing install: the `0.7-typed-columns` step first removes the rows the keys
  would refuse (a message, file or answer of a purged send, a link to a purged problem), then converts the
  columns with their rows. Run it before the new code serves requests.
- Breaking for anyone reading the tables directly: times come back without milliseconds, JSON columns cannot
  be compared with `LIKE` without a cast to text on PostgreSQL and MySQL.

### Added
- `table_prefix` (`signalbox_` by default): the prefix of the Signalbox tables.
- The tables are declared for switchyard-kit's `switchyard:setup` (`Signalbox\Log\SignalboxSchema`, tagged
  `switchyard.schema`), which creates and updates them with every installed product's. Needs switchyard-kit
  with `Schema\DbalSchemaProvider` (branch `feature/storage`: raise the constraint at release).
- Quotas: `partners.<client>.limits` (`['60/minute', '10000/day']`), counted before each call. A call over one is
  held without reaching the partner (logged as `quota` / `held`) and throws `PartnerQuotaReached`, with
  `retryAt()` and `reason()`. A 429, or a 503 with `Retry-After`, throws `PartnerAskedToWait` or `PartnerBusy`;
  with `X-RateLimit-Remaining: 0` they block the client until the partner said. All three implement
  switchyard-contracts' `RetryLaterFailure` (^1.5), so Fluxx waits instead of retrying. Each limit is a Symfony
  rate limiter `signalbox.<client>.<window>`, tagged `rate_limiter` with `owner: signalbox`, counted in
  `signalbox.rate_limit.cache_pool`; the health checks warn when that pool is local. Needs `symfony/rate-limiter`.
- The suite's links (switchyard-contracts' experimental `Link`, drawn by switchyard-kit's yard plan): each client
  declares that it sends to its partner, each file channel to its partner. A client whose calls go to another
  product rather than a partner says so with the new `partners.<name>.target`, a link end such as
  `tollbooth:api:wholesale`. Signalbox tells what went through from its send log: the sends of each client and
  channel, and, from the cause recorded with each send, what called them (a Fluxx run is counted on its
  workflow by the kit). `signalbox:client:<name>` and `signalbox:channel:<name>` resolve to their pages.

- A partner's page shows "Create an alert…" when Flagman is installed and the user may create rules: the rule
  editor opens on the problems of that partner (switchyard-kit's `sy_alert_rule_url()`, needs switchyard-kit 1.4:
  raise the constraint at release).
- A home page, the entry of Signalbox (`/switchyard/signalbox`, first item of the menu and the product's home
  route, instead of the partners list). It says in one large sentence how Signalbox is doing: the open problems
  with the partners and the critical checks, each with what failed and since when, and one button to the
  problems; else "All goes out." and the last send that went through. No figures: they stay on the partners
  screen. It refreshes itself with the live indicator and only links: nothing is done from it.

### Changed
- The Health page is gone, and so is its menu item: Signalbox's health is its block of the Switchyard suite's
  general page (`/switchyard#signalbox`, switchyard-kit's `ProductHealthDetailsProviderInterface`), where
  `/health` leads with a 301. The block counts the partners in its head; a partner's check leads to the
  partner's page. A partner page keeps its own checks; the home page's checks without a partner and a file
  partner's expiring access lead to the block.

### Fixed

- `tests/Functional`, declared in phpunit.dist.xml, is kept in the repository: PHPUnit 13 stops on a missing
  test directory.

## [0.6.1] - 2026-11-29

### Fixed

- A send refused later links to the problem its refusal opened (the send page's Problem tile).
- A cause or evidence names its product once, by its mark and name (switchyard-kit ^1.3.1), instead of the
  slug followed by the resolver's label that starts with the product again.
- An answer's reason and code are set apart.

## [0.6.0] - 2026-11-29

### Added

- Deferred outcomes (switchyard-contracts ^1.3, `DeferredOutcome`, dispatched by Tollbooth or the host):
  Signalbox finds the send by partner key and reference (a message by its send id or Message-ID, a file by
  the basename of the dropped file, a call by its request id), stores each outcome once (the contract's
  dedupe key, so a replayed reception adds nothing) in `signalbox_outcome`, and sums the send up:
  in progress, accepted, refused, or partly refused when some items were accepted and others refused.
- A message becomes delivered or bounced; a later progress does not move it back. A permanent failure
  about a recipient blocks that address only.
- A refused outcome is a failure of the partner: it goes into the problems (rejected when permanent) and
  signals `signalbox.problem.opened`.
- Screens: "What the partner answered later" on the send page (status, item, recipient, the partner's
  words and code, the Tollbooth reception it came in), and the summary badge in the log.
- An outcome that matches no send is kept, unlinked.

### Changed

- A send the partner refused later is kept as long as a failure, not pruned with the successes.
- The file panel shows the kept copy only for writes.

## [0.5.1] - 2026-11-29

### Fixed

- Endpoints group identifiers of four characters or more with at least two digits (`p_012`), and no longer
  turn words with one digit (`oauth2`) into `{id}`: one problem per endpoint instead of one per record.
- A call that never left (no credentials) is logged with its absolute URL, so it groups with the calls that
  reached the partner (`/fake/crm/contacts`, not `contacts`).

## [0.5.0] - 2026-11-29

### Added

- "Outbound calls" section on the suite's partner page (switchyard-contracts ^1.2, `switchyard.partner_section_provider`): calls and failure rate over an hour, credentials state, files dropped over 24 hours, open problems, a sparkline of the calls. A few queries per partner, no call to the partner.
- `partner_key` on `partners.<name>` and `files.<name>`: the suite's key for the partner when it differs from the Signalbox name; several Signalbox partners may share one key.

## [0.4.1] - 2026-11-29

### Fixed

- A failed mail or notification that opens a problem now tells the alerting product (`signalbox.problem.opened`), as partner calls and files already did.

## [0.4.0] - 2026-11-29

### Added

- `PartnerCallFailed` implements switchyard-contracts' `CategorizedFailure` (contracts ^1.1): a `rejected` call is a business failure, so Fluxx 2.6+ stops retrying the step instead of sending the same refused content again.

## [0.3.0] - 2026-11-29

### Added

- Files: `signalbox.files.<name>` wraps a partner's Flysystem storage; writes, moves, copies and deletions are logged as sends of the `file` channel with path, size and SHA-256, grouped by path with numbers replaced (`orders-{n}-{n}.csv`). Failures are classified from the storage's message and grouped into problems; the original Flysystem exception is thrown again. Optional copy of the content (`keep`), credentials expiry in the health checks (`expires_at`).

## [0.2.0] - 2026-11-29

### Added

- Messages: mails sent through Symfony Mailer, SMS and chat messages through Symfony Notifier are logged as sends of the `mail`, `sms` and `chat` channels, with their recipients, subject, template, attachments and timeline. Failures are grouped into problems like calls.
- Blocked addresses: mails to a blocked address are held before they reach the provider; operators block and unblock addresses on a new screen.
- The Sends screen filters by channel and shows recipients and subject; recipients are masked for viewers (`messages.mask_recipients`). The send page shows a message's timeline, details and body when kept (`messages.bodies`).

## [0.1.2] - 2026-11-29

### Fixed

- The problem and partner pages no longer fail with a 500 when a failed call has no partner message (a 503 with an empty body, for instance): the message shows as a dash.

## [0.1.1] - 2026-11-29

### Changed

- Signalbox's mark is a railway semaphore: a raised arm in the accent colour on a post. Its favicon follows.

## [0.1.0] - 2026-11-29

### Added

- Partner clients: credentials (API key, bearer, basic, OAuth2 client credentials, custom token providers), token cache and renewal under a lock, calls failing at once for `failure_ttl` seconds after the token endpoint failed, one replay after a 401, failures thrown as `PartnerCallFailed` with the partner's message, and the send log.
- Causes and tags: each send records what caused it (the Switchyard products' `switchyard.cause_provider` services: the API call Tollbooth serves, the Fluxx step or Headway job running) and the tags set with `SendContext::tagged()` or the `signalbox_tags` request option.
- Problems: failed sends of the same kind (partner, category, method, endpoint template, status, partner code) grouped into one open problem, resolved after `problems.resolve_after` seconds without a failure; `signalbox:maintain` resolves them and prunes the log (`retention.successes` hours, `retention.failures` days).
- Screens under `/switchyard/signalbox`, in the suite's shell: partners (worst first, credentials state, failure rate, p95, open problems), partner (traffic, token, settings without secrets, health; "Test the connection" and "Renew the token" for operators), problems, problem, sends (filters by partner, result, category, period, cause, tag), send (the 401 replay step by step), health. English and French. Roles: `ROLE_SIGNALBOX_VIEWER`, `ROLE_SIGNALBOX_OPERATOR`, `ROLE_SWITCHYARD_ADMIN`. Import `@SignalboxBundle/config/routes.php`.
- Health checks in the suite's health: credentials refused, token renewal failing, static credentials expiring (`auth.expires_at`), failure rate over 15 minutes, token cache local to the machine (`token_cache_shared` to say otherwise).
- Token requests are logged with the cause `signalbox:token:<partner>`; tags are stored as text.
- Suite integration: a summary card on the overview, Ctrl K search (partners, open problems, sends by request id or tag), activity (problems opening and resolving), links to `signalbox:partner|problem|send` references from the other products.
- Signals for an alerting product (Flagman): `signalbox.problem.opened` when a problem opens, and the states `signalbox.partner.failure_rate` (in %) and `signalbox.partner.credentials`.
- `signalbox:maintain` offered to Headway as a recurring task, every 5 minutes.
