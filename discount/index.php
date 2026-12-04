<?php

use Bitrix\Main\Composite\Page;
use Bitrix\Main\Page\Asset;
use TestTask\DiscountService;

define('NEED_AUTH', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

$APPLICATION->SetTitle('Персональная скидка');
Page::getInstance()->markNonCacheable();
header('Cache-Control: private, no-store');

if (!$USER->IsAuthorized()) {
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
    return;
}

Asset::getInstance()->addCss('/discount/style.css');

$issued = null;
$checkedPercent = null;
$activeAction = null;
$error = null;
$userId = (int) $USER->GetID();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['discount_action'] ?? null;
    $sessionToken = $_POST['sessid'] ?? null;

    if ($action === 'issue' || $action === 'check') {
        $activeAction = $action;

        if (!is_string($sessionToken) || !hash_equals(bitrix_sessid(), $sessionToken)) {
            $error = 'Обновите страницу и повторите действие.';
        } else {
            try {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/local/lib/DiscountService.php';
                $service = new DiscountService();
                if ($action === 'issue') {
                    $issued = $service->issue($userId);
                } else {
                    $code = $_POST['discount_code'] ?? null;
                    $checkedPercent = is_string($code) ? $service->check($userId, trim($code)) : null;
                    if ($checkedPercent === null) {
                        $error = 'Скидка недоступна';
                    }
                }
            } catch (Throwable $exception) {
                error_log('Discount service failed: ' . get_class($exception));
                $error = 'Не удалось выполнить действие. Повторите попытку позже.';
            }
        }

        $now = time();
        $resultId = bin2hex(random_bytes(16));
        $results = $_SESSION['personal_discount_results'] ?? [];
        $results = array_filter($results, static fn(array $result): bool => $result['expiresAt'] > $now);
        $results[$resultId] = [
            'userId' => $userId,
            'expiresAt' => $now + 1800,
            'action' => $activeAction,
            'issued' => $issued,
            'checkedPercent' => $checkedPercent,
            'error' => $error,
        ];
        $_SESSION['personal_discount_results'] = array_slice($results, -10, null, true);

        header('Location: /discount/?result=' . $resultId . '#discount-' . $action . '-result', true, 303);
        exit;
    }
}

$resultId = $_GET['result'] ?? null;
if (is_string($resultId) && preg_match('/\A[0-9a-f]{32}\z/', $resultId)) {
    $result = $_SESSION['personal_discount_results'][$resultId] ?? null;
    if ($result !== null && $result['userId'] === $userId && $result['expiresAt'] > time()) {
        $activeAction = $result['action'];
        $issued = $result['issued'];
        $checkedPercent = $result['checkedPercent'];
        $error = $result['error'];
    }
}
?>
<div class="personal-discount">
    <div class="personal-discount__grid">
        <section class="personal-discount__panel personal-discount__intro" aria-labelledby="discount-issue-title">
            <h2 id="discount-issue-title">Персональный код</h2>
            <?php if ($issued === null): ?>
                <p class="personal-discount__offer">
                    <strong class="personal-discount__figure">1&thinsp;–&thinsp;50%</strong>
                    <span>Размер скидки определяется случайно.</span>
                </p>
            <?php else: ?>
                <div id="discount-issue-result" class="personal-discount__ticket" role="status" tabindex="-1" autofocus>
                    <strong>Ваша скидка <span class="personal-discount__figure"><?= (int) $issued['percent'] ?>%</span></strong>
                    <p class="personal-discount__ticket-code">
                        Код скидки <code><?= htmlspecialcharsbx($issued['code']) ?></code>
                    </p>
                    <p class="personal-discount__ticket-hint">Сохраните код, чтобы проверить скидку позже.</p>
                </div>
            <?php endif; ?>
            <form method="post" action="/discount/">
                <input type="hidden" name="sessid" value="<?= htmlspecialcharsbx(bitrix_sessid()) ?>">
                <input type="hidden" name="discount_action" value="issue">
                <button class="personal-discount__button" type="submit">Получить скидку</button>
            </form>

            <?php if ($activeAction === 'issue' && $error !== null): ?>
                <p id="discount-issue-result" class="personal-discount__notice personal-discount__notice--error"
                   role="alert" tabindex="-1" autofocus>
                    <?= htmlspecialcharsbx($error) ?>
                </p>
            <?php endif; ?>
        </section>

        <section class="personal-discount__panel" aria-labelledby="discount-check-title">
            <h2 id="discount-check-title">Уже есть код?</h2>
            <p>Введите код, полученный в этом аккаунте.</p>
            <form method="post" action="/discount/">
                <input type="hidden" name="sessid" value="<?= htmlspecialcharsbx(bitrix_sessid()) ?>">
                <input type="hidden" name="discount_action" value="check">
                <label for="discount-code">Код скидки</label>
                <input id="discount-code" name="discount_code" type="text"
                       maxlength="128" autocomplete="off" spellcheck="false" required>
                <button class="personal-discount__button personal-discount__button--secondary" type="submit">
                    Проверить скидку
                </button>
            </form>

            <?php if ($checkedPercent !== null): ?>
                <p id="discount-check-result" class="personal-discount__notice" role="status" tabindex="-1" autofocus>
                    Ваша скидка <strong><?= (int) $checkedPercent ?>%</strong>
                </p>
            <?php elseif ($activeAction === 'check' && $error !== null): ?>
                <p id="discount-check-result" class="personal-discount__notice personal-discount__notice--error"
                   role="alert" tabindex="-1" autofocus>
                    <?= htmlspecialcharsbx($error) ?>
                </p>
            <?php endif; ?>
        </section>
    </div>
    <dl class="personal-discount__terms">
        <div>
            <dt>В течение 1 часа</dt>
            <dd>При повторном запросе выдаётся тот же код.</dd>
        </div>
        <div>
            <dt>В течение 3 часов</dt>
            <dd>Код действует с момента выдачи.</dd>
        </div>
    </dl>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'; ?>
