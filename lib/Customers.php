<?php
/**
 * Customers – die Kundenakte.
 *
 * Der Kunde ist der Mittelpunkt des Systems: An ihm hängen Termine,
 * Zahlungen, Pakete, Trainingspläne, Videos, Kurse und Nachrichten. Deshalb
 * liegt hier auch der Gesundheitswert – er ist keine Spielerei, sondern die
 * Antwort auf die Frage, die sich jeder selbstständige Pro morgens stellt:
 * *Wen sollte ich heute anrufen?*
 */
final class Customers
{
    /* ---------------------------------------------------------- Lesen -- */

    public static function name(array $kunde): string
    {
        return trim(((string) $kunde['vorname']) . ' ' . ((string) $kunde['nachname'])) ?: 'Ohne Namen';
    }

    public static function nameVonId(int $id): string
    {
        static $karte = [];
        if (!isset($karte[$id])) {
            $k = Tenant::find('customers', $id);
            $karte[$id] = $k ? self::name($k) : '—';
        }
        return $karte[$id];
    }

    /**
     * Gefilterte Liste.
     *
     * @param array{suche?:string,status?:string,segment?:int,tag?:string,trainer?:int,
     *              sortierung?:string,limit?:int,versatz?:int} $f
     * @return array<int,array<string,mixed>>
     */
    public static function liste(array $f = []): array
    {
        [$wo, $p] = self::bedingung($f);
        $sortierungen = [
            'name'     => 'nachname, vorname',
            'neu'      => 'id DESC',
            'aktiv'    => 'letzte_aktivitaet DESC',
            'score'    => 'health_score DESC',
            'hcp'      => 'CAST(hcp AS REAL), nachname',
        ];
        $sort = $sortierungen[$f['sortierung'] ?? 'name'] ?? $sortierungen['name'];
        return Tenant::all('customers', $wo, $p, $sort, (int) ($f['limit'] ?? 0), (int) ($f['versatz'] ?? 0));
    }

    public static function anzahl(array $f = []): int
    {
        [$wo, $p] = self::bedingung($f);
        return Tenant::count('customers', $wo, $p);
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private static function bedingung(array $f): array
    {
        $teile = [];
        $p = [];

        if (!empty($f['suche'])) {
            $teile[] = '(vorname LIKE :q OR nachname LIKE :q OR email LIKE :q OR telefon LIKE :q OR heimclub LIKE :q)';
            $p['q'] = '%' . $f['suche'] . '%';
        }
        $status = (string) ($f['status'] ?? 'aktiv');
        if ($status !== 'alle') {
            $teile[] = 'status = :status';
            $p['status'] = $status;
        }
        if (!empty($f['trainer'])) {
            $teile[] = 'trainer_id = :trainer';
            $p['trainer'] = (int) $f['trainer'];
        }
        if (!empty($f['tag'])) {
            $teile[] = 'tags LIKE :tag';
            $p['tag'] = '%"' . $f['tag'] . '"%';
        }
        if (!empty($f['segment'])) {
            $segment = Tenant::find('segments', (int) $f['segment']);
            if ($segment) {
                [$sWo, $sP] = Segments::bedingung(Util::ausJson((string) $segment['regeln']));
                if ($sWo !== '') {
                    $teile[] = '(' . $sWo . ')';
                    $p += $sP;
                }
            }
        }
        return [implode(' AND ', $teile), $p];
    }

    /* --------------------------------------------------------- Schreiben */

    public static function speichern(array $daten, int $id = 0): int
    {
        $erlaubt = [
            'vorname', 'nachname', 'email', 'telefon', 'geburtstag', 'strasse', 'plz', 'ort', 'land',
            'hcp', 'heimclub', 'ziele', 'dominante_hand', 'status', 'quelle', 'trainer_id',
            'location_id', 'tags', 'felder', 'notiz', 'newsletter',
        ];
        $satz = array_intersect_key($daten, array_flip($erlaubt));

        /*
         * Das Handicap kommt aus Formularen mit Komma herein und muss mit
         * Punkt in die Datenbank: Nur so vergleicht SQL richtig und nur so
         * liest PHP die Nachkommastelle. Formatiert wird erst bei der
         * Ausgabe, über Util::hcp().
         */
        if (array_key_exists('hcp', $satz)) {
            $roh = trim((string) $satz['hcp']);
            $satz['hcp'] = Util::hcpNormal($roh);
            $alt = $id ? (string) (Tenant::find('customers', $id)['hcp'] ?? '') : '';
            if ($roh !== '' && $satz['hcp'] === '') {
                unset($satz['hcp']);
            } elseif ($satz['hcp'] !== $alt) {
                $satz['hcp_stand'] = Util::heute();
            }
        }

        if ($id > 0) {
            Tenant::update('customers', $id, $satz);
            Audit::schreiben('geaendert', 'customer', $id, self::nameVonId($id));
            return $id;
        }

        $satz['portal_token']      = Util::token(16);
        $satz['portal_token_bis']  = date('Y-m-d H:i:s', time() + self::ZUGANG_TAGE * 86400);
        $satz['abmelde_token']     = Util::token(16);
        $satz['letzte_aktivitaet'] = Util::jetzt();
        $satz['health_score']      = 60;   // Neukunden starten wohlwollend
        $neu = Tenant::insert('customers', $satz);

        Audit::schreiben('erstellt', 'customer', $neu, trim(($satz['vorname'] ?? '') . ' ' . ($satz['nachname'] ?? '')));
        Automations::ausloesen('customer_created', ['customer_id' => $neu]);
        Notify::senden('customer', 'Neuer Kunde: ' . trim(($satz['vorname'] ?? '') . ' ' . ($satz['nachname'] ?? '')),
            'Angelegt über ' . ($satz['quelle'] ?? 'das Backend') . '.', '/app/kunde.php?id=' . $neu);

        return $neu;
    }

    public static function aktivitaet(int $kundeId): void
    {
        Tenant::update('customers', $kundeId, ['letzte_aktivitaet' => Util::jetzt()]);
    }

    /* ------------------------------------------------------------ Tags -- */

    /** @return string[] */
    public static function tags(array $kunde): array
    {
        return Util::ausJson((string) ($kunde['tags'] ?? ''), []);
    }

    public static function tagsSetzen(int $kundeId, array $tags): void
    {
        $tags = array_values(array_unique(array_filter(array_map('trim', $tags))));
        Tenant::update('customers', $kundeId, ['tags' => Util::json($tags)]);
        foreach ($tags as $name) {
            if (Tenant::count('tags', 'name = :n', ['n' => $name]) === 0) {
                Tenant::insert('tags', ['name' => $name, 'farbe' => Util::avatarFarbe($name)]);
            }
        }
    }

    /* ------------------------------------------------ Gesundheitswert -- */

    /**
     * 0–100 aus fünf Bestandteilen. Die Gewichtung ist bewusst offengelegt,
     * damit der Pro versteht, warum jemand „gefährdet“ heißt – eine Zahl,
     * die niemand erklären kann, wird nicht benutzt.
     *
     * @return array{score:int,teile:array<int,array{name:string,wert:int,max:int,text:string}>}
     */
    public static function scoreBerechnen(int $kundeId): array
    {
        $teile = [];

        /* 1. Wie lange ist der letzte Termin her? (max 30) */
        $letzte = (string) DB::value(
            "SELECT MAX(start) FROM bookings WHERE workspace_id = :w AND customer_id = :k
             AND status IN ('bestaetigt','erschienen') AND start <= :jetzt",
            ['w' => Tenant::id(), 'k' => $kundeId, 'jetzt' => Util::jetzt()],
            ''
        );
        $tage = $letzte !== '' ? Util::tageSeit($letzte) : 999;
        $wert = $tage <= 14 ? 30 : ($tage <= 30 ? 25 : ($tage <= 60 ? 17 : ($tage <= 90 ? 9 : ($tage <= 180 ? 4 : 0))));
        $teile[] = ['name' => 'Letzter Termin', 'wert' => $wert, 'max' => 30,
                    'text' => $letzte !== '' ? 'vor ' . $tage . ' Tagen' : 'noch keiner'];

        /* 2. Wie regelmäßig in den letzten 90 Tagen? (max 25) */
        $anzahl = DB::int(
            "SELECT COUNT(*) FROM bookings WHERE workspace_id = :w AND customer_id = :k
             AND status IN ('bestaetigt','erschienen') AND start >= :seit",
            ['w' => Tenant::id(), 'k' => $kundeId, 'seit' => date('Y-m-d', strtotime('-90 days'))]
        );
        $wert = min(25, $anzahl * 5);
        $teile[] = ['name' => 'Termine (90 Tage)', 'wert' => $wert, 'max' => 25, 'text' => $anzahl . ' Termine'];

        /* 3. Umsatz der letzten zwölf Monate (max 20) */
        $umsatz = Tenant::sum('orders', 'summe_cent',
            'customer_id = :k AND status = "bezahlt" AND erstellt >= :seit',
            ['k' => $kundeId, 'seit' => date('Y-m-d', strtotime('-12 months'))]);
        $wert = (int) min(20, $umsatz / 5000);   // 1000 € = volle Punktzahl
        $teile[] = ['name' => 'Umsatz (12 Monate)', 'wert' => $wert, 'max' => 20, 'text' => Util::geld($umsatz)];

        /* 4. Bewegt sich etwas im Training? (max 15) */
        $plaene = Tenant::count('plan_assignments', "customer_id = :k AND status = 'aktiv'", ['k' => $kundeId]);
        $daten  = Tenant::count('performance_entries', 'customer_id = :k AND datum >= :seit',
            ['k' => $kundeId, 'seit' => date('Y-m-d', strtotime('-90 days'))]);
        $wert = min(15, $plaene * 8 + $daten * 2);
        $teile[] = ['name' => 'Trainingsfortschritt', 'wert' => $wert, 'max' => 15,
                    'text' => $plaene . ' aktiver Plan, ' . $daten . ' Messungen'];

        /* 5. Erreicht man ihn? (max 10) */
        $kontakt = Tenant::count('communications', 'customer_id = :k AND erstellt >= :seit',
            ['k' => $kundeId, 'seit' => date('Y-m-d', strtotime('-60 days'))]);
        $wert = min(10, $kontakt * 3);
        $teile[] = ['name' => 'Kontakt (60 Tage)', 'wert' => $wert, 'max' => 10, 'text' => $kontakt . ' Nachrichten'];

        $score = 0;
        foreach ($teile as $t) {
            $score += $t['wert'];
        }
        return ['score' => (int) Util::klemmen((float) $score, 0, 100), 'teile' => $teile];
    }

    public static function scoreSpeichern(int $kundeId): int
    {
        $ergebnis = self::scoreBerechnen($kundeId);
        Tenant::update('customers', $kundeId, ['health_score' => $ergebnis['score']]);
        return $ergebnis['score'];
    }

    /** Läuft beim Öffnen des Dashboards – hält die Werte ohne Cronjob frisch. */
    public static function scoresAuffrischen(int $maximal = 40): void
    {
        foreach (Tenant::all('customers', "status = 'aktiv'", [], 'letzte_aktivitaet', $maximal) as $k) {
            self::scoreSpeichern((int) $k['id']);
        }
    }

    public static function stufe(int $score): array
    {
        if ($score >= 70) {
            return ['gesund', 'Gesund', 'erfolg'];
        }
        if ($score >= 40) {
            return ['gefaehrdet', 'Gefährdet', 'warnung'];
        }
        return ['inaktiv', 'Inaktiv', 'gefahr'];
    }

    /* ------------------------------------------------------- Kundenakte */

    /** Alles, was die Kundenseite zeigt – in einer Abfragefolge. */
    public static function akte(int $kundeId, bool $vollstaendig = false): array
    {
        $w = ['k' => $kundeId];
        return [
            'buchungen' => Tenant::all('bookings', 'customer_id = :k', $w, 'start DESC', $vollstaendig ? 0 : 40),
            'kommend'   => Tenant::all('bookings', "customer_id = :k AND start >= :jetzt AND status != 'abgesagt'",
                            $w + ['jetzt' => Util::jetzt()], 'start', $vollstaendig ? 0 : 5),
            'pakete'    => Tenant::all('customer_packages', 'customer_id = :k', $w, 'status, laeuft_ab'),
            'rechnungen'=> Tenant::all('invoices', 'customer_id = :k', $w, 'datum DESC', $vollstaendig ? 0 : 20),
            'zahlungen' => Tenant::all('payments', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 20),
            'plaene'    => DB::all('SELECT p.*, a.fortschritt, a.status AS zuweisung_status
                                    FROM plan_assignments a JOIN training_plans p ON p.id = a.plan_id AND p.workspace_id = a.workspace_id
                                    WHERE a.workspace_id = :ws AND a.customer_id = :k ORDER BY a.id DESC',
                                    ['ws' => Tenant::id(), 'k' => $kundeId]),
            'videos'    => Tenant::all('videos', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 12),
            'analysen'  => Tenant::all('video_analyses', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 12),
            'kurse'     => DB::all('SELECT e.*, c.titel FROM course_enrollments e JOIN courses c ON c.id = e.course_id AND c.workspace_id = e.workspace_id
                                    WHERE e.workspace_id = :ws AND e.customer_id = :k ORDER BY e.id DESC',
                                    ['ws' => Tenant::id(), 'k' => $kundeId]),
            'gutscheine'=> Tenant::all('vouchers', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 10),
            'notizen'   => Tenant::all('customer_notes', 'customer_id = :k', $w, 'angeheftet DESC, id DESC', $vollstaendig ? 0 : 30),
            'nachrichten'=> Tenant::all('communications', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 30),
            'leistung'  => Tenant::all('performance_entries', 'customer_id = :k', $w, 'datum DESC', $vollstaendig ? 0 : 60),
            'dokumente' => Tenant::all('documents', 'customer_id = :k', $w, 'id DESC', $vollstaendig ? 0 : 20),
            'events'    => DB::all('SELECT r.*, e.titel, e.start FROM event_registrations r JOIN events e ON e.id = r.event_id AND e.workspace_id = r.workspace_id
                                    WHERE r.workspace_id = :ws AND r.customer_id = :k ORDER BY e.start DESC' . ($vollstaendig ? '' : ' LIMIT 10'),
                                    ['ws' => Tenant::id(), 'k' => $kundeId]),
        ];
    }

    /** Zahlen für den Kopf der Kundenakte. */
    public static function kennzahlen(int $kundeId): array
    {
        return [
            'umsatz'     => Tenant::sum('orders', 'summe_cent', 'customer_id = :k AND status = "bezahlt"', ['k' => $kundeId]),
            'termine'    => Tenant::count('bookings', "customer_id = :k AND status IN ('bestaetigt','erschienen')", ['k' => $kundeId]),
            'offen'      => Tenant::sum('invoices', 'summe_cent - bezahlt_cent',
                            'customer_id = :k AND status IN ("offen","ueberfaellig")', ['k' => $kundeId]),
            'einheiten'  => Tenant::sum('customer_packages', 'einheiten_gesamt - einheiten_genutzt',
                            'customer_id = :k AND status = "aktiv"', ['k' => $kundeId]),
            'seit'       => (string) DB::value('SELECT erstellt FROM customers WHERE id = :k AND workspace_id = :w',
                            ['k' => $kundeId, 'w' => Tenant::id()], ''),
        ];
    }

    /* ------------------------------------------------------ Portalzugang */

    /**
     * Ein frischer Zugangslink – befristet, für den Versand per E-Mail.
     *
     * Der Schlüssel wird bei jedem Versand neu gezogen und bekommt eine
     * Frist. Damit hört eine weitergeleitete Terminbestätigung von vor
     * zwei Jahren auf, ein Generalschlüssel zu sein: Sie läuft ab, und
     * die nächste Mail entwertet sie ohnehin.
     *
     * Bewusst *nicht* einmalig: Wer die Bestätigung auf dem Telefon
     * öffnet und abends noch einmal am Rechner, soll nicht vor einer
     * Fehlermeldung stehen. Die Frist erledigt den eigentlichen Fall –
     * die alte Mail im Postfach – und kostet niemanden etwas.
     */
    public const ZUGANG_TAGE = 14;

    public static function zugangLink(array $kunde): string
    {
        $id = (int) ($kunde['id'] ?? 0);
        if ($id <= 0) {
            return App::absolut('/portal/');
        }
        $token = Util::token(16);
        Tenant::update('customers', $id, [
            'portal_token'     => $token,
            'portal_token_bis' => date('Y-m-d H:i:s', time() + self::ZUGANG_TAGE * 86400),
        ]);
        return App::absolut('/portal/?t=' . rawurlencode($token));
    }

    /**
     * Der Abmeldelink des Newsletters – dauerhaft und ohne Frist.
     *
     * Er hängt an einem eigenen Schlüssel. Ein Abmeldelink, der abläuft,
     * ist keiner: Wer sich nicht mit zwei Klicks abmelden kann, drückt
     * auf „Spam", und das beschädigt die Zustellbarkeit aller künftigen
     * Mails. Er führt auch nur zum Abmelden, nicht ins Portal.
     */
    public static function abmeldeLink(array $kunde): string
    {
        $id    = (int) ($kunde['id'] ?? 0);
        $token = trim((string) ($kunde['abmelde_token'] ?? ''));
        if ($token === '' && $id > 0) {
            $token = Util::token(16);
            Tenant::update('customers', $id, ['abmelde_token' => $token]);
        }
        return App::absolut('/abmelden-newsletter.php?t=' . rawurlencode($token));
    }

    /**
     * Zugangslink ohne neuen Schlüssel – für die Anzeige im Backend.
     *
     * Der Trainer sieht ihn in der Kundenakte, um ihn vorzulesen oder zu
     * kopieren. Würde allein das Öffnen der Akte den Schlüssel wechseln,
     * wäre die Mail von gestern jedes Mal entwertet.
     */
    public static function portalLink(array $kunde): string
    {
        return App::absolut('/portal/?t=' . rawurlencode((string) ($kunde['portal_token'] ?? '')));
    }

    /* -------------------------------------------------------- Löschen -- */

    /**
     * Vollständige Löschung nach Artikel 17 DSGVO. Bezahlte Rechnungen
     * bleiben – für sie gilt die handelsrechtliche Aufbewahrungsfrist, die
     * das Löschrecht an dieser Stelle überwiegt. Der Bezug zum Kunden wird
     * dabei gekappt und der Name in der Rechnung eingefroren; der Beleg
     * bleibt gültig, die Akte verschwindet.
     */
    public static function loeschen(int $kundeId): void
    {
        $kunde = Tenant::find('customers', $kundeId);
        if (!$kunde) {
            return;
        }
        DB::transaktion(function () use ($kundeId, $kunde) {
            $p = ['w' => Tenant::id(), 'k' => $kundeId];
            Tenant::deleteWhere('lesson_progress', 'enrollment_id IN
                (SELECT id FROM course_enrollments WHERE workspace_id=:w AND customer_id=:k)', $p);
            foreach (['automation_runs', 'tasks', 'communications'] as $tabelle) {
                Tenant::deleteWhere($tabelle, 'lead_id IN
                    (SELECT id FROM leads WHERE workspace_id=:w AND customer_id=:k) AND (customer_id=0 OR customer_id=:id)',
                    $p + ['id' => $kundeId]);
            }
            // Platzanzahl und gebuchte Preise bleiben für die Reiseabrechnung erhalten.
            Tenant::updateWhere('trip_signups', ['customer_id'=>0, 'name'=>'Gelöschter Kunde', 'email'=>'',
                'telefon'=>'', 'mitreisender'=>'', 'hcp'=>'', 'notiz'=>'', 'reisende'=>'[]'],
                'customer_id=:k', ['k'=>$kundeId]);
            Tenant::updateWhere('vouchers', ['customer_id'=>0], 'customer_id=:k', ['k'=>$kundeId]);
            foreach (Tenant::all('training_plans', "customer_id=:k AND status='entwurf' AND vorlage=0", ['k'=>$kundeId]) as $plan) {
                if (!Tenant::count('plan_assignments', 'plan_id=:p AND customer_id!=:k', ['p'=>$plan['id'],'k'=>$kundeId])) {
                    Tenant::deleteWhere('plan_items','plan_id=:p',['p'=>$plan['id']]);
                    Tenant::delete('training_plans',(int) $plan['id']);
                }
            }
            Tenant::updateWhere('training_plans', ['customer_id'=>0], 'customer_id=:k', ['k'=>$kundeId]);
            foreach (['reminders', 'automation_runs', 'campaign_deliveries', 'leads', 'tasks', 'bookings', 'customer_packages', 'package_movements', 'customer_notes', 'communications',
                      'training_attempts', 'training_tasks', 'performance_entries', 'videos', 'video_analyses', 'plan_assignments',
                      'course_enrollments', 'event_registrations', 'event_attendance', 'weather_drafts', 'documents', 'consents',
                      'event_entwuerfe', 'event_korrekturen', 'event_nachweise',
                      'customer_badges', 'customer_gamification', 'challenge_participants',
                      'waitlist', 'booking_participants'] as $tabelle) {
                Tenant::deleteWhere($tabelle, 'customer_id = :k', ['k' => $kundeId]);
            }
            Tenant::updateWhere('invoices', ['customer_id' => 0], 'customer_id = :k', ['k' => $kundeId]);
            Tenant::updateWhere('orders', ['customer_id' => 0, 'email' => '', 'name' => 'Gelöschter Kunde'],
                'customer_id = :k', ['k' => $kundeId]);
            Tenant::updateWhere('payments', ['customer_id' => 0], 'customer_id = :k', ['k' => $kundeId]);
            Tenant::delete('customers', $kundeId);
        });
        Audit::schreiben('geloescht', 'customer', $kundeId, 'DSGVO-Löschung');
    }

    /** Vollständiger Datensatz zum Export – Artikel 20 DSGVO. */
    public static function export(int $kundeId): array
    {
        $kunde = Tenant::find('customers', $kundeId);
        if (!$kunde) {
            return [];
        }
        unset($kunde['portal_passwort'], $kunde['portal_token'], $kunde['abmelde_token'], $kunde['notiz']);
        $p = ['k' => $kundeId];
        $akte = self::akte($kundeId, true);
        unset($akte['notizen']);
        foreach ($akte['nachrichten'] as $i=>$nachricht) {
            $akte['nachrichten'][$i]['text'] = preg_replace('~([?&]t=)[a-zA-Z0-9_-]+~', '$1[entfernt]', (string) $nachricht['text']);
        }
        foreach (['analysen'=>['privat','ai_analyse'], 'videos'=>['datei','vorschau'], 'dokumente'=>['pfad']] as $teil=>$intern) {
            $akte[$teil] = array_map(static fn(array $zeile) => array_diff_key($zeile, array_flip($intern)), $akte[$teil]);
        }
        $akte['analysen'] = array_values(array_filter($akte['analysen'], static fn($a) => $a['status'] === 'freigegeben'));
        return [
            'lektionen' => DB::all('SELECT p.* FROM lesson_progress p JOIN course_enrollments e
                ON e.id=p.enrollment_id AND e.workspace_id=p.workspace_id WHERE e.workspace_id=:w AND e.customer_id=:k',
                $p + ['w'=>Tenant::id()]),
            'reisen' => Tenant::all('trip_signups', 'customer_id=:k', $p, 'id', 0, 0,
                'trip_id,name,email,telefon,hcp,zimmer,preis_cent,personen,anzahlung_cent,rest_faellig,status,erstellt'),
            'anfragen' => Tenant::all('leads', 'customer_id=:k', $p, 'id', 0, 0, 'quelle,interesse,nachricht,stufe,erstellt'),
            'einwilligungen' => Tenant::all('consents', 'customer_id=:k', $p, 'id', 0, 0,
                'typ,anmeldung_id,erteilt,text,quelle,erstellt'),
            'stammdaten' => $kunde,
            'trainingsaufgaben' => Tenant::all('training_tasks', 'customer_id = :k', $p),
            'trainingsergebnisse' => Tenant::all('training_attempts', 'customer_id = :k', $p),
            'paketbewegungen' => Tenant::all('package_movements', 'customer_id = :k', $p),
            'wetterentwuerfe' => Tenant::all('weather_drafts', 'customer_id=:k', $p),
            'kurstage' => Tenant::all('event_attendance', 'customer_id=:k', $p),
            'kursteilnahmen' => Tenant::all('event_registrations', 'customer_id = :k', $p),
            'kurswuensche' => Tenant::all('consents', "customer_id = :k AND typ = 'platzreife_email'", $p,
                'id', 0, 0, 'typ, anmeldung_id, erteilt, text, quelle, erstellt'),
            'kursentwuerfe' => Tenant::all('event_entwuerfe', 'customer_id = :k', $p),
            'kursnachweise' => Tenant::all('event_nachweise', 'customer_id = :k', $p),
            'kurskorrekturen' => Tenant::all('event_korrekturen', 'customer_id = :k', $p),
        ] + $akte;
    }
}
