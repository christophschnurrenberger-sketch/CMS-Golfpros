<?php
require __DIR__ . '/fixtures/pilot.php';

foreach (['2027-03-28 02:30:00', '2027-10-31 02:30:00'] as $zeit) {
    abgelehnt(fn() => Events::ortszeit($zeit), 'Keine stille Zeitverschiebung ' . $zeit);
}
$alt = kurs();
Schema::migrate();
Events::speichern(['titel' => 'Neuer Titel'], $alt);
$workshop = Tenant::find('events', $alt);
pruefe($workshop['kursrolle'] === 'neutral' && $workshop['art'] === 'workshop'
    && $workshop['titel'] === 'Neuer Titel', 'Workshop bleibt neutral und editierbar');
$platz = ['kursrolle' => 'platzreife', 'buchungsweg' => 'vorort', 'storno' => 'Bis 24 Stunden vorher kostenfrei.',
    'start' => date('Y-m-d 10:00:00', strtotime('+21 days')), 'ende' => date('Y-m-d 17:00:00', strtotime('+21 days'))];
$eins = kurs($platz);
$zwei = kurs($platz);
$quelle = kurs(['kursrolle' => 'schnupperkurs', 'folgeziele' => [$zwei, $eins]]);
$start = Tenant::find('events', $quelle);
pruefe($start['kursrolle'] === 'schnupperkurs' && Util::ausJson((string) $start['folgeziele'], []) === [$zwei, $eins],
    'Geordnete Folgeangebote');
foreach ([$quelle, $fremd, $alt, kurs(['start' => '2020-01-01 09:00:00','ende' => '2020-01-01 10:00:00'] + $platz)] as $falsch) {
    abgelehnt(fn() => Events::speichern(['folgeziele' => [$falsch]], $quelle), "Unzulässiges Ziel $falsch");
}
Events::speichern(['status' => 'abgesagt'], $eins);
pruefe(count(Events::ziele($start)) === 1 && count(Events::ziele($start, true)) === 2, 'Deaktiviertes Ziel nur intern');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
