<?php
/** Einmaliger, schul- und teilnahmebezogener Wunsch. Kein Newsletter, kein Versand. */
final class Kurskontakt
{
    public static function text(): string
    {
        return 'Ich möchte von ' . Tenant::name() . ' nach meiner Teilnahme einmal per E-Mail passende '
            . 'Platzreifetermine erhalten. Freiwillig, jederzeit hier oder über die Schule widerrufbar.';
    }

    private static function adresse(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) Config::get('secret'));
    }

    public static function aktuell(int $reg, int $kunde): ?array
    {
        return Tenant::one('consents', "anmeldung_id = :r AND customer_id = :k AND typ = 'platzreife_email'",
            ['r' => $reg, 'k' => $kunde], 'id DESC');
    }

    public static function wunsch(int $reg, int $kunde, bool $ja, string $ort): void
    {
        $id = (int) (Tenant::find('event_registrations', $reg)['event_id'] ?? 0);
        DB::mitSperrversuch(static function () use ($id, $reg, $kunde, $ja, $ort) {
            $event = Events::sperren($id);
            $a = Tenant::find('event_registrations', $reg);
            if (!$a || (int) $a['customer_id'] !== $kunde) {
                throw new DomainException('Teilnahme nicht gefunden.');
            }
            $person = Tenant::find('customers', $kunde);
            if (!$event || !$person || ($ja && (!Events::verfuegbar() || $event['kursrolle'] !== 'schnupperkurs'
                || $event['status'] === 'abgesagt' || $a['status'] === 'abgesagt'))) {
                throw new DomainException('Dieser Kontaktwunsch ist nicht möglich.');
            }
            $alt = self::aktuell($reg, $kunde);
            if ((bool) ($alt['erteilt'] ?? false) === $ja) {
                return;
            }
            Tenant::insert('consents', [
                'customer_id' => $kunde, 'typ' => 'platzreife_email', 'anmeldung_id' => $reg,
                'quelle' => $ort . ':v1', 'erteilt' => (int) $ja, 'erstellt' => Events::jetzt(),
                'text' => $ja ? self::text() : 'Wunsch nach Platzreifeterminen per E-Mail zurückgenommen.',
                'adress_hash' => self::adresse($person['email']),
            ]);
            self::verwerfen($reg);
        });
    }

    public static function verwerfen(int $reg): void
    {
        Tenant::deleteWhere('event_entwuerfe', 'anmeldung_id = :r', ['r' => $reg]);
    }

    /** Nur aktuelle Ziele dieser Teilnahme. Portalservice ist unabhängig von der Kontaktentscheidung. */
    public static function angebote(array $event, array $a): array
    {
        if ((int) $event['workspace_id'] !== Tenant::id() || (int) $a['workspace_id'] !== Tenant::id()
            || (int) $a['event_id'] !== (int) $event['id'] || $a['status'] !== 'angemeldet') {
            return [[], 'Keine bestätigte Teilnahme'];
        }
        return self::auswahl($a, self::angebotStand($event, [(int) $a['customer_id']]));
    }

    /** Verfügbarkeit und Ausschlüsse einmal für die ganze Kursgruppe laden. */
    private static function angebotStand(array $event, array $kunden): array
    {
        $ids = implode(',', array_map('intval', Util::ausJson($event['folgeziele'])));
        if (!$kunden || !$ids || !Events::verfuegbar() || $event['status'] === 'abgesagt'
            || $event['kursrolle'] !== 'schnupperkurs') return [[], []];
        $personen = implode(',', array_map('intval', $kunden));
        $gebucht = [];
        foreach (Tenant::all('event_registrations',
            "customer_id IN ($personen) AND event_id IN ($ids) AND status != 'abgesagt'", spalten: 'customer_id') as $a) {
            $gebucht[$a['customer_id']] = true;
        }
        foreach (Tenant::all('event_nachweise',
            "customer_id IN ($personen) AND ziel_id IN ($ids) AND status != 'storniert'", spalten: 'customer_id') as $n) {
            $gebucht[$n['customer_id']] = true;
        }
        $liste = [];
        foreach (Events::ziele($event) as $ziel) {
            if (($ziel['buchungsweg'] === 'vorort' && Events::freiePlaetze($ziel) > 0)
                || ($ziel['buchungsweg'] === 'extern' && Events::externerLink($ziel['extern_url']))) {
                $liste[] = $ziel;
            }
        }
        return [$liste, $gebucht];
    }

    private static function auswahl(array $a, array $stand): array
    {
        [$liste, $gebucht] = $stand;
        if (!$a['eingecheckt']) return [[], 'Anwesenheit nicht bestätigt'];
        if (isset($gebucht[$a['customer_id']])) return [[], 'Bereits gebucht, vorgemerkt oder in Klärung'];
        return [$liste, $liste ? '' : 'Kein aktuell buchbares Folgeangebot'];
    }

    public static function uebersicht(array $event): array
    {
        $daten = ['da' => 0, 'wuensche' => 0, 'erlaubt' => 0, 'faelle' => []];
        if ((int) $event['workspace_id'] !== Tenant::id()) return $daten;
        $gruppe = DB::all("SELECT r.id, r.customer_id, r.eingecheckt, c.vorname, c.nachname, c.status, c.email
            FROM event_registrations r JOIN customers c ON c.id = r.customer_id AND c.workspace_id = r.workspace_id
            WHERE r.workspace_id = :w AND r.event_id = :e AND r.status = 'angemeldet' ORDER BY r.id",
            ['w' => Tenant::id(), 'e' => (int) $event['id']]);
        if (!$gruppe) return $daten;
        $stand = self::angebotStand($event, array_column($gruppe, 'customer_id'));
        $ids = implode(',', array_map('intval', array_column($gruppe, 'id')));
        $wuensche = array_column(Tenant::all('consents', "typ = 'platzreife_email' AND anmeldung_id IN ($ids)", [], 'id'),
            null, 'anmeldung_id');
        $entwuerfe = array_column(Tenant::all('event_entwuerfe', "anmeldung_id IN ($ids)"), 'inhalt', 'consent_id');
        foreach ($gruppe as $person) {
            $reg = (int) $person['id'];
            $wunsch = $wuensche[$reg] ?? null;
            if ($wunsch && $wunsch['customer_id'] != $person['customer_id']) $wunsch = null;
            $daten['da'] += (int) (bool) $person['eingecheckt'];
            $daten['wuensche'] += (int) ($wunsch !== null);
            [$ziele, $grund] = self::auswahl($person, $stand);
            $grund = match (true) {
                !$person['eingecheckt'] => 'Anwesenheit nicht bestätigt',
                !$wunsch => 'Kein Wunsch',
                !$wunsch['erteilt'] => 'Zurückgenommen',
                $person['status'] !== 'aktiv' || !filter_var($person['email'], FILTER_VALIDATE_EMAIL)
                    || self::adresse($person['email']) !== $wunsch['adress_hash'] => 'Adresse fehlt oder geändert',
                default => $grund,
            };
            $daten['erlaubt'] += (int) ($grund === '');
            $daten['faelle'][$reg] = ['name' => Customers::name($person), 'grund' => $grund,
                'ziele' => $grund === '' ? $ziele : [], 'wunsch' => $wunsch, 'entwurf' => $entwuerfe[$wunsch['id'] ?? 0] ?? null];
        }
        return $daten;
    }

    public static function vorschau(array $ziele): string
    {
        $zeilen = [Tenant::name() . ' · Deine gewünschten Platzreifetermine', 'Verfügbarkeit bitte bei der Anmeldung prüfen.'];
        foreach ($ziele as $ziel) {
            $zeilen[] = $ziel['titel'] . ' · ' . Events::details($ziel) . "\n"
                . ($ziel['buchungsweg'] === 'extern' ? 'Externe Buchung · Du verlässt die Schulwebsite. ' : '') . self::link($ziel);
        }
        return implode("\n\n", $zeilen);
    }

    public static function link(array $ziel): string
    {
        if ((int) $ziel['workspace_id'] !== Tenant::id()) throw new DomainException('Angebot nicht gefunden.');
        if ($ziel['buchungsweg'] === 'extern') {
            if (!Events::externerLink($ziel['extern_url'])) throw new DomainException('Zieladresse prüfen.');
            return $ziel['extern_url'];
        }
        return App::absolut('/event.php?' . http_build_query(['w' => Tenant::workspace()['slug'], 'id' => (int) $ziel['id']]));
    }

    public static function entwurf(int $eventId, int $reg): void
    {
        if (!Auth::darf('modul.events') || !Auth::darf('events.view') || !Auth::darf('events.write')
            || !Auth::darf('events.kontakt') || Support::aktiv()) {
            throw new DomainException('Keine Freigabe zur Nachbereitung.');
        }
        DB::mitSperrversuch(static function () use ($eventId, $reg) {
            $event = Events::sperren($eventId);
            $fall = $event ? (self::uebersicht($event)['faelle'][$reg] ?? null) : null;
            if (!$fall || $fall['grund'] !== '') {
                throw new DomainException('Kein zulässiger Kontakt. Bitte die Liste prüfen.');
            }
            $w = $fall['wunsch'];
            $daten = ['customer_id' => (int) $w['customer_id'], 'anmeldung_id' => $reg,
                'consent_id' => (int) $w['id'], 'user_id' => Auth::id(), 'inhalt' => self::vorschau($fall['ziele'])];
            $alt = Tenant::one('event_entwuerfe', 'consent_id = :c', ['c' => $daten['consent_id']]);
            if (!$alt) {
                Tenant::insert('event_entwuerfe', $daten);
            } elseif ($alt['inhalt'] !== $daten['inhalt']) {
                Tenant::update('event_entwuerfe', (int) $alt['id'], $daten + ['erstellt' => Events::jetzt()]);
            }
        });
    }
}
