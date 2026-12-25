<?php

declare(strict_types=1);

namespace ZealPHP\MongoDB\Exception;

use Error;
use MongoDB\Driver\Exception\AuthenticationException as DriverAuthenticationException;
use MongoDB\Driver\Exception\BulkWriteException as DriverBulkWriteException;
use MongoDB\Driver\Exception\CommandException as DriverCommandException;
use MongoDB\Driver\Exception\ConnectionException as DriverConnectionException;
use MongoDB\Driver\Exception\ConnectionTimeoutException as DriverConnectionTimeoutException;
use MongoDB\Driver\Exception\ExecutionTimeoutException as DriverExecutionTimeoutException;
use ReflectionException;
use ReflectionProperty;
use Throwable;
use ZealPHP\MongoDB\Collection;
use ZealPHP\MongoDB\WriteError;
use ZealPHP\MongoDB\WriteResult;

use function array_map;
use function function_exists;
use function zealphp_mongodb_last_error;

/**
 * Turns the extension's plain exception into the MongoDB\Driver\Exception the
 * official driver throws for the same failure, with the server's code and text.
 * The extension's own exception is the previous one. Any other error (a
 * document that cannot be encoded) stays as it is.
 */
final class ErrorMapper
{
    /** The class the extension raises; a name, so that a fixer cannot turn it into Throwable. */
    private const RAISED = 'Exception';
    private const MAX_TIME_MS_EXPIRED = 50;

    /**
     * @param callable():T $operation
     *
     * @return T
     *
     * @template T
     */
    public static function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable $e) {
            throw self::map($e);
        }
    }

    public static function map(Throwable $e): Throwable
    {
        if ($e::class !== self::RAISED || ! function_exists('zealphp_mongodb_last_error')) {
            return $e;
        }

        $detail = zealphp_mongodb_last_error();
        if ($detail === null || $detail['message'] !== $e->getMessage()) {
            return $e;
        }

        $code = $detail['code'];
        $message = $detail['server_message'];

        return match ($detail['kind']) {
            'write' => self::bulkWrite($message, $code, $e, new WriteResult(writeErrors: array_map(
                static fn (array $w): WriteError => new WriteError($w['index'], $w['message'], $w['code']),
                $detail['write_errors'],
            ))),
            'command' => $code === self::MAX_TIME_MS_EXPIRED
                ? new DriverExecutionTimeoutException($message, $code, $e)
                : self::with(new DriverCommandException($message, $code, $e), 'resultDocument', Collection::wrapDoc($detail['reply'] ?? null)),
            'authentication' => new DriverAuthenticationException($message, $code, $e),
            'server_selection' => new DriverConnectionTimeoutException($message, $code, $e),
            'connection' => new DriverConnectionException($message, $code, $e),
            default => $e,
        };
    }

    public static function bulkWrite(string $message, int $code, Throwable $cause, WriteResult $result): DriverBulkWriteException
    {
        return self::with(new DriverBulkWriteException($message, $code, $cause), 'writeResult', $result);
    }

    /**
     * The official exceptions take no such argument and only the driver fills
     * the property. Extension 2.x types it as its own class, which PHP code
     * cannot create: there the exception keeps its class, code and message and
     * goes without.
     *
     * @param E $e
     *
     * @return E
     *
     * @template E of Throwable
     */
    private static function with(Throwable $e, string $property, mixed $value): Throwable
    {
        try {
            (new ReflectionProperty($e, $property))->setValue($e, $value);
        } catch (ReflectionException | Error) {
        }

        return $e;
    }
}
