<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB\Tests\Integration;

use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Exception\Exception;
use MongoDB\Driver\Exception\ExecutionTimeoutException;
use MongoDB\Driver\Exception\ServerException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use ZealPHP\MongoDB\Client;
use ZealPHP\MongoDB\Collection;
use ZealPHP\MongoDB\Database;

use function extension_loaded;
use function getenv;
use function iterator_to_array;
use function phpversion;
use function uniqid;
use function version_compare;

/**
 * A refused operation throws the class and the code the official driver
 * throws, so `catch (BulkWriteException $e)` with code 11000 works.
 */
class ServerErrorsTest extends TestCase
{
    private const DUPLICATE = 11000;

    /** Matches nothing, slowly. */
    private const SLOW = ['$expr' => ['$function' => ['body' => 'function () { sleep(200); return false; }', 'args' => [], 'lang' => 'js']]];

    private static Client $client;
    private Database $db;
    private Collection $col;

    public static function setUpBeforeClass(): void
    {
        if (! extension_loaded('zealphp-mongodb-ext')) {
            self::markTestSkipped('zealphp-mongodb-ext not loaded');
        }

        self::$client = new Client(getenv('MONGODB_URI') ?: 'mongodb://localhost:27017');
    }

    protected function setUp(): void
    {
        $this->db = self::$client->selectDatabase(getenv('MONGODB_DATABASE') ?: 'zealphp_test');
        $this->col = $this->db->selectCollection('phpunit_' . uniqid());
        $this->col->createIndex(['email' => 1], ['name' => 'email_once', 'unique' => true]);
        $this->col->insertMany([['_id' => 1, 'email' => 'a'], ['_id' => 2, 'email' => 'b']]);
    }

    protected function tearDown(): void
    {
        try {
            $this->col->drop();
        } catch (Throwable) {
        }
    }

    /** Extension 2.x types the property as its own class; see ErrorMapper. */
    private static function carriesWriteResult(): bool
    {
        return ! extension_loaded('mongodb') || version_compare((string) phpversion('mongodb'), '2.0.0', '<');
    }

    private static function failure(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('The server accepted the operation.');
    }

    /** @return iterable<string, array{callable(Collection): mixed}> */
    public static function duplicateWrites(): iterable
    {
        yield 'insertOne' => [static fn (Collection $c) => $c->insertOne(['email' => 'a'])];
        yield 'insertMany' => [static fn (Collection $c) => $c->insertMany([['email' => 'c'], ['email' => 'a']])];
        yield 'updateOne' => [static fn (Collection $c) => $c->updateOne(['_id' => 2], ['$set' => ['email' => 'a']])];
        yield 'updateMany' => [static fn (Collection $c) => $c->updateMany(['_id' => 2], ['$set' => ['email' => 'a']])];
        yield 'replaceOne' => [static fn (Collection $c) => $c->replaceOne(['_id' => 2], ['email' => 'a'])];
        yield 'upsert' => [static fn (Collection $c) => $c->updateOne(['_id' => 9], ['$set' => ['email' => 'a']], ['upsert' => true])];
        yield 'bulkWrite' => [static fn (Collection $c) => $c->bulkWrite([['insertOne' => [['email' => 'a']]]])];
    }

    #[DataProvider('duplicateWrites')]
    public function testDuplicateKeyOnAWriteIsABulkWriteException(callable $write): void
    {
        $e = self::failure(fn () => $write($this->col));

        $this->assertInstanceOf(BulkWriteException::class, $e);
        $this->assertSame(self::DUPLICATE, $e->getCode());
        $this->assertStringStartsWith('E11000 duplicate key error', $e->getMessage());
        $this->assertStringContainsString('dup key: { email: "a" }', $e->getMessage());
    }

    public function testWriteResultNamesTheFailedOperation(): void
    {
        if (! self::carriesWriteResult()) {
            $this->markTestSkipped('The official extension 2.x does not let PHP code set it.');
        }

        $e = self::failure(fn () => $this->col->insertMany([['email' => 'c'], ['email' => 'a']]));
        $this->assertInstanceOf(BulkWriteException::class, $e);
        $errors = $e->getWriteResult()->getWriteErrors();
        $this->assertCount(1, $errors);
        $this->assertSame(1, $errors[0]->getIndex());
        $this->assertSame(self::DUPLICATE, $errors[0]->getCode());
        $this->assertSame($e->getMessage(), $errors[0]->getMessage());
    }

    /** @return iterable<string, array{callable(Collection): mixed}> */
    public static function duplicateCommands(): iterable
    {
        yield 'findOneAndUpdate' => [static fn (Collection $c) => $c->findOneAndUpdate(['_id' => 2], ['$set' => ['email' => 'a']])];
        yield 'findOneAndReplace' => [static fn (Collection $c) => $c->findOneAndReplace(['_id' => 2], ['email' => 'a'])];
    }

    #[DataProvider('duplicateCommands')]
    public function testDuplicateKeyOnACommandCarriesTheServersReply(callable $command): void
    {
        $e = self::failure(fn () => $command($this->col));

        $this->assertInstanceOf(CommandException::class, $e);
        $this->assertSame(self::DUPLICATE, $e->getCode());
        $this->assertSame('a', $e->getResultDocument()->keyValue->email);
        $this->assertSame('DuplicateKey', $e->getResultDocument()->codeName);
    }

    /** @return iterable<string, array{callable(Collection): mixed}> */
    public static function slowReads(): iterable
    {
        $limit = ['maxTimeMS' => 20];

        yield 'find' => [static fn (Collection $c) => $c->find(self::SLOW, $limit)->toArray()];
        yield 'find, iterated' => [static fn (Collection $c) => iterator_to_array($c->find(self::SLOW, $limit), false)];
        yield 'findOne' => [static fn (Collection $c) => $c->findOne(self::SLOW, $limit)];
        yield 'countDocuments' => [static fn (Collection $c) => $c->countDocuments(self::SLOW, $limit)];
        yield 'distinct' => [static fn (Collection $c) => $c->distinct('email', self::SLOW, $limit)];
        yield 'aggregate' => [static fn (Collection $c) => iterator_to_array($c->aggregate([['$match' => self::SLOW]], $limit), false)];
    }

    #[DataProvider('slowReads')]
    public function testAReadOverItsTimeLimitIsAnExecutionTimeout(callable $read): void
    {
        $e = self::failure(fn () => $read($this->col));

        $this->assertInstanceOf(ExecutionTimeoutException::class, $e);
        $this->assertSame(50, $e->getCode());
    }

    public function testARefusedReadIsACommandException(): void
    {
        $e = self::failure(fn () => $this->col->find(['$text' => ['$search' => 'x']])->toArray());

        $this->assertInstanceOf(ServerException::class, $e);
        $this->assertSame(27, $e->getCode());
        $this->assertSame('text index required for $text query', $e->getMessage());
    }

    public function testARefusedDatabaseCommandIsACommandException(): void
    {
        $e = self::failure(fn () => $this->db->command(['noSuchCommand' => 1]));

        $this->assertInstanceOf(CommandException::class, $e);
        $this->assertSame(59, $e->getCode());
    }

    public function testAnErrorTheServerDidNotRaiseStaysAsItIs(): void
    {
        self::failure(fn () => $this->col->insertOne(['email' => 'a']));
        $e = self::failure(fn () => $this->col->find([], ['collation' => 'en'])->toArray());

        $this->assertNotInstanceOf(Exception::class, $e);
        $this->assertSame(0, $e->getCode());
    }
}
