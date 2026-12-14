<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $pw = Util::token();
    $team = [];
    foreach (['owner', 'trainer'] as $rolle) {
        $team[$rolle] = Tenant::insert('users', ['name' => ucfirst($rolle) . ' Beispiel',
            'rolle' => $rolle, 'email' => $rolle . '@example.invalid', 'passwort' => Auth::hash($pw)]);
    }
    $tag = date('Y-m-d', strtotime('+2 day'));
    $platz = Tenant::insert('locations', ['name' => 'Range Ost']);
    $basisTermin = ['start' => $tag . ' 10:00:00', 'ende' => $tag . ' 10:50:00',
        'location_id' => $platz, 'customer_id' => $kunden[0], 'preis_cent' => 98765];
    foreach ($team as $rolle => $tid) {
        $ids[$rolle] = Tenant::insert('bookings', $basisTermin + ['trainer_id' => $tid, 'titel' => 'Lektion ' . $rolle]);
    }
    Tenant::insert('bookings', $basisTermin + ['trainer_id' => $team['trainer'], 'titel' => 'Gestrichen', 'status' => 'abgesagt']);
    Notify::senden('payment', 'Zahlung Testhonorar', '987,65 €');
    $url = '/app/?datum=' . $tag;
    $web = new PilotBrowser();
    $web->anmelden('trainer@example.invalid', $pw);
    $html = $web->seite($url . '&trainer=' . $team['owner']);
    pruefe(str_contains($html, 'Tagesplan') && str_contains($html, 'Lektion trainer') && str_contains($html, 'Range Ost')
        && !str_contains($html, 'Lektion owner') && !str_contains($html, 'Gestrichen'), 'Trainer sieht nur eigene aktive Termine');
    foreach ([$url, $url . '&ansicht=zahlen'] as $pfad) {
        $inhalt = $web->seite($pfad);
        pruefe(!str_contains($inhalt, 'Testhonorar') && !str_contains($inhalt, '987,65')
            && !str_contains($inhalt, 'Umsatz heute'), 'Keine Zahlungswerte in Dashboard und Glocke');
    }
    Tenant::insert('services', ['name'=>'Lektion', 'preis_cent'=>98765]);
    Tenant::insert('payments', ['customer_id'=>$kunden[0], 'betrag_cent'=>98765, 'status'=>'bezahlt']);
    foreach (['/app/buchungen.php','/app/kalender.php?datum='.$tag,'/app/buchung.php?id='.$ids['trainer'],
            '/app/buchung.php?id=neu&datum='.$tag,'/app/kunde.php?id='.$kunden[0],'/app/kunden.php'] as $pfad) {
        $inhalt = $web->seite($pfad);
        pruefe($web->status === 200 && !str_contains($inhalt,'987,65') && !str_contains($inhalt,'Umsatz gesamt')
            && !str_contains($inhalt,'data-preis='), 'Keine Finanzdaten im HTML von ' . $pfad);
    }
    $chef = new PilotBrowser();
    $chef->anmelden('owner@example.invalid', $pw);
    $html = $chef->seite($url);
    pruefe(str_contains($html, 'Lektion owner') && str_contains($html, 'Lektion trainer')
        && str_contains($html, 'Testhonorar'), 'Leitung hat Gruppenübersicht und Zahlungshinweis');
    $html = $chef->seite($url . '&trainer=' . $team['trainer']);
    pruefe(!str_contains($html, 'Lektion owner') && str_contains($html, 'Lektion trainer')
        && str_contains($html, 'datum=' . $tag), 'Trainerfilter mit erhaltenem Datum');
    $html = $chef->seite('/app/?datum=' . date('Y-m-d', strtotime('+100 days')));
    pruefe(str_contains($html, 'Keine Termine') && str_contains($html, 'Termin anlegen'), 'Leerer Tag bietet nächste Aktion');
    pruefe(str_contains($chef->seite('/app/?ansicht=zahlen'), 'Umsatz heute'), 'Bisherige Kennzahlen bleiben erreichbar');
    pruefe(!is_file($ordner . '/fehler.log'), 'Kein Serverfehler');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
