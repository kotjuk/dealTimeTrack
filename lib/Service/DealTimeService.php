<?php

namespace Sync\DealTimeTrack\Service;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use CCrmDeal;
use Sync\DealTimeTrack\Repository\TimeTrackingRepository;

class DealTimeService
{
    public function syncDealRow(int $dealId): void
    {
        $deal = $this->getDeal($dealId);
        if (!$deal) {
            return;
        }

        $repository = new TimeTrackingRepository();
        $existing = $repository->getDealRow($dealId);

        $repository->upsertDealRow($this->buildDealRowData(
            $deal,
            (int)($existing['UF_SECONDS'] ?? 0),
            (int)($existing['UF_EMPLOYEE_ID'] ?? 0),
            (string)($existing['UF_COMMENT'] ?? '')
        ));
    }

    public function writeOffTime(int $dealId, string $timeText, string $comment, int $userId): int
    {
        $seconds = $this->parseDurationToSeconds($timeText);
        if ($seconds <= 0) {
            throw new \RuntimeException('Укажите затраченное время');
        }

        $deal = $this->getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Сделка не найдена');
        }

        $comment = trim($comment);
        $repository = new TimeTrackingRepository();
        $repository->getDataClass();

        $connection = Application::getConnection();
        $connection->startTransaction();

        try {
            $repository->addWriteOffRow($this->buildWriteOffRowData($deal, $seconds, $userId, $comment));
            $this->addTime($deal, $seconds, $userId, $comment, $repository);
            $connection->commitTransaction();
        } catch (\Throwable $exception) {
            $connection->rollbackTransaction();
            throw $exception;
        }

        return $seconds;
    }

    public function getSummary(int $dealId, int $userId = 0): array
    {
        $repository = new TimeTrackingRepository();
        $row = $repository->getDealRow($dealId);

        $seconds = (int)($row['UF_SECONDS'] ?? 0);

        return [
            'row' => $row,
            'entries' => $repository->getWriteOffRows($dealId, 100),
            'seconds' => $seconds,
            'hours' => round($seconds / 3600, 2),
            'is_active' => false,
            'active_seconds' => 0,
            'total_with_active_seconds' => $seconds,
            'started_at' => null,
        ];
    }

    public function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $rest);
    }

    public function formatDurationText(int $seconds): string
    {
        $totalMinutes = (int)round(max(0, $seconds) / 60);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        return $hours . ' ч. ' . $minutes . ' м.';
    }

    public function parseDurationToSeconds(string $timeText): int
    {
        $timeText = trim(function_exists('mb_strtolower') ? mb_strtolower($timeText) : strtolower($timeText));
        if ($timeText === '') {
            return 0;
        }

        $normalized = str_replace(',', '.', $timeText);

        if (preg_match('/^(\d{1,3}):(\d{1,2})$/', $normalized, $matches)) {
            return ((int)$matches[1] * 3600) + ((int)$matches[2] * 60);
        }

        $hours = 0.0;
        $minutes = 0;

        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:ч\.?|час(?:а|ов)?|h)/u', $normalized, $matches)) {
            $hours = (float)$matches[1];
        }

        if (preg_match('/(\d+)\s*(?:м\.?|мин\.?|минута|минуты|минут|m)/u', $normalized, $matches)) {
            $minutes = (int)$matches[1];
        }

        if ($hours > 0 || $minutes > 0) {
            return (int)round($hours * 3600) + ($minutes * 60);
        }

        if (is_numeric($normalized)) {
            return (int)round((float)$normalized * 3600);
        }

        return 0;
    }

    private function addTime(
        array $deal,
        int $seconds,
        int $userId,
        string $comment = '',
        ?TimeTrackingRepository $repository = null
    ): void
    {
        $repository = $repository ?: new TimeTrackingRepository();
        $dealId = (int)($deal['ID'] ?? 0);
        $existing = $repository->getDealRow($dealId);
        $currentSeconds = (int)($existing['UF_SECONDS'] ?? 0);
        $currentComment = (string)($existing['UF_COMMENT'] ?? '');
        $comment = $comment !== '' ? $comment : $currentComment;

        $repository->upsertDealRow($this->buildDealRowData(
            $deal,
            $currentSeconds + $seconds,
            $userId,
            $comment
        ));
    }

    private function buildWriteOffRowData(array $deal, int $seconds, int $employeeId, string $comment = ''): array
    {
        $timestamp = time();

        return [
            'UF_TASK_ID' => null,
            'UF_DEAL_ID' => (int)($deal['ID'] ?? 0),
            'UF_DEAL_TITLE' => (string)($deal['TITLE'] ?? ''),
            'UF_DEAL_AMOUNT' => (float)($deal['OPPORTUNITY'] ?? 0),
            'UF_DEAL_STAGE' => $this->getDealStageName($deal),
            'UF_EMPLOYEE_ID' => $employeeId > 0 ? $employeeId : (int)($deal['ASSIGNED_BY_ID'] ?? 0),
            'UF_SECONDS' => $seconds,
            'UF_WORK_DATE' => ConvertTimeStamp($timestamp, 'SHORT'),
            'UF_SPENT_AT' => ConvertTimeStamp($timestamp, 'FULL'),
            'UF_MONTH_KEY' => date('Y-m', $timestamp),
            'UF_IS_CLOSED' => $this->isDealClosed($deal),
            'UF_COMMENT' => $comment,
        ];
    }

    private function buildDealRowData(array $deal, int $seconds, int $employeeId = 0, string $comment = ''): array
    {
        $employeeId = $employeeId > 0 ? $employeeId : (int)($deal['ASSIGNED_BY_ID'] ?? 0);

        return [
            'UF_TASK_ID' => null,
            'UF_DEAL_ID' => (int)($deal['ID'] ?? 0),
            'UF_DEAL_TITLE' => (string)($deal['TITLE'] ?? ''),
            'UF_DEAL_AMOUNT' => (float)($deal['OPPORTUNITY'] ?? 0),
            'UF_DEAL_STAGE' => $this->getDealStageName($deal),
            'UF_EMPLOYEE_ID' => $employeeId,
            'UF_SECONDS' => $seconds,
            'UF_WORK_DATE_RAW' => $deal['DATE_CREATE'] ?? null,
            'UF_MONTH_KEY' => $this->getDealMonthKey($deal),
            'UF_IS_CLOSED' => $this->isDealClosed($deal),
            'UF_COMMENT' => $comment,
        ];
    }

    private function getDeal(int $dealId): ?array
    {
        if ($dealId <= 0 || !Loader::includeModule('crm')) {
            return null;
        }

        $deal = CCrmDeal::GetByID($dealId, false);
        return is_array($deal) ? $deal : null;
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
}
