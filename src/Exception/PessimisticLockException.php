<?php

declare(strict_types=1);

namespace SymPress\Orm\Exception;

final class PessimisticLockException extends \RuntimeException
{
    public static function transactionRequired(): self
    {
        return new self('Pessimistic locks require an active transaction.');
    }

    public static function lockFailed(object $entity): self
    {
        return new self(sprintf('Unable to lock entity "%s"; the lock wait timed out or the database reported an error.', $entity::class));
    }
}
