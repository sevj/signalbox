# Signalbox

Watch everything a Symfony application sends out, starting with its calls to partners (CRMs, ERPs,
carriers, payment providers): tokens renewed before they expire, by one worker at a time; one replay
after a 401 with a new token; errors told in the partner's own words; one log of every send.

Part of the [Switchyard](https://github.com/sevj/switchyard) suite; installs alone. Design:
`docs/design/signalbox.md` in the switchyard repository.

Status: 0.1, the HTTP calls (V1). Messages and files come next (design section 11).

Requires PHP 8.4, Symfony 7.4 or 8.x and Doctrine DBAL 4. MIT licence.

## A partner

```yaml
signalbox:
  partners:
    crm:
      base_uri: '%env(CRM_URL)%'
      timeout: 10
      auth:
        type: client_credentials
        token_url: '%env(CRM_TOKEN_URL)%'
        client_id: '%env(CRM_CLIENT_ID)%'
        client_secret: '%env(CRM_CLIENT_SECRET)%'
```

```php
public function __construct(private HttpClientInterface $crmClient) {}
```

Then `bin/console switchyard:setup` creates or updates the tables of every installed Switchyard product,
Signalbox's included (`--dump-sql` for a migration); `bin/console signalbox:setup` does the same for
Signalbox alone. The tables live on `connection` (`default`) with `table_prefix` (`signalbox_`) in front of
their names.

Times are date columns written and read in UTC, to the second; sends within the same second keep their
order through their id, a UUID v7. Tags, recipients, attachments and a message's timeline are `json`
columns. A send's message, file and answers go with it when the retention deletes it.

### A user's own token

A call that carries its own `Authorization` (the header, `auth_bearer` or `auth_basic`) keeps it: the partner's
credentials are not added, and a 401 neither renews the token nor replays the call. One client then serves an
API called both as the application and as its users. An API key sent in another header or in the query is
still added.

### Errors that are answers

```yaml
signalbox:
  partners:
    crm:
      expected_statuses: [404]     # the CRM does not know this contact
```

These statuses are logged as answered: they do not count in the failure rate and open no problem. The code sees
no difference, reading such a response still throws. Any 4xx can be expected, except 401 and 429.

### Its quotas

```yaml
signalbox:
  rate_limit:
    cache_pool: cache.redis      # shared by every server, or each one counts on its own
  partners:
    crm:
      limits: ['60/minute', '10000/day']
```

Before each call, Signalbox counts it against the client's limits (the syntax of Tollbooth's: `"100/10 seconds"`,
`"200000/day"`). A call over one is **held**: the partner is not called, the send is logged with the category
`quota` and the code `held`, and `PartnerQuotaReached` is thrown with `retryAt()`, when it can go, and `reason()`
(`"crm quota (60/minute)"`). It implements switchyard-contracts' `RetryLaterFailure` (^1.5): Fluxx then waits until
that time instead of retrying.

The partner's own signals count too. A 429, or a 503 with `Retry-After`, throws `PartnerAskedToWait` or
`PartnerBusy` (both `RetryLaterFailure`), and blocks the client until then; so does `X-RateLimit-Remaining: 0`
(or the IETF draft's `RateLimit-Remaining`) until `X-RateLimit-Reset`. The next calls are held without reaching
the partner.

Each limit is a Symfony rate limiter named `signalbox.<client>.<window>` (`signalbox.crm.minute`), tagged
`rate_limiter` with `owner: signalbox`: another product lists it (Fluxx's runtime) and only checks it, since
Signalbox counts the call when it sends. The health checks warn when the counters' pool is local to the machine.

## Back office

Import the routes and keep them behind the host's firewall, like the other Switchyard products:

```yaml
# config/routes/signalbox.yaml
signalbox:
    resource: '@SignalboxBundle/config/routes.php'
```

```yaml
# security.yaml, access_control
- { path: ^/switchyard/signalbox/assets, roles: PUBLIC_ACCESS }
- { path: ^/switchyard/signalbox, roles: ROLE_SIGNALBOX_VIEWER }
```

Viewers read the screens; operators (`ROLE_SIGNALBOX_OPERATOR`, or `ROLE_SWITCHYARD_ADMIN`) can test a
partner's connection and renew its token. The screens: partners, partner, problems, problem, sends, send,
health.

## What it records

- Every call: partner, method, URL with secret parameters masked, endpoint template (`/contacts/{id}`),
  status, category (`network`, `auth`, `quota`, `partner_failure`, `rejected`, `unexpected_response`), the
  partner's message and code, duration, attempts, request id, cause and tags. Response bodies are not
  kept unless `log.bodies` is `failures` or `all`.
- Failures of the same kind grouped into problems, resolved after `problems.resolve_after` seconds
  without a failure.
- The cause comes from the Switchyard products (the API call Tollbooth serves, the Fluxx step or Headway
  job running). Tags come from `SendContext::tagged(['order' => '10482'], fn () => …)` or the
  `signalbox_tags` option of a request.

Signalbox never retries: the only replay is one after a 401, with a new token. A failure is thrown as a
`Signalbox\Error\PartnerCallFailed` subclass that keeps Symfony HttpClient's exception interfaces, with
the partner's message: `crm rejected POST /contacts (400 INVALID_EMAIL_ADDRESS): Email: invalid`.

## Maintenance

`bin/console signalbox:maintain` resolves the quiet problems and prunes the log (successes after
`retention.successes` hours, failures after `retention.failures` days). Headway runs it every 5 minutes
when it is installed; otherwise, schedule it.

## Messages (0.2)

Mails sent through Symfony Mailer, SMS and chat messages through Symfony Notifier are logged too, with no
change to the application's code: each message is a send of the `mail`, `sms` or `chat` channel, its
partner the transport, with its recipients, subject, template, attachments and timeline (queued, sent,
failed, held). Mails to a blocked address (a hard bounce, a spam complaint, or blocked by an operator on the
"Blocked addresses" screen) are held before they reach the provider.

```yaml
signalbox:
  messages:
    bodies: false            # true keeps each mail's body for body_days, to show it as rendered
    body_days: 7
    mask_recipients: viewers # viewers | nobody | everyone
```

Delivered and bounced statuses come with the deferred outcomes (design section 11.3), once Tollbooth
receives the providers' reports.

## Files (0.3)

Files dropped at partners (an order file on a carrier's SFTP, an export to an ERP's bucket) go through the
partner's Flysystem storage, wrapped by Signalbox: writes, moves, copies and deletions are logged as sends of
the `file` channel, with path, size and SHA-256. A failure is logged with the storage's own words and
classified, then the original Flysystem exception is thrown again, so `catch (UnableToWriteFile)` keeps
working. Reads are not logged.

```yaml
signalbox:
  files:
    carrier_sftp:
      storage: carrier.storage     # the host's Flysystem storage (league/flysystem-bundle or a service)
      keep: false                  # true keeps a copy of each file written (2 MB at most) for keep_days
      expires_at: '2027-02-01'     # its SSH key or password: health warns 30 days before
```

```php
public function __construct(private FilesystemOperator $carrierSftpFiles) {}
```

## On the suite's partner page (0.5)

With switchyard-kit 1.3+, each partner's page in the suite (`/switchyard/partners/{key}`) gets an
"Outbound calls" section from Signalbox: calls and failure rate over the last hour, credentials state,
files dropped over 24 hours, open problems with their first occurrence, and a sparkline of the calls.
The partner key is the Signalbox name, or `partner_key` when the suite knows the partner under another
key (several Signalbox partners may share one key: a CRM API and its SFTP drop):

```yaml
signalbox:
  partners:
    crm_api: { base_uri: 'https://crm.example', partner_key: crm }
  files:
    crm_exports: { storage: crm.storage, partner_key: crm }
```

## Answers that come later (0.6)

Partners often answer after the send: a delivery report or a bounce for a mail, an acknowledgement file
next to the file dropped. Tollbooth receives them and dispatches switchyard-contracts' `DeferredOutcome`;
a host can dispatch it from its own code too. Signalbox finds the send (`partner` is the partner key, see
`partner_key`; `reference` is the send id or Message-ID for messages, the basename of the dropped file
for files, the request id for calls), shows the answers on the send page, marks messages delivered or
bounced, blocks an address after a permanent failure, and counts refusals as problems. Without anything
dispatching outcomes, sends stop at "accepted by the partner".
