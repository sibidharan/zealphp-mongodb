<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB;

use Stringable;
use ZealPHP\MongoDB\Exception\ErrorMapper;

use function zealphp_mongodb_close;
use function zealphp_mongodb_connect;
use function zealphp_mongodb_drop_database;
use function zealphp_mongodb_list_databases;

class Client implements Stringable
{
    private readonly int $poolId;

    public function __construct(string|null $uri = 'mongodb://localhost:27017', array $uriOptions = [], array $driverOptions = [])
    {
        $this->poolId = zealphp_mongodb_connect($uri);
    }

    public function __get(string $name): Database
    {
        return $this->selectDatabase($name);
    }

    public function selectDatabase(string $databaseName, array $options = []): Database
    {
        return new Database($this->poolId, $databaseName, $options);
    }

    public function getDatabase(string $databaseName, array $options = []): Database
    {
        return $this->selectDatabase($databaseName, $options);
    }

    public function selectCollection(string $databaseName, string $collectionName, array $options = []): Collection
    {
        return new Collection($this->poolId, $databaseName, $collectionName, $options);
    }

    public function getCollection(string $databaseName, string $collectionName, array $options = []): Collection
    {
        return $this->selectCollection($databaseName, $collectionName, $options);
    }

    public function listDatabases(array $options = []): array
    {
        $names = ErrorMapper::guard(fn () => zealphp_mongodb_list_databases($this->poolId));
        $result = [];
        foreach ($names as $name) {
            $result[] = ['name' => $name];
        }

        return $result;
    }

    public function listDatabaseNames(array $options = []): array
    {
        return ErrorMapper::guard(fn () => zealphp_mongodb_list_databases($this->poolId));
    }

    public function getPoolId(): int
    {
        return $this->poolId;
    }

    public function dropDatabase(string $databaseName, array $options = []): array
    {
        ErrorMapper::guard(fn () => zealphp_mongodb_drop_database($this->poolId, $databaseName));

        return ['ok' => 1];
    }

    public function startSession(array $options = []): Session
    {
        return new Session($this->poolId, $options);
    }

    /** Watch the whole deployment for changes (replica set required). */
    public function watch(array $pipeline = [], array $options = []): ChangeStream
    {
        return ChangeStream::open($this->poolId, '', '', $pipeline, $options);
    }

    public function __toString(): string
    {
        return 'mongodb://...';
    }

    public function __debugInfo(): array
    {
        return ['poolId' => $this->poolId];
    }

    private ReadConcern|null $readConcern = null;
    private WriteConcern|null $writeConcern = null;
    private ReadPreference|null $readPreference = null;

    public function getReadConcern(): ReadConcern
    {
        return $this->readConcern ?? new ReadConcern();
    }

    public function getWriteConcern(): WriteConcern
    {
        return $this->writeConcern ?? new WriteConcern(1);
    }

    public function getReadPreference(): ReadPreference
    {
        return $this->readPreference ?? new ReadPreference(ReadPreference::PRIMARY);
    }

    public function getTypeMap(): array
    {
        return ['root' => 'array', 'document' => 'array', 'array' => 'array'];
    }

    public function __destruct()
    {
        @zealphp_mongodb_close($this->poolId);
    }
}
