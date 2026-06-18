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

    public function getEmployeeStats(int $employeeId, string $monthKey): array
    {
        $dataClass = $this->getDataClass();

        $seconds = 0;
        $hoursRows = $dataClass::getList([
            'filter' => [
                '=UF_EMPLOYEE_ID' => $employeeId,
                '=UF_MONTH_KEY' => $monthKey,
                '=UF_SOURCE' => 'deal',
            ],
            'select' => ['UF_SECONDS'],
        ]);
        while ($row = $hoursRows->fetch()) {
            $seconds += (int)$row['UF_SECONDS'];
        }

        $closedDeals = [];
        $closedRows = $dataClass::getList([
            'filter' => [
                '=UF_EMPLOYEE_ID' => $employeeId,
                '=UF_MONTH_KEY' => $monthKey,
                '=UF_IS_CLOSED' => 1,
                '=UF_SOURCE' => 'deal',
            ],
            'select' => ['UF_DEAL_ID'],
        ]);
        while ($row = $closedRows->fetch()) {
            $closedDeals[(int)$row['UF_DEAL_ID']] = true;
        }

        return [
            'hours' => round($seconds / 3600, 2),
            'closed_deals' => count($closedDeals),
        ];
    }

    public function getEmployeeIds(): array
    {
        $dataClass = $this->getDataClass();
        $result = $dataClass::getList([
            'select' => ['UF_EMPLOYEE_ID'],
            'filter' => ['=UF_SOURCE' => 'deal'],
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
