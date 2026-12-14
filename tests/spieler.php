<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $pw = Util::token();
    $pro = Tenant::insert('users', ['email' => 'pro@example.invalid', 'rolle' => 'owner', 'passwort' => Auth::hash($pw)]);
    $abmelden = Util::token();
    foreach ([0,1] as $n) {
        $token = Util::token();
        Tenant::update('customers', $kunden[$n], ['portal_token' => $token, 'abmelde_token' => $n === 0 ? $abmelden : Util::token()]);
        $spieler[$n] = new PilotBrowser();
        $spieler[$n]->seite('/portal/?w=ost&t=' . $token);
    }
    $a = $spieler[0];
    $b = $spieler[1];
    $web = new PilotBrowser();
    $web->anmelden('pro@example.invalid', $pw);
    $web->seite('/portal/?w=ost&t=' . $token);
    $web->seite('/portal/?abmelden=1&t=' . $token);
    pruefe(str_contains($web->seite('/app/'), 'Tagesplan') && str_contains($web->seite('/portal/'), 'name="passwort"'),
        'Abmeldung trennt den Spieler und erhält den Pro');
    pruefe(str_contains($web->seite('/portal/?w=ost&t=' . $abmelden), 'neuen Link'), 'Abmeldeschlüssel öffnet kein Portal, Wiederherstellung erklärt');
    $tag = date('Y-m-d',strtotime('+3 days'));
    $leistung = Tenant::insert('services', ['name' => 'Probelektion']);
    Tenant::insert('availability', ['user_id' => $pro, 'wochentag' => (int) date('w', strtotime($tag))]);
    $paket = Tenant::insert('customer_packages', ['name' => 'Sommerpaket', 'customer_id' => $kunden[0], 'einheiten_gesamt' => 3]);
    $buchung = ['service_id' => $leistung, 'datum' => $tag, 'start' => $tag . ' 09:00:00'];
    $inhalt = $a->seite('/portal/?ansicht=buchen&' . http_build_query($buchung));
    pruefe(str_contains($inhalt, 'Sommerpaket') && str_contains($inhalt, 'name="customer_package_id"')
        && !str_contains($inhalt, 'name="email"'), 'Bestätigung ohne erneute Stammdaten mit konkretem Paket');
    $a->seite('/portal/?ansicht=buchen', $buchung + ['aktion' => 'buchen','trainer_id' => $pro,'customer_package_id' => $paket]);
    $buch = Tenant::one('bookings','customer_id=:k',['k' => $kunden[0]]);
    pruefe($buch && $buch['customer_package_id'] == $paket, 'Bestätigtes Paket verwendet');
    $id = (int) $buch['id'];
    $pfad = '/app/buchung.php?id=' . $id;
    $uebung = Tenant::insert('exercises', ['titel' => 'Zehn Putts', 'beschreibung' => 'Mit zwei Tees ein Tor bilden.']);
    $web->seite($pfad);
    $inhalt = $web->seite($pfad, ['aktion' => 'aufgabe', 'uebung' => $uebung, 'ziel' => 'Rhythmus halten']);
    pruefe(str_contains($inhalt, 'Vorschau') && str_contains($inhalt, 'Rhythmus halten')
        && !str_contains($a->seite('/portal/?ansicht=training'), 'Zehn Putts'), 'Nur Pro sieht Entwurf und Vorschau');
    $aufgabe = Tenant::one('training_tasks', 'booking_id=:b', ['b' => $id]);
    $web->seite($pfad, ['aktion'=>'teilen','aufgabe'=>$aufgabe['id']]);
    Tenant::update('exercises', $uebung, ['titel' => 'Geänderte Vorlage']);
    pruefe(str_contains($a->seite('/portal/'), 'Zehn Putts') && !str_contains($b->seite('/portal/'), 'Zehn Putts'), 'Freigegebene Kopie nur beim zugeordneten Spieler');
    $ziel = '/portal/?ansicht=training';
    $versuch = ['aktion'=>'ergebnis','aufgabe'=>$aufgabe['id'],'treffer'=>7,'versuche'=>10,'meter'=>'2,5','kennung'=>Util::token()];
    $a->seite($ziel);
    $b->seite($ziel);
    $b->seite($ziel, $versuch);
    $a->seite($ziel, ['treffer'=>11] + $versuch);
    pruefe(Tenant::count('training_attempts') === 0, 'Fremder Spieler und ungültiger Zähler abgewiesen');
    $a->seite($ziel, $versuch);
    $a->seite($ziel, $versuch);
    $a->seite($ziel, ['treffer'=>8,'versuche'=>20,'meter'=>'5','kennung'=>Util::token()] + $versuch);
    $inhalt = $web->seite($pfad);
    pruefe(Tenant::count('training_attempts') === 2 && str_contains($inhalt, '7 von 10 · 70 % · 2,5 m')
        && str_contains($inhalt, '8 von 20 · 40 % · 5 m'), 'Nenner, Quote, Entfernung und Doppelklick stimmen');
    $name = 'probe-' . bin2hex(random_bytes(6)) . '.mp4';
    $privat = GP_ROOT . '/data/privat';
    if (!is_dir($privat)) mkdir($privat, 0700, true);
    $datei = $privat . '/' . $name;
    file_put_contents($datei, 'TESTVIDEO');
    $bild = $datei . '.jpg';
    file_put_contents($bild,'TESTBILD');
    $video = Tenant::insert('videos', ['vorschau'=>'data/privat/'.$name.'.jpg','customer_id'=>$kunden[0], 'datei'=>'data/privat/' . $name]);
    $analyse = Videos::analyseSpeichern(['video_id'=>$video, 'customer_id'=>$kunden[0], 'pro_analyse'=>'Sichtbarer Tipp',
        'marker_ms'=>1250, 'uebung_id'=>$uebung, 'privat'=>'Nur intern', 'ai_analyse'=>'Interner Vorschlag']);
    $abruf = '/datei.php?art=video&id=' . $video;
    pruefe($a->seite($abruf) !== 'TESTVIDEO' && $a->status === 404, 'Videoentwurf bleibt privat');
    $seite = '/app/videoanalyse.php?analyse=' . $analyse;
    $web->seite($seite);
    $web->seite($seite, ['aktion'=>'freigeben']);
    $inhalt = $a->seite($ziel);
    pruefe(str_contains($inhalt,'Sichtbarer Tipp') && !str_contains($inhalt,'Nur intern') && !str_contains($inhalt,'Interner Vorschlag')
        && $a->seite($abruf) === 'TESTVIDEO', 'Freigabe zeigt Video und freigegebenen Text');
    pruefe($b->seite($abruf) !== 'TESTVIDEO' && $b->status === 404, 'Andere Person trotz gemeinsamer Mailadresse ausgeschlossen');
    $poster = $abruf . '&vorschau=1';
    pruefe($a->seite($poster)==='TESTBILD' && $b->seite($poster)!=='TESTBILD' && str_contains($inhalt,'#t=1.25')
        && str_contains($inhalt,'Geänderte Vorlage'), 'Vorschaubild, Zeitmarker und freigegebene Übung');
    $web->seite($seite, ['aktion'=>'widerrufen']);
    pruefe($a->seite($poster)!=='TESTBILD' && $a->status === 404,'Widerruf sperrt Vorschau');
    pruefe($a->seite($abruf) !== 'TESTVIDEO' && $a->status === 404
        && !str_contains($a->seite($ziel),'Sichtbarer Tipp'), 'Widerruf sperrt Datei und Portalansicht');
    Tenant::einstellungSetzen('module', ['bookings']);
    pruefe(!str_contains($a->seite($ziel), 'Zehn Putts'), 'Entzogenes Trainingsmodul wirkt auch bei Direktaufruf');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    if (isset($bild) && is_file($bild)) unlink($bild);
    if (isset($datei) && is_file($datei)) unlink($datei);
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
