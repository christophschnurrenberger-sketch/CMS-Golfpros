<?php
/**
 * Events – Workshops, Camps, Turniere, Golfreisen.
 *
 * Ein Event ist kein Termin: Es hat Teilnehmer, ein Limit, eine Warteliste
 * und einen Check-in. Deshalb eine eigene Tabelle statt einer Sonderform
 * der Buchung – sonst wäre jede Abfrage auf den Kalender mit „und wenn es
 * ein Event ist, dann anders" gespickt.
 */
final class Events
{
    public const ARTEN = [
        'workshop' => ['Workshop', 'events'],
        'camp'     => ['Camp', 'flag'],
        'gruppe'   => ['Gruppentraining', 'customers'],
        'reise'    => ['Golfreise', 'globe'],
        'turnier'  => ['Turnier', 'trophy'],
    ];

    public const ROLLEN = ['neutral' => 'Keine Zuordnung', 'schnupperkurs' => 'Schnupperkurs', 'platzreife' => 'Platzreife'];

    public static function preis(string $wert): int
    {
        if (!preg_match('/^\d{1,8}([,.]\d{1,2})?$/D', $wert) || Util::centAus($wert) > 2147483647) {
            throw new DomainException('Bitte einen gültigen Betrag angeben, für kostenlose Teilnahme 0.');
        }
        return Util::centAus($wert);
    }

    /** Lokale Kurszeiten wie im Bestand. Keine Normalisierung von Zeitlücken oder Doppelstunden. */
    public static function ortszeit(string $zeit): DateTimeImmutable
    {
        $zone = new DateTimeZone(Tenant::workspace()['zeitzone'] ?: 'Europe/Berlin');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $zeit, $zone);
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $zeit) {
            throw new DomainException('Datum oder Uhrzeit ist am Standort ungültig.');
        }
        $ts = $dt->getTimestamp();
        foreach ($zone->getTransitions($ts - 86400, $ts + 86400) ?: [] as $wechsel) {
            $diff = $dt->getOffset() - $wechsel['offset'];
            if ($diff && $dt->setTimestamp($ts + $diff)->format('Y-m-d H:i:s') === $zeit) {
                throw new DomainException('Diese Zeit kommt bei der Zeitumstellung zweimal vor. Bitte andere Uhrzeit wählen.');
            }
        }
        return $dt;
    }

    public static function jetzt(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(Tenant::workspace()['zeitzone'] ?: 'Europe/Berlin')))
            ->format('Y-m-d H:i:s');
    }

    public static function ort(array $e): string
    {
        return trim((string) $e['ort_text']) ?: self::ortName((int) $e['location_id']);
    }

    public static function details(array $e): string
    {
        $dauer = '';
        if ($e['kursrolle'] !== 'neutral' && $e['start'] && $e['ende']) {
            try {
                $minuten = (self::ortszeit($e['ende'])->getTimestamp() - self::ortszeit($e['start'])->getTimestamp()) / 60;
                if ($minuten > 0 && $minuten <= 1440) $dauer = ' · ' . (int) $minuten . ' Min.';
            } catch (DomainException $fehler) {
                $dauer = ' · Uhrzeit prüfen';
            }
        }
        $teile = $e['kursrolle'] === 'platzreife' && !empty($e['id']) ? Kursreihe::teile((int) $e['id']) : [];
        $zusatz = '';
        foreach ($teile as $t) {
            $zusatz .= ' · ' . Util::datumZeit($t['start']) . ' – ' . Util::uhrzeit($t['ende']) . ' Uhr';
        }
        return Util::datumZeit($e['start']) . ' – ' . Util::datumZeit($e['ende']) . $dauer . $zusatz . ' · ' . self::ort($e)
            . ($teile ? ' · Alle vier Termine am selben Ort · Gesamtpreis' : '')
            . ' · ' . Util::geld((int) $e['preis_cent'], Tenant::waehrung()) . ' pro Person';
    }

    private static function passt(array $quelle, ?array $ziel): bool
    {
        return $ziel && $quelle['kursrolle'] === 'schnupperkurs' && $ziel['kursrolle'] === 'platzreife'
            && self::offen($ziel) && $ziel['start'] >= $quelle['ende'] && $ziel['ende'] > $ziel['start'];
    }

    /** Schlüssel sind Event-IDs in Prioritätsreihenfolge. Ungültige Referenzen intern sichtbar lassen. */
    public static function ziele(array $quelle, bool $intern = false): array
    {
        $liste = [];
        foreach (Util::ausJson((string) $quelle['folgeziele'], []) as $id) {
            $ziel = Tenant::find('events', (int) $id);
            if (self::passt($quelle, $ziel)) {
                $liste[$id] = $ziel;
            } elseif ($intern) {
                $liste[$id] = null;
            }
        }
        return $liste;
    }

    public static function prioritaeten(array $raenge): array
    {
        $ziele = [];
        foreach ($raenge as $id => $rang) {
            if ($rang === '') {
                continue;
            }
            if (!is_scalar($rang) || !ctype_digit((string) $rang) || (int) $rang < 1 || isset($ziele[(int) $rang])) {
                throw new DomainException('Jede Priorität einmal vergeben, beginnend mit 1.');
            }
            $ziele[(int) $rang] = (int) $id;
        }
        ksort($ziele);
        return array_values($ziele);
    }

    /** Nur schuleigene, statische HTTPS-Ziele ohne Zugang, Parameter oder freie Pfadkennungen. */
    public static function externerLink(string $url): bool
    {
        return strlen($url) <= 300 && filter_var($url, FILTER_VALIDATE_URL)
            && preg_match('~^https://(?:[a-z0-9-]+[.])+[a-z]{2,63}(?:/(?:de|en|fr|it|golf|platzreife|buchung|booking|kurse|courses|anmeldung|events)){0,4}/?$~iD', $url)
            && !preg_match('~[.](?:localhost|local|internal)(?:/|$)~i', $url);
    }

    private static function kursdaten(array $daten, array $alt, int $id): array
    {
        $e = $daten + $alt + ['kursrolle' => 'neutral', 'buchungsweg' => 'intern', 'storno' => '', 'ort_text' => '', 'location_id' => 0];
        if (!isset(self::ROLLEN[$e['kursrolle']]) || !isset(self::ARTEN[$e['art'] ?? 'workshop'])
            || !in_array($e['status'] ?? 'geplant', ['geplant','veroeffentlicht','laeuft','abgeschlossen','abgesagt'], true)
            || trim($e['titel'] ?? '') === '' || mb_strlen($e['titel']) > 200) {
            throw new DomainException('Bitte Titel, Veranstaltungsform und Kursrolle prüfen.');
        }
        if (isset($daten['start']) || isset($daten['ende'])) {
            if (self::ortszeit($e['start'] ?? '') >= self::ortszeit($e['ende'] ?? '')) {
                throw new DomainException('Das Ende muss nach dem Beginn liegen.');
            }
        }
        if (!empty($e['location_id']) && !Tenant::find('locations', (int) $e['location_id'])) {
            throw new DomainException('Unbekannter Standort.');
        }
        if (!in_array($e['buchungsweg'], ['intern', 'vorort', 'extern'], true) || mb_strlen($e['storno']) > 500) {
            throw new DomainException('Bitte Buchungsweg und Stornobedingung prüfen.');
        }
        if ($e['buchungsweg'] === 'extern' || ($alt['buchungsweg'] ?? '') === 'extern') {
            if (($e['buchungsweg'] !== ($alt['buchungsweg'] ?? '') || ($e['extern_url'] ?? '') !== ($alt['extern_url'] ?? ''))
                && (!Auth::darf('website.write') || !Auth::darf('events.write') || Support::aktiv())) {
                throw new DomainException('Bitte die Schulleitung um Freigabe des externen Links bitten.');
            }
            if ($e['buchungsweg'] === 'extern' && ($e['kursrolle'] !== 'platzreife'
                || !self::externerLink($e['extern_url'] ?? '') || ($id && self::aktiv($id)))) {
                throw new DomainException('Externe Buchung erfordert Platzreife ohne lokale Anmeldungen und eine öffentliche HTTPS-Adresse.');
            }
        }
        if ($e['buchungsweg'] !== 'extern') $daten['extern_url'] = '';
        if ($e['buchungsweg'] === 'vorort' && (self::ort($e) === '' || trim($e['storno']) === ''
            || !isset($e['preis_cent']) || $e['preis_cent'] < 0)) {
            throw new DomainException('Für die Gastbuchung bitte Treffpunkt, Preis und Stornobedingung angeben.');
        }
        if (isset($daten['theorie_id']) && (int) $daten['theorie_id'] !== (int) ($alt['theorie_id'] ?? 0)
            && (int) $daten['theorie_id'] !== 0 && !Theorie::verfuegbar((int) $daten['theorie_id'])) {
            throw new DomainException('Bitte einen veröffentlichten, kostenfreien Theoriebaustein mit Text oder Aufgabe auswählen.');
        }
        if (array_key_exists('folgeziele', $daten)) {
            $vorher = Util::ausJson((string) ($alt['folgeziele'] ?? ''), []);
            $ziele = array_values(array_unique(array_map('intval', $daten['folgeziele'])));
            foreach ($ziele as $ziel) {
                if ($ziel === $id || $e['kursrolle'] !== 'schnupperkurs'
                    || (!in_array($ziel, $vorher, true) && !self::passt($e, Tenant::find('events', $ziel)))) {
                    throw new DomainException('Nur spätere, veröffentlichte Platzreifekurse dieser Schule zuordnen.');
                }
            }
            $daten['folgeziele'] = Util::json($ziele);
        }
        return $daten;
    }

    public static function speichern(array $daten, int $id = 0): int
    {
        return DB::mitSperrversuch(static fn() => self::schreiben($daten, $id));
    }

    private static function schreiben(array $daten, int $id): int
    {
        $alt = $id ? self::sperren($id) : [];
        if ($alt === null) {
            throw new DomainException('Dieses Event wurde nicht gefunden.');
        }
        $zeit = $daten + $alt;
        $trainer = (int) ($zeit['trainer_id'] ?? 0);
        if ($trainer) Terminplan::sperren($trainer, (int) ($alt['trainer_id'] ?? 0));
        $teile = $id ? Kursreihe::teile($id) : [];
        if ($teile) {
            foreach (['start','ende','trainer_id','location_id','ort_text','kursrolle','buchungsweg','preis_cent'] as $feld) {
                if ($zeit[$feld] != $alt[$feld]) throw new DomainException('Bitte die einzelne Einheit in der Kursreihe bearbeiten. Der Haupttermin und Gesamtpreis bleiben erhalten.');
            }
        }
        $ort = (int) ($zeit['location_id'] ?? 0);
        $zuordnung = $trainer != ($alt['trainer_id'] ?? 0) || $ort != ($alt['location_id'] ?? 0);
        if ($zuordnung && $ort && empty(Tenant::find('locations', $ort)['aktiv'])) {
            throw new DomainException('Bitte einen aktiven Standort dieser Schule wählen.');
        }
        if ($trainer && !empty($zeit['start']) && !empty($zeit['ende']) && ($zeit['status'] ?? '') !== 'abgesagt'
            && (!$alt || $zuordnung || $alt['start'] !== $zeit['start'] || $alt['ende'] !== $zeit['ende']
                || $alt['status'] === 'abgesagt')) {
            if (!isset(Terminplan::team([], $trainer, $ort)[$trainer])) {
                throw new DomainException('Bitte einen aktiven Trainer für diesen Standort auswählen.');
            }
            foreach (array_merge([$zeit], $teile) as $termin) {
                Terminplan::eventPruefen($trainer, $id, $termin['start'], $termin['ende']);
            }
        }
        if (isset($daten['kapazitaet']) && (!filter_var($daten['kapazitaet'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 2147483647]])
            || ($id && (int) $daten['kapazitaet'] < self::belegt($id) + Checkout::gehalten($id)))) {
            throw new DomainException('Bitte eine positive Platzzahl mindestens in Höhe der Belegung angeben.');
        }
        $daten = self::kursdaten($daten, $alt, $id);
        $satz = array_intersect_key($daten, array_flip([
            'theorie_id', 'kursrolle', 'folgeziele', 'buchungsweg', 'extern_url', 'storno', 'titel', 'art', 'beschreibung', 'bild', 'start', 'ende', 'location_id',
            'ort_text', 'kapazitaet', 'preis_cent', 'trainer_id', 'warteliste', 'status',
        ]));
        if (isset($daten['titel'])) {
            $satz['slug'] = Util::slug((string) $daten['titel']);
        }
        if ($id > 0) {
            Tenant::update('events', $id, $satz);
            return $id;
        }
        $neu = Tenant::insert('events', $satz);
        Audit::schreiben('erstellt', 'event', $neu, (string) ($satz['titel'] ?? ''));
        return $neu;
    }

    public static function anmeldungen(int $eventId, string $status = 'angemeldet'): array
    {
        $wo = 'event_id = :e';
        $p  = ['e' => $eventId];
        if ($status !== 'alle') {
            $wo .= ' AND status = :s';
            $p['s'] = $status;
        }
        return Tenant::all('event_registrations', $wo, $p, 'id');
    }

    public static function belegt(int $eventId): int
    {
        return Tenant::count('event_registrations', "event_id = :e AND status = 'angemeldet'", ['e' => $eventId]);
    }

    public static function freiePlaetze(array $event): int
    {
        return max(0, (int) $event['kapazitaet'] - self::belegt((int) $event['id']) - Checkout::gehalten((int) $event['id']));
    }

    /** Die ersten zwei Felder entsprechen dem bisherigen Vertrag. */
    public static function anmelden(int $eventId, int $kundeId, int $orderId = 0, int $quelle = 0): array
    {
        return DB::mitSperrversuch(static function () use ($eventId, $kundeId, $orderId, $quelle) {
            $event = self::sperren($eventId);
            $kunde = Tenant::find('customers', $kundeId);
            if (!$event || $event['buchungsweg'] === 'extern' || !$kunde || $kunde['status'] !== 'aktiv' || !self::verfuegbar()
                || (!self::offen($event) && !($orderId === 0 && $event['status'] === 'geplant'
                    && $event['start'] > self::jetzt() && Auth::darf('events.write')))) {
                return [false, 'Keine Anmeldung möglich.', 'ungueltig'];
            }
            if ($orderId && ($event['buchungsweg'] !== 'intern' || !Tenant::count('orders',
                "id = :o AND customer_id = :k AND status = 'bezahlt'", ['o' => $orderId, 'k' => $kundeId])
                || !Tenant::count('order_items', "order_id = :o AND event_id = :e AND menge = 1 AND platzstatus = 'offen'",
                    ['o' => $orderId, 'e' => $eventId]))) {
                return [false, 'Bestellung und Kurs bitte abgleichen.', 'ungueltig'];
            }
            $belegt = 0;
            foreach (self::aktiv($eventId) as $a) {
                if ((int) $a['customer_id'] === $kundeId) {
                    return [false, 'Diese Person ist bereits erfasst.', 'erfasst'];
                }
                if ($a['status'] === 'angemeldet') {
                    $belegt++;
                }
            }
            $voll = $belegt + Checkout::gehalten($eventId, $orderId) >= (int) $event['kapazitaet'];
            // Eine bezahlte Bestellung ist kein Wunsch nach einem Warteplatz.
            if ($voll && (!(int) $event['warteliste'] || $orderId > 0)) {
                return [false, 'Das Event ist ausgebucht.', 'ausgebucht'];
            }
            $status = $voll ? 'warteliste' : 'angemeldet';
            $jetzt = self::jetzt();
            $quelle = $voll ? 0 : Folgebericht::quelle($event, $kundeId, $jetzt, $quelle);
            $id = Tenant::insert('event_registrations', [
                'event_id' => $eventId, 'customer_id' => $kundeId, 'status' => $status,
                'bezahlt' => (int) ($orderId > 0), 'order_id' => $orderId,
                'preis_cent' => (int) $event['preis_cent'], 'waehrung' => Tenant::workspace()['waehrung'],
                'quelle_id' => $quelle, 'bestaetigt_am' => $voll ? null : $jetzt, 'erstellt' => $jetzt,
            ]);
            if ($event['status'] === 'geplant') {
                Audit::schreiben('erstellt', 'event_registration', $id, 'Interne Erfassung vor Veröffentlichung');
            }
            if ($quelle) Kurskontakt::verwerfen($quelle);
            Customers::aktivitaet($kundeId);
            if (self::offen($event)) {
                self::nachricht($event, $id, $kundeId, $status, $voll ? 'Du stehst auf der Warteliste'
                    : 'Anmeldung bestätigt: ' . $event['titel']);
            }
            Notify::senden('booking', mb_substr(($voll ? 'Warteliste: ' : 'Anmeldung: ') . $event['titel'], 0, 200),
                Customers::nameVonId($kundeId), '/app/event.php?id=' . $eventId);
            return [!$voll, $voll ? 'Auf die Warteliste gesetzt.' : 'Angemeldet.', $status, $id];
        });
    }

    public static function verfuegbar(): bool
    {
        $ws = Tenant::workspace();
        return $ws && (int) $ws['aktiv'] && in_array($ws['status'], ['aktiv','test'], true)
            && Tenant::modul('events');
    }

    /** Immer vor dem ersten Lesen innerhalb der Transaktion aufrufen. */
    public static function sperren(int $id): ?array
    {
        $p = ['w' => Tenant::id(), 'e' => $id];
        $wo = ' WHERE workspace_id = :w AND id = :e';
        if (DB::istSqlite()) {
            // Der erste Schreibzugriff erwirbt die WAL-Schreibsperre, auch ohne Wertänderung.
            DB::query('UPDATE events SET kapazitaet = kapazitaet' . $wo, $p);
        }
        return DB::one('SELECT * FROM events' . $wo . (DB::istSqlite() ? '' : ' FOR UPDATE'), $p);
    }

    public static function offen(array $event): bool
    {
        return $event['status'] === 'veroeffentlicht' && $event['start'] > self::jetzt();
    }

    /** Aktueller Stand auch in einer bereits laufenden InnoDB-Kauftransaktion. */
    private static function aktiv(int $id): array
    {
        return DB::all("SELECT * FROM event_registrations WHERE workspace_id = :w AND event_id = :e
            AND status IN ('angemeldet','warteliste') ORDER BY id" . (DB::istSqlite() ? '' : ' FOR UPDATE'),
            ['w' => Tenant::id(), 'e' => $id]);
    }

    /** Ein logischer Auftrag pro tatsächlichem Übergang. Keine Zustellung vor dem äußeren Commit. */
    private static function nachricht(array $event, int $reg, int $kunde, string $status, string $titel): void
    {
        $ort = $event['ort_text'] ?: self::ortName((int) $event['location_id']);
        $text = ($status === 'warteliste' ? 'Du stehst auf der Warteliste. Das ist noch keine Zusage.'
            : 'Dein Platz ist bestätigt.') . "\n" . $event['titel'] . "\n"
            . Util::datumZeit($event['start']) . ' · ' . $ort;
        $ws = Tenant::id();
        $auftrag = Tenant::insert('communications', [
            'customer_id' => $kunde, 'betreff' => $titel, 'text' => $text, 'status' => 'vorbereitet',
        ]);
        DB::nachCommit(static function () use ($ws, $kunde, $reg, $event, $status, $auftrag, $titel, $text) {
            if (Tenant::id() !== $ws) {
                return;
            }
            $person = Tenant::find('customers', $kunde);
            $aktuell = Tenant::find('events', (int) $event['id']);
            $anmeldung = Tenant::find('event_registrations', $reg);
            if (!$person || !$aktuell || $aktuell['status'] === 'abgesagt'
                || $aktuell['start'] !== $event['start'] || ($anmeldung['status'] ?? '') !== $status
                || !filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
                Tenant::update('communications', $auftrag, ['status' => 'verworfen']);
                return;
            }
            if (Config::get('mail.transport') === 'keiner') {
                return;
            }
            Tenant::update('communications', $auftrag, ['status' => 'unklar']);
            if (Mail::anKunden($person, $titel, $text, ['protokoll' => false])) {
                Tenant::update('communications', $auftrag, ['status' => 'gesendet']);
            }
        });
    }

    public static function abmelden(int $anmeldungId, int $eventId): string
    {
        return DB::mitSperrversuch(static function () use ($anmeldungId, $eventId) {
            $event = self::sperren($eventId);
            $aktiv = $event ? self::aktiv($eventId) : [];
            $a = array_column($aktiv, null, 'id')[$anmeldungId] ?? null;
            $wo = 'id = :r AND event_id = :e AND status = :s';
            if (!$a || Tenant::updateWhere('event_registrations', ['status' => 'abgesagt'], $wo,
                ['r' => $anmeldungId, 'e' => $eventId, 's' => $a['status']]) !== 1) {
                return 'Keine aktive Anmeldung in diesem Event. Nichts geändert.';
            }
            Kurskontakt::verwerfen($anmeldungId);
            if ($a['status'] === 'warteliste') {
                return 'Von der Warteliste abgemeldet.';
            }
            $zahlen = array_count_values(array_column($aktiv, 'status'));
            if (!self::offen($event) || $zahlen['angemeldet'] + Checkout::gehalten($eventId) > (int) $event['kapazitaet']) {
                return 'Abgemeldet. Keine neue Platzvergabe.';
            }
            if ((int) $event['warteliste'] === 1) {
                foreach ($aktiv as $wartend) {
                    if ($wartend['status'] !== 'warteliste') {
                        continue;
                    }
                    $reg = (int) $wartend['id'];
                    $jetzt = self::jetzt();
                    $quelle = Folgebericht::quelle($event, (int) $wartend['customer_id'], $jetzt);
                    if (Tenant::updateWhere('event_registrations', ['status' => 'angemeldet',
                        'bestaetigt_am' => $jetzt, 'quelle_id' => $quelle], $wo,
                        ['r' => $reg, 'e' => $eventId, 's' => 'warteliste']) !== 1) {
                        throw new RuntimeException('Warteliste wurde gleichzeitig geändert.');
                    }
                    $kunde = (int) $wartend['customer_id'];
                    self::nachricht($event, $reg, $kunde, 'angemeldet', 'Ein Platz ist frei geworden');
                    Notify::senden('booking', 'Nachgerückt von der Warteliste',
                        Customers::nameVonId($kunde), '/app/event.php?id=' . $eventId);
                    return 'Abgemeldet. Eine Person ist von der Warteliste nachgerückt.';
                }
            }
            return 'Abgemeldet. Ein Platz ist wieder frei.';
        });
    }

    public static function anwesenheit(array $a): string
    {
        return $a['eingecheckt'] ? 'da' : ($a['fehlt'] ? 'fehlt' : 'offen');
    }

    public static function einchecken(int $reg, int $id, string $ziel): string
    {
        return DB::mitSperrversuch(static function () use ($reg, $id, $ziel) {
            $event = self::sperren($id);
            $a = Tenant::find('event_registrations', $reg);
            if (!$event || $event['status'] === 'abgesagt' || !$a || (int) $a['event_id'] !== $id
                || $a['status'] !== 'angemeldet' || !in_array($ziel, ['da','fehlt','offen'], true)
                || !self::verfuegbar() || !Auth::darf('modul.events') || !Auth::darf('events.view') || !Auth::darf('events.checkin')) {
                throw new DomainException('Keine gültige Teilnahme für diesen Kurs.');
            }
            $alt = self::anwesenheit($a);
            if ($alt === $ziel) {
                return 'Anwesenheit bereits so erfasst.';
            }
            if (($alt !== 'offen' || $ziel !== 'da') && !Auth::darf('events.write')) {
                throw new DomainException('Nur die Kursleitung kann die Anwesenheit korrigieren.');
            }
            Tenant::update('event_registrations', $reg, [
                'eingecheckt' => $ziel === 'da' ? self::jetzt() : null,
                'fehlt' => (int) ($ziel === 'fehlt'), 'erfasst_von' => Auth::id(),
            ]);
            if ($ziel !== 'da') Kurskontakt::verwerfen($reg);
            Audit::schreiben('geaendert', 'event_registration', $reg, "$alt → $ziel");
            return 'Anwesenheit gespeichert.';
        });
    }

    public static function finanzen(): bool
    {
        return Auth::darf('modul.payments') && Auth::darf('payments.view') && !Support::aktiv();
    }

    public static function kommende(int $limit = 10): array
    {
        return Tenant::all('events', "start >= :jetzt AND status != 'abgesagt'",
            ['jetzt' => Util::jetzt()], 'start', $limit);
    }

    public static function ortName(int $locationId): string
    {
        if ($locationId <= 0) {
            return '';
        }
        $o = Tenant::find('locations', $locationId);
        return $o ? (string) $o['name'] : '';
    }

    public static function umsatz(int $eventId): int
    {
        $event = Tenant::find('events', $eventId);
        return DB::int("SELECT COALESCE(SUM(COALESCE(preis_cent, :preis)), 0) FROM event_registrations
            WHERE workspace_id = :w AND event_id = :e AND status = 'angemeldet' AND bezahlt = 1
              AND (waehrung IS NULL OR waehrung = :code)", ['w' => Tenant::id(), 'e' => $eventId,
                'preis' => (int) ($event['preis_cent'] ?? 0), 'code' => Tenant::workspace()['waehrung']]);
    }
}
