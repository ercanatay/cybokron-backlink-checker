# API v1 Reference

Base path: `/api/v1`

Authentication:
- Obtain bearer token via `POST /api/v1/auth/login`
- Send `Authorization: Bearer <token>`
- Scope-based access is enforced.
- The project role counts too: viewers can read, but not create or cancel scans and not add schedules (`403`).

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
Scopes: `projects:write`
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
  "secret": "optional-secret"
}
```
Response: `{"success": true, "status_code": 204}`, with status `502` if the delivery failed. `status_code` is 0 if there was no answer.

## Error Schema
```json
{
  "error": {
    "code": "validation_error",
    "message": "Invalid root domain"
  }
}
```
