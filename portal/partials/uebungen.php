<?php
if (!defined('GP_ROOT')) exit;
foreach ($aufgaben as $aufgabe): ?>
  <section class="karte mb-4" id="uebung-<?= (int) $aufgabe['id'] ?>">
    <div class="karte__koerper">
      <span class="klein gedimmt">Deine Übung · <?= (int) $aufgabe['dauer_min'] ?> Min</span>
      <h2><?= Util::h($aufgabe['titel']) ?></h2>
      <p><strong><?= Util::h($aufgabe['ziel']) ?></strong></p>
      <p><?= nl2br(Util::h((string) $aufgabe['anleitung'])) ?></p>
      <p><?= Util::h((string) $aufgabe['wiederholungen']) ?></p>
      <?php foreach (Trainingsaufgabe::ergebnisse($aufgabe) as $text): ?>
        <p class="klein"><?= Util::h($text) ?></p>
      <?php endforeach; ?>
      <form method="post" class="pt-ergebnis">
        <?= Auth::csrfFeld() ?>
        <input type="hidden" name="aufgabe" value="<?= (int) $aufgabe['id'] ?>">
        <input type="hidden" name="kennung" value="<?= Util::attr(Util::token()) ?>">
        <label>Treffer<input class="eingabe" name="treffer" type="number" min="0" max="9999" required inputmode="numeric"></label>
        <label>Versuche<input class="eingabe" name="versuche" type="number" min="1" max="9999" required inputmode="numeric"></label>
        <label>Meter<input class="eingabe" name="meter" type="text" required inputmode="decimal" maxlength="6"></label>
        <button class="btn btn--primaer" name="aktion" value="ergebnis">Ergebnis eintragen</button>
      </form>
    </div>
  </section>
<?php endforeach; ?>
