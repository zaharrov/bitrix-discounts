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
                $userId = (int) $USER->GetID();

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
                <div class="personal-discount__ticket" role="status">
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
                <p class="personal-discount__notice personal-discount__notice--error" role="alert">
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
                <p class="personal-discount__notice" role="status">
                    Ваша скидка <strong><?= (int) $checkedPercent ?>%</strong>
                </p>
            <?php elseif ($activeAction === 'check' && $error !== null): ?>
                <p class="personal-discount__notice personal-discount__notice--error" role="alert">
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
