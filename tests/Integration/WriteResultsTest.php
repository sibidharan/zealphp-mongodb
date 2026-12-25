<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB\Tests\Integration;

use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use ZealPHP\MongoDB\Client;
use ZealPHP\MongoDB\Collection;

use function extension_loaded;
use function getenv;
use function phpversion;
use function uniqid;
use function version_compare;

/** A write reports what it did: documents it created, and what a bulk write got done before it failed. */
class WriteResultsTest extends TestCase
{
    private static Client $client;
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
        $db = self::$client->selectDatabase(getenv('MONGODB_DATABASE') ?: 'zealphp_test');
        $this->col = $db->selectCollection('phpunit_' . uniqid());
        $this->col->insertOne(['_id' => 'old', 'n' => 1]);
    }

    protected function tearDown(): void
    {
        try {
            $this->col->drop();
        } catch (Throwable) {
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function upserts(): iterable
    {
        yield 'updateOne' => ['updateOne', ['$set' => ['n' => 2]]];
        yield 'updateMany' => ['updateMany', ['$set' => ['n' => 2]]];
        yield 'replaceOne' => ['replaceOne', ['n' => 2]];
    }

    #[DataProvider('upserts')]
    public function testAnUpsertThatCreatesSaysSo(string $method, array $change): void
    {
        $r = $this->col->$method(['_id' => 'new'], $change, ['upsert' => true]);
        $this->assertSame([1, 'new', 0, 0], [$r->getUpsertedCount(), $r->getUpsertedId(), $r->getMatchedCount(), $r->getModifiedCount()]);

        $r = $this->col->$method(['n' => 77], $change, ['upsert' => true]);
        $this->assertSame(1, $r->getUpsertedCount());
        $this->assertInstanceOf(ObjectId::class, $r->getUpsertedId());
    }

    #[DataProvider('upserts')]
    public function testAnUpsertThatFindsTheDocumentCreatesNothing(string $method, array $change): void
    {
        $r = $this->col->$method(['_id' => 'old'], $change, ['upsert' => true]);

        $this->assertSame([0, null, 1, 1], [$r->getUpsertedCount(), $r->getUpsertedId(), $r->getMatchedCount(), $r->getModifiedCount()]);
    }

    public function testBulkWriteReportsUpsertsAndIdsByOperation(): void
    {
        $r = $this->col->bulkWrite([
            ['insertOne' => [['_id' => 'ins']]],
            ['updateOne' => [['_id' => 'old'], ['$set' => ['n' => 5]], ['upsert' => true]]],
            ['updateOne' => [['_id' => 'up'], ['$set' => ['n' => 5]], ['upsert' => true]]],
            ['replaceOne' => [['_id' => 'rep'], ['n' => 5], ['upsert' => true]]],
            ['deleteOne' => [['_id' => 'ins']]],
        ]);

        $this->assertSame(
            [1, 1, 1, 2, 1],
            [$r->getInsertedCount(), $r->getMatchedCount(), $r->getModifiedCount(), $r->getUpsertedCount(), $r->getDeletedCount()],
        );
        $this->assertSame([0 => 'ins'], $r->getInsertedIds());
        $this->assertSame([2 => 'up', 3 => 'rep'], $r->getUpsertedIds());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, list<int>}> */
    public static function orders(): iterable
    {
        yield 'ordered, the default' => [[], ['a', 'old'], [1]];
        yield 'unordered' => [['ordered' => false], ['a', 'b', 'c', 'old'], [1, 3]];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $stored
     * @param list<int>            $failed
     */
    #[DataProvider('orders')]
    public function testAFailedOperationStopsOnlyAnOrderedBulkWrite(array $options, array $stored, array $failed): void
    {
        $e = null;
        try {
            $this->col->bulkWrite([
                ['insertOne' => [['_id' => 'a']]],
                ['insertOne' => [['_id' => 'old']]],
                ['updateOne' => [['_id' => 'b'], ['$set' => ['n' => 5]], ['upsert' => true]]],
                ['insertOne' => [['_id' => 'a']]],
                ['insertOne' => [['_id' => 'c']]],
            ], $options);
        } catch (BulkWriteException $e) {
        }

        $this->assertInstanceOf(BulkWriteException::class, $e);
        $this->assertSame(11000, $e->getCode());
        $ids = [];
        foreach ($this->col->find([], ['sort' => ['_id' => 1]]) as $doc) {
            $ids[] = $doc['_id'];
        }

        $this->assertSame($stored, $ids);

        if (extension_loaded('mongodb') && version_compare((string) phpversion('mongodb'), '2.0.0', '>=')) {
            return;
        }

        $done = $e->getWriteResult();
        $at = [];
        foreach ($done->getWriteErrors() as $error) {
            $at[] = $error->getIndex();
        }

        $this->assertSame($failed, $at);
        $this->assertSame($options === [] ? 1 : 2, $done->getInsertedCount());
        $this->assertSame($options === [] ? [] : [2 => 'b'], $done->getUpsertedIds());
    }
}
