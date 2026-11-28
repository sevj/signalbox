# Signalbox

Watch everything a Symfony application sends out, starting with its calls to partners (CRMs, ERPs,
carriers, payment providers): tokens renewed before they expire, by one worker at a time; one replay
after a 401 with a new token; errors told in the partner's own words; one log of every send.

Part of the [Switchyard](https://github.com/sevj/switchyard) suite; installs alone. Design:
`docs/design/signalbox.md` in the switchyard repository.

Status: early development, not released.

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

Then `bin/console signalbox:setup` creates the log table.
