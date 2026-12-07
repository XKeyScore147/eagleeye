# Setup files

A setup file is a check's whole setup as one JSON file. You can make one by hand, ask Claude
to write it from an API's documentation and a sample response, or download one from an
existing check and copy it.

To import it, open the check in **API Builder** and click **Setup file**, then paste the JSON
or choose the file. **Download this setup** in the same dialog exports the current draft.

## Rules of the file

- Every section is optional. The sections in the file replace the draft's; the others stay
  as they are. The usual flow is:
  1. **Import cURL**, which sets up the request and moves its keys into a credential.
  2. **Test call**, so the builder has a real response.
  3. A setup file with `response_schema`, `outcome_rules` and `price_rupees`.
- **Secrets are never in the file.** Write them as `{{credential.name}}`. The value lives in
  the credential, which you edit under Credentials. If a header, query or body key that
  looks secret has a literal value, the import is refused.
- Customer input goes in as `{{input.key}}`, matching a form field's `key`. Write
  `{{meta.reference}}` for a unique id per request.
- Nothing changes if any part of the file is wrong. The dialog lists every problem.
- Importing only changes the draft. You still test and publish it.

## Sections

| Key | What it is |
| --- | --- |
| `price_rupees` | The price customers pay for one completed check, e.g. `5` or `12.50`. |
| `cost_rupees` | What the provider charges you per call. Used only for Profit & Loss; customers never see it. |
| `cost_basis` | When the provider bills you: `every_call` (default), `completed` (Found or Not found) or `found`. |
| `request_config` | `method` (GET/POST/PUT/PATCH), `url` (https), `headers`, `query`, `body_type` (json/form/none), `body`, `timeout_seconds`. |
| `form_schema` | `{ "fields": [ … ] }`: what the customer types (`key`, `label`, `type`, `required`, `pattern`, `max_length`, `transform`, `mask`, `maps_to`…). |
| `response_schema` | What the customer sees: `fields`, optional `repeatables` (tables) and `reference_path`. |
| `outcome_rules` | How a response becomes Found, Not found or Failed. |
| `consent` | `{ "required": true, "version": "1", "text": "…" }` |

### `response_schema.fields`

```json
{ "path": "$.data.pan_number", "label": "PAN", "section": "Identity",
  "format": "uppercase", "copyable": true }
```

Only `path` is required.
- `format`: text, uppercase, title, date, datetime, boolean, number, currency_rupees,
  currency_paise or list.

If the value is missing or empty in a response, the field is left out of that result.

### Tables (`repeatables`)

```json
{ "path": "$.data.accounts", "label": "Accounts", "max_rows": 50,
  "columns": [ { "path": "$.lender", "label": "Lender" },
               { "path": "$.balance", "label": "Balance", "format": "currency_rupees" } ] }
```

Column paths are relative to one row.

### `outcome_rules`

Rules are checked in order and the first that matches decides. A response that matches no
rule is **Failed and never charged**.

```json
[
  { "outcome": "verified", "match": "all", "conditions": [
      { "path": "$.status", "op": "equals", "value": true },
      { "path": "$.data.pan_number", "op": "exists" } ] },
  { "outcome": "no_match", "conditions": [
      { "path": "$.status", "op": "equals", "value": true },
      { "path": "$.data.pan_number", "op": "missing" } ] },
  { "outcome": "failed", "conditions": [ { "path": "$.status", "op": "falsy" } ] }
]
```

- `outcome`: `verified` (shown as Found), `no_match` (shown as Not found) or `failed`. Found and Not found are charged.
- `match`: `all` (the default) or `any`.
- `op`: equals, not_equals, in, not_in (with a list or "a, b"), exists, missing, truthy,
  falsy, contains or matches (a regular expression).
- Comparisons ignore case and type, so `true`, `"true"` and `"TRUE"` are equal, and so are
  `200` and `"200"`.

## Responses that change shape

Providers often answer in more than one shape. EagleEye handles these cases:

- **Alternative paths.** Separate paths with ` | ` and the first one present wins:
  `"$.data.pan_number | $.result.pan | $.pan"`. This works in fields, columns, rules and
  `reference_path`.
- **Different shapes for different outcomes.** Write one rule per shape, for example a
  Found rule for the success shape and a Not found rule for the "not found" shape. Fields
  that are missing in a response are simply not shown.
- **XML responses** are read as if they were JSON, so
  `<response><data><name>…` is `$.data.name`. Attributes are under `@attributes`.
- **JSON inside a string.** Some providers send `"data": "{\"name\":\"…\"}"`. This is
  unwrapped automatically, so `$.data.name` works.
- **Error pages** (HTML, empty bodies) and non-200 statuses are always Failed and never
  charged.

## Example: Mobile to PAN

```json
{
  "price_rupees": 5,
  "response_schema": {
    "fields": [
      { "path": "$.data.name", "label": "Name" },
      { "path": "$.data.pan_number", "label": "PAN", "format": "uppercase", "copyable": true }
    ]
  },
  "outcome_rules": [
    { "outcome": "verified", "conditions": [ { "path": "$.status", "op": "equals", "value": true }, { "path": "$.data.pan_number", "op": "exists" } ] },
    { "outcome": "no_match", "conditions": [ { "path": "$.status", "op": "equals", "value": true }, { "path": "$.data.pan_number", "op": "missing" } ] }
  ]
}
```
