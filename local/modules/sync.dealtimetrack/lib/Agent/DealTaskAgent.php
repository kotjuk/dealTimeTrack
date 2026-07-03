<?php

namespace Sync\DealTimeTrack\Agent;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Service\DealTaskService;

class DealTaskAgent
{
    private const MODULE_ID = 'sync.dealtimetrack';
    private const QUEUE_PREFIX = 'queued_agent_';

    public static function queueCreateTask(int $dealId): void
    {
        self::queue('create_task', $dealId, '\\' . __CLASS__ . '::createTask(' . $dealId . ');');
    }

    public static function queueSyncDealRow(int $dealId): void
    {
        self::queue('sync_deal_row', $dealId, '\\' . __CLASS__ . '::syncDealRow(' . $dealId . ');');
    }

    public static function queueCompleteTask(int $dealId): void
    {
        self::queue('complete_task', $dealId, '\\' . __CLASS__ . '::completeTask(' . $dealId . ');');
    }

    public static function createTask(int $dealId): string
    {
        try {
            if (Loader::includeModule(self::MODULE_ID)) {
                (new DealTaskService())->createTaskForDeal($dealId);
            }
        } catch (\Throwable $exception) {
            self::log($exception);
        } finally {
            self::clearQueueFlag('create_task', $dealId);
        }

        return '';
    }

    public static function syncDealRow(int $dealId): string
    {
        try {
            if (Loader::includeModule(self::MODULE_ID)) {
                (new DealTaskService())->syncDealRow($dealId);
            }
        } catch (\Throwable $exception) {
            self::log($exception);
        } finally {
            self::clearQueueFlag('sync_deal_row', $dealId);
        }

        return '';
    }

    public static function completeTask(int $dealId): string
    {
        try {
            if (Loader::includeModule(self::MODULE_ID)) {
                (new DealTaskService())->completeTaskForDeal($dealId);
            }
        } catch (\Throwable $exception) {
            self::log($exception);
        } finally {
            self::clearQueueFlag('complete_task', $dealId);
        }

        return '';
    }

    private static function queue(string $action, int $dealId, string $agentName): void
    {
        if ($dealId <= 0 || !class_exists('\CAgent')) {
            return;
        }

        $optionName = self::getQueueFlagName($action, $dealId);
        if (Option::get(self::MODULE_ID, $optionName, 'N') === 'Y') {
            return;
        }

        Option::set(self::MODULE_ID, $optionName, 'Y');

        $agentId = \CAgent::AddAgent(
            $agentName,
            self::MODULE_ID,
            'N',
            0,
            '',
            'Y',
            ConvertTimeStamp(time() + 2, 'FULL')
        );

        if (!$agentId) {
            self::clearQueueFlag($action, $dealId);
        }
    }

    private static function clearQueueFlag(string $action, int $dealId): void
    {
        Option::delete(self::MODULE_ID, ['name' => self::getQueueFlagName($action, $dealId)]);
    }

    private static function getQueueFlagName(string $action, int $dealId): string
    {
        return self::QUEUE_PREFIX . $action . '_' . $dealId;
    }

    private static function log(\Throwable $exception): void
    {
        if (function_exists('AddMessage2Log')) {
            AddMessage2Log($exception->getMessage(), self::MODULE_ID);
        }
    }
}
