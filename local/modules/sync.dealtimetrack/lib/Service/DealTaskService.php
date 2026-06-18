<?php

namespace Sync\DealTimeTrack\Service;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use CCrmDeal;
use CTasks;
use Sync\DealTimeTrack\Install\UserFieldInstaller;
use Sync\DealTimeTrack\Repository\TimeTrackingRepository;

class DealTaskService
{
    private const MODULE_ID = 'sync.dealtimetrack';
    private const ACTIVE_OPTION_PREFIX = 'active_task_';
    private const ACCUMULATED_OPTION_PREFIX = 'tracked_seconds_';

    private static bool $taskUpdateLock = false;

    public function createTaskForDeal(int $dealId): ?int
    {
        if ($dealId <= 0 || !Loader::includeModule('crm') || !Loader::includeModule('tasks')) {
            return null;
        }

        $deal = CCrmDeal::GetByID($dealId, false);
        if (!$deal) {
            return null;
        }

        $existingTaskId = (int)($deal[UserFieldInstaller::DEAL_TASK_FIELD] ?? 0);
        if ($existingTaskId > 0) {
            return $existingTaskId;
        }

        $responsibleId = (int)($deal['ASSIGNED_BY_ID'] ?? 0);
        if ($responsibleId <= 0) {
            global $USER;
            $responsibleId = (int)$USER->GetID();
        }

        $task = new CTasks();
        $taskId = $task->Add([
            'TITLE' => 'Учёт времени: ' . ($deal['TITLE'] ?? ('Сделка #' . $dealId)),
            'RESPONSIBLE_ID' => $responsibleId,
            'CREATED_BY' => $responsibleId,
            'GROUP_ID' => 0,
            'ALLOW_TIME_TRACKING' => 'Y',
            'UF_CRM_TASK' => ['D_' . $dealId],
        ]);

        if (!$taskId) {
            return null;
        }

        $crmDeal = new CCrmDeal(false);
        $crmDeal->Update($dealId, [
            UserFieldInstaller::DEAL_TASK_FIELD => (int)$taskId,
        ]);

        $deal[UserFieldInstaller::DEAL_TASK_FIELD] = (int)$taskId;
        (new TimeTrackingRepository())->upsertDealRow($this->buildDealRowData($deal, (int)$taskId, 0));

        return (int)$taskId;
    }

    public function completeTaskForDeal(int $dealId): void
    {
        if ($dealId <= 0 || !Loader::includeModule('crm') || !Loader::includeModule('tasks')) {
            return;
        }

        $deal = CCrmDeal::GetByID($dealId, false);
        if (!$deal) {
            return;
        }

        $taskId = $this->getTaskIdForDeal($deal);
        if ($taskId <= 0) {
            $taskId = (int)$this->createTaskForDeal($dealId);
        }

        if ($taskId <= 0) {
            return;
        }

        $this->finishActiveInterval($taskId);
        $seconds = $this->getDealTrackedSeconds($taskId);

        (new TimeTrackingRepository())->upsertDealRow($this->buildDealRowData($deal, $taskId, $seconds));

        self::$taskUpdateLock = true;
        try {
            $task = new CTasks();
            $task->Update($taskId, ['STATUS' => CTasks::STATE_COMPLETED]);
            $seconds = $this->getDealTrackedSeconds($taskId);
            (new TimeTrackingRepository())->upsertDealRow($this->buildDealRowData($deal, $taskId, $seconds));
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }
        } finally {
            self::$taskUpdateLock = false;
        }
    }

    public function isTaskUpdateLocked(): bool
    {
        return self::$taskUpdateLock;
    }

    public function getDealIdByTaskId(int $taskId): ?int
    {
        if ($taskId <= 0 || !Loader::includeModule('tasks')) {
            return null;
        }

        $task = \CTasks::GetByID($taskId, false)->Fetch();
        if (!$task) {
            return null;
        }

        $crmLinks = $task['UF_CRM_TASK'] ?? [];
        if (!is_array($crmLinks)) {
            $crmLinks = [$crmLinks];
        }

        foreach ($crmLinks as $link) {
            if (is_string($link) && preg_match('/^D_(\d+)$/', $link, $matches)) {
                return (int)$matches[1];
            }
        }

        if (!Loader::includeModule('crm')) {
            return null;
        }

        $deal = CCrmDeal::GetListEx(
            [],
            [UserFieldInstaller::DEAL_TASK_FIELD => $taskId],
            false,
            ['nTopCount' => 1],
            ['ID']
        )->Fetch();

        return $deal ? (int)$deal['ID'] : null;
    }

    public function handleTaskStatusChange(
        int $taskId,
        int $dealId,
        int $currentStatus,
        int $previousStatus,
        array $currentFields = []
    ): void {
        if ($taskId <= 0 || $dealId <= 0) {
            return;
        }

        if ($currentStatus === CTasks::STATE_IN_PROGRESS) {
            $this->startActiveInterval($taskId, $dealId, $currentFields);
            return;
        }

        if ($currentStatus > 0) {
            $this->finishActiveInterval($taskId);
        }
    }

    public function syncDealRow(int $dealId): void
    {
        if ($dealId <= 0 || !Loader::includeModule('crm')) {
            return;
        }

        $deal = CCrmDeal::GetByID($dealId, false);
        if (!$deal) {
            return;
        }

        $taskId = $this->getTaskIdForDeal($deal);
        $seconds = 0;
        if ($taskId > 0 && $this->isDealClosed($deal)) {
            $seconds = $this->getDealTrackedSeconds($taskId, true);
        }

        (new TimeTrackingRepository())->upsertDealRow($this->buildDealRowData($deal, $taskId, $seconds));
    }

    public function syncElapsedItem(int $elapsedId): void
    {
        if ($elapsedId <= 0 || !Loader::includeModule('tasks') || !Loader::includeModule('crm')) {
            return;
        }

        $elapsed = \CTaskElapsedTime::GetList([], ['ID' => $elapsedId])->Fetch();
        if (!$elapsed) {
            return;
        }

        $taskId = (int)($elapsed['TASK_ID'] ?? 0);
        $dealId = $this->getDealIdByTaskId($taskId);
        if (!$dealId) {
            return;
        }

        $this->syncDealRow($dealId);
    }

    private function startActiveInterval(int $taskId, int $dealId, array $taskFields = []): void
    {
        if ($this->getActiveInterval($taskId) !== null) {
            return;
        }

        $task = $taskFields;
        if (empty($task['RESPONSIBLE_ID'])) {
            $task = array_merge($this->getTaskFields($taskId), $taskFields);
        }
        $employeeId = (int)($task['RESPONSIBLE_ID'] ?? 0);
        if ($employeeId <= 0) {
            global $USER;
            $employeeId = is_object($USER) ? (int)$USER->GetID() : 0;
        }

        if ($employeeId <= 0) {
            return;
        }

        Option::set(self::MODULE_ID, $this->getActiveOptionName($taskId), json_encode([
            'task_id' => $taskId,
            'deal_id' => $dealId,
            'employee_id' => $employeeId,
            'started_at' => time(),
        ]));
    }

    private function finishActiveInterval(int $taskId): int
    {
        $interval = $this->getActiveInterval($taskId);
        if ($interval === null) {
            return 0;
        }

        $startedAt = (int)($interval['started_at'] ?? 0);
        $seconds = time() - $startedAt;
        $this->clearActiveInterval($taskId);

        if ($seconds <= 0) {
            return 0;
        }

        $this->addAccumulatedSeconds($taskId, $seconds);

        return $seconds;
    }

    private function getActiveInterval(int $taskId): ?array
    {
        $raw = Option::get(self::MODULE_ID, $this->getActiveOptionName($taskId), '');
        if ($raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private function clearActiveInterval(int $taskId): void
    {
        Option::delete(self::MODULE_ID, ['name' => $this->getActiveOptionName($taskId)]);
    }

    private function getActiveOptionName(int $taskId): string
    {
        return self::ACTIVE_OPTION_PREFIX . $taskId;
    }

    private function addAccumulatedSeconds(int $taskId, int $seconds): void
    {
        if ($taskId <= 0 || $seconds <= 0) {
            return;
        }

        Option::set(
            self::MODULE_ID,
            $this->getAccumulatedOptionName($taskId),
            (string)($this->getAccumulatedSeconds($taskId) + $seconds)
        );
    }

    private function getAccumulatedSeconds(int $taskId): int
    {
        if ($taskId <= 0) {
            return 0;
        }

        return max(0, (int)Option::get(self::MODULE_ID, $this->getAccumulatedOptionName($taskId), '0'));
    }

    private function getAccumulatedOptionName(int $taskId): string
    {
        return self::ACCUMULATED_OPTION_PREFIX . $taskId;
    }

    private function getTaskFields(int $taskId): array
    {
        if ($taskId <= 0 || !Loader::includeModule('tasks')) {
            return [];
        }

        $task = \CTasks::GetByID($taskId, false)->Fetch();
        return is_array($task) ? $task : [];
    }

    private function getDealTrackedSeconds(int $taskId, bool $includeActiveInterval = false): int
    {
        if ($taskId <= 0) {
            return 0;
        }

        $seconds = $this->getAccumulatedSeconds($taskId);
        if ($includeActiveInterval) {
            $seconds += $this->getCurrentActiveIntervalSeconds($taskId);
        }

        return max($seconds, $this->getTaskElapsedSeconds($taskId));
    }

    private function getCurrentActiveIntervalSeconds(int $taskId): int
    {
        $interval = $this->getActiveInterval($taskId);
        if ($interval === null) {
            return 0;
        }

        $startedAt = (int)($interval['started_at'] ?? 0);
        if ($startedAt <= 0) {
            return 0;
        }

        return max(0, time() - $startedAt);
    }

    private function getTaskElapsedSeconds(int $taskId): int
    {
        if ($taskId <= 0 || !Loader::includeModule('tasks')) {
            return 0;
        }

        $seconds = 0;
        $rows = \CTaskElapsedTime::GetList([], ['TASK_ID' => $taskId]);
        while ($row = $rows->Fetch()) {
            $seconds += $this->extractSecondsFromElapsedRow($row);
        }

        return max(
            $seconds,
            $this->getTaskElapsedSecondsFromDb($taskId),
            $this->getTaskTimerSecondsFromDb($taskId),
            $this->getTaskFactSeconds($taskId),
            $this->getTaskFactSecondsFromDb($taskId)
        );
    }

    private function extractSecondsFromElapsedRow(array $row): int
    {
        if (!empty($row['SECONDS'])) {
            return max(0, (int)$row['SECONDS']);
        }

        if (!empty($row['MINUTES'])) {
            return max(0, (int)$row['MINUTES'] * 60);
        }

        if (!empty($row['HOURS'])) {
            return max(0, (int)round(((float)$row['HOURS']) * 3600));
        }

        return 0;
    }

    private function getTaskFactSeconds(int $taskId): int
    {
        $task = $this->getTaskFields($taskId);
        if (!$task) {
            return 0;
        }

        $candidateFields = [
            'TIME_SPENT_IN_LOGS',
            'TIME_SPENT',
            'DURATION_FACT',
        ];

        $seconds = 0;
        foreach ($candidateFields as $fieldName) {
            if (!array_key_exists($fieldName, $task)) {
                continue;
            }

            $seconds = max($seconds, $this->normalizeDurationToSeconds($task[$fieldName]));
        }

        return $seconds;
    }

    private function getTaskElapsedSecondsFromDb(int $taskId): int
    {
        try {
            $connection = Application::getConnection();
            if (!$connection->isTableExists('b_tasks_elapsed_time')) {
                return 0;
            }

            $fields = $connection->getTableFields('b_tasks_elapsed_time');
            $selectParts = [];
            if (isset($fields['SECONDS'])) {
                $selectParts[] = 'COALESCE(SUM(SECONDS), 0)';
            }
            if (isset($fields['MINUTES'])) {
                $selectParts[] = 'COALESCE(SUM(MINUTES), 0) * 60';
            }
            if (isset($fields['HOURS'])) {
                $selectParts[] = 'COALESCE(SUM(HOURS), 0) * 3600';
            }

            if (!$selectParts) {
                return 0;
            }

            $sql = 'SELECT (' . implode(' + ', $selectParts) . ') AS SECONDS_SUM FROM b_tasks_elapsed_time WHERE TASK_ID = ' . $taskId;
            return max(0, (int)round((float)$connection->queryScalar($sql)));
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }

            return 0;
        }
    }

    private function getTaskFactSecondsFromDb(int $taskId): int
    {
        try {
            $connection = Application::getConnection();
            if (!$connection->isTableExists('b_tasks')) {
                return 0;
            }

            $fields = $connection->getTableFields('b_tasks');
            $candidateFields = [
                'TIME_SPENT_IN_LOGS',
                'TIME_SPENT',
                'DURATION_FACT',
            ];

            $selectFields = array_values(array_filter($candidateFields, static function (string $fieldName) use ($fields): bool {
                return isset($fields[$fieldName]);
            }));

            if (!$selectFields) {
                return 0;
            }

            $row = $connection->query('SELECT ' . implode(', ', $selectFields) . ' FROM b_tasks WHERE ID = ' . $taskId)->fetch();
            if (!$row) {
                return 0;
            }

            $seconds = 0;
            foreach ($selectFields as $fieldName) {
                $seconds = max($seconds, $this->normalizeDurationToSeconds($row[$fieldName]));
            }

            return $seconds;
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }

            return 0;
        }
    }

    private function getTaskTimerSecondsFromDb(int $taskId): int
    {
        try {
            $connection = Application::getConnection();
            if (!$connection->isTableExists('b_tasks_timer')) {
                return 0;
            }

            $fields = $connection->getTableFields('b_tasks_timer');
            if (!isset($fields['TASK_ID'])) {
                return 0;
            }

            $selectParts = [];
            if (isset($fields['TIMER_ACCUMULATOR'])) {
                $selectParts[] = 'COALESCE(SUM(TIMER_ACCUMULATOR), 0)';
            }
            if (isset($fields['SECONDS'])) {
                $selectParts[] = 'COALESCE(SUM(SECONDS), 0)';
            }

            if (!$selectParts) {
                return 0;
            }

            $sql = 'SELECT (' . implode(' + ', $selectParts) . ') AS SECONDS_SUM FROM b_tasks_timer WHERE TASK_ID = ' . $taskId;
            return max(0, (int)round((float)$connection->queryScalar($sql)));
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }

            return 0;
        }
    }

    private function normalizeDurationToSeconds($value): int
    {
        if (is_numeric($value)) {
            return max(0, (int)round((float)$value));
        }

        $value = trim((string)$value);
        if ($value === '') {
            return 0;
        }

        if (preg_match('/^(\d+):(\d{1,2})(?::(\d{1,2}))?$/', $value, $matches)) {
            $parts = array_map('intval', array_slice($matches, 1));
            if (count($parts) === 2) {
                return ($parts[0] * 60) + $parts[1];
            }

            return ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }

        return 0;
    }

    private function getTaskIdForDeal(array $deal): int
    {
        $taskId = (int)($deal[UserFieldInstaller::DEAL_TASK_FIELD] ?? 0);
        if ($taskId > 0) {
            return $taskId;
        }

        return $this->findTaskIdByDealId((int)($deal['ID'] ?? 0));
    }

    private function findTaskIdByDealId(int $dealId): int
    {
        if ($dealId <= 0 || !Loader::includeModule('tasks')) {
            return 0;
        }

        $crmLink = 'D_' . $dealId;

        try {
            $tasks = \CTasks::GetList(
                ['ID' => 'DESC'],
                ['UF_CRM_TASK' => $crmLink],
                ['ID'],
                ['nTopCount' => 1]
            );
            if ($task = $tasks->Fetch()) {
                return (int)$task['ID'];
            }
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }
        }

        try {
            $tasks = \CTasks::GetList(
                ['ID' => 'DESC'],
                ['%TITLE' => 'Сделка #' . $dealId],
                ['ID', 'TITLE'],
                ['nTopCount' => 1]
            );
            if ($task = $tasks->Fetch()) {
                return (int)$task['ID'];
            }
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }
        }

        return $this->findTaskIdByDealIdFromDb($dealId);
    }

    private function findTaskIdByDealIdFromDb(int $dealId): int
    {
        try {
            $connection = Application::getConnection();
            $sqlHelper = $connection->getSqlHelper();
            $crmLink = $sqlHelper->forSql('D_' . $dealId);

            if ($connection->isTableExists('b_utm_tasks_task')) {
                $fields = $connection->getTableFields('b_utm_tasks_task');
                if (isset($fields['FIELD_ID'], $fields['VALUE_ID'], $fields['VALUE'])) {
                    $taskId = (int)$connection->queryScalar(
                        "SELECT VALUE_ID FROM b_utm_tasks_task WHERE FIELD_ID = 'UF_CRM_TASK' AND VALUE = '{$crmLink}' ORDER BY VALUE_ID DESC LIMIT 1"
                    );
                    if ($taskId > 0) {
                        return $taskId;
                    }
                }
            }

            if ($connection->isTableExists('b_uts_tasks_task')) {
                $fields = $connection->getTableFields('b_uts_tasks_task');
                if (isset($fields['VALUE_ID'], $fields['UF_CRM_TASK'])) {
                    $taskId = (int)$connection->queryScalar(
                        "SELECT VALUE_ID FROM b_uts_tasks_task WHERE UF_CRM_TASK LIKE '%{$crmLink}%' ORDER BY VALUE_ID DESC LIMIT 1"
                    );
                    if ($taskId > 0) {
                        return $taskId;
                    }
                }
            }

            if ($connection->isTableExists('b_tasks')) {
                $titleLike = $sqlHelper->forSql('%Сделка #' . $dealId . '%');
                $taskId = (int)$connection->queryScalar(
                    "SELECT ID FROM b_tasks WHERE TITLE LIKE '{$titleLike}' ORDER BY ID DESC LIMIT 1"
                );
                if ($taskId > 0) {
                    return $taskId;
                }
            }
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), self::MODULE_ID);
            }
        }

        return 0;
    }

    private function buildDealRowData(array $deal, int $taskId = 0, int $seconds = 0): array
    {
        $employeeId = (int)($deal['ASSIGNED_BY_ID'] ?? 0);

        return [
            'UF_TASK_ID' => $taskId,
            'UF_DEAL_ID' => (int)($deal['ID'] ?? 0),
            'UF_DEAL_TITLE' => (string)($deal['TITLE'] ?? ''),
            'UF_DEAL_AMOUNT' => (float)($deal['OPPORTUNITY'] ?? 0),
            'UF_DEAL_STAGE' => $this->getDealStageName($deal),
            'UF_EMPLOYEE_ID' => $employeeId,
            'UF_SECONDS' => $seconds,
            'UF_WORK_DATE_RAW' => $deal['DATE_CREATE'] ?? null,
            'UF_MONTH_KEY' => $this->getDealMonthKey($deal),
            'UF_IS_CLOSED' => $this->isDealClosed($deal),
        ];
    }

    private function getDealMonthKey(array $deal): string
    {
        $date = $deal['DATE_CREATE'] ?? null;
        if ($date) {
            return date('Y-m', MakeTimeStamp($date));
        }

        return date('Y-m');
    }

    public function isDealClosed(array $deal): bool
    {
        $semantic = (string)($deal['STAGE_SEMANTIC_ID'] ?? '');
        return in_array($semantic, ['S', 'F'], true);
    }

    public function getDealStageName(array $deal): string
    {
        $stageId = (string)($deal['STAGE_ID'] ?? '');
        if ($stageId === '') {
            return '';
        }

        $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);

        if (class_exists('\CCrmDeal') && method_exists('\CCrmDeal', 'GetStageName')) {
            $stageName = \CCrmDeal::GetStageName($stageId, $categoryId);
            if (is_string($stageName) && $stageName !== '') {
                return $stageName;
            }
        }

        if (class_exists('\CCrmStatus')) {
            $stageNames = \CCrmStatus::GetStatusList('DEAL_STAGE');
            if (!empty($stageNames[$stageId])) {
                return (string)$stageNames[$stageId];
            }
        }

        return $stageId;
    }

    public function isDealJustClosed(array $currentFields, array $previousFields): bool
    {
        $currentSemantic = (string)($currentFields['STAGE_SEMANTIC_ID'] ?? '');
        $previousSemantic = (string)($previousFields['STAGE_SEMANTIC_ID'] ?? '');

        if ($currentSemantic === $previousSemantic) {
            return false;
        }

        return in_array($currentSemantic, ['S', 'F'], true);
    }
}
