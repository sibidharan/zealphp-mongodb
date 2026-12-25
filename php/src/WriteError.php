<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB;

/** One failed operation of a write; also MongoDB\Driver\WriteError, see WriteResult. */
class WriteError
{
    public function __construct(
        private readonly int $index = 0,
        private readonly string $message = '',
        private readonly int $code = 0,
    ) {
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function getInfo(): object|null
    {
        return null;
    }
}
