<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Exception;

use Closure;
use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Idempotency\Exception\ClaimNotAcquiredException;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyCode;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidKeyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionBoundaryException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Each named constructor of each final exception: its code, its family
 * and its message (KaririCode Specification 4.8.1 §8.4, ADR-004).
 */
#[CoversClass(InvalidKeyException::class)]
#[CoversClass(ClaimNotAcquiredException::class)]
#[CoversClass(TransactionBoundaryException::class)]
#[CoversClass(StoreUnavailableException::class)]
#[CoversClass(CorruptRecordException::class)]
#[CoversClass(InvalidSettingException::class)]
#[CoversClass(IdempotencyCode::class)]
final class NamedConstructorsTest extends TestCase
{
    /** @return iterable<string, array{Closure(): IdempotencyException, IdempotencyCode, class-string, string}> */
    public static function constructors(): iterable
    {
        yield 'InvalidKeyException::outOfFormat' => [static fn(): IdempotencyException => InvalidKeyException::outOfFormat(), IdempotencyCode::InvalidKey, Protocol::class, '[IDEM_5500] An idempotency key has the length its format sets, in letters, digits, "-", ".", "_" and "~".'];
        yield 'InvalidKeyException::notAUuid' => [static fn(): IdempotencyException => InvalidKeyException::notAUuid(), IdempotencyCode::InvalidKey, Protocol::class, '[IDEM_5500] An idempotency key of this API is a UUID in its text form (RFC 9562).'];
        yield 'ClaimNotAcquiredException::notAcquired' => [static fn(): IdempotencyException => ClaimNotAcquiredException::notAcquired(), IdempotencyCode::ClaimNotAcquired, Configuration::class, '[IDEM_5520] complete() and abandon() take a claim that begin() acquired or recover() found; any other claim holds nothing to settle.'];
        yield 'TransactionBoundaryException::claimOutside' => [static fn(): IdempotencyException => TransactionBoundaryException::claimOutside(), IdempotencyCode::TransactionBoundary, Configuration::class, '[IDEM_5521] PdoStore claims a key inside the transaction of the effect: open the transaction, then claim.'];
        yield 'TransactionBoundaryException::releaseInside' => [static fn(): IdempotencyException => TransactionBoundaryException::releaseInside(), IdempotencyCode::TransactionBoundary, Configuration::class, '[IDEM_5521] A key is not given back inside a transaction, where what its request wrote could commit without it: roll the transaction back.'];
        yield 'TransactionBoundaryException::keyLost' => [static fn(): IdempotencyException => TransactionBoundaryException::keyLost(), IdempotencyCode::TransactionBoundary, Configuration::class, '[IDEM_5521] The request ended the transaction of its key, so its response cannot be kept with what it wrote.'];
        yield 'TransactionBoundaryException::responseNotKept' => [static fn(): IdempotencyException => TransactionBoundaryException::responseNotKept(), IdempotencyCode::TransactionBoundary, Configuration::class, '[IDEM_5521] A response that asks to try again is not kept: its transaction is rolled back.'];
        yield 'TransactionBoundaryException::notRun' => [static fn(): IdempotencyException => TransactionBoundaryException::notRun(), IdempotencyCode::TransactionBoundary, Configuration::class, '[IDEM_5521] The transaction given to the middleware did not run the request.'];
        yield 'StoreUnavailableException::unreachable' => [static fn(): IdempotencyException => StoreUnavailableException::unreachable(new RuntimeException('down')), IdempotencyCode::StoreUnavailable, Runtime::class, '[IDEM_5540] The store of idempotency keys could not be reached.'];
        yield 'StoreUnavailableException::commandRejected' => [static fn(): IdempotencyException => StoreUnavailableException::commandRejected(), IdempotencyCode::StoreUnavailable, Runtime::class, '[IDEM_5540] The store of idempotency keys refused a command.'];
        yield 'StoreUnavailableException::statementFailed' => [static fn(): IdempotencyException => StoreUnavailableException::statementFailed(new RuntimeException('no such table')), IdempotencyCode::StoreUnavailable, Runtime::class, '[IDEM_5540] The database of the idempotency keys failed a statement.'];
        yield 'StoreUnavailableException::keyVanished' => [static fn(): IdempotencyException => StoreUnavailableException::keyVanished(), IdempotencyCode::StoreUnavailable, Runtime::class, '[IDEM_5540] The database neither kept a key nor showed what holds it: send the request again.'];
        yield 'StoreUnavailableException::malformedReply' => [static fn(): IdempotencyException => StoreUnavailableException::malformedReply(), IdempotencyCode::StoreUnavailable, Runtime::class, '[IDEM_5540] The store of idempotency keys answered with a reply no script of the package returns.'];
        yield 'CorruptRecordException::notAnEntry' => [static fn(): IdempotencyException => CorruptRecordException::notAnEntry(), IdempotencyCode::CorruptRecord, Runtime::class, '[IDEM_5541] A stored record is the JSON of an entry: a version, a token, a fingerprint and a payload or null.'];
        yield 'CorruptRecordException::notAResponse' => [static fn(): IdempotencyException => CorruptRecordException::notAResponse(), IdempotencyCode::CorruptRecord, Runtime::class, '[IDEM_5541] A stored response is the JSON of a status, a reason, headers and a body in base64.'];
        yield 'InvalidSettingException::ttlOutOfRange' => [static fn(): IdempotencyException => InvalidSettingException::ttlOutOfRange(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] A completed key lives from 1 second to 30 days (2592000 seconds).'];
        yield 'InvalidSettingException::lockOutOfRange' => [static fn(): IdempotencyException => InvalidSettingException::lockOutOfRange(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] A key in flight stays locked from 1 second to 1 day (86400 seconds), and no longer than a completed key lives.'];
        yield 'InvalidSettingException::lengthsOutOfRange' => [static fn(): IdempotencyException => InvalidSettingException::lengthsOutOfRange(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] A key format takes from 1 to 255 characters, the least not above the most.'];
        yield 'InvalidSettingException::methodsNotTokens' => [static fn(): IdempotencyException => InvalidSettingException::methodsNotTokens(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The middleware guards a list of one or more HTTP methods, each a token, such as "POST" or "PATCH".'];
        yield 'InvalidSettingException::documentationNotAbsolute' => [static fn(): IdempotencyException => InvalidSettingException::documentationNotAbsolute(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The page that documents the keys is an absolute http or https URI without whitespace, quotes or "<>".'];
        yield 'InvalidSettingException::prefixOutOfRules' => [static fn(): IdempotencyException => InvalidSettingException::prefixOutOfRules(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The prefix of the Redis keys is 1 to 64 printable ASCII characters without spaces.'];
        yield 'InvalidSettingException::tableOutOfRules' => [static fn(): IdempotencyException => InvalidSettingException::tableOutOfRules(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The table of the keys is named with 1 to 63 letters, digits or "_", the first not a digit.'];
        yield 'InvalidSettingException::driverNotSupported' => [static fn(): IdempotencyException => InvalidSettingException::driverNotSupported(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] PdoStore keeps its keys in PostgreSQL, MySQL, MariaDB or SQLite.'];
        yield 'InvalidSettingException::transactionMissing' => [static fn(): IdempotencyException => InvalidSettingException::transactionMissing(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The store keeps a key in the transaction of its request: give the middleware that transaction.'];
        yield 'InvalidSettingException::transactionWithoutStore' => [static fn(): IdempotencyException => InvalidSettingException::transactionWithoutStore(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] A transaction rolls back no key of a store outside its database: give the middleware a store such as PdoStore, or no transaction.'];
        yield 'InvalidSettingException::formNotReadable' => [static fn(): IdempotencyException => InvalidSettingException::formNotReadable(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] The fields of a multipart form that was parsed into an object cannot be told: give the middleware a fingerprint of its own.'];
        yield 'InvalidSettingException::storeNotRecoverable' => [static fn(): IdempotencyException => InvalidSettingException::storeNotRecoverable(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] recover() needs a store that keeps a request that was cut off, such as PdoStore; this one gives its key back.'];
        yield 'InvalidSettingException::serviceNotBound' => [static fn(): IdempotencyException => InvalidSettingException::serviceNotBound(), IdempotencyCode::InvalidSetting, Configuration::class, '[IDEM_5570] IdempotencyServiceProvider needs the PSR-17 factories of responses and streams in the container, each bound to its interface.'];
    }

    /**
     * @param Closure(): IdempotencyException $build
     * @param class-string                    $family
     */
    #[Test]
    #[DataProvider('constructors')]
    public function eachNamedConstructorCarriesItsCodeFamilyAndMessage(Closure $build, IdempotencyCode $code, string $family, string $message): void
    {
        $exception = $build();

        self::assertInstanceOf($family, $exception);
        self::assertSame($code, $exception->errorCode);
        self::assertSame($code->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());
    }

    #[Test]
    public function aFailureKeepsItsCause(): void
    {
        $cause = new RuntimeException('down');

        self::assertSame($cause, StoreUnavailableException::unreachable($cause)->getPrevious());
        self::assertSame($cause, CorruptRecordException::notAnEntry($cause)->getPrevious());
        self::assertSame($cause, CorruptRecordException::notAResponse($cause)->getPrevious());
        self::assertNull(StoreUnavailableException::commandRejected()->getPrevious());
    }

    #[Test]
    public function theCodesSitInTheirBlock(): void
    {
        self::assertSame('IDEM', IdempotencyCode::prefix());
        self::assertSame([5500, 5599], [IdempotencyCode::block()->first, IdempotencyCode::block()->last]);
    }
}
