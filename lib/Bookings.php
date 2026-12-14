<?php
/**
 * Bookings – die Buchungsmaschine.
 *
 * Freie Zeiten entstehen nicht aus einer Liste, sondern aus einer Rechnung:
 * Arbeitszeit minus Urlaub minus Sperrzeiten minus bestehende Termine minus
 * Pufferzeiten minus Vorlauffrist. Wer freie Slots speichert, hat beim
 * nächsten Urlaub eine Doppelbuchung.
 *
 * Gebuchte Termine kopieren ihren Preis. Ändert der Pro später seinen
 * Stundensatz, bleibt der alte Termin so, wie er gebucht wurde – sonst
 * ändert sich rückwirkend, was der Kunde zu zahlen glaubte.
 */
final class Bookings
{
    public const STATUS = [
        'angefragt'       => ['Angefragt', 'warnung'],
        'bestaetigt'      => ['Bestätigt', 'erfolg'],
        'erschienen'      => ['Erschienen', 'info'],
        'abgesagt'        => ['Abgesagt', 'gefahr'],
        'nicht_erschienen'=> ['Nicht erschienen', 'gefahr'],
    ];

    public static function statusName(string $status): string
    {
        return self::STATUS[$status][0] ?? $status;
    }

    public static function statusFarbe(string $status): string
    {
        return self::STATUS[$status][1] ?? '';
    }

    /* ------------------------------------------------------ Verfügbarkeit */

    /** Die erste tatsächlich verfügbare Person pro Startzeit. */
    public static function freieZeiten(int $serviceId, string $datum, int $trainerId = 0, int $raster = 15,
                                       int $ort = 0, bool $online = true): array
    {
        $service = Tenant::find('services', $serviceId);
        if (!$service || !$service['aktiv'] || ($online && !$service['online_buchbar'])
            || $service['dauer_min'] < 1 || $raster < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $datum)) return [];
        $slots = [];
        try {
            $ort = $ort ?: (int) $service['location_id'];
            foreach (Terminplan::team($service, $trainerId, $ort) as $id => $u) {
                $plan = new Terminplan($service, $u, $datum, $ort, $online);
                foreach ($plan->starts((int) $service['dauer_min'], $raster) as $start => $slot) {
                    $slots[$start] ??= $slot + ['trainer_id' => $id];
                }
            }
        } catch (DomainException) {
            return [];
        }
        ksort($slots);
        return array_values($slots);
    }

    /** Nur unter Trainersperre verwenden. */
    private static function pruefen(array $daten, int $ausser = 0): array
    {
        $online = ($daten['quelle'] ?? 'backend') !== 'backend';
        $sid = (int) ($daten['service_id'] ?? 0);
        $service = $sid ? Tenant::find('services', $sid) : [];
        if (($sid && empty($service['aktiv'])) || ($online && empty($service['online_buchbar']))) {
            throw new DomainException('Diese Leistung ist nicht mehr buchbar.');
        }
        $start = (string) ($daten['start'] ?? '');
        $ab = Events::ortszeit($start);
        $dauer = $online ? (int) $service['dauer_min'] : (int) ($daten['dauer_min'] ?? $service['dauer_min'] ?? 60);
        $ende = !$online && isset($daten['ende']) ? $daten['ende'] : Terminplan::plus($ab, $dauer);
        $ort = (int) ($daten['location_id'] ?? 0) ?: (int) ($service['location_id'] ?? 0);
        $team = Terminplan::team($service, (int) ($daten['trainer_id'] ?? 0), $ort);
        if (!$team) throw new DomainException('Bitte einen passenden Trainer und Standort für diese Leistung wählen.');
        foreach ($team as $tid => $pro) {
            $plan = new Terminplan($service, $pro, substr($start, 0, 10), $ort, $online, $ausser);
            $platz = $plan->platz($start, $ende);
            if ($platz !== null) return [$service, $tid, $platz, $ende];
        }
        throw new DomainException('Diese Zeit ist nicht mehr frei. Bitte Arbeitszeit, Pausen und Nachlauf beachten.');
    }

    public static function buchen(array $daten): array
    {
        try {
            return DB::mitSperrversuch(static function () use ($daten) {
                Terminplan::sperren((int) ($daten['trainer_id'] ?? 0));
                return self::anlegen($daten);
            });
        } catch (DomainException $e) {
            return [0, $e->getMessage()];
        }
    }

    private static function anlegen(array $daten): array
    {
        [$service, $trainerId, $ort, $ende] = self::pruefen($daten);
        $serviceId = (int) ($service['id'] ?? 0);
        $start = $daten['start'];
        $quelle = (string) ($daten['quelle'] ?? 'backend');
        $kundeId = (int) ($daten['customer_id'] ?? 0);
        if ($quelle === 'website' && !$kundeId && isset($daten['gast'])) {
            $kundeId = Oeffentlich::kundeFinden(...$daten['gast']);
        }
        if ($kundeId && !Tenant::find('customers', $kundeId)) throw new DomainException('Kunde nicht gefunden.');
        $preis = (int) ($daten['preis_cent'] ?? $service['preis_cent'] ?? 0);
        $paketId = (int) ($daten['customer_package_id'] ?? 0);
        $bezahlt = $paketId > 0 ? 1 : (int) ($daten['bezahlt'] ?? 0);
        $id = Tenant::insert('bookings', [
            'service_id'  => $serviceId,
            'customer_id' => $kundeId,
            'trainer_id'  => $trainerId,
            'location_id' => $ort,
            'event_id'    => (int) ($daten['event_id'] ?? 0),
            'titel'       => (string) ($daten['titel'] ?? ($service['name'] ?? 'Termin')),
            'start'       => $start,
            'ende'        => $ende,
            'status'      => (string) ($daten['status'] ?? 'bestaetigt'),
            'teilnehmer'  => (int) ($daten['teilnehmer'] ?? 1),
            'preis_cent'  => $preis,
            'bezahlt'     => $bezahlt,
            'customer_package_id' => $paketId,
            'notiz'       => (string) ($daten['notiz'] ?? ''),
            'interne_notiz' => (string) ($daten['interne_notiz'] ?? ''),
            'quelle'      => $quelle,
        ]);

        if ($paketId) {
            Paketkonto::bewegen($id, $paketId, $kundeId, $serviceId, $start, false);
        }
        if ($kundeId > 0) {
            Customers::aktivitaet($kundeId);
            Gamification::punkte($kundeId, 20, 'Training gebucht');
        }
        /* Erinnerungen entstehen mit dem Termin, nicht erst beim ersten
           Wartungslauf: Sonst stünde der Termin ohne Plan da, und am
           Termin wäre nicht ablesbar, was den Kunden erreichen wird. */
        Erinnerungen::planen($id);
        Audit::schreiben('erstellt', 'booking', $id, (string) ($daten['titel'] ?? 'Termin') . ' am ' . Util::datumZeit($start));
        DB::nachCommit(static fn() => Automations::ausloesen('booking_created', ['customer_id' => $kundeId, 'booking_id' => $id]));

        if ($quelle !== 'backend') {
            Notify::senden('booking', 'Neue Buchung online',
                Customers::nameVonId($kundeId) . ' · ' . Util::datumZeit($start),
                '/app/buchung.php?id=' . $id);
        }
        return [$id, ''];
    }

    public static function sperren(int $id): ?array
    {
        $wo = ' WHERE workspace_id=:w AND id=:i';
        $p = ['w' => Tenant::id(), 'i' => $id];
        if (DB::istSqlite()) DB::query('UPDATE bookings SET id=id' . $wo, $p);
        return DB::one('SELECT * FROM bookings' . $wo . (DB::istSqlite() ? '' : ' FOR UPDATE'), $p);
    }

    public static function absagen(int $id, string $grund = '', bool $einheitZurueck = true, int $portalKunde = 0, bool $nachruecken = true): bool
    {
        return DB::mitSperrversuch(function () use ($id, $grund, $einheitZurueck, $portalKunde, $nachruecken) {
            $b = self::sperren($id);
            if (!$b || $b['status'] === 'abgesagt') return false;
            if ($portalKunde && ($portalKunde !== (int) $b['customer_id']
                || !in_array($b['status'], ['angefragt','bestaetigt'], true)
                || Events::ortszeit($b['start'])->getTimestamp() - time() < (int) Tenant::einstellung('stornofrist_stunden', 24) * 3600)) {
                return false;
            }
            Tenant::update('bookings', $id, [
                'status' => 'abgesagt', 'abgesagt_am' => Util::jetzt(), 'abgesagt_grund' => $grund,
            ]);
            $paketId = (int) $b['customer_package_id'];
            if ($einheitZurueck && $paketId > 0) {
                Paketkonto::bewegen($id, $paketId, (int) $b['customer_id'], (int) $b['service_id'], $b['start'], true);
            }
            if ($nachruecken) self::wartelisteNachruecken($id);
            Erinnerungen::absagen($id);
            Audit::schreiben('storniert', 'booking', $id, $grund);
            return true;
        });
    }

    public static function umbuchen(int $id, string $neuerStart, int $trainerId = 0): array
    {
        try {
            return DB::mitSperrversuch(function () use ($id, $neuerStart, $trainerId) {
                $b = self::sperren($id);
                if (!$b || !in_array($b['status'], ['angefragt','bestaetigt'], true)) {
                    throw new DomainException('Dieser Termin kann nicht verschoben werden.');
                }
                $alt = (int) $b['trainer_id'];
                $trainerId = $trainerId ?: $alt;
                Terminplan::sperren($trainerId, $alt);
                $dauer = Events::ortszeit($b['ende'])->getTimestamp() - Events::ortszeit($b['start'])->getTimestamp();
                [, $trainerId, $ort, $ende] = self::pruefen([
                    'service_id' => $b['service_id'], 'trainer_id' => $trainerId, 'location_id' => $b['location_id'],
                    'start' => $neuerStart, 'dauer_min' => intdiv($dauer, 60),
                ], $id);
                if ($b['customer_package_id']) {
                    $paket = Tenant::find('customer_packages', (int) $b['customer_package_id']);
                    if (!$paket || ($paket['laeuft_ab'] && $paket['laeuft_ab'] < $neuerStart)) {
                        throw new DomainException('Der neue Termin liegt außerhalb der Paketlaufzeit.');
                    }
                }
                Tenant::update('bookings', $id, [
                    'start' => $neuerStart, 'ende' => $ende, 'trainer_id' => $trainerId, 'location_id' => $ort,
                ]);
                Erinnerungen::neuPlanen($id);
                Audit::schreiben('geaendert', 'booking', $id, 'Umgebucht auf ' . Util::datumZeit($neuerStart));
                return [true, ''];
            });
        } catch (DomainException $e) {
            return [false, $e->getMessage()];
        }
    }

    private static function wartelisteNachruecken(int $bookingId): void
    {
        $naechster = Tenant::one('waitlist', 'booking_id = :b AND benachrichtigt IS NULL',
            ['b' => $bookingId], 'position, id');
        if (!$naechster) {
            return;
        }
        Tenant::update('waitlist', (int) $naechster['id'], ['benachrichtigt' => Util::jetzt()]);
        Notify::senden('booking', 'Warteliste: Platz frei geworden',
            Customers::nameVonId((int) $naechster['customer_id']) . ' kann nachrücken.',
            '/app/buchung.php?id=' . $bookingId);
    }

    /* --------------------------------------------------------- Abfragen */

    /** @return array<int,array<string,mixed>> */
    public static function zeitraum(string $von, string $bis, array $f = []): array
    {
        $wo = 'start >= :von AND start <= :bis';
        $p  = ['von' => $von, 'bis' => $bis];
        if (!empty($f['trainer'])) {
            $wo .= ' AND trainer_id = :t';
            $p['t'] = (int) $f['trainer'];
        }
        if (!empty($f['location'])) {
            $wo .= ' AND location_id = :l';
            $p['l'] = (int) $f['location'];
        }
        if (empty($f['mit_abgesagt'])) {
            $wo .= ' AND status != "abgesagt"';
        }
        return Tenant::all('bookings', $wo, $p, 'start');
    }

    public static function kommende(int $limit = 8, int $trainerId = 0): array
    {
        $wo = 'start >= :jetzt AND status IN ("bestaetigt","angefragt")';
        $p  = ['jetzt' => Util::jetzt()];
        if ($trainerId > 0) {
            $wo .= ' AND trainer_id = :t';
            $p['t'] = $trainerId;
        }
        return Tenant::all('bookings', $wo, $p, 'start', $limit);
    }

    public static function heute(int $trainerId = 0): array
    {
        return self::zeitraum(Util::heute() . ' 00:00:00', Util::heute() . ' 23:59:59',
            $trainerId > 0 ? ['trainer' => $trainerId] : []);
    }

    /**
     * Auslastung in Prozent: gebuchte Minuten geteilt durch Arbeitszeit.
     * Ohne hinterlegte Arbeitszeiten ist die Zahl bedeutungslos – dann
     * liefert die Methode null statt einer erfundenen Prozentangabe.
     */
    public static function auslastung(string $von, string $bis, int $trainerId = 0): ?float
    {
        $gebucht = 0;
        foreach (self::zeitraum($von . ' 00:00:00', $bis . ' 23:59:59', $trainerId ? ['trainer' => $trainerId] : []) as $b) {
            $gebucht += (strtotime((string) $b['ende']) - strtotime((string) $b['start'])) / 60;
        }

        $wo = $trainerId > 0 ? 'user_id = :u AND aktiv = 1' : 'aktiv = 1';
        $fenster = Tenant::all('availability', $wo, $trainerId > 0 ? ['u' => $trainerId] : []);
        if ($fenster === []) {
            return null;
        }
        $jeWochentag = [];
        foreach ($fenster as $f) {
            $jeWochentag[(int) $f['wochentag']] = ($jeWochentag[(int) $f['wochentag']] ?? 0)
                                                + ((int) $f['bis_min'] - (int) $f['von_min']);
        }
        $kapazitaet = 0;
        for ($t = strtotime($von); $t <= strtotime($bis); $t += 86400) {
            $kapazitaet += $jeWochentag[(int) date('w', $t)] ?? 0;
        }
        if ($kapazitaet <= 0) {
            return null;
        }
        return min(100.0, $gebucht / $kapazitaet * 100);
    }

    /**
     * Auslastung nach Wochentag und Zeitblock – Grundlage für Smart Pricing
     * und für den Hinweis „Dienstagabend ist zu 94 % ausgelastet“.
     *
     * @return array<int,array<string,array{gebucht:int,kapazitaet:int}>>
     */
    public static function auslastungsRaster(int $tage = 90): array
    {
        $seit = date('Y-m-d', strtotime('-' . $tage . ' days'));
        $raster = [];
        foreach (self::zeitraum($seit . ' 00:00:00', Util::heute() . ' 23:59:59') as $b) {
            $zeit = strtotime((string) $b['start']);
            $wt   = (int) date('w', $zeit);
            $block = self::block((int) date('G', $zeit));
            $raster[$wt][$block]['gebucht'] = ($raster[$wt][$block]['gebucht'] ?? 0) + 1;
        }
        $wochen = max(1, (int) ceil($tage / 7));
        foreach (Tenant::all('availability', 'aktiv = 1') as $f) {
            $wt = (int) $f['wochentag'];
            for ($m = (int) $f['von_min']; $m < (int) $f['bis_min']; $m += 60) {
                $block = self::block(intdiv($m, 60));
                $raster[$wt][$block]['kapazitaet'] = ($raster[$wt][$block]['kapazitaet'] ?? 0) + $wochen;
            }
        }
        return $raster;
    }

    /**
     * Verteilt gleichzeitige Termine auf nebeneinanderliegende Spalten.
     *
     * Ein Kalender, der nur `top` und `height` setzt, zeichnet zwei Termine
     * zur selben Stunde uebereinander: Der obere verdeckt den unteren, und
     * genau die Doppelbuchung, die man sehen muesste, ist unsichtbar.
     *
     * Deshalb dasselbe Verfahren, das jeder Kalender benutzt:
     *
     *   1. Termine nach Beginn sortieren.
     *   2. Alles, was sich zeitlich beruehrt, zu einer Gruppe zusammenfassen.
     *      Beruehren ist ansteckend - A und C gehoeren zusammen, wenn beide
     *      B ueberlappen, auch wenn sie sich selbst nicht begegnen.
     *   3. Innerhalb der Gruppe bekommt jeder Termin die erste Spur, die zu
     *      seiner Startzeit frei ist.
     *   4. Alle Termine der Gruppe teilen sich die Breite durch die Zahl der
     *      benutzten Spuren - sonst waeren die Kaesten unterschiedlich
     *      breit, je nachdem, wen man gerade ansieht.
     *
     * Die dritte Angabe ist die Nummer der Gruppe. Die Oberflaeche
     * braucht sie, um beim Daraufzeigen den ganzen Stapel aufzufaechern:
     * Wer wissen will, was hinter einem Termin liegt, muss alle sehen, die
     * dazugehoeren - und dafuer muss er sie benennen koennen.
     *
     * @param  list<array{start:string,ende:string}> $termine
     * @return list<array{0:int,1:int,2:int}> je Termin
     *         [Spur, Spuren insgesamt, Gruppe], in der Reihenfolge der Eingabe
     */
    public static function spalten(array $termine): array
    {
        $zeiten = [];
        foreach ($termine as $i => $t) {
            $a = strtotime((string) $t['start']) ?: 0;
            $e = strtotime((string) $t['ende']) ?: $a;
            $zeiten[] = ['i' => $i, 'a' => $a, 'e' => max($e, $a + 60)];
        }
        usort($zeiten, static fn ($x, $y) => [$x['a'], $x['e']] <=> [$y['a'], $y['e']]);

        $ergebnis = array_fill(0, count($termine), [0, 1, 0]);
        $gruppe   = [];   // Termine der laufenden Gruppe
        $spuren   = [];   // Spur => Ende des letzten Termins darin
        $endeMax  = null; // spaetestes Ende der Gruppe
        $nummer   = 0;    // laufende Nummer der Gruppe

        $gruppeAbschliessen = static function () use (&$gruppe, &$spuren, &$ergebnis, &$nummer): void {
            if ($gruppe === []) {
                return;
            }
            $breite = max(1, count($spuren));
            foreach ($gruppe as [$index, $spur]) {
                $ergebnis[$index] = [$spur, $breite, $nummer];
            }
            $nummer++;
            $gruppe = [];
            $spuren = [];
        };

        foreach ($zeiten as $z) {
            // Beginnt der Termin erst, wenn die ganze Gruppe vorbei ist,
            // faengt eine neue an.
            if ($endeMax !== null && $z['a'] >= $endeMax) {
                $gruppeAbschliessen();
                $endeMax = null;
            }

            $spur = null;
            foreach ($spuren as $nr => $frei) {
                if ($frei <= $z['a']) {
                    $spur = $nr;
                    break;
                }
            }
            if ($spur === null) {
                $spur = count($spuren);
            }
            $spuren[$spur] = $z['e'];
            $gruppe[] = [$z['i'], $spur];
            $endeMax = $endeMax === null ? $z['e'] : max($endeMax, $z['e']);
        }
        $gruppeAbschliessen();

        return $ergebnis;
    }

    /**
     * Die Bedingung, unter der ein Termin auf eine Rechnung gehört.
     *
     * An einer Stelle, weil sie an mehreren gebraucht wird: in der Liste
     * der offenen Posten, auf der Terminseite und beim Erzeugen selbst.
     * Zwei Fassungen davon wären zwei Wahrheiten.
     *
     * Nicht abrechenbar ist ein Termin, der
     *   - abgesagt wurde oder zu dem niemand kam,
     *   - keinem Kunden gehört (ein Blocker im Kalender),
     *   - nichts kostet,
     *   - schon bezahlt ist oder aus einem Paket bezahlt wurde,
     *   - bereits auf einer Rechnung steht.
     */
    public const ABRECHENBAR =
        "status IN ('bestaetigt','erschienen')
         AND customer_id > 0
         AND preis_cent > 0
         AND bezahlt = 0
         AND customer_package_id = 0
         AND invoice_id = 0";

    /**
     * Termine, die noch abgerechnet werden müssen.
     *
     * @param  int  $kundeId       0 = alle Kunden
     * @param  bool $nurVergangene nur, was schon stattgefunden hat
     * @return list<array<string,mixed>>
     */
    public static function abrechenbar(int $kundeId = 0, bool $nurVergangene = true): array
    {
        $wo = self::ABRECHENBAR;
        $p  = [];
        if ($kundeId > 0) {
            $wo .= ' AND customer_id = :k';
            $p['k'] = $kundeId;
        }
        if ($nurVergangene) {
            $wo .= ' AND start <= :jetzt';
            $p['jetzt'] = Util::jetzt();
        }
        return Tenant::all('bookings', $wo, $p, 'customer_id, start');
    }

    /** Ist genau dieser Termin abrechenbar? */
    public static function istAbrechenbar(array $termin): bool
    {
        return in_array((string) $termin['status'], ['bestaetigt', 'erschienen'], true)
            && (int) $termin['customer_id'] > 0
            && (int) $termin['preis_cent'] > 0
            && (int) $termin['bezahlt'] === 0
            && (int) $termin['customer_package_id'] === 0
            && (int) ($termin['invoice_id'] ?? 0) === 0;
    }

    public static function block(int $stunde): string
    {
        if ($stunde < 11) {
            return 'morgens';
        }
        if ($stunde < 14) {
            return 'mittags';
        }
        if ($stunde < 17) {
            return 'nachmittags';
        }
        return 'abends';
    }

    public const BLOECKE = [
        'morgens' => '07–11 Uhr', 'mittags' => '11–14 Uhr',
        'nachmittags' => '14–17 Uhr', 'abends' => '17–21 Uhr',
    ];

    /* ------------------------------------------------------ Erinnerungen */

    /**
     * Fällige Erinnerungen versenden.
     *
     * Die Arbeit steckt in `Erinnerungen` – dort liegt der Plan, dort liegen
     * die Kanäle. Diese Methode bleibt als Einstieg bestehen, weil die
     * Wartung und `cron.php` sie seit jeher aufrufen.
     */
    public static function erinnerungenVersenden(): int
    {
        return Erinnerungen::versenden();
    }
}
