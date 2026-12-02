# SymSvel API contract

The backend exposes two API areas: `/api` and `/apibo`.

| Area | Swagger UI | OpenAPI JSON |
| --- | --- | --- |
| API | `/api/doc` | `/api/doc.json` |
| Back office | `/apibo/doc` | `/apibo/doc.json` |

## Endpoint requirements

Every published endpoint must describe its HTTP method, path, authentication requirements, parameters, request body, success responses and error responses in OpenAPI. An undocumented endpoint is not considered finished.

The SymSvel core response envelope is:

- Successful response with a body: `{"data": ...}`
- Error: `{"error":{"code":"...","message":"..."}}`
- Validation error (HTTP 422): `{"error":{"code":"...","message":"...","violations":{"field":"reason"}}}`
- HTTP 204: no body

Implementations must use `SymSvel\Core\Http\ApiResponse` rather than inventing incompatible response envelopes. Document the precise shape of `data` for each operation, not just the envelope.

## CORS

`SYMSVEL_CORS_ALLOW_ORIGIN` is a regular expression for explicitly authorized browser origins. The committed development default allows localhost and 127.0.0.1 with optional ports; deployment environments must configure their actual origins. Do not use an unrestricted wildcard in production. CORS is configured for `/api` and `/apibo`, including preflight `OPTIONS` requests.

## Quality gates

Before merging API changes, verify that:

1. Both Swagger UIs and JSON documents load.
2. The documented request/response schemas match real endpoint behavior, including errors.
3. Preflight and ordinary cross-origin requests behave as expected for both allowed and disallowed origins.
4. Symfony container lint, automated tests and Composer lock validation pass.

## Routing architecture: adopted decision (2026-11-03)

SymSvel keeps **one Symfony Flex-managed route file per module**, installed from that module's recipe at `config/routes/<module>.yaml`. The recipe imports controller attributes from the module bundle. This is intentionally different from XCore's generated central `xcore_routing.yaml`.

Do **not** introduce an aggregate generated routing file or duplicate route imports. The reasons and consequences are recorded in [ADR 0003](adr/0003-routage-flex.md). The XCore comparison and selection criteria are recorded in [ADR 0004](adr/0004-selection-xcore.md).

When resuming module lifecycle work, explicitly crash-test that routes appear after `symsvel require` and disappear after `symsvel remove`, including Flex recipe cleanup. This remains a test requirement, **not an unresolved architectural decision**.

## Scope of the current API work

The HTTP functional tests check both OpenAPI JSON documents and CORS preflight handling for an allowed and a disallowed origin. They do not yet prove that a real business endpoint's documented schemas match its runtime responses, nor that Swagger UI assets render in a browser. Those checks must accompany the first concrete API endpoints and the interface integration work.

## Maintenance API (ADR 0013) / Maintenance API (ADR 0013)

FR : lorsque Settings a établi l’état fonctionnel, Core ajoute `maintenance: false` ou `maintenance: true` avant les champs existants de l’objet JSON. Les en-têtes `X-SymSvel-Maintenance` (true/false) et `X-SymSvel-Maintenance-Mode` (functional/technical lorsque actif) sont prioritaires pour le client. Le verrou technique natif renvoie HTTP 503 avec `maintenance: true`, `maintenance_mode: technical` et `error.code: maintenance`, avant Composer. Une requête métier bloquée par Settings reçoit 503 et le mode functional. Les exceptions BO restent contrôlées par Auth/ACL ; la sonde de santé reste 200 en mode fonctionnel, avec l’état exposé par Core. Les réponses sans objet JSON (204, fichiers, flux, listes, OpenAPI et HEAD) utilisent uniquement les en-têtes. Les objets Auth conservent leurs champs à plat. Ne pas déclarer un champ métier de premier niveau nommé maintenance. L’absence d’état confirmé, une erreur réseau ou un autre 503 n’établit pas à elle seule une maintenance. Les réponses portant cet état sont no-store. Ces lots restent à qualifier conjointement avec les trois interfaces et les CD.

EN: once Settings has established functional state, Core adds `maintenance: false` or `maintenance: true` before existing JSON object fields. Clients prioritize `X-SymSvel-Maintenance` (true/false) and `X-SymSvel-Maintenance-Mode` (functional/technical when active). The native technical gate returns HTTP 503 with `maintenance: true`, `maintenance_mode: technical` and `error.code: maintenance` before Composer. A business request blocked by Settings receives 503 in functional mode. BO recovery exceptions remain Auth/ACL-protected; health remains HTTP 200 in functional mode, with state projected by Core. Non-object responses (204, files, streams, lists, OpenAPI and HEAD) use headers only. Flat Auth fields remain flat. Do not define a top-level business field named maintenance. Missing confirmed state, network failures or unrelated 503 responses alone do not establish maintenance. State-bearing responses are no-store. Joint integration with the three clients and CD remains to be qualified.
