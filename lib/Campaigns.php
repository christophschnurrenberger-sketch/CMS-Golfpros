<?php
/**
 * Campaigns – Newsletter.
 *
 * Der Newsletter besteht aus denselben Bausteinen wie die Website, nur mit
 * einem E-Mail-tauglichen Renderer: Tabellen statt Flexbox, feste Breiten,
 * Inline-Styles. Was im Baukasten funktioniert, funktioniert damit auch im
 * Postfach – und der Pro muss nicht zweimal lernen, wie man einen Absatz
 * einfügt.
 *
 * Versendet wird nur an Empfänger mit Einwilligung. Der Abmeldelink steht
 * in jeder Mail; ohne ihn ist ein Newsletter in Europa nicht zulässig.
 */
final class Campaigns
{
    public static function speichern(array $daten, int $id = 0): int
    {
        $satz = array_intersect_key($daten, array_flip([
            'name', 'betreff', 'vorschautext', 'bloecke', 'segment_id',
            'status', 'ab_test', 'ab_betreff', 'geplant',
        ]));
        if ($id > 0) {
            Tenant::updateWhere('campaigns', $satz, "id=:i AND versand_start IS NULL AND status='entwurf'", ['i'=>$id]);
            return $id;
        }
        $neu = Tenant::insert('campaigns', $satz);
        Audit::schreiben('erstellt', 'campaign', $neu, (string) ($satz['name'] ?? ''));
        return $neu;
    }

    /** Jede Person wird nur einmal gezählt, auch wenn mehrere Ausschlüsse zutreffen. */
    public static function vorschau(int $campaignId, int $kundeId = 0): array
    {
        $k = Tenant::find('campaigns', $campaignId);
        $ergebnis = ['treffer'=>0, 'ausgeschlossen'=>0, 'empfaenger'=>[]];
        if (!$k) return $ergebnis;
        $wo = '1=1';
        $p = [];
        if ($k['segment_id'] > 0) {
            $segment = Tenant::find('segments', (int) $k['segment_id']);
            if (!$segment) return $ergebnis;
            [$wo, $p] = Segments::bedingung(Util::ausJson((string) $segment['regeln']));
            if (!$wo) return $ergebnis;
        }
        if ($kundeId > 0) {
            $wo = '(' . $wo . ') AND customers.id=:kunde';
            $p['kunde'] = $kundeId;
        }
        foreach (Tenant::all('customers', $wo, $p, 'nachname,id') as $kunde) {
            ++$ergebnis['treffer'];
            if (!$kunde['newsletter'] || $kunde['status'] !== 'aktiv'
                || !filter_var(trim((string) $kunde['email']), FILTER_VALIDATE_EMAIL)) {
                ++$ergebnis['ausgeschlossen'];
                continue;
            }
            $ergebnis['empfaenger'][] = $kunde;
        }
        return $ergebnis;
    }

    public static function empfaenger(int $campaignId): array
    {
        return self::vorschau($campaignId)['empfaenger'];
    }

    private static function sperren(int $id): ?array
    {
        DB::query('UPDATE campaigns SET empfaenger=empfaenger WHERE workspace_id=:w AND id=:i',
            ['w'=>Tenant::id(), 'i'=>$id]);
        return Tenant::find('campaigns', $id);
    }

    private static function adressHash(array $kunde): string
    {
        return hash('sha256', strtolower(trim((string) $kunde['email'])));
    }

    /** Die Zustimmung wird bei der Freigabe und unmittelbar vor der Übergabe geprüft.
     *  Ein unterbrochener Übergabeversuch bleibt zur manuellen Prüfung gesperrt. */
    public static function versenden(int $campaignId, int $schub = 25): array
    {
        $k = DB::mitSperrversuch(static function () use ($campaignId) {
            $k = self::sperren($campaignId);
            if (!$k || !in_array($k['status'], ['entwurf','geplant'], true)) return null;
            if ($k['versand_start']) return $k;
            if ((int) $k['empfaenger'] > 0) {
                // Alte Teilsendungen haben keine verlässliche Liste bereits kontaktierter Personen.
                Tenant::update('campaigns', $campaignId, ['status'=>'pruefen']);
                return null;
            }
            foreach (self::empfaenger($campaignId) as $kunde) {
                Tenant::insert('campaign_deliveries', ['campaign_id'=>$campaignId,
                    'customer_id'=>$kunde['id'], 'adresse_hash'=>self::adressHash($kunde)]);
            }
            Tenant::update('campaigns', $campaignId, ['status'=>'geplant','versand_start'=>Util::jetzt()]);
            return $k;
        });
        if (!$k) return ['gesendet'=>0, 'offen'=>0, 'pruefen'=>1];
        $p = ['c'=>$campaignId];
        $teil = Tenant::all('campaign_deliveries', "campaign_id=:c AND status='offen'", $p, 'id', max(1,$schub));
        $html = self::html($k);
        $text = self::text($k);
        $gesendet = 0;
        foreach ($teil as $auftrag) {
            $id = (int) $auftrag['id'];
            if (Tenant::updateWhere('campaign_deliveries', ['status'=>'in_arbeit','versucht'=>Util::jetzt()],
                "id=:i AND status='offen'", ['i'=>$id]) !== 1) continue;
            $kunde = self::vorschau($campaignId, (int) $auftrag['customer_id'])['empfaenger'][0] ?? null;
            if (!$kunde || self::adressHash($kunde) !== $auftrag['adresse_hash']) {
                Tenant::update('campaign_deliveries', $id, ['status'=>'ausgeschlossen']);
                continue;
            }
            $abmelden = Customers::abmeldeLink($kunde);
            $betreff = $k['ab_test'] && $id % 2 === 0 && $k['ab_betreff'] !== '' ? $k['ab_betreff'] : $k['betreff'];
            try {
                $ok = Mail::anKunden($kunde, Automations::platzhalter((string) $betreff, $kunde),
                    Automations::platzhalter($text, $kunde) . "\n\n—\nAbmelden: " . $abmelden,
                    ['html'=>str_replace(['{{abmelden}}', '{vorname}', '{name}'],
                        [Util::attr($abmelden), Util::h((string) $kunde['vorname']), Util::h(Customers::name($kunde))], $html)]);
            } catch (Throwable $e) {
                $ok = false;
            }
            Tenant::update('campaign_deliveries', $id, ['status'=>$ok ? 'gesendet' : 'unklar']);
            if ($ok) ++$gesendet;
        }
        return DB::mitSperrversuch(static function () use ($campaignId, $p, $gesendet) {
            $aktuell = self::sperren($campaignId);
            $offen = Tenant::count('campaign_deliveries', "campaign_id=:c AND status='offen'", $p);
            $pruefen = Tenant::count('campaign_deliveries', "campaign_id=:c AND status IN ('unklar','in_arbeit')", $p);
            $anzahl = Tenant::count('campaign_deliveries', "campaign_id=:c AND status='gesendet'", $p);
            $status = $offen ? 'geplant' : ($pruefen || !$anzahl ? 'pruefen' : 'versendet');
            if ($aktuell && $aktuell['status'] !== 'versendet') {
                Tenant::update('campaigns', $campaignId, ['empfaenger'=>$anzahl, 'status'=>$status,
                    'versendet'=>$status === 'versendet' ? Util::jetzt() : null]);
                if ($status === 'versendet') {
                    Audit::schreiben('versendet', 'campaign', $campaignId, $anzahl . ' Empfänger');
                    Notify::senden('marketing', 'Newsletter versendet · ' . $aktuell['name'],
                        $anzahl . ' Empfänger.', '/app/kampagne.php?id=' . $campaignId);
                }
            }
            return compact('gesendet','offen','pruefen');
        });
    }

    /** Bausteine → E-Mail-HTML (tabellenbasiert, Outlook-tauglich). */
    public static function html(array $kampagne): string
    {
        $bloecke = Util::ausJson((string) $kampagne['bloecke'], []);
        $branding = Tenant::branding();
        $farbe = Util::h((string) $branding['primaer']);
        $inhalt = '';

        foreach ($bloecke as $b) {
            $typ = (string) ($b['typ'] ?? 'text');
            $d   = (array) ($b['daten'] ?? []);
            switch ($typ) {
                case 'ueberschrift':
                    $inhalt .= '<tr><td style="padding:0 32px 12px"><h2 style="margin:0;font-size:20px;'
                             . 'font-weight:650;color:#1a1a18">' . Util::h((string) ($d['text'] ?? '')) . '</h2></td></tr>';
                    break;
                case 'text':
                    $inhalt .= '<tr><td style="padding:0 32px 16px;font-size:15px;line-height:1.65;color:#2b2b28">'
                             . nl2br(Util::h((string) ($d['text'] ?? ''))) . '</td></tr>';
                    break;
                case 'knopf':
                    $inhalt .= '<tr><td style="padding:8px 32px 24px"><table role="presentation" cellpadding="0" cellspacing="0">'
                             . '<tr><td style="background:' . $farbe . ';border-radius:8px">'
                             . '<a href="' . Util::attr((string) ($d['url'] ?? '#')) . '" style="display:inline-block;'
                             . 'padding:12px 26px;color:#fff;text-decoration:none;font-weight:600;font-size:15px">'
                             . Util::h((string) ($d['text'] ?? 'Jetzt ansehen')) . '</a></td></tr></table></td></tr>';
                    break;
                case 'bild':
                    if ((string) ($d['url'] ?? '') !== '') {
                        $inhalt .= '<tr><td style="padding:0 0 20px"><img src="' . Util::attr((string) $d['url'])
                                 . '" alt="' . Util::attr((string) ($d['alt'] ?? '')) . '" style="width:100%;display:block"></td></tr>';
                    }
                    break;
                case 'trenner':
                    $inhalt .= '<tr><td style="padding:8px 32px 24px"><div style="height:1px;background:#eceae6"></div></td></tr>';
                    break;
                case 'angebot':
                    $inhalt .= '<tr><td style="padding:0 32px 20px">'
                             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                             . 'style="background:#fafaf8;border:1px solid #eceae6;border-radius:12px"><tr><td style="padding:20px">'
                             . '<div style="font-size:16px;font-weight:650;color:#1a1a18;margin-bottom:6px">'
                             . Util::h((string) ($d['titel'] ?? '')) . '</div>'
                             . '<div style="font-size:14px;color:#5a5a54;line-height:1.6;margin-bottom:12px">'
                             . Util::h((string) ($d['text'] ?? '')) . '</div>'
                             . '<div style="font-size:20px;font-weight:700;color:' . $farbe . '">'
                             . Util::h((string) ($d['preis'] ?? '')) . '</div>'
                             . '</td></tr></table></td></tr>';
                    break;
            }
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
             . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
             . '<body style="margin:0;background:#f5f5f3;font-family:-apple-system,BlinkMacSystemFont,'
             . '\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">'
             . '<div style="display:none;max-height:0;overflow:hidden">'
             . Util::h((string) $kampagne['vorschautext']) . '</div>'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px">'
             . '<tr><td align="center"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
             . 'style="max-width:600px;background:#fff;border-radius:14px;overflow:hidden;border:1px solid #e7e7e3">'
             . '<tr><td style="padding:26px 32px 20px"><span style="font-size:17px;font-weight:700;color:' . $farbe . '">'
             . Util::h(Tenant::name()) . '</span></td></tr>'
             . $inhalt
             . '<tr><td style="padding:22px 32px;background:#fafaf8;border-top:1px solid #f0f0ed;'
             . 'font-size:12px;color:#76766f;line-height:1.7">'
             . Util::h(Tenant::name()) . '<br>'
             . '<a href="{{abmelden}}" style="color:#76766f">Newsletter abbestellen</a>'
             . '</td></tr></table></td></tr></table></body></html>';
    }

    public static function text(array $kampagne): string
    {
        $bloecke = Util::ausJson((string) $kampagne['bloecke'], []);
        $zeilen = [];
        foreach ($bloecke as $b) {
            $d = (array) ($b['daten'] ?? []);
            switch ((string) ($b['typ'] ?? '')) {
                case 'ueberschrift': $zeilen[] = strtoupper((string) ($d['text'] ?? '')); break;
                case 'text':         $zeilen[] = (string) ($d['text'] ?? ''); break;
                case 'knopf':        $zeilen[] = ((string) ($d['text'] ?? '')) . ': ' . ((string) ($d['url'] ?? '')); break;
                case 'angebot':      $zeilen[] = ((string) ($d['titel'] ?? '')) . "\n" . ((string) ($d['text'] ?? ''))
                                                 . "\n" . ((string) ($d['preis'] ?? '')); break;
                case 'trenner':      $zeilen[] = '—'; break;
            }
        }
        return implode("\n\n", array_filter($zeilen));
    }

    /** Öffnungs- und Klickrate in Prozent. */
    public static function quoten(array $k): array
    {
        $e = max(1, (int) $k['empfaenger']);
        return [
            'oeffnung' => round((int) $k['geoeffnet'] / $e * 100, 1),
            'klick'    => round((int) $k['geklickt'] / $e * 100, 1),
            'abmeldung'=> round((int) $k['abgemeldet'] / $e * 100, 1),
        ];
    }
}
