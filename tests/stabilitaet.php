<?php
/**
 * Regressionen im Zusammenspiel der Fachbereiche.
 * Nur lokale Wegwerf-Schulen aus der vorhandenen Testumgebung.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/tests/fixtures/pilot.php';
if (Config::get('mail.transport') !== 'keiner' || KI::verfuegbar()) exit(1);

function messung(string $name, array $werte): void
{
    global $ok;
    $soll = [
        'TP-18'=>[true,true],
        'TP-20'=>($werte['Version']??'')==='Anna'?['Anna',200,true,'Fassung Anna',true,true]:['Bert',409,false,'Fassung Anna',false,true],
        'TP-21'=>[true,false,'/site.php?w=ost&s=pruefseite',200,true,true],
        'TP-22'=>isset($werte['getrennte_Akten'])?[2]:[true,0],
        'TP-26'=>[$werte['Abschluss']??0,100,200],
        'TP-27'=>isset($werte['Gesamt'])?[84,62]:[62,1,'pruefen'],
        'TP-28'=>['regeln',1,0],
        'TP-30'=>[39600,39600,39600],
        'TP-31'=>isset($werte['Art'])?[$werte['Art'],$werte['Bestand'],$werte['Bestand']]:[0,0,21,true],
        'TP-36'=>[24000,258000,48000,210000,51600],
        'TP-37'=>[['13,6','13.6'],['13.6','13.6'],['',''],['0','0.0'],['PR','PR'],['+2,1','+2.1'],['2,1','2.1']],
    ];
    pruefe(array_values($werte)===$soll[$name],$name.' '.json_encode($werte, JSON_UNESCAPED_UNICODE));
}

require GP_ROOT . '/tests/fixtures/browser.php';
try {
    // Beide öffnen denselben Stand. B hat beim Speichern die Änderung von A nicht gesehen.
    $hero = Bloecke::neu('hero');
    $hero['daten']['titel'] = 'Altstand';
    $alt = ['id'=>'alt001', 'typ'=>'bestand_unbekannt', 'daten'=>['text'=>'Erhalten']];
    $seite = Pages::speichern(['titel'=>'Pruefseite','slug'=>'pruefseite','art'=>'seite',
        'status'=>'veroeffentlicht','bloecke'=>Util::json([$hero,$alt])]);
    $pw = Util::token();
    $hash = Auth::hash($pw);
    $browser = [];
    foreach (['Anna','Bert'] as $name) {
        $email = strtolower($name) . '@example.invalid';
        Tenant::insert('users', ['email'=>$email,'rolle'=>'owner','passwort'=>$hash,'name'=>$name]);
        $web = $browser[$name] = new PilotBrowser();
        $web->anmelden($email,$pw);
        $inhalt = $web->seite('/app/seite.php?id=' . $seite);
        if (!str_contains($inhalt,'Altstand') || !preg_match('/window\.gpCsrf\s*=\s*"([^"]+)"/',$inhalt,$m)) {
            throw new RuntimeException('Editor oder gleicher Startstand fehlt.');
        }
        $csrf[$name] = $m[1];
        pruefe(preg_match('/data-version="([0-9]+)"/', $inhalt, $version) === 1, 'Editor liefert Versionsnummer');
        $stand[$name] = $version[1];
    }
    foreach ($browser as $name=>$web) {
        $antwort = $web->seite('/app/bauen.php',['version'=>$stand[$name],'_csrf'=>$csrf[$name], 'aktion'=>'speichern',
            'seite'=>$seite,'block'=>$hero['id'],'f_titel'=>'Fassung ' . $name]);
        $block = Baukasten::laden($seite)[1];
        $sichtbar = (new PilotBrowser())->seite('/site.php?w=ost&s=pruefseite');
        messung('TP-20', ['Version'=>$name,'HTTP'=>$web->status,'ok'=>json_decode($antwort,true)['ok'] ?? false,
            'gespeichert'=>$block[0]['daten']['titel'],'direkt_sichtbar'=>str_contains($sichtbar,'Fassung ' . $name),
            'Altblock_unveraendert'=>($block[1] ?? null)===$alt]);
    }
    Training::standardUebungenAnlegen();
    $planSeite = '/app/trainingsplan.php?id=neu&kunde='.$kunden[0];
    $web->seite($planSeite);
    foreach (['verwerfen','uebernehmen'] as $aktion) {
        $vorschau = $web->seite($planSeite, ['aktion'=>'ki_entwurf','customer_id'=>$kunden[0],
            'vorgabe'=>'Putten auf zwei Meter','wochen'=>1,'pro_woche'=>1]);
        pruefe(str_contains($vorschau,'Als privaten Entwurf speichern') && !Tenant::count('training_plans'),
            'TP-28 · Vorschau ohne Speicherung');
        $web->seite($planSeite, ['aktion'=>$aktion,'kennung'=>$web->felder()['kennung'],'customer_id'=>$fremdkunde]);
    }
    $entwurf = Tenant::one('training_plans','id>0');
    pruefe($entwurf['status'] === 'entwurf' && $entwurf['customer_id'] == $kunden[0] && Tenant::count('plan_items') > 0
        && !Tenant::count('plan_assignments'), 'TP-28 · Bestätigte Fassung bleibt privat und an die Akte gebunden');
    $import = '/app/handicap.php';
    $web->seite($import);
    $csv = "Name;Email;HCP;Datum\nA Beispiel;familie@example.invalid;+2,1;2025-01-02";
    foreach ([1,2] as $nr) {
        $inhalt = $web->seite($import,['aktion'=>'vorschau','csv'=>$csv]);
        pruefe(str_contains($inhalt,'Auswahl übernehmen') && str_contains($inhalt,'B Beispiel')
            && Tenant::count('performance_entries') === $nr-1, 'TP-37 · Manuelle Zuordnung, Vorschau ohne Änderung');
        $web->seite($import,['aktion'=>'import','wahl'=>[$kunden[1]],'kennung'=>$web->felder()['kennung']]);
    }
    pruefe(Tenant::count('performance_entries')===1 && Tenant::find('customers',$kunden[1])['hcp']==='+2.1'
        && Tenant::find('customers',$kunden[0])['hcp']==='', 'TP-37 · Wiederholung ohne zweite Historie');
    $alt = Handicap::vorschau(str_replace('2025-01-02','2024-01-01',$csv));
    abgelehnt(fn()=>Handicap::uebernehmen($alt,[$kunden[1]]),'TP-37 · Älterer Import ändert den Stand nicht');
    abgelehnt(fn()=>Handicap::uebernehmen($alt,[$fremdkunde]),'TP-37 · Fremde Kundennummer abgewiesen');
    $woche = $web->seite('/app/kalender.php?ansicht=woche&datum=' . date('Y-m-d',strtotime('+100 days')));
    messung('TP-18',['leere_Woche'=>str_contains($woche,'Kein Termin in diesem Zeitraum'),
        'Einstieg'=>str_contains($woche,'Termin anlegen')]);

    $angebot = kurs(['titel'=>'Samstagsgruppe','buchungsweg'=>'vorort','kapazitaet'=>1,'storno'=>'24 Stunden vorher']);
    $block = ['typ'=>'events','daten'=>['anzahl'=>6]];
    $vorher = Renderer::block($block);
    Events::speichern(['titel'=>'Wochenendgruppe'],$angebot);
    $danach = Renderer::block($block);
    $gast = new PilotBrowser();
    Pages::speichern(['titel'=>'Nicht freigegeben','slug'=>'privatprobe','status'=>'entwurf']);
    $xml = $gast->seite('/sitemap.php?w=ost');
    if (!preg_match('~<loc>(.*?)</loc>~',$xml,$m)) throw new RuntimeException('Sitemap leer.');
    $pfad = parse_url(html_entity_decode($m[1]));
    $ziel = $pfad['path'] . '?' . ($pfad['query'] ?? '');
    $seiteAusMap = $gast->seite($ziel);
    messung('TP-21',['Block_aktuell'=>str_contains($vorher,'Samstagsgruppe') && str_contains($danach,'Wochenendgruppe'),
        'Entwurf_in_Sitemap'=>str_contains($xml,'privatprobe'),'Sitemap_Pfad'=>$ziel,
        'Status'=>$gast->status,'richtiger_Inhalt'=>str_contains($seiteAusMap,'Fassung Anna'),
        'Canonical_beim_Direktaufruf'=>str_contains($sichtbar,'rel="canonical"')]);
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}

$ids = [];
foreach (['Kind A','Kind B'] as $name) {
    $lead = Leads::speichern(['name'=>$name,'email'=>'familie@example.invalid']);
    $id = Leads::zuKunde($lead);
    $ids[] = $id;
    messung('TP-22', ['Wiederholung_gleiche_Akte'=>Leads::zuKunde($lead)===$id,
        'Newsletter'=>(int)Tenant::find('customers',$id)['newsletter']]);
}
messung('TP-22', ['getrennte_Akten'=>count(array_unique($ids))]);

$familie = Leads::speichern(['name'=>'Anfrage für A','email'=>'familie@example.invalid','notiz'=>'Nur intern']);
$profil = Tenant::find('customers',$kunden[1]);
abgelehnt(fn()=>Leads::zuKunde($familie,$fremdkunde),'TP-22 · Fremde Akte abgewiesen');
pruefe(Leads::zuKunde($familie,$kunden[1]) === $kunden[1] && Leads::zuKunde($familie,$kunden[0]) === $kunden[1]
    && Tenant::find('customers',$kunden[1]) === $profil && !str_contains(Util::json(Customers::export($kunden[1])),'Nur intern'),
    'TP-22 · Gewählte Familienakte bleibt unverändert, interne Notiz bleibt intern');
$kunde = $kunden[0];
$kurs = Courses::speichern(['titel'=>'Theorie']);
$lektion = Tenant::insert('course_lessons',['course_id'=>$kurs,'titel'=>'Theorieprobe']);
$teilnahme = Courses::einschreiben($kurs,$kunde);
foreach ([1,2] as $nr) {
    Courses::lektionAbschliessen($teilnahme,$lektion);
    messung('TP-26',['Abschluss'=>$nr,'Prozent'=>Courses::fortschrittBerechnen($teilnahme),
        'Punkte'=>Gamification::stand($kunde)['xp']]);
}

$reise = ['titel'=>'Trainingsreise','start'=>date('Y-m-d',strtotime('+90 days')),
    'ende'=>date('Y-m-d',strtotime('+97 days')),'preis_cent'=>120000,'anzahlung_cent'=>24000,
    'plaetze'=>8,'extras'=>Util::json([['name'=>'Extra','preis_cent'=>18000,'je'=>'buchung']])];
$wahl = ['reisende'=>[['name'=>'A','golfer'=>1],['name'=>'B','golfer'=>1]],'extras'=>[1]];
$rechnung = Trips::berechnen($reise,$wahl);
messung('TP-36',['Festbetrag_pro_Person'=>24000,'Gesamt'=>$rechnung['summe'],
    'Anzahlung'=>$rechnung['anzahlung'],'Rest'=>$rechnung['rest'],'Soll_20_Prozent'=>intdiv($rechnung['summe'],5)]);
$reiseId = Trips::speichern(['anzahlung_prozent'=>20]+$reise);
$kalkulation = Trips::berechnen(Tenant::find('trips',$reiseId), $wahl);
pruefe([$kalkulation['summe'],$kalkulation['anzahlung'],$kalkulation['rest']] === [258000,51600,206400],
    'TP-36 · Anzahlung auf Gesamtpreis einschließlich Extras');
[$anmeldung] = Trips::anmelden($reiseId,$wahl+['customer_id'=>$kunde,'email'=>'familie@example.invalid']);
if (!$anmeldung) throw new RuntimeException('Reiseanmeldung fehlt.');

for ($i=1; $i<=41; ++$i) {
    $tag = date('Y-m-d',strtotime("-$i days"));
    Tenant::insert('bookings',['customer_id'=>$kunde,'start'=>$tag.' 09:00:00','ende'=>$tag.' 10:00:00']);
    if ($i<=21) {
        $rid = Invoices::erstellen([['titel'=>'Training','menge'=>1,'preis_cent'=>1000]],['customer_id'=>$kunde,'datum'=>$tag]);
        Invoices::alsBezahlt($rid);
    }
}
$export = Customers::export($kunde);
foreach (['bookings'=>'buchungen','invoices'=>'rechnungen','payments'=>'zahlungen'] as $tabelle=>$teil) {
    messung('TP-31',['Art'=>$teil,'Bestand'=>Tenant::count($tabelle,'customer_id=:k',['k'=>$kunde]),
        'Export'=>count($export[$teil])]);
}
Customers::loeschen($kunde);
Customers::loeschen($kunde);
messung('TP-31',['Reiseanmeldung_mit_Kundenbezug'=>Tenant::count('trip_signups','customer_id=:k',['k'=>$kunde]),
    'Lektionsfortschritt_ohne_Einschreibung'=>Tenant::count('lesson_progress','enrollment_id=:i',['i'=>$teilnahme]),
    'Belege_erhalten'=>Tenant::count('invoices'),'andere_Schule_unveraendert'=>DB::int(
        'SELECT COUNT(*) FROM customers WHERE workspace_id=:w AND id=:i',['w'=>$andere,'i'=>$fremdkunde])===1]);

Training::standardUebungenAnlegen();
$vorherPlaene = Tenant::count('training_plans');
$vorschlag = KI::trainingsplan('Putten aus zwei Metern',1,1);
messung('TP-28',['Modus'=>KI::modus(),'Einheiten'=>count($vorschlag['einheiten'][1] ?? []),
    'gespeicherte_Plaene'=>Tenant::count('training_plans') - $vorherPlaene]);

$versand = schule('post');
for ($i=1; $i<=84; ++$i) {
    $adressen[$i] = Tenant::insert('customers',['nachname'=>sprintf('Test%03d',$i),'newsletter'=>(int)($i<=62),
        'email'=>"test$i@example.invalid",'abmelde_token'=>Util::token()]);
}
$kampagne = Campaigns::speichern(['name'=>'Probe','betreff'=>'Probe','bloecke'=>'[]']);
messung('TP-27',['Gesamt'=>Tenant::count('customers'),'Empfaenger'=>count(Campaigns::empfaenger($kampagne))]);
pruefe(Campaigns::vorschau($kampagne)['ausgeschlossen']===22, 'TP-27 · 22 eindeutige Ausschlüsse');
Campaigns::versenden($kampagne,1);
Tenant::update('customers',$adressen[1],['newsletter'=>0]);
Campaigns::versenden($kampagne,100);
messung('TP-27',['lokale_Versuche'=>Tenant::count('communications'),
    'Versuch_Person_2'=>Tenant::count('communications','customer_id=:k',['k'=>$adressen[2]]),
    'Kampagnenstatus'=>Tenant::find('campaigns',$kampagne)['status']]);

$zweite = Campaigns::speichern(['name'=>'Test 2','betreff'=>'Probe','bloecke'=>'[]']);
Campaigns::versenden($zweite,1);
Tenant::update('customers',$adressen[3],['newsletter'=>0]);
Tenant::update('customers',$adressen[4],['email'=>'neu@example.invalid']);
Tenant::update('customers',$adressen[1],['newsletter'=>1]);
Campaigns::versenden($zweite,100);
Campaigns::versenden($zweite,100);
pruefe(Tenant::count('communications') === 121 && Tenant::count('campaign_deliveries',
    "campaign_id=:i AND status='ausgeschlossen'", ['i'=>$zweite]) === 2,
    'TP-27 · Keine nachträgliche Erweiterung, erneute Übergabe oder Sendung an abgemeldete und geänderte Adressen');

$auto = Tenant::insert('automations',['name'=>'Probe','ausloeser'=>'booking_created','status'=>'aktiv']);
Automations::schrittHinzufuegen($auto,'email',['betreff'=>'Termin','text'=>'Hallo']);
foreach ([6,7] as $i) {
    $id = Tenant::insert('bookings',['customer_id'=>$adressen[$i],'start'=>'2027-01-03 12:00:00','ende'=>'2027-01-03 13:00:00']);
    $bezug = ['customer_id'=>$adressen[$i],'booking_id'=>$id];
    Automations::ausloesen('booking_created',$bezug);
    Automations::ausloesen('booking_created',$bezug);
}
Tenant::update('bookings',$id,['start'=>'2027-01-03 13:00:00']);
parallel(0,[0,0],'automatik');
Automations::laufen();
pruefe(Tenant::count('automation_runs') === 2 && Tenant::count('automation_runs',"status='pruefen'") === 1
    && Tenant::count('automation_runs',"status='abgebrochen'") === 1 && Tenant::count('communications')===122,
    'TP-17 · Parallele Aufrufe, keine alte Terminmail und kein Neuversand bei unklarer Übergabe');

function vertrag(int $schule, string $dauer, int $preis, int $tage): void
{
    Abos::beginnen($schule,'academy',['status'=>$dauer==='test'?'test':'aktiv','laufzeit'=>$dauer,
        'preis_cent'=>$preis,'beginn'=>date('Y-m-d 00:00:00',strtotime("$tage days")),
        'test_bis'=>null,'notiz'=>'Test'],'Katalogprüfung');
}
foreach ([$andere,$ws,$versand] as $schule) vertrag($schule,'monat',9900,-1);
vertrag(schule('jahr'),'jahr',118800,-1);
$ohneGebuehr = Plattformzahlen::uebersicht()['vertragswert'];
vertrag(schule('test'),'test',0,-1);
// Einmaliger, synthetischer Rechnungssatz ohne Abo und ohne Datei.
DB::insert('betreiber_rechnungen',['instanz_id'=>$ws,'status'=>'bezahlt','nummer'=>'Test-Einrichtung',
    'notiz'=>'Einrichtung','brutto_cent'=>25000,'datum'=>Util::jetzt()]);
$wert = Plattformzahlen::uebersicht()['vertragswert'];
vertrag($ws,'monat',19900,30);
messung('TP-30',['ohne_Test_und_Einrichtung'=>$ohneGebuehr,'heute'=>$wert,'heute_nach_Wechsel_in_30_Tagen'=>Plattformzahlen::uebersicht()['vertragswert']]);
DB::update('abos',['beginn'=>Util::jetzt()],"workspace_id=:w AND status='geplant'",['w'=>$ws]);
Abos::aktivierenFaellige();
Abos::aktivierenFaellige();
pruefe(Plattformzahlen::uebersicht()['vertragswert']===49600, 'TP-30 · Wechsel am Stichtag genau einmal wirksam');
messung('TP-37', array_map(static fn($v)=>[$v, Util::hcpNormal($v)],['13,6','13.6','','0','PR','+2,1','2,1']));

echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
