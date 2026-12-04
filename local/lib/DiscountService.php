<?php

declare(strict_types=1);

namespace TestTask;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use InvalidArgumentException;
use Throwable;

final class DiscountService
{
    private const REUSE_SECONDS = 3600;
    private const VALID_SECONDS = 10800;
    private const CODE_ATTEMPTS = 5;

    private readonly Connection $connection;

    public function __construct()
    {
        $this->connection = Application::getConnection();
    }

    /** @return array{code: string, percent: int} */
    public function issue(int $userId): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User ID must be positive.');
        }

        $this->connection->startTransaction();

        try {
            // The upsert acquires an exclusive InnoDB lock even for a user's first code.
            $this->connection->queryExecute("
                INSERT INTO b_test_task_discount_guard (USER_ID) VALUES ({$userId})
                ON DUPLICATE KEY UPDATE USER_ID = {$userId}
            ");
            $clock = $this->connection->query('SELECT UNIX_TIMESTAMP() AS NOW_SECONDS')->fetch();
            $issuedAt = (int) $clock['NOW_SECONDS'];
            $reuseAfter = $issuedAt - self::REUSE_SECONDS;
            $row = $this->connection->query("
                SELECT CODE, PERCENT
                FROM b_test_task_discount
                WHERE USER_ID = {$userId}
                  AND ISSUED_AT > {$reuseAfter}
                  AND ISSUED_AT <= {$issuedAt}
                ORDER BY ISSUED_AT DESC, ID DESC
                LIMIT 1
            ")->fetch();

            if ($row) {
                $code = $row['CODE'];
                $percent = (int) $row['PERCENT'];
            } else {
                $percent = random_int(1, 50);
                $code = $this->insertCode($userId, $percent, $issuedAt);
            }

            $this->connection->commitTransaction();
        } catch (Throwable $exception) {
            $this->connection->rollbackTransaction();
            throw $exception;
        }

        return ['code' => $code, 'percent' => $percent];
    }

    private function insertCode(int $userId, int $percent, int $issuedAt): string
    {
        $attemptsLeft = self::CODE_ATTEMPTS;
        do {
            $code = strtoupper(bin2hex(random_bytes(9)));

            try {
                $this->connection->queryExecute("
                    INSERT INTO b_test_task_discount (USER_ID, CODE, PERCENT, ISSUED_AT)
                    VALUES ({$userId}, '{$code}', {$percent}, {$issuedAt})
                ");
                return $code;
            } catch (DuplicateEntryException $exception) {
                // InnoDB rolls back the failed insert and keeps the user lock.
                if (--$attemptsLeft === 0) {
                    throw $exception;
                }
            }
        } while (true);
    }

    public function check(int $userId, string $code): ?int
    {
        // Only hexadecimal characters can reach the SQL literal.
        if ($userId < 1 || !preg_match('/\A[A-F0-9]{18}\z/', $code)) {
            return null;
        }

        $validSeconds = self::VALID_SECONDS;
        $row = $this->connection->query("
            SELECT PERCENT
            FROM b_test_task_discount
            WHERE USER_ID = {$userId}
              AND CODE = '{$code}'
              AND ISSUED_AT BETWEEN UNIX_TIMESTAMP() - {$validSeconds} AND UNIX_TIMESTAMP()
        ")->fetch();

        return $row ? (int) $row['PERCENT'] : null;
    }
}
