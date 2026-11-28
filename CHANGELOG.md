# Changelog

## [Unreleased]

### Added

- Partner clients: credentials (API key, bearer, basic, OAuth2 client credentials, custom token providers), token cache and renewal under a lock, calls failing at once for `failure_ttl` seconds after the token endpoint failed, one replay after a 401, failures thrown as `PartnerCallFailed` with the partner's message, and the send log.
