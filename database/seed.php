<?php

declare(strict_types=1);

use Bitrix\Main\Application;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$userId = filter_var(
    $argv[2] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 4294967295]]
);
$prolog = $root ? $root . '/bitrix/modules/main/include/prolog_before.php' : '';

if ($argc !== 3 || $userId === false || !is_file($prolog)) {
    fwrite(STDERR, "Использование: php -d short_open_tag=On database/seed.php /путь/к/сайту ID_ТЕСТОВОГО_ПОЛЬЗОВАТЕЛЯ\n");
    exit(1);
}

// The Business distribution includes core files that use short PHP tags.
if (!filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "Для загрузки ядра Битрикса запустите PHP с параметром -d short_open_tag=On.\n");
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = $root;
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('NOT_CHECK_PERMISSIONS', true);
require $prolog;

if (!\CUser::GetByID($userId)->Fetch()) {
    fwrite(STDERR, "Пользователь {$userId} не найден. Укажите ID существующего тестового пользователя.\n");
    exit(1);
}

$fixtures = [
    ['label' => 'действует и возвращается при выдаче', 'age' => 1800, 'percent' => 15],
    ['label' => 'предыдущий код, ещё действует', 'age' => 7200, 'percent' => 25],
    ['label' => 'срок действия истёк', 'age' => 14400, 'percent' => 35],
];

try {
    $connection = Application::getConnection();
    $connection->startTransaction();

    try {
        $connection->queryExecute("
            INSERT INTO b_test_task_discount_guard (USER_ID) VALUES ({$userId})
            ON DUPLICATE KEY UPDATE USER_ID = {$userId}
        ");
        $existing = $connection->query("
            SELECT ID FROM b_test_task_discount WHERE USER_ID = {$userId} LIMIT 1
        ")->fetch();

        if ($existing) {
            throw new RuntimeException("У пользователя {$userId} уже есть история кодов скидки.");
        }

        $clock = $connection->query('SELECT UNIX_TIMESTAMP() AS NOW_SECONDS')->fetch();
        $now = (int) $clock['NOW_SECONDS'];

        foreach ($fixtures as $index => $fixture) {
            $code = strtoupper(bin2hex(random_bytes(9)));
            $issuedAt = $now - $fixture['age'];
            $percent = $fixture['percent'];
            $connection->queryExecute("
                INSERT INTO b_test_task_discount (USER_ID, CODE, PERCENT, ISSUED_AT)
                VALUES ({$userId}, '{$code}', {$percent}, {$issuedAt})
            ");
            $fixtures[$index]['code'] = $code;
        }

        $connection->commitTransaction();
    } catch (Throwable $exception) {
        $connection->rollbackTransaction();
        throw $exception;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

foreach ($fixtures as $fixture) {
    printf("%s (%d%%) — %s\n", $fixture['code'], $fixture['percent'], $fixture['label']);
}
