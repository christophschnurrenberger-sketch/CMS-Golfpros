<?php
/** Pro ausgewähltem Vorgang eine Transaktion. Keine automatische Zustellung oder Erstattung. */
final class Wetter
{
    private static function erlaubt(bool $event): bool
    {
        $bereich = $event ? 'events' : 'bookings';
        return Auth::darf('modul.' . $bereich) && Auth::darf($bereich . '.write') && Auth::darf($bereich . '.view');
    }

    public static function vorschau(int $ort, string $von, string $bis): array
    {
        if (empty(Tenant::find('locations',$ort)['aktiv']) || Events::ortszeit($von) >= Events::ortszeit($bis)) {
            throw new DomainException('Bitte aktiven Standort und gültiges Zeitfenster auswählen.');
        }
        $liste = [];
        foreach (['b'=>'bookings','e'=>'events'] as $art=>$tabelle) {
            if (!self::erlaubt($art === 'e')) continue;
            $wo = 'location_id=:ort AND start<:bis AND ende>:von AND ende>:jetzt AND ' .
                ($art === 'e' ? "status IN ('geplant','veroeffentlicht','laeuft')" : "status IN ('angefragt','bestaetigt')");
            $p = ['ort'=>$ort,'von'=>$von,'bis'=>$bis,'jetzt'=>Events::jetzt()];
            if (Auth::rolle() === 'trainer') {
                $wo .= ' AND trainer_id=:pro';
                $p['pro'] = Auth::id();
            }
            foreach (Tenant::all($tabelle,$wo,$p,'start') as $satz) {
                $liste[$art . $satz['id']] = self::eintrag($art, $satz);
            }
            if ($art === 'e') {
                // Eigene Schlüssel für Kurstage. Sie erscheinen nur zur Einzelprüfung im Event.
                foreach (DB::all('SELECT * FROM ' . Kursreihe::KALENDER . ' WHERE workspace_id=:ws AND ' . $wo,
                        $p + ['ws'=>Tenant::id()]) as $teil) {
                    $teil['titel'] .= ' · Kurstag ' . $teil['nummer'];
                    $liste['s' . $teil['session_id']] = self::eintrag('e', $teil);
                }
            }
        }
        uasort($liste,static fn($a,$b)=>strcmp($a['start'],$b['start']));
        return $liste;
    }

    private static function eintrag(string $art, array $satz): array
    {
        $id = (int) $satz['id'];
        $personen = [];
        if ($art === 'e') {
            foreach (Events::anmeldungen($id,'alle') as $a) {
                if (!in_array($a['status'],['angemeldet','warteliste'],true)) continue;
                $personen[(int) $a['customer_id']] = $a['status'] === 'warteliste' ? 'Warteliste'
                    : ($a['bezahlt'] || !$satz['preis_cent'] ? 'Teilnahme' : 'Zahlung offen');
            }
        } elseif ($satz['customer_id']) {
            $personen[(int) $satz['customer_id']] = $satz['customer_package_id'] ? 'Paketeinheit'
                : ($satz['bezahlt'] || !$satz['preis_cent'] ? 'Training' : 'Zahlung offen');
        }
        $hash = hash_hmac('sha256',Util::json([$art,$satz,$personen]),Auth::csrf());
        return ['personen'=>$personen,'hash'=>$hash,'serie'=>$art==='e' && Kursreihe::teile($id)] + $satz;
    }

    public static function anwenden(string $key, string $hash, string $aktion, string $zeit): string
    {
        if (!preg_match('/^[be][1-9][0-9]*$/D',$key) || !in_array($aktion,['absagen','ersetzen'],true)
            || !self::erlaubt($key[0] === 'e')) throw new DomainException('Ungültige Auswahl.');
        $id = (int) substr($key,1);
        $event = $key[0] === 'e';
        return DB::mitSperrversuch(static function () use ($id,$event,$key,$hash,$aktion,$zeit) {
            $satz = $event ? Events::sperren($id) : Bookings::sperren($id);
            if (!$satz || (Auth::rolle() === 'trainer' && $satz['trainer_id'] != Auth::id())) {
                throw new DomainException('Kein Zugriff auf diesen Termin.');
            }
            if ($aktion === 'ersetzen') Terminplan::sperren((int) $satz['trainer_id']);
            $e = self::eintrag($key[0],$satz);
            if (!hash_equals($e['hash'],$hash) || $e['ende'] <= Events::jetzt() || $e['status']==='abgesagt') {
                throw new DomainException('Termin wurde geändert. Bitte neu prüfen.');
            }
            if ($e['serie']) throw new DomainException('Kursreihe im Event einzeln prüfen.');
            $neu = '';
            if ($aktion === 'ersetzen') {
                $neu = str_replace('T',' ',$zeit) . ':00';
                $ab = Events::ortszeit($neu);
                if ($neu <= Events::jetzt() || $neu === $e['start']) throw new DomainException('Bitte einen neuen künftigen Termin wählen.');
                if ($event) {
                    $trainer = (int) $e['trainer_id'];
                    $ort = (int) $e['location_id'];
                    $team = Terminplan::team([],$trainer,$ort);
                    if (!isset($team[$trainer])) throw new DomainException('Bitte zuerst den Trainer im Event prüfen.');
                    $dauer = Events::ortszeit($e['ende'])->getTimestamp() - Events::ortszeit($e['start'])->getTimestamp();
                    $ende = Terminplan::plus($ab,intdiv($dauer,60));
                    $plan = new Terminplan([], $team[$trainer], substr($neu,0,10), $ort, false, 0, $id);
                    if ($plan->platz($neu,$ende) === null) throw new DomainException('Ersatztermin nicht verfügbar.');
                    Events::speichern(['start'=>$neu,'ende'=>$ende],$id);
                } else {
                    [$ok,$fehler] = Bookings::umbuchen($id,$neu);
                    if (!$ok) throw new DomainException($fehler);
                }
            } elseif ($event) {
                Events::speichern(['status'=>'abgesagt'],$id);
                Tenant::deleteWhere('event_holds','event_id=:e',['e'=>$id]);
            } else {
                Bookings::absagen($id,'Wetter',true,0,false);
            }
            $text = 'Wegen des Wetters entfällt „' . $e['titel'] . '“ am ' . Util::datumZeit($e['start']) . ' Uhr.'
                . ($neu ? ' Neuer Termin am ' . Util::datumZeit($neu) . ' Uhr.' : '');
            foreach ($e['personen'] as $kunde=>$hinweis) {
                Tenant::insert('weather_drafts', ['user_id'=>Auth::id(),'customer_id'=>$kunde,'bezug'=>$key,'hash'=>$hash,
                    'text'=>$text . ($hinweis === 'Warteliste' ? ' Du warst auf der Warteliste.' : '')]);
            }
            $ergebnis = $neu ? 'Ersatz am ' . Util::datumZeit($neu) : 'Abgesagt';
            Audit::schreiben('geaendert',$event ? 'event' : 'booking',$id,'Wetter · ' . $ergebnis);
            return $ergebnis;
        });
    }
}
