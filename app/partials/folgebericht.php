<?php
if (!defined('GP_ROOT')) exit;
Auth::fordern('analytics.view');
Auth::fordern('modul.events');
Auth::fordern('events.view');
$id = App::getInt('kurs');
$kurs = Tenant::find('events', $id);
try {
    if (App::istPost()) {
        Auth::csrfFordern();
        Auth::fordern('events.write');
        Folgebericht::zuordnen($id, App::postInt('anmeldung'));
        App::melden('Teilnahme zugeordnet.');
        App::weiter('/app/auswertung.php?kurs=' . $id);
    }
    $bericht = Folgebericht::berechnen($id);
} catch (DomainException $e) {
    App::melden($e->getMessage(), 'fehler');
    App::weiter('/app/events.php');
}
$titel = 'Platzreife nach dem Schnupperkurs';
$unter = $kurs['titel'];
$brotkrumen = [['Events', '/app/events.php'], [$kurs['titel'], '/app/event.php?id=' . $id], ['Auswertung', null]];
require __DIR__ . '/kopf.php';
?>
<section class="karte kursliste">
  <header class="karte__koerper">
    <?php if (!$bericht['teilnehmer']): ?>
      <h2>Noch keine Daten</h2>
      <p>Hier zählen nur bestätigte, eingecheckte Teilnehmende.</p>
    <?php else: ?>
      <h2><?= $bericht['bezahlt'] ?> von <?= $bericht['teilnehmer'] ?> haben einen Platzreifekurs bezahlt
        · <?= number_format($bericht['quote'], 1, ',', '.') ?> %</h2>
      <p><?= $bericht['gebucht'] ?> wirksame Buchungen · <?= $bericht['offen'] ?> offen
        · <?= $bericht['pruefen'] ?> zu prüfen</p>
      <?php if (isset($bericht['cent'])): ?>
        <p><strong><?= Util::h(Util::geld($bericht['cent'], Tenant::waehrung())) ?></strong>
          zugeordnete Bruttozahlungen nach Erstattungen. Keine Aussage über Gewinn oder Ursache.</p>
      <?php endif; ?>
    <?php endif; ?>
    <p>Stand <?= Util::h(Util::datumZeit($bericht['stand'])) ?><?= $bericht['vorlaeufig'] ? ' · vorläufig' : '' ?></p>
    <p class="klein gedimmt"><?= Util::h(Util::datumZeit($bericht['von'])) ?> bis vor <?= Util::h(Util::datumZeit($bericht['bis'])) ?>
      · <?= Util::h(Tenant::workspace()['zeitzone']) ?> · <?= Util::h($bericht['regel']) ?></p>
    <p class="klein">Pro Person zählt ein bezahlter Erfolg. Jede passende Buchung zählt einzeln.
      Bei mehreren Teilnahmen gilt zuerst die belegte Zuordnung, sonst die letzte eindeutige Teilnahme im Fenster.</p>
    <a class="btn" href="<?= Util::attr(App::url('/app/event.php?id=' . $id)) ?>">Zum Kurs</a>
  </header>
  <?php if ($bericht['teilnehmer']): ?>
    <details class="karte__koerper">
      <summary>Fälle prüfen</summary>
      <?php if (!$bericht['faelle']): ?><p>Keine passenden Folgebuchungen.</p><?php endif; ?>
      <?php foreach ($bericht['faelle'] as $fall): ?>
        <div class="kursplatz">
          <strong><?= Util::h($fall['ziel'] . ' · ' . ucfirst($fall['status'])) ?></strong>
          <p><a href="<?= Util::attr(App::url('/app/event.php?id=' . $id . '#platz-' . $fall['teilnahme'])) ?>">Teilnahme #<?= $fall['teilnahme'] ?></a> · <?= Util::h($fall['zuordnung'] . ' · ' . $fall['art'] . ' · ' . $fall['beleg']) ?></p>
          <p class="klein">Buchung <?= Util::h(Util::datumZeit($fall['gebucht'])) ?>
            <?php if (isset($fall['cent'])): ?>
              · Zahlung <?= Util::h(Util::datumZeit($fall['zahlung'])) ?>
              · <?= in_array($fall['status'], ['unklar','Quelle prüfen'], true) ? 'Betrag ungeklärt'
                  : Util::h(Util::geld($fall['cent'], Tenant::waehrung())) . ' zugeordnet' ?>
            <?php endif; ?>
          </p>
          <?php if (!empty($fall['wahl']) && Auth::darf('events.write')): ?>
            <form method="post" data-bestaetigen="Diese Buchung der hier angezeigten Teilnahme zuordnen?">
              <?= Auth::csrfFeld() ?>
              <button class="btn" name="anmeldung" value="<?= $fall['wahl'] ?>">Diesem Kurs zuordnen</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/fuss.php'; ?>
