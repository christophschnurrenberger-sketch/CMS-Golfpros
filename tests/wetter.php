<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $pw = Util::token();
    $trainer = Tenant::insert('users',['name'=>'Leitung','rolle'=>'owner','email'=>'chef@example.invalid','passwort'=>Auth::hash($pw)]);
    $a = Tenant::insert('locations',['name'=>'Range']);
    $b = Tenant::insert('locations',['name'=>'Halle']);
    $tag = date('Y-m-d',strtotime('+1 week'));
    $basisTermin = ['trainer_id'=>$trainer,'location_id'=>$a,'start'=>"$tag 09:00:00",'ende'=>"$tag 09:50:00",
        'customer_id'=>$kunden[0],'titel'=>'Chippen'];
    Tenant::insert('availability',['user_id'=>$trainer, 'wochentag'=>(int) date('w',strtotime($tag))]);
    $paket = Tenant::insert('customer_packages',['customer_id'=>$kunden[0],'einheiten_gesamt'=>3]);
    [$stunde] = Bookings::buchen(['customer_package_id'=>$paket]+$basisTermin);
    $halle = Tenant::insert('bookings',['location_id'=>$b,'trainer_id'=>0,'titel'=>'Simulator']+$basisTermin);
    $pro = Tenant::insert('bookings',['titel'=>'Fitting','start'=>"$tag 10:00:00",'ende'=>"$tag 11:00:00"]+$basisTermin);
    $kurs = kurs(['location_id'=>$a,'start'=>"$tag 11:00:00",'ende'=>"$tag 13:00:00"]);
    gruppe($kurs,3);
    $web = new PilotBrowser();
    $web->anmelden('chef@example.invalid',$pw);
    $url = '/app/wetter.php?' . http_build_query(['ort'=>$a, 'datum'=>$tag,'von'=>'08:00','bis'=>'14:00']);
    $html = $web->seite($url);
    pruefe(str_contains($html,'Chippen') && str_contains($html,'Fitting') && !str_contains($html,'Simulator'),'Nur betroffener Standort im Zeitfenster');
    $felder = $web->felder();
    $post = ['aktion'=>'anwenden','wahl'=>["b$stunde"=>'absagen',"e$kurs"=>'absagen',"b$pro"=>'ersetzen'],
        'zeit'=>["b$pro"=>$tag.'T12:00']] + $felder;
    Tenant::insert('time_off', ['user_id'=>$trainer,'ganztags'=>0,'von'=>"$tag 11:30:00",'bis'=>"$tag 13:00:00"]);
    $html = $web->seite($url,$post);
    pruefe(str_contains($html,'Offen') && str_contains($html,'Erledigt') && Tenant::find('bookings',$pro)['start']==="$tag 10:00:00",
        'Konflikt lässt Ersatztermin offen, andere Vorgänge abgeschlossen');
    pruefe(Tenant::find('bookings',$halle)['status']==='bestaetigt' && Tenant::find('bookings',$stunde)['status']==='abgesagt'
        && !Tenant::count('reminders',"booking_id=:b AND status='geplant'",['b'=>$stunde]),'Indoor bleibt, alte Erinnerung verfällt');
    pruefe(Tenant::find('events',$kurs)['status']==='abgesagt' && stand($kurs)==='angemeldet,angemeldet,warteliste',
        'Kein Nachrücken bei Wetterabsage');
    $web->seite($url,$post);
    pruefe(Tenant::count('package_movements')===2 && Tenant::count('weather_drafts')===4
        && !Tenant::find('customer_packages',$paket)['einheiten_genutzt'],'Wiederholung ohne doppelte Gutschrift oder Entwürfe');
    $web->seite($url, ['aktion'=>'anwenden','wahl'=>["b$pro"=>'ersetzen'],'zeit'=>["b$pro"=>$tag.'T15:00']]+$felder);
    pruefe(Tenant::find('bookings',$pro)['start']==="$tag 15:00:00" && Tenant::count('weather_drafts')===5,
        'Geprüfter Ersatztermin mit eigenem Entwurf');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
