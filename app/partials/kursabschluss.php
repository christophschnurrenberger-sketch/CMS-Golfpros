<?php
if (!defined('GP_ROOT')) exit;
$abschluss = Kurskontakt::uebersicht($event);
?>
<section id="folge" class="karte kursliste">
  <header class="karte__koerper">
    <h2>Folgetermine prüfen</h2>
    <p><?= $abschluss['da'] ?> anwesend · <?= $abschluss['wuensche'] ?> Terminwünsche inkl. Rücknahmen ·
      <?= $abschluss['erlaubt'] ?> kontaktierbar</p>
    <p class="klein gedimmt">Nur lokale Vorschau. Kein Versand. Die Verfügbarkeit wird bei der Buchung neu geprüft.</p>
  </header>
  <?php foreach ($abschluss['faelle'] as $nummer => $fall): ?>
    <div class="kursplatz">
      <strong><?= Util::h($fall['name']) ?></strong>
      <?php if ($fall['grund'] !== ''): ?>
        <p class="klein"><?= Util::h($fall['grund']) ?></p>
      <?php else:
          $vorschau = Kurskontakt::vorschau($fall['ziele']);
          ?>
        <details>
          <summary>Vorschau<?= $fall['entwurf'] === $vorschau ? ' · lokal gespeichert' : '' ?></summary>
          <p>Testempfänger · vorschau@example.invalid</p>
          <p class="klein mb-3"><?= nl2br(Util::h($vorschau)) ?></p>
          <form method="post">
            <?= Auth::csrfFeld() ?>
            <input type="hidden" name="anmeldung_id" value="<?= $nummer ?>">
            <button class="btn" name="aktion" value="entwurf">Testentwurf speichern</button>
          </form>
        </details>
      <?php endif; ?>
      <?php if (!empty($fall['wunsch']['erteilt'])): ?>
        <form method="post" data-bestaetigen="Mitgeteilte Rücknahme des Kontaktwunsches dokumentieren?">
          <?= Auth::csrfFeld() ?>
          <input type="hidden" name="anmeldung_id" value="<?= $nummer ?>">
          <button class="btn btn--geist" name="aktion" value="widerruf">Rücknahme erfassen</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
