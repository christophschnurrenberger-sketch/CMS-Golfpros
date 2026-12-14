<?php
if (!defined('GP_ROOT')) exit;
$teilnahmen = Tenant::all('event_registrations', "customer_id = :k AND status = 'angemeldet'",
    ['k' => $kundeId], 'id DESC');
foreach ($teilnahmen as $teilnahme):
    $kurs = Tenant::find('events', (int) $teilnahme['event_id']);
    if (!$kurs || $kurs['kursrolle'] !== 'schnupperkurs') continue;
    $nummer = (int) $teilnahme['id'];
    $wunsch = Kurskontakt::aktuell($nummer, $kundeId);
    [$angebote] = Kurskontakt::angebote($kurs, $teilnahme);
    if (!$angebote && !$wunsch && !$teilnahme['eingecheckt']) continue; ?>
  <section class="karte mb-4">
    <div class="karte__koerper">
      <h2>Nach <?= Util::h($kurs['titel']) ?></h2>
      <?php if (!$angebote): ?>
        <p>Derzeit gibt es keinen passenden Folgetermin.</p>
      <?php endif; ?>
      <?php foreach ($angebote as $angebot): ?>
        <h3><?= Util::h($angebot['titel']) ?></h3>
        <p><?= Util::h(Events::details($angebot)) ?></p>
        <p><?= Util::h($angebot['beschreibung']) ?></p>
        <a class="btn" rel="noreferrer" href="<?= Util::attr(Kurskontakt::link($angebot)) ?>">
          <?= $angebot['buchungsweg'] === 'extern' ? 'Extern buchen · Du verlässt die Schulwebsite' : 'Termin ansehen' ?></a>
      <?php endforeach; ?>
      <form method="post" class="mt-4">
        <?= Auth::csrfFeld() ?>
        <input type="hidden" name="aktion" value="kurswunsch">
        <input type="hidden" name="anmeldung_id" value="<?= $nummer ?>">
        <?php if (!empty($wunsch['erteilt'])): ?>
          <button type="submit" class="btn">Platzreife-Wunsch zurücknehmen</button>
        <?php elseif ($kurs['status'] !== 'abgesagt'): ?>
          <p><?= Util::h(Kurskontakt::text()) ?></p>
          <button type="submit" class="btn" name="wunsch" value="1">Terminwunsch erteilen</button>
        <?php endif; ?>
      </form>
    </div>
  </section>
<?php endforeach; ?>
