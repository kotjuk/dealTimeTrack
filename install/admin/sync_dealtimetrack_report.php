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
$service = new DealTimeService();

$employeeId = (int)($_REQUEST['employee_id'] ?? 0);
$dealId = (int)($_REQUEST['deal_id'] ?? 0);
$monthKey = (string)($_REQUEST['month_key'] ?? date('Y-m'));
$stageName = trim((string)($_REQUEST['stage'] ?? ''));
$isExport = (string)($_REQUEST['export'] ?? '') === 'excel';

$dealFilter = [];
if ($dealId > 0) {
    $dealFilter['=UF_DEAL_ID'] = $dealId;
}
if ($monthKey !== '') {
    $dealFilter['=UF_MONTH_KEY'] = $monthKey;
}
if ($stageName !== '') {
    $dealFilter['=UF_DEAL_STAGE'] = $stageName;
}

$dealRowsForSync = $repository->getDealRows($dealFilter, 500);
foreach ($dealRowsForSync as $row) {
    if ((int)($row['UF_DEAL_ID'] ?? 0) > 0) {
        $service->syncDealRow((int)$row['UF_DEAL_ID']);
    }
}

$rows = $repository->getReportRows($dealFilter, $employeeId, 500);
$stats = $employeeId > 0 ? $repository->getEmployeeStats($employeeId, $monthKey) : null;
$stageNames = $repository->getStageNames();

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

function sync_dealtimetrack_format_seconds(int $seconds): string
{
    return number_format(round(max(0, $seconds) / 3600, 2), 2, '.', ' ');
}

function sync_dealtimetrack_format_hours(array $row): string
{
    return sync_dealtimetrack_format_seconds((int)($row['UF_SECONDS'] ?? 0));
}

function sync_dealtimetrack_format_stage(array $row): string
{
    $stage = (string)($row['UF_DEAL_STAGE'] ?? '');
    if ($stage === '' && !empty($row['UF_IS_CLOSED'])) {
        return 'Закрыта';
    }

    return $stage;
}

function sync_dealtimetrack_format_date($value): string
{
    if (!$value) {
        return '';
    }

    if (is_object($value) && method_exists($value, 'getTimestamp')) {
        $timestamp = (int)$value->getTimestamp();
    } else {
        $raw = (string)$value;
        $timestamp = function_exists('MakeTimeStamp') ? (int)MakeTimeStamp($raw) : (int)strtotime($raw);
    }

    if ($timestamp <= 0) {
        return (string)$value;
    }

    return date('d.m.Y H:i', $timestamp);
}

function sync_dealtimetrack_get_deal_url(int $dealId): string
{
    return $dealId > 0 ? '/crm/deal/details/' . $dealId . '/' : '#';
}

function sync_dealtimetrack_render_employee_totals(array $row, bool $plain = false): string
{
    $lines = [];
    foreach ((array)($row['REPORT_EMPLOYEE_TOTALS'] ?? []) as $employeeId => $seconds) {
        $lines[] = sync_dealtimetrack_format_user((int)$employeeId) . ' — ' . sync_dealtimetrack_format_seconds((int)$seconds) . ' ч.';
    }

    if (!$lines) {
        $employeeId = (int)($row['UF_EMPLOYEE_ID'] ?? 0);
        if ($employeeId > 0) {
            $lines[] = sync_dealtimetrack_format_user($employeeId) . ' — ' . sync_dealtimetrack_format_hours($row) . ' ч.';
        }
    }

    $text = implode("\n", $lines);
    return $plain ? $text : nl2br(htmlspecialcharsbx($text));
}

function sync_dealtimetrack_render_comments(array $row, bool $plain = false): string
{
    $lines = [];
    foreach ((array)($row['REPORT_COMMENTS'] ?? []) as $comment) {
        $prefix = [];
        $employeeName = sync_dealtimetrack_format_user((int)($comment['employee_id'] ?? 0));
        if ($employeeName !== '') {
            $prefix[] = $employeeName;
        }
        $date = sync_dealtimetrack_format_date($comment['date'] ?? null);
        if ($date !== '') {
            $prefix[] = $date;
        }
        $seconds = (int)($comment['seconds'] ?? 0);
        if ($seconds > 0) {
            $prefix[] = sync_dealtimetrack_format_seconds($seconds) . ' ч.';
        }
        $lines[] = ($prefix ? '[' . implode(', ', $prefix) . '] ' : '') . (string)($comment['comment'] ?? '');
    }

    if (!$lines && trim((string)($row['UF_COMMENT'] ?? '')) !== '') {
        $lines[] = (string)$row['UF_COMMENT'];
    }

    $text = implode("\n", $lines);
    return $plain ? $text : nl2br(htmlspecialcharsbx($text));
}

function sync_dealtimetrack_export_excel(array $rows): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="deal_time_tracking_' . date('Y-m-d_H-i') . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF";
    echo '<table border="1">';
    echo '<tr>';
    foreach (['ID сделки', 'Сделка', 'Ссылка на сделку', 'Сумма', 'Всего часов', 'Сотрудники и часы', 'Стадия', 'Комментарии'] as $title) {
        echo '<th>' . htmlspecialcharsbx($title) . '</th>';
    }
    echo '</tr>';

    foreach ($rows as $row) {
        $dealId = (int)($row['UF_DEAL_ID'] ?? 0);
        echo '<tr>';
        echo '<td>' . $dealId . '</td>';
        echo '<td>' . htmlspecialcharsbx((string)($row['UF_DEAL_TITLE'] ?? '')) . '</td>';
        echo '<td>' . htmlspecialcharsbx(sync_dealtimetrack_get_deal_url($dealId)) . '</td>';
        echo '<td>' . number_format((float)($row['UF_DEAL_AMOUNT'] ?? 0), 2, '.', ' ') . '</td>';
        echo '<td style="mso-number-format:\'\\@\';">' . sync_dealtimetrack_format_hours($row) . '</td>';
        echo '<td>' . nl2br(htmlspecialcharsbx(sync_dealtimetrack_render_employee_totals($row, true))) . '</td>';
        echo '<td>' . htmlspecialcharsbx(sync_dealtimetrack_format_stage($row)) . '</td>';
        echo '<td>' . nl2br(htmlspecialcharsbx(sync_dealtimetrack_render_comments($row, true))) . '</td>';
        echo '</tr>';
    }

    echo '</table>';
}

if ($isExport) {
    sync_dealtimetrack_export_excel($rows);
    exit;
}

$exportParams = $_GET;
$exportParams['export'] = 'excel';
$exportUrl = '?' . http_build_query($exportParams);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>

<style>
    .sync-dtt-table { border-collapse: collapse; width: 100%; table-layout: fixed; margin-top: 16px; }
    .sync-dtt-table th, .sync-dtt-table td { border: 1px solid #ddd; padding: 8px; text-align: left; vertical-align: top; }
    .sync-dtt-table th { background: #f5f5f5; }
    .sync-dtt-table-id { width: 7%; }
    .sync-dtt-table-deal { width: 22%; }
    .sync-dtt-table-amount { width: 10%; }
    .sync-dtt-table-hours { width: 9%; }
    .sync-dtt-table-employees { width: 17%; }
    .sync-dtt-table-stage { width: 12%; }
    .sync-dtt-table-comments { width: 23%; }
    .sync-dtt-cell-scroll {
        box-sizing: border-box;
        max-height: 86px;
        overflow-y: auto;
        overflow-x: hidden;
        padding-right: 6px;
        white-space: normal;
        overflow-wrap: anywhere;
        word-break: break-word;
        line-height: 1.45;
    }
    .sync-dtt-cell-scroll--large { max-height: 124px; }
    .sync-dtt-cell-scroll::-webkit-scrollbar { width: 7px; }
    .sync-dtt-cell-scroll::-webkit-scrollbar-thumb { background: #c5ced8; border-radius: 6px; }
    .sync-dtt-cell-scroll::-webkit-scrollbar-track { background: #f3f6f8; }
    .sync-dtt-box { margin: 16px 0; padding: 12px; background: #fafafa; border: 1px solid #e5e5e5; }
    .sync-dtt-export { display: inline-block; margin-left: 10px; padding: 5px 10px; background: #47a815; color: #fff; text-decoration: none; border-radius: 3px; }
    .sync-dtt-deal-link { color: #2067b0; text-decoration: none; }
    .sync-dtt-deal-link:hover { text-decoration: underline; }
    .sync-dtt-muted { color: #777; }
</style>

<h1>Учёт времени по сделкам</h1>

<div class="sync-dtt-box">
    <form method="get">
        <label>Сотрудник ID: <input type="number" name="employee_id" value="<?= $employeeId ?: '' ?>"></label>
        <label>ID / номер сделки: <input type="number" name="deal_id" value="<?= $dealId ?: '' ?>"></label>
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
        <a class="sync-dtt-export" href="<?= htmlspecialcharsbx($exportUrl) ?>">Выгрузить в Excel</a>
    </form>

    <?php if ($stats): ?>
        <p>
            <strong>Сотрудник:</strong> <?= htmlspecialcharsbx(sync_dealtimetrack_format_user($employeeId)) ?><br>
            <strong>Часов за месяц:</strong> <?= number_format((float)$stats['hours'], 2, '.', ' ') ?><br>
            <strong>Успешно закрытых сделок за месяц:</strong> <?= (int)($stats['successful_deals'] ?? 0) ?><br>
            <strong>Провалено сделок за месяц:</strong> <?= (int)($stats['failed_deals'] ?? 0) ?>
        </p>
    <?php endif; ?>
</div>

<table class="sync-dtt-table">
    <colgroup>
        <col class="sync-dtt-table-id">
        <col class="sync-dtt-table-deal">
        <col class="sync-dtt-table-amount">
        <col class="sync-dtt-table-hours">
        <col class="sync-dtt-table-employees">
        <col class="sync-dtt-table-stage">
        <col class="sync-dtt-table-comments">
    </colgroup>
    <thead>
        <tr>
            <th>ID сделки</th>
            <th>Сделка</th>
            <th>Сумма</th>
            <th>Всего часов</th>
            <th>Сотрудники и часы</th>
            <th>Стадия</th>
            <th>Все комментарии</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr>
            <td colspan="7">По выбранным фильтрам записей нет</td>
        </tr>
    <?php endif; ?>
    <?php foreach ($rows as $row): ?>
        <?php $currentDealId = (int)($row['UF_DEAL_ID'] ?? 0); ?>
        <tr>
            <td><?= $currentDealId ?></td>
            <td>
                <div class="sync-dtt-cell-scroll sync-dtt-cell-scroll--large">
                    <a class="sync-dtt-deal-link" href="<?= htmlspecialcharsbx(sync_dealtimetrack_get_deal_url($currentDealId)) ?>" target="_blank">
                        <?= htmlspecialcharsbx((string)$row['UF_DEAL_TITLE']) ?>
                    </a>
                </div>
            </td>
            <td><?= number_format((float)$row['UF_DEAL_AMOUNT'], 2, '.', ' ') ?></td>
            <td><?= sync_dealtimetrack_format_hours($row) ?></td>
            <td><div class="sync-dtt-cell-scroll"><?= sync_dealtimetrack_render_employee_totals($row) ?: '<span class="sync-dtt-muted">Нет списаний</span>' ?></div></td>
            <td><div class="sync-dtt-cell-scroll"><?= htmlspecialcharsbx(sync_dealtimetrack_format_stage($row)) ?></div></td>
            <td><div class="sync-dtt-cell-scroll sync-dtt-cell-scroll--large"><?= sync_dealtimetrack_render_comments($row) ?: '<span class="sync-dtt-muted">Комментариев нет</span>' ?></div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
