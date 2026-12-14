<?php
/** Gemeinsame, lesende Sicht auf Einzeltermine und Kurse in Schulzeit. */
final class Tagesplan
{
    /** Termine im Kalenderraster. Bei mehrtägigen Kursen je sichtbarem Tag ein Ausschnitt. */
    public static function kalender(string $von, string $bis, int $trainer, int $ort): array
    {
        if (Auth::rolle() === 'trainer') $trainer = Auth::id();
        $ab = $von . ' 00:00:00';
        $ende = $bis . ' 23:59:59';
        $termine = [];
        if (Auth::darf('modul.bookings') && Auth::darf('bookings.view')) {
            $termine = Bookings::zeitraum($ab, $ende,
                ['trainer'=>$trainer, 'location'=>$ort, 'mit_abgesagt'=>true]);
        }
        if (!Auth::darf('modul.events') || !Auth::darf('events.view')) return $termine;
        $wo = 'workspace_id=:w AND start<=:bis AND ende>:ab';
        $p = ['w'=>Tenant::id(), 'ab'=>$ab, 'bis'=>$ende];
        if ($trainer > 0) {
            $wo .= ' AND trainer_id=:t';
            $p['t'] = $trainer;
        }
        if ($ort > 0) {
            $wo .= ' AND location_id=:o';
            $p['o'] = $ort;
        }
        foreach (['events', Kursreihe::KALENDER] as $tabelle) {
            $teil = $tabelle === Kursreihe::KALENDER ? 'nummer' : 'NULL AS nummer';
            foreach (DB::all("SELECT id,titel,start,ende,trainer_id,location_id,status,ort_text,$teil
                    FROM $tabelle WHERE $wo", $p) as $e) {
                $e['event_url'] = '/app/event.php?id=' . (int) $e['id'] . ($e['nummer'] ? '#kursreihe' : '');
                $e['zusatz'] = $e['nummer'] ? 'Kurstag ' . $e['nummer'] : (trim($e['ort_text']) ?: 'Event');
                $e += ['customer_id'=>0, 'service_id'=>0, 'teilnehmer'=>0, 'preis_cent'=>0, 'interne_notiz'=>''];
                $start = max($e['start'], $ab);
                while ($start < $e['ende'] && $start <= $ende) {
                    $morgen = (new DateTimeImmutable(substr($start, 0, 10)))->modify('+1 day')->format('Y-m-d 00:00:00');
                    $termine[] = ['start'=>$start, 'ende'=>min($e['ende'], $morgen)] + $e;
                    $start = $morgen;
                }
            }
        }
        usort($termine, static fn($a,$b)=>[$a['start'],$a['id']] <=> [$b['start'],$b['id']]);
        return $termine;
    }

    public static function laden(string $tag, int $trainer, int $ort, string $monat): array
    {
        $jetzt = Events::jetzt();
        $heute = substr($jetzt, 0, 10);
        $datum = DateTimeImmutable::createFromFormat('!Y-m-d', $tag);
        if (!$datum || $datum->format('Y-m-d') !== $tag || $tag < '1900-01-01' || $tag > '2100-12-31') {
            $tag = $heute;
            $datum = new DateTimeImmutable($tag);
        }
        $erster = DateTimeImmutable::createFromFormat('!Y-m-d', $monat . '-01');
        if (!$erster || $erster->format('Y-m') !== $monat || $monat < '1900-01' || $monat > '2100-12') {
            $erster = $datum->modify('first day of this month');
        }
        $personen = Tenant::all('users', "aktiv = 1 AND rolle IN ('owner','admin','head_pro','trainer')", [], 'name', spalten: 'id,name');
        $team = array_column($personen, 'name', 'id');
        if (Auth::rolle() === 'trainer') $team = [Auth::id() => Auth::name()];
        $trainer = Auth::rolle() === 'trainer' ? Auth::id() : (isset($team[$trainer]) ? $trainer : 0);
        $orte = array_column(Tenant::all('locations', 'aktiv = 1', [], 'name', spalten: 'id,name'), 'name', 'id');
        $ort = isset($orte[$ort]) ? $ort : 0;
        $beginn = $erster->modify('monday this week');
        $liste = [];
        $tage = [];
        $ab = $tag . ' 00:00:00';
        $bis = $tag . ' 23:59:59';
        $anschluss = $tag === $heute ? $jetzt : $ab;
        $buchungen = Auth::darf('modul.bookings') && Auth::darf('bookings.view');
        $kurse = Auth::darf('modul.events') && Auth::darf('events.view');
        $namen = Auth::darf('modul.customers') && Auth::darf('customers.view');
        foreach (['bookings' => $buchungen, 'events' => $kurse, Kursreihe::KALENDER => $kurse] as $tabelle => $erlaubt) {
            if (!$erlaubt) continue;
            $event = $tabelle !== 'bookings';
            $wo = "workspace_id = :w AND status != 'abgesagt'";
            $p = ['w' => Tenant::id()];
            if ($trainer) {
                $wo .= ' AND trainer_id = :t';
                $p['t'] = $trainer;
            }
            if ($ort) {
                $wo .= ' AND location_id = :l';
                $p['l'] = $ort;
            }
            $kalender = DB::all("SELECT substr(start,1,10) AS tag, COUNT(*) AS zahl FROM $tabelle
                WHERE $wo AND start >= :a AND start < :b GROUP BY substr(start,1,10)",
                $p + ['a' => $beginn->format('Y-m-d'), 'b' => $beginn->modify('+42 days')->format('Y-m-d')]);
            foreach ($kalender as $k) $tage[$k['tag']] = ($tage[$k['tag']] ?? 0) + (int) $k['zahl'];
            $felder = 'id, titel, start, ende, trainer_id, location_id, status, ' . ($event ? 'ort_text' : 'customer_id');
            $eintraege = DB::all("SELECT $felder FROM $tabelle WHERE $wo AND start BETWEEN :a AND :b ORDER BY start, id",
                $p + ['a' => $ab, 'b' => $bis]);
            $offen = $event ? "status IN ('veroeffentlicht','laeuft')" : "status IN ('bestaetigt','angefragt')";
            $naechste = DB::all("SELECT $felder FROM $tabelle WHERE $wo AND $offen AND start > :bis ORDER BY start, id LIMIT 5",
                $p + ['bis' => $bis]);
            foreach (array_merge($eintraege, $naechste) as $e) {
                $e['event'] = $event;
                $e['url'] = App::url('/app/' . ($event ? 'event' : 'buchung') . '.php?id=' . (int) $e['id']);
                if ($tabelle === Kursreihe::KALENDER) $e['url'] .= '#kursreihe';
                $e['ort'] = trim($e['ort_text'] ?? '') ?: ($orte[$e['location_id']] ?? '');
                $e['pro'] = $team[$e['trainer_id']] ?? '';
                $liste[] = $e;
            }
        }
        usort($liste, static fn($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
        $ids = array_unique(array_filter(array_map('intval', array_column($liste, 'customer_id'))));
        $kunden = $namen && $ids ? array_column(Tenant::all('customers', 'id IN (' . implode(',', $ids) . ')',
            spalten: 'id,vorname,nachname'), null, 'id') : [];
        $termine = $danach = [];
        $naechster = null;
        foreach ($liste as $e) {
            $k = $kunden[$e['customer_id'] ?? 0] ?? null;
            $e['kunde'] = $k ? Customers::name($k) : '';
            $e['titel'] = trim($e['titel']) ?: 'Training';
            $e['laufend'] = $e['start'] <= $jetzt && $e['ende'] > $jetzt;
            if ($e['ende'] > $anschluss && !in_array($e['status'], ['erschienen','nicht_erschienen','abgeschlossen','geplant'], true)) {
                $naechster ??= $e;
            }
            if ($e['start'] <= $bis) $termine[] = $e;
            else $danach[] = $e;
        }
        $aufgaben = Tenant::all('tasks', 'erledigt IS NULL AND (user_id = 0 OR user_id = :u)',
            ['u' => Auth::id()], 'CASE WHEN faellig IS NULL THEN 1 ELSE 0 END, faellig, id', 12);
        $hinweise = [];
        if (Auth::darf('modul.leads') && Auth::darf('leads.view')) {
            $neu = Tenant::count('leads', "stufe = 'neu'");
            if ($neu) $hinweise[] = ['leads', $neu === 1 ? 'Eine neue Anfrage' : "$neu neue Anfragen", '/app/leads.php'];
        }
        if (Events::finanzen()) {
            $offen = DB::int("SELECT COUNT(*) FROM order_items i JOIN orders o ON i.order_id=o.id AND i.workspace_id=o.workspace_id
                 WHERE i.workspace_id=:w AND i.platzstatus='klaeren' AND o.status='bezahlt'", ['w' => Tenant::id()]);
            if ($offen) array_unshift($hinweise, ['alert', "Platzvergabe prüfen ($offen)", '/app/zahlungen.php']);
        }
        if (Auth::darf('modul.invoices') && Auth::darf('invoices.view') && Events::finanzen()) {
            $zahl = Tenant::count('invoices', "status IN ('offen','ueberfaellig') AND faellig < :d", ['d' => $heute]);
            if ($zahl) $hinweise[] = ['invoices', $zahl === 1 ? 'Eine überfällige Rechnung' : "$zahl überfällige Rechnungen", '/app/rechnungen.php'];
        }
        return compact('jetzt','heute','datum','tag','erster','beginn','team','orte','trainer','ort','termine',
            'danach','naechster','tage','aufgaben','hinweise','buchungen','kurse');
    }
}
