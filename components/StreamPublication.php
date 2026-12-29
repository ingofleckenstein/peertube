<?php

namespace community\videolibrary\components;

use community\videolibrary\models\Media;
use Yii;
use yii\db\Query;

/** Local stream membership only. Never calls PeerTube or changes visibility. */
class StreamPublication
{
    public static function mutexId(int $mediaId): string
    {
        return 'peertube-stream-' . $mediaId;
    }

    // Called with the per-media mutex held, also used by metadata editing.
    public static function change(Media $media, ?int $timestamp, ?string $timezone, bool $publish): void
    {
        $content = $media->content;
        if (!$content || $content->isNewRecord
            || (($publish || $timestamp !== null) && (!$content->getStateService()->isPublished()
                || $content->isArchived() || $content->hidden))) {
            throw new \RuntimeException('Dieser Beitrag kann nicht im Stream veröffentlicht werden.');
        }
        if ($timestamp !== null && ($publish || $timezone === null)) {
            throw new \InvalidArgumentException('Ungültiger Stream-Plan.');
        }
        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Limit the writes to stream metadata. No Content visibility,
            // password, owner, folder, permissions or publication state.
            $attributes = [
                'publish_to_stream' => $publish ? 1 : 0,
                'stream_scheduled_at' => $timestamp,
                'stream_schedule_timezone' => $timestamp === null ? null : $timezone,
            ];
            $media->updateAttributes($attributes);
            $streamAttributes = ['stream_channel' => $publish ? 'default' : null];
            if ($publish && !$content->stream_channel) {
                // HumHub supports sorting by creation OR update time. Retain the
                // original upload time in Media.created_at; date the existing
                // stream post at its actual release, as native scheduled posts do.
                $releasedAt = date('Y-m-d H:i:s');
                $streamAttributes['created_at'] = $releasedAt;
                $streamAttributes['stream_sort_date'] = $releasedAt;
            }
            $content->updateAttributes($streamAttributes);
            $transaction->commit();
        } catch (\Throwable $exception) {
            $transaction->rollBack();
            throw $exception;
        }
    }

    public static function publishDue(): void
    {
        $schema = Yii::$app->db->getTableSchema(Media::tableName());
        if (!$schema || !isset($schema->columns['stream_scheduled_at'])) {
            return;
        }
        $now = time();
        $due = (new Query())->select('id')->from(Media::tableName())
            ->where(['<=', 'stream_scheduled_at', $now])->orderBy(['stream_scheduled_at' => SORT_ASC]);
        foreach ($due->each(100) as $row) {
            $id = (int) $row['id'];
            $mutex = self::mutexId($id);
            if (!Yii::$app->mutex->acquire($mutex)) {
                continue;
            }
            try {
                $media = Media::findOne($id);
                if (!$media || $media->stream_scheduled_at === null || (int) $media->stream_scheduled_at > time()
                    || !$media->content || !$media->content->getStateService()->isPublished()
                    || $media->content->isArchived() || $media->content->hidden
                    || !$media->user || !AccessPolicy::canUpload($media->content->container, $media->user)) {
                    continue;
                }
                self::change($media, null, null, true);
            } catch (\Throwable $exception) {
                Yii::error($exception, 'peertube');
            } finally {
                Yii::$app->mutex->release($mutex);
            }
        }
    }
}
