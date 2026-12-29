<?php

namespace community\videolibrary\models;

use DateTimeImmutable;
use DateTimeZone;
use yii\base\Model;

class StreamPlanForm extends Model
{
    public $scheduleEnabled = false;
    public $scheduleDate;
    public $scheduleTime;
    public $scheduleTimezone = 'UTC';

    public function init(): void
    {
        parent::init();
        $zone = date_default_timezone_get();
        if (in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true) && $this->scheduleTimezone === 'UTC') {
            $this->scheduleTimezone = $zone;
        }
    }

    public function rules(): array
    {
        return [
            ['scheduleEnabled', 'boolean'],
            [['scheduleDate', 'scheduleTime', 'scheduleTimezone'], 'string'],
            ['scheduleDate', 'validateSchedule', 'skipOnEmpty' => false],
        ];
    }

    public function validateSchedule($attribute): void
    {
        if (!$this->scheduleEnabled) {
            return;
        }
        try {
            $this->scheduledTimestamp();
        } catch (\InvalidArgumentException $exception) {
            $this->addError($attribute, $exception->getMessage());
        }
    }

    public function scheduledTimestamp(): ?int
    {
        return $this->scheduleEnabled
            ? self::parseTimestamp($this->scheduleDate, $this->scheduleTime, $this->scheduleTimezone, time())
            : null;
    }

    public static function parseTimestamp($date, $time, $timezone, int $now): int
    {
        if (!is_string($date) || !is_string($time) || !is_string($timezone)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || !preg_match('/^\d{2}:\d{2}$/D', $time)
            || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)) {
            throw new \InvalidArgumentException('Bitte Datum, Uhrzeit und eine gültige Zeitzone auswählen.');
        }
        $zone = new DateTimeZone($timezone);
        $local = $date . ' ' . $time;
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone('UTC'));
        if (!$wall || $wall->format('Y-m-d H:i') !== $local) {
            throw new \InvalidArgumentException('Datum oder Uhrzeit ist ungültig.');
        }
        // Resolve local wall time against all nearby UTC offsets. DST gaps
        // and repeated hours are deliberately rejected rather than guessed.
        $wallTimestamp = $wall->getTimestamp();
        $matches = [];
        foreach ($zone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800) as $transition) {
            $candidate = $wallTimestamp - $transition['offset'];
            if ((new DateTimeImmutable('@' . $candidate))->setTimezone($zone)->format('Y-m-d H:i') === $local) {
                $matches[$candidate] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new \InvalidArgumentException('Diese Uhrzeit ist wegen der Zeitumstellung nicht eindeutig oder existiert nicht. Bitte eine andere Uhrzeit wählen.');
        }
        $timestamp = reset($matches);
        if ($timestamp <= $now) {
            throw new \InvalidArgumentException('Der Veröffentlichungstermin muss in der Zukunft liegen.');
        }
        return $timestamp;
    }

    public static function fromMedia(Media $media): self
    {
        $model = new self();
        if ($media->hasAttribute('stream_scheduled_at') && $media->stream_scheduled_at !== null) {
            $model->scheduleEnabled = true;
            $model->scheduleTimezone = $media->stream_schedule_timezone;
            $local = (new DateTimeImmutable('@' . $media->stream_scheduled_at))->setTimezone(new DateTimeZone($model->scheduleTimezone));
            $model->scheduleDate = $local->format('Y-m-d');
            $model->scheduleTime = $local->format('H:i');
        }
        return $model;
    }
}
