<?php

declare(strict_types=1);

namespace Bitrix\Main {
    use Bitrix\Main\DB\Connection;

    // Minimal D7 adapter for running the production SQL on a real database without Bitrix.
    final class Application
    {
        public static Connection $connection;

        public static function getConnection(): Connection
        {
            return self::$connection;
        }
    }
}

namespace Bitrix\Main\DB {
    use PDO;
    use PDOException;
    use PDOStatement;

    final class Connection
    {
        public function __construct(private PDO $pdo)
        {
        }

        public function startTransaction(): void
        {
            $this->pdo->beginTransaction();
        }

        public function commitTransaction(): void
        {
            $this->pdo->commit();
        }

        public function rollbackTransaction(): void
        {
            $this->pdo->rollBack();
        }

        public function queryExecute(string $sql): void
        {
            try {
                $this->pdo->exec($sql);
            } catch (PDOException $exception) {
                if (($exception->errorInfo[1] ?? null) === 1062) {
                    throw new DuplicateEntryException($exception->getMessage(), 1062, $exception);
                }
                throw $exception;
            }
        }

        public function query(string $sql): PDOStatement
        {
            return $this->pdo->query($sql);
        }
    }
}

namespace {
    use Bitrix\Main\Application;
    use Bitrix\Main\DB\Connection;
    use TestTask\DiscountService;

    require __DIR__ . '/../local/lib/DiscountService.php';
    require __DIR__ . '/collision.php';

    function database(): PDO
    {
        $dsn = getenv('DISCOUNT_TEST_DSN');
        if (!$dsn || !str_starts_with($dsn, 'mysql:') || preg_match('/(?:^|[;:])\s*dbname\s*=/i', $dsn)) {
            throw new RuntimeException('Set DISCOUNT_TEST_DSN to a MySQL server DSN without dbname.');
        }

        return new PDO($dsn, getenv('DISCOUNT_TEST_USER') ?: 'root', getenv('DISCOUNT_TEST_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    function connectToDatabase(PDO $pdo, string $database): void
    {
        if (!preg_match('/\Adiscount_integration_[a-f0-9]{16}\z/', $database)) {
            throw new RuntimeException('Expected an isolated integration database name.');
        }

        $pdo->exec("USE `$database`");
        Application::$connection = new Connection($pdo);
    }

    function expect(mixed $actual, mixed $expected, string $description): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException(sprintf(
                '%s: expected %s, got %s',
                $description,
                var_export($expected, true),
                var_export($actual, true)
            ));
        }
    }

    function setClock(PDO $pdo, int $timestamp): void
    {
        $pdo->exec("SET timestamp = $timestamp");
    }

    function countCodes(PDO $pdo, int $userId): int
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM b_test_task_discount WHERE USER_ID = $userId")->fetchColumn();
    }

    function concurrentIssues(string $database, int $userId, int $timestamp): array
    {
        $workers = [];
        try {
            for ($index = 0; $index < 6; $index++) {
                $process = proc_open(
                    [PHP_BINARY, __FILE__, 'worker', $database, (string) $userId, (string) $timestamp],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR],
                    $pipes
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Could not launch test worker.');
                }

                $workers[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 20);
                expect(fgets($pipes[1]), "ready\n", 'Concurrent worker reaches the start barrier');
            }

            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "go\n");
            }

            $results = [];
            foreach ($workers as [, $pipes]) {
                $line = fgets($pipes[1]);
                if ($line === false) {
                    throw new RuntimeException('Concurrent worker did not return a discount.');
                }
                $results[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    if (($argv[1] ?? '') === 'worker') {
        $pdo = database();
        connectToDatabase($pdo, $argv[2]);
        setClock($pdo, (int) $argv[4]);
        fwrite(STDOUT, "ready\n");
        expect(fgets(STDIN), "go\n", 'Start signal');
        fwrite(STDOUT, json_encode((new DiscountService())->issue((int) $argv[3]), JSON_THROW_ON_ERROR) . "\n");
        exit(0);
    }

    $pdo = database();
    $database = 'discount_integration_' . bin2hex(random_bytes(8));
    $pdo->exec("CREATE DATABASE `$database`");

    try {
        connectToDatabase($pdo, $database);
        $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
        if ($schema === false) {
            throw new RuntimeException('Unable to read database schema.');
        }
        $pdo->exec($schema);
        $service = new DiscountService();
        $start = 1800000000;
        setClock($pdo, $start);

        expect($service->check(101, 'ABCDEF0123456789AB'), null, 'User without an issued discount');
        $first = $service->issue(101);
        expect(preg_match('/\A[A-F0-9]{18}\z/', $first['code']), 1, 'Generated code format');
        expect(is_int($first['percent']), true, 'Generated percent type');
        expect($first['percent'] >= 1 && $first['percent'] <= 50, true, 'Generated percent is between 1 and 50');
        expect($service->check(101, $first['code']), $first['percent'], 'Returns the issued percent');
        expect($service->check(102, $first['code']), null, 'Foreign code rejected');
        expect($service->check(101, ''), null, 'Empty code rejected');
        expect($service->check(101, $first['code'] . ' '), null, 'Malformed code rejected');
        expect($service->check(101, 'XXXXXXXXXXXXXXXXXX'), null, 'Invalid code alphabet rejected');

        $fixture = $pdo->prepare(
            'INSERT INTO b_test_task_discount (USER_ID, CODE, PERCENT, ISSUED_AT) VALUES (?, ?, ?, ?)'
        );
        foreach ([1 => 'ABCDEF0123456789AB', 50 => 'ABCDEF0123456789AC'] as $percent => $code) {
            $fixture->execute([104, $code, $percent, $start]);
            expect($service->check(104, $code), $percent, 'Returns the exact stored percent at the range limit');
        }

        setClock($pdo, $start + 3599);
        expect($service->issue(101), $first, 'Reuses the exact code and percent at 59m 59s');
        expect(countCodes($pdo, 101), 1, 'Reuse does not create another record');

        setClock($pdo, $start + 3600);
        $second = $service->issue(101);
        expect($second['code'] !== $first['code'], true, 'Issues a new code at exactly one hour');
        expect(countCodes($pdo, 101), 2, 'New issuance preserves history');
        expect($service->check(101, $first['code']), $first['percent'], 'Previous code stays valid');
        expect($service->check(101, $second['code']), $second['percent'], 'Latest code is valid');

        setClock($pdo, $start + 10800);
        expect($service->check(101, $first['code']), $first['percent'], 'Code is still valid at exactly three hours');
        setClock($pdo, $start + 10801);
        expect($service->check(101, $first['code']), null, 'Code expires after three hours');
        expect($service->check(101, $second['code']), $second['percent'], 'Expiration is per code');
        fwrite(STDOUT, "PASS code lifecycle, ownership, format, and percent\n");

        $previousCode = null;
        foreach ([0, 3600] as $elapsed) {
            $results = concurrentIssues($database, 103, $start + $elapsed);
            foreach ($results as $result) {
                expect($result, $results[0], 'Parallel requests receive the same code and percent');
            }
            expect($results[0]['code'] !== $previousCode, true, 'Parallel requests issue a fresh code');
            expect(countCodes($pdo, 103), $elapsed === 0 ? 1 : 2, 'Only one record per concurrent issuance');
            $previousCode = $results[0]['code'];
        }
        fwrite(STDOUT, "PASS six parallel issuances at first request and at rotation\n");

        $historySql = 'SELECT ID, USER_ID, CODE, PERCENT, ISSUED_AT FROM b_test_task_discount ORDER BY ID';
        $guardSql = 'SELECT USER_ID FROM b_test_task_discount_guard ORDER BY USER_ID';
        $history = $pdo->query($historySql)->fetchAll();
        $guards = $pdo->query($guardSql)->fetchAll();
        $pdo->exec($schema);
        expect($pdo->query($historySql)->fetchAll(), $history, 'Schema reapplication preserves exact discount history');
        expect($pdo->query($guardSql)->fetchAll(), $guards, 'Schema reapplication preserves existing guards');
        fwrite(STDOUT, "PASS reapplying the schema preserves records and guards\n");

        // A second connection can hold locks independently of the connection used by the service.
        $locker = database();
        $locker->exec("USE `$database`");
        $locker->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $locker->beginTransaction();

        try {
            // Reserve the index gap for a fresh buyer so the discount INSERT times out
            // after the service has inserted the guard in its own transaction.
            $locker->query('SELECT ID FROM b_test_task_discount WHERE USER_ID = 105 FOR UPDATE')->fetchAll();
            $errorCode = null;
            try {
                $service->issue(105);
            } catch (PDOException $error) {
                $errorCode = $error->errorInfo[1] ?? null;
            }

            expect($errorCode, 1205, 'Discount INSERT fails with a database lock wait timeout');
            expect($pdo->inTransaction(), false, 'Failed issuance closes the service transaction');
            expect(countCodes($pdo, 105), 0, 'Failed issuance leaves no discount');
            $guardCount = $pdo->query('SELECT COUNT(*) FROM b_test_task_discount_guard WHERE USER_ID = 105')->fetchColumn();
            expect((int) $guardCount, 0, 'Failed issuance leaves no guard');
        } finally {
            $locker->rollBack();
        }

        $retried = $service->issue(105);
        expect(countCodes($pdo, 105), 1, 'Retry creates exactly one discount');
        expect($service->check(105, $retried['code']), $retried['percent'], 'Retry code is usable');
        fwrite(STDOUT, "PASS SQL statement failure rolls back issuance and permits retry\n");

        $locker->beginTransaction();
        try {
            $heldGuard = $locker->query(
                'SELECT USER_ID FROM b_test_task_discount_guard WHERE USER_ID = 101 FOR UPDATE'
            )->fetchColumn();
            expect((int) $heldGuard, 101, 'First user guard exists and is locked');
            $independent = $service->issue(106);
            expect(countCodes($pdo, 106), 1, 'Independent user gets a discount while another guard is held');
            expect($service->check(106, $independent['code']), $independent['percent'], 'Independent user code is usable');
        } finally {
            $locker->rollBack();
        }
        fwrite(STDOUT, "PASS another user can issue while a guard is locked\n");

        testCollisions($pdo, $service, $start);
    } finally {
        $pdo->exec("DROP DATABASE `$database`");
    }
}
