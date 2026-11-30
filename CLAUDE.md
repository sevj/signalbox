# Signalbox

Symfony bundle that watches everything an application sends out: partner calls with their tokens renewed in time, errors told in the partner's words, one log of every send. Fifth product of the Switchyard suite.

Design: `docs/design/signalbox.md` in the switchyard repository (`../switchyard`), with `docs/design/suite.md` for the suite's conventions, extension points and roles. Read the design's section before starting a feature.

## Workflow

- One feature or fix per branch, cut from `main`: `feature/<name>`, `fix/<name>`. Never commit feature work on `main`.
- A branch is merged into `main` with `git merge --no-ff` once the feature is complete and `composer qa` is green.
- Pushing `main`, tagging and releasing are asked to the user first. Feature branches can be pushed.
- Git over SSH only (`git@github.com:sevj/signalbox.git`).
- The branch fills the `[Unreleased]` section of `CHANGELOG.md` as it goes. At merge time, the release commit on `main` turns `[Unreleased]` into the new version with its date, then the version is tagged `vX.Y.Z`.
- Commit messages in English, imperative mood, one concern per commit.

## Running things

PHP is not installed on the host: everything runs in Docker. `vendor/` and the caches (test kernel, PHPStan, php-cs-fixer, OPcache) live in Docker volumes, never on the Windows bind mount, which is slow and breaks Symfony's glob discovery in kernel tests. The `php` service is capped at 2 CPUs.

```
docker compose run --rm php composer install
docker compose run --rm php composer test      # PHPUnit
docker compose run --rm php composer stan      # PHPStan, level max
docker compose run --rm php composer cs        # php-cs-fixer dry run
docker compose run --rm php composer cs-fix
docker compose run --rm php composer deptrac   # module boundaries
docker compose run --rm php composer qa        # all of the above
```


To see a page, drive headless Edge over CDP as `../tollbooth/scripts/browse.ts` does, on a port no other project uses (not 9473 or 9474). Never open a visible browser window.

## Architecture

- `SignalboxBundle` extends `AbstractBundle`; configuration under `signalbox:`.
- Modules under `src/`, boundaries enforced by `deptrac.yaml`:

  | Module | Role |
  | --- | --- |
  | `Auth` | Credentials: static ones, tokens (`TokenManager`: cache shared by the workers, renewal before expiry under a lock), client credentials, custom `TokenProviderInterface` |
  | `Error` | `Category`, the partner's message extraction (`ErrorExtractor`), `PartnerCallFailed` and its subclasses implementing HttpClient's exception interfaces |
  | `Log` | The send log: one table for every channel (`signalbox_send`), buffered writes flushed at the end of the request, command or message, redaction |
  | `Http` | The partner client: `PartnerTransport` (an `AsyncDecoratorTrait` decorator: credentials, request id, one replay after a 401, logging when the response completes), `PartnerHttpClient` and `PartnerResponse` (failures thrown as `PartnerCallFailed`) |
  | `Command` | Console commands |
- Signalbox never retries (decided, design section 13): the only replay is the one after a 401 with a new token. Retrying is the caller's or Fluxx's.
- Response bodies are not stored by default (`log.bodies: none`); error bodies are still read, up to 64 KB, to extract the partner's message.
- Storage follows the suite's conventions (switchyard `docs/storage.md`): times are date columns (switchyard-kit's `utc_datetime_immutable`) written as UTC `Y-m-d H:i:s` (`Problems::time()`) and read with `Problems::parse()`; sends within one second are ordered by their UUID v7 id; JSON in `json` columns (cast to text with `Tables::text()` before a `LIKE`); foreign keys from message, file and outcome to their send (cascade) and from a send to its problem (set null). Table names come from `Log\Tables` (`table_prefix`), never from literals. The tables are declared in `Log\SignalboxSchema` for `switchyard:setup`; a change that converts rows is an `UpgradeStep` there.

## Suite conventions

- Everything Signalbox puts in the host is prefixed `signalbox`: services (`signalbox.partner.<name>`), tables (`signalbox_*`), commands (`signalbox:*`), routes (`signalbox_*`), translation domain `signalbox`.
- Back office under `/switchyard/signalbox/...`, pages extending switchyard-kit's shell, drawn only with switchyard-ui components. Screens mockup: https://claude.ai/artifact/Pez3GXFYL85Bk4jJsKGwxY. Every product named on a screen shows its mark (`sy_product()`); confirmations use `sy-dialog`, never the browser's dialogs.
- Roles: `ROLE_SIGNALBOX_VIEWER`, `ROLE_SIGNALBOX_OPERATOR`, plus `ROLE_SWITCHYARD_ADMIN`.
- Every visible string in English and French.

## Code style

- PHP 8.4. `declare(strict_types=1)`, constructor promotion, enums, `readonly`.
- Everything in English: code, config keys, translation keys, commits.
- PHPDoc when it carries information PHP types cannot express: generics, array shapes, `@internal`.
- php-cs-fixer with the `@Symfony` rule set, PHPStan at level max.

## Tests

- Unit tests for code that carries logic; the partner client is tested through `MockHttpClient`.
- Layout: `tests/Unit`, `tests/Functional`, `tests/Fixtures`.
