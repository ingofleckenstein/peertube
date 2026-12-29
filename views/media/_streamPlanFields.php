<?php

use yii\helpers\Html;

$zones = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL);
$zoneOptions = array_combine($zones, $zones);
$dateId = Html::getInputId($model, 'scheduleDate');
$timeId = Html::getInputId($model, 'scheduleTime');
$zoneId = Html::getInputId($model, 'scheduleTimezone');
?>
<div class="pt-stream-plan-fields">
    <?= $form->field($model, 'scheduleDate')->input('date', ['id' => $dateId])->label('Datum') ?>
    <?= $form->field($model, 'scheduleTime')->input('time', ['id' => $timeId])->label('Uhrzeit') ?>
    <?= $form->field($model, 'scheduleTimezone')->dropDownList($zoneOptions, ['id' => $zoneId])->label('Zeitzone') ?>
    <p class="help-block">Die Planung betrifft nur den Community-Stream. PeerTube-Sichtbarkeit, Passwortschutz und bestehende Leserechte der Mediathek bleiben unverändert.</p>
</div>
