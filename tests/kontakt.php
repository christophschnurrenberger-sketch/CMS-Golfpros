<?php
require __DIR__ . '/fixtures/pilot.php';
$ziel = kurs(['kursrolle' => 'platzreife', 'buchungsweg' => 'vorort', 'storno' => '24 Stunden',
    'start' => date('Y-m-d 10:00:00', strtotime('+14 days')), 'ende' => date('Y-m-d 13:00:00', strtotime('+14 days'))]);
$id = kurs(['kursrolle' => 'schnupperkurs', 'folgeziele' => [$ziel], 'kapazitaet' => 8,
    'start' => date('Y-m-d 10:00:00', strtotime('-1 day')), 'ende' => date('Y-m-d 12:00:00', strtotime('-1 day'))]);
$ids = gruppe($id, 8);
foreach ($ids as $i => $reg) {
    Tenant::update('event_registrations', $reg, ['status' => 'angemeldet',
        'eingecheckt' => $i < 6 ? Events::jetzt() : null]);
    if ($i < 4) Kurskontakt::wunsch($reg, $kunden[$i], true, 'portal');
}
pruefe(!Tenant::sum('customers', 'newsletter') && Tenant::count('consents') === 4, 'Wunsch ist kein Newsletter');
abgelehnt(fn() => Kurskontakt::wunsch($ids[0], $kunden[1], false, 'portal'), 'Keine fremde Änderung');
$kurs = Tenant::find('events', $id);
$vorher = Tenant::count('communications');
$fall = Kurskontakt::uebersicht($kurs);
pruefe($fall['da'] === 6 && $fall['wuensche'] === 4 && $fall['erlaubt'] === 4, '6 Teilnahmen und 4 Wünsche');
abgelehnt(fn() => Kurskontakt::entwurf($id, $ids[0]), 'Kein Entwurf ohne Teamrecht');
$_SESSION['gp_user'] = Tenant::insert('users', ['name' => 'Pro', 'email' => 'pro@example.invalid', 'rolle' => 'head_pro']);
$_SESSION['gp_zeit'] = time();
Kurskontakt::entwurf($id, $ids[0]);
Kurskontakt::entwurf($id, $ids[0]);
pruefe(Tenant::count('event_entwuerfe') === 1 && Tenant::count('communications') === $vorher,
    'Ein lokaler Entwurf ohne Versand');
Kurskontakt::wunsch($ids[0], $kunden[0], false, 'portal');
Customers::speichern(['newsletter' => 1], $kunden[0]);
$fall = Kurskontakt::uebersicht($kurs);
pruefe($fall['erlaubt'] === 3 && $fall['wuensche'] === 4 && !Tenant::count('event_entwuerfe'),
    'Rücknahme entwertet Entwurf auch nach Newsletter-Import');
abgelehnt(fn() => Kurskontakt::entwurf($id, $ids[0]), 'Kein Entwurf nach Rücknahme');
pruefe(count(Customers::export($kunden[0])['kurswuensche']) === 2, 'Export enthält beide Entscheidungen');
$folgerecht = Events::anmelden($ziel, $kunden[1]);
pruefe((int) Tenant::find('event_registrations', $folgerecht[3])['quelle_id'] === $ids[1], 'Interne Buchung erhält die eindeutige Quelle');
pruefe(Kurskontakt::uebersicht($kurs)['erlaubt'] === 2, 'Gebuchte Person ausgeschlossen');
Events::anmelden($ziel, $kunden[2]);
pruefe(Kurskontakt::uebersicht($kurs)['erlaubt'] === 0, 'Voller Kurs ergibt keine Aufforderung');
Customers::loeschen($kunden[0]);
pruefe(!Tenant::count('consents', 'customer_id = :k', ['k' => $kunden[0]]), 'Löschung umfasst Wünsche');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
