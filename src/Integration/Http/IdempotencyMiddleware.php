<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Integration\Http;

use Closure;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\TransactionBoundaryException;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use Override;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

// ── Middleware: IdempotencyMiddleware ────────────────────────────────
// The Idempotency-Key field at the HTTP edge: run once, replay, refuse.
// ─────────────────────────────────────────────────────────────────────

/**
 * Makes the requests of the methods it guards (POST and PATCH unless told
 * otherwise) idempotent by their Idempotency-Key field, as the IETF draft
 * describes: the first request with a key runs and its response is kept;
 * a request that repeats it, same key, same scope, same fingerprint, gets
 * that response again without running. A request without the field is
 * answered 400 when the field is required, and runs as it is otherwise; a
 * field that is no String of the key format, 400; a key in use by a
 * request still in flight, that was cut off, or whose response is no longer
 * kept, 409; a key used with another request, 422. The answers are RFC 9457
 * problem details in English, with a Link to the page that documents the keys
 * when there is one.
 *
 * The scope keeps the keys of one client apart from another's: give the
 * authenticated principal or the tenant, so a client never receives a
 * response kept for someone else. The fingerprint is a SHA-256 of the
 * method, the path, the query, the Content-Type and the body, unless the
 * application gives its own. PHP leaves the body of a multipart form empty when
 * it parses it, so such a form counts by its fields and by the name, the type
 * and the size of each file, not by what the files hold. A response below 500 is kept, except 408,
 * 409, 425 and 429, which ask the client to try again; any other response,
 * and an exception of the handler, gives the key back, so a retry runs the
 * request again. Given a transaction, the middleware runs the whole exchange
 * in it: the write, its key and its response commit together, and a response
 * that is not kept rolls all of them back.
 *
 * Preconditions: runs after authentication when the scope reads the
 * principal; it is given a transaction exactly when its store is in one, as
 * PdoStore is; over another store the handler's work is transactional, since a
 * request whose handler fails runs again on a retry; methods are tokens, compared case
 * sensitively; the documentation page is an absolute http(s) URI.
 *
 * Thread-safety: immutable; safe to share as far as the store is.
 *
 * Side effects: reads the whole request body to fingerprint it and the
 * whole response body to keep it; claims, completes and releases keys.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Http\Core\Factory\HttpFactory;
 * use KaririCode\Http\Core\Message\Response;
 * use KaririCode\Http\Core\Message\ServerRequest;
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
 * use Psr\Http\Message\ResponseInterface;
 * use Psr\Http\Message\ServerRequestInterface;
 * use Psr\Http\Server\RequestHandlerInterface;
 *
 * $http = new HttpFactory();
 * $middleware = new IdempotencyMiddleware(
 *     idempotency: new Idempotency(new InMemoryStore()),
 *     scope: static fn (ServerRequestInterface $request): string => 'customer-7',
 *     responses: $http,
 *     streams: $http,
 * );
 * $orders = new class implements RequestHandlerInterface {
 *     public int $placed = 0;
 *
 *     public function handle(ServerRequestInterface $request): ResponseInterface
 *     {
 *         $body = (new HttpFactory())->createStream('order ' . ++$this->placed);
 *
 *         return new Response(201, body: $body);
 *     }
 * };
 * $post = new ServerRequest('POST', '/orders', ['Idempotency-Key' => '"order-991-payment-1"']);
 * $middleware->process($post, $orders);
 * $retry = $middleware->process($post, $orders);
 *
 * assert((string) $retry->getBody() === 'order 1' && $orders->placed === 1);
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2, §5;
 * RFC 9457; RFC 9110 §9.2.2, §15.5.10, §15.5.21; PSR-15; ADR-003,
 * ADR-006; SPEC-001 §5.
 *
 * @api
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    /** The name of the field. */
    public const string FIELD = 'Idempotency-Key';

    /** An HTTP method: a token (RFC 9110 §5.6.2, §9.1). */
    private const string METHOD = '/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    /** A page of documentation: an absolute http(s) URI without whitespace, quotes or angle brackets. */
    private const string DOCUMENTATION = '/\Ahttps?:\/\/[^\s"<>]+\z/';

    /** The media type of a multipart form (RFC 7578), whatever its parameters. */
    private const string FORM = 'multipart/form-data';

    /** The statuses of the problems, with the titles RFC 9110 gives them (RFC 9457 §4.2.1). */
    private const array TITLES = [400 => 'Bad Request', 409 => 'Conflict', 422 => 'Unprocessable Content'];

    /** The statuses below 500 that ask a client to try again, and are not kept. */
    private const array TRANSIENT = [408, 409, 425, 429];

    /**
     * @param Closure(ServerRequestInterface): string                 $scope       the space of the keys, such as the authenticated principal
     * @param list<string>                                            $methods     the methods the middleware guards
     * @param (Closure(ServerRequestInterface, string): string)|null $fingerprint the fingerprint of a request and its body
     * @param (Closure(Closure(): ResponseInterface): mixed)|null    $transaction runs a request in the transaction of its key: commits when the closure returns, rolls back and throws the same when it throws, and throws something else when it does not roll back or when the database ended it before, as PdoStore::transactional() does
     *
     * @throws IdempotencyException 5570 for methods that are not tokens, a documentation page that is not an absolute URI, or a transaction without a store in it, or the reverse
     */
    public function __construct(
        private Idempotency $idempotency,
        private Closure $scope,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private KeyFormat $format = new KeyFormat(),
        private array $methods = ['POST', 'PATCH'],
        private bool $required = true,
        private ?string $documentation = null,
        private ?Closure $fingerprint = null,
        private ?Closure $transaction = null,
    ) {
        if (!self::tokens($methods)) {
            throw InvalidSettingException::methodsNotTokens();
        }

        if ($documentation !== null && preg_match(self::DOCUMENTATION, $documentation) !== 1) {
            throw InvalidSettingException::documentationNotAbsolute();
        }

        if ($idempotency->isTransactional() !== ($transaction !== null)) {
            throw $transaction === null ? InvalidSettingException::transactionMissing() : InvalidSettingException::transactionWithoutStore();
        }
    }

    /**
     * @throws IdempotencyException 5540 for a store that could not be reached, 5541 for a record that does not read
     */
    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!in_array(needle: $request->getMethod(), haystack: $this->methods, strict: true)) {
            return $handler->handle($request);
        }

        if (!$request->hasHeader(self::FIELD)) {
            return $this->required ? $this->problem(status: 400, detail: 'Idempotency-Key is missing: this operation requires one.') : $handler->handle($request);
        }

        $value = KeyField::parse($request->getHeaderLine(self::FIELD));

        if ($value === null || !$this->format->accepts($value)) {
            return $this->problem(status: 400, detail: $this->malformed());
        }

        $key = new IdempotencyKey($value, $this->format);

        return $this->transaction === null
            ? $this->guard(key: $key, request: $request, handler: $handler)
            : self::together($this->transaction, fn(): ResponseInterface => $this->guard(key: $key, request: $request, handler: $handler));
    }

    /**
     * What the request wrote commits with its key and its response. A response
     * that is not kept rolls all of it back, and still goes to the client. The
     * key is never deleted here, so whatever the transaction does, no write
     * commits without it.
     *
     * @param Closure(Closure(): ResponseInterface): mixed $transaction
     * @param Closure(): ResponseInterface                 $exchange
     */
    private static function together(Closure $transaction, Closure $exchange): ResponseInterface
    {
        $notKept = TransactionBoundaryException::responseNotKept();
        $response = null;

        try {
            $transaction(static function () use ($exchange, $notKept, &$response): ResponseInterface {
                $response = $exchange();

                return self::isKept($response) ? $response : throw $notKept;
            });
        } catch (TransactionBoundaryException $boundary) {
            if ($boundary !== $notKept) {
                throw $boundary;
            }
        }

        return $response instanceof ResponseInterface ? $response : throw TransactionBoundaryException::notRun();
    }

    /** Claims the key, then runs, replays or refuses the request by what the claim found. */
    private function guard(IdempotencyKey $key, ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $content = (string) $request->getBody();
        $request = $request->withBody($this->streams->createStream($content));
        $claim = $this->idempotency->begin(key: $key, fingerprint: $this->fingerprintOf(request: $request, content: $content), scope: ($this->scope)($request));

        return match ($claim->outcome) {
            Outcome::Acquired => $this->run(claim: $claim, request: $request, handler: $handler),
            Outcome::Replayed => ResponseRecord::response(payload: (string) $claim->payload, responses: $this->responses, streams: $this->streams),
            Outcome::Outstanding => $this->problem(status: 409, detail: 'A request is outstanding for this Idempotency-Key: retry once it completes.'),
            Outcome::Mismatched => $this->problem(status: 422, detail: 'Idempotency-Key is already used by another request: send this one with a new key.'),
            Outcome::Expired => $this->problem(status: 409, detail: 'The request of this Idempotency-Key already ran, and its response is no longer kept: it does not run again.'),
            Outcome::Interrupted => $this->problem(status: 409, detail: 'The request of this Idempotency-Key was cut off, and nobody knows yet whether it ran: it does not run again until that is settled.'),
        };
    }

    /**
     * Runs the request, then keeps its response under the key, or gives
     * the key back for a response a retry should not get again. When the
     * handler fails, the key is given back and its failure goes on; a
     * failure of the store while it does is chained to the handler's.
     */
    private function run(Claim $claim, ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $response = $handler->handle($request);
        } catch (Throwable $failure) {
            try {
                $this->giveBack($claim);
            } finally {
                throw $failure;
            }
        }

        if (!self::isKept($response)) {
            $this->giveBack($claim);

            return $response;
        }

        $body = (string) $response->getBody();
        $kept = $this->idempotency->complete($claim, ResponseRecord::payload($response, $body));

        if (!$kept && $this->transaction !== null) {
            throw TransactionBoundaryException::keyLost();
        }

        return $response->withBody($this->streams->createStream($body));
    }

    /** Frees the key for the next request. In a transaction the rollback does it, with all that this one wrote. */
    private function giveBack(Claim $claim): void
    {
        if ($this->transaction === null) {
            $this->idempotency->abandon($claim);
        }
    }

    private static function isKept(ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        return $status < 500 && !in_array(needle: $status, haystack: self::TRANSIENT, strict: true);
    }

    /**
     * Whether the methods are a list of one or more tokens, whatever the
     * caller passed.
     *
     * @param array<array-key, mixed> $methods
     */
    private static function tokens(array $methods): bool
    {
        return $methods !== [] && array_is_list($methods) && array_all($methods, static fn(mixed $method): bool => is_string($method) && preg_match(self::METHOD, $method) === 1);
    }

    private function fingerprintOf(ServerRequestInterface $request, string $content): string
    {
        if ($this->fingerprint !== null) {
            return ($this->fingerprint)($request, $content);
        }

        $uri = $request->getUri();
        $form = $content === '' ? self::form($request) : '';
        [$type, $sent] = $form === '' ? [$request->getHeaderLine('Content-Type'), $content] : [self::FORM, $form];

        return hash('sha256', implode("\n", [$request->getMethod(), $uri->getPath(), $uri->getQuery(), $type, $sent]));
    }

    /**
     * The fields and the files of a multipart form whose body PHP consumed, as
     * one text, or '' for another request. The boundary stays out: a client
     * that sends the form again makes a new one. What an object holds cannot be
     * told, and another form must not get the response of this one.
     *
     * @throws IdempotencyException 5570 for a form that something parsed into an object
     */
    private static function form(ServerRequestInterface $request): string
    {
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));
        $fields = $request->getParsedBody();

        return match (true) {
            $type !== self::FORM => '',
            is_object($fields) => throw InvalidSettingException::formNotReadable(),
            default => http_build_query(data: ['fields' => $fields, 'files' => self::described($request->getUploadedFiles())], arg_separator: '&'),
        };
    }

    /**
     * What a form says of each of its files. Their contents are not read: a
     * stream that does not rewind would reach the handler empty.
     *
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    private static function described(array $files): array
    {
        return array_map(static fn(mixed $file): mixed => match (true) {
            is_array($file) => self::described($file),
            $file instanceof UploadedFileInterface => [$file->getClientFilename(), $file->getClientMediaType(), $file->getSize(), $file->getError()],
            default => null,
        }, $files);
    }

    /** What a key of the format is, for the client that sent another. */
    private function malformed(): string
    {
        return $this->format->uuid
            ? 'Idempotency-Key is not a String holding a UUID.'
            : sprintf('Idempotency-Key is not a String of %d to %d letters, digits, "-", ".", "_" or "~".', $this->format->minLength, $this->format->maxLength);
    }

    /** An RFC 9457 problem, with a Link to the page that documents the keys when there is one. */
    private function problem(int $status, string $detail): ResponseInterface
    {
        $problem = json_encode(['type' => 'about:blank', 'title' => self::TITLES[$status] ?? '', 'status' => $status, 'detail' => $detail], JSON_THROW_ON_ERROR);
        $response = $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/problem+json')
            ->withHeader('Content-Language', 'en')
            ->withBody($this->streams->createStream($problem));

        return $this->documentation === null ? $response : $response->withHeader('Link', '<' . $this->documentation . '>; rel="describedby"');
    }
}
