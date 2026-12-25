<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB;

/**
 * What a write did before it failed: BulkWriteException::getWriteResult().
 *
 * The official extension's WriteResult cannot be created from PHP. This one
 * answers the same questions, and is MongoDB\Driver\WriteResult where that
 * extension is not loaded.
 */
class WriteResult
{
    /**
     * @param list<WriteError>  $writeErrors
     * @param array<int, mixed> $upsertedIds by operation index
     */
    public function __construct(
        private readonly int $insertedCount = 0,
        private readonly int $matchedCount = 0,
        private readonly int $modifiedCount = 0,
        private readonly int $deletedCount = 0,
        private readonly int $upsertedCount = 0,
        private readonly object|null $writeConcernError = null,
        private readonly array $writeErrors = [],
        private readonly array $upsertedIds = [],
    ) {
    }

    public function getInsertedCount(): int
    {
        return $this->insertedCount;
    }

    public function getMatchedCount(): int
    {
        return $this->matchedCount;
    }

    public function getModifiedCount(): int
    {
        return $this->modifiedCount;
    }

    public function getDeletedCount(): int
    {
        return $this->deletedCount;
    }

    public function getUpsertedCount(): int
    {
        return $this->upsertedCount;
    }

    /** @return array<int, mixed> */
    public function getUpsertedIds(): array
    {
        return $this->upsertedIds;
    }

    public function getWriteConcernError(): object|null
    {
        return $this->writeConcernError;
    }

    /** @return list<WriteError> */
    public function getWriteErrors(): array
    {
        return $this->writeErrors;
    }

    public function isAcknowledged(): bool
    {
        return true;
    }
}
