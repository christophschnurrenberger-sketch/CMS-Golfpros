<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $teile = Util::verteilen(10000,[1,1,1]);
    pruefe($teile === [3334,3333,3333], 'Centgenaue Verteilung mit stabilem Rest');
    foreach ($teile as $i=>$wert) {
        $buchungen[] = Tenant::insert('bookings',['customer_id'=>$kunden[0], 'titel'=>'Training',
            'start'=>date('Y-m-d 10:00:00',strtotime("+$i days")), 'ende'=>date('Y-m-d 10:50:00',strtotime("+$i days")),
            'preis_cent'=>$wert]);
    }
    $antworten = parallel(0,[$buchungen[0],$buchungen[0]],'beleg');
    $ids = array_filter(array_column($antworten,0));
    pruefe(count($ids) === 1 && Tenant::count('invoices') === 1,'Gleichzeitige Abrechnung derselben Stunde ergibt einen Beleg');
    $id = reset($ids);
    parallel(0,array_slice($buchungen,1),'beleg');
    $rg = Tenant::all('invoices');
    pruefe(count(array_unique(array_column($rg,'nummer'))) === 3 && array_sum(array_column($rg,'summe_cent')) === 10000,
        'Parallele Rechnungen behalten eindeutige Nummern und die Gesamtsumme');
    $pdf = Belege::rechnung($id)->ausgabe();
    $export = Invoices::buchungssaetze('2000-01-01','2100-01-01');
    pruefe((int) round(array_sum(array_column($export,'brutto'))*100)===10000
        && str_contains($pdf,'33,34'), 'PDF-Position und Summe im Buchhaltungsexport');
    Tenant::update('bookings',$buchungen[0],['preis_cent'=>1]);
    pruefe($pdf === Belege::rechnung($id)->ausgabe(), 'Identisches PDF nach Preisänderung');
    pruefe(Tenant::one('invoice_items','invoice_id=:i',['i'=>$id])['summe_cent'] == 3334, 'Preisänderung lässt Rechnung unverändert');
    pruefe(Invoices::alsBezahlt($id,1000) && !Invoices::alsBezahlt($id,1000) && !Tenant::find('bookings',$buchungen[0])['bezahlt'],
        'Wiederholung einer Teilzahlung bleibt ohne Effekt auf offenen Termin');
    parallel($id, [1,2], 'ausgleich');
    pruefe(Tenant::sum('payments','betrag_cent') === 3334 && Tenant::count('payments') === 2
        && Tenant::find('bookings',$buchungen[0])['bezahlt'],'Paralleler Ausgleich erfasst nur den Rest');
    $korrektur = Invoices::stornieren($id);
    pruefe($korrektur && !Invoices::stornieren($id) && Tenant::find('invoices',$korrektur)['summe_cent'] == -3334,
        'Genau eine verknüpfte Korrektur mit Gegenbetrag');
    $pw = Util::token();
    Tenant::insert('users',['name'=>'Büro','rolle'=>'owner','email'=>'chef@example.invalid','passwort'=>Auth::hash($pw)]);
    $web = new PilotBrowser();
    $web->anmelden('chef@example.invalid',$pw);
    foreach ($rg as $beleg) {
        $text = number_format($beleg['summe_cent']/100,2,',','');
        pruefe(str_contains($web->seite('/app/rechnung.php?id='.$beleg['id']),$text)
            && str_contains(Belege::rechnung((int) $beleg['id'])->ausgabe(),$text),
            'Gleicher Betrag in Rechnung und PDF · ' . $text);
    }
    $bestellung = Commerce::bestellen([['titel'=>'Training','preis_cent'=>4500,'menge'=>1]],
        ['customer_id'=>$kunden[1],'zahlungsart'=>'ueberweisung']);
    $url = '/app/zahlungen.php';
    pruefe(str_contains($web->seite($url),'name="referenz"'),'Offene Überweisung in der Zahlungsübersicht');
    $daten = ['aktion'=>'ueberweisung','bestellung'=>$bestellung,'betrag'=>'45,00','waehrung'=>'EUR',
        'referenz'=>'TEST-001','datum'=>Util::heute()];
    foreach ([['waehrung'=>'USD'],['betrag'=>'4,50'],['datum'=>'2036-02-31'],['referenz'=>'']] as $fehler) {
        $web->seite($url,$fehler+$daten);
        pruefe(Tenant::count('manual_receipts') === 0,'Falsche Überweisungsangabe abgewiesen · ' . array_key_first($fehler));
    }
    $web->seite($url,$daten);
    $web->seite($url,$daten);
    pruefe(Tenant::count('manual_receipts') === 1 && Tenant::count('payments','order_id=:o',['o'=>$bestellung]) === 1
        && Tenant::count('invoices','order_id=:o',['o'=>$bestellung]) === 1, 'Überweisung mit Zahlungsbezug genau einmal gebucht');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
