<?php
/** Serverentscheid für die ausdrücklich freigegebene Einzelanmeldung ohne Onlinezahlung. */
final class EventGast
{
    public static function modus(array $e): string
    {
        return Events::freiePlaetze($e) ? 'platz' : ($e['warteliste'] ? 'warteliste' : 'voll');
    }

    public static function angebot(array $e, string $modus): string
    {
        return hash_hmac('sha256', Util::json([$e['workspace_id'], $e['id'], $e['titel'], $e['beschreibung'],
            Events::details($e), $e['storno'], $e['kursrolle'], $modus]), Auth::csrf());
    }

    /** Nur Kursdaten, weder Teilnehmerdaten noch Anmeldelinks. RFC 5545 in UTC. */
    public static function kalender(array $event): string
    {
        $text = static fn(string $s) => strtr($s, ["\\" => "\\\\", "\r" => '', "\n" => '\n', ',' => '\,', ';' => '\;']);
        $zeit = static fn(string $s) => gmdate('Ymd\THis\Z', Events::ortszeit($s)->getTimestamp());
        $uid = hash('sha256', App::host() . ':' . Tenant::id() . ':' . $event['id']);
        $zeilen = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//TeePilot//Kurs//DE'];
        foreach (array_merge([$event], Kursreihe::teile((int) $event['id'])) as $i=>$t) {
            array_push($zeilen, 'BEGIN:VEVENT', 'UID:' . $uid . ($i ? '-' . $i : ''), 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
                'DTSTART:' . $zeit($t['start']), 'DTEND:' . $zeit($t['ende']), 'SUMMARY:' . $text($event['titel']),
                'LOCATION:' . $text(Events::ort($event)), 'END:VEVENT');
        }
        $zeilen[] = 'END:VCALENDAR';
        $datei = '';
        foreach ($zeilen as $zeile) {
            while (strlen($zeile) > 75) {
                $teil = mb_strcut($zeile, 0, 75, 'UTF-8');
                $datei .= $teil . "\r\n";
                $zeile = ' ' . substr($zeile, strlen($teil));
            }
            $datei .= $zeile . "\r\n";
        }
        return $datei;
    }

    public static function buchen(int $id, ?array $kunde): int
    {
        return DB::mitSperrversuch(static function () use ($id, $kunde) {
            $e = Events::sperren($id);
            if (!$e || !Events::offen($e) || $e['buchungsweg'] !== 'vorort' || !Events::verfuegbar()) {
                throw new DomainException('Der Kurs ist nicht mehr buchbar.');
            }
            $modus = self::modus($e);
            if ($modus === 'voll' || !hash_equals(self::angebot($e, $modus), App::post('angebot'))) {
                throw new DomainException('Das Angebot hat sich geändert. Bitte prüfe die aktuellen Angaben.');
            }
            if (!App::postBool('einwilligung') || Oeffentlich::istRoboter()) {
                throw new DomainException('Bitte bestätige die Datenverarbeitung für die Anmeldung.');
            }
            if ($kunde) {
                $kundeId = (int) $kunde['id'];
            } else {
                $vor = App::post('vorname');
                $nach = App::post('nachname');
                $email = strtolower(App::post('email'));
                if (!$vor || !$nach || mb_strlen($vor) > 80 || mb_strlen($nach) > 80
                    || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Bitte Vorname, Nachname und gültige E-Mail angeben.');
                }
                $kundeId = Customers::speichern(['vorname' => $vor, 'nachname' => $nach, 'email' => $email,
                    'quelle' => 'Kursanmeldung', 'newsletter' => 0]);
            }
            $antwort = Events::anmelden($id, $kundeId);
            if (!isset($antwort[3])) {
                throw new DomainException($antwort[1]);
            }
            Oeffentlich::einwilligung($kundeId, 0, 'event', 'Datenverarbeitung für diese Anmeldung.', 'event.php#' . $antwort[3]);
            if ($e['kursrolle'] === 'schnupperkurs' && App::postBool('kurswunsch')) {
                Kurskontakt::wunsch($antwort[3], $kundeId, true, 'gast');
            }
            return $antwort[3];
        });
    }
}
