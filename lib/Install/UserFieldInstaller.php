<?php

namespace Sync\DealTimeTrack\Install;

class UserFieldInstaller
{
    public const DEAL_TASK_FIELD = 'UF_SYNC_TIME_TASK_ID';

    public static function install(): void
    {
        $userTypeEntity = new \CUserTypeEntity();

        $existing = \CUserTypeEntity::GetList([], [
            'ENTITY_ID' => 'CRM_DEAL',
            'FIELD_NAME' => self::DEAL_TASK_FIELD,
        ])->Fetch();

        if ($existing) {
            return;
        }

        $userTypeEntity->Add([
            'ENTITY_ID' => 'CRM_DEAL',
            'FIELD_NAME' => self::DEAL_TASK_FIELD,
            'USER_TYPE_ID' => 'integer',
            'SORT' => 500,
            'MULTIPLE' => 'N',
            'MANDATORY' => 'N',
            'SHOW_FILTER' => 'Y',
            'SHOW_IN_LIST' => 'N',
            'EDIT_IN_LIST' => 'N',
            'EDIT_FORM_LABEL' => ['ru' => 'Задача учёта времени'],
            'LIST_COLUMN_LABEL' => ['ru' => 'Задача учёта времени'],
        ]);
    }

    public static function uninstall(): void
    {
        $row = \CUserTypeEntity::GetList([], [
            'ENTITY_ID' => 'CRM_DEAL',
            'FIELD_NAME' => self::DEAL_TASK_FIELD,
        ])->Fetch();

        if ($row) {
            (new \CUserTypeEntity())->Delete((int)$row['ID']);
        }
    }
}
