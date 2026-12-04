<?php

declare(strict_types=1);

namespace DDD\Presentation\Base\Dtos;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\Translatable\Translatable;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Datafilter;
use DDD\Infrastructure\Libs\Encrypt;
use DDD\Infrastructure\Reflection\ReflectionClass;
use DDD\Infrastructure\Traits\Serializer\SerializerTrait;
use DDD\Infrastructure\Traits\ValidatorTrait;
use DDD\Presentation\Base\Dtos\Attributes\RawRequestBody;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Attributes\SharedRequestParameter;
use DDD\Symfony\Extended\EncryptedCookie;
use ReflectionAttribute;
use ReflectionException;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class RequestDto
{
    use SerializerTrait, ValidatorTrait;

    /** Default response shape: the full structured payload (current behaviour). */
    public const string OUTPUT_FORMAT_STRUCTURED = 'structured';

    /** Compact, LLM-/human-friendly rendering — an endpoint that opts in returns the Markdown produced by an
     *  {@see \DDD\Domain\Base\Entities\LlmMarkdownRenderable} object instead of the full structured payload. */
    public const string OUTPUT_FORMAT_LLM = 'llm';

    /** Request header naming the language of the body's plain Translatable values (`en`, `en-US`) */
    public const string CONTENT_LANGUAGE_HEADER = 'Content-Language';

    /** Body types that are raw bytes and stay unread by {@see setPropertiesFromRequest()} */
    public const array RAW_BODY_CONTENT_TYPES = ['application/octet-stream'];

    /** @var string If set to true, no EntityRegistry Argus Caching will be used */
    #[Parameter(in: Parameter::QUERY, required: false)]
    #[SharedRequestParameter]
    public bool $noCache = false;

    /**
     * @var string|null Preferred response shape. `null`/`structured` = the full structured payload (default).
     * `llm` asks an endpoint THAT SUPPORTS IT (opt-in per endpoint) to return a compact Markdown rendering
     * optimized for an LLM/human reader instead — endpoints whose payload object implements
     * {@see \DDD\Domain\Base\Entities\LlmMarkdownRenderable}. Endpoints that don't support it ignore this.
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    #[SharedRequestParameter]
    public ?string $outputFormat = null;

    /** Whether the caller asked for the LLM-optimized Markdown shape (see {@see self::OUTPUT_FORMAT_LLM}). */
    public function wantsLlmOutput(): bool
    {
        return $this->outputFormat === self::OUTPUT_FORMAT_LLM;
    }

    protected ?RequestStack $requestStack = null;

    protected array $propertiesSetFromBody = [];

    /** @var bool[] by DTO class: whether it carries {@see RawRequestBody} (read once per class and process) */
    protected static array $rawRequestBodyByClassName = [];

    /** @var bool[] by DTO class: whether it declares a `Parameter::BODY` property (read once per class and process) */
    protected static array $hasBodyParametersByClassName = [];

    public function __construct(?RequestStack $requestStack = null)
    {
        $this->requestStack = $requestStack;
        if ($this->requestStack) {
            $this->setPropertiesFromRequest($this->requestStack->getMainRequest());
        }
    }

    /**
     * Populates data from current request to dto
     * @param Request $request
     * @return void
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws ReflectionException
     */
    /**
     * True for a request body that is raw bytes, never a JSON document (`application/octet-stream`): such a body is
     * left unread, so a controller can stream it (`$request->getContent(true)`) without a copy in memory.
     */
    public static function isRawBodyContentType(string $contentType): bool
    {
        return in_array(strtolower(trim(explode(';', $contentType)[0])), static::RAW_BODY_CONTENT_TYPES, true);
    }

    /**
     * True when the DTO (or a parent class) carries {@see RawRequestBody}: its route takes raw bytes, the body is never
     * read as JSON, whatever the Content-Type
     */
    public static function hasRawRequestBody(): bool
    {
        if (isset(static::$rawRequestBodyByClassName[static::class])) {
            return static::$rawRequestBodyByClassName[static::class];
        }
        // PHP does not inherit class attributes: the DTO and each of its parent classes are asked
        $hasRawRequestBody = false;
        for ($className = static::class; $className !== false; $className = get_parent_class($className)) {
            if (ReflectionClass::instance($className)->getAttributes(RawRequestBody::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                $hasRawRequestBody = true;
                break;
            }
        }
        return static::$rawRequestBodyByClassName[static::class] = $hasRawRequestBody;
    }

    /** True when the DTO declares at least one `Parameter::BODY` property, i.e. it reads a JSON object from the body */
    public static function hasBodyParameters(): bool
    {
        if (isset(static::$hasBodyParametersByClassName[static::class])) {
            return static::$hasBodyParametersByClassName[static::class];
        }
        $hasBodyParameters = false;
        foreach (ReflectionClass::instance(static::class)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            foreach ($property->getAttributes(Parameter::class, ReflectionAttribute::IS_INSTANCEOF) as $parameterAttribute) {
                if ($parameterAttribute->newInstance()->in === Parameter::BODY) {
                    $hasBodyParameters = true;
                    break 2;
                }
            }
        }
        return static::$hasBodyParametersByClassName[static::class] = $hasBodyParameters;
    }

    /**
     * The decoded JSON body as the object whose properties the DTO takes, or null. Only a JSON object carries
     * properties: `[]` is an empty object (PHP encodes an empty map so) and is ignored, as are `null` and an empty
     * body. Any other JSON value (a number, a string, a boolean, a non-empty list) is refused with a 400 when the DTO
     * reads a body ({@see hasBodyParameters()}); a DTO that reads none ignores it, it is not meant for the DTO.
     *
     * @throws BadRequestException
     */
    protected static function findBodyObject(mixed $bodyDecoded): ?object
    {
        if (is_object($bodyDecoded)) {
            return $bodyDecoded;
        }
        if ($bodyDecoded === null || $bodyDecoded === []) {
            return null;
        }
        if (static::hasBodyParameters()) {
            throw new BadRequestException('The request body must be a JSON object, ' . get_debug_type($bodyDecoded) . ' given');
        }
        return null;
    }

    public function setPropertiesFromRequest(Request $request): void
    {
        $reflection = ReflectionClass::instance(static::class);

        $callObject = (object)[];

        // Body decoding — supports two transport shapes on the same endpoint:
        //
        //   1. application/json (classical): JSON document IS the request body. Read via getContent().
        //   2. multipart/form-data (binary uploads): the JSON envelope is carried in a form field named "body",
        //      and Parameter::FILES properties are populated from $request->files (already handled below at
        //      Parameter::FILES branch). getContent() in this case returns the raw multipart-encoded bytes,
        //      which json_decode cannot parse — so we read the JSON envelope from the named form field instead.
        //
        // Why this matters: it lets endpoints accept binary file uploads alongside their normal JSON DTO body
        // (e.g. chat messages with image attachments) without splitting into two endpoints, without changing
        // the DTO contract, and without any per-endpoint dispatching. Endpoints that don't use FILES are
        // entirely unaffected — they only ever see Content-Type: application/json and take the existing branch.
        //
        // Convention: clients sending multipart MUST place the JSON envelope under form field name "body".
        //
        // A raw binary body (`application/octet-stream`: an upload streamed into an object store) is not read here:
        // reading it would hold the whole body in memory, the controller streams it with $request->getContent(true).
        // A DTO with #[RawRequestBody] never reads its body, whatever the Content-Type: the body is the content of a
        // file, and a file that happens to be JSON must not set properties of the request.
        //
        // Only a JSON object sets properties ({@see findBodyObject()}): any other JSON value is refused (400) or
        // ignored, it never reaches setPropertiesFromObject() (which takes an object).
        $contentType = (string) $request->headers->get('Content-Type');
        if (static::hasRawRequestBody() || static::isRawBodyContentType($contentType)) {
            $bodyDecoded = null;
        } elseif (str_starts_with($contentType, 'multipart/')) {
            $jsonEnvelope = $request->request->get('body');
            $bodyDecoded = static::findBodyObject(is_string($jsonEnvelope) && $jsonEnvelope !== '' ? json_decode($jsonEnvelope) : null);
        } else {
            $body = $request->getContent();
            $bodyDecoded = static::findBodyObject($body !== '' ? json_decode($body) : null);
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $propertyName = $property->getName();
            /** @var Parameter $oaParameter */
            $oaParameter = null;
            foreach ($property->getAttributes(Parameter::class, ReflectionAttribute::IS_INSTANCEOF) as $oaParameterAttribute) {
                $oaParameter = $oaParameterAttribute->newInstance();
            }
            // we apply values only to parameters that have proper attribute
            if (!$oaParameter) {
                continue;
            }
            $propertyIsPresentInRequest = false;
            if ($oaParameter->in == Parameter::QUERY && $request->query->has($propertyName)) {
                $propertyIsPresentInRequest = true;
                $callObject->$propertyName = Datafilter::sanitizeInput($request->query->get($propertyName));
            }
            if ($oaParameter->in == Parameter::PATH && $request->attributes->has($propertyName)) {
                $propertyIsPresentInRequest = true;
                $callObject->$propertyName = Datafilter::sanitizeInput($request->attributes->get($propertyName));
            }
            if ($oaParameter->in == Parameter::HEADER && $request->headers->has($propertyName)) {
                $propertyIsPresentInRequest = true;
                $callObject->$propertyName = Datafilter::sanitizeInput($request->headers->get($propertyName));
            }
            if ($oaParameter->in == Parameter::COOKIE && $request->cookies->has($propertyName)) {
                $propertyIsPresentInRequest = true;
                $callObject->$propertyName = Datafilter::sanitizeInput(
                    EncryptedCookie::getEncryptedCookie($request, $propertyName)
                );
            }
            if ($oaParameter->in == Parameter::POST && $request->request->has($propertyName)) {
                $propertyIsPresentInRequest = true;
                $callObject->$propertyName = Datafilter::sanitizeInput($request->request->get($propertyName));
            }
            if ($oaParameter->in == Parameter::BODY && isset($bodyDecoded->$propertyName)) {
                $propertyIsPresentInRequest = true;
            }
            if ($oaParameter->in == Parameter::FILES && $request->files->count()) {
                $propertyIsPresentInRequest = true;
                // Assign Parameter::FILES directly on $this and bypass setPropertiesFromObject entirely.
                //
                // Rationale: $request->files->all() returns already-instantiated UploadedFile objects, often
                // nested by form field name (e.g. ['attachmentFiles' => [UploadedFile, UploadedFile, ...]]).
                // The generic serializer's array-handling path assumes every object-typed array entry is a
                // plain data hash to be hydrated via `new $type()` followed by setPropertiesFromObject() —
                // which fails for UploadedFile because its constructor requires arguments
                // ("Too few arguments to function UploadedFile::__construct()"). Routing FILES through the
                // serializer is also pointless: the values are already strongly-typed objects, there is
                // nothing to hydrate.
                //
                // We also flatten the structure into a single list. Symfony's $request->files->all() can
                // return either a flat list or a nested array depending on field naming
                // (e.g. `attachmentFiles[]` vs separate `file1`, `file2` fields). Callers expect a flat
                // UploadedFile[] regardless of how the client structured the multipart parts.
                $flattened = [];
                // array_walk_recursive() takes its array by reference: passing the call result directly raised the
                // notice "Only variables should be passed by reference" on every upload (thrown in debug mode)
                $uploadedFilesTree = $request->files->all();
                array_walk_recursive($uploadedFilesTree, function (mixed $uploadedFile) use (&$flattened): void {
                    if ($uploadedFile instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                        $flattened[] = $uploadedFile;
                    }
                });
                $this->$propertyName = $flattened;
            }
            if (!$propertyIsPresentInRequest && $oaParameter->isRequired()) {
                throw new BadRequestException('Property "' . $propertyName . '" is missing in ' . static::class);
            }
        }
        $this->setPropertiesFromObject($callObject);

        // if an encryption password is present, e.g. in header or cookie, we store it statically in Encrypt class
        if (isset($this->encryptionPassword)) {
            Encrypt::$password = $this->encryptionPassword;
        }

        if ($bodyDecoded) {
            foreach ($bodyDecoded as $propertyName => $value) {
                $this->propertiesSetFromBody[$propertyName] = true;
            }
            // Content-Language names the language of the body: a plain text sent for a Translatable property is
            // stored as that language's translation instead of the current (account / request) language's
            $contentLanguageTag = trim((string)$request->headers->get(self::CONTENT_LANGUAGE_HEADER, ''));
            if ($contentLanguageTag !== '') {
                $previousContentLanguageTag = Translatable::enableInputContentLanguage($contentLanguageTag);
                try {
                    $this->setPropertiesFromObject($bodyDecoded, sanitizeInput: true);
                } finally {
                    Translatable::restoreInputContentLanguage($previousContentLanguageTag);
                }
            } else {
                $this->setPropertiesFromObject($bodyDecoded, sanitizeInput: true);
            }
        }
        $validationResults = $this->validate(depth: 1);
        if ($validationResults !== true) {
            $badRequestException = new BadRequestException('Request contains invalid data');
            $badRequestException->validationErrors = $validationResults;
            throw $badRequestException;
        }
    }

    /**
     * @return void Usefull for eliminating body from appearing e.g. on Logs in DTO again
     */
    public function unsetPropertiesFromBody(): void
    {
        foreach ($this->propertiesSetFromBody as $propertyName => $true) {
            unset($this->$propertyName);
        }
    }

    public function uniqueKey(): string
    {
        return 'requestDto';
    }

    public function equals(DefaultObject &$other): bool
    {
        return true;
    }
}