<?php
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/partials/helfer.php';
Auth::fordern('modul.customers');
Auth::fordern('customers.view');
Auth::fordern('customers.write');
$lauf = null;
if (App::istPost()) {
    Auth::csrfFordern();
    try {
        if (App::aktion() === 'vorschau') {
            $csv = App::postRoh('csv');
            $datei = $_FILES['datei'] ?? null;
            if ($datei && $datei['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($datei['error'] || $datei['size']>131072) throw new DomainException('Datei unlesbar oder größer als 128 KB.');
                $csv = (string) file_get_contents($datei['tmp_name']);
            }
            $lauf = Handicap::vorschau($csv) + ['schule'=>Tenant::id(),'user'=>Auth::id(),'kennung'=>Util::token(),'bis'=>time()+900];
            $_SESSION['hcp_import'] = $lauf;
        } elseif (App::aktion() === 'import') {
            $daten = $_SESSION['hcp_import'] ?? null;
            if (!$daten || $daten['schule'] !== Tenant::id() || $daten['user'] !== Auth::id()
                || $daten['bis']<time() || !hash_equals($daten['kennung'],App::post('kennung'))) {
                throw new DomainException('Bitte die Vorschau neu erstellen.');
            }
            unset($_SESSION['hcp_import']);
            $anzahl = Handicap::uebernehmen($daten,App::postListe('wahl'));
            App::melden($anzahl.' Handicap-Werte übernommen.');
            App::weiter('/app/handicap.php');
        }
    } catch (DomainException $e) {
        App::melden($e->getMessage(),'fehler');
    }
}
$titel = 'Handicap importieren';
$unter = 'Lokale CSV-Datei · keine Verbandsabfrage';
$brotkrumen = [['Kunden','/app/kunden.php'],[$titel,null]];
require __DIR__ . '/partials/kopf.php';
?>
<form method="post" class="karte mb-4" enctype="multipart/form-data">
  <?= Auth::csrfFeld() ?>
  <div class="karte__koerper stapel">
    <?php if (!$lauf): ?>
      <p>Wähle eine UTF-8-Datei mit bis zu 200 Zeilen oder füge den Inhalt hier ein. Die Vorschau verändert keine Kundenakte.</p>
      <input type="file" name="datei" accept=".csv,text/csv" aria-label="CSV-Datei">
      <textarea class="eingabe" rows="5" name="csv" aria-label="CSV-Inhalt" placeholder="Name;Email;HCP;Datum&#10;Mia Beispiel;mia@example.invalid;13,6;2026-03-15"></textarea>
      <button class="btn btn--primaer" name="aktion" value="vorschau">Vorschau prüfen</button>
    <?php else: ?>
      <?php foreach ($lauf['liste'] as $nr=>$zeile): ?>
        <label><?= Util::h($zeile['name'].' · '.$zeile['email']) ?> · <?= Util::h(Util::datum($zeile['datum'])) ?> · HCP <?= Util::hcp($zeile['hcp']) ?>
          <select name="wahl[]">
            <option value="0"><?= $zeile['treffer'] ? 'Überspringen' : 'Keine passende Akte' ?></option>
            <?php foreach ($zeile['treffer'] as $k): ?>
              <option value="<?= (int) $k['id'] ?>"<?= $k['stand']>$zeile['datum']?' disabled':'' ?>>
                Nr. <?= (int) $k['id'] ?> · <?= Util::h(Customers::name($k)) ?> · bisher <?= Util::hcp($k['hcp']) ?>
                <?= $k['stand'] ? ' vom '.Util::h(Util::datum($k['stand'])) : ' ohne Datum' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endforeach; ?>
      <input type="hidden" name="kennung" value="<?= Util::attr($lauf['kennung']) ?>">
      <button class="btn btn--primaer" name="aktion" value="import">Auswahl übernehmen</button>
      <a href="<?= Util::attr(App::url('/app/handicap.php')) ?>">Verwerfen</a>
    <?php endif; ?>
  </div>
</form>
<section class="karte"><div class="karte__koerper"><h2>Letzte Änderungen aus CSV</h2>
  <?php foreach (Tenant::all('performance_entries','import_hash IS NOT NULL',[],'id DESC',20) as $h): ?>
    <p><?= Util::h(Customers::nameVonId((int) $h['customer_id'])) ?> · <?= Util::hcp($h['hcp_alt']) ?> → <?= Util::hcp($h['hcp']) ?> ·
       Stand <?= Util::h(Util::datum($h['datum'])) ?> · Import <?= Util::h(substr($h['import_hash'],0,12)) ?></p>
  <?php endforeach; ?>
</div></section>
<?php require __DIR__ . '/partials/fuss.php'; ?>
