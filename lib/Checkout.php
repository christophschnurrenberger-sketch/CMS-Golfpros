<?php
/** Lokale Zuordnung zum direkten Stripe-Konto. Keine Weiterleitung an Connect-Konten. */
final class Checkout
{
    public const MINUTEN = 10;

    public static function rueckkehr(int $id): string
    {
        return hash_hmac('sha256', 'bestellung:' . Tenant::id() . ':' . $id, (string) Config::get('secret'));
    }

    private static function sperren(int $order): array
    {
        $wo = ' WHERE workspace_id=:w AND id=:o';
        $p = ['w'=>Tenant::id(), 'o'=>$order];
        if (DB::istSqlite()) DB::query('UPDATE orders SET id=id' . $wo, $p);
        $satz = DB::one('SELECT * FROM orders' . $wo . (DB::istSqlite() ? '' : ' FOR UPDATE'), $p);
        if (!$satz) throw new DomainException('Bestellung nicht gefunden.');
        return $satz;
    }

    /** Aktuelle Fremdreservierungen. Eine abgelaufene Frist erfordert keinen Cronjob. */
    public static function gehalten(int $event, int $eigene = 0): int
    {
        return Tenant::count('event_holds', 'event_id=:e AND order_id!=:o AND bis_utc>:jetzt',
            ['e'=>$event, 'o'=>$eigene, 'jetzt'=>gmdate('Y-m-d H:i:s')]);
    }

    public static function reservieren(int $order): void
    {
        DB::mitSperrversuch(static function () use ($order) {
            $o = self::sperren($order);
            if ($o['status'] !== 'offen') throw new DomainException('Diese Bestellung ist bereits abgeschlossen.');
            $positionen = DB::all('SELECT event_id,menge FROM order_items WHERE workspace_id=:w AND order_id=:o
                AND event_id IS NOT NULL ORDER BY event_id' . (DB::istSqlite() ? '' : ' FOR UPDATE'),
                ['w'=>Tenant::id(), 'o'=>$order]);
            $kurse = [];
            foreach ($positionen as $p) {
                $id = (int) $p['event_id'];
                if (!$id || $p['menge'] != 1 || isset($kurse[$id])) throw new DomainException('Ein Platz pro Kurs und Person möglich.');
                $kurse[$id] = Events::sperren($id);
            }
            foreach ($kurse as $id=>$e) {
                if (!$e || !Events::verfuegbar() || !Events::offen($e) || $e['buchungsweg'] !== 'intern'
                    || !Events::freiePlaetze($e) || !$o['customer_id']
                    || Tenant::count('event_registrations', "event_id=:e AND customer_id=:k AND status IN ('angemeldet','warteliste')",
                        ['e'=>$id, 'k'=>$o['customer_id']])) {
                    throw new DomainException('Dieser Platz kann nicht reserviert werden. Bitte prüfe deine Buchung oder wähle einen anderen Termin.');
                }
                Tenant::insert('event_holds', ['event_id'=>$id,'order_id'=>$order,
                    'bis_utc'=>gmdate('Y-m-d H:i:s',time()+self::MINUTEN*60)]);
            }
        });
    }

    public static function freigeben(int $order): void
    {
        Tenant::deleteWhere('event_holds', 'order_id=:o', ['o'=>$order]);
    }

    public static function verbinden(int $order, string $sitzung): void
    {
        if (!preg_match('/^cs_[A-Za-z0-9_]{1,190}$/D', $sitzung)) throw new DomainException('Ungültige Zahlungsreferenz.');
        Tenant::insert('checkout_sessions', [
            'order_id'=>$order,'sitzung'=>$sitzung,'live'=> (int) !Stripe::testmodus(),
        ]);
    }

    /** Vollständige Überweisung zu einer offenen Bestellung ohne Anbietersitzung. */
    public static function ueberweisung(int $id, string $wert, string $waehrung, string $datum, string $bezug): void
    {
        if (!Auth::darf('payments.write') || !Events::finanzen()) throw new DomainException('Keine Berechtigung.');
        $cent = Events::preis(trim($wert));
        $bezug = trim($bezug);
        DB::mitSperrversuch(static function () use ($id,$cent,$waehrung,$datum,$bezug) {
            $o = self::sperren($id);
            if ($o['status'] !== 'offen' || $o['zahlungsart'] !== 'ueberweisung' || $o['waehrung'] !== $waehrung || $cent !== (int) $o['summe_cent']
                || $cent <= 0 || $bezug === '' || mb_strlen($bezug) > 80 || $datum > Util::heute()
                || $datum < substr($o['erstellt'],0,10) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$datum)
                || date('Y-m-d',strtotime($datum)) !== $datum || DB::one(
                    'SELECT id FROM checkout_sessions WHERE workspace_id=:w AND order_id=:i' . (DB::istSqlite() ? '' : ' FOR UPDATE'),
                    ['w'=>Tenant::id(),'i'=>$id])) {
                throw new DomainException('Bitte Betrag, Währung, Datum, Referenz und Zahlungsweg prüfen. Nur vollständige Überweisungen sind möglich.');
            }
            try {
                Tenant::insert('manual_receipts',['order_id'=>$id,'user_id'=>Auth::id(),'referenz'=>$bezug,
                    'datum'=>$datum,'waehrung'=>$waehrung,'betrag_cent'=>$cent]);
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;
                throw new DomainException('Diese Zahlungsreferenz ist bereits erfasst.');
            }
            Commerce::alsBezahlt($id,'ueberweisung');
            Tenant::updateWhere('payments', ['notiz'=>'Überweisung vom ' . $datum . ' · ' . $bezug],
                'order_id=:o',['o'=>$id]);
        });
    }

    /** Nach erfolgreicher Signaturprüfung. Nur Checkout-Sitzungen dürfen eine Bestellung einlösen. */
    public static function meldung(array $event): string
    {
        $typ = $event['type'] ?? '';
        $nr = $event['id'] ?? '';
        $obj = $event['data']['object'] ?? [];
        if (!is_string($nr) || !preg_match('/^evt_[A-Za-z0-9_]{1,150}$/D', $nr) || !is_array($obj)
            || !empty($event['account']) || !empty($event['context'])
            || ($event['livemode'] ?? null) !== !Stripe::testmodus()) return 'ignoriert';
        if ($typ === 'charge.refunded') {
            $intent = $obj['payment_intent'] ?? '';
            if (!is_string($intent) || !$intent) return 'ignoriert';
            $bindung = DB::one('SELECT * FROM checkout_sessions WHERE zahlung=:z', ['z'=>$intent]);
        } else {
            if (!in_array($typ,['checkout.session.completed','checkout.session.async_payment_succeeded',
                'checkout.session.async_payment_failed','checkout.session.expired'],true)
                || ($obj['object'] ?? '') !== 'checkout.session' || ($obj['mode'] ?? '') !== 'payment'
                || !is_string($obj['id'] ?? null)) return 'ignoriert';
            $bindung = DB::one('SELECT * FROM checkout_sessions WHERE sitzung=:s', ['s'=>$obj['id']]);
        }
        if (!$bindung || (bool) $bindung['live'] !== $event['livemode']) return 'ignoriert';
        $ws = (int) $bindung['workspace_id'];
        $id = (int) $bindung['order_id'];
        if ($typ !== 'charge.refunded' && ($obj['id'] !== $bindung['sitzung']
            || ($obj['metadata']['workspace_id'] ?? null) !== (string) $ws
            || ($obj['metadata']['order_id'] ?? null) !== (string) $id
            || ($obj['client_reference_id'] ?? null) !== (string) $id)) return 'ignoriert';
        Tenant::setzen($ws);
        return DB::mitSperrversuch(static function () use ($id,$nr,$typ,$obj,$bindung) {
            $order = self::sperren($id);
            // Vor dem ersten konsistenten Lesezugriff auch die Kursplätze sperren.
            $posten = DB::all('SELECT event_id FROM order_items WHERE workspace_id=:w AND order_id=:o
                AND event_id IS NOT NULL ORDER BY event_id' . (DB::istSqlite() ? '' : ' FOR UPDATE'),
                ['w'=>Tenant::id(), 'o'=>$id]);
            foreach ($posten as $p) Events::sperren((int) $p['event_id']);
            if (Tenant::count('checkout_events','ereignis=:e',['e'=>$nr])) return 'wiederholt';
            $zahlung = $obj['payment_intent'] ?? '';
            $ergebnis = 'offen';
            $erstattet = null;
            if ($typ === 'charge.refunded') {
                // Stripe meldet den kumulierten Betrag. Späte Meldungen dürfen ihn nicht zurücksetzen.
                $betrag = $obj['amount_refunded'] ?? null;
                $summe = (int) $order['summe_cent'];
                if (($obj['object'] ?? '') !== 'charge' || $order['status'] !== 'bezahlt'
                    || ($obj['amount'] ?? null) !== $summe || ($obj['currency'] ?? '') !== strtolower($order['waehrung'])
                    || !is_int($betrag) || $betrag <= 0 || $betrag > $summe) {
                    $ergebnis = 'abweichung';
                } else {
                    $erstattet = $betrag;
                    if ($betrag <= (int) $order['erstattet_cent']) {
                        $ergebnis = 'wiederholt';
                    } else {
                        // Rechnung, belegte Plätze und verbrauchte Leistungen bleiben bis zur Prüfung erhalten.
                        Tenant::update('orders', $id, ['erstattet_cent'=>$betrag]);
                        $ergebnis = $betrag === $summe ? 'erstattung_pruefen' : 'teilweise_erstattet';
                    }
                }
            } elseif (in_array($typ,['checkout.session.async_payment_failed','checkout.session.expired'],true)) {
                if ($order['status'] === 'offen') self::freigeben($id);
                $ergebnis = 'kein_eingang';
            } elseif (($obj['payment_status'] ?? '') === 'paid') {
                if (($obj['amount_total'] ?? null) !== (int) $order['summe_cent']
                    || ($obj['currency'] ?? '') !== strtolower($order['waehrung']) || ($obj['status'] ?? '') !== 'complete'
                    || !is_string($zahlung) || !preg_match('/^pi_[A-Za-z0-9_]{1,115}$/D', $zahlung)) {
                    $ergebnis = 'abweichung';
                } elseif ($order['status'] === 'offen') {
                    Tenant::update('checkout_sessions', (int) $bindung['id'], ['zahlung'=>$zahlung]);
                    Commerce::alsBezahlt($id, 'karte', $zahlung);
                    $ergebnis = 'bezahlt';
                } else {
                    $aktuell = Tenant::find('checkout_sessions', (int) $bindung['id']);
                    $ergebnis = $aktuell['zahlung'] === $zahlung ? 'wiederholt' : 'abweichung';
                }
            }
            if (in_array($ergebnis,['erstattung_pruefen','teilweise_erstattet','abweichung'],true)) {
                Notify::senden('payment', $ergebnis === 'abweichung' ? 'Zahlung abgleichen' : 'Erstattung prüfen',
                    'Bestellung ' . $order['nummer'], '/app/zahlungen.php');
            }
            Tenant::insert('checkout_events', ['ereignis'=>$nr,'order_id'=>$id,'typ'=>$typ,
                'ergebnis'=>$ergebnis,'erstattet_cent'=>$erstattet,'zeit_utc'=>gmdate('Y-m-d H:i:s')]);
            return $ergebnis;
        });
    }
}
