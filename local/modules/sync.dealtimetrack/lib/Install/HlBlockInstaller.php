<?php

namespace Sync\DealTimeTrack\Install;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Loader;

class HlBlockInstaller
{
    public const TABLE_NAME = 'sync_deal_time_tracking';
    public const ENTITY_NAME = 'SyncDealTimeTracking';

    public static function install(): void
    {
        if (!Loader::includeModule('highloadblock')) {
            throw new \RuntimeException('Модуль highloadblock не установлен');
        }

        $hlBlockId = self::getHlBlockId();
        if (!$hlBlockId) {
            $result = HighloadBlockTable::add([
                'NAME' => self::ENTITY_NAME,
                'TABLE_NAME' => self::TABLE_NAME,
            ]);

            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }

            $hlBlockId = (int)$result->getId();
        }

        self::installFields($hlBlockId);
    }

    public static function installFields(int $hlBlockId): void
    {
        if ($hlBlockId <= 0) {
            return;
        }

        $entityId = 'HLBLOCK_' . $hlBlockId;
        $userTypeEntity = new \CUserTypeEntity();

        $existingFields = [];
        $existing = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $entityId]);
        while ($row = $existing->Fetch()) {
            $existingFields[(string)$row['FIELD_NAME']] = true;
        }

        foreach (self::getFields() as $field) {
            if (!empty($existingFields[$field['FIELD_NAME']])) {
                continue;
            }

            $userTypeEntity->Add(array_merge([
                'ENTITY_ID' => $entityId,
                'SORT' => 100,
                'MULTIPLE' => 'N',
                'SHOW_FILTER' => 'Y',
                'SHOW_IN_LIST' => 'Y',
            ], $field));
        }
    }

    private static function getFields(): array
    {
        return [
            ['FIELD_NAME' => 'UF_DEAL_ID', 'USER_TYPE_ID' => 'integer', 'MANDATORY' => 'Y', 'EDIT_FORM_LABEL' => ['ru' => 'ID сделки']],
            ['FIELD_NAME' => 'UF_DEAL_TITLE', 'USER_TYPE_ID' => 'string', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Название сделки']],
            ['FIELD_NAME' => 'UF_DEAL_AMOUNT', 'USER_TYPE_ID' => 'double', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Сумма сделки']],
            ['FIELD_NAME' => 'UF_DEAL_STAGE', 'USER_TYPE_ID' => 'string', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Стадия сделки']],
            ['FIELD_NAME' => 'UF_EMPLOYEE_ID', 'USER_TYPE_ID' => 'employee', 'MANDATORY' => 'Y', 'EDIT_FORM_LABEL' => ['ru' => 'Сотрудник']],
            ['FIELD_NAME' => 'UF_TASK_ID', 'USER_TYPE_ID' => 'integer', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'ID задачи']],
            ['FIELD_NAME' => 'UF_ELAPSED_ID', 'USER_TYPE_ID' => 'integer', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'ID записи времени']],
            ['FIELD_NAME' => 'UF_SECONDS', 'USER_TYPE_ID' => 'integer', 'MANDATORY' => 'Y', 'EDIT_FORM_LABEL' => ['ru' => 'Секунды']],
            ['FIELD_NAME' => 'UF_HOURS', 'USER_TYPE_ID' => 'double', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Часы']],
            ['FIELD_NAME' => 'UF_WORK_DATE', 'USER_TYPE_ID' => 'date', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Дата работы']],
            ['FIELD_NAME' => 'UF_SPENT_AT', 'USER_TYPE_ID' => 'datetime', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Дата списания']],
            ['FIELD_NAME' => 'UF_MONTH_KEY', 'USER_TYPE_ID' => 'string', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Месяц (YYYY-MM)']],
            ['FIELD_NAME' => 'UF_SOURCE', 'USER_TYPE_ID' => 'string', 'MANDATORY' => 'Y', 'EDIT_FORM_LABEL' => ['ru' => 'Источник']],
            ['FIELD_NAME' => 'UF_IS_CLOSED', 'USER_TYPE_ID' => 'boolean', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Сделка закрыта']],
            ['FIELD_NAME' => 'UF_COMMENT', 'USER_TYPE_ID' => 'string', 'MANDATORY' => 'N', 'EDIT_FORM_LABEL' => ['ru' => 'Комментарий']],
        ];
    }

    public static function uninstall(): void
    {
        if (!Loader::includeModule('highloadblock')) {
            return;
        }

        $hlBlockId = self::getHlBlockId();
        if (!$hlBlockId) {
            return;
        }

        HighloadBlockTable::delete($hlBlockId);
    }

    public static function getHlBlockId(): ?int
    {
        if (!Loader::includeModule('highloadblock')) {
            return null;
        }

        $row = HighloadBlockTable::getList([
            'filter' => ['=TABLE_NAME' => self::TABLE_NAME],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        return $row ? (int)$row['ID'] : null;
    }
}
