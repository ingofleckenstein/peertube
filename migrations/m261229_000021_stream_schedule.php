<?php

use yii\db\Migration;

class m261229_000021_stream_schedule extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%peertube_media}}', 'stream_scheduled_at', $this->bigInteger()->null());
        $this->addColumn('{{%peertube_media}}', 'stream_schedule_timezone', $this->string(64)->null());
        $this->createIndex('idx-peertube-media-stream-scheduled', '{{%peertube_media}}', 'stream_scheduled_at');
    }

    public function safeDown()
    {
        $this->dropIndex('idx-peertube-media-stream-scheduled', '{{%peertube_media}}');
        $this->dropColumn('{{%peertube_media}}', 'stream_schedule_timezone');
        $this->dropColumn('{{%peertube_media}}', 'stream_scheduled_at');
    }
}
