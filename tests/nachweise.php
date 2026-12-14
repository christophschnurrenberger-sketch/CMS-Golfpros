<?php
require __DIR__ . '/fixtures/pilot.php';
$uid = Tenant::insert('users', ['name' => 'Büro', 'email' => 'buero@example.invalid', 'rolle' => 'owner']);
$_SESSION['gp_user'] = $uid;
$_SESSION['gp_zeit'] = time();
$daten = ['kursrolle' => 'platzreife', 'buchungsweg' => 'extern', 'extern_url' => 'https://schule.example.invalid/platzreife',
    'preis_cent' => 39900];
$ziel = kurs($daten);
$quelle = kurs(['kursrolle' => 'schnupperkurs','folgeziele' => [$ziel], 'start' => date('Y-m-d 10:00:00', strtotime('-4 days')),
    'ende' => date('Y-m-d 12:00:00', strtotime('-4 days'))]);
[$reg] = gruppe($quelle, 1);
Tenant::update('event_registrations', $reg, ['eingecheckt' => Events::jetzt()]);
foreach (['https://schule.example.invalid/x?email=privat', 'http://example.invalid/', 'https://example.invalid/portal/token',
    'https://name@example.invalid/', 'https://example.invalid/#abc'] as $pfad) {
    abgelehnt(fn() => kurs(['extern_url' => $pfad] + $daten), 'Unzulässiges externes Ziel abgelehnt');
}
$angebote = Kurskontakt::angebote(Tenant::find('events', $quelle), Tenant::find('event_registrations', $reg))[0];
pruefe(count($angebote) === 1 && Kurskontakt::link($angebote[0]) === $daten['extern_url']
    && !Tenant::count('event_nachweise'), 'Nur öffentlicher Übergang ohne Identität oder Zahlung');
$d = ['quelle_id' => $reg, 'ziel_id' => $ziel, 'referenz' => 'ABC-123',
    'gebucht_am' => date('Y-m-d 10:00:00', strtotime('-2 days')), 'bezahlt_am' => date('Y-m-d 11:00:00', strtotime('-2 days')),
    'betrag' => '399,00', 'status' => 'bezahlt', 'waehrung' => 'EUR'];
Tenant::insert('payments', ['customer_id' => $kunden[0], 'status' => 'bezahlt', 'extern_id' => 'def-123']);
abgelehnt(fn() => Kursnachweis::erfassen($quelle, ['referenz' => 'DEF-123'] + $d), 'Keine zusätzliche Erfassung einer internen Zahlungsreferenz');
$n = Kursnachweis::erfassen($quelle, $d);
pruefe(Kursnachweis::erfassen($quelle, $d) === $n && Tenant::count('event_nachweise') === 1
    && !Tenant::count('orders') && !Tenant::count('invoices'), 'Ein externer Nachweis, kein zusätzlicher Auftrag');
abgelehnt(fn() => Kursnachweis::erfassen($quelle, ['betrag' => '12'] + $d), 'Referenzkonflikt');
abgelehnt(fn() => Kursnachweis::erfassen($quelle, ['ziel_id' => $fremd] + $d), 'Fremder Termin');
Kursnachweis::korrigieren($quelle, $n, ['grund' => 'Fehleintrag', 'status' => 'storniert', 'erstattet' => '399'] + $d);
$historie = Tenant::one('event_korrekturen');
pruefe(str_contains($historie['vorher'], 'bezahlt') && str_contains($historie['nachher'], 'storniert')
    && (int) $historie['user_id'] === $uid, 'Statuswechsel mit Zuständigkeit');
$unklar = Kursnachweis::erfassen($quelle, ['referenz' => 'REF-2', 'betrag' => ''] + $d);
pruefe(Tenant::find('event_nachweise', $unklar)['status'] === 'unklar', 'Fehlender Betrag bleibt ungeklärt');
abgelehnt(fn() => Kursnachweis::korrigieren($fremd, $n, ['grund' => 'Fehler'] + $d), 'Kein fremder Korrekturweg');
abgelehnt(fn() => Kursnachweis::korrigieren($quelle, $n, ['grund' => 'Bereits ersetzt'] + $d), 'Keine zwei aktiven Nachweise für dieselbe Buchung');
pruefe(Tenant::count('invoices') === 0 && Tenant::count('payments') === 1, 'Alle Korrekturen bleiben ohne Zahlungswirkung');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
