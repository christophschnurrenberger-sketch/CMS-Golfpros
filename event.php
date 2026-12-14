<?php
/** Ein Platz pro Vorgang. Eine E-Mail-Adresse ist kein Identitätsnachweis. */
require __DIR__ . '/lib/bootstrap.php';
$ws = Oeffentlich::mandantSetzen();
$id = App::getInt('id');
$event = Tenant::find('events', $id);
$host = strtolower(preg_replace('/^www\./i', '', $_SERVER['HTTP_HOST'] ?? ''));
if (!$event || !Events::verfuegbar() || (App::get('w') !== '' && App::get('w') !== $ws['slug'])
    || (Config::get('base_url') && !Tenant::nachDomain($host) && App::host() !== $host)) {
    http_response_code(404);
    exit('Kurs nicht verfügbar.');
}
header('Cache-Control: private, no-store');
$kunde = Kundenlogin::kunde();
$schluessel = Tenant::id() . '-' . $id . '-' . (int) ($kunde['id'] ?? 0);
$url = Oeffentlich::url('/event.php', ['w' => $ws['slug'], 'id' => $id]);
$reg = Tenant::find('event_registrations', (int) ($_SESSION['event_platz'][$schluessel] ?? 0));
if ($kunde) {
    $reg = Tenant::one('event_registrations', "event_id = :e AND customer_id = :k AND status != 'abgesagt'",
        ['e' => $id, 'k' => (int) $kunde['id']]);
}
if ($reg && (int) $reg['event_id'] !== $id) $reg = null;
$fehler = '';
if (App::istPost()) {
    Auth::csrfFordern();
    if ($reg && App::aktion() === 'widerruf') {
        Kurskontakt::wunsch((int) $reg['id'], (int) $reg['customer_id'], false, 'gast');
        App::weiter($url);
    }
    if (!$reg && App::aktion() === 'platz') {
        try {
            $anmeldung = EventGast::buchen($id, $kunde);
            $_SESSION['event_platz'][$schluessel] = $anmeldung;
            App::weiter($url);
        } catch (DomainException $e) {
            $fehler = $e->getMessage();
            $event = Tenant::find('events', $id);
        }
    }
}

if (!$reg && (!$event || !Events::offen($event) || $event['buchungsweg'] !== 'vorort')) {
    http_response_code(404);
    exit('Kurs nicht verfügbar.');
}
$angebot = $event;
if (isset($reg['preis_cent'])) $angebot['preis_cent'] = $reg['preis_cent'];
$info = Tenant::name() . ' · ' . Events::details($angebot);
if ($reg) {
    $fest = $reg['status'] === 'angemeldet';
    $titel = $fest ? 'Platz bestätigt' : 'Du stehst auf der Warteliste';
    $text = $fest ? 'Wir sehen uns am Treffpunkt.' : 'Noch kein fester Platz. Bitte warte auf die Zusage der Schule.';
    if ($reg['status'] === 'abgesagt' || $event['status'] === 'abgesagt') {
        $titel = 'Teilnahme abgesagt';
        $text = 'Bitte wende dich bei Fragen an die Schule.';
    }
    $inhalt = '<h2>' . Util::h($event['titel']) . '</h2><p class="vorgang__text">' . Util::h($text) . '</p>';
    if ($fest && $event['status'] !== 'abgesagt') {
        if (App::get('kalender') === '1') {
            try {
                $datei = EventGast::kalender($event);
            } catch (DomainException $e) {
                http_response_code(409);
                exit('Bitte die Kurszeit mit der Schule klären.');
            }
            header('Content-Type: text/calendar; charset=UTF-8');
            header('Content-Disposition: attachment; filename="kurs.ics"');
            exit($datei);
        }
        $inhalt .= '<p><a class="knopf" href="' . Util::attr($url . '&kalender=1') . '">Zum Kalender hinzufügen</a></p>';
    }
    $wunsch = Kurskontakt::aktuell((int) $reg['id'], (int) $reg['customer_id']);
    if ($wunsch) {
        $inhalt .= $wunsch['erteilt']
            ? '<form method="post">' . Auth::csrfFeld()
              . '<button class="knopf" name="aktion" value="widerruf">Platzreife-Wunsch zurücknehmen</button></form>'
            : '<p>Platzreife-Wunsch zurückgenommen.</p>';
    }
    Oeffentlich::seite($titel, Oeffentlich::kasten($titel, $info, $inhalt));
}
$modus = EventGast::modus($event);
ob_start();
?>
<?php if ($fehler !== ''): ?>
  <div role="alert"><?= Oeffentlich::meldung($fehler, 'warnung') ?></div>
<?php endif; ?>
<p class="vorgang__text"><?= nl2br(Util::h($event['beschreibung'])) ?></p>
<p class="vorgang__text"><strong>1 Person · <?= $event['preis_cent'] ? 'Zahlung vor Ort' : 'Kostenfrei' ?></strong><br>
  Storno · <?= Util::h($event['storno']) ?></p>
<?php if ($modus !== 'voll'): ?>
  <form method="post" class="vorgang__form">
    <?= Auth::csrfFeld() ?>
    <input type="hidden" name="aktion" value="platz">
    <input type="hidden" name="angebot" value="<?= EventGast::angebot($event, $modus) ?>">
    <?php if ($modus === 'warteliste'): ?>
      <p class="vorgang__text">Ausgebucht. Auf der Warteliste rückst du bei einem freien Platz automatisch nach.</p>
    <?php endif; ?>
    <?php if ($kunde): ?>
      <p>Für <?= Util::h(Customers::name($kunde)) ?></p>
    <?php else: ?>
      <?php foreach (['vorname' => 'Vorname', 'nachname' => 'Nachname', 'email' => 'E-Mail'] as $feld => $label): ?>
        <div class="feld"><label for="<?= $feld ?>"><?= $label ?></label>
          <input id="<?= $feld ?>" name="<?= $feld ?>" type="<?= $feld === 'email' ? 'email' : 'text' ?>" required
                 maxlength="<?= $feld === 'email' ? 190 : 80 ?>" value="<?= Util::attr(App::post($feld)) ?>"></div>
      <?php endforeach; ?>
    <?php endif; ?>
    <label class="einwilligung"><input type="checkbox" name="einwilligung" value="1" required>
      <span>Ich bin mit der Verarbeitung meiner Angaben für diese Anmeldung einverstanden.</span></label>
    <?php if ($event['kursrolle'] === 'schnupperkurs'): ?>
      <label class="einwilligung"><input type="checkbox" name="kurswunsch" value="1">
        <span><?= Util::h(Kurskontakt::text()) ?></span></label>
    <?php endif; ?>
    <button class="knopf knopf--primaer" type="submit"><?= $modus === 'warteliste' ? 'Auf die Warteliste'
        : ($event['preis_cent'] ? 'Zahlungspflichtig buchen' : 'Kostenfrei anmelden') ?></button>
  </form>
<?php else: ?>
  <p>Dieser Termin ist ausgebucht. Bitte frage die Schule nach einem weiteren Termin.</p>
<?php endif; ?>
<?php if ($modus !== 'platz'): ?>
  <?php foreach (Tenant::all('events', "id != :e AND kursrolle = :r AND buchungsweg = 'vorort'
      AND status = 'veroeffentlicht' AND start > :ab", ['e' => $id, 'r' => $event['kursrolle'],
      'ab' => Events::jetzt()], 'start') as $alternative):
      if (!Events::freiePlaetze($alternative)) continue; ?>
    <p><a href="<?= Util::attr(Oeffentlich::url('/event.php', ['w' => $ws['slug'], 'id' => $alternative['id']])) ?>">Anderer Termin ·
      <?= Util::h($alternative['titel'] . ' · ' . Events::details($alternative)) ?></a></p>
  <?php endforeach; ?>
<?php endif; ?>
<?php
Oeffentlich::seite($event['titel'], Oeffentlich::kasten($event['titel'], $info, ob_get_clean()));
