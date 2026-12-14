<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $id = kurs(['kapazitaet' => 8]);
    $url = '/app/event.php?id=' . $id;
    $ids = gruppe($id, 10);
    foreach (array_slice($ids, 2, 6) as $reg) Tenant::update('event_registrations', $reg, ['status' => 'angemeldet']);
    Tenant::update('event_registrations', $ids[9], ['status' => 'abgesagt']);
    $pw = Util::token();
    $uid = Tenant::insert('users', ['name' => 'Empfang', 'email' => 'team@example.invalid',
        'rolle' => 'assistant', 'passwort' => Auth::hash($pw)]);
    $web = new PilotBrowser();
    $web->anmelden('team@example.invalid', $pw);
    $web->seite("/app/kunde.php?id=" . $kunden[0]);
    $aktion = ['aktion' => 'checkin', 'zustand' => 'da'];
    $web->seite($url, $aktion + ['anmeldung_id' => $ids[0]]);
    pruefe($web->status === 403, 'Ansicht allein erlaubt keinen Check-in');
    $leitung = Tenant::insert('users', ['name' => 'Leitung', 'email' => 'leitung@example.invalid',
        'rolle' => 'owner', 'passwort' => Auth::hash($pw)]);
    $chef = new PilotBrowser();
    $chef->anmelden('leitung@example.invalid', $pw);
    $adresse = '/app/team.php';
    $chef->seite($adresse);
    $grant = ['aktion' => 'checkinrecht', 'id' => $uid, 'erlaubt' => 1];
    $chef->seite($adresse, $grant);
    $chef->seite($adresse, $grant);
    $rechte = Util::ausJson(Tenant::find('users', $uid)['rechte']);
    pruefe(($rechte['zusatz'] ?? []) === ['events.checkin'], 'Inhaber vergibt nur das einzelne Check-in-Recht');
    $web->seite($url);
    $chef->seite($adresse, ['erlaubt' => 0] + $grant);
    $web->seite($url, $aktion + ['anmeldung_id' => $ids[0]]);
    pruefe($web->status === 403, 'Entzug durch den Inhaber greift sofort');
    $chef->seite($adresse, $grant);
    $web->seite($url);
    foreach (array_slice($ids, 0, 6) as $reg) {
        $web->seite($url, $aktion + ['anmeldung_id' => $reg]);
    }
    pruefe(str_contains($web->html, '6 von 8 da') && str_contains($web->html, '1 auf Warteliste')
        && !str_contains($web->html, 'als bezahlt'), '6 von 8, keine Finanzaktion für Empfang');
    $fest = '2025-01-01 10:00:00';
    Tenant::update('event_registrations', $ids[0], ['eingecheckt' => $fest]);
    $falsch = gruppe(kurs(), 1)[0];
    foreach ([$ids[0], $ids[8], $ids[9], $falsch] as $reg) $web->seite($url, $aktion + ['anmeldung_id' => $reg]);
    pruefe(Tenant::count('event_registrations', 'eingecheckt IS NOT NULL') === 6
        && Tenant::find('event_registrations', $ids[0])['eingecheckt'] === $fest, 'Falsche Gruppe, wartend, abgesagt und Wiederholung wirkungslos');
    $korrektur = ['aktion' => 'checkin', 'zustand' => 'offen', 'anmeldung_id' => $ids[0]];
    $web->seite($url, $korrektur);
    pruefe(!empty(Tenant::find('event_registrations', $ids[0])['eingecheckt']), 'Einzelrecht erlaubt keine Korrektur');
    Tenant::update('users', $uid, ['rolle' => 'head_pro']);
    $web->seite($url);
    $web->seite($url, $korrektur);
    pruefe(str_contains($web->html, '5 von 8 da') && Tenant::count('audit_log',
        "objekt = 'event_registration' AND beschreibung = 'da → offen'") === 1, 'Korrektur mit Protokoll');
    Tenant::update('users', $uid, ['rechte' => Util::json(['entzogen' => ['events.checkin']])]);
    $web->seite($url, $aktion + ['anmeldung_id' => $ids[0]]);
    pruefe($web->status === 403, 'Individueller Entzug bleibt wirksam');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
