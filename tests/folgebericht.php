<?php
require __DIR__ . '/fixtures/pilot.php';
$pw = Util::token();
$uid = Tenant::insert('users', ['name' => 'Leitung', 'email' => 'leitung@example.invalid', 'rolle' => 'owner',
    'passwort' => Auth::hash($pw)]);
$_SESSION['gp_user'] = $uid;
$_SESSION['gp_zeit'] = time();
$termin = ['start' => '2027-06-01 10:00:00', 'ende' => '2027-06-02 14:00:00', 'kursrolle' => 'platzreife'];
$intern = kurs($termin + ['preis_cent' => 29900]);
$extern = kurs($termin + ['preis_cent' => 39900, 'buchungsweg' => 'extern', 'extern_url' => 'https://ziel.example.invalid/']);
$s1 = ['titel' => 'S1', 'start' => '2027-04-10 10:00:00', 'ende' => '2027-04-10 12:00:00',
    'kursrolle' => 'schnupperkurs', 'folgeziele' => Util::json([$intern, $extern]), 'status' => 'abgeschlossen'];
$id = Tenant::insert('events', $s1);
$stand = '2027-05-12 12:00:00';
$grenze = '2027-05-10 12:00:00';
$zeit = $s1['ende'];
$lesen = static fn() => Folgebericht::berechnen($id, $stand);
pruefe($lesen()['teilnehmer'] === 0 && $lesen()['quote'] === null, 'Leere Gruppe ohne Quote');
foreach (range(0, 7) as $i) {
    $q[$i] = Tenant::insert('event_registrations', ['event_id' => $id, 'customer_id' => $kunden[$i],
        'status' => $i === 7 ? 'warteliste' : 'angemeldet', 'eingecheckt' => $i < 6 ? $s1['start'] : null]);
}
$nachweis = ['customer_id' => $kunden[1], 'quelle_id' => $q[1], 'ziel_id' => $extern, 'art' => 'extern',
    'referenz' => 'B-1', 'gebucht_am' => $zeit, 'bezahlt_am' => $zeit, 'betrag_cent' => 39900, 'soll_cent' => 39900,
    'waehrung' => 'EUR', 'status' => 'bezahlt', 'user_id' => $uid];
$nr = Tenant::insert('event_nachweise', $nachweis);
foreach ([0,2,3,5,6] as $i) {
    $datum = $i === 5 ? $grenze : $zeit;
    $order = 0;
    if ($i !== 2) {
        $order = Tenant::insert('orders', ['customer_id' => $kunden[$i], 'summe_cent' => 29900,
            'status' => $i === 3 ? 'erstattet' : 'bezahlt', 'bezahlt_am' => $datum]);
        Tenant::insert('order_items', ['order_id' => $order, 'event_id' => $intern, 'summe_cent' => 29900, 'platzstatus' => 'bestaetigt']);
        $meldung = ['order_id' => $order, 'customer_id' => $kunden[$i], 'betrag_cent' => 29900, 'extern_id' => "TEST-$i",
            'status' => $i === 3 ? 'erstattet' : 'bezahlt'];
        Tenant::insert('payments', $meldung);
        if ($i === 0) Tenant::insert('payments', $meldung);
    }
    $r[$i] = Tenant::insert('event_registrations', ['event_id' => $intern, 'customer_id' => $kunden[$i],
        'status' => $i === 3 ? 'abgesagt' : 'angemeldet', 'order_id' => $order,
        'bestaetigt_am' => $datum, 'preis_cent' => 29900, 'waehrung' => 'EUR']);
}
$b = $lesen();
pruefe($b['teilnehmer'] === 6 && $b['gebucht'] === 3 && $b['bezahlt'] === 2 && $b['offen'] === 1
    && $b['cent'] === 69800 && $b['quote'] === 33.3, 'S1 · 6 anwesend, 3 gebucht, 2 bezahlt, 1 offen, 33,3 %, 69.800 Cent');
pruefe(!$b['vorlaeufig'] && $b['bis'] === $grenze && Folgebericht::berechnen($id, $zeit)['vorlaeufig'], 'Exklusive Grenze und offenes Fenster');
Tenant::update('event_registrations', $q[0], ['eingecheckt' => null]);
pruefe($lesen()['teilnehmer'] === 5 && $lesen()['cent'] === 39900, 'Korrigierter Check-in wirkt sofort');
Tenant::update('event_registrations', $q[0], ['eingecheckt' => $zeit]);
$zweite = Tenant::insert('events', ['titel' => 'Zweite Gruppe'] + $s1);
$quellen = gruppe($zweite, 2);
foreach ($quellen as $reg) Tenant::update('event_registrations', $reg, ['eingecheckt' => $zeit]);
pruefe($lesen()['pruefen'] === 1 && $lesen()['cent'] === 39900 && Folgebericht::berechnen($zweite, $stand)['cent'] === 0,
    'Bei Gleichstand keine doppelte Zuordnung, expliziter Nachweis bleibt');
Tenant::update('event_registrations', $r[0], ['quelle_id' => $q[0]]);
pruefe($lesen()['cent'] === 69800 && Folgebericht::berechnen($zweite, $stand)['cent'] === 0, 'Explizite Quelle entscheidet');
Tenant::update('event_nachweise', $nr, ['erstattet_cent' => 10000]);
pruefe($lesen()['cent'] === 59800 && $lesen()['bezahlt'] === 2, 'Teilrückzahlung mindert Zahlungssumme');
Tenant::update('event_nachweise', $nr, ['bezahlt_am' => $grenze]);
pruefe($lesen()['bezahlt'] === 1 && $lesen()['cent'] === 29900, 'Zahlung genau am Fensterende bleibt außen vor');
Tenant::update('event_nachweise', $nr, ['bezahlt_am' => $zeit, 'erstattet_cent' => 0]);
Tenant::update('event_nachweise', $nr, ['referenz' => 'TEST-0']);
pruefe($lesen()['cent'] === 29900 && $lesen()['pruefen'] === 1, 'Nachträglicher Referenzkonflikt zählt nur die interne Zahlung');
Tenant::update('event_nachweise', $nr, ['referenz' => 'B-1']);
Tenant::update('event_nachweise', $nr, ['betrag_cent' => 10000, 'status' => 'teilzahlung']);
pruefe($lesen()['bezahlt'] === 1 && $lesen()['offen'] === 2 && $lesen()['cent'] === 39900, 'Teilzahlung ist kein zweiter Erfolg');
Tenant::update('event_nachweise', $nr, ['betrag_cent' => 39900, 'status' => 'bezahlt']);
Tenant::update('event_registrations', $r[2], ['bezahlt' => 1]);
pruefe($lesen()['pruefen'] === 1 && $lesen()['cent'] === 69800, 'Zahlungshäkchen allein ist kein Nachweis');
Tenant::update('event_registrations', $r[2], ['bezahlt' => 0, 'preis_cent' => 0]);
pruefe($lesen()['offen'] === 0 && $lesen()['bezahlt'] === 2, 'Kostenlose Teilnahme ist weder offen noch bezahlt');
Tenant::update('event_registrations', $r[2], ['preis_cent' => 29900]);
abgelehnt(fn() => Folgebericht::berechnen($fremd), 'Fremder Kurs gesperrt');
require __DIR__ . '/fixtures/browser.php';
try {
    $web = new PilotBrowser();
    $web->anmelden('leitung@example.invalid', $pw);
    $adresse = '/app/auswertung.php?kurs=' . $id;
    $html = $web->seite($adresse);
    pruefe(str_contains($html, '6 haben') && str_contains($html, 'Bruttozahlungen') && str_contains($html, '</html>'),
        'Bericht vollständig mit Zahlungsbereich');
    $html = $web->seite('/app/event.php?id=' . $id);
    pruefe(str_contains($html, 'B-1') && str_contains($html, 'Nachweis korrigieren') && str_contains($html, '</html>'),
        'Nachweisverwaltung für berechtigte Rolle');
    // Aktuelle, dynamisch angelegte Gruppe für den vollständigen Klärweg über HTTP.
    $ziel = kurs(['kursrolle' => 'platzreife', 'preis_cent' => 28900]);
    $kurs = ['kursrolle' => 'schnupperkurs', 'folgeziele' => [$ziel],
        'start' => date('Y-m-d 10:00:00', strtotime('-2 days')), 'ende' => date('Y-m-d 11:00:00', strtotime('-2 days'))];
    $a = kurs($kurs);
    $b = kurs($kurs);
    $teilnahmen = [];
    foreach ([$a, $b] as $quelle) {
        [$teilnahme] = gruppe($quelle, 1);
        $teilnahmen[$quelle] = $teilnahme;
        Tenant::update('event_registrations', $teilnahme, ['eingecheckt' => $kurs['start']]);
    }
    $reg = Events::anmelden($ziel, $kunden[0])[3];
    $pfad = '/app/auswertung.php?kurs=' . $a;
    pruefe(str_contains($web->seite($pfad), 'Diesem Kurs zuordnen'), 'Gleichstand erscheint im Arbeitsvorrat');
    $web->seite($pfad, ['anmeldung' => $reg]);
    pruefe(Folgebericht::berechnen($a)['gebucht'] === 1 && Folgebericht::berechnen($b)['gebucht'] === 0
        && (int) Tenant::find('event_registrations', $reg)['quelle_id'] === $teilnahmen[$a], 'Manuelle Zuordnung genau einmal');
    $web->seite('/app/event.php?id=' . $a);
    $daten = ['aktion' => 'nachweis', 'quelle_id' => $teilnahmen[$a], 'ziel_id' => $ziel, 'waehrung' => 'EUR',
        'referenz' => 'VORORT-42', 'status' => 'bezahlt', 'bezahlt_am' => Events::jetzt(), 'betrag' => '289'];
    $html = $web->seite('/app/event.php?id=' . $a, $daten);
    pruefe(str_contains($html, 'VORORT-42') && Folgebericht::berechnen($a)['cent'] === 28900, 'Interne Vor-Ort-Zahlung aus dem Büro belegt');
    $beleg = Tenant::one('event_nachweise', 'referenz = :r', ['r' => 'VORORT-42']);
    $html = $web->seite('/app/event.php?id=' . $a, ['nachweis_id' => $beleg['id'], 'status' => 'erstattet',
        'erstattet' => '289', 'grund' => 'Rückzahlung'] + $daten);
    pruefe(str_contains($html, 'bezahlt → erstattet') && Folgebericht::berechnen($a)['cent'] === 0, 'Korrektur aus dem Büro bereinigt Bericht');
    Tenant::update('users', $uid, ['rolle' => 'head_pro']);
    $html = $web->seite($adresse);
    pruefe(str_contains($html, '6 haben') && !str_contains($html, 'Bruttozahlungen') && !str_contains($html, '698,00')
        && !str_contains($html, '399,00') && !str_contains($html, '299,00') && str_contains($html, '</html>'), 'Head Pro ohne Beträge');
    $html = $web->seite('/app/event.php?id=' . $id);
    pruefe(!str_contains($html, 'Nachweis korrigieren') && !str_contains($html, 'B-1'), 'Kein Aktenzeichen ohne Finanzrecht');
    $web->seite('/app/event.php?id=' . $id, ['aktion' => 'nachweis', 'nachweis_id' => $nr, 'status' => 'storniert']);
    pruefe($web->status === 403 && Tenant::find('event_nachweise', $nr)['status'] === 'bezahlt', 'Kein Abgleich ohne Schreibrecht');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
