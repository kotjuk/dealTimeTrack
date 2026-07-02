<?php

use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Service\DealTimeService;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

global $USER;

if (!Loader::includeModule('sync.dealtimetrack') || !Loader::includeModule('crm')) {
    echo '<div class="sync-dtt-deal-error">Модуль учёта времени недоступен</div>';
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

if (!$USER->IsAuthorized()) {
    echo '<div class="sync-dtt-deal-error">Необходима авторизация</div>';
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$dealId = (int)($_REQUEST['deal_id'] ?? $_REQUEST['ENTITY_ID'] ?? 0);
$userId = (int)$USER->GetID();
$service = new DealTimeService();
$fatalErrors = [];
$formErrors = [];
$success = '';
$isWriteOffRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (
        (string)($_POST['sync_dtt_action'] ?? '') === 'writeoff'
        || array_key_exists('spent_time', $_POST)
    );
$isAjax = $isWriteOffRequest
    && (
        (string)($_REQUEST['ajax'] ?? '') === 'Y'
        || (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
    );

if ($dealId <= 0) {
    $fatalErrors[] = 'Сделка не найдена';
}

if ($dealId > 0 && class_exists('CCrmDeal') && method_exists('CCrmDeal', 'CheckReadPermission')) {
    if (!CCrmDeal::CheckReadPermission($dealId)) {
        $fatalErrors[] = 'Недостаточно прав на просмотр сделки';
    }
}

if (!$fatalErrors && $isWriteOffRequest) {
    if (!check_bitrix_sessid()) {
        $formErrors[] = 'Сессия истекла, обновите страницу и попробуйте ещё раз';
    } else {
        try {
            $seconds = $service->writeOffTime(
                $dealId,
                (string)($_POST['spent_time'] ?? ''),
                (string)($_POST['comment'] ?? ''),
                $userId
            );

            $success = 'Время списано: ' . $service->formatDurationText($seconds);
        } catch (Throwable $exception) {
            $formErrors[] = $exception->getMessage();
        }
    }
}

if (!$fatalErrors) {
    $service->syncDealRow($dealId);
}

$summary = !$fatalErrors ? $service->getSummary($dealId, $userId) : [
    'seconds' => 0,
    'hours' => 0,
    'row' => null,
    'entries' => [],
];
$entries = (array)($summary['entries'] ?? []);
$ajaxUrl = '/sync_dealtimetrack/deal.php?deal_id=' . $dealId . '&IFRAME=Y';

if (!function_exists('sync_dealtimetrack_deal_format_user')) {
    function sync_dealtimetrack_deal_format_user(int $userId): string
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
}

if (!function_exists('sync_dealtimetrack_deal_format_date')) {
    function sync_dealtimetrack_deal_format_date($value): string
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

        $months = [
            1 => 'января',
            2 => 'февраля',
            3 => 'марта',
            4 => 'апреля',
            5 => 'мая',
            6 => 'июня',
            7 => 'июля',
            8 => 'августа',
            9 => 'сентября',
            10 => 'октября',
            11 => 'ноября',
            12 => 'декабря',
        ];

        return date('d', $timestamp) . ' ' . $months[(int)date('n', $timestamp)] . ' ' . date('Y, H:i', $timestamp);
    }
}

if (!function_exists('sync_dealtimetrack_deal_prepare_entries')) {
    function sync_dealtimetrack_deal_prepare_entries(array $entries, DealTimeService $service): array
    {
        $result = [];

        foreach ($entries as $entry) {
            $result[] = [
                'employee' => sync_dealtimetrack_deal_format_user((int)($entry['UF_EMPLOYEE_ID'] ?? 0)),
                'date' => sync_dealtimetrack_deal_format_date(($entry['UF_SPENT_AT'] ?? null) ?: ($entry['UF_WORK_DATE'] ?? null)),
                'duration' => $service->formatDurationText((int)($entry['UF_SECONDS'] ?? 0)),
                'comment' => (string)($entry['UF_COMMENT'] ?? ''),
            ];
        }

        return $result;
    }
}

if ($isAjax) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => !$fatalErrors && !$formErrors,
        'message' => $success,
        'errors' => array_values(array_merge($fatalErrors, $formErrors)),
        'totalText' => $service->formatDurationText((int)$summary['seconds']),
        'entries' => sync_dealtimetrack_deal_prepare_entries($entries, $service),
    ], JSON_UNESCAPED_UNICODE);

    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}
?>

<style>
    .sync-dtt-deal {
        box-sizing: border-box;
        padding: 18px;
        color: #333;
        font-family: var(--ui-font-family-primary, Arial, sans-serif);
    }
    .sync-dtt-deal-panel {
        max-width: 940px;
        border: 1px solid #dfe3e8;
        background: #fff;
        padding: 18px;
    }
    .sync-dtt-deal-title {
        margin: 0 0 14px;
        font-size: 20px;
        font-weight: 600;
    }
    .sync-dtt-spent-summary {
        max-width: 250px;
        margin-bottom: 18px;
    }
    .sync-dtt-spent-title {
        margin-bottom: 18px;
        color: #111;
        font-size: 15px;
    }
    .sync-dtt-spent-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        color: #56616f;
        font-size: 13px;
    }
    .sync-dtt-link-button {
        border: 0;
        padding: 0;
        background: transparent;
        color: #111;
        cursor: pointer;
        font: inherit;
        text-decoration: none;
        white-space: nowrap;
    }
    .sync-dtt-link-button:hover {
        text-decoration: underline;
    }
    .sync-dtt-detail {
        max-height: min(420px, 62vh);
        overflow: auto;
    }
    .sync-dtt-detail-title {
        margin: 0;
        color: #111;
        font-size: 20px;
        font-weight: 400;
    }
    .sync-dtt-detail-subject {
        border-bottom: 1px solid #111;
    }
    .sync-dtt-detail-table {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
    }
    .sync-dtt-detail-table th,
    .sync-dtt-detail-table td {
        padding: 11px 12px;
        border-bottom: 1px solid #d8dde5;
        text-align: left;
        vertical-align: top;
    }
    .sync-dtt-detail-table th {
        color: #a0a7b0;
        font-size: 12px;
        font-weight: 400;
    }
    .sync-dtt-detail-table td {
        color: #111;
        font-size: 14px;
    }
    .sync-dtt-detail-comment {
        white-space: pre-line;
    }
    .sync-dtt-modal[hidden] {
        display: none;
    }
    .sync-dtt-modal {
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: flex;
        align-items: flex-start;
        justify-content: center;
        padding: 44px 18px;
    }
    .sync-dtt-modal-backdrop {
        position: absolute;
        inset: 0;
        background: rgba(15, 23, 42, 0.42);
    }
    .sync-dtt-modal-window {
        position: relative;
        box-sizing: border-box;
        width: min(920px, 100%);
        max-height: calc(100vh - 88px);
        overflow: hidden;
        border-radius: 4px;
        background: #fff;
        box-shadow: 0 16px 42px rgba(15, 23, 42, 0.24);
    }
    .sync-dtt-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 18px 20px;
        border-bottom: 1px solid #e5e9ef;
    }
    .sync-dtt-modal-close {
        width: 30px;
        height: 30px;
        border: 0;
        border-radius: 50%;
        background: transparent;
        color: #8a94a3;
        cursor: pointer;
        font-size: 24px;
        line-height: 28px;
    }
    .sync-dtt-modal-body {
        padding: 18px 20px 22px;
    }
    .sync-dtt-writeoff {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin-top: 14px;
    }
    .sync-dtt-field {
        display: flex;
        flex-direction: column;
        gap: 5px;
    }
    .sync-dtt-field label {
        color: #6a737f;
        font-size: 13px;
    }
    .sync-dtt-field input,
    .sync-dtt-field textarea {
        box-sizing: border-box;
        width: 100%;
        border: 1px solid #b8c3cf;
        border-radius: 6px;
        background: #fff;
        color: #333;
        font-size: 14px;
    }
    .sync-dtt-field input {
        max-width: 320px;
        height: 36px;
        padding: 0 10px;
    }
    .sync-dtt-field textarea {
        min-height: 76px;
        padding: 9px 10px;
        resize: vertical;
    }
    .sync-dtt-button {
        align-self: flex-start;
        height: 34px;
        border: 0;
        border-radius: 7px;
        padding: 0 15px;
        background: #47a815;
        color: #fff;
        cursor: pointer;
        font-weight: 600;
    }
    .sync-dtt-button:disabled {
        opacity: 0.7;
        cursor: wait;
    }
    .sync-dtt-note {
        margin-top: 12px;
        color: #6a737f;
        font-size: 13px;
    }
    .sync-dtt-success {
        margin-bottom: 12px;
        color: #0a8f3c;
    }
    .sync-dtt-error {
        margin: 12px 0;
        color: #b00020;
    }
    .sync-dtt-ajax-message[hidden] {
        display: none;
    }
    .sync-dtt-hidden-frame {
        display: none;
        width: 0;
        height: 0;
        border: 0;
    }
</style>

<div class="sync-dtt-deal" data-sync-dtt-root data-ajax-url="<?= htmlspecialcharsbx($ajaxUrl) ?>">
    <div class="sync-dtt-deal-panel">
        <h2 class="sync-dtt-deal-title">Трекинг времени по сделке</h2>
        <div class="sync-dtt-ajax-message" data-sync-dtt-message hidden></div>

        <?php if ($success): ?>
            <div class="sync-dtt-success"><?= htmlspecialcharsbx($success) ?></div>
        <?php endif; ?>

        <?php foreach (array_merge($fatalErrors, $formErrors) as $error): ?>
            <div class="sync-dtt-error"><?= htmlspecialcharsbx($error) ?></div>
        <?php endforeach; ?>

        <?php if (!$fatalErrors): ?>
            <div class="sync-dtt-spent-summary">
                <div class="sync-dtt-spent-title">Затраченное время</div>
                <div class="sync-dtt-spent-row">
                    <span data-sync-dtt-total><?= htmlspecialcharsbx($service->formatDurationText((int)$summary['seconds'])) ?></span>
                    <button class="sync-dtt-link-button" type="button" data-sync-dtt-history-open onclick="var modal=document.getElementById('sync-dtt-history-modal'); if (modal) { modal.hidden=false; modal.setAttribute('aria-hidden','false'); } return false;">показать все</button>
                </div>
            </div>

            <div class="sync-dtt-modal" id="sync-dtt-history-modal" data-sync-dtt-history-modal hidden aria-hidden="true">
                <div class="sync-dtt-modal-backdrop" data-sync-dtt-history-close onclick="var modal=document.getElementById('sync-dtt-history-modal'); if (modal) { modal.hidden=true; modal.setAttribute('aria-hidden','true'); }"></div>
                <div class="sync-dtt-modal-window" role="dialog" aria-modal="true" aria-labelledby="sync-dtt-history-title">
                    <div class="sync-dtt-modal-header">
                        <h3 class="sync-dtt-detail-title" id="sync-dtt-history-title">Детализация трудозатрат по <span class="sync-dtt-detail-subject">сделке</span></h3>
                        <button class="sync-dtt-modal-close" type="button" data-sync-dtt-history-close aria-label="Закрыть" onclick="var modal=document.getElementById('sync-dtt-history-modal'); if (modal) { modal.hidden=true; modal.setAttribute('aria-hidden','true'); }">×</button>
                    </div>
                    <div class="sync-dtt-modal-body">
                        <div class="sync-dtt-detail">
                            <table class="sync-dtt-detail-table">
                                <thead>
                                    <tr>
                                        <th>Сотрудник:</th>
                                        <th>Дата списания:</th>
                                        <th>Затраченное время:</th>
                                        <th>Комментарий:</th>
                                    </tr>
                                </thead>
                                <tbody data-sync-dtt-history-body>
                                <?php if (!$entries): ?>
                                    <tr data-sync-dtt-empty>
                                        <td colspan="4">Списаний по сделке пока нет</td>
                                    </tr>
                                <?php endif; ?>
                                <?php foreach ($entries as $entry): ?>
                                    <tr>
                                        <td><?= htmlspecialcharsbx(sync_dealtimetrack_deal_format_user((int)$entry['UF_EMPLOYEE_ID'])) ?></td>
                                        <td><?= htmlspecialcharsbx(sync_dealtimetrack_deal_format_date(($entry['UF_SPENT_AT'] ?? null) ?: ($entry['UF_WORK_DATE'] ?? null))) ?></td>
                                        <td><?= htmlspecialcharsbx($service->formatDurationText((int)$entry['UF_SECONDS'])) ?></td>
                                        <td class="sync-dtt-detail-comment"><?= htmlspecialcharsbx((string)$entry['UF_COMMENT']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <form class="sync-dtt-writeoff" method="post" action="<?= htmlspecialcharsbx($ajaxUrl) ?>" target="sync_dtt_writeoff_frame" data-sync-dtt-form>
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="sync_dtt_action" value="writeoff">
                <input type="hidden" name="deal_id" value="<?= $dealId ?>">

                <div class="sync-dtt-field">
                    <label for="sync-dtt-spent-time">Затраченное время</label>
                    <input
                        id="sync-dtt-spent-time"
                        type="text"
                        name="spent_time"
                        placeholder="2 ч. 30 мин. или 2:30 или 2,5 часа и т.д."
                        required
                    >
                </div>

                <div class="sync-dtt-field">
                    <label for="sync-dtt-comment">Комментарий</label>
                    <textarea id="sync-dtt-comment" name="comment"></textarea>
                </div>

                <button class="sync-dtt-button" type="submit">✓ Списать</button>
            </form>
            <iframe class="sync-dtt-hidden-frame" name="sync_dtt_writeoff_frame" title=""></iframe>

            <div class="sync-dtt-note">
                Время и комментарий сразу попадают в общую таблицу учёта по сделкам.
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var root = document.querySelector('[data-sync-dtt-root]');
    if (!root) {
        return;
    }

    var form = root.querySelector('[data-sync-dtt-form]');
    var total = root.querySelector('[data-sync-dtt-total]');
    var message = root.querySelector('[data-sync-dtt-message]');
    var historyBody = root.querySelector('[data-sync-dtt-history-body]');
    var modal = root.querySelector('[data-sync-dtt-history-modal]');
    var submitButton = form ? form.querySelector('button[type="submit"]') : null;
    var ajaxUrl = root.getAttribute('data-ajax-url');

    function showMessage(text, type) {
        if (!message) {
            return;
        }

        message.textContent = text || '';
        message.className = 'sync-dtt-ajax-message ' + (type === 'error' ? 'sync-dtt-error' : 'sync-dtt-success');
        message.hidden = !text;
    }

    function setModalVisible(isVisible) {
        if (!modal) {
            return;
        }

        modal.hidden = !isVisible;
        modal.setAttribute('aria-hidden', isVisible ? 'false' : 'true');
    }

    function addCell(row, text, className) {
        var cell = document.createElement('td');
        cell.textContent = text || '';
        if (className) {
            cell.className = className;
        }
        row.appendChild(cell);
    }

    function renderHistory(entries) {
        if (!historyBody) {
            return;
        }

        historyBody.innerHTML = '';
        if (!entries || !entries.length) {
            var emptyRow = document.createElement('tr');
            var emptyCell = document.createElement('td');
            emptyCell.colSpan = 4;
            emptyCell.textContent = 'Списаний по сделке пока нет';
            emptyRow.appendChild(emptyCell);
            historyBody.appendChild(emptyRow);
            return;
        }

        entries.forEach(function (entry) {
            var row = document.createElement('tr');
            addCell(row, entry.employee);
            addCell(row, entry.date);
            addCell(row, entry.duration);
            addCell(row, entry.comment, 'sync-dtt-detail-comment');
            historyBody.appendChild(row);
        });
    }

    root.querySelectorAll('[data-sync-dtt-history-open]').forEach(function (button) {
        button.addEventListener('click', function () {
            setModalVisible(true);
        });
    });

    root.querySelectorAll('[data-sync-dtt-history-close]').forEach(function (button) {
        button.addEventListener('click', function () {
            setModalVisible(false);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setModalVisible(false);
        }
    });

    if (!form || !window.fetch || !window.FormData || !ajaxUrl) {
        return;
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        showMessage('', 'success');

        var formData = new FormData(form);
        formData.append('ajax', 'Y');

        if (submitButton) {
            submitButton.disabled = true;
        }

        fetch(ajaxUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (payload) {
                if (!payload || !payload.success) {
                    var errors = payload && payload.errors && payload.errors.length
                        ? payload.errors.join('\n')
                        : 'Не удалось списать время';
                    showMessage(errors, 'error');
                    return;
                }

                if (total) {
                    total.textContent = payload.totalText || '';
                }
                renderHistory(payload.entries || []);
                form.reset();
                showMessage(payload.message || 'Время списано', 'success');
            })
            .catch(function () {
                showMessage('Не удалось списать время, попробуйте ещё раз', 'error');
            })
            .finally(function () {
                if (submitButton) {
                    submitButton.disabled = false;
                }
            });
    });
})();
</script>

<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
