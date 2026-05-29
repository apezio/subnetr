# Subnetr HTTP API (Stage 12)

A small, token-authenticated JSON API for external apps (e.g. WHMCS) to check
whether a subnet exists in Subnetr, read its description, and set its description.

It exists so other systems never touch Subnetr's database directly. The DB is
SQLite (`var/subnetr.db`) with no network listener, and direct writes would bypass
Subnetr's CIDR validation, overlap checks, and audit logging. The API keeps callers
on the correct side of all of that.

- **Base path:** `/api`
- **Format:** JSON request/response (`Content-Type: application/json; charset=utf-8`)
- **Auth:** `Authorization: Bearer <token>` (per-admin tokens, see below)
- **Transport:** HTTPS only in production — the bearer token is a credential.

---

## Endpoints

### `GET /api/subnets`

Existence check + read. Any **active** token may call this (read-only tokens
included). Look up **either** by exact CIDR **or** by network address (provide
exactly one of `cidr` / `addr`).

Query parameters:

| Param | Example | Notes |
| --- | --- | --- |
| `cidr` | `10.1.1.0/26` | Exact-block lookup. Must be a valid, **network-aligned** IPv4 CIDR. `10.1.1.5/26` is rejected (unaligned). |
| `addr` | `10.1.1.0` | Prefix-agnostic lookup by network address. Returns **every** subnet whose network address equals this (a base address may be shared across prefixes). |

#### By CIDR (`?cidr=`)

| Status | Body | Meaning |
| --- | --- | --- |
| `200` | `{"cidr","status","description"}` | Subnet exists. |
| `404` | `{"error":"No such subnet."}` | No subnet with that exact CIDR. |
| `422` | `{"error":"Invalid or unaligned CIDR."}` | `cidr` malformed/unaligned. |
| `401` | `{"error":"Unauthorized"}` | Missing/invalid/disabled token. |

```json
{ "cidr": "10.1.1.0/26", "status": "assigned", "description": "ipv6" }
```

> Existence is matched on the *exact* CIDR block, not containment.
> `10.1.1.0/26` and `10.1.1.0/24` are different subnets. A `404` means "that
> block isn't recorded", not "that address space is unused".

#### By address (`?addr=`)

| Status | Body | Meaning |
| --- | --- | --- |
| `200` | `{"addr","matches":[ {"cidr","status","description"}, … ]}` | Search result. `matches` may be empty. |
| `422` | `{"error":"Invalid IPv4 address."}` | `addr` is not a valid IPv4 address. |
| `401` | `{"error":"Unauthorized"}` | Missing/invalid/disabled token. |

`matches` is ordered **most-specific first** (largest prefix first). Use this to
turn a bare base address into a full CIDR; an empty list means no block starts at
that address. If `matches` has more than one entry, the address is shared by
several prefixes and the caller must choose (e.g. take `matches[0]`).

```json
{
  "addr": "10.1.1.0",
  "matches": [
    { "cidr": "10.1.1.0/26", "status": "assigned", "description": "ipv6" },
    { "cidr": "10.1.1.0/24", "status": "reserved", "description": "parent" }
  ]
}
```

If neither `cidr` nor `addr` is supplied → `422 {"error":"Provide a cidr or addr parameter."}`.

`status` is one of `available`, `assigned`, `reserved`.

---

### `POST /api/subnets/description`

Set a subnet's description. **Update-only**: a CIDR that doesn't already exist
returns `404` (the API never creates subnets). Requires a token with the
**write** scope.

Request body (`application/x-www-form-urlencoded`):

| Field | Required | Example | Notes |
| --- | --- | --- | --- |
| `cidr` | yes | `10.1.1.0/26` | Valid, aligned IPv4 CIDR. |
| `description` | yes | `cust-1234 prod` | Trimmed; max **100** characters. Empty string clears it. |

Responses:

| Status | Body | Meaning |
| --- | --- | --- |
| `200` | `{"cidr","description"}` | Updated (or unchanged — idempotent no-op also returns 200). |
| `404` | `{"error":"No such subnet."}` | CIDR not found. No upsert. |
| `422` | `{"error":"Invalid or unaligned CIDR."}` / `{"error":"Description must be ≤ 100 characters."}` | Bad input. |
| `403` | `{"error":"Token is read-only."}` | Token lacks write scope. |
| `401` | `{"error":"Unauthorized"}` | Missing/invalid/disabled token. |

`200` example:

```json
{ "cidr": "10.1.1.0/26", "description": "cust-1234 prod" }
```

Every successful change writes an `audit_log` row (`action = subnet.description`,
`summary = "API: set description"`) attributed to the token's owning admin, with
before/after values — visible at `/audit` in the UI alongside manual edits.

---

## Authentication & tokens

### Model

- Tokens are **per-admin**. A token acts as its owning admin for attribution
  (audit log `admin_id`, `subnets.modified_by`).
- Tokens are **read-only by default**. The `--write` scope additionally permits
  writing the subnet `description` field — the **only** writable field exposed.
- Only the **SHA-256 hash** of a token is stored (`api_tokens.token_hash`). The
  plaintext is shown once at creation and is unrecoverable afterward. Each token
  is 256 bits of random entropy (`bin2hex(random_bytes(32))` → 64 hex chars).
- A token is accepted only while **both** the token row (`is_active = 1`) and
  its admin (`admins.is_active = 1`) are active. Disabling either revokes it.
- `api_tokens.last_used_at` is stamped on every successful authentication.

### Schema (`migrations/004_stage12_api_tokens.sql`)

```sql
CREATE TABLE api_tokens (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id      INTEGER NOT NULL REFERENCES admins(id),
    token_hash    TEXT    NOT NULL UNIQUE,   -- hash('sha256', plaintext)
    label         TEXT    NOT NULL DEFAULT '',
    can_write     INTEGER NOT NULL DEFAULT 0 CHECK (can_write IN (0,1)),
    is_active     INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
    created_at    TEXT    NOT NULL,
    last_used_at  TEXT
);
```

### Issuing a token

```bash
# read-only token
php bin/create-api-token.php <admin-username> <label>

# read-write token (can set descriptions) — for WHMCS
php bin/create-api-token.php <admin-username> <label> --write
```

The script prints the plaintext once:

```
Created API token #1 for 'admin' (read-write).
Token (shown once — store it now):

    4b811a5af552c7e44549e52515c5a6d86ee6b37fb7b079c2096731fe6edebd34

Use it as:  Authorization: Bearer 4b811a5af...
```

Copy it straight into the consuming app's secret store. If lost, revoke and
re-issue — it cannot be recovered.

> On this host the DB is owned by `apache`, so run the CLI as that user:
> `sudo -u apache php bin/create-api-token.php ...`

### Revoking a token

There is no management UI yet (deferred). Revoke directly:

```sql
-- disable one token
UPDATE api_tokens SET is_active = 0 WHERE id = <id>;
-- or disabling the admin revokes all of that admin's tokens
UPDATE admins SET is_active = 0 WHERE username = '<username>';
```

To list tokens (hashes only — never plaintext):

```sql
SELECT id, admin_id, label, can_write, is_active, last_used_at FROM api_tokens;
```

---

## Setup / installation

1. **Apply the migration** (idempotent; tracked in `schema_migrations`):

   ```bash
   sudo -u apache php bin/migrate.php
   ```

2. **Mint a token** for the consuming app (see above).

3. **Confirm reachability** — the routes are registered in `app/routes.php`:

   ```php
   $router->get('/api/subnets',              [SubnetApiController::class, 'show']);
   $router->post('/api/subnets/description', [SubnetApiController::class, 'updateDescription']);
   ```

No config changes are required. The API shares the app's existing bootstrap,
DB connection, and audit log.

---

## Integration

### curl

```bash
TOKEN=...          # the plaintext from create-api-token.php
BASE=https://subnetr.example.com

# Does 10.1.1.0/26 exist? read its description
curl -s -H "Authorization: Bearer $TOKEN" \
  "$BASE/api/subnets?cidr=10.1.1.0/26"

# Resolve a bare base address to its CIDR(s) (most-specific first)
curl -s -H "Authorization: Bearer $TOKEN" \
  "$BASE/api/subnets?addr=10.1.1.0"

# Set the description (requires a --write token)
curl -s -X POST -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'cidr=10.1.1.0/26' \
  --data-urlencode 'description=cust-1234 prod' \
  "$BASE/api/subnets/description"
```

### Generic recipe (any language)

1. Store the token as a secret; send it as `Authorization: Bearer <token>`.
2. Always call over HTTPS.
3. To check existence: `GET /api/subnets?cidr=...`; treat `200` as exists,
   `404` as absent. Don't treat `404` as an error condition — it's a normal
   answer to "does this exist?".
4. To set a description: `POST /api/subnets/description` with form fields
   `cidr` and `description`. Handle `404` (subnet must be created in Subnetr first)
   and `422` (validation) explicitly.
5. Parse the JSON body for both success and error cases (`error` key on failure).

### WHMCS

WHMCS is PHP, so a provisioning/hook script can call the API with the bundled
HTTP client or curl. Sketch of a hook that syncs a service's label onto its
subnet description:

```php
<?php
// e.g. in a WHMCS hook or module function

define('SUBNETR_BASE',  'https://subnetr.example.com');
define('Subnetr_TOKEN', /* pull from WHMCS config/secret store */ '');

function subnetr_request(string $method, string $path, array $form = []): array
{
    $ch = curl_init(SUBNETR_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . Subnetr_TOKEN],
        CURLOPT_POSTFIELDS     => $form ? http_build_query($form) : null,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode((string) $body, true)];
}

// 0. If you only have a base address (e.g. WHMCS stores "10.1.1.0"), resolve it
//    to a full CIDR first. (Skip if your field already holds "10.1.1.0/26".)
$cidr = '10.1.1.0/26';
if (strpos($cidr, '/') === false) {
    $res = subnetr_request('GET', '/api/subnets?addr=' . rawurlencode($cidr));
    $matches = $res['json']['matches'] ?? [];
    if (count($matches) !== 1) {
        // none or ambiguous — surface it; don't guess
        return;
    }
    $cidr = $matches[0]['cidr'];
}

// 1. Does the subnet exist? read it
$res = subnetr_request('GET', '/api/subnets?cidr=' . rawurlencode($cidr));
if ($res['status'] === 404) {
    // not in Subnetr — create it in the Subnetr UI first, then retry
    return;
}

// 2. Set its description to the WHMCS service label
$res = subnetr_request('POST', '/api/subnets/description', [
    'cidr'        => $cidr,
    'description'  => 'WHMCS svc #' . $serviceId,
]);
if ($res['status'] !== 200) {
    logActivity('Subnetr sync failed: ' . ($res['json']['error'] ?? $res['status']));
}
```

Notes for any WHMCS integration:

- Use a token created with `--write`.
- Subnetr keys on a **network-aligned CIDR**. If you only have a base address, use
  `?addr=` to resolve it (and store the result back so you only resolve once).
- The subnet must already exist in Subnetr (the API will not create it).
- `description` is capped at 100 characters — truncate WHMCS-side if needed.
- Calls are idempotent: re-sending the same description returns `200` and writes
  no audit entry.

> This pattern works well as a small shared helper in your billing or
> provisioning system (e.g. a WHMCS server module) that calls the API whenever a
> subnet is allocated or its description changes. If your integration host runs
> an older PHP, adjust the snippet's syntax accordingly (the example uses `??`
> for brevity).

---

## Security model

- **Hashes only.** Plaintext tokens are never stored; a DB leak does not expose
  usable credentials.
- **Least privilege.** Reads need any active token; writes need `can_write = 1`.
  The write surface is a single field (`description`) — no status, CIDR, deletes,
  or subnet creation.
- **Attribution + audit.** Every write is logged to `audit_log` against the
  token's admin, with before/after values, indistinguishable in rigor from UI
  edits.
- **Revocation.** Flip `is_active` on the token or its admin.
- **No CSRF / no session.** Bearer auth carries no cookies, so CSRF doesn't
  apply; the API deliberately does not use the browser session flow.
- **HTTPS required.** The bearer token is sent on every request; only use TLS.

---

## Limits & future work

- **IPv4 only.** Matches the rest of Subnetr today (v6 schema columns are stubs).
- **Lookups are by exact CIDR or by network address** (`?addr=`), not by
  containment/overlap. `?addr=` matches blocks whose *network address* equals the
  value — it does not find the block that merely *contains* an arbitrary host IP.
- **Description is the only writable field**, by design.
- **No token-management UI** yet — issue/revoke via CLI and SQL. A future stage
  can add a `/api-tokens` admin page (list / create / revoke, with last-used).
- **No per-token rate limiting** beyond the web server's own limits.

---

## Reference

| Concern | Location |
| --- | --- |
| Routes | `app/routes.php` |
| Controller | `app/Controllers/Api/SubnetApiController.php` |
| Bearer auth / hashing | `app/ApiToken.php` |
| Token CLI | `bin/create-api-token.php` |
| Schema | `migrations/004_stage12_api_tokens.sql` |
| CIDR parsing/formatting | `app/IpMath.php` (`parseCidr`, `formatCidr`) |
| Audit | `app/AuditLog.php` (`subnet.description` action) |
