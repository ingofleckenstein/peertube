<?php
// Isolated tests for the actual parser and local stream service. No PeerTube
// client is installed in this test: any remote invocation would fail.
namespace yii\base { class Model { public function init(): void {} } }
namespace yii\db {
    class Query {
        public function select($x) { return $this; }
        public function from($x) { return $this; }
        public function where($x) { return $this; }
        public function orderBy($x) { return $this; }
        public function each($x) { foreach (\community\videolibrary\models\Media::$items as $id => $m) yield ['id' => $id]; }
    }
}
namespace community\videolibrary\components {
    class AccessPolicy {
        public static function canUpload($container, $user): bool { return $user->allowed; }
    }
}
namespace community\videolibrary\models {
    class Media {
        public static $items = [];
        public $publish_to_stream = 0;
        public $stream_scheduled_at;
        public $stream_schedule_timezone = 'Europe/Berlin';
        public $password_encrypted = 'unchanged';
        public $user;
        public $content;
        public function __construct($at, $allowed = true) {
            $this->stream_scheduled_at = $at;
            $this->user = (object) ['allowed' => $allowed];
            $this->content = new \FakeContent();
        }
        public static function tableName() { return 'media'; }
        public static function findOne($id) { return self::$items[$id] ?? null; }
        public function updateAttributes($attributes) {
            if (array_diff(array_keys($attributes), ['publish_to_stream', 'stream_scheduled_at', 'stream_schedule_timezone'])) throw new \RuntimeException('Unexpected media write');
            foreach ($attributes as $k => $v) $this->$k = $v;
        }
    }
}
namespace {
    use community\videolibrary\models\StreamPlanForm;
    use community\videolibrary\models\Media;
    use community\videolibrary\components\StreamPublication;

    class FakeContent {
        public $isNewRecord = false;
        public $hidden = false;
        public $published = true;
        public $archived = false;
        public $visibility = 0;
        public $stream_channel;
        public $stream_sort_date;
        public $created_at;
        public $container;
        public function getStateService() { return $this; }
        public function isPublished() { return $this->published; }
        public function isArchived() { return $this->archived; }
        public function updateAttributes($attributes) {
            if (array_diff(array_keys($attributes), ['stream_channel', 'stream_sort_date', 'created_at'])) throw new \RuntimeException('Unexpected content write');
            foreach ($attributes as $k => $v) $this->$k = $v;
        }
    }
    class Yii {
        public static $app;
        public static function error($e, $category) { throw $e; }
    }
    Yii::$app = (object) [
        'db' => new class {
            public function getTableSchema($name) { return (object) ['columns' => ['stream_scheduled_at' => true]]; }
            public function beginTransaction() { return new class { public function commit() {} public function rollBack() {} }; }
        },
        'mutex' => new class {
            public function acquire($id) { return true; }
            public function release($id) {}
        },
    ];
    require dirname(__DIR__) . '/models/StreamPlanForm.php';
    require dirname(__DIR__) . '/components/StreamPublication.php';
    $count = 0;
    function check($condition, $message) {
        global $count;
        if (!$condition) throw new \RuntimeException($message);
        $count++;
    }
    $now = strtotime('2026-01-01T00:00:00Z');
    check(StreamPlanForm::parseTimestamp('2026-07-01', '18:00', 'Europe/Berlin', $now) === strtotime('2026-07-01T16:00:00Z'), 'Summer timezone');
    check(StreamPlanForm::parseTimestamp('2026-12-01', '18:00', 'Europe/Berlin', $now) === strtotime('2026-12-01T17:00:00Z'), 'Winter timezone');
    check(StreamPlanForm::parseTimestamp('2026-12-01', '18:00', 'UTC', $now) === strtotime('2026-12-01T18:00:00Z'), 'UTC');
    foreach ([
        ['2026-03-29', '02:30', 'Europe/Berlin'],
        ['2026-10-25', '02:30', 'Europe/Berlin'],
        ['2026-02-30', '18:00', 'Europe/Berlin'],
        ['2025-12-01', '18:00', 'Europe/Berlin'],
        ['2026-12-01', '24:00', 'Europe/Berlin'],
        ['2026-12-01', '18:00', 'invalid'],
        [[], '18:00', 'UTC'],
    ] as $invalid) {
        $rejected = false;
        try { StreamPlanForm::parseTimestamp(...array_merge($invalid, [$now])); } catch (\InvalidArgumentException $e) { $rejected = true; }
        check($rejected, 'Invalid or ambiguous timestamp rejected');
    }

    $now = time();
    $future = new Media($now + 600);
    $due = new Media($now - 60);
    $denied = new Media($now - 60, false);
    $deleted = new Media($now - 60); $deleted->content->published = false;
    $archived = new Media($now - 60); $archived->content->archived = true;
    $hidden = new Media($now - 60); $hidden->content->hidden = true;
    $publicAudience = new Media($now - 60); $publicAudience->content->visibility = 1;
    Media::$items = [$future, $due, $denied, $deleted, $archived, $hidden, $publicAudience];
    StreamPublication::publishDue();
    check($future->content->stream_channel === null, 'Future not in stream');
    check($due->publish_to_stream === 1 && $due->content->stream_channel === 'default' && $due->stream_scheduled_at === null, 'Overdue release, including after downtime');
    check($due->content->visibility === 0 && $publicAudience->content->visibility === 1, 'Both audiences unchanged');
    check($due->password_encrypted === 'unchanged', 'Remote password unchanged');
    foreach ([$denied, $deleted, $archived, $hidden] as $blocked) check($blocked->content->stream_channel === null, 'Blocked content not published');
    $sortDate = $due->content->stream_sort_date;
    StreamPublication::publishDue();
    check($sortDate === $due->content->stream_sort_date, 'Repeated cron does not republish');
    StreamPublication::change($due, $now + 900, 'UTC', false);
    check($due->content->stream_channel === null && $due->stream_scheduled_at === $now + 900, 'Reschedule');
    StreamPublication::change($due, null, null, false);
    StreamPublication::publishDue();
    check($due->stream_scheduled_at === null && $due->content->stream_channel === null, 'Cancel persists');
    StreamPublication::change($due, null, null, true);
    check($due->content->stream_channel === 'default' && $due->content->visibility === 0, 'Immediate release preserves private access');
    echo "$count stream scheduling checks passed\n";
}
