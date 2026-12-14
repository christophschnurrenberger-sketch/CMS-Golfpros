<?php
/** Lokaler SQLite-Wiederanlauf mit eigener Installation und künstlichen Privatdateien. */
ob_start();
require __DIR__ . '/fixtures/pilot.php';
if ($socket || Config::get('mail.transport') !== 'keiner') throw new RuntimeException('Nur isoliert mit SQLite ausführen.');

$ziel = $ordner . '/ziel';
mkdir($ziel, 0700);
try {
    foreach ([$ws=>$kunden[0],$andere=>$fremdkunde] as $schule=>$person) {
        Tenant::setzen($schule);
        $user[$schule] = Tenant::insert('users',['name'=>'Leitung','rolle'=>'owner','email'=>'chef'.$schule.'@example.invalid']);
        $datei = 'privat-'.$schule.'.bin';
        file_put_contents($ordner.'/'.$datei,random_bytes(1000));
        Tenant::insert('documents',['customer_id'=>$person,'pfad'=>$datei]);
        Tenant::insert('bookings',['customer_id'=>$person,'start'=>'2027-01-05 13:15:00','ende'=>'2027-01-05 14:15:00']);
        Invoices::erstellen([['titel'=>'Training','menge'=>1,'preis_cent'=>9900]],['customer_id'=>$person]);
    }
    $start = hrtime(true);
    DB::pdo()->exec('VACUUM INTO ' . DB::pdo()->quote($ordner . '/sicherung.sqlite'));
    copy($ordner.'/sicherung.sqlite',$ziel.'/test.sqlite');
    foreach (glob($ordner.'/privat-*.bin') as $pfad) copy($pfad,$ziel.'/'.basename($pfad));
    $neu = new PDO('sqlite:'.$ziel.'/test.sqlite');
    pruefe($neu->query('PRAGMA integrity_check')->fetchColumn() === 'ok','SQLite-Kopie intakt');
    foreach ([$ws=>$kunden[0],$andere=>$fremdkunde] as $schule=>$person) {
        $daten = $neu->query("SELECT d.pfad,i.summe_cent,b.start FROM customers c JOIN documents d
            ON c.workspace_id=d.workspace_id AND c.id=d.customer_id JOIN invoices i
            ON c.workspace_id=i.workspace_id AND c.id=i.customer_id JOIN bookings b
            ON c.workspace_id=b.workspace_id AND c.id=b.customer_id WHERE c.workspace_id=$schule AND c.id=$person")
            ->fetchAll(PDO::FETCH_ASSOC);
        $datei = 'privat-'.$schule.'.bin';
        pruefe(count($daten) === 1 && $daten[0]['summe_cent'] == 9900 && $daten[0]['start'] === '2027-01-05 13:15:00'
            && $daten[0]['pfad'] === $datei && hash_file('sha256',$ziel.'/'.$datei) === hash_file('sha256',$ordner.'/'.$datei),
            'Schule '.$schule.' · Akte, Termin, Beleg und private Datei wiederhergestellt');
    }
    echo 'Lokale Sicherung, Kopie und Kontrolle in '.round((hrtime(true)-$start)/1000000,1)." ms\n";
    $neu = null;
} finally {
    foreach (glob($ziel.'/*') as $datei) unlink($datei);
    rmdir($ziel);
}

$pw = Util::token();
DB::insert('betreiber',['name'=>'Testleitung','email'=>'zentrale@example.invalid','passwort'=>Auth::hash($pw)]);
pruefe(Betreiber::anmelden('zentrale@example.invalid',$pw) === true,'Synthetische Testzentrale');
pruefe(Support::starten($ws,'Schule Ost')[0] && Support::pruefen()['user_id'] === $user[$ws], 'Support für Ost');
pruefe(Support::starten($andere,'Schule West')[0] && $_SESSION['gp_user'] === $user[$andere]
    && DB::int("SELECT COUNT(*) FROM betreiber_log WHERE aktion='SUPPORT_SESSION_ENDED' AND instanz_id=:w",['w'=>$ws])===1,
    'Wechsel nach West beendet die erste Sitzung');
$_SESSION['gp_support']['bis'] = time()-1;
pruefe(Support::pruefen() === null && !isset($_SESSION['gp_user']) && !Support::aktiv()
    && DB::int("SELECT COUNT(*) FROM betreiber_log WHERE aktion='SUPPORT_SESSION_ENDED' AND instanz_id=:w",['w'=>$andere])===1,
    'Ablauf beendet den zweiten Kontext und wird protokolliert');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
ob_end_flush();
