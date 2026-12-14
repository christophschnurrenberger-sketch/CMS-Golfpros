<?php
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/partials/helfer.php';
Auth::fordern('modul.calendar');
Auth::fordern('bookings.write');
$orte = Tenant::all('locations','aktiv=1',[],'name');
$ort = App::getInt('ort');
$tag = App::get('datum',Util::heute());
$von = App::get('von','08:00');
$bis = App::get('bis','18:00');
$liste = $ergebnisse = [];
if (App::istPost()) Auth::csrfFordern();
if ($ort) {
    try {
        $liste = Wetter::vorschau($ort,Util::zeitpunkt($tag,$von),Util::zeitpunkt($tag,$bis));
    } catch (DomainException $e) {
        App::melden($e->getMessage(),'fehler');
    }
}
if (App::istPost() && App::aktion()==='anwenden') {
    foreach ($liste as $key=>$eintrag) {
        $wahl = $_POST['wahl'][$key] ?? '';
        if (!is_string($wahl) || !$wahl) continue;
        $titel = $eintrag['titel'] . ' · ' . Util::uhrzeit($eintrag['start']);
        try {
            $hash = App::post('stand_' . $key);
            if (!hash_equals($eintrag['hash'],$hash)) throw new DomainException('Geänderte Vorschau. Bitte erneut prüfen.');
            $resultat = Wetter::anwenden($key,$hash,$wahl,(string) ($_POST['zeit'][$key] ?? ''));
            $ergebnisse[] = 'Erledigt · ' . $titel . ' · ' . $resultat;
            unset($liste[$key]);
        } catch (DomainException | PDOException $e) {
            $grund = $e instanceof DomainException ? $e->getMessage() : 'Speichern fehlgeschlagen. Bitte Termin prüfen.';
            $ergebnisse[] = 'Offen · ' . $titel . ' · ' . $grund;
            Audit::schreiben('offen','wetter',(int) $eintrag['id'],$key . ' · ' . $grund);
        }
    }
    if (!$ergebnisse) $ergebnisse[] = 'Nichts geändert. Prüfe die aktuelle Auswahl.';
}
$titel = 'Wetter und Ersatztermine';
$unter = 'Wähle Standort und Zeitraum. Änderungen gelten nur für die bestätigte Auswahl.';
$brotkrumen = [['Kalender','/app/kalender.php'],['Wetter',null]];
require __DIR__ . '/partials/kopf.php';
?>
<section class="karte mb-4"><form method="get" class="karte__koerper">
  <div class="feld-reihe feld-reihe--2">
    <label>Standort<select name="ort" required><option value="">Bitte wählen</option>
      <?php foreach ($orte as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $ort==$o['id']?'selected':'' ?>><?= Util::h($o['name']) ?></option><?php endforeach; ?>
    </select></label>
    <label>Tag<input class="eingabe" type="date" name="datum" value="<?= Util::attr($tag) ?>" required></label>
    <label>Von<input class="eingabe" type="time" name="von" value="<?= Util::attr($von) ?>" required></label>
    <label>Bis<input class="eingabe" type="time" name="bis" value="<?= Util::attr($bis) ?>" required></label>
  </div>
  <button class="btn mt-3">Vorschau anzeigen</button>
</form></section>
<?php foreach ($ergebnisse as $text): ?><p role="status"><?= Util::h($text) ?></p><?php endforeach; ?>
<?php if ($liste): ?>
<form method="post" class="stapel mb-5" data-bestaetigen="Ausgewählte Termine jetzt ändern? Es werden nur Nachrichtenentwürfe erstellt.">
  <?= Auth::csrfFeld() ?><input type="hidden" name="aktion" value="anwenden">
  <p>Bei Absage wird eine eingesetzte Paketeinheit zurückgegeben. Bereits eingegangene Zahlungen bitte getrennt klären. Es erfolgt kein automatischer Versand.</p>
  <?php foreach ($liste as $key=>$e): ?>
    <section class="karte"><div class="karte__koerper">
      <input type="hidden" name="stand_<?= $key ?>" value="<?= Util::attr($e['hash']) ?>">
      <h3><?= Util::uhrzeit($e['start']) ?> – <?= Util::uhrzeit($e['ende']) ?> Uhr · <?= Util::h($e['titel']) ?></h3>
      <?php foreach ($e['personen'] as $kunde=>$hinweis): ?>
        <p><?= Util::h(Customers::nameVonId($kunde)) ?><?= Events::finanzen() || $hinweis==='Warteliste' ? ' · ' . Util::h($hinweis) : '' ?></p>
      <?php endforeach; ?>
      <?php if ($e['serie']): ?>
        <a class="btn" href="<?= Util::attr(App::url('/app/event.php?id=' . (int) $e['id'] . '#kursreihe')) ?>">Kursreihe einzeln prüfen</a>
      <?php else: ?>
        <div class="feld-reihe feld-reihe--2">
          <label>Aktion<select name="wahl[<?= $key ?>]"><option value="">Unverändert lassen</option>
            <option value="absagen">Termin absagen</option><option value="ersetzen">Auf Ersatztermin verschieben</option>
          </select></label>
          <label>Nur bei Ersatz<input class="eingabe" type="datetime-local" name="zeit[<?= $key ?>]"></label>
        </div>
      <?php endif; ?>
    </div></section>
  <?php endforeach; ?>
  <button class="btn btn--primaer">Auswahl bestätigen</button>
</form>
<?php elseif ($ort): ?><p>Keine weiteren Trainings oder Kurstermine in diesem Zeitraum.</p><?php endif; ?>
<h2 class="mb-3">Nachrichtenentwürfe</h2>
<p>Zur persönlichen Abstimmung. Vor der Weitergabe den aktuellen Termin prüfen.</p>
<?php foreach (Tenant::all('weather_drafts', 'user_id=:u', ['u'=>Auth::id()], 'id DESC',50) as $entwurf):
    $person = Tenant::find('customers',(int) $entwurf['customer_id']);
    if (!$person) continue; ?>
  <article class="karte mb-3"><div class="karte__koerper">
    <h3><?= Util::h(Customers::name($person)) ?></h3>
    <?php if (!filter_var($person['email'], FILTER_VALIDATE_EMAIL)): ?><p>Offen · Kontaktadresse prüfen</p><?php endif; ?>
    <p><?= Util::h($entwurf['text']) ?></p>
  </div></article>
<?php endforeach; ?>
<?php require __DIR__ . '/partials/fuss.php'; ?>
