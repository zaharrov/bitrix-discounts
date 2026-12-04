<?php

declare(strict_types=1);

namespace Bitrix\Main\DB {
    // The test adapter translates the same MySQL driver error as Bitrix D7.
    final class DuplicateEntryException extends \RuntimeException
    {
    }
}

namespace TestTask {
    final class CodeEntropy
    {
        /** @var list<string> */
        public static array $forcedBytes = [];
    }

    function random_bytes(int $length): string
    {
        return array_shift(CodeEntropy::$forcedBytes) ?? \random_bytes($length);
    }
}

namespace {
    use Bitrix\Main\DB\DuplicateEntryException;
    use TestTask\CodeEntropy;
    use TestTask\DiscountService;

    function testCollisions(PDO $pdo, DiscountService $service, int $timestamp): void
    {
        setClock($pdo, $timestamp);
        $existing = 'ABABABABABABABABAB';
        $unique = 'CDCDCDCDCDCDCDCDCD';
        $fixture = $pdo->prepare(
            'INSERT INTO b_test_task_discount (USER_ID, CODE, PERCENT, ISSUED_AT) VALUES (?, ?, ?, ?)'
        );
        $fixture->execute([150, $existing, 25, $timestamp]);

        try {
            CodeEntropy::$forcedBytes = [hex2bin($existing), hex2bin($unique)];
            $result = $service->issue(151);
            expect($result['code'], $unique, 'Regenerates after a real duplicate-key error');
            expect(countCodes($pdo, 150), 1, 'Existing owner keeps their code');
            expect(countCodes($pdo, 151), 1, 'Only the successful retry is persisted');

            CodeEntropy::$forcedBytes = array_fill(0, 6, hex2bin($existing));
            try {
                $service->issue(152);
                throw new RuntimeException('Issuance must fail after exhausting collision retries.');
            } catch (DuplicateEntryException $exception) {
                expect((int) $exception->getCode(), 1062, 'The last duplicate-key error propagates');
                expect(count(CodeEntropy::$forcedBytes), 1, 'Limits issuance to five attempts');
            }
            expect(countCodes($pdo, 152), 0, 'No code persisted after exhaustion');
            $guard = $pdo->query('SELECT USER_ID FROM b_test_task_discount_guard WHERE USER_ID = 152');
            expect($guard->fetchColumn(), false, 'Exhaustion rolls back creation of the user lock row');
            fwrite(STDOUT, "PASS duplicate key regeneration and bounded rollback\n");
        } finally {
            CodeEntropy::$forcedBytes = [];
        }
    }
}
