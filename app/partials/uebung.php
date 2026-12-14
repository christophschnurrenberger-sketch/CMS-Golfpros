<?php
if (!defined('GP_ROOT')) exit;
$aufgabe = Tenant::one('training_tasks', 'booking_id=:b AND customer_id=:k', ['b'=>$id,'k'=>$termin['customer_id']]);
$geteilt = !empty($aufgabe['freigabe_utc']);
?>
<section class="karte" id="uebung">
  <header class="karte__kopf"><h3>Übung für <?= Util::h(Customers::nameVonId((int) $termin['customer_id'])) ?></h3></header>
  <div class="karte__koerper">
    <?php if ($aufgabe): ?>
      <p class="klein gedimmt"><?= $geteilt ? 'Im Spielerbereich freigegeben' : 'Vorschau · bisher nur für das Team' ?></p>
      <h3><?= Util::h($aufgabe['titel']) ?></h3>
      <p><?= Util::h($aufgabe['ziel']) ?></p>
      <p><?= nl2br(Util::h((string) $aufgabe['anleitung'])) ?></p>
      <p class="klein"><?= (int) $aufgabe['dauer_min'] ?> Min · <?= Util::h((string) $aufgabe['wiederholungen']) ?></p>
      <?php if ($geteilt): ?>
        <h4>Ergebnisse</h4>
        <?php $ergebnisse = Trainingsaufgabe::ergebnisse($aufgabe); ?>
        <?php if (!$ergebnisse): ?><p class="gedimmt">Noch keine Rückmeldung.</p><?php endif; ?>
        <?php foreach ($ergebnisse as $text): ?><p><?= Util::h($text) ?></p><?php endforeach; ?>
      <?php else: ?>
        <form method="post" class="mb-4">
          <?= Auth::csrfFeld() ?><input type="hidden" name="aufgabe" value="<?= (int) $aufgabe['id'] ?>">
          <button class="btn btn--primaer" name="aktion" value="teilen">Im Spielerbereich freigeben</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (!$geteilt): $bibliothek = Tenant::all('exercises', '1=1', [], 'titel', spalten: 'id,titel'); ?>
      <?php if ($bibliothek): ?>
        <form method="post">
          <?= Auth::csrfFeld() ?>
          <div class="feld"><label class="feld__label" for="ziel">Trainingsziel</label>
            <input id="ziel" class="eingabe" name="ziel" required maxlength="250" placeholder="Z. B. Putts aus zwei Metern sicher lochen"
                   value="<?= Util::attr((string) ($aufgabe['ziel'] ?? '')) ?>"></div>
          <div class="feld"><label class="feld__label" for="bibliothek">Übung auswählen</label>
            <select id="bibliothek" name="uebung" required>
              <?php foreach ($bibliothek as $u): ?>
                <option value="<?= (int) $u['id'] ?>"<?= ($aufgabe['exercise_id'] ?? 0) == $u['id'] ? ' selected' : '' ?>><?= Util::h($u['titel']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <button class="btn" name="aktion" value="aufgabe">Vorschau speichern</button>
        </form>
      <?php else: ?>
        <a class="btn" href="<?= Util::attr(App::url('/app/training.php')) ?>">Übungsbibliothek öffnen</a>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
