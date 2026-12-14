<?php
/** Ein Abgleich ist kein Zahlungseinzug. Bestellungen und Rechnungen bleiben unberührt. */
final class Kursnachweis
{
    public const STATUS = ['offen' => 'Offen', 'bezahlt' => 'Bezahlt', 'teilzahlung' => 'Teilzahlung',
        'storniert' => 'Storniert', 'erstattet' => 'Erstattet', 'unklar' => 'Ungeklärt'];

    public static function erlaubt(): bool
    {
        return Events::verfuegbar() && Events::finanzen() && Auth::darf('payments.write') && Auth::darf('modul.events')
            && Auth::darf('events.view') && Auth::darf('events.write') && Auth::darf('events.nachweise');
    }

    private static function quelle(int $id): array
    {
        if (!self::erlaubt()) throw new DomainException('Keine Berechtigung zum Abgleich.');
        $e = Events::sperren($id);
        if (!$e || $e['kursrolle'] !== 'schnupperkurs') throw new DomainException('Kurs nicht gefunden.');
        return $e;
    }

    private static function zeit(string $wert): string
    {
        $wert = str_replace('T', ' ', trim($wert));
        if (strlen($wert) === 16) $wert .= ':00';
        if (Events::ortszeit($wert) > new DateTimeImmutable()) {
            throw new DomainException('Nachweise dürfen nicht in der Zukunft liegen.');
        }
        return $wert;
    }

    private static function stand(array $d, array $basis): array
    {
        $status = $d['status'] ?? '';
        if (!isset(self::STATUS[$status]) || ($d['waehrung'] ?? '') !== $basis['waehrung']) {
            throw new DomainException('Bitte Status und Währung prüfen.');
        }
        $gebucht = $basis['art'] === 'intern' ? $basis['gebucht_am'] : self::zeit($d['gebucht_am'] ?? '');
        $bezahlt = empty($d['bezahlt_am']) ? null : self::zeit($d['bezahlt_am']);
        $betrag = ($d['betrag'] ?? '') === '' ? null : Events::preis($d['betrag']);
        $erstattet = ($d['erstattet'] ?? '') === '' ? 0 : Events::preis($d['erstattet']);
        $soll = $basis['soll_cent'];
        if ($erstattet > ($betrag ?? 0) || ($bezahlt && $bezahlt < $gebucht)
            || ($status === 'offen' && ($betrag || $bezahlt))
            || ($status === 'erstattet' && (!$betrag || $betrag !== $erstattet))) {
            throw new DomainException('Bitte Zahlungsdatum, Betrag, Erstattung und Status prüfen.');
        }
        if (in_array($status, ['bezahlt', 'teilzahlung'], true)
            && (!$bezahlt || !$betrag || !$soll || $erstattet === $betrag
                || ($status === 'bezahlt' ? $betrag !== (int) $soll : $betrag >= $soll))) {
            $status = 'unklar';
        }
        return ['gebucht_am' => $gebucht, 'bezahlt_am' => $bezahlt, 'betrag_cent' => $betrag,
            'erstattet_cent' => $erstattet, 'status' => $status];
    }

    public static function erfassen(int $id, array $d): int
    {
        return DB::mitSperrversuch(static function () use ($id, $d) {
            $e = self::quelle($id);
            $reg = (int) ($d['quelle_id'] ?? 0);
            $ziel = (int) ($d['ziel_id'] ?? 0);
            $z = Events::sperren($ziel);
            $a = Tenant::find('event_registrations', $reg);
            $ref = strtoupper(trim($d['referenz'] ?? ''));
            if (!$a || (int) $a['event_id'] !== $id || !$a['eingecheckt'] || $a['status'] !== 'angemeldet'
                || !$z || $z['kursrolle'] !== 'platzreife' || $z['start'] < $e['ende']
                || $e['status'] === 'abgesagt' || in_array($z['status'], ['geplant','abgesagt'], true)
                || !in_array($ziel, Util::ausJson((string) $e['folgeziele'], []), true)
                || !preg_match('~^[A-Z0-9][A-Z0-9./_-]{0,99}$~D', $ref)) {
                throw new DomainException('Bitte Teilnahme, Ziel und Aktenzeichen prüfen.');
            }
            if (Tenant::count('payments', "UPPER(extern_id) = :ref AND status IN ('bezahlt','erstattet')", ['ref' => $ref])) {
                throw new DomainException('Dieses Aktenzeichen gehört bereits zu einer Zahlung. Bitte im Büro prüfen.');
            }
            $kunde = (int) $a['customer_id'];
            $intern = $z['buchungsweg'] !== 'extern';
            $anmeldung = Tenant::one('event_registrations', "customer_id = :k AND event_id = :z AND status = 'angemeldet'",
                ['k' => $kunde, 'z' => $ziel]);
            if ($intern !== (bool) $anmeldung || !empty($anmeldung['order_id'])) {
                throw new DomainException('Interner Abgleich nur bei bestätigtem Platz ohne Bestellung möglich.');
            }
            $basis = ['customer_id' => $kunde, 'quelle_id' => $reg, 'ziel_id' => $ziel,
                'anmeldung_id' => (int) ($anmeldung['id'] ?? 0), 'art' => $intern ? 'intern' : 'extern',
                'referenz' => $ref, 'waehrung' => $intern ? $anmeldung['waehrung'] : Tenant::workspace()['waehrung'],
                'soll_cent' => $intern ? $anmeldung['preis_cent'] : $z['preis_cent']];
            if ($intern) $basis['gebucht_am'] = $anmeldung['bestaetigt_am'] ?: $anmeldung['erstellt'];
            $werte = self::stand($d, $basis) + $basis;
            $alt = Tenant::one('event_nachweise', 'referenz = :r', ['r' => $ref]);
            if ($alt) {
                if (!array_diff_assoc($werte, $alt)) return (int) $alt['id'];
                throw new DomainException('Aktenzeichen bereits vergeben. Bitte den Nachweis korrigieren.');
            }
            if (Tenant::count('event_nachweise', "customer_id = :k AND ziel_id = :z AND status NOT IN ('erstattet','storniert')",
                ['k' => $kunde, 'z' => $ziel])) {
                throw new DomainException('Für diese Person und diesen Kurs gibt es bereits einen Nachweis.');
            }
            Kurskontakt::verwerfen($reg);
            return Tenant::insert('event_nachweise', $werte + ['user_id' => Auth::id(), 'erstellt' => Events::jetzt()]);
        });
    }

    public static function korrigieren(int $id, int $nummer, array $d): void
    {
        DB::mitSperrversuch(static function () use ($id, $nummer, $d) {
            self::quelle($id);
            $alt = Tenant::find('event_nachweise', $nummer);
            $grund = trim($d['grund'] ?? '');
            if (!$alt || !$grund || mb_strlen($grund) > 240 || !Tenant::count('event_registrations',
                'id = :r AND event_id = :e', ['r' => $alt['quelle_id'], 'e' => $id])) {
                throw new DomainException('Nachweis oder Korrekturgrund fehlt.');
            }
            $neu = self::stand($d, $alt);
            if (!array_diff_assoc($neu, $alt)) return;
            if (!in_array($neu['status'], ['storniert','erstattet'], true) && Tenant::count('event_nachweise',
                "customer_id = :k AND ziel_id = :z AND id != :id AND status NOT IN ('erstattet','storniert')",
                ['k' => $alt['customer_id'], 'z' => $alt['ziel_id'], 'id' => $nummer])) {
                throw new DomainException('Es existiert bereits ein anderer Nachweis für dieses Angebot.');
            }
            Tenant::insert('event_korrekturen', ['customer_id' => $alt['customer_id'], 'nachweis_id' => $nummer,
                'user_id' => Auth::id(), 'grund' => $grund, 'erstellt' => Events::jetzt(),
                'vorher' => Util::json(array_intersect_key($alt, $neu)), 'nachher' => Util::json($neu)]);
            Tenant::update('event_nachweise', $nummer, $neu);
        });
    }
}
