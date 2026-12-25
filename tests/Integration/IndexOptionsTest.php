<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Throwable;
use ZealPHP\MongoDB\Client;
use ZealPHP\MongoDB\Collection;
use ZealPHP\MongoDB\IndexInfo;

use function extension_loaded;
use function getenv;
use function json_decode;
use function json_encode;
use function uniqid;

/**
 * Every option given to createIndex() reaches the server, and listIndexes()
 * reports what the server holds. A dropped option is not a missing feature: a
 * partial unique index without its filter refuses documents it should accept.
 */
class IndexOptionsTest extends TestCase
{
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
    }

    protected function tearDown(): void
    {
        try {
            $this->col->drop();
        } catch (Throwable) {
        }
    }

    /** @return array<string, mixed> the index as plain arrays */
    private function index(string $name): array
    {
        foreach ($this->col->listIndexes() as $index) {
            if ($index->getName() === $name) {
                return json_decode((string) json_encode($index), true);
            }
        }

        $this->fail('no index named ' . $name);
    }

    public function testPartialUniqueIndexIgnoresDocumentsOutsideItsFilter(): void
    {
        $this->col->createIndex(['owner' => 1, 'key' => 1], [
            'name' => 'owner_key',
            'unique' => true,
            'partialFilterExpression' => ['key' => ['$exists' => true]],
        ]);
        $this->col->insertOne(['owner' => 'a']);
        $this->col->insertOne(['owner' => 'a']);
        $this->col->insertOne(['owner' => 'a', 'key' => 'x']);
        $this->assertSame(3, $this->col->countDocuments());

        $this->expectException(Throwable::class);
        $this->expectExceptionMessageMatches('/E11000/');
        $this->col->insertOne(['owner' => 'a', 'key' => 'x']);
    }

    public function testListReportsWhatTheServerHolds(): void
    {
        $this->col->createIndex(['p' => 1], ['name' => 'p', 'partialFilterExpression' => ['p' => ['$gt' => 5]]]);
        $this->col->createIndex(['t' => 1], ['name' => 't', 'expireAfterSeconds' => 3600]);
        $this->col->createIndex(['h' => 1], ['name' => 'h', 'hidden' => true]);

        $this->assertSame(['p' => ['$gt' => 5]], $this->index('p')['partialFilterExpression']);
        $this->assertSame(3600, $this->index('t')['expireAfterSeconds']);
        $this->assertTrue($this->index('h')['hidden']);
        $this->assertSame(['p' => 1], $this->index('p')['key']);

        foreach ($this->col->listIndexes() as $index) {
            $this->assertInstanceOf(IndexInfo::class, $index);
            $this->assertSame(2, $index->getVersion());
            $this->assertSame($index->getName() === 't', $index->isTtl());
        }
    }

    public function testCollationIsApplied(): void
    {
        $this->col->createIndex(['email' => 1], [
            'name' => 'email',
            'unique' => true,
            'collation' => ['locale' => 'en', 'strength' => 2],
        ]);
        $this->assertSame('en', $this->index('email')['collation']['locale']);
        $this->assertSame(2, $this->index('email')['collation']['strength']);

        $this->col->insertOne(['email' => 'A@example.com']);
        $this->expectExceptionMessageMatches('/E11000/');
        $this->col->insertOne(['email' => 'a@example.com']);
    }

    public function testMalformedCollationIsRefused(): void
    {
        $this->expectExceptionMessageMatches('/invalid collation/');
        $this->col->createIndex(['email' => 1], ['collation' => ['strength' => 2]]);
    }

    public function testTextOptions(): void
    {
        $this->col->createIndex(['title' => 'text', 'body' => 'text'], [
            'name' => 'text',
            'weights' => ['title' => 10, 'body' => 1],
            'default_language' => 'spanish',
            'language_override' => 'lang',
            'textIndexVersion' => 3,
        ]);
        $index = $this->index('text');
        $this->assertSame(['body' => 1, 'title' => 10], $index['weights']);
        $this->assertSame('spanish', $index['default_language']);
        $this->assertSame('lang', $index['language_override']);
        $this->assertSame(3, $index['textIndexVersion']);
    }

    public function testGeoOptions(): void
    {
        $this->col->createIndex(['flat' => '2d'], ['name' => 'flat', 'bits' => 16, 'min' => -90, 'max' => 90.5]);
        $this->col->createIndex(['globe' => '2dsphere'], ['name' => 'globe', '2dsphereIndexVersion' => 2]);
        $this->assertEquals(16, $this->index('flat')['bits']);
        $this->assertEquals(-90, $this->index('flat')['min']);
        $this->assertEquals(90.5, $this->index('flat')['max']);
        $this->assertSame(2, $this->index('globe')['2dsphereIndexVersion']);
    }

    public function testWildcardProjection(): void
    {
        $this->col->createIndex(['$**' => 1], ['name' => 'wild', 'wildcardProjection' => ['a' => 1, '_id' => 0]]);
        $this->assertSame(['a' => 1, '_id' => 0], $this->index('wild')['wildcardProjection']);
    }

    public function testCreateIndexesForwardsOptionsToo(): void
    {
        $this->col->createIndexes([
            ['key' => ['a' => 1], 'name' => 'a', 'partialFilterExpression' => ['a' => ['$exists' => true]]],
            ['key' => ['b' => 1], 'name' => 'b', 'hidden' => true],
        ]);
        $this->assertSame(['a' => ['$exists' => true]], $this->index('a')['partialFilterExpression']);
        $this->assertTrue($this->index('b')['hidden']);
    }

    public function testMissingCollectionHasNoIndexes(): void
    {
        $this->assertSame([], $this->col->listIndexes());
    }
}
