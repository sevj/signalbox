# Signalbox

Symfony bundle that watches everything an application sends out: partner calls with their tokens renewed in time and their quotas held, errors told in the partner's words, mails and messages, files, answers that come later, one log of every send. Part of the [Switchyard](https://github.com/sevj/switchyard) suite.

This file guides an agent that develops Signalbox itself. To use Signalbox in an application, read `README.md`.

Design: `docs/design/signalbox.md` in the switchyard repository (`../switchyard`), with `docs/design/suite.md` for the suite's conventions, extension points and roles, and `docs/storage.md` for storage. Read the relevant section before starting a feature.

Decided with the user: Signalbox never retries (design section 13). The only replay is the one after a 401 with a new token; retrying is the caller's or Fluxx's.

## Workflow

- Default branch: `main`. One feature or fix per branch, cut from it: `feature/<name>`, `fix/<name>`. Never commit on the default branch.
- A branch is merged with `git merge --no-ff` once the feature is complete and `composer qa` is green.
- Merging into the default branch, pushing it, tagging and releasing are asked to the user first. Feature branches can be pushed.
- Git over SSH only (`git@github.com:sevj/signalbox.git`).
- `CHANGELOG.md` follows Keep a Changelog 1.1.0. The branch fills `[Unreleased]` as it goes, with *Upgrade notes* whenever the host application has something to do; entries are written for the host developer, in full sentences. The release commit turns `[Unreleased]` into the version with its date, then the version is tagged `vX.Y.Z`.
- Commit messages in English, imperative mood, one concern per commit.
- A change another Switchyard package needs (switchyard-kit, switchyard-ui, switchyard-contracts, another product) goes on a branch of that package, never on its default branch.
- A branch that needs an unreleased version of another Switchyard package declares it in `composer.json`, with that package's `vcs` repository (`"no-api": true`): `"sevj/switchyard-kit": "dev-feature/storage as 1.4.0"`, the version being the one it will be released as. `composer install` then works from a fresh clone; the release replaces it with the released constraint.

## Running things

PHP is not installed on the host: everything runs in Docker. `vendor/` and the caches (test kernel, PHPStan, php-cs-fixer) live in Docker volumes, never on the Windows bind mount: it is slow, and it makes Symfony's glob discovery skip classes in kernel tests (false "Cannot autowire" failures). Containers are capped at 2 CPUs.

```
docker compose run --rm php composer install
docker compose run --rm php composer qa        # cs, stan, deptrac, test
docker compose run --rm php composer test      # PHPUnit only
docker compose run --rm php composer cs-fix
```

- Read the exit code of the command itself (`composer qa; echo $?`), never through a pipe.
- `SignalboxSchemaTest` also runs the conversion on PostgreSQL and MySQL when `SIGNALBOX_TEST_POSTGRES_URL` or `SIGNALBOX_TEST_MYSQL_URL` holds a connection URL.
- To see a page, drive headless Edge over CDP as `../tollbooth/scripts/browse.ts` does, on this repository's own port (9482). Never open a visible browser window.

## Architecture

- `SignalboxBundle` extends `AbstractBundle`; configuration under `signalbox:`.
- Modules under `src/`, boundaries enforced by `deptrac.yaml` (`Limit` is not declared there yet):

  | Module | Role |
  | --- | --- |
  | `Http` | The partner client: `PartnerTransport` (an `AsyncDecoratorTrait` decorator: credentials, request id, one replay after a 401, logging when the response completes), `PartnerHttpClient` and `PartnerResponse` (failures thrown as `PartnerCallFailed`) |
  | `Auth` | Credentials: static ones, tokens (`TokenManager`: cache shared by the workers, renewal before expiry under a lock), client credentials, custom `TokenProviderInterface` |
  | `Limit` | A partner's quotas (`ClientLimits`): calls over a limit are held, the partner's own 429, 503 and rate limit headers block the client |
  | `Error` | `Category`, the partner's message extraction (`ErrorExtractor`), `PartnerCallFailed` and its subclasses implementing HttpClient's exception interfaces |
  | `Message` | Mails (Mailer) and SMS or chat messages (Notifier) logged as sends, blocked addresses |
  | `File` | `PartnerFilesystem`: file operations on a partner's storage logged as sends |
  | `Outcome` | Answers that come later (delivery, rejection), matched to their send |
  | `Context` | `SendContext` (tags) and the cause of a send (the Tollbooth call, Fluxx step or Headway job running) |
  | `Log` | The send log: one table for every channel (`signalbox_send`), buffered writes flushed at the end of the request, command or message, redaction, problems, retention, `SignalboxSchema` |
  | `Signal` | Alert types and states for the alerting product |
  | `Dashboard` | Screens, suite providers, access |
  | `Health`, `Command` | Health checks, console commands |

- Response bodies are not stored by default (`log.bodies: none`); error bodies are still read, up to 64 KB, to extract the partner's message.

## Storage

Tables follow the suite's conventions (`docs/storage.md` in switchyard): dates in switchyard-kit's `utc_datetime_immutable` (written and read in UTC, to the second, as `Problems::time()` writes them and `Problems::parse()` reads them; sends within one second are ordered by their UUID v7 id), structured data in `json` (cast to text with `Tables::text()` before a `LIKE`), flags in `boolean`, foreign keys inside the product only (message, file and outcome to their send, cascade; send to its problem, set null). The tables are declared in `Log\SignalboxSchema` for `switchyard:setup` and `signalbox:setup`; a change that converts existing rows is an `UpgradeStep` there, named after the version (unique within the product). Table names come from `Log\Tables` (`table_prefix`), never from literals.

## Suite conventions

- Everything Signalbox puts in the host is prefixed `signalbox`: services (`signalbox.partner.<name>`), parameters, routes (`signalbox_*`), tables (`signalbox_*`), cache pools, rate limiters (`signalbox.<client>.<window>`), commands (`signalbox:*`), translation domain `signalbox`.
- Back office under `/switchyard/signalbox/...`, pages extending switchyard-kit's `@SwitchyardKit/shell.html.twig`, drawn only with switchyard-ui components (`sy-*` classes, `sy_*` helpers, `--sy-*` tokens). Check `../switchyard/docs/design/ui-catalog.html` and `suite-pages.html` before drawing a screen.
- States map to tones (ok, running, waiting, warning, bad, neutral, info, off), never to colours.
- A product named on a screen shows its mark (`sy_product()`). Confirmations use `sy-dialog`, never the browser's `alert()` or `confirm()`.
- Roles: `ROLE_SIGNALBOX_VIEWER`, `ROLE_SIGNALBOX_OPERATOR`, plus `ROLE_SWITCHYARD_ADMIN`.
- Shortcuts shown: `Ctrl K` (suite search), `/` (page filter). Never `⌘`.
- Every visible string goes through translations, in English and French, with stable keys grouped by screen (`signalbox.partners.title`).
- A product never depends on another product: what two products share goes through switchyard-contracts, what appears in the back office through switchyard-kit. Heavy optional dependencies stay in `suggest`, and their adapters are registered only when the library is installed.

## Public API and versioning

Semantic Versioning. The README has no *Versioning* section yet; until it does, the public API is the configuration under `signalbox:`, the console commands and their options, the routes and roles, the exceptions a caller catches (`PartnerCallFailed` and its subclasses, `PartnerQuotaReached`…), `SendContext`, and every class not marked `@internal`. Everything else may change in any release.

- Removing or renaming a public class, attribute, interface method, configuration key, command or option is major.
- Adding a method to an interface hosts implement is major, unless it comes with a default.
- New classes, attributes, optional configuration keys, commands and options are minor. Fixes and refactors that keep the public API are patches.
- While the version is `0.x`, a minor may break; its changelog then says so under *Upgrade notes*.

## Code style

- PHP 8.4. `declare(strict_types=1)`, constructor promotion, enums, `final` classes, `readonly` wherever possible.
- Everything in English: code, configuration keys, translation keys, commits.
- Comments say why, never what. PHPDoc only for what PHP types cannot express: generics, array shapes, `@internal`.
- php-cs-fixer with the `@Symfony` rule set, PHPStan at level max, deptrac for the module boundaries.
- Listeners, controllers and handlers stay thin. Logic lives in small services named after their intent, with constructor injection.

## Tests

- Unit tests for code that carries logic; the partner client is tested through `MockHttpClient`. No tests for getters or trivial wiring.
- Functional tests through a test kernel for the wiring and the screens.
- Layout: `tests/Unit`, `tests/Functional`, `tests/Fixtures`.
