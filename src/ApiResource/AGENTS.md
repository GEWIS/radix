# API

Applies to `src/ApiResource/`, `src/State/`, `src/Serializer/Api/`, `src/Service/Api/` and `src/Controller/Api/`.

Everything under `^/api` is stateless, read with `Authorization: Bearer <token>`, and returns the same envelope:

```json
{"status": "success", "data": ..., "meta": {"page": 1, "itemsPerPage": 100, "totalItems": 4213, "totalPages": 43}}
{"status": "forbidden", "error": {"type": "...", "exception": "..."}}
```

- `meta` is present on every collection and nowhere else; `/api/docs.json` is the one path exempt, because an OpenAPI
  document has to stay one.
- **The envelope, status codes, wire names and version negotiation are a contract with other GEWIS applications.** A
  field name change changes someone else's input. `openapi.yaml` publishes the current version and
  `openapi/<version>.yaml` every other supported one; all of them are **generated**: run `make openapi` after touching
  a resource, never edit them by hand. `ApiDocumentationTest` fails on drift.

## Where things live

- `src/ApiResource/<Domain>/`: plain `final readonly` DTOs with `#[ApiResource]`; property declaration order is the JSON
  key order; the directory is excluded from the container.
- `src/State/<Domain>/`: providers that build them from the projection; `src/State/Api/` contains the shared plumbing
  (`EnvelopeProcessor`, `CollectionPagination`).
- `src/Serializer/Api/`: serializer contexts, including the permission-driven groups of the member payload.
- `src/Service/Api/`: the decorator that completes the generated document.
- `src/Controller/Api/ApiController` keeps the endpoints that are not resources: `/health`, the two function lists,
  the example error endpoint, and the catch-all that returns `error-router-no-match` for an unknown `/api` path. **That
  catch-all MUST stay the last method in the class.**
- Both the API and the website read the projection, never the register directly.

## Rules

- Every operation carries `security:` and `securityMessage:`; the attribute is an `ApiPermissions` wire value decided by
  `App\Security\Api\ApiPermissionVoter`.
- Every collection is paged (default 100, maximum 500), and a page without a deterministic `ORDER BY` is a bug. A
  collection provider that returns a plain array instead of a paginator silently drops `meta`.
- Nothing a request asks for is worth a 400: a page below 1 is clamped, one past the end is an empty page, and query
  parameters are read through `App\Util\Application\QueryValue`.
- A permission that names people is enforced twice: as the operation gate, and as a row filter for deleted members
  (`ApiPermissions::MembersDeleted`) applied in the query rather than to the page, or the totals stop matching.
- **Versioning.** Everything added when the API moved onto API Platform requires a contract version, declared as
  `Accept: application/vnd.gewis.gewisdb+json;version=5.10.0` or `X-Api-Version: 5.10.0` (the second exists because
  Swagger UI cannot send an `Accept` parameter). A contract version is the application release that changed the wire
  contract: the original contract is `5.0.0`, the organ-to-body rename is `5.10.0`, and the next wire change takes its
  application release number. The supported versions are `app.api.contract_versions`. Existing operations declare
  `extraProperties: [ApiVersion::SINCE => ApiVersion::INITIAL]`, a new operation uses `ApiVersion::CURRENT`, and a
  removed one adds `ApiVersion::UNTIL => '<next version>'`. A DTO property that appears in a later version or
  disappears in one carries `#[ApiVersionAvailability(since: ..., until: ...)]`; a property whose wire name differs in
  an older version carries `#[ApiVersionName('<old name>', until: ...)]` (with `path:` for a key in an inline array
  schema). A query parameter that is added, renamed, or removed is listed in the operation's
  `[ApiVersion::PARAMETERS => ['<name>' => [ApiVersion::SINCE/UNTIL => ...]]]` map. `App\State\Api\ApiVersionProvider`
  enforces both bounds after the permission check and before the read; `App\Serializer\Api\VersionedAttributes` filters
  normalized fields, `App\Serializer\Api\VersionedNameConverter` renames wire fields,
  `App\Service\Api\ApiVersionOpenApiFilter` filters each version's document, and provider code reads the parameter name
  that belongs to the resolved contract. The member endpoints that predate the versioned contract require no version;
  that list is `ApiOpenApiFactory::UNVERSIONED_PATHS` and it does not grow. They still apply the contract version when
  a consumer sends one.
- `GET /api/members/{lidnr}` returns **204 with no body** for a member that does not exist *or that the principal may not
  see*. It is the legacy contract, not an oversight, which is why `MemberProvider` returns a `Response`.
- Swagger UI is served on `/api-docs`, outside `^/api`, because a browser cannot send an `Authorization` header on the
  first navigation. It is public, since the OpenAPI documents are committed to a public repository.
