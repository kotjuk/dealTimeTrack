<?php

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Repository\TimeTrackingRepository;
use Sync\DealTimeTrack\Security\Access;
use Sync\DealTimeTrack\Service\DealTimeService;

global $USER;

if (!Loader::includeModule('sync.dealtimetrack') || !Access::canViewReport($USER)) {
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
    echo 'Доступ запрещён';
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
    die();
}

Loader::includeModule('crm');

$repository = new TimeTrackingRepository();

$employeeId = (int)($_REQUEST['employee_id'] ?? 0);
$dealId = (int)($_REQUEST['deal_id'] ?? 0);
$monthKey = (string)($_REQUEST['month_key'] ?? date('Y-m'));
$stageName = trim((string)($_REQUEST['stage'] ?? ''));

$filter = [];
if ($employeeId > 0) {
    $filter['=UF_EMPLOYEE_ID'] = $employeeId;
}
if ($dealId > 0) {
    $filter['=UF_DEAL_ID'] = $dealId;
}
if ($monthKey !== '') {
    $filter['=UF_MONTH_KEY'] = $monthKey;
}
if ($stageName !== '') {
    $filter['=UF_DEAL_STAGE'] = $stageName;
}

$rows = $repository->getDealRows($filter, 500);
$service = new DealTimeService();
$refreshedRows = false;
foreach ($rows as $row) {
    if ((int)($row['UF_DEAL_ID'] ?? 0) > 0) {
        $service->syncDealRow((int)$row['UF_DEAL_ID']);
        $refreshedRows = true;
    }
}
if ($refreshedRows) {
    $rows = $repository->getDealRows($filter, 500);
}
$stats = $employeeId > 0 ? $repository->getEmployeeStats($employeeId, $monthKey) : null;
$stageNames = $repository->getStageNames();

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

function sync_dealtimetrack_format_user(int $userId): string
{
    if ($userId <= 0) {
        return '';
    }

    $user = CUser::GetByID($userId)->Fetch();
    if (!$user) {
        return (string)$userId;
    }

    return trim($user['LAST_NAME'] . ' ' . $user['NAME']) ?: $user['LOGIN'];
}

function sync_dealtimetrack_format_hours(array $row): string
{
    $seconds = (int)($row['UF_SECONDS'] ?? 0);
    return number_format(round($seconds / 3600, 2), 2, '.', ' ');
}

function sync_dealtimetrack_format_stage(array $row): string
{
    $stage = (string)($row['UF_DEAL_STAGE'] ?? '');
    if ($stage === '' && !empty($row['UF_IS_CLOSED'])) {
        return 'Закрыта';
    }

    return $stage;
}
?>

<style>
    .sync-dtt-table { border-collapse: collapse; width: 100%; margin-top: 16px; }
    .sync-dtt-table th, .sync-dtt-table td { border: 1px solid #ddd; padding: 8px; text-align: left; }
    .sync-dtt-table th { background: #f5f5f5; }
    .sync-dtt-box { margin: 16px 0; padding: 12px; background: #fafafa; border: 1px solid #e5e5e5; }
    .sync-dtt-errors { color: #b00; }
    .sync-dtt-success { color: #080; }
</style>

<h1>Учёт времени по сделкам</h1>

<div class="sync-dtt-box">
    <form method="get">
        <label>Сотрудник ID: <input type="number" name="employee_id" value="<?= $employeeId ?: '' ?>"></label>
        <label>Сделка ID: <input type="number" name="deal_id" value="<?= $dealId ?: '' ?>"></label>
        <label>Месяц: <input type="month" name="month_key" value="<?= htmlspecialcharsbx($monthKey) ?>"></label>
        <label>
            Стадия:
            <select name="stage">
                <option value="">Все стадии</option>
                <?php foreach ($stageNames as $name): ?>
                    <option value="<?= htmlspecialcharsbx($name) ?>" <?= $stageName === $name ? 'selected' : '' ?>>
                        <?= htmlspecialcharsbx($name) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit">Фильтр</button>
    </form>

    <?php if ($stats): ?>
        <p>
            <strong>Сотрудник:</strong> <?= htmlspecialcharsbx(sync_dealtimetrack_format_user($employeeId)) ?><br>
            <strong>Часов за месяц:</strong> <?= $stats['hours'] ?><br>
            <strong>Закрытых сделок за месяц:</strong> <?= $stats['closed_deals'] ?>
        </p>
    <?php endif; ?>
</div>

<table class="sync-dtt-table">
    <thead>
        <tr>
            <th>ID</th>
            <th>Сделка</th>
            <th>Сумма</th>
            <th>Сотрудник</th>
            <th>Часы</th>
            <th>Дата</th>
            <th>Стадия</th>
            <th>Комментарий</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td><?= (int)$row['ID'] ?></td>
            <td><?= (int)$row['UF_DEAL_ID'] ?> — <?= htmlspecialcharsbx((string)$row['UF_DEAL_TITLE']) ?></td>
            <td><?= number_format((float)$row['UF_DEAL_AMOUNT'], 2, '.', ' ') ?></td>
            <td><?= htmlspecialcharsbx(sync_dealtimetrack_format_user((int)$row['UF_EMPLOYEE_ID'])) ?></td>
            <td><?= sync_dealtimetrack_format_hours($row) ?></td>
            <td><?= htmlspecialcharsbx((string)$row['UF_WORK_DATE']) ?></td>
            <td><?= htmlspecialcharsbx(sync_dealtimetrack_format_stage($row)) ?></td>
            <td><?= nl2br(htmlspecialcharsbx((string)$row['UF_COMMENT'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
