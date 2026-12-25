---
name: ddd-endpoint-specialist
description: "REST controllers, DTOs, routes, errors, OpenAPI in mgamadeus/ddd — CRUD per audience (Admin/Client/Public/Batch), request DTOs (path/query/body params, QueryOptions via DtoQueryOptions, file uploads via FileSetsDtoTrait, raw bodies via RawRequestBody), response DTOs (Excel, PDF, ZIP, image, file, HTML), GET caching via RequestCache (noCache), request logging via LogRequest, rate limits via Quota (429 as JSON), 503 with Retry-After, CORS allowlist (Common.Cors.allowedOrigins), Summary/Tag naming rules. How DTOs/entities become the OpenAPI, MCP tool and TypeScript SDK schemas, the @var T[] docblock rule (never array<T>), inert schema attributes (Enum, Length, ClassName), SharedRequestParameter, INVALID_ARGUMENT / 500 schema errors. Use when creating or changing endpoints, DTOs or controllers, taking raw upload bytes, a JSON body answers 400, answering 503 with Retry-After, a browser origin is blocked by CORS, returning file downloads, caching or logging a route, or debugging generated API/MCP/TS schemas."
metadata:
  author: mgamadeus
  version: "1.1.2"
  framework: mgamadeus/ddd
---

# DDD Endpoint Specialist

Controllers, DTOs, routing, error handling, and OpenAPI documentation within the DDD Core framework (`mgamadeus/ddd`).

## When to Use

- Creating or modifying REST API controllers
- Creating request/response DTOs
- Configuring route attributes and OpenAPI documentation
- Implementing CRUD endpoint patterns
- Understanding error handling and controller conventions
- Returning non-JSON responses (Excel, PDF, ZIP, image, file download, HTML, redirect)
- Debugging autodocumentation — how a class becomes the OpenAPI / MCP tool / TypeScript SDK schema

## Namespace

Framework: `DDD\Presentation\Base\Controller` -- base controllers and DTOs.
Application: `App\Presentation\Api\{Audience}\{Domain}\Controller` -- audience-specific endpoints.

## API Audiences

The framework provides the base layer. Consuming applications define audience-specific controllers:

| Audience | Path | Base Controller | Auth |
|----------|------|-----------------|------|
| **Admin** | `/api/admin/*` | `AdminController` | Full access (ROLE_ADMIN) |
| **Client** | `/api/client/*` | `ClientController` | JWT/Bearer |
| **Public** | `/api/public/*` | `PublicController` | None |
| **Batch** | `/api/batch/*` | `HttpController` (direct) | Varies |

### Framework Directory Structure

```
src/Presentation/
+-- Base/
|   +-- Controller/
|   |   +-- BaseController.php          # Foundation
|   |   +-- HttpController.php          # HTTP-aware (extend this)
|   |   +-- DocumentationController.php # OpenAPI docs
|   +-- Dtos/
|   |   +-- RequestDto.php              # Base request DTO
|   |   +-- RestResponseDto.php         # Base REST response DTO
|   |   +-- HtmlResponseDto.php, RedirectResponseDto.php, ExcelResponseDto.php,
|   |   +-- PDFResponseDto.php, ZipResponseDto.php, FileResponseDto.php, ImageResponseDto.php
|   +-- OpenApi/Attributes/            # Summary, Tag, Parameter, etc.
|   +-- Router/Routes/                 # Get, Post, Patch, Update, Delete, Route
```

---

## Controller Template

```php
<?php
declare(strict_types=1);

namespace App\Presentation\Api\{Audience}\{Domain}\Controller;

use App\Domain\{Domain}\Entities\{Resource}\{Resource};
use App\Domain\{Domain}\Entities\{Resource}\{ResourcePlural};
use App\Domain\{Domain}\Services\{ResourcePlural}Service;
use App\Presentation\Api\{Audience}\Base\{Audience}Controller;
use DDD\Presentation\Base\OpenApi\Attributes\{Summary, Tag};
use DDD\Presentation\Base\Router\Routes\{Delete, Get, Patch, Post, Route, Update};

#[Route('/path/to/resource')]
#[Tag(group: '{DomainName}', name: '{ResourceName}', description: '{ResourceName} operations')]
class {Resource}Controller extends {Audience}Controller
{
    // CRUD methods
}
```

### Route & OpenAPI Attributes

```php
// Class-level
#[Route('/domain/resources')]
#[Tag(group: 'Common', name: 'Resources', description: 'Resource related Endpoints')]

// Method-level HTTP verbs
#[Get('/list')]              // GET collection
#[Get('/{resourceId}')]      // GET single
#[Post('/create')]           // POST create
#[Patch('/{resourceId}')]    // PATCH partial update
#[Update]                    // binds PATCH + POST (NOT PUT — the PUT verb is a separate #[Put] attribute)
#[Delete('/{resourceId}')]   // DELETE

// Summary convention: EntityName + Action, max 7 words
// CRUD: 'Resources List', 'Resource Details', 'Resource Creation', 'Resource Update', 'Resource Deletion'
// Custom: 'SupportTicket Create AI Resolution'
#[Summary('Resource Details')]

// Tag name convention: MUST match the entity name, NOT an abbreviation
// WRONG: name: 'ChatAttachments' — RIGHT: name: 'ChatMessageAttachments'
// WRONG: name: 'Tickets' — RIGHT: name: 'SupportTickets'

// If an endpoint operates on a sub-entity (e.g. attachment delete within a messages controller),
// keep it under the parent controller's tag — do NOT add a method-level #[Tag] override,
// as this creates an empty group in the OpenAPI documentation.
// Instead, just use a descriptive Summary: 'ChatMessageAttachment Delete'

// Route with regex requirement
#[Get('/{accessCodeOrId}', requirements: ['accessCodeOrId' => '[^/]+'])]

// Logging (application-level)
#[LogRequest(logTemplate: LogRequest::LOG_TEMPLATE_LOG_ALL)]

// Request caching (GET endpoints)
use DDD\Presentation\Base\Router\RouteAttributes\RequestCache;
#[RequestCache(ttl: 300)]   // key varies by the signed-in account by default (a hit skips the controller's own access check);
                           // considerCurrentAuthAccountForCacheKey: false only when every account gets the same answer
// Bypass cache with ?noCache=true query parameter
```

### OpenAPI Documentation Attributes

Beyond `#[Summary]` and `#[Tag]`, the framework provides:

```php
use DDD\Presentation\Base\OpenApi\Attributes\{Info, SecurityScheme, Server, Ignore, Required, Enum};

// Controller class-level
#[Info(title: 'My API', version: '1.0')]
#[SecurityScheme(securityScheme: 'Bearer', type: 'http', scheme: 'bearer', bearerFormat: 'JWT')]
#[Server(url: 'https://api.example.com')]

// Method-level
#[Ignore]                    // Hide from OpenAPI docs entirely

// Property-level (on DTOs)
#[Required]                  // Mark as required in OpenAPI spec
#[Enum('ACTIVE', 'INACTIVE')]  // ⚠ NOT read by the OpenAPI documenter (no reader for #[Enum] in src/) — does not restrict the schema. Use a backed PHP enum type or #[Choice] for an enforced enum.
```

---

## CRUD Operations

> **Rules for all methods:**
> - Always set `$service->throwErrors = true;` before any service call — in a controller action only: one request is one unit of work, and the framework puts the flag back to its default between requests of a worker runtime and between Messenger messages. Anywhere else (services, handlers, commands that run several lookups) switch it with `enableThrowErrors()` / `restoreThrowErrors()` in `finally` (`ddd-service-specialist`)
> - Use pass-by-reference (`&$requestDto`) for DTOs with `DtoQueryOptionsTrait`
> - Services are auto-injected via Symfony DI
> - Every method MUST have complete PHPDoc: `@param`, `@return`, and `@throws`
> - `@throws` propagate from service methods — if the service throws `BadRequestException`, the controller method must declare it too
> - Standard `@throws` for methods calling service find/update/delete: `BadRequestException`, `InternalErrorException`, `InvalidArgumentException`, `ReflectionException`, plus `ORMException`/`OptimisticLockException` for update, plus `NonUniqueResultException` for delete
> - Controller class MUST have a class-level PHPDoc describing its purpose

### Class-Level PHPDoc

```php
/**
 * Admin resource management.
 * Handles CRUD operations for Resources.
 */
#[Route('/domain/resources')]
#[Tag(group: 'Domain', name: 'Resources', description: 'Resource operations')]
#[LogRequest(logTemplate: LogRequest::LOG_TEMPLATE_LOG_400_500)]
class AdminResourcesController extends AdminController
```

### List (GET /list)

```php
/**
 * @param ResourcesGetRequestDto $requestDto
 * @param ResourcesService $resourcesService
 * @return ResourcesGetResponseDto
 * @throws BadRequestException
 * @throws InternalErrorException
 * @throws InvalidArgumentException
 * @throws ReflectionException
 */
#[Get('/list')]
#[Summary('Resources List')]
public function list(
    ResourcesGetRequestDto &$requestDto,
    ResourcesService $resourcesService
): ResourcesGetResponseDto {
    ResourcePlural::getDefaultQueryOptions()->setQueryOptionsFromRequestDto($requestDto);
    $resourcesService->throwErrors = true;

    $responseDto = new ResourcesGetResponseDto();
    $responseDto->resources = $resourcesService->findAll();
    $responseDto->resources->expand();
    return $responseDto;
}
```

### Get (GET /{id})

```php
#[Get('/{resourceId}')]
#[Summary('Resource Details')]
public function get(
    ResourceGetRequestDto &$requestDto,
    ResourcesService $resourcesService
): ResourceGetResponseDto {
    $resourcesService->throwErrors = true;
    Resource::getDefaultQueryOptions()->setQueryOptionsFromRequestDto($requestDto);

    $resource = $resourcesService->find($requestDto->resourceId);
    $resource->expand();

    $responseDto = new ResourceGetResponseDto();
    $responseDto->resource = $resource;
    return $responseDto;
}
```

### Create (POST /create)

```php
#[Post('/create')]
#[Summary('Resource Creation')]
public function create(
    ResourceCreateRequestDto &$requestDto,
    ResourcesService $resourcesService
): ResourceGetResponseDto {
    $resourcesService->throwErrors = true;

    $responseDto = new ResourceGetResponseDto();
    $responseDto->resource = $resourcesService->create($requestDto->resource);
    return $responseDto;
}
```

### Update (`#[Update]` = PATCH + POST -- upsert pattern)

```php
#[Update]
#[Summary('Resource Update')]
public function update(
    ResourceUpdateRequestDto $requestDto,
    ResourcesService $resourcesService
): ResourceGetResponseDto {
    $resourcesService->throwErrors = true;

    $resourceSent = $requestDto->resource;
    if (isset($resourceSent->id) && $resource = $resourcesService->find($resourceSent->id)) {
        $resource->overwritePropertiesFromOtherObject($resourceSent);
    } else {
        $resource = $resourceSent;
    }

    $responseDto = new ResourceGetResponseDto();
    $responseDto->resource = $resourcesService->update($resource);
    return $responseDto;
}
```

### Delete (DELETE /{id})

```php
#[Delete('/{resourceId}')]
#[Summary('Resource Deletion')]
public function delete(
    ResourceGetRequestDto $requestDto,
    ResourcesService $resourcesService
): DeleteResponseDto {
    $resourcesService->throwErrors = true;

    $resource = $resourcesService->find($requestDto->resourceId);
    $resource->delete();
    return new DeleteResponseDto();
}
```

---

## DTO Patterns

### Path Parameter Request (with QueryOptions)

```php
use DDD\Presentation\Base\QueryOptions\{DtoQueryOptions, DtoQueryOptionsTrait};

#[DtoQueryOptions(baseEntity: Resource::class)]
class ResourceGetRequestDto extends RequestDto
{
    use DtoQueryOptionsTrait;

    /** @var int|string The Resource ID */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int|string $resourceId;
}
```

> Single-entity GET DTOs MUST include `#[DtoQueryOptions]` + `DtoQueryOptionsTrait` for `$select`/`$expand` support.
> Use `&$requestDto` (pass-by-reference) in the controller signature.
> The referenced entity class MUST have `use QueryOptionsTrait;` (see `ddd-query-options-specialist`).

A placeholder of the route that no request DTO of the action declares (the controller's class route
`#[Route('/locations/{locationId}')]` above a package's controller trait whose DTOs do not know `locationId`) is still
documented as a required path parameter (`PathParameter::forUndeclaredRoutePathVariable()`): an integer when its
requirement is digits only (`\d+`, `[0-9]+`, the default `\d*` the framework's `Route` attribute gives a `{…Id}` placeholder, `[1-9][0-9]*`),
else a string with the requirement as `pattern` `^(?:…)$` (none for the default `[^/]++`). Where such a placeholder is
added, the path parameters follow the order of the route template (a generated client takes them as the path reads);
an action whose DTOs declare every path variable keeps its order. No doc-only `#[Before]` method is needed. A documented DTO parameter of the same name (path or query) wins; a
route default (`{page}` with `page: 1`) is not documented, the parameter stays required (OpenAPI path parameters always are).

### QueryOptions Request (for list endpoints)

```php
#[DtoQueryOptions(baseEntity: ResourcePlural::class)]
class ResourcesGetRequestDto extends RequestDto
{
    use DtoQueryOptionsTrait;
}
```

### Body Payload Request

```php
class ResourceUpdateRequestDto extends RequestDto
{
    /** @var Resource The Resource to create or update */
    #[Parameter(in: Parameter::BODY, required: true)]
    public Resource $resource;
}
```

Only a JSON object body sets properties; any other JSON value answers 400 on a DTO with a `Parameter::BODY`
property (rules in "Body shapes of a JSON route" under [Streamed downloads and uploads](#streamed-downloads-and-uploads-object-store-behind-the-backend);
the protected static `RequestDto::findBodyObject()` is the hook a subclass overrides to accept another shape). A route
whose body is a file, audio or an image puts `#[RawRequestBody]` on its DTO so the body is never decoded.

Every string of a JSON body is sanitized on hydration (`Datafilter::sanitizeInput()`: HTMLPurifier, then
`html_entity_decode`), nested objects and arrays included. A string that must stay byte-exact — a prompt to a coding
tool ("write a <div> component"), a raw frame whose model name is `<synthetic>` — is marked `#[KeepRawInput]`
(`DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput`; on the property, on a property of a nested value
object or array element, or on a class; `ddd-serializer-specialist`). It acts on the JSON body only: query, path,
header, cookie and form parameters are always sanitized, so an exact value is sent in the body. Such a value is
foreign text: it is escaped at output and never printed raw as HTML (`Datafilter::sanitizeHtml()` when printed as
HTML).

### Translatable values in a request body

A plain text sent for a `#[Translatable]` property (`{"resource": {"name": "Bread"}}`) is stored under the language,
country and writing style that are CURRENT when the entity is written — what the application set for the request
(usually the account's language), not the language the client was editing. An admin whose account is German who edits
the English name with a plain value overwrites the German translation. A client that edits a language other than the
current one does one of:

| Client sends | Stored as |
|---|---|
| plain value, no header | `<current language>:<current country>:<current style>` (unchanged behaviour) |
| plain value + header `Content-Language: en` | `en::<current style>`; the current language's translation is untouched |
| plain value + header `Content-Language: en-US` | `en:us:<current style>` |
| the map: `"translationInfos": {"translationsStore": {"name": {"en::FORMAL": "Bread"}}}` | each key as sent (merged into the stored translations) |
| the map + a plain value that repeats one of its texts | the map only; the plain value is not added under the current language |
| the map + a plain value that differs from all of its texts | the map, and the plain value under the current language (an edited echo of a read entity) |

- `Content-Language` holds ONE tag: a two-letter language with an optional two-letter region (`en`, `en-US`,
  `en_US`). A list (`de-DE, en`) or any other form answers 400. Without the header nothing changes.
- The header applies to every plain Translatable value of the body (`RequestDto::setPropertiesFromRequest()` →
  `Translatable::enableInputContentLanguage()` / `restoreInputContentLanguage()` → `TranslatableTrait::applyInputContentLanguageToTranslatableProperties()`).
  A body that edits several languages at once sends the map.
- The update pattern (load, `overwritePropertiesFromOtherObject()`, `update()`) keeps the other languages: the column
  is merged, and the loaded entity's current-language text is not overwritten.
- A controller whose writes must take a property's text from the map alone whenever the body carries keys for it
  puts the write in the scope: `$before = Translatable::enableStoreOnlyWrites(); try { $resourcesService->update($resource); }
  finally { Translatable::restoreStoreOnlyWrites($before); }` (nestable; `withStoreOnlyWrites(callable)` is the closure form) — the plain
  value of such a property is then ignored even when it differs (`ddd-entity-specialist` → "Translation keys in the
  store win over the plain value of the same save").
- A loaded entity's fallback text is never written back under the current language (`ddd-entity-specialist` →
  "Translatable Storage & Configuration").

### Response DTOs

An action may return one of several response DTOs (`FooGetResponseDto|RedirectResponseDto`): the document lists each
class under its status (200, a redirect's 302), and several classes of one status as `oneOf` of their schemas per
media type (`Path::getResponseDtoClassNamesOfMethod()`, `PathResponse::withAlternative()`); classes of one status but
different media types (a JSON DTO and a `FileResponseDto`) sit side by side in that status's content, and their class
descriptions are joined. `null` and other built-in types in the union are left out; an intersection type yields no
class and fails as "No ResponseDto defined". Before 3.57.1 a union return type broke the whole audience's document
(500). The MCP tool documenter of the agents package still refuses a union return type ("MCP Tool does not support
Union Types as output"): an action that is also an MCP tool keeps one return class. A request DTO is read only from a
parameter of one class (`Path::getClassNameOfParameter()`); an untyped, built-in or union-typed parameter is skipped,
not fatal.

> **CRITICAL:** Response DTOs MUST extend `RestResponseDto`. (There is no `ResponseDto` class — `RestResponseDto` is the base.)

```php
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

class ResourceGetResponseDto extends RestResponseDto
{
    /** @var Resource The requested Resource */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public Resource $resource;
}

class ResourcesGetResponseDto extends RestResponseDto
{
    /** @var ResourcePlural A ResourcePlural EntitySet */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public ResourcePlural $resources;
}
```

**Rules:**
- Entity properties are **non-nullable** and have **no default value**
- Always include `#[Parameter(in: Parameter::RESPONSE, required: true)]`
- Always include PHPDoc `@var` type annotation
- **Typed arrays: use the BRACKET form `@var T[]` (`@var string[]`, `@var Foo[]`) — NEVER the generic `@var array<T>`.** The autodocumenter reads an array's element type from the `@var` docblock; `array<T>` mis-generates the schema (`items.type: array` + the `<T>` leaks into the description) → a hard Gemini/Google-AI-Studio **400 INVALID_ARGUMENT** on any MCP-exposed DTO. Maps (`array<K,V>`) aren't supported either — model them as a typed VO/Entity. See "How DTOs & Entities Become the API Schema" below for the full mechanism.

---

## Specialized Response DTOs

Beyond `RestResponseDto` (JSON), the framework provides response types for different content:

| DTO Class | Content Type | Use Case |
|-----------|-------------|----------|
| `RestResponseDto` | `application/json` | Standard REST API responses |
| `ExcelResponseDto` | `.xlsx` | Excel file downloads (`ExcelResponseDto::fromExcelDocument($doc)`) |
| `PDFResponseDto` | `application/pdf` | PDF downloads (`PDFResponseDto::fromPDFDocument($doc)`) |
| `ImageResponseDto` | `image/jpeg` (configurable) | Image serving with long-term cache |
| `ZipResponseDto` | `application/zip` | ZIP archive downloads |
| `FileResponseDto` | Any MIME type | Generic file downloads |
| `HtmlResponseDto` | `text/html` | HTML page rendering |
| `RedirectResponseDto` | 302 redirect | HTTP redirects |
| `ObjectStorageStreamResponseDto` | the server's type, foreign-bytes headers | An object of a store streamed through the backend (Range/206/416, ETag/304) |

```php
// Excel export example
public function export(ResourcesService $resourcesService): ExcelResponseDto
{
    $resources = $resourcesService->findAll();
    $excelDocument = $resourcesService->exportToExcel($resources);
    return ExcelResponseDto::fromExcelDocument($excelDocument);
}
```

For file uploads in request DTOs, use `FileSetsDtoTrait` with `#[Parameter(in: Parameter::FILES)]`.

A request DTO with a `Parameter::FILES` property accepts `multipart/form-data` on the same route as its JSON body: the
client sends the JSON envelope in the form field `body` and the files as parts; every `FILES` property receives the
flat list of all uploaded files (`UploadedFile[]`), whatever the parts are named. The OpenAPI document describes each
`FILES` property as `type: array, items: { type: string, format: binary }` in the operation's `multipart/form-data`
content — the upload class itself is no schema of the API. The `@mgamadeus/ddd-web` generator turns it into a
`multipartFiles` argument of the endpoint.

### Streamed downloads and uploads (object store behind the backend)

**Download:** `ObjectStorageStreamResponseDto::fromObjectStorage($streamingObjectStorage, $key, $request, $serverContentType,
$fileName, $inlineWanted, ?$vettedInlineContentType, ?$objectStorageObject, $cacheMaxAgeSeconds)` — a Symfony
`StreamedResponse` that reads the object chunk by chunk (`StreamingObjectStorage::readObjectChunks()`, a ranged GET on
the store for a `Range`), never the whole object. 206 for one range (`bytes=a-b`, `a-`, `-n`), 416 with
`Content-Range: bytes */<size>` beyond the end, 200 for several ranges or a stale `If-Range`, 304 for a matching
`If-None-Match`, headers only for HEAD; `Content-Length`, `Accept-Ranges`, `ETag`, `Cache-Control: private`,
`X-Accel-Buffering: no`; type, disposition, `nosniff` and sandbox CSP as `UntrustedContentHeaders` (inline: raster
allow-list, or the caller's vetted type such as a PDF — no CSP on a PDF). PHP output buffers are closed before the
first chunk (not under the CLI SAPI, where a test client reads through its buffer), each chunk is flushed, a client
that left stops the read. Missing object → `NotFoundException`.

**Upload:** send the bytes as `Content-Type: application/octet-stream` — `RequestDto` leaves such a body unread
(`RequestDto::RAW_BODY_CONTENT_TYPES`) — and stream it: `$stream = $request->getContent(true)` (`php://input`,
seekable under PHP-FPM; otherwise copy it once into `php://temp`), then `putObjectFromStream()` or, per part,
`uploadPartFromStream()`. Never `$request->getContent()` (a string copy of the body), never one part twice in memory.
**The DTO of such a route carries `#[RawRequestBody]`** (`DDD\Presentation\Base\Dtos\Attributes\RawRequestBody`,
inherited, `RequestDto::hasRawRequestBody()`): the body is then never read as JSON whatever `Content-Type` arrives —
a client that forgets `application/octet-stream` (or sends `text/plain`, `application/json`) would otherwise have its
file decoded, and a file whose JSON keys name DTO properties would set them (body values are applied after path,
query and header values and override them).

**Body shapes of a JSON route:** only a JSON object sets properties. `[]`, `null` and an empty body are an empty body;
any other JSON value (number, string, boolean, non-empty list) answers 400 "The request body must be a JSON object"
when the DTO declares a `Parameter::BODY` property (`RequestDto::hasBodyParameters()`) and is ignored otherwise.

**Host requirements** (nginx → PHP-FPM; equivalent settings elsewhere):
- downloads: `X-Accel-Buffering: no` (sent by the DTO) or `fastcgi_buffering off;` on the route; no gzip of the
  route's types; `output_buffering` and `zlib.output_compression` may stay on (the DTO closes the buffers);
- uploads: one request carries one part. `client_max_body_size`, `post_max_size`, and PHP's `memory_limit` stay
  above the part size; nginx buffers the body to a temp file first (`fastcgi_request_buffering on`, the default) and
  `client_body_timeout` cuts a client that sends nothing for that long — the client retries the part;
  `fastcgi_read_timeout` starts after the body is buffered and must cover the store's upload of one part;
- a reverse proxy in front (Traefik, a load balancer): its read timeout covers one part's request, no buffering
  middleware on download routes.

---

## How DTOs & Entities Become the API Schema (Autodocumentation)

You do **not** hand-write OpenAPI/JSON-Schema — it is generated by reflecting your classes. `Document::buildDocumentation()` walks every route; for each request/response body it builds a `Schema`; `Schema::buildSchema()` emits one **`SchemaProperty`** per *public* property; and `SchemaProperty` maps that property's **PHP type + its `@var` docblock + its attributes** to a schema fragment, recursing into nested classes via `Components::addSchemaForClass()` (→ a `$ref`). The MCP tool-schema documenter and TypeScript SDK emitters consume the same reflected properties + docblocks, so the rules below govern every generated surface, not just OpenAPI.

> **Entities, entity-DTOs and request/response DTOs are documented by the SAME code path** — `Schema::buildSchema()` reflects whatever class it is handed (its own comment: *"we document entities, entityDtos and request / response DTO classes in the same way"*). So every rule here applies equally to a DTO property **and** to an entity property a response embeds. The entity-author view of the same rules is in `ddd-entity-specialist` → "Entity Properties Feed the API Schema".

### Type → schema mapping (`SchemaProperty`)

| PHP property | Emitted schema |
|---|---|
| `int` / `string` / `bool` / `float` | `{type: integer/string/boolean/number}` (+ `default` if the property has one) |
| `?T` / `T\|null` | the `T` schema + `nullable: true` |
| `T1\|T2` (union) | `oneOf: […]` |
| `DateTime` / `Date` | `{type: string, format: date-time \| date}` (NEVER native `\DateTime`) |
| a backed/pure `enum` | `{type, enum: […]}` + per-case descriptions |
| a nested Entity / VO / EntitySet class | `{$ref: …}` and that class is recursively documented |
| a REQUIRED `?SomeObject` without `#[NotNull]` (`#[Required]` or a required `#[Parameter]`) | `{allOf: [{$ref: …}], nullable: true, description}` — OpenAPI 3.0 ignores siblings of a `$ref`, so only the `allOf` wrapper lets clients accept a real `null` (`SchemaProperty::$allOf`, set by `SchemaProperty::isRequiredAndMayBeNull()`). A required request parameter (`#[Parameter(in: Parameter::BODY, required: true)]`) keeps the plain `$ref`: `RequestDto` refuses a `null` for it as missing (400); only `#[Required]` without a required `#[Parameter]` takes a `null` in a request. A class exposed as an object (`#[ExposePropertyInsteadOfClass]`) is wrapped the same way. An optional `?SomeObject`, one with `#[NotNull]` and a non-nullable one keep the plain `$ref` (its `nullable` sibling is ignored by clients); union types and array items are unchanged |
| `array` (a list) | `{type: array, items: …}` — **the element type comes from the `@var` docblock (see below)** |
| `array` with `@var (float\|null)[]` | `items: {type: number, nullable: true}` — null entries are kept on output and accepted on input |
| `mixed` | no `type` (unconstrained); on input any JSON value, an object hydrated as an associative array (`ddd-serializer-specialist`) |
| `object` | *intended* rejection, but currently EMITTED as `{type: object}` — a `SchemaProperty` defect (the `object` guard in the builtin-type branch of the `SchemaProperty` constructor, see note under the attribute table); prefer a typed class or `array` regardless |
| (no type declared) | **rejected** — every documented property MUST be typed |

### ⚠️ Array element typing — `@var T[]`, NEVER `@var array<T>` (load-bearing)

A list property's PHP type is just `array`; it carries no element type. The documenter recovers it from the **docblock** via `ReflectionArrayType::getArrayType()` / `ReflectionDocComment::getPropertyTypes()`, whose type-token regex char-class (`[0-9a-zA-Z|_{}\\[]]`) contains **no `<` or `>`** — so it understands the **bracket form `T[]`** but NOT the generic form `array<T>` (which captures only `array` and leaks the `<T>` into the description):

```php
/** @var string[] Keyword names to save */    // ✅ → items: {type: string},  description: "Keyword names to save"
public array $keywords;

/** @var array<string> Keyword names to save */  // ❌ element type resolves to `array`, and "<string>" LEAKS into
public array $keywords;                           //    the description → items: {type: array} (no leaf type) →
                                                  //    Google AI Studio rejects the tool with 400 INVALID_ARGUMENT
```

Always use `T[]`. A list of objects → `/** @var SomeClass[] */` → `items: {$ref: …}` (and `SomeClass` is documented). An unspecified `array[]` element degrades to a generic `items: {}` — avoid it. (When a `string[]` is even the right shape vs. a `ValueObject`/`ObjectSet`, see AGENTS.md "Arrays Are Not a Substitute for ValueObjects".)

### Description & examples

The property **description** is the `@var` docblock text *after* the type token — so `@var string[] Keyword names` → description `Keyword names`; a malformed `@var array<string> …` leaks the unparsed `<string>` into the description. `@example` lines become OpenAPI `examples`. Inline `{@see Foo::bar()}` / `{@link Foo}` in a description (property, enum case, controller method) render as
`` `bar` `` / `` `Foo` ``; a `{@link https://…}` stays the URL — reference freely, the generated text stays readable.

### Attribute effects on the documented property

| Attribute | Effect |
|---|---|
| `#[Required]` / `#[NotNull]` / `#[Parameter(required: true)]` | adds the property to the schema's `required` list |
| `#[Choice(choices: […])]` | `enum: […]` + an "Allowed Values" block from the class's constant descriptions |
| `#[Enum('A','B')]` | ⚠ NOT read by the documenter — no effect on the schema (use a backed enum or `#[Choice]`) |
| `#[Length(min, max)]` | *intended* `minLength` / `maxLength`, but currently **inert** (see note) |
| `#[ClassName]` | *intended* `objectType` single-value `enum` + required, but currently **inert** (see note) |
| `#[Ignore]` | property omitted from the schema entirely |
| `#[Parameter(in: PATH/QUERY/BODY/RESPONSE/FILES)]` | which surface the property documents; a request-DTO body schema skips PATH/QUERY props (RESPONSE documents all). Since v2.64.1 a property declared `in: RESPONSE` is documented in EVERY scope — see the component-scope note below |
| `#[OverwritePropertyName('x')]` | renames the output key (see `ddd-serializer-specialist`) |
| `#[ExposePropertyInsteadOfClass('x')]` (on the property's CLASS) | the property is documented with the schema of the class' property `x` (e.g. `type: array, items: number`) instead of a `$ref` — as the serializer emits it |

> **One schema component per class, and its scope is whoever registered it FIRST.** `Components::addSchemaForClass()`
> keys the component by class name alone and returns early if it already exists; a class reached as a NESTED property
> is registered with the default `BODY` scope (the `Components::addSchemaForClass()` calls of the `SchemaProperty` constructor, for array items and for object properties), while the response path registers with
> `RESPONSE`. Whichever runs first decides the component's scope for the whole document. That is why, up to v2.64.0, a
> `#[Parameter(in: Parameter::RESPONSE)]` property could vanish from the documentation entirely — annotating a field as
> a response field made it disappear, the opposite of the intent, and the generated TS SDK lost it with no error.
> v2.64.1 exempts `in: RESPONSE` properties from the scope filter so the outcome no longer depends on registration
> order. The one-component-per-class design itself is unchanged: a class used in both directions still yields ONE
> schema, so do not expect per-scope shapes from it.

> **Known `SchemaProperty` defect:** the `#[Length]`, `#[ClassName]` and `object`-rejection blocks are gated on `$this->type` (the guards at the top of the builtin-type branch of the `SchemaProperty` constructor), which is still `null` at that point — it is only assigned further down (`$this->type = $this->typeNameAllocation[…]`), AFTER the guards. So those three do nothing today. The proper fix is to move that type assignment above the guards (a code change, flagged for the framework owner); until then, do not rely on `#[Length]`/`#[ClassName]` to shape the schema.

### Path parameters

A request DTO property with `#[Parameter(in: PATH)]` is a path parameter only on routes whose path holds it (skipped
elsewhere); a route placeholder no DTO declares is added from the route (`PathParameter::forUndeclaredRoutePathVariable()`,
`PathParameterSchema::forRouteRequirement()`); where one is added, the path parameters follow the route template
(`Path::orderPathParametersByRouteTemplate()`), see "Path Parameter Request" above.

### Generic boilerplate is emitted ONCE per surface, not per parameter

To keep agent/MCP tool schemas small, the endpoint-independent grammar is factored into one `info.description` block instead of repeated on every parameter:
- **QueryOptions grammar** (`filters`/`orderBy`/`expand`/`select` syntax) → `QueryOptionsSyntax::getSyntaxDocumentation()` once; each param keeps only its endpoint-specific allowed-property list. See `ddd-query-options-specialist`. A surface that shows only some families passes a `QueryOptionsSyntaxScope` (families shown, `showsFulltext`, `showsDottedPaths`; `forEverything()`, `mergedWith()`, `covers()`): the block then leaves out the hidden families, the `ft`/`fb` operators and score ordering, and dot-notation (the agent's system context does this per loaded tool set).
- **Shared request params** (`outputFormat`/`noCache`/`skip`/`top`/`skiptoken`) → mark with `#[SharedRequestParameter]`; the full doc is emitted once via `SharedRequestParametersSyntax`, the per-param description shrinks to a pointer.
- **Narrow which QueryOptions families a DTO advertises** with `#[DtoQueryOptions(expose: [DtoQueryOptions::FILTERS, …])]` — documentation-only (properties stay hydrated/validated/writable). ONLY narrow a family the repo genuinely does not apply: realistic for **Argus-backed** reads, **never** a DB-backed read (Doctrine always applies select/expand/orderBy).

### A derived domain class is documented as the application's class

When an application derives a framework or module entity, value object or set at the same path
(`App\…\Foo extends DDD\…\Foo`) or aliases it in the container, the objects at runtime are built of the
application's class. Since v3.30.0 the documenter documents that class wherever the module's class is named
(`Components::getDocumentedClassWithNamespace()`): the schema is called `App.….Foo` and carries the properties the
application's class adds. A DTO is documented as it is. Consequence for a generated SDK: the models of derived classes
move from `DDD/…` to `App/…` at the next generation.

### Schema generation ≠ runtime serialization

This is about the **schema** (the API contract). The response **bytes** are produced by a separate path — `SerializerTrait` (`toObject`/`toJSON`) with its own rules (hiding, TOON, aliases). Consequence: a property hidden via `#[HideProperty]` still appears in the **schema** unless it is also `#[Ignore]`-d (hidden from output, but documented). See `ddd-serializer-specialist`.

---

## Error Handling

### Exception Classes

```php
use DDD\Infrastructure\Exceptions\BadRequestException;        // 400
use DDD\Infrastructure\Exceptions\UnauthorizedException;      // 401
use DDD\Infrastructure\Exceptions\ForbiddenException;          // 403
use DDD\Infrastructure\Exceptions\NotFoundException;           // 404
use DDD\Infrastructure\Exceptions\MethodNotAllowedException;   // 405
use DDD\Infrastructure\Exceptions\ConflictException;           // 409
use DDD\Infrastructure\Exceptions\GoneException;               // 410
use DDD\Infrastructure\Exceptions\InternalErrorException;      // 500
use DDD\Infrastructure\Exceptions\BadGatewayException;         // 502
use DDD\Infrastructure\Exceptions\ServiceUnavailableException; // 503, optional Retry-After
```

**Message texts of 4xx exceptions:** a client translates the message of a `BadRequestException`, `NotFoundException`
and the other 4xx exceptions by its English text, which an application stores as a translation key. Write it as one
sentence of at most 255 characters with no markup (`PATH`, `ID` or a `%s` value instead of `<path>`, `<id>`); detail
that makes it longer goes into a `%s` value. A package lists these texts in `i18n/server-messages.json`, and
`ddd-server-messages build --check` refuses a longer text or one with markup (README › "Server messages of packages
(text export)").

**Incident id of a 5xx answer:** the answer of a DDD exception of 500 or above carries `incidentId`, the `event.id` of
the error's issues-log line (`IssuesLogService::findEventIdOfLoggedThrowable()`, set by `ExceptionListener` from
`ExceptionListener::MINIMUM_STATUS_WITH_INCIDENT_ID` on, `Exception::$incidentId`): `{"error":"…","incidentId":"0f8f…"}`.
A failing upstream is a `BadGatewayException` (502), never an own 502 response, so it gets the id and the issues line.
No id when the error was not logged (`Common.Issues.captureEnabled` off, an own logging past `logThrowable()`, only
`markLogged()`); 4xx answers carry none, and a non-DDD throwable keeps Symfony's own error response. A null id is left
out of the body; the generated OpenAPI schema of an error response reflects the exception class, so it lists
`incidentId` as an optional field there (4xx included). Show the id to the user ("quote this id when reporting"); the
log backend finds the line by `event.id` (`ddd-issues-log-specialist`).

**Response headers of an exception:** an exception that implements `ExceptionWithResponseHeadersInterface`
(`getResponseHeaders()`: header values by name) gets those headers on its JSON error response from `ExceptionListener`;
the body and the status stay as for any DDD exception. `ServiceUnavailableException` uses it for `Retry-After`:

```php
throw new ServiceUnavailableException('Database unavailable', retryAfterSeconds: 30);   // 503, Retry-After: 30
throw (new ServiceUnavailableException('Maintenance'))->setRetryAfterSeconds(120);
```

Without a retry-after no header is sent. The seconds are not part of the body (`getRetryAfterSeconds()`); a negative
value throws `InvalidArgumentException`. A package's own 503 exception (a subclass of `Exception` with `$defaultCode`
503) keeps working; it gains the header by implementing the interface or by extending `ServiceUnavailableException`.
The issues capture logs a 503 like every status of 500 and above (CRITICAL). `CorsListener` exposes `Retry-After`
to cross-origin browser clients (`Access-Control-Expose-Headers`, `CorsListener::EXPOSED_RESPONSE_HEADERS`), so a
web client reads the delay of a 503 and of a 429.

### CORS: which browser origins may read the API

`CorsListener` sets the CORS headers of every response and answers every preflight (`OPTIONS`). The origins come from
the setting `Common.Cors.allowedOrigins` (`CorsListener::SETTING_ALLOWED_ORIGINS`, `config/app/Common/Cors.php`, per
stage in `config/app/@stages/<APP_STAGE>/Common/Cors.php`; never env):

```php
// config/app/Common/Cors.php of the application
return [
    'allowedOrigins' => ['https://app.example.com', 'https://*.example.com', 'http://localhost:5173'],
    'allowCredentials' => true,   // false: no Access-Control-Allow-Credentials (no cookies cross-origin)
];
```

| Situation | Answer |
|---|---|
| origin on the list (exact, case-insensitive, trailing slash ignored) | `Access-Control-Allow-Origin: <origin>`, `Access-Control-Allow-Credentials: true` (unless `Common.Cors.allowCredentials` is false, `CorsListener::SETTING_ALLOW_CREDENTIALS`, `CorsListener::isCredentialsAllowed()`), methods (`CorsListener::ALLOWED_METHODS`), the requested headers, `CorsListener::EXPOSED_RESPONSE_HEADERS` |
| `https://*.example.com` | every subdomain (`a.example.com`, `a.b.example.com`) over that scheme and port; not `example.com`, not another scheme or port |
| any other origin, its preflight included | no CORS header at all (`CorsListener::CORS_RESPONSE_HEADER_NAMES` set earlier are removed); a preflight gets an empty 200 the browser refuses |
| origin `null` or `file://…` | never reflected, in either mode (`CorsListener::isNeverReflectedOrigin()`, `CorsListener::NULL_ORIGIN`) |
| every response | `Vary: Origin` |
| the route set `Access-Control-Allow-Origin: *` itself (a public, token-addressed file such as a font a sandboxed frame loads) | kept for every origin, `null` included; `Access-Control-Allow-Credentials` removed (`CorsListener::WILDCARD_ORIGIN`). Never set `*` on a route whose answer depends on a cookie or session |
| list empty or unset (legacy, today's default) | every origin reflected with credentials as before; the process logs once: "CORS reflects every origin with credentials; set Common.Cors.allowedOrigins" (`CorsListener::LEGACY_REFLECTION_WARNING`) |

The legacy mode is switched by `CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET` (true now). **A future minor
sets it to false: an application without an allowlist then answers no origin.** Every application sets its allowlist
now, also per stage: a stage file's `allowedOrigins` REPLACES the base list (lists are not merged,
`ddd-standards` › settings), so a dev stage lists `http://localhost:<port>` and every other origin it needs. Matching for own code:
`CorsListener::isOriginAllowed($origin, $corsListener->getAllowedOrigins())`, `CorsListener::getAllowedOrigins()`,
`CorsListener::findAllowedOriginForRequest()`, `CorsListener::applyCorsHeadersToResponse()`,
`CorsListener::normaliseOrigin()`; tests reset the once-per-process
warning with `CorsListener::resetLegacyReflectionWarningForTest()`.

`throwErrors = true` auto-throws `NotFoundException` from `find()`, `BadRequestException` for validation.
DTO validation is handled automatically by the framework before the controller method executes.

### Rate limits: the `Quota` attribute and a 429 as JSON

`DDD\Infrastructure\Quota\Quota` on a controller or action (method level overrides class level) names a quota type:
`Quota('ai.message')`, `Quota('ai.generic', disabled: true)` (opt-out), `keyOverride` for
`QuotaKeyStrategy::BY_CUSTOM`. `QuotaSubscriber` enforces the limiter groups `QuotaRegistry` maps for the type from
`Common.Quota` (`cacheGroup`, `sharedGroups` appended to every type, `types` → groups with `keyBy`
`QuotaKeyStrategy::BY_IP` / `BY_ACCOUNT` / `BY_LOCATION` / `BY_ACCOUNT_LOCATION` / `BY_CUSTOM`, `limits` per minute / hour
/ day, optional `policy`); the first rejecting limiter answers 429 with `Retry-After`. The framework ships no types:
an application defines them in `config/app/Common/Quota.php`, so a limit change never touches a controller.

**Redis quota failures.** `QuotaGuard` handles two kinds of `QuotaStoreFailureException`. A custom
`QuotaConsumerInterface` can throw the same exceptions. Other exceptions propagate normally.

| Failure | Effect |
|---|---|
| `QuotaStoreUnavailableException` (connection refused, no reply or Sentinel cannot find the master) | Allow the request for this store. Skip it for `QuotaGuard::UNAVAILABLE_STORE_SKIP_SECONDS` (10). Other groups still enforce their limits. |
| `QuotaLimiterFailureException` (invalid counter, unreadable state or rejected command) | Allow this limiter only. Keep the other limiters in the same store active. |

- `IssuesLogService` logs at ERROR with `quotaType`, `quotaLimiterId`, `quotaCacheGroup`, `quotaStore` and
  `quotaFailureScope`. The guard limits reports to one per `QuotaGuard::FAILURE_LOG_INTERVAL_SECONDS` (60)
  per store for outages or per limiter for bad entries. It uses dedicated APCu entries. Without APCu the skip
  lasts only within the guard, and the log deadline uses a nonblocking file lock in the kernel cache directory.
  Logging is best effort if local storage fails.
- Markers include the application, group and resolved backend (`QuotaRedisCache::getStoreFingerprintOf()`).
  Replacing a failed backend with a different endpoint, namespace or cache class bypasses the old cooldown.
- `QuotaRedisCache::createForResolvedCache()` selects only the built-in Redis and Sentinel classes. Each consumer
  opens its own connection lazily (`QuotaRedisCache`, `QuotaRedisSentinelCache`, `QuotaRedisCacheTrait`). It discards
  the connection after a transport or command error and on a change of resolved instance or database scope.
  `SymfonyRateLimiterQuotaConsumer` honors storage supplied through `$storagePerCacheGroup`. Application
  subclasses, installed test doubles, chains and non-Redis stores retain their original adapters. A plain Redis
  group using Relay without phpredis retains its original adapter as well.
- Redis may close a kept connection of a long-lived process (FrankenPHP worker mode). That is no outage. The first
  command on a connection used before is one that may run twice: the standard consumer reads the state, the sync
  consumer sends an increment of 0 (one more round trip per push). If it gets no reply, the consumer opens a new
  connection, and a failure there is the outage. A write or increment without a reply is never sent again and counts
  as an outage. When Redis hangs, such an attempt waits for both connections.
- `QuotaStoreTimeouts` reads `Common.Quota.connectTimeoutSeconds` and `Common.Quota.readTimeoutSeconds`.
  Each defaults to 2.0 seconds for an absent, invalid, nonpositive or nonfinite value. Each timeout applies
  to one operation. Sentinel discovery may contact several hosts. The quota client disables Sentinel command
  retries. Injected lock stores have independent timeouts.
- `QuotaRedisAdapter` checks replies. phpredis throws `RedisException` for a refused command (NOPERM, OOM, READONLY,
  LOADING) as well as for a broken connection; the adapter tells them apart by the client's last error.
  `QuotaRateLimiterStorage` keeps Symfony's keys, value format and expiry. A failed read cannot replace the stored
  state. Redis MGET returns a miss for a key of another native type (e.g. a list), so the next write replaces it as
  before.
- The APCu sync consumer claims pending counts atomically through `QuotaApcCache`. Concurrent increments stay
  pending. The consumer restores the claimed count only after a definite failure before dispatch. A lost
  reply may therefore cause an undercount during the outage.

The 429 is Symfony's `TooManyRequestsHttpException`, which the framework's `ExceptionListener` does not convert (it
converts DDD exceptions only): without more it becomes Symfony's HTML error page. `TooManyRequestsJsonResponseListener`
(since 3.49.0) answers it as `{"error": "<message>"}` and keeps `Retry-After`, only on the path prefixes of
`Common.TooManyRequestsJsonResponse` `pathPrefixes` (default none: nothing changes until the application names them in
`config/app/Common/TooManyRequestsJsonResponse.php`); skipped with `?errors_as_json`. Other Symfony HTTP exceptions keep
their response.

---

## Advanced Patterns

### Current User Context

```php
#[Get('/me')]
#[Summary('Current Account Details')]
public function me(
    MyAccountGetRequestDto $requestDto,
    AccountsService $accountsService
): AccountGetResponseDto {
    $accountsService->throwErrors = true;
    $account = AuthService::instance()->getAccount();
    Account::getDefaultQueryOptions()->setQueryOptionsFromRequestDto($requestDto);
    $account->expand();

    $responseDto = new AccountGetResponseDto();
    $responseDto->account = $account;
    return $responseDto;
}
```

### Custom Action Endpoint

```php
#[Get('/{resourceId}/recalculate')]
#[Summary('Resource Recalculate Metrics')]
public function recalculateMetrics(
    ResourceGetRequestDto $requestDto,
    ResourcesService $resourcesService
): ResourceMetricsResponseDto {
    $resourcesService->throwErrors = true;
    $resource = $resourcesService->find($requestDto->resourceId);
    $metrics = $resource->recalculateMetrics();
    $resource->update();

    $responseDto = new ResourceMetricsResponseDto();
    $responseDto->metrics = $metrics;
    return $responseDto;
}
```

### Nested Resource Endpoint

```php
#[Get('/{resourceId}/subresources')]
#[Summary('Resource SubResources List')]
public function getSubResources(
    ResourceGetRequestDto $resourceRequestDto,
    SubResourcesGetRequestDto $subResourcesRequestDto,
    ResourcesService $resourcesService,
    SubResourcesService $subResourcesService
): SubResourcesGetResponseDto {
    $resourcesService->throwErrors = true;
    $subResourcesService->throwErrors = true;

    $resource = $resourcesService->find($resourceRequestDto->resourceId);
    SubResources::getDefaultQueryOptions()->setQueryOptionsFromRequestDto($subResourcesRequestDto);

    $responseDto = new SubResourcesGetResponseDto();
    $responseDto->subResources = $subResourcesService->findByResource($resource);
    return $responseDto;
}
```

---

## Controller Conventions

### Admin Controllers -- No Role Checks Needed

Admin API routes are behind Symfony security with `ROLE_ADMIN`. Never check for admin roles inside admin controllers.

### DDD Framework DTO Merging

The framework **merges all DTOs** from a single request. Multiple DTOs in one controller method are all populated from the same HTTP request.

```php
public function reply(
    TicketGetRequestDto $ticketDto,       // Path param: ticketId
    ReplyRequestDto $requestDto,          // Body param: body
    TicketsService $ticketsService,
): MessageGetResponseDto { /* ... */ }
```

### Controllers Are Thin

Controllers should ONLY: load entities from path parameters, delegate to services, build response DTOs.
Controllers should NEVER: contain business logic, implement complex resolution, create domain entities.

### Pass Objects Not IDs

```php
// CORRECT
$ticket = $ticketsService->find($requestDto->ticketId);
$message = $messagesService->sendReply($ticket, $requestDto->body);

// WRONG
$message = $messagesService->sendReply($requestDto->ticketId, $requestDto->body);
```

---

## Critical Rules

- **NEVER** use `private` -- always `protected`. The `private` keyword destroys extensibility. This is a DDD framework -- every class may be extended. No exceptions.
- Extend `RestResponseDto` for REST responses (there is no `ResponseDto` class)
- **ALWAYS** `declare(strict_types=1)` in every file
- **ALWAYS** set `$service->throwErrors = true;` before service calls

## Cross-Reference

- **Filtering / sorting / pagination / `$select` / `$expand` on request DTOs** — see `ddd-query-options-specialist`.
- **Response / DTO serialization** (hiding fields, renaming output keys, `RestResponseDto` → JSON) — see `ddd-serializer-specialist`.
- **DTO ↔ entity** (the entity and entity-set classes behind `#[DtoQueryOptions(baseEntity: ...)]`, `expand()`, `overwritePropertiesFromOtherObject`) — see `ddd-entity-specialist`.
- **Endpoint authorization / audiences** (read/update/delete rights applied to the entities a controller returns) — see `ddd-rights-specialist`.
- **Dispatching async work from a controller** (queue a Messenger message instead of doing slow work in the request) — see `ddd-message-handler-specialist`.

## Checklist

- [ ] Controller extends appropriate base controller
- [ ] `#[Route]` and `#[Tag]` class-level attributes
- [ ] Request DTOs (path params, QueryOptions, body payload)
- [ ] Response DTOs extending `RestResponseDto`
- [ ] HTTP verb attributes + `#[Summary]` on each method
- [ ] `throwErrors = true` on all services
- [ ] QueryOptions for list/get; every route that accepts `expand` (lists included) calls `expand()` on what it read — a method-loaded (CLASS_METHOD) relation is never loaded otherwise
- [ ] Exception PHPDoc (`@throws`)
- [ ] Thin controller -- business logic in services
- [ ] Entity objects (not IDs) passed to service methods
