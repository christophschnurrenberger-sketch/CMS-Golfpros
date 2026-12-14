<?php
/** Die Einschreibung und der erste Termin bleiben am Event. Folgetage haben keine eigene Kapazität. */
final class Kursreihe
{
    public const KALENDER = '(SELECT e.workspace_id, e.id, e.titel, e.trainer_id, e.location_id, e.status,
        e.ort_text, e.preis_cent, t.id AS session_id, t.nummer, t.start, t.ende FROM event_sessions t JOIN events e
        ON t.event_id=e.id AND t.workspace_id=e.workspace_id) AS kurstage';

    public static function teile(int $id): array
    {
        return Tenant::all('event_sessions', 'event_id=:e', ['e'=>$id], 'nummer');
    }

    /** Vier Pflichttermine zur gleichen Uhrzeit am gleichen Ort. Nur ungebuchte Kurse erweitern. */
    public static function anlegen(int $id, array $tage): void
    {
        DB::mitSperrversuch(static function () use ($id,$tage) {
            $e = Events::sperren($id);
            if (!$e || !$e['trainer_id']) throw new DomainException('Bitte zuerst einen Trainer zuordnen.');
            Terminplan::sperren((int) $e['trainer_id']);
            if ($e['kursrolle'] !== 'platzreife' || $e['buchungsweg'] === 'extern' || !in_array($e['status'],['geplant','veroeffentlicht'],true)
                || $e['start'] <= Events::jetzt() || count($tage) !== 3 || self::teile($id)
                || Events::ort($e) === '' || substr($e['start'],0,10) !== substr($e['ende'],0,10)
                || Tenant::count('event_registrations','event_id=:e',['e'=>$id])
                || Tenant::count('order_items','event_id=:e',['e'=>$id])) {
                throw new DomainException('Bitte einen künftigen, noch ungebuchten Platzreifekurs mit Treffpunkt wählen.');
            }
            $vorher = '';
            $teile = [];
            foreach (array_merge([substr($e['start'],0,10)],$tage) as $i=>$tag) {
                if ($tag <= $vorher) throw new DomainException('Bitte vier aufsteigende Kurstage wählen.');
                $teile[] = self::pruefen($e, $tag, $i + 1);
                $vorher = $tag;
            }
            foreach (array_slice($teile,1) as $teil) Tenant::insert('event_sessions',$teil);
            Audit::schreiben('erstellt','event',$id,'Vier Pflichttermine mit einem Gesamtpreis');
        });
    }

    private static function pruefen(array $e, string $tag, int $nummer): array
    {
        $trainer = (int) $e['trainer_id'];
        $ort = (int) $e['location_id'];
        $pro = Terminplan::team([], $trainer, $ort)[$trainer] ?? null;
        $beginn = $tag . substr($e['start'],10);
        $ende = $tag . substr($e['ende'],10);
        $plan = $pro ? new Terminplan([], $pro, $tag, $ort, false, 0, (int) $e['id']) : null;
        if (!$plan || $plan->platz($beginn, $ende) === null) {
            throw new DomainException('Termin ' . $nummer . ' ist nicht frei. Bitte Trainer, Arbeitszeit und Standort prüfen.');
        }
        return ['event_id'=>$e['id'],'nummer'=>$nummer,'start'=>$beginn,'ende'=>$ende];
    }

    public static function verschieben(int $id, int $teil, string $tag): void
    {
        DB::mitSperrversuch(static function () use ($id,$teil,$tag) {
            $e = Events::sperren($id);
            if (!$e || in_array($e['status'],['abgesagt','abgeschlossen'],true)) throw new DomainException('Kurs ist geschlossen.');
            Terminplan::sperren((int) $e['trainer_id']);
            $alt = Tenant::find('event_sessions',$teil);
            if (!$alt || (int) $alt['event_id'] !== $id || $alt['start'] <= Events::jetzt()
                || Tenant::count('event_attendance','session_id=:s',['s'=>$teil])) {
                throw new DomainException('Nur einen künftigen Kurstag ohne erfasste Anwesenheit verschieben.');
            }
            $neu = self::pruefen($e,$tag,(int) $alt['nummer']);
            $vorher = $e['ende'];
            foreach (self::teile($id) as $t) {
                if ($t['id'] == $teil) $t = $neu;
                if ($t['start'] < $vorher || $neu['start'] <= Events::jetzt()) throw new DomainException('Bitte Reihenfolge der Kurstage beachten.');
                $vorher = $t['ende'];
            }
            Tenant::update('event_sessions',$teil,$neu);
            Audit::schreiben('geaendert','event',$id,'Termin ' . $alt['nummer'] . ' von ' . $alt['start'] . ' auf ' . $neu['start']);
        });
    }

    public static function anwesenheit(int $id, int $teil, int $reg, string $stand): void
    {
        DB::mitSperrversuch(static function () use ($id,$teil,$reg,$stand) {
            $e = Events::sperren($id);
            $a = Tenant::find('event_registrations',$reg);
            if (!$e || $e['status'] === 'abgesagt' || !in_array($stand,['offen','da','fehlt'],true)
                || !$a || $a['status'] !== 'angemeldet' || (int) $a['event_id'] !== $id
                || !Tenant::count('event_sessions','event_id=:e AND id=:i',['e'=>$id,'i'=>$teil])) {
                throw new DomainException('Keine passende Teilnahme an diesem Kurstag.');
            }
            $alt = Tenant::one('event_attendance','session_id=:s AND registration_id=:r',['s'=>$teil,'r'=>$reg]);
            if (($alt['stand'] ?? 'offen') === $stand) return;
            $werte = ['stand'=>$stand,'user_id'=>Auth::id(),'zeit_utc'=>gmdate('Y-m-d H:i:s')];
            if ($alt) Tenant::update('event_attendance',(int) $alt['id'],$werte);
            else Tenant::insert('event_attendance',$werte + ['session_id'=>$teil,'registration_id'=>$reg,'customer_id'=>$a['customer_id']]);
            Audit::schreiben('geaendert','event_registration',$reg,'Kurstag ' . $teil . ' · ' . $stand);
        });
    }
}
