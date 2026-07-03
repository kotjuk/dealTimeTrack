<?php

namespace Sync\DealTimeTrack\EventHandlers;

use Bitrix\Main\Loader;
use Sync\DealTimeTrack\Service\DealTimeService;

class CrmHandlers
{
    public static function onDealAdd(array &$fields): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        $dealId = (int)($fields['ID'] ?? 0);
        if ($dealId <= 0) {
            return;
        }

        self::safeCall(static function () use ($dealId): void {
            (new DealTimeService())->syncDealRow($dealId);
        });
    }

    public static function onDealUpdate(array &$fields): void
    {
        if (!Loader::includeModule('sync.dealtimetrack')) {
            return;
        }

        $dealId = (int)($fields['ID'] ?? 0);
        if ($dealId <= 0) {
            return;
        }

        self::safeCall(static function () use ($dealId): void {
            (new DealTimeService())->syncDealRow($dealId);
        });
    }

    private static function safeCall(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            if (function_exists('AddMessage2Log')) {
                AddMessage2Log($exception->getMessage(), 'sync.dealtimetrack');
            }
        }
    }
}
