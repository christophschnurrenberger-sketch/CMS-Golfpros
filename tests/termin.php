<?php
require __DIR__ . '/fixtures/pilot.php';
$tag = date('Y-m-d', strtotime('+14 days'));
$wo = (int) date('w', strtotime($tag));
$a = Tenant::insert('locations', ['name' => 'Range']);
$b = Tenant::insert('locations', ['name' => 'Studio']);
$pro = Tenant::insert('users', ['email' => 'pro@example.invalid']);
$zwei = Tenant::insert('users', ['email' => 'pro2@example.invalid', 'standorte' => json_encode([$a])]);
foreach ([$pro, $zwei] as $u) {
    Tenant::insert('availability', ['user_id' => $u, 'wochentag' => $wo, 'von_min' => 540, 'bis_min' => 720]);
}
$dienst = ['dauer_min' => 50, 'puffer_min' => 10, 'location_id' => $a, 'trainer_ids' => json_encode([$pro,$zwei])];
$s = Tenant::insert('services', $dienst);
$t = Tenant::insert('services', ['location_id' => $b] + $dienst);
$daten = ['service_id' => $s, 'customer_id' => $kunden[0], 'trainer_id' => $pro, 'start' => "$tag 09:00:00"];
$sperre = Tenant::insert('time_off', ['user_id' => $pro, 'ganztags' => 0, 'von' => "$tag 10:00:00", 'bis' => "$tag 11:00:00"]);
pruefe(array_column(Bookings::freieZeiten($s, $tag, $pro), 'start') === ["$tag 09:00:00","$tag 11:00:00"], '50 + 10 Minuten mit Sperre lassen nur 09 und 11 Uhr zu');
function scheitert(array $werte, string $test): void {
    [$id, $meldung] = Bookings::buchen($werte);
    pruefe(!$id && $meldung !== '', $test);
}
scheitert(['start' => "$tag 09:10:00", 'ohne_pruefung' => 1] + $daten, 'Nachlauf trifft Sperre, auch intern');
scheitert(['start' => "$tag 11:05:00"] + $daten, 'Nachlauf überschreitet Arbeitsende');
scheitert(['location_id' => $b] + $daten, 'Falscher Leistungsort');
scheitert(['service_id' => $t, 'trainer_id' => $zwei] + $daten, 'Trainer nicht an diesem Ort');
scheitert(['start' => '2027-03-28 02:30:00'] + $daten, 'Zeitlücke');
scheitert(['start' => '2027-10-31 02:30:00'] + $daten, 'Doppelte Zeit');
$antworten = parallel(0, [json_encode($daten),json_encode($daten)], 'termin');
$ids = array_filter(array_column($antworten, 0));
pruefe(count($ids) === 1 && Tenant::count('bookings') === 1, 'Bei gleichzeitiger Vergabe gewinnt genau eine Person');
$id = reset($ids);
scheitert(['service_id' => $t] + $daten, 'Andere Anlage blockiert denselben Trainer');
scheitert(['start' => "$tag 09:50:00", 'ende' => "$tag 10:00:00"] + $daten, 'Bestehender Nachlauf blockiert');
[$frei] = Bookings::buchen(['trainer_id' => 0] + $daten);
pruefe($frei && Tenant::find('bookings', $frei)['trainer_id'] == $zwei, 'Beliebiger Trainer wird vor dem Speichern aufgelöst');
abgelehnt(fn()=>kurs(['trainer_id'=>$pro,'start'=>"$tag 09:55:00",'ende'=>"$tag 11:00:00"]),
    'Neuer Kurs berücksichtigt den Nachlauf einer laufenden Buchung');
abgelehnt(fn()=>kurs(['trainer_id'=>$zwei,'location_id'=>$b,'start'=>"$tag 11:00:00",'ende'=>"$tag 12:00:00"]),
    'Kurs am falschen Trainerstandort abgelehnt');
abgelehnt(fn()=>kurs(['trainer_id'=>999999]), 'Unbekannter Kurstrainer abgelehnt');
$alt = Tenant::find('bookings', $id);
$erinnerung = Tenant::all('reminders');
pruefe(!Bookings::umbuchen($id, "$tag 10:00:00")[0] && Tenant::find('bookings', $id) === $alt
    && Tenant::all('reminders') === $erinnerung, 'Konflikt lässt Zeit und Erinnerung unverändert');
pruefe(Bookings::umbuchen($id, "$tag 11:00:00")[0], 'Punktgenauer Anschluss erlaubt');
kurs(['trainer_id' => $pro, 'start' => "$tag 09:00:00", 'ende' => "$tag 09:50:00"]);
scheitert($daten, 'Kurs sperrt Einzelstunden');
Tenant::insert('time_off', ['user_id' => 0, 'von' => "$tag 00:00:00", 'bis' => "$tag 23:59:59"]);
pruefe(!Bookings::freieZeiten($s, $tag), 'Schulweiter Ruhetag');

$tag = date('Y-m-d', strtotime('+21 days'));
$vorlage = Tenant::insert('packages', ['service_id' => $s, 'einheiten' => 1]);
$paket = ['customer_id' => $kunden[0], 'package_id' => $vorlage, 'einheiten_gesamt' => 1];
$p = Tenant::insert('customer_packages', $paket);
$kauf = ['customer_package_id' => $p, 'start' => "$tag 09:00:00"] + $daten;
scheitert(['customer_id' => $kunden[1]] + $kauf, 'Fremder Inhaber');
scheitert(['service_id' => $t] + $kauf, 'Andere Leistung');
Tenant::setzen($andere);
$f = Tenant::insert('customer_packages', ['customer_id' => $fremdkunde] + $paket);
Tenant::setzen($ws);
scheitert(['customer_package_id' => $f] + $kauf, 'Andere Schule');
$ab = Tenant::insert('customer_packages', ['laeuft_ab' => '2020-01-01 00:00:00'] + $paket);
scheitert(['customer_package_id' => $ab] + $kauf, 'Abgelaufenes Paket');
pruefe(count(Commerce::offenePakete($kunden[0], $s, $kauf['start'])) === 1 && Tenant::find('customer_packages', $ab) !== null, 'Historie ohne erneute Abbuchung');
$trigger = DB::istSqlite() ? "BEGIN SELECT RAISE(ABORT, 'Testabbruch'); END" : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Testabbruch'";
DB::query("CREATE TRIGGER abbrechen BEFORE INSERT ON package_movements FOR EACH ROW $trigger");
$vor = Tenant::count('bookings');
try {
    Bookings::buchen($kauf);
    throw new RuntimeException('Fehler nicht ausgelöst');
} catch (PDOException $e) {
    pruefe(str_contains($e->getMessage(), 'Testabbruch') && Tenant::count('bookings') === $vor
        && !Tenant::find('customer_packages', $p)['einheiten_genutzt'], 'Schreibfehler rollt Termin und Verbrauch zurück');
} finally {
    DB::query('DROP TRIGGER abbrechen');
}
$antworten = parallel(0, [json_encode($kauf),json_encode(['trainer_id' => $zwei, 'start' => "$tag 10:00:00"] + $kauf)], 'termin');
$ids = array_filter(array_column($antworten, 0));
pruefe(count($ids) === 1 && Tenant::count('package_movements') === 1
    && Tenant::find('customer_packages', $p)['status'] === 'aufgebraucht', 'Letzte Einheit auch bei unterschiedlichen Trainern genau einmal verbraucht');
$id = reset($ids);
pruefe(Bookings::umbuchen($id, "$tag 11:00:00")[0] && Tenant::count('package_movements') === 1, 'Umbuchen belastet nicht erneut');
parallel($id, [1,2], 'storno');
pruefe(Tenant::count('package_movements') === 2 && !Tenant::find('customer_packages', $p)['einheiten_genutzt']
    && Tenant::find('customer_packages', $p)['status'] === 'aktiv', 'Parallele Absage gibt genau eine Einheit zurück');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
