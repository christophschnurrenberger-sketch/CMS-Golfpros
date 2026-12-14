<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $id = schule('neustart');
    $pw = Util::token();
    $pro = Tenant::insert('users', ['name'=>'Alex Beispiel','rolle'=>'owner',
        'email'=>'neustart@example.invalid','passwort'=>Auth::hash($pw)]);
    $web = new PilotBrowser();
    $web->anmelden('neustart@example.invalid', $pw);
    $weg = '/app/onboarding.php';
    $seite = $web->seite('/app/');
    pruefe(str_contains($seite, 'Schritt 1 von 9'), 'Leeres Konto beginnt in der Einrichtung');
    $web->seite($weg, ['schritt'=>1,'typ'=>'pro']);
    $web->seite($weg, ['schritt'=>2,'name'=>'Golfschule Beispiel', 'email'=>'schule@example.invalid']);
    $web = new PilotBrowser();
    $web->anmelden('neustart@example.invalid', $pw);
    pruefe(str_contains($web->seite('/app/'),'Schritt 3 von 9')
        && str_contains($web->seite($weg.'?schritt=2'),'schule@example.invalid'), 'Neue Sitzung setzt nach den gespeicherten Angaben fort');
    $web->seite($weg, ['schritt'=>3,'name'=>'Übungsanlage','ort'=>'Testort']);
    $angebot = ['schritt'=>4,'l_name'=>['Putten lernen'],'l_dauer'=>[50],'l_preis'=>['55,00']];
    $web->seite($weg,$angebot);
    $web->seite($weg,$angebot);
    pruefe(Tenant::count('services') === 1, 'Wiederholung legt kein zweites Angebot an');
    $seite = $web->seite($weg.'?schritt=9');
    pruefe(str_contains($seite,'Arbeitszeiten einrichten') && str_contains($seite,'Anbieterangaben ergänzen')
        && !str_contains($seite,'Buchungsseite prüfen'), 'Fehlende Verfügbarkeit und Anschrift führen zur Korrektur');
    $zeiten = ['schritt'=>5,'von'=>'10:00','bis'=>'12:00','tage'=>[date('w',strtotime('+3 days'))]];
    $web->seite($weg,$zeiten);
    $alt = Tenant::all('availability');
    $web->seite($weg, ['bis'=>'09:00']+$zeiten);
    pruefe(count($alt)===1 && Tenant::all('availability') === $alt, 'Ungültiges Zeitfenster löscht keine gespeicherten Zeiten');
    $web->seite($weg,['schritt'=>6,'schwerpunkt'=>'allgemein']);
    $web->seite($weg,['schritt'=>7]);
    $seite = $web->seite($weg,['schritt'=>8, 'anschrift'=>"Golfweg 1\n12345 Testort"]);
    pruefe(str_contains($seite,'Putten lernen') && str_contains($seite,'10:00') && !str_contains($seite,'Anbieterangaben ergänzen')
        && preg_match('~href="([^"]*buchen.php[^"]+)"[^>]*>Buchungsseite prüfen~', $seite, $link), 'Erstes tatsächlich freies Angebot mit Link');
    $url = html_entity_decode($link[1]);
    $web->seite($weg,['schritt'=>9]);
    $start = Pages::startseite();
    pruefe($start && Tenant::count('pages','startseite=1')===1 && $start['status']==='veroeffentlicht', 'Eine veröffentlichte Startseite');
    Tenant::update('pages', (int) $start['id'], ['titel'=>'Von Hand ergänzt']);
    $seiten = Tenant::all('pages','',[],'id');
    $web->seite($weg.'?schritt=9');
    $web->seite($weg,['schritt'=>9]);
    pruefe($seiten === Tenant::all('pages','',[],'id'), 'Zweiter Abschluss erhält eigene Änderungen und Seitenanzahl');
    Tenant::insert('availability',['user_id'=>$pro, 'wochentag'=>date('w',strtotime('+5 days')),
        'von_min'=>840,'bis_min'=>960,'location_id'=>Tenant::one('locations')['id']]);
    $individuell = Tenant::all('availability','',[],'id');
    $web->seite($weg, $zeiten);
    pruefe(Tenant::all('availability','',[],'id')===$individuell, 'Erneute Einrichtung erhält individuelle Arbeitszeiten');
    $gast = new PilotBrowser();
    $seite = $gast->seite(str_replace($basis,'',$url));
    pruefe(str_contains($seite,'Putten lernen') && str_contains($seite,'name="start"'), 'Die angebotene Zeit ist öffentlich wählbar');
    preg_match('~<form[^>]*>[^<]*<input[^>]*name="w"[^>]*>.*?name="start" value="([^"]+)"~s', $seite, $zeit);
    $seite = $gast->seite('/buchen.php?w=neustart',['w'=>'neustart','service_id'=>Tenant::one('services')['id'],
        'trainer_id'=>$pro,'start'=>$zeit[1] ?? '']);
    preg_match_all('~<form\b[^>]*>.*?</form>~si', $seite, $formulare);
    $daten = [];
    foreach ($formulare[0] as $form) {
        if (!str_contains($form,'name="aktion" value="buchen"')) continue;
        preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $form, $felder);
        $daten = array_combine($felder[1],array_map('html_entity_decode',$felder[2]));
    }
    pruefe(!empty($daten['start']), 'Zeit ins Buchungsformular übernommen');
    sleep(2);
    $seite = $gast->seite('/buchen.php?w=neustart', $daten+['vorname'=>'Kim','nachname'=>'Test',
        'email'=>'neuergast@example.invalid','einwilligung'=>'1']);
    pruefe(str_contains($seite,'Dein Termin steht') && !str_contains($seite,'unterwegs')
        && Tenant::count('bookings')===1 && !Tenant::count('invoices') && !Tenant::count('payments'),
        'Echte lokale Gastbuchung ohne Rechnung, Zahlung oder Versandversprechen');
    pruefe(!is_file($ordner.'/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
