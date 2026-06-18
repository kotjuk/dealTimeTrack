<?php

namespace Sync\DealTimeTrack\EventHandlers;

use Bitrix\Crm\OwnerType;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Web\Uri;

class CrmTabHandlers
{
    public static function onEntityDetailsTabsInitialized(Event $event): EventResult
    {
        $entityTypeId = (int)$event->getParameter('entityTypeID');
        $entityId = (int)$event->getParameter('entityID');
        $tabs = $event->getParameter('tabs');

        if (!is_array($tabs) || $entityId <= 0 || !self::isDealEntity($entityTypeId)) {
            return new EventResult(EventResult::SUCCESS, ['tabs' => $tabs]);
        }

        foreach ($tabs as $tab) {
            if (($tab['id'] ?? '') === 'sync_dealtimetrack') {
                return new EventResult(EventResult::SUCCESS, ['tabs' => $tabs]);
            }
        }

        $uri = new Uri('/sync_dealtimetrack/deal.php');
        $uri->addParams([
            'deal_id' => $entityId,
            'IFRAME' => 'Y',
        ]);

        $tabs[] = [
            'id' => 'sync_dealtimetrack',
            'name' => 'Трекинг времени',
            'enabled' => true,
            'loader' => [
                'serviceUrl' => $uri->getUri(),
            ],
        ];

        return new EventResult(EventResult::SUCCESS, ['tabs' => $tabs]);
    }

    private static function isDealEntity(int $entityTypeId): bool
    {
        if (class_exists(OwnerType::class)) {
            return $entityTypeId === OwnerType::Deal;
        }

        return $entityTypeId === 2;
    }
}
