<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $id = kurs(['buchungsweg' => 'vorort', 'kursrolle' => 'schnupperkurs', 'kapazitaet' => 1,
        'storno' => 'Bis einen Tag vorher kostenfrei.']);
    $url = '/event.php?w=ost&id=' . $id;
    $block = Renderer::block(['typ' => 'events', 'daten' => ['anzahl' => 10]]);
    pruefe(str_contains($block, 'Platz auswählen') && str_contains($block, 'w=ost&amp;id=' . $id), 'Eventblock führt zur eigenen Schule');
    $gast = new PilotBrowser();
    $gast2 = new PilotBrowser();
    $gast2->seite($url);
    $alt = $gast2->felder();
    $html = $gast->seite($url);
    pruefe(str_contains($html, 'Schule ost') && str_contains($html, '39,00') && str_contains($html, 'Range West')
        && str_contains($html, '</html>'), 'Schule, Ort und Preis vor der Buchung');
    pruefe(str_contains($html, 'name="kurswunsch"') && !preg_match('/name="kurswunsch"[^>]*checked/', $html), 'Kontaktwunsch freiwillig und leer');
    $daten = ['vorname' => 'Mira', 'nachname' => 'Beispiel', 'email' => 'familie@example.invalid', 'einwilligung' => 1];
    $post = $gast->felder() + $daten;
    $vorher = Tenant::find('customers', $kunden[0]);
    pruefe(str_contains($gast->seite($url, $post), 'Platz bestätigt'), 'Gast bucht verbindlich');
    pruefe(str_contains($gast->seite($url), 'Platz bestätigt') && Events::belegt($id) === 1,
        'Bestätigung bleibt nach Reload erhalten');
    $ics = $gast->seite($url . '&kalender=1');
    pruefe(str_contains($ics, 'BEGIN:VEVENT') && str_contains($ics, 'Range West') && !str_contains($ics, 'familie@'),
        'Kalender nur für den bestätigten Gast ohne personenbezogene Daten');
    $gast->seite($url);
    $gast->seite($url, $post);
    $reg = Events::anmeldungen($id)[0];
    $person = Tenant::find('customers', (int) $reg['customer_id']);
    pruefe(Tenant::count('customers') === 11 && !$person['newsletter'] && $person['vorname'] === 'Mira'
        && Tenant::find('customers', $kunden[0]) === $vorher, 'Keine fremde Kundenakte geändert, kein Newsletter, keine Dublette');
    $html = $gast2->seite($url, $alt + $daten);
    pruefe(str_contains($html, 'Warteliste') && str_contains($html, 'Mira') && !Events::anmeldungen($id, 'warteliste'),
        'Alte Vorschau erzwingt neue Entscheidung und behält Eingaben');
    $html = $gast2->seite($url, $gast2->felder() + $daten);
    pruefe(str_contains($html, 'Du stehst auf der Warteliste') && !str_contains($html, 'Platz bestätigt')
        && count(Events::anmeldungen($id, 'warteliste')) === 1, 'Warteliste ohne Zusage');
    pruefe(!str_contains($gast2->seite($url . '&kalender=1'), 'BEGIN:VEVENT'), 'Kein Kalender für Wartende');
    $frei = kurs(['buchungsweg' => 'vorort', 'kursrolle' => 'schnupperkurs', 'preis_cent' => 0, 'storno' => 'Jederzeit']);
    $weg = '/event.php?w=ost&id=' . $frei;
    $gast->seite($weg);
    $html = $gast->seite($weg, $gast->felder() + $daten + ['kurswunsch' => 1]);
    pruefe(str_contains($html, 'Platzreife-Wunsch zurücknehmen') && Tenant::count('consents', "typ = 'platzreife_email'") === 1,
        'Gastwunsch nur für diese Teilnahme');
    $html = $gast->seite($weg, ['aktion' => 'widerruf']);
    pruefe(str_contains($html, 'Wunsch zurückgenommen') && Tenant::count('consents', "typ = 'platzreife_email'") === 2, 'Rücknahme ohne Konto');
    $gast->seite('/event.php?w=west&id=' . $id);
    pruefe($gast->status === 404, 'Andere Schule erhält keine Anmeldung');
    Tenant::einstellungSetzen('module', Module::KERN);
    $gast->seite($url);
    pruefe($gast->status === 404, 'Abgeschaltetes Modul sperrt den direkten Zugriff');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne PHP-Fehler');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
