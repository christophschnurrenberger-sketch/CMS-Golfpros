<?php
/** Ein Trainer und seine Arbeitsfenster an einem Schultag. Zeitintervalle sind halboffen. */
final class Terminplan
{
    private array $belegt = [];
    private array $fenster = [];
    private int $vorlauf;
    private int $puffer;

    /** Erster Zugriff in der Transaktion. Bei freier Trainerwahl in fester Reihenfolge sperren. */
    public static function sperren(int $trainer, int $bisher = 0): void
    {
        $wo = ' WHERE workspace_id = :w';
        $p = ['w' => Tenant::id()];
        if ($trainer > 0) {
            $wo .= ' AND id IN (:a,:b)';
            $p += ['a' => $trainer, 'b' => $bisher ?: $trainer];
        }
        if (DB::istSqlite()) {
            DB::query('UPDATE users SET aktiv=aktiv' . $wo, $p);
        } else {
            DB::all('SELECT id FROM users' . $wo . ' ORDER BY id FOR UPDATE', $p);
        }
    }

    /** @return array<int,array> */
    public static function team(array $dienst, int $trainer = 0, int $ort = 0): array
    {
        $fix = (int) ($dienst['location_id'] ?? 0);
        if ($ort && $fix && $ort !== $fix) return [];
        $ort = $ort ?: $fix;
        if ($ort && empty(Tenant::find('locations', $ort)['aktiv'])) return [];
        $ids = array_map('intval', Util::ausJson((string) ($dienst['trainer_ids'] ?? ''), []));
        $team = [];
        foreach (Tenant::all('users', "aktiv=1 AND rolle IN ('owner','trainer','head_pro','admin')",
                 [], 'id', spalten: 'id,name,standorte') as $u) {
            $id = (int) $u['id'];
            if (($trainer && $trainer !== $id) || ($ids && !in_array($id, $ids, true))) continue;
            $orte = array_map('intval', Util::ausJson((string) $u['standorte'], []));
            if ($orte && $ort && !in_array($ort, $orte, true)) continue;
            $team[$id] = $u + ['orte' => $orte];
        }
        return $team;
    }

    /** Auch mehrtägige Events außerhalb regulärer Unterrichtszeiten dürfen keinen Trainer doppelt belegen. */
    public static function eventPruefen(int $trainer, int $id, string $start, string $ende): void
    {
        $p = ['w'=>Tenant::id(), 't'=>$trainer, 'start'=>$start, 'ende'=>$ende];
        foreach (['events', Kursreihe::KALENDER] as $tabelle) {
            if (DB::int("SELECT COUNT(*) FROM $tabelle WHERE workspace_id=:w AND trainer_id=:t
                AND id!=:id AND start<:ende AND ende>:start AND status!='abgesagt'", $p + ['id'=>$id])) {
                throw new DomainException('Zu dieser Zeit betreut der Trainer bereits einen Kurs.');
            }
        }
        $ab = Events::ortszeit($start);
        $p['start'] = $ab->modify('-1 day')->format('Y-m-d 00:00:00');
        foreach (DB::all("SELECT b.ende,s.puffer_min FROM bookings b
            LEFT JOIN services s ON s.workspace_id=b.workspace_id AND s.id=b.service_id
            WHERE b.workspace_id=:w AND b.trainer_id=:t AND b.status!='abgesagt'
            AND b.start<:ende AND b.ende>:start", $p) as $b) {
            $bis = new DateTimeImmutable($b['ende'], $ab->getTimezone());
            if ($start < self::plus($bis, max(0, (int) $b['puffer_min']))) {
                throw new DomainException('Der Trainer hat zu dieser Zeit eine Buchung oder einen Nachlauf.');
            }
        }
    }

    public function __construct(array $dienst, array $pro, private string $tag, int $ort, bool $online, int $ausser = 0, int $kurs = 0)
    {
        $datum = Events::ortszeit($tag . ' 12:00:00');
        $this->vorlauf = $online ? time() + max(0, (int) $dienst['vorlauf_stunden']) * 3600 : 0;
        $this->puffer = max(0, (int) ($dienst['puffer_min'] ?? 0));
        $u = (int) $pro['id'];
        $orte = array_column(Tenant::all('locations', 'aktiv=1', [], 'id', spalten: 'id'), 'id');
        if ($pro['orte']) $orte = array_intersect($orte, $pro['orte']);
        foreach (Tenant::all('availability', 'user_id=:u AND wochentag=:tag AND aktiv=1',
            ['u' => $u, 'tag' => (int) $datum->format('w')], 'von_min,id') as $f) {
            $platz = (int) $f['location_id'];
            if ($ort && $platz && $platz !== $ort) continue;
            $platz = $platz ?: $ort ?: (int) (reset($orte) ?: 0);
            if (($platz && !in_array($platz, $orte)) || (!$platz && $pro['orte'])) continue;
            $this->fenster[] = [(int) $f['von_min'], (int) $f['bis_min'], $platz];
        }
        if (!$this->fenster) return;
        $p = ['u' => $u, 'von' => $tag . ' 00:00:00', 'bis' => $tag . ' 23:59:59'];
        foreach (Tenant::all('time_off', '(user_id=:u OR user_id=0) AND von<=:bis AND bis>=:von', $p) as $z) {
            if ($z['ganztags']) {
                $this->fenster = [];
                return;
            }
            $this->belegt[] = [$z['von'], $z['bis']];
        }
        foreach (['events', Kursreihe::KALENDER] as $tabelle) {
            foreach (DB::all("SELECT start,ende FROM $tabelle WHERE workspace_id=:w AND trainer_id=:u
                AND status!='abgesagt' AND start<=:bis AND ende>:von AND id!=:kurs",
                $p + ['w'=>Tenant::id(), 'kurs'=>$kurs]) as $e) {
                $this->belegt[] = [$e['start'], $e['ende']];
            }
        }
        // Der Nachlauf eines Vortagstermins kann in diesen Tag hineinreichen.
        $p['von'] = $datum->modify('-1 day')->format('Y-m-d 00:00:00');
        foreach (DB::all("SELECT b.start,b.ende,s.puffer_min FROM bookings b
            LEFT JOIN services s ON s.workspace_id=b.workspace_id AND s.id=b.service_id
            WHERE b.workspace_id=:w AND b.trainer_id=:u AND b.status!='abgesagt'
              AND b.start<=:bis AND b.ende>:von AND b.id!=:id", $p + ['w' => Tenant::id(), 'id' => $ausser]) as $b) {
            $ende = new DateTimeImmutable($b['ende'], $datum->getTimezone());
            $this->belegt[] = [$b['start'], self::plus($ende, max(0, (int) $b['puffer_min']))];
        }
    }

    public static function plus(DateTimeImmutable $ab, int $minuten): string
    {
        return $ab->setTimestamp($ab->getTimestamp() + $minuten * 60)->format('Y-m-d H:i:s');
    }

    /** NULL ist eine Kollision. Standort 0 bedeutet, dass die Schule keinen Ort hinterlegt hat. */
    public function platz(string $start, string $ende): ?int
    {
        $ab = Events::ortszeit($start);
        $bis = Events::ortszeit($ende);
        if ($ab->getTimestamp() < $this->vorlauf || $ende <= $start || $ab->format('Y-m-d') !== $this->tag) return null;
        $nachlauf = self::plus($bis, $this->puffer);
        if ($ab->getOffset() !== Events::ortszeit($nachlauf)->getOffset()) return null;
        foreach ($this->belegt as [$a,$b]) {
            if ($start < $b && $nachlauf > $a) return null;
        }
        $min = (int) $ab->format('G') * 60 + (int) $ab->format('i');
        $letzte = $min + ((int) $ab->format('s') + $bis->getTimestamp() - $ab->getTimestamp()) / 60 + $this->puffer;
        foreach ($this->fenster as [$a,$b,$ort]) {
            if ($min >= $a && $letzte <= min(1440, $b)) return $ort;
        }
        return null;
    }

    public function starts(int $dauer, int $raster): Generator
    {
        foreach ($this->fenster as [$von,$bis]) {
            for ($m = max(0, $von); $m + $dauer <= min(1440, $bis); $m += $raster) {
                try {
                    $start = $this->tag . ' ' . Util::minutenZuZeit($m) . ':00';
                    $ende = self::plus(Events::ortszeit($start), $dauer);
                    $ort = $this->platz($start, $ende);
                    if ($ort !== null) yield $start => ['start' => $start, 'ende' => $ende, 'location_id' => $ort];
                } catch (DomainException) {
                    // Ein nicht eindeutiger Start bei der Zeitumstellung entfällt.
                }
            }
        }
    }
}
