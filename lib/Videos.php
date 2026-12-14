<?php
/**
 * Videos – Schwungvideos und Analysen.
 *
 * Die Analyse ist vom Video getrennt: Zu einem Video können mehrere
 * Analysen gehören (Erstaufnahme, sechs Wochen später), und eine Analyse
 * kann zwei Videos vergleichen. Zeichnungen liegen als Koordinaten im
 * JSON, nicht als gerendertes Bild – so bleiben sie später veränderbar
 * und funktionieren auf jeder Bildschirmgröße.
 *
 * KI-Hinweise und Pro-Analyse stehen in **getrennten Feldern**. Das ist
 * keine technische Feinheit, sondern die inhaltliche Grundregel: Die
 * Einschätzung der KI darf die des Trainers nie ersetzen und muss als
 * solche erkennbar bleiben.
 */
final class Videos
{
    public const ANSICHTEN = [
        'face-on'       => 'Von vorn (Face-on)',
        'down-the-line' => 'Zielline (Down the line)',
        'hinten'        => 'Von hinten',
        'oben'          => 'Von oben',
    ];

    public const WERKZEUGE = [
        'linie'    => ['Linie', 'code'],
        'kreis'    => ['Kreis', 'target'],
        'winkel'   => ['Winkel', 'activity'],
        'rechteck' => ['Rechteck', 'grid'],
        'text'     => ['Text', 'type'],
        'frei'     => ['Freihand', 'edit'],
    ];

    public static function speichern(array $daten, int $id = 0): int
    {
        $satz = array_intersect_key($daten, array_flip([
            'customer_id', 'titel', 'datei', 'vorschau', 'quelle', 'ansicht',
            'schlaeger', 'dauer_sek', 'groesse',
        ]));
        if ($id > 0) {
            Tenant::update('videos', $id, $satz);
            return $id;
        }
        $satz['user_id'] = Auth::id();
        $neu = Tenant::insert('videos', $satz);
        if ((int) ($satz['customer_id'] ?? 0) > 0) {
            Customers::aktivitaet((int) $satz['customer_id']);
        }
        Audit::schreiben('erstellt', 'video', $neu, (string) ($satz['titel'] ?? ''));
        return $neu;
    }

    public static function analyseSpeichern(array $daten, int $id = 0): int
    {
        $satz = array_intersect_key($daten, array_flip([
            'video_id', 'vergleich_video_id', 'customer_id', 'titel', 'zeichnungen',
            'pro_analyse', 'ai_analyse', 'ai_bestaetigt', 'empfehlungen', 'privat',
        ]));
        if (array_key_exists('marker_ms', $daten)) {
            $satz['marker_ms'] = max(0, min(86400000, (int) $daten['marker_ms']));
        }
        if (array_key_exists('uebung_id', $daten)) {
            $uebung = Tenant::modul('training') ? Tenant::find('exercises',(int) $daten['uebung_id']) : null;
            $satz['uebung_id'] = (int) ($uebung['id'] ?? 0);
            // Nur die ausdrücklich ausgewählte Fassung teilen, keine späteren Änderungen der Bibliothek.
            $satz['uebung_text'] = $uebung ? trim($uebung['titel'] . "\n" . $uebung['beschreibung']) : '';
        }
        // Eine neue Fassung bleibt bis zur ausdrücklichen Freigabe privat.
        $satz['status'] = 'entwurf';
        $satz['freigegeben'] = null;
        if ($id > 0) {
            Tenant::update('video_analyses', $id, $satz);
            Audit::schreiben('geaendert', 'video_analysis', $id, (string) ($satz['titel'] ?? ''));
            return $id;
        }
        $satz['user_id'] = Auth::id();
        return Tenant::insert('video_analyses', $satz);
    }

    /** Derselbe Nachweis für Portal, Videodatei und deren Vorschau. */
    public static function sichtbar(int $kunde, int $video): bool
    {
        return $kunde > 0 && Tenant::modul('video') && Tenant::count('video_analyses',
            "customer_id=:k AND video_id=:v AND status='freigegeben' AND freigegeben IS NOT NULL",
            ['k' => $kunde, 'v' => $video]) > 0;
    }

    public static function widerrufen(int $id): void
    {
        if (Tenant::updateWhere('video_analyses', ['status' => 'entwurf', 'freigegeben' => null],
                "id=:i AND status='freigegeben'", ['i' => $id])) {
            Audit::schreiben('widerrufen', 'video_analysis', $id);
        }
    }

    public static function freigeben(int $id): bool
    {
        return DB::mitSperrversuch(static function () use ($id) {
            $a = Tenant::find('video_analyses', $id);
            if (!$a || !$a['customer_id'] || $a['status'] !== 'entwurf') return false;
            $video = Tenant::find('videos', (int) $a['video_id']);
            $kunde = Tenant::find('customers', (int) $a['customer_id']);
            if (!$video || !$kunde || $video['customer_id'] != $kunde['id']) return false;
            if (!Tenant::updateWhere('video_analyses', ['status'=>'freigegeben','freigegeben'=>Util::jetzt()],
                "id=:i AND status='entwurf' AND customer_id=:k AND video_id=:v",
                ['i'=>$id, 'k'=>$kunde['id'], 'v'=>$video['id']])) return false;
            if ((string) $kunde['email'] !== '') {
                DB::nachCommit(static fn() => Mail::anKunden($kunde, 'Deine Schwunganalyse ist fertig',
                    "Hallo " . $kunde['vorname'] . ",\n\ndeine Analyse liegt im Spielerbereich unter Training bereit.",
                    ['knopf_text'=>'Analyse ansehen','knopf_url'=>Customers::zugangLink($kunde)]));
            }
            Gamification::punkte((int) $a['customer_id'], 30, 'Analyse erhalten');
            Audit::schreiben('veroeffentlicht', 'video_analysis', $id, 'Für den Kunden freigegeben');
            return true;
        });
    }

    /**
     * Die eingebaute Hinweisliste der KI-Schicht.
     *
     * Sie ersetzt keine Bildauswertung – ohne hinterlegten KI-Schlüssel
     * liefert sie typische Prüfpunkte zur gewählten Ansicht, die der Pro
     * abhakt oder verwirft. Das ist ehrlicher als eine erfundene
     * Bewegungsanalyse und im Trainingsalltag trotzdem nützlich.
     *
     * @return array<int,array{bereich:string,hinweis:string,pruefen:string}>
     */
    public static function pruefpunkte(string $ansicht): array
    {
        $gemeinsam = [
            ['bereich' => 'Balance', 'hinweis' => 'Gewichtsverlagerung zum Treffmoment',
             'pruefen' => 'Steht das Gewicht im Treffmoment überwiegend auf dem vorderen Fuß?'],
            ['bereich' => 'Tempo', 'hinweis' => 'Verhältnis Rück- zu Durchschwung',
             'pruefen' => 'Etwa 3:1 – wirkt der Rückschwung gehetzt?'],
        ];
        $ansichtsspezifisch = [
            'face-on' => [
                ['bereich' => 'Haltung', 'hinweis' => 'Kopfposition über dem Ball',
                 'pruefen' => 'Wandert der Kopf im Rückschwung seitlich aus?'],
                ['bereich' => 'Rotation', 'hinweis' => 'Hüftdrehung im Durchschwung',
                 'pruefen' => 'Öffnet sich die Hüfte zum Ziel oder bleibt sie stehen?'],
                ['bereich' => 'Körperwinkel', 'hinweis' => 'Seitliche Neigung im Treffmoment',
                 'pruefen' => 'Liegt die Schulterachse leicht nach hinten geneigt?'],
            ],
            'down-the-line' => [
                ['bereich' => 'Haltung', 'hinweis' => 'Wirbelsäulenwinkel im Stand',
                 'pruefen' => 'Bleibt der Winkel vom Ansprechen bis zum Treffmoment erhalten?'],
                ['bereich' => 'Schwungbahn', 'hinweis' => 'Schlägerposition auf halber Höhe',
                 'pruefen' => 'Liegt der Schaft parallel zur Ziellinie?'],
                ['bereich' => 'Rotation', 'hinweis' => 'Schulterdrehung im Rückschwung',
                 'pruefen' => 'Dreht die vordere Schulter hinter den Ball?'],
            ],
        ];
        return array_merge($ansichtsspezifisch[$ansicht] ?? $ansichtsspezifisch['face-on'], $gemeinsam);
    }
}
