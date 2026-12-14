<?php
if (!defined('GP_ROOT')) exit;
/** Gemeinsame Zuordnung für neue und bestehende Events. Alte inaktive Werte beim Bearbeiten erhalten. */
$orte = Tenant::all('locations', 'aktiv=1', [], 'name');
$team = Terminplan::team([]);
$ortId = (int) ($event['location_id'] ?? (count($orte) === 1 ? $orte[0]['id'] : 0));
$proId = (int) ($event['trainer_id'] ?? (isset($team[Auth::id()]) ? Auth::id() : 0));
?>
<div class="feld-reihe feld-reihe--2">
  <div class="feld"><label class="feld__label" for="ev-ort">Standort</label>
    <select id="ev-ort" name="location_id">
      <option value="0">Kein fester Standort</option>
      <?php if ($ortId && !in_array($ortId, array_column($orte, 'id'))): ?>
        <option value="<?= $ortId ?>" selected>Bisheriger Standort (inaktiv)</option>
      <?php endif; ?>
      <?php foreach ($orte as $o): ?>
        <option value="<?= (int) $o['id'] ?>"<?= $ortId == $o['id'] ? ' selected' : '' ?>><?= Util::h($o['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="feld"><label class="feld__label" for="ev-pro">Trainer</label>
    <select id="ev-pro" name="trainer_id">
      <option value="0">Noch offen</option>
      <?php if ($proId && !isset($team[$proId])): ?>
        <option value="<?= $proId ?>" selected>Bisherige Zuordnung (inaktiv)</option>
      <?php endif; ?>
      <?php foreach ($team as $uid => $person): ?>
        <option value="<?= $uid ?>"<?= $proId === $uid ? ' selected' : '' ?>><?= Util::h($person['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
</div>
