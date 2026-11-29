# Changelog

## [Unreleased]

### Added

- Partner clients: credentials (API key, bearer, basic, OAuth2 client credentials, custom token providers), token cache and renewal under a lock, calls failing at once for `failure_ttl` seconds after the token endpoint failed, one replay after a 401, failures thrown as `PartnerCallFailed` with the partner's message, and the send log.
- Causes and tags: each send records what caused it (the Switchyard products' `switchyard.cause_provider` services: the API call Tollbooth serves, the Fluxx step or Headway job running) and the tags set with `SendContext::tagged()` or the `signalbox_tags` request option.
- Problems: failed sends of the same kind (partner, category, method, endpoint template, status, partner code) grouped into one open problem, resolved after `problems.resolve_after` seconds without a failure; `signalbox:maintain` resolves them and prunes the log (`retention.successes` hours, `retention.failures` days).
