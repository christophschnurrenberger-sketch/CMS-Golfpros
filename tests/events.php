<?php
require __DIR__ . '/fixtures/pilot.php';

$id = kurs();
[$a, $b, $c, $d] = gruppe($id);
Events::abmelden($a, $id);
pruefe(stand($id) === 'abgesagt,angemeldet,angemeldet,warteliste', 'Nur C rückt nach');
Events::abmelden($a, $id);
pruefe(Events::belegt($id) === 2 && Tenant::count('communications') === 1,
    'Zweite Abmeldung von A lässt D warten und erzeugt keine weitere Zusage');
Events::abmelden($c, $id);
pruefe(stand($id) === 'abgesagt,angemeldet,abgesagt,angemeldet' && Tenant::count('communications') === 2,
    'Nach C rückt D nach');
$id = kurs();
[$a, $b, $c] = gruppe($id);
Events::abmelden($c, $id);
pruefe(stand($id) === 'angemeldet,angemeldet,abgesagt,warteliste' && Tenant::count('communications') === 2,
    'Absage von der Liste gibt keinen Platz frei');
Events::abmelden($a, kurs());
Events::abmelden($a, $fremd);
pruefe(Events::belegt($id) === 2, 'Falscher Kurs und fremde Schule ändern nichts');
foreach (['abgesagt','abgeschlossen','laeuft','geplant'] as $status) {
    $id = kurs(['status' => $status]);
    [$a] = gruppe($id);
    Events::abmelden($a, $id);
    pruefe(Events::belegt($id) === 1, "$status ohne Nachrücken");
}
$id = kurs();
[$a] = gruppe($id, 2);
pruefe(str_contains(Events::abmelden($a, $id), 'wieder frei'), 'Meldung bei leerer Warteliste');
for ($i = 1; $i <= 3; $i++) {
    $id = kurs();
    [$a] = gruppe($id);
    $vor = Tenant::count('communications');
    parallel($id, [$a, $a], 'ab');
    pruefe(stand($id) === 'abgesagt,angemeldet,angemeldet,warteliste'
        && Tenant::count('communications') === $vor + 1, "Parallel $i · eine Absage, eine Nachricht");
}
$id = kurs();
gruppe($id);
abgelehnt(fn() => Events::speichern(['kapazitaet' => 1], $id), 'Kapazität nicht unter Belegung');
for ($i = 1; $i <= 3; $i++) {
    foreach (['warteliste', 'ausgebucht', 'erfasst'] as $fall) {
        $id = kurs(['kapazitaet' => 1, 'warteliste' => (int) ($fall !== 'ausgebucht')]);
        $antworten = parallel($id, [$kunden[0], $kunden[$fall === 'erfasst' ? 0 : 1]], 'an');
        $status = array_column($antworten, 2);
        pruefe(in_array('angemeldet', $status, true) && in_array($fall, $status, true)
            && Events::belegt($id) === 1 && count(Events::anmeldungen($id, 'warteliste')) === (int) ($fall === 'warteliste'),
            "Parallel $i · letzter Platz und $fall");
    }
}
foreach (['abgeschlossen','abgesagt','geplant','laeuft'] as $status) {
    pruefe(Events::anmelden(kurs(['status' => $status]), $kunden[0])[2] === 'ungueltig', "$status gesperrt");
}
pruefe(Events::anmelden(kurs(), $fremdkunde)[2] === 'ungueltig', 'Fremder Kunde gesperrt');
function bestellung(int $event, int $kunde): int
{
    $produkt = Tenant::insert('products', ['name' => 'Camp', 'art' => 'event', 'ref_id' => $event]);
    return Commerce::bestellen([['titel' => 'Camp', 'product_id' => $produkt,
        'preis_cent' => 3900, 'menge' => 1]], ['customer_id' => $kunde]);
}
$id = kurs(['kapazitaet' => 1]);
$kauf = bestellung($id, $kunden[0]);
pruefe(Events::anmelden($id, $kunden[0], $kauf)[2] === 'ungueltig', 'Offene Bestellung ist keine Bezahlung');
$anzahl = Tenant::count('communications');
abgelehnt(static function () use ($kauf) {
    DB::transaktion(static function () use ($kauf) {
        Commerce::alsBezahlt($kauf);
        throw new DomainException('Zurückrollen');
    });
}, 'Kauf zurückgerollt');
pruefe(Events::belegt($id) === 0 && Tenant::count('communications') === $anzahl
    && !Tenant::count('payments') && !Tenant::count('invoices'), 'Kein Platz, Beleg oder Auftrag nach Rollback');
Commerce::alsBezahlt($kauf);
Commerce::alsBezahlt($kauf);
$konflikt = bestellung($id, $kunden[1]);
Commerce::alsBezahlt($konflikt);
Commerce::alsBezahlt($konflikt);
pruefe(Events::belegt($id) === 1 && Tenant::count('communications') === $anzahl + 1
    && Tenant::count('payments') === 2 && Tenant::count('invoices') === 2
    && Tenant::count('order_items', "platzstatus = 'klaeren'") === 1, 'Zwei Zahlungen, ein Platz, ein Klärfall');
foreach ([true, false] as $identisch) {
    $id = kurs(['kapazitaet' => 1]);
    $eins = bestellung($id, $kunden[0]);
    $zwei = $identisch ? $eins : bestellung($id, $kunden[1]);
    $zahlungen = Tenant::count('payments');
    $rechnungen = Tenant::count('invoices');
    $nachrichten = Tenant::count('communications');
    parallel($id, [$eins, $zwei], 'kauf');
    $anzahl = $identisch ? 1 : 2;
    pruefe(Events::belegt($id) === 1 && Tenant::count('payments') === $zahlungen + $anzahl
        && Tenant::count('invoices') === $rechnungen + $anzahl && Tenant::count('communications') === $nachrichten + 1
        && Tenant::count('order_items', "event_id = :e AND platzstatus = 'klaeren'", ['e' => $id]) === $anzahl - 1,
        $identisch ? 'Gleichzeitige Meldung desselben Kaufs einmal wirksam' : 'Zwei gleichzeitige Käufe, nur eine Platzzusage');
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
