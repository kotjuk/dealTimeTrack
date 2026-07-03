<?php

use Bitrix\Main\EventManager;
use Bitrix\Main\ModuleManager;
use Sync\DealTimeTrack\Install\HlBlockInstaller;

class sync_dealtimetrack extends CModule
{
    public $MODULE_ID = 'sync.dealtimetrack';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME = 'Учёт времени по сделкам';
    public $MODULE_DESCRIPTION = 'Добавляет трекинг времени в карточку сделки и синхронизирует время в HL-таблицу';
    public $PARTNER_NAME = 'Sync';
    public $PARTNER_URI = '';

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';

        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
    }

    public function DoInstall(): void
    {
        ModuleManager::registerModule($this->MODULE_ID);
        $this->InstallDB();
        $this->InstallEvents();
        $this->InstallFiles();
    }

    public function DoUninstall(): void
    {
        $this->UnInstallEvents();
        $this->UnInstallFiles();
        $this->UnInstallDB();
        ModuleManager::unRegisterModule($this->MODULE_ID);
    }

    public function InstallDB(): bool
    {
        require_once __DIR__ . '/../include.php';

        HlBlockInstaller::install();

        return true;
    }

    public function UnInstallDB(): bool
    {
        require_once __DIR__ . '/../include.php';

        HlBlockInstaller::uninstall();

        return true;
    }

    public function InstallEvents(): bool
    {
        $eventManager = EventManager::getInstance();

        $eventManager->registerEventHandler(
            'crm',
            'OnAfterCrmDealAdd',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers',
            'onDealAdd'
        );

        $eventManager->registerEventHandler(
            'crm',
            'OnAfterCrmDealUpdate',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers',
            'onDealUpdate'
        );

        $eventManager->registerEventHandler(
            'crm',
            'onEntityDetailsTabsInitialized',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmTabHandlers',
            'onEntityDetailsTabsInitialized'
        );

        $this->UnInstallTaskEvents();
        $this->UnInstallLegacyCrmEvents();
        $this->UnInstallLegacyAgents();

        return true;
    }

    public function UnInstallEvents(): bool
    {
        $eventManager = EventManager::getInstance();

        $eventManager->unRegisterEventHandler(
            'crm',
            'OnAfterCrmDealAdd',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers',
            'onDealAdd'
        );

        $eventManager->unRegisterEventHandler(
            'crm',
            'OnAfterCrmDealUpdate',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers',
            'onDealUpdate'
        );

        $eventManager->unRegisterEventHandler(
            'crm',
            'onEntityDetailsTabsInitialized',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmTabHandlers',
            'onEntityDetailsTabsInitialized'
        );

        $this->UnInstallTaskEvents();
        $this->UnInstallLegacyCrmEvents();
        $this->UnInstallLegacyAgents();

        return true;
    }

    private function UnInstallTaskEvents(): void
    {
        $eventManager = EventManager::getInstance();

        $eventManager->unRegisterEventHandler(
            'tasks',
            'OnTaskElapsedTimeAdd',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\TaskHandlers',
            'onElapsedTimeAdd'
        );

        $eventManager->unRegisterEventHandler(
            'tasks',
            'OnTaskElapsedTimeUpdate',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\TaskHandlers',
            'onElapsedTimeUpdate'
        );

        $eventManager->unRegisterEventHandler(
            'tasks',
            'OnTaskElapsedTimeDelete',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\TaskHandlers',
            'onElapsedTimeDelete'
        );

        $eventManager->unRegisterEventHandler(
            'tasks',
            'OnTaskUpdate',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\TaskHandlers',
            'onTaskUpdate'
        );
    }

    private function UnInstallLegacyCrmEvents(): void
    {
        EventManager::getInstance()->unRegisterEventHandler(
            'crm',
            'OnBeforeCrmDealUpdate',
            $this->MODULE_ID,
            'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers',
            'onBeforeDealUpdate'
        );
    }

    private function UnInstallLegacyAgents(): void
    {
        if (!class_exists('CAgent')) {
            return;
        }

        if (method_exists('CAgent', 'RemoveModuleAgents')) {
            CAgent::RemoveModuleAgents($this->MODULE_ID);
            return;
        }

        $agents = CAgent::GetList([], ['MODULE_ID' => $this->MODULE_ID]);
        while ($agent = $agents->Fetch()) {
            CAgent::Delete((int)$agent['ID']);
        }
    }

    public function InstallFiles(): bool
    {
        CopyDirFiles(
            __DIR__ . '/admin',
            $_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin',
            true,
            true
        );

        CopyDirFiles(
            __DIR__ . '/public',
            $_SERVER['DOCUMENT_ROOT'],
            true,
            true
        );

        return true;
    }

    public function UnInstallFiles(): bool
    {
        DeleteDirFiles(
            __DIR__ . '/admin',
            $_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin'
        );

        DeleteDirFiles(
            __DIR__ . '/public',
            $_SERVER['DOCUMENT_ROOT']
        );

        return true;
    }
}
