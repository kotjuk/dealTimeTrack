<?php

namespace Sync\DealTimeTrack\Security;

use Bitrix\Main\Config\Option;

class Access
{
    private const MODULE_ID = 'sync.dealtimetrack';

    public static function canViewReport(?\CUser $user = null): bool
    {
        if ($user === null) {
            global $USER;
            $user = is_object($USER) ? $USER : null;
        }

        if (!$user instanceof \CUser || !$user->IsAuthorized()) {
            return false;
        }

        if ($user->IsAdmin()) {
            return true;
        }

        $allowedGroups = self::getManagerGroupIds();
        if (!$allowedGroups) {
            return false;
        }

        $userGroups = array_map('intval', (array)$user->GetUserGroupArray());
        return (bool)array_intersect($allowedGroups, $userGroups);
    }

    public static function getManagerGroupIds(): array
    {
        $raw = (string)Option::get(self::MODULE_ID, 'manager_group_ids', '1');

        return array_values(array_unique(array_filter(
            array_map('intval', preg_split('/[,\s]+/', $raw) ?: [])
        )));
    }
}
