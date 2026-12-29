<?php
/**
 * Integration test on an application installed exclusively for tests.
 * Run with HUMHUB_TEST_ROOT=/path/to/humhub and HUMHUB_TEST_DISPOSABLE=1.
 * Requires module enabled and its migrations applied; creates test records.
 * No external PeerTube connection is used.
 */
$root = getenv('HUMHUB_TEST_ROOT');
if (getenv('HUMHUB_TEST_DISPOSABLE') !== '1' || !$root || !($root = realpath($root))) {
    fwrite(STDERR, "A disposable HumHub installation is required.\n");
    exit(2);
}
$protected = $root . '/protected';
$loader = require $protected . '/vendor/autoload.php';
$loader->addClassMap(['humhub\\services\\BootstrapService' => $protected . '/humhub/services/BootstrapService.php']);
require $protected . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@humhub', $protected . '/humhub');
$bootstrap = new humhub\services\BootstrapService();
$config = $bootstrap->getConfig('console');
$app = new humhub\components\console\Application($config);

use community\videolibrary\components\AccessPolicy;
use community\videolibrary\components\StreamPublication;
use community\videolibrary\models\Media;
use community\videolibrary\models\UploadForm;
use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerModuleState;
use humhub\modules\space\models\Space;
use humhub\modules\stream\models\ContentContainerStreamQuery;
use humhub\modules\dashboard\stream\DashboardStreamQuery;
use humhub\modules\user\stream\ProfileStreamQuery;
use humhub\modules\user\models\User;

$count = 0;
function check($condition, string $message): void
{
    global $count;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$count;
    echo "PASS: $message\n";
}
check($app->hasModule('peertube'), 'Module loaded');
check(isset($app->db->getTableSchema(Media::tableName())->columns['stream_scheduled_at']), 'Migration applied');
$admin = User::findOne(['username' => 'admin']);
check($admin && $admin->isSystemAdmin(), 'Disposable admin exists');
$app->user->setIdentity($admin);

foreach ([User::class, Space::class] as $containerClass) {
    ContentContainerModuleManager::setDefaultState($containerClass, 'peertube', ContentContainerModuleState::STATE_ENABLED);
}
$suffix = bin2hex(random_bytes(5));
$outsider = new User(['username' => 'test' . $suffix, 'email' => 'test' . $suffix . '@example.invalid', 'status' => User::STATUS_ENABLED]);
check($outsider->save(), 'Ordinary account created: ' . json_encode($outsider->errors));
$space = new Space(['name' => 'Schedule test ' . $suffix, 'visibility' => Space::VISIBILITY_NONE, 'join_policy' => Space::JOIN_POLICY_NONE]);
check($space->save(), 'Private space created: ' . json_encode($space->errors));
check(AccessPolicy::canUpload($admin, $admin) && AccessPolicy::canUpload($space, $admin), 'Admin allowed in profile and space');
check(!AccessPolicy::canUpload($outsider, $outsider), 'Ordinary account has no upload permission');

$now = time();
$date = new DateTimeImmutable('@' . ($now + 7200));
$form = new UploadForm();
$form->title = 'Planned test upload';
$form->consentConfirmed = true;
$form->scheduleEnabled = true;
$form->scheduleDate = $date->format('Y-m-d');
$form->scheduleTime = $date->format('H:i');
$form->scheduleTimezone = 'UTC';
$fields = ['title', 'description', 'topics', 'folderId', 'thumbnailTimestamp', 'consentConfirmed', 'contentWarnings', 'publishToStream', 'uploadToken', 'scheduleEnabled', 'scheduleDate', 'scheduleTime', 'scheduleTimezone'];
check($form->validate($fields), 'Real Yii upload form accepts valid schedule: ' . json_encode($form->errors));
$form->publishToStream = false;
check(!$form->validate($fields), 'Real Yii upload form rejects contradictory stream choice');
$form->publishToStream = true;
$form->scheduleDate = '2020-01-01';
check(!$form->validate($fields), 'Real Yii upload form rejects a past schedule');

function fixture($container, User $owner, bool $publish, ?int $schedule, string $suffix): Media
{
    $media = new Media($container, [
        'space_id' => $container instanceof Space ? $container->id : null,
        'user_id' => $owner->id,
        'peertube_id' => random_int(100000000, 999999999),
        'peertube_uuid' => bin2hex(random_bytes(16)),
        'title' => 'Schedule test ' . $suffix,
        'description' => 'isolated integration fixture',
        'content_warnings' => '[]',
        'password_encrypted' => 'opaque-test-password',
        'media_type' => 'video',
        'sync_status' => 'synced',
        'created_at' => date('Y-m-d H:i:s', time() - 600),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $media->setInitialStreamPlan($publish, $schedule, $schedule !== null ? 'UTC' : null);
    $media->content->created_by = $owner->id;
    $media->content->updated_by = $owner->id;
    check($media->save(), 'Media saved through real ActiveRecord: ' . json_encode($media->errors));
    return Media::findOne($media->id);
}

function streamContains(Media $media, User $viewer, bool $dashboard = false): bool
{
    $previous = Yii::$app->user->getIdentity();
    Yii::$app->user->setIdentity($viewer);
    try {
        $container = $media->content->container;
        $q = $dashboard ? new DashboardStreamQuery(['user' => $viewer])
            : ($container instanceof User ? new ProfileStreamQuery(['container' => $container, 'user' => $viewer])
                : new ContentContainerStreamQuery(['container' => $container, 'user' => $viewer]));
        foreach ($q->all() as $item) {
            if ((int) $item->id === (int) $media->content->id) {
                return true;
            }
        }
        return false;
    } finally {
        Yii::$app->user->setIdentity($previous);
    }
}
function snapshot(Media $media, User $viewer): array
{
    $media = Media::findOne($media->id);
    return [$media->content->visibility, $media->folder_id, $media->password_encrypted, $media->peertube_uuid,
        $media->user_id, $media->canBeViewedBy($viewer), $media->content->state];
}

$planned = fixture($admin, $admin, true, $now + 3600, $suffix);
$immediate = fixture($admin, $admin, true, null, $suffix);
$library = fixture($space, $admin, false, null, $suffix);
$privateBefore = snapshot($library, $outsider);
$plannedBefore = snapshot($planned, $outsider);
check(!streamContains($planned, $admin) && streamContains($immediate, $admin), 'Actual profile stream excludes future plan and includes immediate media');
check(!streamContains($library, $admin), 'Actual space stream excludes library-only media');
check(!streamContains($planned, $admin, true) && streamContains($immediate, $admin, true), 'Actual dashboard stream excludes future plan and includes immediate media');
check($planned->content->visibility === $immediate->content->visibility, 'Initial schedule preserves ordinary upload audience');
$planned->content->pin();
check(!streamContains(Media::findOne($planned->id), $admin), 'Pinned future media excluded even by native pinned filter');
$planned->content->unpin();
$planned->content->updateAttributes(['created_at' => date('Y-m-d H:i:s', $now - 3600)]);
$uploadedAt = $planned->created_at;
$oldContentId = $planned->content->id;
$planned->title .= ' edited';
check($planned->save() && !streamContains(Media::findOne($planned->id), $admin), 'Metadata save does not release scheduled media');
StreamPublication::change($library, $now + 1800, 'UTC', false);
check(snapshot($library, $outsider) === $privateBefore && !streamContains(Media::findOne($library->id), $admin), 'Planning existing media preserves private space access');
StreamPublication::change(Media::findOne($library->id), $now + 2400, 'UTC', false);
check((int) Media::findOne($library->id)->stream_scheduled_at === $now + 2400, 'Reschedule persisted');
StreamPublication::change(Media::findOne($library->id), null, null, false);
check(Media::findOne($library->id)->stream_scheduled_at === null && !streamContains(Media::findOne($library->id), $admin), 'Cancel persisted without stream publication');
StreamPublication::change(Media::findOne($library->id), null, null, true);
$libReleased = Media::findOne($library->id);
check(streamContains($libReleased,$admin) && snapshot($library,$outsider) === $privateBefore
    && !streamContains($libReleased,$outsider), 'Immediate release retains private space permissions');

$denied = fixture($outsider, $outsider, true, $now - 60, $suffix);
$planned->updateAttributes(['stream_scheduled_at' => $now - 60]);
$app->settings->set('cronLastHourlyRun', time());
$app->settings->set('cronLastDailyRun', time() + 86400);
$app->user->setIdentity(null); // background task has no authenticated identity
check($app->runAction('cron/run') === 0, 'Real HumHub cron completed');
$app->user->setIdentity($admin);
$released = Media::findOne($planned->id);
check($released->stream_scheduled_at === null && streamContains($released, $admin), 'Real cron publishes due profile content');
check($released->content->created_at >= $immediate->content->created_at
    && $released->created_at === $uploadedAt && (int) $released->content->id === (int) $oldContentId,
    'Released content sorts at publication time without losing uploaded date or content identity');
check(snapshot($released, $outsider) === $plannedBefore, 'Cron leaves audience, access, password, owner and remote ID untouched');
check(!Media::findOne($denied->id)->publish_to_stream && Media::findOne($denied->id)->stream_scheduled_at !== null, 'Real cron blocks owner without permission');
$sort = $released->content->stream_sort_date;
$app->user->setIdentity(null);
check($app->runAction('cron/run') === 0, 'Repeated cron completed');
$app->user->setIdentity($admin);
check(Media::findOne($released->id)->content->stream_sort_date === $sort, 'Repeated cron does not republish');
$race = fixture($admin, $admin, true, time() - 60, $suffix);
$lock = StreamPublication::mutexId((int) $race->id);
check($app->mutex->acquire($lock), 'Test worker holds shared media mutex');
function parallelCron(string $protected): void
{
    $php = getenv('HUMHUB_TEST_PHP') ?: PHP_BINARY;
    $processes = [];
    foreach ([0, 1] as $i) {
        $p = proc_open([$php, $protected . '/yii', 'cron/run'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $protected);
        if (!is_resource($p)) {
            throw new RuntimeException('Cannot start cron process.');
        }
        fclose($pipes[0]);
        $processes[] = [$p, $pipes];
    }
    foreach ($processes as [$p, $pipes]) {
        $message = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($p) === 0, 'Independent cron process successful: ' . trim($message));
    }
}
try {
    parallelCron($protected);
    check(Media::findOne($race->id)->stream_scheduled_at !== null, 'Parallel cron cannot bypass held media mutex');
} finally {
    $app->mutex->release($lock);
}
parallelCron($protected);
$raceReleased = Media::findOne($race->id);
check($raceReleased->stream_scheduled_at === null && streamContains($raceReleased, $admin), 'Parallel cron catches up exactly one existing post after mutex release');
check((int) $raceReleased->content->id === (int) $race->content->id, 'Parallel release preserves the existing content record');
echo "$count real HumHub integration checks passed\n";
