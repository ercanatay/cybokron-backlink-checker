# API v1 Reference

Base path: `/api/v1`

Authentication:
- Obtain bearer token via `POST /api/v1/auth/login`
- Send `Authorization: Bearer <token>`
- Scope-based access is enforced.
- `HEAD` works for every `GET` endpoint and returns only status and headers.
- The project role counts too: viewers can read, but not create or cancel scans, not add schedules and not test webhooks (`403`).
- A scan of a project without membership is answered like a missing one (`404`).

## Endpoints

### `POST /auth/login`
Request:
```json
{
  "email": "admin@example.com",
  "password": "<your password>",
  "token_name": "CI Token",
  "scopes": ["scans:read", "scans:write"]
}
```
`scopes` is required. Known scopes: `projects:write`, `scans:read`, `scans:write`, `schedules:write`, `exports:read`, `webhooks:test`, `tokens:manage`, and `*` for all of them.

Response:
```json
{
  "token": "bct_...",
  "token_id": 1,
  "expires_at": "2027-03-27T12:00:00+00:00",
  "user": {"id": 1, "email": "admin@example.com", "roles": ["admin"]}
}
```

`expires_at` is `null` if `API_TOKEN_TTL_DAYS` is 0.

### `POST /auth/logout`
Revokes the token of the request. No scope is needed.

### `GET /tokens`
Scopes: `tokens:manage`. Lists the active tokens of the user, without their values.

### `POST /tokens/{tokenId}/revoke`
Scopes: `tokens:manage`. Revokes a token of the same user.

### `POST /projects/{projectId}/members/remove`
Scopes: `projects:write`. Needs the project role `admin`; the last admin cannot be removed.
```json
{"email": "member@example.com"}
```

### `POST /projects`
Scopes: `projects:write`. Needs the global role `admin` or `editor`.
```json
{
  "name": "Main Campaign",
  "root_domain": "example.com",
  "description": "External link monitoring"
}
```

### `POST /scans`
Scopes: `scans:write`
```json
{
  "project_id": 1,
  "root_domain": "example.com",
  "provider": "moz",
  "urls": [
    "https://site-a.example/article-1",
    "https://site-b.example/post"
  ]
}
```
Response: `202 Accepted` with `scan_id`.

### `GET /scans/{scanId}`
Scopes: `scans:read`

### `GET /scans/{scanId}/results`
Scopes: `scans:read`
Query params:
- `status`
- `link_type`
- `search`
- `sort`: `id_desc`, `da_desc`, `da_asc`, `status_asc`

### `POST /scans/{scanId}/cancel`
Scopes: `scans:write`

### `POST /schedules`
Scopes: `schedules:write`
```json
{
  "project_id": 1,
  "name": "Daily morning",
  "root_domain": "example.com",
  "targets": ["https://publisher.example/page"],
  "rrule": "FREQ=HOURLY;INTERVAL=24",
  "timezone": "UTC"
}
```
Supported RRULE modes:
- Hourly: `FREQ=HOURLY;INTERVAL=<hours>`
- Weekly: `FREQ=WEEKLY;BYDAY=MO,WE;BYHOUR=9;BYMINUTE=0`

`INTERVAL` goes up to 8760. `timezone` is a name such as `Europe/Istanbul`, and `targets` has 1 to 500 URLs.

### `GET /exports/{exportId}`
Scopes: `exports:read`
Formats: CSV, TSV/TXT, XLSX, JSON

### `POST /webhooks/test`
Scopes: `webhooks:test`
```json
{
  "url": "https://hooks.example/test",
  "secret": "optional-secret",
  "project_id": 1
}
```
Needs the project role `editor` or `admin` in that project, or in any project if `project_id` is missing. Without `secret` the test is not signed.

Response: `{"success": true, "status_code": 204}`, with status `502` if the delivery failed. `status_code` is 0 if there was no answer.

## Webhook deliveries

A finished scan sends a `POST` request with a JSON body to every webhook of the project. Failed deliveries are repeated.

| Header | Content |
| --- | --- |
| `X-Backlink-Delivery` | Id of the delivery, the same for every attempt |
| `X-Backlink-Signature-V2` | `t=<unix time>,v2=<signature>`; the signature is the HMAC-SHA256 of `<t>.<delivery id>.<body>` with the secret of the webhook, in hex |
| `X-Backlink-Signature` | Only with `WEBHOOK_LEGACY_SIGNATURE=true`: HMAC-SHA256 of the body. It cannot tell a repeated request from a new one, so do not accept it instead of version 2 |

A receiver compares the signature in constant time, refuses requests older than five minutes, and remembers the ids it has handled for that time:
```php
$body = file_get_contents('php://input');
$delivery = $_SERVER['HTTP_X_BACKLINK_DELIVERY'] ?? '';
$isValid = preg_match('/^t=(\d+),v2=([0-9a-f]{64})$/D', $_SERVER['HTTP_X_BACKLINK_SIGNATURE_V2'] ?? '', $match) === 1
    && abs(time() - (int) $match[1]) <= 300
    && hash_equals(hash_hmac('sha256', $match[1] . '.' . $delivery . '.' . $body, $secret), $match[2]);
if (!$isValid) {
    http_response_code(401);
    exit;
}
// Stop here with status 200 if $delivery was handled before.
```

## Error Schema
```json
{
  "error": {
    "code": "validation_error",
    "message": "Invalid root domain"
  }
}
```
