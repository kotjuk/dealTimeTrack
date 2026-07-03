<?php

namespace Sync\DealTimeTrack\Repository;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Install\HlBlockInstaller;

class TimeTrackingRepository
{
    private ?string $dataClass = null;

    public function getDataClass(): string
    {
        if ($this->dataClass) {
            return $this->dataClass;
        }

        if (!Loader::includeModule('highloadblock')) {
            throw new \RuntimeException('Модуль highloadblock не установлен');
        }

        $hlBlockId = HlBlockInstaller::getHlBlockId();
        if (!$hlBlockId) {
            throw new \RuntimeException('HL-блок учёта времени не найден. Переустановите модуль.');
        }

        HlBlockInstaller::installFields($hlBlockId);

        $hlBlock = HighloadBlockTable::getById($hlBlockId)->fetch();
        $entity = HighloadBlockTable::compileEntity($hlBlock);
        $this->dataClass = $entity->getDataClass();

        return $this->dataClass;
    }

    public function upsertFromElapsed(array $data): void
    {
        $dataClass = $this->getDataClass();
        $elapsedId = (int)($data['UF_ELAPSED_ID'] ?? 0);

        if ($elapsedId <= 0) {
            return;
        }

        $existing = $dataClass::getList([
            'filter' => ['=UF_ELAPSED_ID' => $elapsedId],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        $fields = $this->prepareFields($data);

        if ($existing) {
            $dataClass::update((int)$existing['ID'], $fields);
            return;
        }

        $dataClass::add($fields);
    }

    public function addManualRow(array $data): int
    {
        $dataClass = $this->getDataClass();
        $fields = $this->prepareFields(array_merge($data, [
            'UF_SOURCE' => 'manual',
            'UF_ELAPSED_ID' => null,
        ]));

        $result = $dataClass::add($fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }

        return (int)$result->getId();
    }

    public function addAutoRow(array $data): int
    {
        $dataClass = $this->getDataClass();
        $fields = $this->prepareFields(array_merge($data, [
            'UF_SOURCE' => 'auto',
            'UF_ELAPSED_ID' => null,
        ]));

        $result = $dataClass::add($fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }

        return (int)$result->getId();
    }

    public function upsertDealRow(array $data): int
    {
        $dataClass = $this->getDataClass();
        $dealId = (int)($data['UF_DEAL_ID'] ?? 0);

        if ($dealId <= 0) {
            return 0;
        }

        $existing = $dataClass::getList([
            'filter' => [
                '=UF_DEAL_ID' => $dealId,
                '=UF_SOURCE' => 'deal',
            ],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        $fields = $this->prepareFields(array_merge($data, [
            'UF_SOURCE' => 'deal',
            'UF_ELAPSED_ID' => null,
        ]));

        if ($existing) {
            $result = $dataClass::update((int)$existing['ID'], $fields);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }

            return (int)$existing['ID'];
        }

        $result = $dataClass::add($fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }

        return (int)$result->getId();
    }

    public function addWriteOffRow(array $data): int
    {
        $dataClass = $this->getDataClass();
        $fields = $this->prepareFields(array_merge($data, [
            'UF_SOURCE' => 'writeoff',
            'UF_TASK_ID' => null,
            'UF_ELAPSED_ID' => null,
        ]));

        $result = $dataClass::add($fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }

        return (int)$result->getId();
    }

    public function getDealRow(int $dealId): ?array
    {
        if ($dealId <= 0) {
            return null;
        }

        $dataClass = $this->getDataClass();
        $row = $dataClass::getList([
            'filter' => [
                '=UF_DEAL_ID' => $dealId,
                '=UF_SOURCE' => 'deal',
            ],
            'select' => ['*'],
            'limit' => 1,
        ])->fetch();

        return is_array($row) ? $row : null;
    }

    public function getWriteOffRows(int $dealId, int $limit = 100): array
    {
        if ($dealId <= 0) {
            return [];
        }

        $dataClass = $this->getDataClass();
        $result = $dataClass::getList([
            'filter' => [
                '=UF_DEAL_ID' => $dealId,
                '=UF_SOURCE' => 'writeoff',
            ],
            'order' => [
                'UF_SPENT_AT' => 'DESC',
                'ID' => 'DESC',
            ],
            'limit' => $limit,
        ]);

        $rows = [];
        while ($row = $result->fetch()) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function deleteByElapsedId(int $elapsedId): void
    {
        if ($elapsedId <= 0) {
            return;
        }

        $dataClass = $this->getDataClass();
        $row = $dataClass::getList([
            'filter' => ['=UF_ELAPSED_ID' => $elapsedId],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        if ($row) {
            $dataClass::delete((int)$row['ID']);
        }
    }

    public function markDealRowsClosed(int $dealId, float $dealAmount, string $dealTitle, string $dealStage = ''): void
    {
        $dataClass = $this->getDataClass();
        $rows = $dataClass::getList([
            'filter' => ['=UF_DEAL_ID' => $dealId],
            'select' => ['ID'],
        ]);

        while ($row = $rows->fetch()) {
            $dataClass::update((int)$row['ID'], [
                'UF_IS_CLOSED' => 1,
                'UF_DEAL_AMOUNT' => $dealAmount,
                'UF_DEAL_TITLE' => $dealTitle,
                'UF_DEAL_STAGE' => $dealStage,
            ]);
        }
    }

    public function getRows(array $filter = [], int $limit = 200): array
    {
        $dataClass = $this->getDataClass();
        $result = $dataClass::getList([
            'filter' => $filter,
            'order' => ['ID' => 'DESC'],
            'limit' => $limit,
        ]);

        $rows = [];
        while ($row = $result->fetch()) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function getDealRows(array $filter = [], int $limit = 200): array
    {
        $filter = array_merge(['=UF_SOURCE' => 'deal'], $filter);

        return $this->getRows($filter, $limit);
    }

    public function getReportRows(array $dealFilter = [], int $employeeId = 0, int $limit = 200): array
    {
        unset($dealFilter['=UF_EMPLOYEE_ID']);

        $dealRows = $this->getDealRows($dealFilter, $limit);
        $reportRows = [];

        foreach ($dealRows as $dealRow) {
            $dealId = (int)($dealRow['UF_DEAL_ID'] ?? 0);
            $entries = $this->getWriteOffRows($dealId, 500);

            if ($employeeId > 0) {
                $entries = array_values(array_filter($entries, static function (array $entry) use ($employeeId): bool {
                    return (int)($entry['UF_EMPLOYEE_ID'] ?? 0) === $employeeId;
                }));

                if (!$entries) {
                    continue;
                }
            }

            $employeeTotals = [];
            $comments = [];
            foreach ($entries as $entry) {
                $entryEmployeeId = (int)($entry['UF_EMPLOYEE_ID'] ?? 0);
                if ($entryEmployeeId > 0) {
                    if (!isset($employeeTotals[$entryEmployeeId])) {
                        $employeeTotals[$entryEmployeeId] = 0;
                    }
                    $employeeTotals[$entryEmployeeId] += (int)($entry['UF_SECONDS'] ?? 0);
                }

                $comment = trim((string)($entry['UF_COMMENT'] ?? ''));
                if ($comment !== '') {
                    $comments[] = [
                        'employee_id' => $entryEmployeeId,
                        'seconds' => (int)($entry['UF_SECONDS'] ?? 0),
                        'date' => ($entry['UF_SPENT_AT'] ?? null) ?: ($entry['UF_WORK_DATE'] ?? null),
                        'comment' => $comment,
                    ];
                }
            }

            $dealRow['REPORT_ENTRIES'] = $entries;
            $dealRow['REPORT_EMPLOYEE_TOTALS'] = $employeeTotals;
            $dealRow['REPORT_COMMENTS'] = $comments;
            $reportRows[] = $dealRow;
        }

        return $reportRows;
    }

    public function getEmployeeStats(int $employeeId, string $monthKey): array
    {
        $dataClass = $this->getDataClass();

        $seconds = 0;
        $dealIds = [];
        $rows = $dataClass::getList([
            'filter' => [
                '=UF_EMPLOYEE_ID' => $employeeId,
                '=UF_MONTH_KEY' => $monthKey,
                '=UF_SOURCE' => 'writeoff',
            ],
            'select' => ['UF_SECONDS', 'UF_DEAL_ID'],
        ]);
        while ($row = $rows->fetch()) {
            $seconds += (int)$row['UF_SECONDS'];
            $dealId = (int)($row['UF_DEAL_ID'] ?? 0);
            if ($dealId > 0) {
                $dealIds[$dealId] = true;
            }
        }

        $successfulDeals = [];
        $failedDeals = [];
        foreach (array_keys($dealIds) as $dealId) {
            $state = $this->getDealCloseState((int)$dealId);
            if ($state === 'success') {
                $successfulDeals[(int)$dealId] = true;
            } elseif ($state === 'failed') {
                $failedDeals[(int)$dealId] = true;
            }
        }

        return [
            'hours' => round($seconds / 3600, 2),
            'successful_deals' => count($successfulDeals),
            'failed_deals' => count($failedDeals),
            'closed_deals' => count($successfulDeals) + count($failedDeals),
        ];
    }

    private function getDealCloseState(int $dealId): string
    {
        if ($dealId <= 0) {
            return '';
        }

        if (Loader::includeModule('crm') && class_exists('\CCrmDeal')) {
            $deal = \CCrmDeal::GetByID($dealId, false);
            if (is_array($deal)) {
                $semantic = (string)($deal['STAGE_SEMANTIC_ID'] ?? '');
                if ($semantic === 'S') {
                    return 'success';
                }
                if ($semantic === 'F') {
                    return 'failed';
                }
            }
        }

        $row = $this->getDealRow($dealId);
        if (!$row || empty($row['UF_IS_CLOSED'])) {
            return '';
        }

        $stage = function_exists('mb_strtolower')
            ? mb_strtolower((string)($row['UF_DEAL_STAGE'] ?? ''))
            : strtolower((string)($row['UF_DEAL_STAGE'] ?? ''));

        if (strpos($stage, 'провал') !== false || strpos($stage, 'проиг') !== false || strpos($stage, 'fail') !== false || strpos($stage, 'lost') !== false) {
            return 'failed';
        }

        return 'success';
    }

    public function getEmployeeIds(): array
    {
        $dataClass = $this->getDataClass();
        $result = $dataClass::getList([
            'select' => ['UF_EMPLOYEE_ID'],
            'filter' => ['=UF_SOURCE' => 'writeoff'],
            'order' => ['UF_EMPLOYEE_ID' => 'ASC'],
        ]);

        $employeeIds = [];
        while ($row = $result->fetch()) {
            $employeeId = (int)($row['UF_EMPLOYEE_ID'] ?? 0);
            if ($employeeId > 0) {
                $employeeIds[$employeeId] = true;
            }
        }

        return array_keys($employeeIds);
    }

    public function getStageNames(): array
    {
        $dataClass = $this->getDataClass();
        $result = $dataClass::getList([
            'filter' => ['=UF_SOURCE' => 'deal'],
            'select' => ['UF_DEAL_STAGE'],
            'order' => ['UF_DEAL_STAGE' => 'ASC'],
        ]);

        $stageNames = [];
        while ($row = $result->fetch()) {
            $stageName = trim((string)($row['UF_DEAL_STAGE'] ?? ''));
            if ($stageName !== '') {
                $stageNames[$stageName] = true;
            }
        }

        return array_keys($stageNames);
    }

    private function prepareFields(array $data): array
    {
        $seconds = (int)($data['UF_SECONDS'] ?? 0);
        $workDate = $data['UF_WORK_DATE'] ?? null;

        if (!$workDate && !empty($data['UF_WORK_DATE_RAW'])) {
            $workDate = ConvertTimeStamp(MakeTimeStamp($data['UF_WORK_DATE_RAW']), 'SHORT');
        }

        $spentAt = $data['UF_SPENT_AT'] ?? null;
        if (!$spentAt && !empty($data['UF_SPENT_AT_RAW'])) {
            $spentAt = ConvertTimeStamp(MakeTimeStamp($data['UF_SPENT_AT_RAW']), 'FULL');
        }

        $monthKey = $data['UF_MONTH_KEY'] ?? null;
        if (!$monthKey && $workDate) {
            $monthKey = date('Y-m', MakeTimeStamp($workDate));
        }

        return [
            'UF_DEAL_ID' => (int)($data['UF_DEAL_ID'] ?? 0),
            'UF_DEAL_TITLE' => (string)($data['UF_DEAL_TITLE'] ?? ''),
            'UF_DEAL_AMOUNT' => (float)($data['UF_DEAL_AMOUNT'] ?? 0),
            'UF_DEAL_STAGE' => (string)($data['UF_DEAL_STAGE'] ?? ''),
            'UF_EMPLOYEE_ID' => (int)($data['UF_EMPLOYEE_ID'] ?? 0),
            'UF_TASK_ID' => (int)($data['UF_TASK_ID'] ?? 0) ?: null,
            'UF_ELAPSED_ID' => !empty($data['UF_ELAPSED_ID']) ? (int)$data['UF_ELAPSED_ID'] : null,
            'UF_SECONDS' => $seconds,
            'UF_HOURS' => round($seconds / 3600, 2),
            'UF_WORK_DATE' => $workDate,
            'UF_SPENT_AT' => $spentAt,
            'UF_MONTH_KEY' => $monthKey,
            'UF_SOURCE' => (string)($data['UF_SOURCE'] ?? 'task'),
            'UF_IS_CLOSED' => !empty($data['UF_IS_CLOSED']) ? 1 : 0,
            'UF_COMMENT' => (string)($data['UF_COMMENT'] ?? ''),
        ];
    }
}
