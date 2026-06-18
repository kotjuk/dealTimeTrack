<?php

use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Repository\TimeTrackingRepository;
use Sync\DealTimeTrack\Security\Access;
use Sync\DealTimeTrack\Service\DealTimeService;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

global $APPLICATION, $USER;

$APPLICATION->SetTitle('Учёт времени по сделкам');

if (!Loader::includeModule('sync.dealtimetrack')) {
    ShowError('Модуль учёта времени по сделкам не установлен');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
    return;
}

if (!Access::canViewReport($USER)) {
    ShowError('Доступ запрещён');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
    return;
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
$employeeIds = $repository->getEmployeeIds();
$stageNames = $repository->getStageNames();

if ($employeeId > 0 && !in_array($employeeId, $employeeIds, true)) {
    $employeeIds[] = $employeeId;
    sort($employeeIds);
}

function sync_dealtimetrack_public_format_user(int $userId): string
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

function sync_dealtimetrack_public_format_hours(array $row): string
{
    $seconds = (int)($row['UF_SECONDS'] ?? 0);
    return number_format(round($seconds / 3600, 2), 2, '.', ' ');
}

function sync_dealtimetrack_public_format_stage(array $row): string
{
    $stage = (string)($row['UF_DEAL_STAGE'] ?? '');
    if ($stage === '' && !empty($row['UF_IS_CLOSED'])) {
        return 'Закрыта';
    }

    return $stage;
}
?>

<style>
    .sync-dtt-report { max-width: 1240px; }
    .sync-dtt-filter {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: flex-end;
        margin: 18px 0;
        padding: 16px;
        border: 1px solid #dfe3e8;
        background: #fff;
    }
    .sync-dtt-field { display: flex; flex-direction: column; gap: 6px; min-width: 180px; }
    .sync-dtt-field label { color: #525c69; font-size: 13px; }
    .sync-dtt-field input, .sync-dtt-field select {
        height: 36px;
        padding: 0 10px;
        border: 1px solid #c6cdd3;
        border-radius: 2px;
        background: #fff;
    }
    .sync-dtt-button {
        height: 36px;
        padding: 0 18px;
        border: 0;
        border-radius: 2px;
        background: #3bc8f5;
        color: #fff;
        cursor: pointer;
    }
    .sync-dtt-stats {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 18px;
    }
    .sync-dtt-stat {
        min-width: 180px;
        padding: 12px;
        border: 1px solid #dfe3e8;
        background: #fff;
    }
    .sync-dtt-stat strong { display: block; margin-top: 4px; font-size: 18px; }
    .sync-dtt-table-wrap { overflow-x: auto; }
    .sync-dtt-table { width: 100%; border-collapse: collapse; background: #fff; }
    .sync-dtt-table th, .sync-dtt-table td {
        padding: 10px;
        border: 1px solid #e3e8ee;
        text-align: left;
        vertical-align: top;
    }
    .sync-dtt-table th { background: #f4f7f9; color: #525c69; }
</style>

<div class="sync-dtt-report">
    <form class="sync-dtt-filter" method="get">
        <div class="sync-dtt-field">
            <label for="employee_id">Сотрудник</label>
            <select id="employee_id" name="employee_id">
                <option value="">Все сотрудники</option>
                <?php foreach ($employeeIds as $id): ?>
                    <option value="<?= (int)$id ?>" <?= $employeeId === (int)$id ? 'selected' : '' ?>>
                        <?= htmlspecialcharsbx(sync_dealtimetrack_public_format_user((int)$id)) ?> [<?= (int)$id ?>]
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="sync-dtt-field">
            <label for="deal_id">ID сделки</label>
            <input id="deal_id" type="number" name="deal_id" value="<?= $dealId ?: '' ?>">
        </div>
        <div class="sync-dtt-field">
            <label for="month_key">Месяц</label>
            <input id="month_key" type="month" name="month_key" value="<?= htmlspecialcharsbx($monthKey) ?>">
        </div>
        <div class="sync-dtt-field">
            <label for="stage">Стадия</label>
            <select id="stage" name="stage">
                <option value="">Все стадии</option>
                <?php foreach ($stageNames as $name): ?>
                    <option value="<?= htmlspecialcharsbx($name) ?>" <?= $stageName === $name ? 'selected' : '' ?>>
                        <?= htmlspecialcharsbx($name) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="sync-dtt-button" type="submit">Показать</button>
    </form>

    <?php if ($stats): ?>
        <div class="sync-dtt-stats">
            <div class="sync-dtt-stat">
                Сотрудник
                <strong><?= htmlspecialcharsbx(sync_dealtimetrack_public_format_user($employeeId)) ?></strong>
            </div>
            <div class="sync-dtt-stat">
                Часов за месяц
                <strong><?= number_format((float)$stats['hours'], 2, '.', ' ') ?></strong>
            </div>
            <div class="sync-dtt-stat">
                Закрытых сделок за месяц
                <strong><?= (int)$stats['closed_deals'] ?></strong>
            </div>
        </div>
    <?php endif; ?>

    <div class="sync-dtt-table-wrap">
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
            <?php if (!$rows): ?>
                <tr>
                    <td colspan="8">По выбранным фильтрам записей нет</td>
                </tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= (int)$row['ID'] ?></td>
                    <td><?= (int)$row['UF_DEAL_ID'] ?> — <?= htmlspecialcharsbx((string)$row['UF_DEAL_TITLE']) ?></td>
                    <td><?= number_format((float)$row['UF_DEAL_AMOUNT'], 2, '.', ' ') ?></td>
                    <td><?= htmlspecialcharsbx(sync_dealtimetrack_public_format_user((int)$row['UF_EMPLOYEE_ID'])) ?></td>
                    <td><?= sync_dealtimetrack_public_format_hours($row) ?></td>
                    <td><?= htmlspecialcharsbx((string)$row['UF_WORK_DATE']) ?></td>
                    <td><?= htmlspecialcharsbx(sync_dealtimetrack_public_format_stage($row)) ?></td>
                    <td><?= nl2br(htmlspecialcharsbx((string)$row['UF_COMMENT'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
