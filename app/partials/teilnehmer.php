<?php
if (!defined('GP_ROOT')) exit;
$anwesend = count(array_filter($angemeldet, static fn($a) => $a['eingecheckt']));
$offen = count(array_filter($angemeldet, static fn($a) => Events::anwesenheit($a) === 'offen'));
$bearbeiten = Auth::darf('events.write');
$check = Auth::darf('events.checkin') && $event['status'] !== 'abgesagt';
$sort = App::get('sort') === 'name' ? 'name' : 'zeit';
if ($sort === 'name') {
    usort($angemeldet, static fn($a, $b) => strcasecmp($a['nachname'] . $a['vorname'], $b['nachname'] . $b['vorname']));
}
?>
<section class="karte kursliste">
  <header class="karte__koerper stapel stapel--eng">
    <h2 aria-live="polite"><?= $anwesend ?> von <?= count($angemeldet) ?> da · <?= count($warteliste) ?> auf Warteliste</h2>
    <div class="kurszeile">
      <span class="klein gedimmt"><?= $offen ?> offen · <?= $event['buchungsweg'] === 'extern' ? 'Verfügbarkeit beim Anbieter' : $frei . ' Plätze frei' ?></span>
      <a class="btn" href="?id=<?= $id ?>&amp;sort=<?= $sort === 'name' ? 'zeit' : 'name' ?>">
        Nach <?= $sort === 'name' ? 'Anmeldung' : 'Name' ?> sortieren</a>
    </div>
    <div class="kurslinks">
    <?php if ($event['kursrolle'] === 'schnupperkurs' && $bearbeiten && Auth::darf('events.kontakt')): ?>
      <a class="btn" href="#folge">Folgetermine prüfen</a>
    <?php endif; ?>
    <?php if ($event['kursrolle'] === 'schnupperkurs' && Folgebericht::erlaubt()): ?>
      <a class="btn" href="<?= Util::attr(App::url('/app/auswertung.php?kurs=' . $id)) ?>">Folgebuchungen auswerten</a>
    <?php endif; ?>
    </div>
    <?php if (Events::finanzen() && $angemeldet): ?>
      <p class="klein">Als bezahlt markiert · <?= Util::h(Util::geld(Events::umsatz($id), Tenant::waehrung())) ?></p>
    <?php endif; ?>
    <?php if (!$angemeldet): ?><p>Noch keine Anmeldungen.</p><?php endif; ?>
  </header>
  <?php foreach ($angemeldet as $a):
      $reg = (int) $a['id'];
      $stand = Events::anwesenheit($a);
      $name = Customers::name($a);
      $ziele = ['da' => 'Einchecken', 'offen' => 'Auf offen setzen', 'fehlt' => 'Nicht erschienen']; ?>
    <article id="platz-<?= $reg ?>" tabindex="-1" class="kursplatz">
      <div class="kurszeile">
        <div>
          <?= person($name, Auth::darf('customers.view') ? ['url' => '/app/kunde.php?id=' . (int) $a['customer_id']] : []) ?>
          <div class="klein"><?= $stand === 'da' ? 'Anwesend · ' . Util::h(Util::uhrzeit($a['eingecheckt']))
              : ($stand === 'fehlt' ? 'Nicht erschienen' : 'Offen') ?></div>
        </div>
        <?php if ($check && $stand === 'offen'): ?>
          <form method="post" data-anwesenheit data-mehrfach="ja">
            <?= Auth::csrfFeld() ?>
            <input type="hidden" name="aktion" value="checkin">
            <input type="hidden" name="anmeldung_id" value="<?= $reg ?>">
            <input type="hidden" name="zustand" value="da">
            <button type="submit" class="btn btn--primaer">Einchecken</button>
          </form>
        <?php endif; ?>
      </div>
      <?php if ($bearbeiten): ?>
        <details>
          <summary><?= $stand === 'offen' ? 'Weitere Aktionen' : 'Korrigieren und verwalten' ?></summary>
          <div class="kurszeile">
            <?php if ($check) foreach ($ziele as $wert => $text):
                if ($wert === $stand || ($stand === 'offen' && $wert === 'da')) continue; ?>
              <form method="post" data-anwesenheit data-mehrfach="ja">
                <?= Auth::csrfFeld() ?>
                <input type="hidden" name="aktion" value="checkin">
                <input type="hidden" name="anmeldung_id" value="<?= $reg ?>">
                <input type="hidden" name="zustand" value="<?= $wert ?>">
                <button type="submit" class="btn"><?= $text ?></button>
              </form>
            <?php endforeach; ?>
            <?php if (Events::finanzen()): ?>
              <?php if ($a['bezahlt']): ?><?= pille('bezahlt', 'erfolg') ?>
              <?php elseif (Auth::darf('payments.write')): ?>
                <form method="post">
                  <?= Auth::csrfFeld() ?>
                  <input type="hidden" name="anmeldung_id" value="<?= $reg ?>">
                  <button class="btn" name="aktion" value="bezahlt">als bezahlt markieren</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <form class="mt-4" method="post" data-bestaetigen="Teilnehmer abmelden? Der Platz kann neu vergeben werden.">
            <?= Auth::csrfFeld() ?>
            <input type="hidden" name="anmeldung_id" value="<?= $reg ?>">
            <button class="btn btn--geist" name="aktion" value="abmelden">Abmelden</button>
          </form>
        </details>
      <?php endif; ?>
      <div role="status" class="klein"></div>
    </article>
  <?php endforeach; ?>
</section>
<script defer src="<?= Util::attr(App::asset('assets/js/event.js')) ?>"></script>
