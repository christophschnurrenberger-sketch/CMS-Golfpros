<?php
if (!defined('GP_ROOT')) exit;
$teile = Kursreihe::teile($id);
if (!$teile && (!$bearbeiten || $angemeldet || $warteliste || $event['start'] <= Events::jetzt())) return;
?>
<section class="karte" id="kursreihe">
  <header class="karte__kopf"><h3>Platzreife · Pflichttermine</h3></header>
  <div class="karte__koerper">
    <p>1. <?= Util::h(Util::datumZeit($event['start']) . ' · ' . Events::ort($event)) ?> · Anwesenheit oben</p>
    <?php if (!$teile): ?>
      <details>
        <summary>Auf vier Kurstage erweitern</summary>
        <p>Uhrzeit, Trainer und Treffpunkt gelten für alle vier Termine. Der Kurspreis gilt für die gesamte Reihe.</p>
        <form method="post">
          <?= Auth::csrfFeld() ?>
          <?php foreach ([2,3,4] as $nr): ?>
            <label class="feld">Termin <?= $nr ?><input class="eingabe" type="date" name="tag<?= $nr ?>" required></label>
          <?php endforeach; ?>
          <button class="btn btn--primaer" name="aktion" value="reihe">Alle vier Termine prüfen und speichern</button>
        </form>
      </details>
    <?php else: foreach ($teile as $teil):
        $sid = (int) $teil['id'];
        $staende = array_column(Tenant::all('event_attendance','session_id=:s',['s'=>$sid]),'stand','registration_id'); ?>
      <details class="mt-4">
        <summary><?= (int) $teil['nummer'] ?>. <?= Util::h(Util::datumLang($teil['start'])) ?> · <?= Util::uhrzeit($teil['start']) ?> Uhr</summary>
        <?php foreach ($angemeldet as $a): $stand = $staende[$a['id']] ?? 'offen'; ?>
          <form method="post" class="kurszeile mt-3">
            <?= Auth::csrfFeld() ?><input type="hidden" name="teil" value="<?= $sid ?>">
            <input type="hidden" name="teilnahme" value="<?= (int) $a['id'] ?>">
            <label><?= Util::h(Customers::name($a)) ?>
              <select name="stand" <?= $check ? '' : 'disabled' ?>>
                <?php foreach (['offen'=>'Offen','da'=>'Anwesend','fehlt'=>'Fehlt'] as $wert=>$name): ?>
                  <option value="<?= $wert ?>" <?= $stand === $wert ? 'selected' : '' ?>><?= $name ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <?php if ($check): ?><button class="btn" name="aktion" value="teilnahme">Speichern</button><?php endif; ?>
          </form>
        <?php endforeach; ?>
        <?php if ($bearbeiten && !$staende && $teil['start'] > Events::jetzt()): ?>
          <form class="mt-4" method="post">
            <?= Auth::csrfFeld() ?><input type="hidden" name="teil" value="<?= $sid ?>">
            <label>Neuer Tag <input class="eingabe" type="date" name="tag" required></label>
            <p class="klein">Bitte informiere die Teilnehmer selbst über die Änderung.</p>
            <button class="btn" name="aktion" value="verschieben">Nur diesen Termin verschieben</button>
          </form>
        <?php endif; ?>
      </details>
    <?php endforeach; endif; ?>
  </div>
</section>
