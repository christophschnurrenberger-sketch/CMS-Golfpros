<?php
$webhookTest = bin2hex(random_bytes(32));
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
function kaufen(int $kunde, int $produkt): int {
    return Commerce::bestellen([['titel'=>'Training', 'preis_cent'=>3900, 'product_id'=>$produkt, 'menge'=>1]],
        ['customer_id'=>$kunde, 'quelle'=>'website']);
}
function meldung(int $id, string $nummer, array $werte=[], string $typ='checkout.session.completed'): array {
    return ['id'=>'evt_' . $nummer,'type'=>$typ,'livemode'=>false, 'data'=>['object'=>$werte + [
        'id'=>'cs_test_' . $id, 'object'=>'checkout.session','mode'=>'payment','status'=>'complete',
        'payment_status'=>'paid','payment_intent'=>'pi_' . $id,'client_reference_id'=>(string) $id,
        'amount_total'=>3900, 'currency'=>'eur','metadata'=>['workspace_id'=>(string) Tenant::id(),'order_id'=>(string) $id],
    ]]];
}
function zustellen(array $nachricht, bool $richtig=true): int {
    global $basis,$webhookTest;
    $zeit = time();
    $body = json_encode($nachricht, JSON_THROW_ON_ERROR);
    $hash = hash_hmac('sha256', "$zeit.$body", $richtig ? $webhookTest : 'ungueltig');
    $ch = curl_init($basis . '/webhook.php');
    curl_setopt_array($ch, [CURLOPT_POSTFIELDS=>$body, CURLOPT_HTTPHEADER=>["Stripe-Signature: t=$zeit,v1=$hash",
        'Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
}
try {
    $vorlage = Tenant::insert('packages', ['name'=>'Testpaket','einheiten'=>5]);
    $produkt = Tenant::insert('products', ['art'=>'paket','ref_id'=>$vorlage]);
    $offen = kaufen($kunden[0], $produkt);
    Stripe::checkout($offen, '/lokal', '/abbruch');
    pruefe(Tenant::find('orders',$offen)['status'] === 'offen' && !Tenant::count('payments'), 'Ohne Zahlungsschlüssel kein fingierter Erfolg');
    $kauf = kaufen($kunden[1], $produkt);
    Checkout::verbinden($kauf, 'cs_test_' . $kauf);
    $erfolg = meldung($kauf,'ok');
    pruefe(zustellen($erfolg,false) === 400, 'Falsche Signatur verworfen');
    foreach ([['payment_status'=>'unpaid'],['amount_total'=>3901],['currency'=>'usd'],['id'=>'cs_test_999'],
              ['client_reference_id'=>'unpassend'],['metadata'=>['workspace_id'=>$andere,'order_id'=>$kauf]]] as $i=>$wert) {
        pruefe(zustellen(meldung($kauf,'fehler_' . $i, $wert)) === 200 && !Tenant::count('payments'), 'Nicht belegte Zahlung abgewiesen ' . $i);
    }
    zustellen(['account'=>'acct_fremd'] + meldung($kauf, 'konto'));
    pruefe(!Tenant::count('customer_packages') && !Tenant::count('invoices'), 'Kein Guthaben oder Beleg für falsches Konto');
    Tenant::update('products',$produkt,['ref_id'=>0]);
    $zweite = meldung($kauf,'spaet',[],'checkout.session.async_payment_succeeded');
    parallel($kauf,[json_encode($zweite),json_encode($erfolg)],'stripe');
    pruefe(zustellen($erfolg) === 200 && zustellen($zweite) === 200, 'Wiederholung quittiert');
    zustellen(meldung($kauf,'fehlgeschlagen',[],'checkout.session.async_payment_failed'));
    $rg = Tenant::one('invoices','order_id=:o',['o'=>$kauf]);
    pruefe(Tenant::find('orders',$kauf)['status'] === 'bezahlt' && Tenant::count('payments') === 1,'Genau ein Zahlungseingang bleibt erhalten');
    pruefe($rg && Tenant::count('invoices') === 1 && Tenant::one('payments','order_id=:o',['o'=>$kauf])['invoice_id'] == $rg['id'], 'Genau ein verknüpfter Beleg');
    pruefe(Tenant::count('customer_packages') === 1 && Tenant::one('customer_packages','order_id=:o',['o'=>$kauf])['package_id'] == $vorlage, 'Bestelltes Paket trotz späterer Produktänderung');
    pruefe(Tenant::count('notifications', "kategorie='payment' AND titel LIKE 'Zahlung eingegangen%'") === 1, 'Genau ein Zahlungshinweis');
    foreach ([[1000,'eur',1000],[2000,'usd',1000],[5000,'eur',1000],[3900,'eur',3900],[2000,'eur',3900]] as $i=>[$wert,$waehrung,$soll]) {
        $fall = meldung($kauf, 'refund_'.$i, ['object'=>'charge','amount'=>3900,'amount_refunded'=>$wert,
            'currency'=>$waehrung], 'charge.refunded');
        zustellen($fall);
        zustellen($fall);
        $auftrag = Tenant::find('orders',$kauf);
        pruefe((int) $auftrag['erstattet_cent'] === $soll && $auftrag['summe_cent']-$auftrag['erstattet_cent'] === 3900-$soll
            && Tenant::count('invoices') === 1 && Tenant::count('payments') === 1, 'Erstattung und Saldo · Fall ' . $i);
    }
    pruefe(Tenant::count('checkout_events',"ergebnis='teilweise_erstattet'") === 1
        && Tenant::count('checkout_events',"ergebnis='erstattung_pruefen'") === 1, 'Teil- und Vollerstattung getrennt protokolliert');
    $event = kurs(['kapazitaet'=>1]);
    $angebot = Tenant::insert('products', ['art'=>'event','ref_id'=>$event]);
    $a = kaufen($kunden[2], $angebot);
    $b = kaufen($kunden[3], $angebot);
    Checkout::reservieren($a);
    Checkout::verbinden($a,'cs_test_' . $a);
    pruefe(Events::freiePlaetze(Tenant::find('events',$event)) === 0, 'Reservierung sperrt den letzten Platz');
    abgelehnt(fn()=>Checkout::reservieren($b), 'Keine zweite Reservierung');
    Tenant::updateWhere('event_holds', ['bis_utc'=>'2000-01-01 12:10:00'],'order_id=:o',['o'=>$a]);
    pruefe(Events::freiePlaetze(Tenant::find('events',$event)) === 1, 'Fristablauf gibt ohne Wartung frei');
    Checkout::reservieren($b);
    Checkout::verbinden($b,'cs_test_' . $b);
    zustellen(meldung($b,'b'));
    zustellen(meldung($a,'a'));
    zustellen(meldung($a,'a'));
    Commerce::alsBezahlt($a);
    $plaetze = Events::anmeldungen($event);
    pruefe(count($plaetze) === 1 && $plaetze[0]['customer_id'] == $kunden[3], 'B behält die einzige Zusage');
    pruefe(Tenant::count('order_items', "order_id=:o AND platzstatus='klaeren'", ['o'=>$a]) === 1
        && Tenant::count('notifications',"titel='Zahlung eingegangen, Platz prüfen'") === 1, 'Verspätete Zahlung A hat genau einen Klärfall');
    $gast = new PilotBrowser();
    $url = '/kaufen.php?w=ost&erfolg=1&bestellung=' . $a;
    $gast->seite($url);
    pruefe($gast->status === 404, 'Bestellnummer allein verrät keinen Zahlungsstand');
    $html = $gast->seite($url . '&nachweis=' . Checkout::rueckkehr($a));
    pruefe(str_contains($html, 'Schule prüft deinen Platz') && Tenant::count('payments') === 3, 'Rückkehr zeigt Konflikt ohne neue Zahlung');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
