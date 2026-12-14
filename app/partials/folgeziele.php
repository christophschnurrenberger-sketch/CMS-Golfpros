<?php
if (!defined('GP_ROOT')) exit;
$zugeordnet = Events::ziele($event, true);
$optionen = Tenant::all('events', "kursrolle = 'platzreife' AND status = 'veroeffentlicht'
    AND start > :jetzt AND start >= :ende AND id != :id",
    ['jetzt' => Events::jetzt(), 'ende' => $event['ende'], 'id' => $id], 'start, id');
?>
<div class="feld">
  <label class="feld__label" for="rolle">Kursrolle</label>
  <select name="kursrolle" id="rolle">
    <?php foreach (Events::ROLLEN as $wert => $text): ?>
      <option value="<?= $wert ?>"<?= $wert === $event['kursrolle'] ? ' selected' : '' ?>><?= $text ?></option>
    <?php endforeach; ?>
  </select>
</div>
<details class="mb-4" <?= $event['kursrolle'] === 'schnupperkurs' ? 'open' : '' ?>>
  <summary>Was kommt danach?</summary>
  <p class="klein">Für Schnupperkurse die Reihenfolge eintragen. 1 erscheint zuerst, leer entfernt die Zuordnung.</p>
  <?php if (!$optionen && !$zugeordnet): ?>
    <p class="klein gedimmt">Noch keinen späteren Platzreifekurs veröffentlicht.</p>
  <?php endif; ?>
  <?php foreach ($zugeordnet + array_column($optionen, null, 'id') as $zielId => $ziel):
      $rang = array_search($zielId, array_keys($zugeordnet), true); ?>
    <label class="feld">
      <strong><?= $ziel ? Util::h($ziel['titel']) : 'Zuordnung #' . (int) $zielId . ' prüfen' ?></strong>
      <?php if ($ziel): ?>
        <span class="klein"><?= Util::h(Events::details($ziel)) ?> · <?= $ziel['buchungsweg'] === 'extern' ? 'extern · Verfügbarkeit beim Anbieter' : Events::freiePlaetze($ziel) . ' frei' ?>
          <?= $ziel['buchungsweg'] === 'intern' ? ' · keine Gastbuchung' : '' ?></span>
      <?php endif; ?>
      Priorität
      <input class="eingabe" type="number" min="1" name="folge[<?= (int) $zielId ?>]" value="<?= $rang === false ? '' : $rang + 1 ?>">
    </label>
  <?php endforeach; ?>
</details>
<div class="feld">
  <label class="feld__label" for="weg">Buchungsweg</label>
  <select name="buchungsweg" id="weg">
    <option value="intern">Bisheriger Weg</option>
    <option value="vorort" <?= $event['buchungsweg'] === 'vorort' ? 'selected' : '' ?>>Website · vor Ort zahlen oder kostenfrei</option>
    <?php if (Auth::darf('website.write') || $event['buchungsweg'] === 'extern'): ?>
      <option value="extern" <?= $event['buchungsweg'] === 'extern' ? 'selected' : '' ?>>Platzreife · externe Buchung</option>
    <?php endif; ?>
  </select>
</div>
<?php if (Auth::darf('website.write')): ?>
  <label class="feld">Geprüftes externes Ziel
    <input class="eingabe" type="url" name="extern_url" value="<?= Util::attr($event['extern_url']) ?>" maxlength="300">
    <span class="klein">Öffentliche HTTPS-Startseite oder z. B. /platzreife, ohne persönliche Kennungen oder Parameter.</span>
  </label>
<?php endif; ?>
<div class="feld">
  <label class="feld__label" for="storno">Stornobedingung für die Website</label>
  <textarea class="eingabe" name="storno" id="storno" maxlength="500"><?= Util::h($event['storno']) ?></textarea>
</div>
