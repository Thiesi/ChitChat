<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Http\ApiException;
use ChitChat\Http\LookupInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** #514: a lookup's parameters come from the query string of a GET or the JSON body of a POST. */
final class LookupInputTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedServer;
    /** @var array<string, mixed> */
    private array $savedGet;
    /** @var ?array<string, mixed> */
    private ?array $savedSession;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedSession = $_SESSION ?? null;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        if ($this->savedSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->savedSession;
        }
    }

    public function testAGetReadsTheQueryStringAsBefore(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['search' => 'ann_', 'room_id' => '42', 'limit' => '8'];
        $input = LookupInput::read();

        self::assertSame('ann_', $input->string('search'));
        self::assertSame('ann_', $input->optionalString('search'));
        self::assertSame(42, $input->integer('room_id'));
        self::assertSame(8, $input->optionalInteger('limit'));
        self::assertNull($input->optionalString('filter'));
        self::assertNull($input->optionalInteger('after_id'));
        self::assertValidationError(static fn () => $input->string('filter'), 'filter must be a string query parameter.');
        self::assertValidationError(static fn () => $input->integer('after_id'), 'after_id must be an integer query parameter.');
    }

    public function testAGetNeedsNoCsrfHeader(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $_SESSION = ['csrf_token' => str_repeat('a', 64)];
        $_GET = ['search' => 'ann'];

        self::assertSame('ann', LookupInput::read()->string('search'));
    }

    public function testABodyIsTypedAsJsonAndNeverFallsBackToTheAddress(): void
    {
        // What a POST would leave in its address is ignored, also for a parameter the body lacks.
        $_GET = ['search' => 'from-the-address', 'limit' => '50', 'filter' => 'staff'];
        $input = LookupInput::fromBody(['search' => 'ann_', 'room_id' => 42, 'limit' => 8, 'cursor' => null]);

        self::assertSame('ann_', $input->string('search'));
        self::assertSame('ann_', $input->optionalString('search'));
        self::assertSame(42, $input->integer('room_id'));
        self::assertSame(8, $input->optionalInteger('limit'));
        self::assertNull($input->optionalString('filter'));
        self::assertNull($input->optionalString('cursor'));
        self::assertNull($input->optionalInteger('after_id'));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function wronglyTypedBodies(): iterable
    {
        yield 'a number as the term' => [['search' => 5], 'string', 'search', 'search must be a string.'];
        yield 'no term' => [[], 'string', 'search', 'search must be a string.'];
        yield 'a list as the term' => [['search' => ['a']], 'optionalString', 'search', 'search must be a string or null.'];
        yield 'a numeric string as the room' => [['room_id' => '42'], 'integer', 'room_id', 'room_id must be an integer.'];
        yield 'no room' => [[], 'integer', 'room_id', 'room_id must be an integer.'];
        yield 'a fraction as the limit' => [['limit' => 8.5], 'optionalInteger', 'limit', 'limit must be an integer or null.'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('wronglyTypedBodies')]
    public function testABodyWithTheWrongTypeIsRefused(array $body, string $method, string $key, string $message): void
    {
        $input = LookupInput::fromBody($body);

        self::assertValidationError(static fn () => $input->{$method}($key), $message);
    }

    public function testAPostNeedsTheCsrfHeaderOfItsSession(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION = ['csrf_token' => str_repeat('a', 64)];
        $_GET = ['search' => 'from-the-address'];

        // However the method is spelled: PHP passes it on as the client sent it.
        foreach (['POST', 'post', 'Post'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            foreach ([null, '', str_repeat('b', 64)] as $header) {
                if ($header === null) {
                    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
                } else {
                    $_SERVER['HTTP_X_CSRF_TOKEN'] = $header;
                }
                try {
                    LookupInput::read();
                    self::fail('A POST without the session\'s CSRF token must be refused.');
                } catch (ApiException $exception) {
                    self::assertSame(403, $exception->status, $method);
                    self::assertSame('csrf_failed', $exception->errorCode, $method);
                }
            }
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';

        // With the token it is read from the body (empty on the command line), not the address.
        $_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('a', 64);
        $input = LookupInput::read();
        self::assertNull($input->optionalString('search'));
        self::assertValidationError(static fn () => $input->string('search'), 'search must be a string.');
    }

    public function testOtherMethodsAreRefusedBeforeAnythingIsRead(): void
    {
        foreach (['PUT', 'DELETE', 'HEAD', 'PATCH', 'OPTIONS'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            foreach ([LookupInput::requireMethod(...), LookupInput::read(...)] as $call) {
                try {
                    $call();
                    self::fail($method . ' should be refused.');
                } catch (ApiException $exception) {
                    self::assertSame(405, $exception->status, $method);
                    self::assertSame('method_not_allowed', $exception->errorCode, $method);
                }
            }
        }
    }

    public function testBothFormsPassTheMethodCheck(): void
    {
        foreach (['GET', 'get', 'POST', 'post'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            LookupInput::requireMethod();
        }
        $this->addToAssertionCount(1);
    }

    private static function assertValidationError(callable $read, string $message): void
    {
        try {
            $read();
            self::fail('Expected a validation error: ' . $message);
        } catch (ApiException $exception) {
            self::assertSame(400, $exception->status);
            self::assertSame('validation_error', $exception->errorCode);
            self::assertSame($message, $exception->getMessage());
        }
    }
}
