<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $pw = Util::token();
    $trainer = Tenant::insert('users',['name'=>'Pro Serie','rolle'=>'owner','email'=>'chef@example.invalid','passwort'=>Auth::hash($pw)]);
    $ort = Tenant::insert('locations',['name'=>'Übungsgrün']);
    $tage = [];
    foreach ([1,2,3,4,5] as $i) $tage[$i] = date('Y-m-d',strtotime("+$i weeks"));
    Tenant::insert('availability',['user_id'=>$trainer,'location_id'=>$ort,'wochentag'=>(int) date('w',strtotime($tage[1]))]);
    $e = kurs(['titel'=>'Platzreife am Grün','kursrolle'=>'platzreife','trainer_id'=>$trainer,'location_id'=>$ort,
        'start'=>$tage[1].' 10:00:00','ende'=>$tage[1].' 12:00:00','buchungsweg'=>'vorort','storno'=>'24 h','ort_text'=>'Grün 1']);
    $web = new PilotBrowser();
    $web->anmelden('chef@example.invalid',$pw);
    $neu = $web->seite('/app/events.php');
    pruefe(str_contains($neu, 'name="location_id"') && str_contains($neu, 'selected>Übungsgrün')
        && str_contains($neu, 'selected>Pro Serie'), 'Einziger Standort und angemeldeter Trainer vorausgewählt');
    $url = '/app/event.php?id='.$e;
    $web->seite($url);
    $daten = ['aktion'=>'reihe', 'tag2'=>$tage[2],'tag3'=>$tage[3],'tag4'=>$tage[4]];
    $stopp = Tenant::insert('bookings',['trainer_id'=>$trainer,'start'=>$tage[3].' 11:00:00','ende'=>$tage[3].' 12:00:00']);
    $html = $web->seite($url,$daten);
    pruefe(str_contains($html,'Termin 3') && !Tenant::count('event_sessions'), 'Konflikt am dritten Tag lässt Einzelveranstaltung unverändert');
    Tenant::delete('bookings',$stopp);
    $web->seite($url,$daten);
    $teile = Kursreihe::teile($e);
    pruefe(count($teile)===3, 'Vier Kurstage einschließlich Haupttermin');
    abgelehnt(fn()=>kurs(['trainer_id'=>$trainer,'start'=>$tage[1].' 11:00:00','ende'=>$tage[1].' 13:00:00']),
        'Zweites Event während des Haupttermins abgelehnt');
    abgelehnt(fn()=>kurs(['trainer_id'=>$trainer,'start'=>$tage[2].' 11:00:00','ende'=>$tage[2].' 13:00:00']),
        'Zweites Event während eines Kurstages abgelehnt');
    $gast = new PilotBrowser();
    $html = $gast->seite('/event.php?w=ost&id='.$e);
    pruefe(str_contains($html, Util::datum($tage[4])) && str_contains($html, 'Gesamtpreis')
        && substr_count(EventGast::kalender(Tenant::find('events',$e)),'BEGIN:VEVENT') === 4,'Gast sieht alle Termine, Ort, Gesamtpreis und Kalendereinträge');
    $kunde = $kunden[0];
    [$okPlatz] = Events::anmelden($e,$kunde);
    $anmeldung = Events::anmeldungen($e)[0];
    pruefe($okPlatz && Events::belegt($e) === 1 && (int) $anmeldung['preis_cent'] === 3900,'Ein Gesamtpreis, eine Belegung');
    $html = $web->seite($url);
    pruefe(substr_count($html,'name="teilnahme"')===3 && str_contains($html,'data-anwesenheit'), 'Vier getrennte Anwesenheitsstände');
    $teil = (int) $teile[0]['id'];
    $web->seite($url,['aktion'=>'teilnahme','teil'=>$teil,'teilnahme'=>$anmeldung['id'],'stand'=>'da']);
    $vier = $teile[2]['id'];
    $web->seite($url,['aktion'=>'verschieben','teil'=>$vier,'tag'=>$tage[5]]);
    pruefe(Tenant::find('event_sessions',$vier)['start'] === $tage[5].' 10:00:00'
        && Tenant::one('event_attendance')['stand']==='da' && !Events::anmeldungen($e)[0]['eingecheckt'], 'Vierten Termin verschieben, alte Anwesenheit erhalten');
    $web->seite($url,['aktion'=>'verschieben','teil'=>$teil,'tag'=>$tage[4]]);
    pruefe(Tenant::find('event_sessions',$teil)['start'] === $tage[2].' 10:00:00','Erfassten Termin vor Verschieben geschützt');
    $html = $web->seite('/app/?datum='.$tage[5]);
    pruefe(str_contains($html,'Platzreife am Grün'), 'Weiterer Kurstag im Tagesplan');
    foreach (['tag', 'woche', 'monat'] as $ansicht) {
        $pfad = '/app/kalender.php?ansicht='.$ansicht.'&datum='.$tage[5].'&trainer='.$trainer.'&ort=';
        $html = $web->seite($pfad.$ort);
        pruefe(str_contains($html, $url.'#kursreihe') && !str_contains($html, 'data-verschiebbar')
            && !str_contains($web->seite($pfad.'99999'), $url.'#kursreihe'), 'Kurstermin mit eigenem Link und Standortfilter im Kalender · '.$ansicht);
    }
    $html = $web->seite('/app/wetter.php?ort='.$ort.'&datum='.$tage[5]);
    pruefe(str_contains($html, 'Platzreife am Grün · Kurstag 4') && str_contains($html, '#kursreihe')
        && !str_contains($html, 'name="wahl['), 'Verschobener Kurstag im Wetterfenster mit Link zur Einzelprüfung');
    $s = Tenant::insert('services',['name'=>'Einzelstunde','location_id'=>$ort]);
    pruefe(!in_array($tage[5].' 10:00:00',array_column(Bookings::freieZeiten($s,$tage[5]),'start'),true), 'Einzelstunde während Pflichttermin blockiert');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
