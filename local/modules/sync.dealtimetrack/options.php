<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;

global $APPLICATION, $USER;

$moduleId = 'sync.dealtimetrack';

if (!$USER->IsAdmin()) {
    return;
}

$request = Context::getCurrent()->getRequest();

if ($request->isPost() && check_bitrix_sessid()) {
    if ($request->getPost('Update') !== null || $request->getPost('Apply') !== null) {
        $rawGroupIds = trim((string)$request->getPost('manager_group_ids'));
        $groupIds = array_values(array_unique(array_filter(
            array_map('intval', preg_split('/[,\s]+/', $rawGroupIds) ?: [])
        )));

        Option::set($moduleId, 'manager_group_ids', implode(',', $groupIds));

        if ($request->getPost('Update') !== null) {
            LocalRedirect($APPLICATION->GetCurPage() . '?lang=' . LANGUAGE_ID . '&mid=' . urlencode($moduleId));
        }

        LocalRedirect($APPLICATION->GetCurPageParam());
    }
}

$managerGroupIds = Option::get($moduleId, 'manager_group_ids', '1');

$tabs = [
    [
        'DIV' => 'access',
        'TAB' => 'Доступ',
        'TITLE' => 'Доступ к отчету учета времени',
    ],
];

$tabControl = new CAdminTabControl('syncDealTimeTrackSettings', $tabs);
$tabControl->Begin();
?>

<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?mid=<?= urlencode($moduleId) ?>&lang=<?= LANGUAGE_ID ?>">
    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%" valign="top">ID групп руководителей:</td>
        <td width="60%">
            <input type="text" name="manager_group_ids" value="<?= htmlspecialcharsbx($managerGroupIds) ?>" size="40">
            <div style="margin-top: 6px; color: #666;">
                Укажите ID групп через запятую или пробел. Администраторы имеют доступ всегда.
                Если поле оставить пустым, отчет будет доступен только администраторам.
            </div>
        </td>
    </tr>
    <?php
    $tabControl->Buttons();
    ?>
    <input type="submit" name="Update" value="<?= GetMessage('MAIN_SAVE') ?>">
    <input type="submit" name="Apply" value="<?= GetMessage('MAIN_APPLY') ?>">
    <?= bitrix_sessid_post() ?>
</form>

<?php
$tabControl->End();
