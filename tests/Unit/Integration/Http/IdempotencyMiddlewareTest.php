<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Integration\Http;

use Closure;
use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use KaririCode\Idempotency\Integration\Http\KeyField;
use KaririCode\Idempotency\Integration\Http\ResponseRecord;
use KaririCode\Idempotency\Tests\Support\CountingHandler;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

#[CoversClass(IdempotencyMiddleware::class)]
#[CoversClass(InvalidSettingException::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(InMemoryStore::class)]
#[UsesClass(KeyField::class)]
#[UsesClass(ResponseRecord::class)]
#[UsesClass(Claim::class)]
#[UsesClass(Entry::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(StoreUnavailableException::class)]
#[UsesClass(CorruptRecordException::class)]
final class IdempotencyMiddlewareTest extends TestCase
{
    private const string KEY = '"create-order-for-ana-in-recife"';

    private HttpFactory $factory;

    #[Override]
    protected function setUp(): void
    {
        $this->factory = new HttpFactory();
    }

    #[Test]
    public function aRepeatedRequestGetsTheFirstResponseWithoutRunningAgain(): void
    {
        $middleware = $this->middleware();
        $handler = $this->handler(fn(ServerRequestInterface $request, int $call): ResponseInterface => $this->factory->createResponse(201)
            ->withHeader('Location', '/orders/' . $call)
            ->withHeader('Set-Cookie', 'seen=' . $call)
            ->withBody($this->factory->createStream('{"order":' . $call . '}')));

        $first = $middleware->process($this->post('{"total":120.5}'), $handler);
        $again = $middleware->process($this->post('{"total":120.5}'), $handler);

        self::assertSame(1, $handler->calls);
        self::assertSame(['{"total":120.5}'], $handler->bodies, 'the handler reads the whole body');
        self::assertSame([201, ['/orders/1'], '{"order":1}'], [$first->getStatusCode(), $first->getHeader('Location'), (string) $first->getBody()]);
        self::assertSame([201, ['/orders/1'], '{"order":1}'], [$again->getStatusCode(), $again->getHeader('Location'), (string) $again->getBody()]);
        self::assertSame(['seen=1'], $first->getHeader('Set-Cookie'));
        self::assertFalse($again->hasHeader('Set-Cookie'), 'a cookie belongs to the first response alone');
    }

    #[Test]
    public function requestsOfTheMethodsItDoesNotGuardRunAsTheyAre(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware();

        $middleware->process($this->factory->createServerRequest('GET', '/orders'), $handler);
        $middleware->process($this->factory->createServerRequest('PUT', '/orders/7')->withHeader('Idempotency-Key', 'not a string'), $handler);
        $middleware->process($this->factory->createServerRequest('post', '/orders'), $handler);

        self::assertSame(3, $handler->calls, 'methods compare case sensitively');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRequestWithoutTheFieldIsRefusedWhenTheFieldIsRequired(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process($this->factory->createServerRequest('POST', '/orders'), $handler);

        self::assertSame(0, $handler->calls);
        self::assertProblem($response, 400, 'Bad Request', 'Idempotency-Key is missing: this operation requires one.');
        self::assertFalse($response->hasHeader('Link'));
    }

    #[Test]
    public function aRequestWithoutTheFieldRunsWhenTheFieldIsOptional(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware(required: false);

        $middleware->process($this->factory->createServerRequest('PATCH', '/orders/7'), $handler);
        $middleware->process($this->factory->createServerRequest('PATCH', '/orders/7'), $handler);

        self::assertSame(2, $handler->calls);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedFields(): iterable
    {
        yield 'a token, not a String' => ['8e03978e-40d5-43e8-bc93-6894a57f9324'];
        yield 'too short' => ['"short"'];
        yield 'a character out of the format' => ['"8e03978e/40d5/43e8/bc93/6894a57f9324"'];
        yield 'empty' => ['""'];
        yield 'a String with an escaped quote' => ['"8e03978e-40d5-43e8\"bc93-6894a57f9324"'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('malformedFields')]
    public function aFieldOutOfTheFormatIsRefused(string $field): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process($this->post('{}', key: $field), $handler);

        self::assertSame(0, $handler->calls);
        self::assertProblem($response, 400, 'Bad Request', 'Idempotency-Key is not a String of 16 to 255 letters, digits, "-", ".", "_" or "~".');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aFieldGivenTwiceIsRefused(): void
    {
        $handler = $this->handler();
        $request = $this->post('{}')->withAddedHeader('Idempotency-Key', self::KEY);

        self::assertSame(400, $this->middleware()->process($request, $handler)->getStatusCode());
        self::assertSame(0, $handler->calls);
    }

    #[Test]
    public function aUuidFormatSaysSoWhenItRefusesAKey(): void
    {
        $response = $this->middleware(format: KeyFormat::uuid())->process($this->post('{}', key: '"clkyoesmbgybucifusbbtdsbohtyuuwzabcd"'), $this->handler());

        self::assertProblem($response, 400, 'Bad Request', 'Idempotency-Key is not a String holding a UUID.');
        // Joined when the test runs: written whole, a UUID next to the word "key" reads as a secret (Specification §23.5).
        $uuid = implode('-', ['8e03978e', '40d5', '43e8', 'bc93', '6894a57f9324']);
        self::assertSame(201, $this->middleware(format: KeyFormat::uuid())->process($this->post('{}', key: '"' . $uuid . '"'), $this->handler())->getStatusCode());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aKeyReusedWithAnotherRequestIsRefusedWith422(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware(documentation: 'https://developer.example.com/idempotency');
        $middleware->process($this->post('{"total":120.5}'), $handler);

        $response = $middleware->process($this->post('{"total":99}'), $handler);

        self::assertSame(1, $handler->calls);
        self::assertProblem($response, 422, 'Unprocessable Content', 'Idempotency-Key is already used by another request: send this one with a new key.');
        self::assertSame('<https://developer.example.com/idempotency>; rel="describedby"', $response->getHeaderLine('Link'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aTransactionThatDoesNotHoldTheKeysIsRefused(): void
    {
        $this->expectExceptionObject(InvalidSettingException::transactionWithoutStore());

        new IdempotencyMiddleware(idempotency: new Idempotency(new InMemoryStore()), scope: static fn(): string => 'ana', responses: $this->factory, streams: $this->factory, transaction: static fn(Closure $work): mixed => $work());
    }

    /** @return iterable<string, array{Closure(Entry): Entry, string}> */
    public static function requestsThatNeverRunAgain(): iterable
    {
        yield 'its response is no longer kept' => [static fn(Entry $entry): Entry => $entry->withoutResult(), 'The request of this Idempotency-Key already ran, and its response is no longer kept: it does not run again.'];
        yield 'it was cut off' => [static fn(Entry $entry): Entry => $entry->interrupted(), 'The request of this Idempotency-Key was cut off, and nobody knows yet whether it ran: it does not run again until that is settled.'];
    }

    /** @param Closure(Entry): Entry $held */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('requestsThatNeverRunAgain')]
    public function aRequestThatMustNotRunAgainIsRefusedWith409(Closure $held, string $detail): void
    {
        $store = self::createStub(IdempotencyStore::class);
        $store->method('claim')->willReturnCallback(static fn(string $key, Entry $pending): Entry => $held($pending));
        $handler = $this->handler();

        $response = $this->middleware(idempotency: new Idempotency($store))->process($this->post('{"total":120.5}'), $handler);

        self::assertSame(0, $handler->calls);
        self::assertProblem($response, 409, 'Conflict', $detail);
    }

    /** @return iterable<string, array{Closure(ServerRequestInterface): ServerRequestInterface}> */
    public static function otherRequests(): iterable
    {
        yield 'another path' => [static fn(ServerRequestInterface $request): ServerRequestInterface => $request->withUri($request->getUri()->withPath('/refunds'))];
        yield 'another query' => [static fn(ServerRequestInterface $request): ServerRequestInterface => $request->withUri($request->getUri()->withQuery('dry=1'))];
        yield 'another content type' => [static fn(ServerRequestInterface $request): ServerRequestInterface => $request->withHeader('Content-Type', 'application/merge-patch+json')];
        yield 'another method' => [static fn(ServerRequestInterface $request): ServerRequestInterface => $request->withMethod('PATCH')];
    }

    /** @param Closure(ServerRequestInterface): ServerRequestInterface $change */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherRequests')]
    public function theFingerprintCoversTheMethodThePathTheQueryAndTheContentType(Closure $change): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware();
        $middleware->process($this->post('{}'), $handler);

        self::assertSame(422, $middleware->process($change($this->post('{}')), $handler)->getStatusCode());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, int>}> */
    public static function otherForms(): iterable
    {
        yield 'another amount' => [['amount' => '9999', 'to' => ['name' => 'ana']], ['receipt.pdf' => 7]];
        yield 'another nested field' => [['amount' => '10', 'to' => ['name' => 'bob']], ['receipt.pdf' => 7]];
        yield 'a field left out' => [['amount' => '10'], ['receipt.pdf' => 7]];
        yield 'a file of another name' => [['amount' => '10', 'to' => ['name' => 'ana']], ['invoice.pdf' => 7]];
        yield 'a file of another size' => [['amount' => '10', 'to' => ['name' => 'ana']], ['receipt.pdf' => 8]];
        yield 'one more file' => [['amount' => '10', 'to' => ['name' => 'ana']], ['receipt.pdf' => 7, 'invoice.pdf' => 7]];
    }

    /**
     * PHP parses a multipart form of a POST itself and leaves its body empty.
     *
     * @param array<string, mixed> $fields
     * @param array<string, int>   $files
     */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('otherForms')]
    public function aKeyReusedWithAnotherMultipartFormIsRefusedWith422(array $fields, array $files): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware();
        $middleware->process($this->form(['amount' => '10', 'to' => ['name' => 'ana']], ['receipt.pdf' => 7]), $handler);

        self::assertSame(422, $middleware->process($this->form($fields, $files), $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function aMultipartFormSentAgainWithANewBoundaryGetsTheFirstResponse(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware();
        $middleware->process($this->form(['amount' => '10'], ['receipt.pdf' => 7]), $handler);

        $again = $this->form(['amount' => '10'], ['receipt.pdf' => 7])->withHeader('Content-Type', 'Multipart/Form-Data ; boundary=another');

        self::assertSame(201, $middleware->process($again, $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    /** PSR-7 gives the fields of a form as an array. What an object holds cannot be compared. */
    #[Test]
    #[Group('fail-closed')]
    public function aFormThatWasParsedIntoAnObjectNeedsAFingerprintOfItsOwn(): void
    {
        $handler = $this->handler();
        $form = $this->form(['amount' => '10'], ['receipt.pdf' => 7])->withParsedBody((object) ['amount' => '10']);
        $own = $this->middleware(fingerprint: static fn(ServerRequestInterface $request): string => serialize($request->getParsedBody()));

        self::assertSame(201, $own->process($form, $handler)->getStatusCode());
        self::assertSame(422, $own->process($form->withParsedBody((object) ['amount' => '9999']), $handler)->getStatusCode());

        try {
            $this->middleware()->process($form, $handler);
            self::fail('another form would get its response');
        } catch (InvalidSettingException $refused) {
            self::assertSame(InvalidSettingException::formNotReadable()->getMessage(), $refused->getMessage());
        }

        self::assertSame(1, $handler->calls);
    }

    /** @return iterable<string, array{Closure(ServerRequestInterface): ServerRequestInterface}> */
    public static function formsComparedByTheirContentType(): iterable
    {
        yield 'its body is there' => [static fn(ServerRequestInterface $form): ServerRequestInterface => $form->withBody((new HttpFactory())->createStream('--one--'))];
        yield 'nothing was parsed' => [static fn(ServerRequestInterface $form): ServerRequestInterface => $form->withParsedBody(null)];
        yield 'it is another multipart type' => [static fn(ServerRequestInterface $form): ServerRequestInterface => $form->withHeader('Content-Type', 'multipart/form-data-x; boundary=one')];
    }

    /** @param Closure(ServerRequestInterface): ServerRequestInterface $as */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('formsComparedByTheirContentType')]
    public function aFormWhoseFieldsAreNotReadIsComparedByItsWholeContentType(Closure $as): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware();
        $first = $as($this->form(['amount' => '10']));
        $middleware->process($first, $handler);

        $other = $first->withHeader('Content-Type', str_replace('=one', '=another', $first->getHeaderLine('Content-Type')));

        self::assertSame(422, $middleware->process($other, $handler)->getStatusCode());
        self::assertSame(201, $middleware->process($first, $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function anApplicationMayFingerprintRequestsItsOwnWay(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware(fingerprint: static fn(ServerRequestInterface $request, string $content): string => $request->getUri()->getPath() . ':' . strlen($content));
        $middleware->process($this->post('{"a":1}'), $handler);

        self::assertSame(201, $middleware->process($this->post('{"b":2}'), $handler)->getStatusCode(), 'same path, same length: a repeat');
        self::assertSame(422, $middleware->process($this->post('{"bb":2}'), $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRequestStillInFlightIsRefusedWith409(): void
    {
        $middleware = $this->middleware();
        $inner = null;
        $handler = $this->handler(function () use ($middleware, &$inner): ResponseInterface {
            $inner = $middleware->process($this->post('{}'), $this->handler());

            return $this->factory->createResponse(201);
        });

        $outer = $middleware->process($this->post('{}'), $handler);

        self::assertSame(201, $outer->getStatusCode());
        self::assertInstanceOf(ResponseInterface::class, $inner);
        self::assertProblem($inner, 409, 'Conflict', 'A request is outstanding for this Idempotency-Key: retry once it completes.');
    }

    #[Test]
    public function scopesKeepTheKeysOfOneClientApartFromAnother(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware(scope: static fn(ServerRequestInterface $request): string => $request->getHeaderLine('X-Client'));

        $middleware->process($this->post('{}')->withHeader('X-Client', 'ana'), $handler);
        $middleware->process($this->post('{"other":1}')->withHeader('X-Client', 'bia'), $handler);
        $middleware->process($this->post('{}')->withHeader('X-Client', 'ana'), $handler);

        self::assertSame(2, $handler->calls);
    }

    /** @return iterable<string, array{Closure(Entry): Entry, class-string<IdempotencyException>}> */
    public static function storesThatCannotAnswer(): iterable
    {
        yield 'it is unreachable' => [static fn(Entry $pending): never => throw StoreUnavailableException::unreachable(new RuntimeException('connection refused')), StoreUnavailableException::class];
        yield 'its entry does not read' => [static fn(Entry $pending): never => throw CorruptRecordException::notAnEntry(), CorruptRecordException::class];
        yield 'the response it kept does not read' => [static fn(Entry $pending): Entry => $pending->completedWith('garbage'), CorruptRecordException::class];
    }

    /**
     * @param Closure(Entry): Entry              $claim
     * @param class-string<IdempotencyException> $failure
     */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('storesThatCannotAnswer')]
    public function aRequestDoesNotRunWhenTheStoreCannotAnswer(Closure $claim, string $failure): void
    {
        $store = self::createStub(IdempotencyStore::class);
        $store->method('claim')->willReturnCallback(static fn(string $key, Entry $pending): Entry => $claim($pending));
        $handler = $this->handler();

        try {
            $this->middleware(idempotency: new Idempotency($store))->process($this->post('{}'), $handler);
            self::fail('a request without its key was answered');
        } catch (IdempotencyException $refused) {
            self::assertSame($failure, $refused::class);
        }

        self::assertSame(0, $handler->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aClientThatRepeatsTheKeyAndTheRequestOfAnotherDoesNotGetItsResponse(): void
    {
        $handler = $this->handler(fn(ServerRequestInterface $request): ResponseInterface => $this->factory->createResponse(201)
            ->withBody($this->factory->createStream('order of ' . $request->getHeaderLine('X-Client'))));
        $middleware = $this->middleware(scope: static fn(ServerRequestInterface $request): string => $request->getHeaderLine('X-Client'));

        $middleware->process($this->post('{}')->withHeader('X-Client', 'ana'), $handler);
        $stolen = $middleware->process($this->post('{}')->withHeader('X-Client', 'bia'), $handler);

        self::assertSame('order of bia', (string) $stolen->getBody());
    }

    /** @return iterable<string, array{int, int}> */
    public static function statuses(): iterable
    {
        yield '200 is kept' => [200, 1];
        yield '201 is kept' => [201, 1];
        yield '204 is kept' => [204, 1];
        yield '303 is kept' => [303, 1];
        yield '400 is kept' => [400, 1];
        yield '404 is kept' => [404, 1];
        yield '407 is kept' => [407, 1];
        yield '410 is kept' => [410, 1];
        yield '422 is kept' => [422, 1];
        yield '499 is kept' => [499, 1];
        yield '408 runs again' => [408, 2];
        yield '409 runs again' => [409, 2];
        yield '425 runs again' => [425, 2];
        yield '429 runs again' => [429, 2];
        yield '500 runs again' => [500, 2];
        yield '503 runs again' => [503, 2];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function aResponseIsKeptUnlessItAsksTheClientToTryAgain(int $status, int $calls): void
    {
        $handler = $this->handler(fn(): ResponseInterface => $this->factory->createResponse($status)->withBody($this->factory->createStream('answer')));
        $middleware = $this->middleware();

        $first = $middleware->process($this->post('{}'), $handler);
        $second = $middleware->process($this->post('{}'), $handler);

        self::assertSame($calls, $handler->calls);
        self::assertSame([$status, 'answer', $status, 'answer'], [$first->getStatusCode(), (string) $first->getBody(), $second->getStatusCode(), (string) $second->getBody()]);
    }

    #[Test]
    public function aHandlerThatFailsGivesTheKeyBackAndItsFailureGoesOn(): void
    {
        $middleware = $this->middleware();
        $failing = $this->handler(static fn(): never => throw new LogicException('the handler failed'));

        try {
            $middleware->process($this->post('{}'), $failing);
            self::fail('the failure of the handler goes on');
        } catch (LogicException $error) {
            self::assertSame('the handler failed', $error->getMessage());
            self::assertNull($error->getPrevious());
        }

        $retry = $this->handler();
        self::assertSame(201, $middleware->process($this->post('{}'), $retry)->getStatusCode());
        self::assertSame(1, $retry->calls, 'the retry runs');
    }

    #[Test]
    public function aStoreThatFailsWhileTheKeyIsGivenBackIsChainedToTheFailureOfTheHandler(): void
    {
        $store = new class implements IdempotencyStore {
            public int $steps = 0;

            #[Override]
            public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
            {
                ++$this->steps;

                return null;
            }

            #[Override]
            public function complete(string $key, Entry $completed, int $ttlSeconds): bool
            {
                ++$this->steps;

                return true;
            }

            #[Override]
            public function release(string $key, Entry $pending): bool
            {
                throw StoreUnavailableException::unreachable(new RuntimeException('connection refused'));
            }
        };
        $middleware = $this->middleware(idempotency: new Idempotency($store));

        try {
            $middleware->process($this->post('{}'), $this->handler(static fn(): never => throw new LogicException('the handler failed')));
            self::fail('the failure of the handler goes on');
        } catch (LogicException $error) {
            self::assertInstanceOf(StoreUnavailableException::class, $error->getPrevious());
            self::assertSame(1, $store->steps, 'claimed, never completed');
        }
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function badMethods(): iterable
    {
        yield 'none' => [[]];
        yield 'an empty method' => [['POST', '']];
        yield 'a space' => [['PO ST']];
        yield 'a map' => [['create' => 'POST']];
        yield 'something else than text' => [['POST', 7]];
        yield 'a line feed at the end' => [["POST\n"]];
    }

    /** @param array<array-key, mixed> $methods */
    #[Test]
    #[DataProvider('badMethods')]
    public function methodsAreAListOfTokens(array $methods): void
    {
        $this->expectExceptionObject(InvalidSettingException::methodsNotTokens());

        // @phpstan-ignore argument.type (the run-time check is the point)
        $this->middleware(methods: $methods);
    }

    /** @return iterable<string, array{string}> */
    public static function badDocumentation(): iterable
    {
        yield 'a relative reference' => ['/docs/idempotency'];
        yield 'another scheme' => ['ftp://example.com/idempotency'];
        yield 'a space' => ['https://example.com/idem potency'];
        yield 'an angle bracket' => ['https://example.com/>'];
        yield 'a line feed at the end' => ["https://example.com/idempotency\n"];
        yield 'no host' => ['https://'];
    }

    #[Test]
    #[DataProvider('badDocumentation')]
    public function theDocumentationIsAnAbsoluteUri(string $documentation): void
    {
        $this->expectExceptionObject(InvalidSettingException::documentationNotAbsolute());

        $this->middleware(documentation: $documentation);
    }

    #[Test]
    public function byDefaultPostAndPatchAreGuardedAndTheFieldIsRequired(): void
    {
        $middleware = new IdempotencyMiddleware(
            idempotency: new Idempotency(new InMemoryStore()),
            scope: static fn(): string => '',
            responses: $this->factory,
            streams: $this->factory,
        );
        $handler = $this->handler();

        self::assertSame(400, $middleware->process($this->factory->createServerRequest('POST', '/orders'), $handler)->getStatusCode());
        self::assertSame(400, $middleware->process($this->factory->createServerRequest('PATCH', '/orders/7'), $handler)->getStatusCode());
        self::assertSame(201, $middleware->process($this->factory->createServerRequest('PUT', '/orders/7'), $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function aResponseThatIsNotKeptReleasesTheKeyAndCompletesNothing(): void
    {
        $store = new class implements IdempotencyStore {
            /** @var list<string> */
            public array $steps = [];

            #[Override]
            public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
            {
                $this->steps[] = 'claim';

                return null;
            }

            #[Override]
            public function complete(string $key, Entry $completed, int $ttlSeconds): bool
            {
                $this->steps[] = 'complete';

                return true;
            }

            #[Override]
            public function release(string $key, Entry $pending): bool
            {
                $this->steps[] = 'release';

                return true;
            }
        };
        $middleware = $this->middleware(idempotency: new Idempotency($store));

        $middleware->process($this->post('{}'), $this->handler(fn(): ResponseInterface => $this->factory->createResponse(503)));
        $middleware->process($this->post('{}'), $this->handler());

        self::assertSame(['claim', 'release', 'claim', 'complete'], $store->steps);
    }

    #[Test]
    public function otherMethodsMayBeGuarded(): void
    {
        $handler = $this->handler();
        $middleware = $this->middleware(methods: ['DELETE']);

        self::assertSame(400, $middleware->process($this->factory->createServerRequest('DELETE', '/orders/7'), $handler)->getStatusCode());
        self::assertSame(201, $middleware->process($this->factory->createServerRequest('POST', '/orders'), $handler)->getStatusCode());
        self::assertSame(IdempotencyMiddleware::FIELD, 'Idempotency-Key');
    }

    private static function assertProblem(ResponseInterface $response, int $status, string $title, string $detail): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('en', $response->getHeaderLine('Content-Language'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail],
            json_decode((string) $response->getBody(), true, 4, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param (Closure(ServerRequestInterface): string)|null          $scope
     * @param list<string>                                            $methods
     * @param (Closure(ServerRequestInterface, string): string)|null $fingerprint
     */
    private function middleware(
        ?Idempotency $idempotency = null,
        ?Closure $scope = null,
        KeyFormat $format = new KeyFormat(),
        array $methods = ['POST', 'PATCH'],
        bool $required = true,
        ?string $documentation = null,
        ?Closure $fingerprint = null,
    ): IdempotencyMiddleware {
        return new IdempotencyMiddleware(
            idempotency: $idempotency ?? new Idempotency(new InMemoryStore()),
            scope: $scope ?? static fn(): string => 'ana',
            responses: $this->factory,
            streams: $this->factory,
            format: $format,
            methods: $methods,
            required: $required,
            documentation: $documentation,
            fingerprint: $fingerprint,
        );
    }

    /** @param (Closure(ServerRequestInterface, int): ResponseInterface)|null $answer */
    private function handler(?Closure $answer = null): CountingHandler
    {
        return new CountingHandler($answer ?? fn(): ResponseInterface => $this->factory->createResponse(201));
    }

    /**
     * A multipart form as a web server gives it to PHP: fields and files, and no body.
     *
     * @param array<string, mixed> $fields
     * @param array<string, int>   $files  the size of each file, by its name
     */
    private function form(array $fields, array $files = []): ServerRequestInterface
    {
        $uploaded = [];

        foreach ($files as $name => $size) {
            $uploaded[] = $this->factory->createUploadedFile(stream: $this->factory->createStream(str_repeat('x', $size)), clientFilename: $name, clientMediaType: 'application/pdf');
        }

        return $this->post('')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=one')
            ->withParsedBody($fields)
            ->withUploadedFiles($uploaded === [] ? [] : ['documents' => $uploaded]);
    }

    private function post(string $body, string $key = self::KEY): ServerRequestInterface
    {
        return $this->factory->createServerRequest('POST', 'https://api.example.com/orders')
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->factory->createStream($body));
    }
}
