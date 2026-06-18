<?php

use Bitrix\Main\Loader;

$classes = [
    'lib/Install/HlBlockInstaller.php',
    'lib/Install/UserFieldInstaller.php',
    'lib/Repository/TimeTrackingRepository.php',
    'lib/Service/DealTimeService.php',
    'lib/Security/Access.php',
    'lib/EventHandlers/CrmHandlers.php',
    'lib/EventHandlers/CrmTabHandlers.php',
];

foreach ($classes as $classFile) {
    $path = __DIR__ . '/' . $classFile;
    if (file_exists($path)) {
        require_once $path;
    }
}

Loader::registerAutoLoadClasses('sync.dealtimetrack', [
    'Sync\\DealTimeTrack\\EventHandlers\\CrmHandlers' => 'lib/EventHandlers/CrmHandlers.php',
    'Sync\\DealTimeTrack\\EventHandlers\\CrmTabHandlers' => 'lib/EventHandlers/CrmTabHandlers.php',
    'Sync\\DealTimeTrack\\Service\\DealTimeService' => 'lib/Service/DealTimeService.php',
    'Sync\\DealTimeTrack\\Repository\\TimeTrackingRepository' => 'lib/Repository/TimeTrackingRepository.php',
    'Sync\\DealTimeTrack\\Security\\Access' => 'lib/Security/Access.php',
    'Sync\\DealTimeTrack\\Install\\HlBlockInstaller' => 'lib/Install/HlBlockInstaller.php',
    'Sync\\DealTimeTrack\\Install\\UserFieldInstaller' => 'lib/Install/UserFieldInstaller.php',
]);
