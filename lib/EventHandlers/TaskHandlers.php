<?php

namespace Sync\DealTimeTrack\EventHandlers;

use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Repository\TimeTrackingRepository;
use Sync\DealTimeTrack\Service\DealTaskService;

class TaskHandlers
{
    public static function onElapsedTimeAdd(int $elapsedId, array &$fields): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        (new DealTaskService())->syncElapsedItem($elapsedId);
    }

    public static function onElapsedTimeUpdate(int $elapsedId, array &$fields): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        (new DealTaskService())->syncElapsedItem($elapsedId);
    }

    public static function onElapsedTimeDelete(int $elapsedId): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        (new TimeTrackingRepository())->deleteByElapsedId($elapsedId);
    }

    public static function onTaskUpdate(int $taskId, array &$currentFields, array $previousFields = []): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        if (empty($previousFields) && !empty($currentFields['META:PREV_FIELDS'])) {
            $previousFields = $currentFields['META:PREV_FIELDS'];
        }

        $service = new DealTaskService();
        if ($service->isTaskUpdateLocked()) {
            return;
        }

        $currentStatus = (int)($currentFields['STATUS'] ?? 0);
        $previousStatus = (int)($previousFields['STATUS'] ?? 0);

        if ($currentStatus === $previousStatus) {
            return;
        }

        $dealId = $service->getDealIdByTaskId($taskId);
        if (!$dealId) {
            return;
        }

        $service->handleTaskStatusChange($taskId, $dealId, $currentStatus, $previousStatus, $currentFields);
        $service->syncDealRow($dealId);
    }
}
