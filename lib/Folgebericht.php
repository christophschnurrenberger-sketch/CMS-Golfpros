<?php
/** Ein Bericht über den aktuellen, korrigierten Bestand. Zeitfenster in der Schulzeitzone. */
final class Folgebericht
{
    public const REGEL = 'pilot-30-v1';

    public static function erlaubt(): bool
    {
        return Events::verfuegbar() && Auth::darf('modul.analytics') && Auth::darf('analytics.view')
            && Auth::darf('modul.events') && Auth::darf('events.view');
    }

    private static function ende(string $beginn): string
    {
        return Events::ortszeit($beginn)->modify('+30 days')->format('Y-m-d H:i:s');
    }

    /** Gruppenweise laden. Die IDs stammen aus den bestätigten Teilnahmen des Mandanten. */
    private static function teilnahmen(array $kunden): array
    {
        $ids = implode(',', array_map('intval', $kunden));
        $zeilen = DB::all("SELECT r.id, r.customer_id, r.event_id, e.ende, e.folgeziele
            FROM event_registrations r JOIN events e ON e.id = r.event_id AND e.workspace_id = r.workspace_id
            WHERE r.workspace_id = :w AND r.customer_id IN ($ids) AND r.status = 'angemeldet'
              AND r.eingecheckt IS NOT NULL AND e.kursrolle = 'schnupperkurs' AND e.status != 'abgesagt'
            ORDER BY e.ende DESC, r.id DESC", ['w' => Tenant::id()]);
        $liste = [];
        foreach ($zeilen as $q) {
            $q['ziele'] = Util::ausJson($q['folgeziele']);
            $liste[$q['customer_id']][$q['id']] = $q;
        }
        return $liste;
    }

    /** Gültige explizite Teilnahme, sonst letzte eindeutige. Bei Gleichstand keine Schätzung. */
    private static function kandidaten(array $quellen, array $ziel, string $am, int $explizit): array
    {
        $treffer = [];
        $letzte = '';
        foreach ($quellen as $id => $q) {
            if (!in_array((int) $ziel['id'], $q['ziele'], true) || $ziel['start'] < $q['ende']
                || $am < $q['ende'] || $am >= self::ende($q['ende'])) continue;
            if ($id === $explizit) return [$id];
            if (!$letzte || $letzte === $q['ende']) {
                $treffer[] = $id;
                $letzte = $q['ende'];
            }
        }
        return $treffer;
    }

    public static function quelle(array $ziel, int $kunde, string $am, int $explizit = 0): int
    {
        if ($ziel['kursrolle'] !== 'platzreife') return 0;
        $treffer = self::kandidaten(self::teilnahmen([$kunde])[$kunde] ?? [], $ziel, $am, $explizit);
        return count($treffer) === 1 ? $treffer[0] : 0;
    }

    /** Eine Zahlungsposition pro Einzelbestellung. Doppelte Meldungen mit derselben Referenz einmal lesen. */
    private static function bestellungen(array $anmeldungen): array
    {
        $ids = array_unique(array_filter(array_map('intval', array_column($anmeldungen, 'order_id'))));
        if (!$ids) return [];
        $in = '(' . implode(',', $ids) . ')';
        $auftraege = array_column(Tenant::all('orders', "id IN $in", spalten:
            'id, customer_id, waehrung, status, summe_cent, erstattet_cent, bezahlt_am'), null, 'id');
        foreach (Tenant::all('order_items', "order_id IN $in") as $i) {
            $auftraege[$i['order_id']]['positionen'][] = $i;
        }
        $referenzen = [];
        foreach (Tenant::all('payments', "order_id IN $in AND status IN ('bezahlt','erstattet')", [], 'id') as $p) {
            $ref = $p['extern_id'] ? $p['anbieter'] . ':' . $p['extern_id'] : '#' . $p['id'];
            $auftrag = &$auftraege[$p['order_id']];
            if (isset($referenzen[$ref]) && $referenzen[$ref] !== $p['order_id']) {
                $auftrag['konflikt'] = true;
                $auftraege[$referenzen[$ref]]['konflikt'] = true;
            }
            $referenzen[$ref] = $p['order_id'];
            $alt = $auftrag['zahlungen'][$ref] ?? null;
            if ($alt && ($alt['betrag_cent'] !== $p['betrag_cent'] || $alt['status'] !== $p['status']
                || $alt['customer_id'] !== $p['customer_id'])) $auftrag['konflikt'] = true;
            $auftrag['zahlungen'][$ref] = $p;
            unset($auftrag);
        }
        return $auftraege;
    }

    private static function zahlung(array $a, array $auftrag): array
    {
        $unklar = ['status' => 'unklar'];
        if (($auftrag['customer_id'] ?? 0) != $a['customer_id'] || !empty($auftrag['konflikt'])) return $unklar;
        if (in_array($auftrag['status'], ['erstattet','storniert'], true)) return ['status' => $auftrag['status']];
        if ($auftrag['erstattet_cent'] > 0) {
            return $auftrag['erstattet_cent'] == $auftrag['summe_cent'] ? ['status'=>'erstattet'] : $unklar;
        }
        $positionen = $auftrag['positionen'] ?? [];
        $zahlungen = $auftrag['zahlungen'] ?? [];
        if (count($positionen) !== 1 || $positionen[0]['event_id'] != $a['event_id']
            || $positionen[0]['platzstatus'] !== 'bestaetigt' || (int) $positionen[0]['menge'] !== 1
            || count($zahlungen) !== 1 || !$auftrag['bezahlt_am'] || $auftrag['status'] !== 'bezahlt') return $unklar;
        $p = reset($zahlungen);
        if ($p['methode'] === 'test' || $p['customer_id'] != $a['customer_id']
            || $p['betrag_cent'] != $auftrag['summe_cent'] || $p['betrag_cent'] < 0) return $unklar;
        // Commerce schreibt die Zeit im bisherigen Serverformat Europe/Berlin.
        $zeit = (new DateTimeImmutable($auftrag['bezahlt_am'], new DateTimeZone('Europe/Berlin')))
            ->setTimezone(new DateTimeZone(Tenant::workspace()['zeitzone'] ?: 'Europe/Berlin'));
        return ['status' => $p['status'], 'waehrung' => $auftrag['waehrung'], 'soll_cent' => $auftrag['summe_cent'],
            'betrag_cent' => $p['betrag_cent'], 'bezahlt_am' => $zeit->format('Y-m-d H:i:s')];
    }

    private static function vorgaenge(string $kunden, string $ziele): array
    {
        $filter = "customer_id IN ($kunden) AND ";
        $belege = DB::all("SELECT n.*, EXISTS (SELECT 1 FROM payments p
            WHERE p.workspace_id = n.workspace_id AND p.status IN ('bezahlt','erstattet')
              AND UPPER(p.extern_id) = n.referenz) AS konflikt
            FROM event_nachweise n WHERE n.workspace_id = :w AND n.customer_id IN ($kunden)
              AND n.ziel_id IN ($ziele) ORDER BY n.id", ['w' => Tenant::id()]);
        $intern = [];
        $liste = [];
        foreach ($belege as $n) {
            if ($n['konflikt'] && !in_array($n['status'], ['storniert','erstattet'], true)) $n['status'] = 'unklar';
            $n['beleg'] = 'Nachweis #' . $n['id'];
            if ($n['art'] === 'extern') $liste[] = $n;
            else $intern[$n['anmeldung_id']] = $n;
        }
        $anmeldungen = Tenant::all('event_registrations', $filter . "event_id IN ($ziele) AND status != 'warteliste'", [], 'id');
        $auftraege = self::bestellungen($anmeldungen);
        $verwendet = [];
        foreach ($anmeldungen as $a) {
            $nr = (int) $a['order_id'];
            $beleg = 'Anmeldung #' . $a['id'];
            $daten = ['status' => $a['bezahlt'] ? 'unklar' : 'offen'];
            if ($nr) {
                $daten = isset($verwendet[$nr]) ? ['status' => 'unklar'] : self::zahlung($a, $auftraege[$nr] ?? []);
                $verwendet[$nr] = true;
                $beleg = 'Bestellung #' . $nr;
            } elseif (isset($intern[$a['id']])) {
                $n = $intern[$a['id']];
                $daten = $n['customer_id'] == $a['customer_id'] && $n['ziel_id'] == $a['event_id'] ? $n : ['status' => 'unklar'];
            }
            if ($a['status'] === 'abgesagt') $daten['status'] = 'storniert';
            $liste[] = $daten + ['art' => 'intern', 'beleg' => $beleg, 'anmeldung_id' => $a['id'],
                'gebucht_am' => $a['bestaetigt_am'] ?: $a['erstellt'], 'ziel_id' => $a['event_id'],
                'quelle_id' => $a['quelle_id'], 'customer_id' => $a['customer_id'],
                'waehrung' => $a['waehrung'], 'soll_cent' => $a['preis_cent']];
        }
        return $liste;
    }

    /** Aktueller bereinigter Stand, Rechnung und Zahlungsmarkierung sind keine weiteren Zahlungseingänge. */
    private static function bewerten(array $v, string $bis, string $stand): array
    {
        $status = $v['status'];
        if (in_array($status, ['storniert','erstattet'], true)) return [$status, 0];
        if (!isset($v['soll_cent']) || $v['waehrung'] !== Tenant::workspace()['waehrung']) return ['unklar', 0];
        if ((int) $v['soll_cent'] === 0) return ['kostenlos', 0];
        if ($status === 'offen') return ['offen', 0];
        $netto = (int) ($v['betrag_cent'] ?? 0) - (int) ($v['erstattet_cent'] ?? 0);
        if (!$netto && !empty($v['erstattet_cent'])) return ['erstattet', 0];
        if (!in_array($status, ['bezahlt','teilzahlung'], true) || empty($v['bezahlt_am']) || $netto <= 0
            || ($status === 'bezahlt' && $v['betrag_cent'] != $v['soll_cent'])) return ['unklar', 0];
        if ($v['bezahlt_am'] >= $bis || $v['bezahlt_am'] > $stand) return ['später bezahlt', 0];
        return [$status, $netto];
    }

    public static function zuordnen(int $id, int $reg): void
    {
        if (!self::erlaubt() || !Auth::darf('events.write') || Support::aktiv()) {
            throw new DomainException('Keine Berechtigung zur Zuordnung.');
        }
        $ziel = (int) (Tenant::find('event_registrations', $reg)['event_id'] ?? 0);
        DB::mitSperrversuch(static function () use ($id, $reg, $ziel) {
            Events::sperren($ziel);
            foreach (self::berechnen($id)['faelle'] as $fall) {
                if (($fall['wahl'] ?? null) === $reg && $reg > 0) {
                    Tenant::update('event_registrations', $reg, ['quelle_id' => $fall['teilnahme']]);
                    Audit::schreiben('geaendert', 'event_registration', $reg, 'Quellteilnahme #' . $fall['teilnahme']);
                    return;
                }
            }
            throw new DomainException('Keine offene Zuordnung. Bitte erneut prüfen.');
        });
    }

    public static function berechnen(int $id, ?string $stand = null): array
    {
        $e = Tenant::find('events', $id);
        if (!self::erlaubt() || !$e || $e['kursrolle'] !== 'schnupperkurs') throw new DomainException('Kein Kursbericht verfügbar.');
        $stand ??= Events::jetzt();
        $bis = self::ende($e['ende']);
        $geld = Events::finanzen();
        $anwesend = $e['status'] === 'abgesagt' ? [] : Tenant::all('event_registrations',
            "event_id = :e AND status = 'angemeldet' AND eingecheckt IS NOT NULL", ['e' => $id]);
        $personen = array_column($anwesend, 'id', 'customer_id');
        $anzahl = count($personen);
        $b = ['teilnehmer' => $anzahl, 'gebucht' => 0, 'bezahlt' => 0, 'offen' => 0, 'quote' => $anzahl ? 0.0 : null,
            'pruefen' => 0, 'von' => $e['ende'], 'bis' => $bis, 'stand' => $stand, 'vorlaeufig' => $stand < $bis,
            'regel' => $e['folge_regel'], 'faelle' => []];
        if ($geld) $b['cent'] = 0;
        $ids = implode(',', array_map('intval', Util::ausJson($e['folgeziele'])));
        if (!$anzahl || !$ids) return $b;
        $ziele = array_column(Tenant::all('events', "id IN ($ids) AND kursrolle = 'platzreife' AND start >= :s",
            ['s' => $e['ende']]), null, 'id');
        if (!$ziele) return $b;
        $quellen = self::teilnahmen(array_keys($personen));
        $erfolge = [];
        foreach (self::vorgaenge(implode(',', array_map('intval', array_keys($personen))), implode(',', array_keys($ziele))) as $v) {
            $kunde = (int) $v['customer_id'];
            $ziel = $ziele[$v['ziel_id']];
            $am = $v['gebucht_am'];
            if ($am > $stand || $am >= $bis) continue;
            $reg = (int) $personen[$kunde];
            $treffer = self::kandidaten($quellen[$kunde] ?? [], $ziel, $am, (int) $v['quelle_id']);
            $cent = 0;
            if ($am < $e['ende']) {
                $status = 'vorher gebucht';
            } elseif (!in_array($reg, $treffer, true)) {
                continue;
            } elseif (count($treffer) > 1) {
                $status = 'Quelle prüfen';
            } elseif ($ziel['status'] === 'abgesagt') {
                $status = 'storniert';
            } else {
                [$status, $cent] = self::bewerten($v, $bis, $stand);
                if (!in_array($status, ['storniert','erstattet'], true)) $b['gebucht']++;
                if ($status === 'bezahlt') $erfolge[$kunde] = true;
                if (in_array($status, ['offen','teilzahlung','später bezahlt'], true)) $b['offen']++;
            }
            if (in_array($status, ['unklar','Quelle prüfen'], true)) $b['pruefen']++;
            $fall = ['teilnahme' => $reg, 'ziel' => $ziel['titel'], 'status' => $status, 'gebucht' => $am,
                'art' => $v['art'], 'beleg' => $v['beleg'], 'zuordnung' => (int) $v['quelle_id'] === $reg ? 'verknüpft' : 'Zeitfenster'];
            if ($status === 'Quelle prüfen' && $v['art'] === 'intern') $fall['wahl'] = (int) $v['anmeldung_id'];
            if ($geld) {
                $fall['cent'] = $cent;
                $fall['zahlung'] = $v['bezahlt_am'] ?? '';
                $b['cent'] += $cent;
            }
            $b['faelle'][] = $fall;
        }
        $b['bezahlt'] = count($erfolge);
        $b['quote'] = round(100 * $b['bezahlt'] / $anzahl, 1);
        return $b;
    }
}
