<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use ZealPHP\MongoDB\Client;
use ZealPHP\MongoDB\Collection;

use function array_column;
use function extension_loaded;
use function getenv;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function str_repeat;
use function uniqid;

/**
 * Options given to an operation reach the server. Each case is one where a
 * dropped option returns a wrong answer instead of an error: a queue hands out
 * the wrong item, a case-insensitive search finds nothing.
 */
class OperationOptionsTest extends TestCase
{
    /** Case-insensitive. */
    private const CI = ['locale' => 'en', 'strength' => 2];

    private static Client $client;
    private Collection $col;

    public static function setUpBeforeClass(): void
    {
        if (! extension_loaded('zealphp-mongodb-ext')) {
            self::markTestSkipped('zealphp-mongodb-ext not loaded');
        }

        self::$client = new Client(getenv('MONGODB_URI') ?: 'mongodb://db.selfmade.ninja:27017');
    }

    protected function setUp(): void
    {
        $db = self::$client->selectDatabase(getenv('MONGODB_DATABASE') ?: 'zealphp_test');
        $this->col = $db->selectCollection('phpunit_' . uniqid());
        // Neither first nor last in insertion order is the highest or lowest `at`.
        $this->col->insertMany([
            ['_id' => 1, 'at' => 20, 'name' => 'beta', 'grades' => [80, 85, 90]],
            ['_id' => 2, 'at' => 30, 'name' => 'ALPHA', 'grades' => [10]],
            ['_id' => 3, 'at' => 10, 'name' => 'Gamma', 'grades' => [99]],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->col->drop();
        } catch (Throwable) {
        }
    }

    private function plain(mixed $value): mixed
    {
        return json_decode((string) json_encode($value), true);
    }

    /** @return list<int> */
    private function ids(iterable $cursor): array
    {
        return array_column($this->plain(iterator_to_array($cursor, false)), '_id');
    }

    public function testFindOneAndDeleteTakesTheFirstInSortOrder(): void
    {
        $taken = $this->col->findOneAndDelete([], ['sort' => ['at' => -1], 'projection' => ['at' => 1]]);
        $this->assertSame(['_id' => 2, 'at' => 30], $this->plain($taken));

        $taken = $this->col->findOneAndDelete([], ['sort' => ['at' => 1]]);
        $this->assertSame(3, $this->plain($taken)['_id']);
        $this->assertSame([1], $this->ids($this->col->find()));
    }

    public function testFindOneAndUpdateTakesTheFirstInSortOrder(): void
    {
        $claimed = $this->col->findOneAndUpdate([], ['$set' => ['claimed' => true]], ['sort' => ['at' => 1], 'returnDocument' => 2]);
        $claimed = $this->plain($claimed);
        $this->assertSame(3, $claimed['_id']);
        $this->assertTrue($claimed['claimed']);
    }

    public function testFindOneAndReplaceHonoursSortAndProjection(): void
    {
        $old = $this->col->findOneAndReplace([], ['at' => 5], ['sort' => ['at' => -1], 'projection' => ['name' => 1]]);
        $this->assertSame(['_id' => 2, 'name' => 'ALPHA'], $this->plain($old));
    }

    public function testArrayFiltersReachUpdates(): void
    {
        $update = ['$set' => ['grades.$[high]' => 100]];
        $filters = ['arrayFilters' => [['high' => ['$gte' => 85]]]];

        $this->col->updateOne(['_id' => 1], $update, $filters);
        $this->assertSame([80, 100, 100], $this->plain($this->col->findOne(['_id' => 1]))['grades']);

        $this->col->findOneAndUpdate(['_id' => 3], $update, $filters);
        $this->assertSame([100], $this->plain($this->col->findOne(['_id' => 3]))['grades']);

        $this->col->updateMany([], ['$set' => ['grades.$[low]' => 0]], ['arrayFilters' => [['low' => ['$lt' => 50]]]]);
        $this->assertSame([0], $this->plain($this->col->findOne(['_id' => 2]))['grades']);
    }

    public function testCollationReachesEveryOperation(): void
    {
        $ci = ['collation' => self::CI];
        $filter = ['name' => 'alpha'];

        $this->assertSame([], $this->ids($this->col->find($filter)), 'control: the names differ in case');
        $this->assertSame([2], $this->ids($this->col->find($filter, $ci)));
        $this->assertSame(2, $this->plain($this->col->findOne($filter, $ci))['_id'] ?? null);
        $this->assertSame(1, $this->col->countDocuments($filter, $ci));
        $this->assertSame([2], $this->ids($this->col->aggregate([['$match' => $filter]], $ci)));
        $this->assertSame(['ALPHA'], $this->plain($this->col->distinct('name', $filter, $ci)));
        $this->assertSame(1, $this->col->updateOne($filter, ['$set' => ['a' => 1]], $ci)->getMatchedCount());
        $this->assertSame(1, $this->col->updateMany($filter, ['$set' => ['b' => 1]], $ci)->getMatchedCount());
        $this->assertSame(2, $this->plain($this->col->findOneAndUpdate($filter, ['$set' => ['c' => 1]], $ci))['_id'] ?? null);
        $this->assertSame(1, $this->col->replaceOne($filter, ['name' => 'ALPHA'], $ci)->getMatchedCount());
        $this->assertSame(1, $this->col->deleteOne($filter, $ci)->getDeletedCount());
        $this->assertSame(1, $this->col->deleteMany(['name' => 'BETA'], $ci)->getDeletedCount());
        $this->assertSame([3], $this->ids($this->col->find()));
    }

    public function testCollationOrdersACaseInsensitiveSort(): void
    {
        $this->assertSame([2, 3, 1], $this->ids($this->col->find([], ['sort' => ['name' => 1]])), 'control: capitals first');
        $this->assertSame([2, 1, 3], $this->ids($this->col->find([], ['sort' => ['name' => 1], 'collation' => self::CI])));
    }

    public function testCountHonoursLimitAndSkip(): void
    {
        $this->assertSame(2, $this->col->countDocuments([], ['limit' => 2]));
        $this->assertSame(1, $this->col->countDocuments([], ['skip' => 2]));
        $this->assertSame(3, $this->col->countDocuments([], ['limit' => 0]), '0 is no limit');
        $this->assertSame(3, $this->col->countDocuments([], ['limit' => null]), 'null is not given');
    }

    public function testAggregateHonoursLetAndAllowDiskUse(): void
    {
        $pipeline = [['$match' => ['$expr' => ['$gt' => ['$at', '$$floor']]]], ['$sort' => ['at' => 1]]];
        $this->assertSame([1, 2], $this->ids($this->col->aggregate($pipeline, ['let' => ['floor' => 15], 'allowDiskUse' => true])));
    }

    public function testHintNamesTheIndexToUse(): void
    {
        $this->col->createIndex(['at' => 1], ['name' => 'by_at']);
        $this->assertSame([3, 1, 2], $this->ids($this->col->find([], ['hint' => 'by_at'])));
        $this->assertSame([3, 1, 2], $this->ids($this->col->find([], ['hint' => ['at' => 1]])));

        $this->expectException(Throwable::class);
        $this->ids($this->col->find([], ['hint' => 'no_such_index']));
    }

    public function testFindReturnsIndexKeysAndRecordIds(): void
    {
        $this->col->createIndex(['at' => 1], ['name' => 'by_at']);
        $keys = $this->plain(iterator_to_array($this->col->find(['at' => 10], ['hint' => 'by_at', 'returnKey' => true]), false));
        $this->assertSame([['at' => 10]], $keys);

        $one = $this->plain($this->col->findOne(['_id' => 1], ['showRecordId' => true]));
        $this->assertArrayHasKey('$recordId', $one);

        $bounded = $this->col->find([], ['hint' => ['at' => 1], 'min' => ['at' => 10], 'max' => ['at' => 30]]);
        $this->assertSame([3, 1], $this->ids($bounded), 'max is exclusive');
    }

    public function testASmallBatchSizeStillReturnsEverything(): void
    {
        foreach ([0, 1, 2] as $size) {
            $this->assertSame([1, 2, 3], $this->ids($this->col->find([], ['sort' => ['_id' => 1], 'batchSize' => $size])));
            $this->assertSame([1, 2, 3], $this->ids($this->col->aggregate([['$sort' => ['_id' => 1]]], ['batchSize' => $size])));
        }
    }

    public function testMaxTimeStopsASlowQuery(): void
    {
        $docs = [];
        for ($i = 0; $i < 2000; $i++) {
            $docs[] = ['n' => $i, 'pad' => str_repeat('x', 200)];
        }

        $this->col->insertMany($docs);
        $slow = ['$where' => 'for (var i = 0; i < 20000; i++) {} return true;'];

        $this->expectException(Throwable::class);
        $this->ids($this->col->find($slow, ['maxTimeMS' => 1]));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function wrongTypes(): iterable
    {
        yield 'sort' => [['sort' => 'at'], 'sort'];
        yield 'collation without a locale' => [['collation' => ['strength' => 2]], 'collation'];
        yield 'maxTimeMS' => [['maxTimeMS' => 'soon'], 'maxTimeMS'];
        yield 'a negative maxTimeMS' => [['maxTimeMS' => -1], 'maxTimeMS'];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @dataProvider wrongTypes
     */
    #[DataProvider('wrongTypes')]
    public function testAnOptionOfTheWrongTypeIsAnErrorAndNothingIsDeleted(array $options, string $named): void
    {
        try {
            $this->col->findOneAndDelete([], $options);
            $this->fail('accepted');
        } catch (Throwable $e) {
            $this->assertStringContainsString($named, $e->getMessage());
        }

        $this->assertSame(3, $this->col->countDocuments([]));
    }
}
