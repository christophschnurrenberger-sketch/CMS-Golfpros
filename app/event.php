<?php
/** Einzelnes Event: Teilnehmer, Warteliste, Check-in. */
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/partials/helfer.php';

Auth::fordern('modul.events');
Auth::fordern('events.view');

$id = App::getInt('id');
$event = Tenant::find('events', $id);
if (!$event) {
    App::melden('Dieses Event wurde nicht gefunden.', 'fehler');
    App::weiter('/app/events.php');
}

if (App::istPost()) {
    Auth::csrfFordern();
    $aktion = App::aktion();
    if (in_array($aktion, ['reihe','verschieben','teilnahme'], true)) {
        Auth::fordern($aktion === 'teilnahme' ? 'events.checkin' : 'events.write');
        try {
            if ($aktion === 'teilnahme') {
                Kursreihe::anwesenheit($id, App::postInt('teil'), App::postInt('teilnahme'), App::post('stand'));
            } elseif ($aktion === 'reihe') {
                Kursreihe::anlegen($id, [App::post('tag2'), App::post('tag3'), App::post('tag4')]);
            } else {
                Kursreihe::verschieben($id, App::postInt('teil'), App::post('tag'));
            }
            App::melden('Kursreihe aktualisiert.');
        } catch (DomainException $e) {
            App::melden($e->getMessage(), 'fehler');
        }
        App::weiter('/app/event.php?id=' . $id . '#kursreihe');
    }
    if ($aktion === 'checkin') {
        Auth::fordern('events.checkin');
        $reg = App::postInt('anmeldung_id');
        $json = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
        try {
            $meldung = Events::einchecken($reg, $id, App::post('zustand', 'da'));
            if ($json) {
                header('Content-Type: application/json');
                exit(Util::json(['ok' => true]));
            }
            App::melden($meldung);
        } catch (DomainException $e) {
            if ($json) {
                http_response_code(409);
                exit;
            }
            App::melden($e->getMessage(), 'fehler');
        }
        App::weiter('/app/event.php?id=' . $id . (App::get('sort') === 'name' ? '&sort=name' : '') . '#platz-' . $reg);
    }
    Auth::fordern('events.write');

    if ($aktion === 'nachweis') {
        Auth::fordern('payments.write');
        Auth::fordern('modul.payments');
        Auth::fordern('events.nachweise');
        try {
            $nr = App::postInt('nachweis_id');
            $daten = [];
            foreach (['grund','referenz','gebucht_am','bezahlt_am','betrag','erstattet','status','waehrung','quelle_id','ziel_id'] as $feld) {
                $daten[$feld] = App::post($feld);
            }
            if ($nr) {
                Kursnachweis::korrigieren($id, $nr, $daten);
            } else {
                Kursnachweis::erfassen($id, $daten);
            }
            App::melden('Nachweis abgeglichen. Es wurde keine Zahlung ausgelöst.');
        } catch (DomainException $e) {
            App::melden($e->getMessage(), 'fehler');
        }
        App::weiter('/app/event.php?id=' . $id . '#nachweise');
    }
    if (in_array($aktion, ['entwurf', 'widerruf'], true)) {
        Auth::fordern('events.kontakt');
        $reg = App::postInt('anmeldung_id');
        try {
            if ($aktion === 'entwurf') {
                Kurskontakt::entwurf($id, $reg);
                App::melden('Lokaler Entwurf gespeichert. Nichts versendet.');
            } else {
                $anmeldung = Tenant::one('event_registrations', 'id = :r AND event_id = :e', ['r' => $reg, 'e' => $id]);
                if (!$anmeldung) throw new DomainException('Teilnahme nicht gefunden.');
                Kurskontakt::wunsch($reg, (int) $anmeldung['customer_id'], false, 'schule');
                App::melden('Kontaktwunsch zurückgenommen.');
            }
        } catch (DomainException $e) {
            App::melden($e->getMessage(), 'fehler');
        }
        App::weiter('/app/event.php?id=' . $id . '#folge');
    }
    if ($aktion === 'speichern') {
        try {
            Events::speichern([
                'titel' => App::post('titel'), 'art' => App::post('art'),
                'beschreibung' => App::post('beschreibung'),
                'start' => App::post('start') . ' ' . App::post('start_zeit') . ':00',
                'ende' => App::post('ende') . ' ' . App::post('ende_zeit') . ':00',
                'kapazitaet' => App::post('kapazitaet'),
                'preis_cent' => Events::preis(App::post('preis')),
                'ort_text' => App::post('ort_text'), 'location_id' => App::postInt('location_id', (int) $event['location_id']),
                'trainer_id' => App::postInt('trainer_id', (int) $event['trainer_id']),
                'theorie_id' => Tenant::modul('courses') && Auth::darf('courses.write')
                    ? App::postInt('theorie_id', (int) $event['theorie_id']) : (int) $event['theorie_id'],
                'kursrolle' => App::post('kursrolle', $event['kursrolle']),
                'buchungsweg' => App::post('buchungsweg', $event['buchungsweg']),
                'extern_url' => App::post('extern_url', $event['extern_url']),
                'storno' => App::post('storno', $event['storno']),
                'folgeziele' => Events::prioritaeten((array) ($_POST['folge'] ?? [])),
                'status' => App::post('status'), 'warteliste' => App::postBool('warteliste') ? 1 : 0,
            ], $id);
        } catch (DomainException $e) {
            App::melden($e->getMessage(), 'fehler');
            App::weiter('/app/event.php?id=' . $id);
        }
        App::melden('Event gespeichert.');
    }
    if ($aktion === 'anmelden') {
        [$ok, $meldung] = Events::anmelden($id, App::postInt('customer_id'));
        App::melden($meldung, $ok ? 'erfolg' : 'info');
    }
    if ($aktion === 'abmelden') {
        App::melden(Events::abmelden(App::postInt('anmeldung_id'), $id), 'info');
    }
    if ($aktion === 'bezahlt') {
        Auth::fordern('modul.payments');
        Auth::fordern('payments.write');
        if (Events::finanzen()) {
            Tenant::updateWhere('event_registrations', ['bezahlt' => 1],
                "id = :r AND event_id = :e AND status = 'angemeldet'", ['r' => App::postInt('anmeldung_id'), 'e' => $id]);
        }
    }
    App::weiter('/app/event.php?id=' . $id);
}

$angemeldet = DB::all("SELECT r.*, c.vorname, c.nachname FROM event_registrations r
    JOIN customers c ON c.id = r.customer_id AND c.workspace_id = r.workspace_id
    WHERE r.workspace_id = :w AND r.event_id = :e AND r.status = 'angemeldet' ORDER BY r.id",
    ['w' => Tenant::id(), 'e' => $id]);
$warteliste = Events::anmeldungen($id, 'warteliste');
$frei = Events::freiePlaetze($event);

$titel = (string) $event['titel'];
$unter = Util::datumLang((string) $event['start']) . ' · ' . count($angemeldet) . ' von '
       . (int) $event['kapazitaet'] . ' Plätzen belegt';
$brotkrumen = [['Events', '/app/events.php'], [(string) $event['titel'], null]];
$hinzufuegen = $event['buchungsweg'] !== 'extern' && Auth::darf('events.write')
    && $event['start'] > Events::jetzt() && in_array($event['status'], ['geplant','veroeffentlicht'], true);
$aktionen = $hinzufuegen
    ? '<button class="btn btn--primaer" data-modal-auf="modal-anmelden">'
      . Icon::svg('user-plus', 15) . ' Teilnehmer hinzufügen</button>' : '';
require __DIR__ . '/partials/kopf.php';
?>

<div class="raster raster--haupt-neben">
  <div class="stapel">
    <?php require __DIR__ . '/partials/teilnehmer.php'; ?>
    <?php if ($event['kursrolle'] === 'platzreife') require __DIR__ . '/partials/reihe.php'; ?>

    <?php if ($event['kursrolle'] === 'schnupperkurs' && $bearbeiten && Auth::darf('events.kontakt')) {
        require __DIR__ . '/partials/kursabschluss.php';
    } ?>
    <?php if ($event['kursrolle'] === 'schnupperkurs' && Kursnachweis::erlaubt()) {
        require __DIR__ . '/partials/kursnachweise.php';
    } ?>
    <?php if ($warteliste !== []): ?>
    <div class="karte kursliste">
      <div class="karte__kopf"><h3>Warteliste</h3>
        <span class="pille pille--warnung"><?= count($warteliste) ?></span>
        <div class="fueller"></div>
        <span class="klein gedimmt">nach Reihenfolge der Anmeldung</span></div>
      <div class="karte__koerper karte__koerper--eng">
        <div class="stapel stapel--eng">
          <?php foreach ($warteliste as $i => $a): ?>
            <div class="reihe" style="padding:6px">
              <span class="gedimmt-2 mono" style="width:24px"><?= $i + 1 ?>.</span>
              <?= person(Customers::nameVonId((int) $a['customer_id']),
                    Auth::darf('customers.view') ? ['url' => '/app/kunde.php?id=' . (int) $a['customer_id']] : []) ?>
              <div class="fueller"></div>
              <?php if (Auth::darf('events.write')): ?>
                <form method="post" data-bestaetigen="Von der Warteliste abmelden?">
                  <?= Auth::csrfFeld() ?>
                  <input type="hidden" name="anmeldung_id" value="<?= (int) $a['id'] ?>">
                  <button class="btn" name="aktion" value="abmelden">Abmelden</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <?php if (Auth::darf('events.write')): ?>
  <form method="post" class="karte kursliste">
    <?= Auth::csrfFeld() ?>
    <input type="hidden" name="aktion" value="speichern">
    <div class="karte__kopf"><h3>Event</h3></div>
    <div class="karte__koerper">
      <div class="feld"><label class="feld__label" for="e-titel">Titel</label>
        <input class="eingabe" id="e-titel" name="titel" value="<?= Util::attr((string) $event['titel']) ?>"></div>
      <div class="feld"><label class="feld__label" for="e-art">Art</label>
        <select id="e-art" name="art">
          <?php foreach (Events::ARTEN as $k => [$n, $i]): ?>
            <option value="<?= $k ?>"<?= (string) $event['art'] === $k ? ' selected' : '' ?>><?= Util::h($n) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="feld"><label class="feld__label" for="e-start">Beginn</label>
        <div class="reihe reihe--eng">
          <input class="eingabe" id="e-start" type="date" name="start"
                 value="<?= Util::attr(date('Y-m-d', strtotime((string) $event['start']))) ?>">
          <input class="eingabe" type="time" name="start_zeit" style="width:105px"
                 value="<?= Util::attr(date('H:i', strtotime((string) $event['start']))) ?>" aria-label="Beginn"></div></div>
      <div class="feld"><label class="feld__label" for="e-ende">Ende</label>
        <div class="reihe reihe--eng">
          <input class="eingabe" id="e-ende" type="date" name="ende"
                 value="<?= Util::attr(date('Y-m-d', strtotime((string) $event['ende']))) ?>">
          <input class="eingabe" type="time" name="ende_zeit" style="width:105px"
                 value="<?= Util::attr(date('H:i', strtotime((string) $event['ende']))) ?>" aria-label="Ende"></div></div>
      <div class="feld-reihe feld-reihe--2">
        <div class="feld"><label class="feld__label" for="e-kap">Plätze</label>
          <input class="eingabe" id="e-kap" type="number" name="kapazitaet"
                 value="<?= (int) $event['kapazitaet'] ?>" min="1"></div>
        <div class="feld"><label class="feld__label" for="e-preis">Preis</label>
          <div class="eingabe-gruppe">
            <input class="eingabe" id="e-preis" name="preis"
                   value="<?= Util::attr(number_format((int) $event['preis_cent'] / 100, 2, ',', '')) ?>">
            <span class="eingabe-gruppe__anhang"><?= Util::h(Tenant::waehrung()) ?></span></div></div>
      </div>
      <?php require __DIR__ . '/partials/veranstaltungsort.php'; ?>
      <div class="feld"><label class="feld__label" for="e-ort">Ort (freier Text)</label>
        <input class="eingabe" id="e-ort" name="ort_text" value="<?= Util::attr((string) $event['ort_text']) ?>"
               placeholder="Mallorca, Golf Park Puntiró"></div>
      <div class="feld"><label class="feld__label" for="e-text">Beschreibung</label>
        <textarea class="eingabe" id="e-text" name="beschreibung" rows="5" data-waechst><?= Util::h((string) $event['beschreibung']) ?></textarea></div>
      <?php require __DIR__ . '/partials/folgeziele.php'; ?>
      <?php if (Tenant::modul('courses') && Auth::darf('courses.write')): ?>
        <div class="feld">
          <label class="feld__label" for="theorie">Digitale Vorbereitung im Spielerportal</label>
          <select id="theorie" name="theorie_id">
            <option value="0">Keine Vorbereitung</option>
            <?php foreach (Tenant::all('courses', '', [], 'titel') as $kurs):
                $aktiv = (int) $event['theorie_id'] === (int) $kurs['id'];
                $passend = Theorie::verfuegbar((int) $kurs['id']);
                if (!$aktiv && !$passend) continue; ?>
              <option value="<?= (int) $kurs['id'] ?>"<?= $aktiv ? ' selected' : '' ?>><?= Util::h($kurs['titel']) ?><?= $passend ? '' : ' (pausiert)' ?></option>
            <?php endforeach; ?>
          </select>
          <small>Wähle einen veröffentlichten, kostenfreien Kurs mit Textlektionen oder Aufgaben. Nur angemeldete Spieler erhalten Zugang.</small>
        </div>
      <?php endif; ?>
      <div class="feld"><label class="feld__label" for="e-status">Status</label>
        <select id="e-status" name="status">
          <?php foreach (['geplant' => 'Geplant (nicht sichtbar)', 'veroeffentlicht' => 'Veröffentlicht',
                          'laeuft' => 'Läuft', 'abgeschlossen' => 'Abgeschlossen',
                          'abgesagt' => 'Abgesagt'] as $k => $v): ?>
            <option value="<?= $k ?>"<?= (string) $event['status'] === $k ? ' selected' : '' ?>><?= Util::h($v) ?></option>
          <?php endforeach; ?>
        </select></div>
      <label class="haken"><input type="checkbox" name="warteliste" value="1"<?= (int) $event['warteliste'] === 1 ? ' checked' : '' ?>>
        <span class="haken__text">Warteliste führen
          <span class="haken__hinweis">Bei vollem Event können sich Kunden trotzdem eintragen und nach Reihenfolge der Anmeldung.</span></span></label>
    </div>
    <?php if (Auth::darf('events.write')): ?>
      <div class="karte__fuss"><div class="fueller"></div>
        <button class="btn btn--primaer" type="submit">Speichern</button></div>
    <?php endif; ?>
  </form>
  <?php else: ?>
    <div class="karte karte__koerper"><?= Util::h(Events::details($event)) ?></div>
  <?php endif; ?>
</div>

<?php if ($hinzufuegen): ?>
<dialog class="modal modal--schmal" id="modal-anmelden">
  <form method="post">
    <?= Auth::csrfFeld() ?>
    <input type="hidden" name="aktion" value="anmelden">
    <div class="modal__kopf"><h2>Teilnehmer hinzufügen</h2>
      <button type="button" class="rundknopf" data-modal-zu aria-label="Schließen"><?= Icon::svg('x', 17) ?></button></div>
    <div class="modal__koerper">
      <div class="feld"><label class="feld__label" for="an-kunde">Kunde</label>
        <select id="an-kunde" name="customer_id" required>
          <?php foreach (Tenant::all('customers', "status = 'aktiv'", [], 'nachname') as $k): ?>
            <option value="<?= (int) $k['id'] ?>"><?= Util::h(Customers::name($k)) ?></option>
          <?php endforeach; ?>
        </select></div>
      <?php if ($frei <= 0): ?>
        <div class="hinweis hinweis--warnung">
          <?= Icon::svg('alert', 16) ?>
          <div class="hinweis__text"><?= $event['warteliste'] ? 'Voll. Nur Warteliste möglich.' : 'Ausgebucht. Keine Warteliste.' ?></div>
        </div>
      <?php endif; ?>
    </div>
    <div class="modal__fuss"><div class="fueller"></div>
      <button type="button" class="btn" data-modal-zu>Abbrechen</button>
      <button type="submit" class="btn btn--primaer">Hinzufügen</button></div>
  </form>
</dialog>
<?php endif; ?>

<?php require __DIR__ . '/partials/fuss.php'; ?>
