<?php

// Volume, plugin settings and a user that can only see the entries of the first form.
use craft\elements\User;
use craft\fs\Local;
use craft\mail\transportadapters\Smtp;
use craft\models\Volume;
use wheelform\Plugin;

$craft = require __DIR__ . '/boot.php';

$check = function(bool $ok, string $what, $model = null) {
    if (!$ok) {
        fwrite(STDERR, "Could not save $what " . json_encode($model?->getErrors()) . "\n");
        exit(1);
    }
};

$fs = new Local(['name' => 'Uploads', 'handle' => 'uploads', 'path' => getcwd() . '/web/uploads', 'hasUrls' => true, 'url' => '/uploads']);
$check($craft->getFs()->saveFilesystem($fs), 'filesystem', $fs);

$volume = new Volume(['name' => 'Uploads', 'handle' => 'uploads', 'subpath' => 'forms']);
$volume->setFsHandle('uploads');
$check($craft->getVolumes()->saveVolume($volume), 'volume', $volume);

$check($craft->getPlugins()->savePluginSettings(Plugin::getInstance(), [
    'from_email' => 'noreply@example.com',
    'from_name' => 'Wheelform',
    'success_message' => 'Thanks',
    'volume_id' => $volume->id,
]), 'plugin settings');

$craft->getProjectConfig()->set('email', [
    'fromEmail' => 'site@example.com',
    'fromName' => 'Site',
    'transportType' => Smtp::class,
    'transportSettings' => ['host' => '$MAIL_HOST', 'port' => '$MAIL_PORT', 'useAuthentication' => false],
]);

$user = new User();
$user->username = 'limited';
$user->email = 'limited@example.com';
$user->active = true;
$user->newPassword = 'wheelform-test-1';
$check($craft->getElements()->saveElement($user), 'user', $user);
// The plugin only registers its permissions on web requests
yii\base\Event::on(craft\services\UserPermissions::class, craft\services\UserPermissions::EVENT_REGISTER_PERMISSIONS, function($event) {
    $event->permissions['Wheel Form'] = wheelform\services\permissions\WheelformPermissions::getAllPermissions();
});
$craft->getUserPermissions()->saveUserPermissions($user->id, [
    'accessCp', 'accessPlugin-wheelform', 'wheelform_edit_form_1', 'wheelform_view_entries_1',
]);

$craft->getProjectConfig()->saveModifiedConfigData();
