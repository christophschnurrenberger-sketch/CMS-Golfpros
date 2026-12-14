<?php
/** Vorbereitende Lektionen. Der Zugang folgt der aktuellen Anmeldung, der Lernstand bleibt separat. */
final class Theorie
{
    public static function verfuegbar(int $id): bool
    {
        $kurs = Tenant::find('courses', $id);
        if (!Tenant::modul('courses') || !$kurs || $kurs['status'] !== 'veroeffentlicht'
            || (int) $kurs['preis_cent'] !== 0) return false;
        $lektionen = Tenant::all('course_lessons', 'course_id=:c', ['c'=>$id]);
        foreach ($lektionen as $l) {
            if (!in_array($l['art'], ['text','aufgabe'], true) || trim((string) $l['inhalt']) === '') return false;
        }
        return $lektionen !== [];
    }

    public static function fuer(int $kunde): array
    {
        if (!Tenant::modul('courses') || !Tenant::modul('events')) return [];
        $angebote = DB::all("SELECT e.theorie_id, e.titel FROM event_registrations r JOIN events e
            ON e.id=r.event_id AND e.workspace_id=r.workspace_id WHERE r.workspace_id=:w AND r.customer_id=:k
            AND r.status='angemeldet' AND e.status IN ('veroeffentlicht','laeuft','abgeschlossen')
            AND e.theorie_id>0 ORDER BY e.start DESC", ['w'=>Tenant::id(),'k'=>$kunde]);
        $liste = [];
        foreach ($angebote as $angebot) {
            $id = (int) $angebot['theorie_id'];
            if (isset($liste[$id]) || !self::verfuegbar($id)) continue;
            $e = Tenant::one('course_enrollments','customer_id=:k AND course_id=:c', ['k'=>$kunde,'c'=>$id]);
            $fertig = $e ? array_column(Tenant::all('lesson_progress','enrollment_id=:e',['e'=>$e['id']]),'lesson_id') : [];
            $lektionen = array_merge(...array_column(Courses::aufbau($id),'lektionen'));
            $offen = array_values(array_filter($lektionen, static fn($l) => !in_array($l['id'],$fertig)));
            if (!$lektionen || count($lektionen) !== Courses::lektionenAnzahl($id)) continue;
            $liste[$id] = ['angebot'=>$angebot['titel'], 'kurs'=>Tenant::find('courses',$id)['titel'],
                'naechste'=>$offen[0] ?? null, 'gesamt'=>count($lektionen), 'fertig'=>count($lektionen)-count($offen)];
        }
        return $liste;
    }

    public static function abschliessen(int $kunde, int $kurs, int $lektion): void
    {
        DB::mitSperrversuch(static function () use ($kunde, $kurs, $lektion) {
            DB::query('UPDATE customers SET status=status WHERE workspace_id=:w AND id=:i',
                ['w'=>Tenant::id(),'i'=>$kunde]);
            $schritt = self::fuer($kunde)[$kurs]['naechste'] ?? null;
            if (!$schritt || (int) $schritt['id'] !== $lektion) {
                throw new DomainException('Dieser Lernschritt ist nicht mehr offen. Bitte prüfe deinen aktuellen Stand.');
            }
            $id = Courses::einschreiben($kurs, $kunde, 0, true);
            Courses::lektionAbschliessen($id, $lektion);
        });
    }
}
