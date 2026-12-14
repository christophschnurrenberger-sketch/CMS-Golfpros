<?php
/** Lokaler CSV-Import. Ein Namens- oder Adresstreffer allein ist keine Zuordnung. */
final class Handicap
{
    public static function stand(array $kunde): string
    {
        $letzte = Tenant::one('performance_entries', "customer_id=:k AND hcp!=''", ['k'=>$kunde['id']], 'datum DESC');
        return max((string) $kunde['hcp_stand'], (string) ($letzte['datum'] ?? ''));
    }

    public static function vorschau(string $csv): array
    {
        if (strlen($csv)>131072 || !mb_check_encoding($csv,'UTF-8')) {
            throw new DomainException('Bitte UTF-8 und höchstens 128 KB verwenden.');
        }
        $zeilen = preg_split('/\R/u',trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv)));
        if (mb_strtolower(trim(array_shift($zeilen))) !== 'name;email;hcp;datum' || !$zeilen || count($zeilen)>200) {
            throw new DomainException('Bitte die angegebene Kopfzeile und 1 bis 200 Datenzeilen verwenden.');
        }
        $kunden = Tenant::all('customers','',[],'id',0,0,'id,vorname,nachname,email,hcp,hcp_stand,geaendert');
        $liste = [];
        foreach ($zeilen as $nr=>$zeile) {
            if (str_contains($zeile, "\0")) throw new DomainException('Bitte eine Textdatei verwenden.');
            $felder = array_map(static fn($v)=>trim((string) $v),str_getcsv($zeile,';','"',''));
            [$name,$email,$wert,$datum] = $felder + ['','','',''];
            $hcp = Util::hcpNormal($wert);
            $tag = DateTimeImmutable::createFromFormat('!Y-m-d',$datum);
            if (count($felder)!==4 || $name==='' || $hcp==='' || !$tag || $tag->format('Y-m-d')!==$datum
                || $datum>Util::heute() || ($hcp!=='PR' && ((float) $hcp > 54 || (float) $hcp < 0))) {
                throw new DomainException('Bitte Name, Handicap und Datum in Zeile '.($nr+2).' prüfen.');
            }
            $treffer = [];
            foreach ($kunden as $kunde) {
                if (mb_strtolower(Customers::name($kunde)) !== mb_strtolower($name)
                    && ($email==='' || strcasecmp($email,$kunde['email'])!==0)) continue;
                $kunde['stand'] = self::stand($kunde);
                $treffer[$kunde['id']] = $kunde;
            }
            $liste[] = compact('name','email','hcp','datum','treffer');
        }
        return ['hash'=>hash('sha256',$csv),'liste'=>$liste];
    }

    public static function uebernehmen(array $lauf, array $wahl): int
    {
        return DB::mitSperrversuch(static function () use ($lauf,$wahl) {
            $anzahl = 0;
            $schon = [];
            foreach ($lauf['liste'] as $nr=>$zeile) {
                $id = (int) ($wahl[$nr] ?? 0);
                if (!$id) continue;
                $alt = $zeile['treffer'][$id] ?? null;
                if (!$alt || isset($schon[$id])) {
                    throw new DomainException('Bitte jede passende Akte höchstens einmal auswählen.');
                }
                $schon[$id] = true;
                DB::query('UPDATE customers SET hcp=hcp WHERE workspace_id=:w AND id=:i',['w'=>Tenant::id(),'i'=>$id]);
                if (Tenant::count('performance_entries','customer_id=:k AND import_hash=:h',['k'=>$id,'h'=>$lauf['hash']])) continue;
                $aktuell = Tenant::find('customers',$id);
                if (!$aktuell || $aktuell['hcp']!==$alt['hcp'] || $aktuell['geaendert']!==($alt['geaendert']??null)
                    || self::stand($aktuell)>$zeile['datum']) {
                    throw new DomainException('Die Akte wurde geändert oder enthält einen neueren Stand. Bitte Vorschau prüfen.');
                }
                if ($aktuell['hcp']===$zeile['hcp'] && $aktuell['hcp_stand']===$zeile['datum']) continue;
                $daten = ['hcp'=>$zeile['hcp'],'hcp_stand'=>$zeile['datum']];
                if (!Tenant::updateWhere('customers',$daten,'id=:i AND hcp=:alt AND hcp_stand=:stand',
                    ['i'=>$id,'alt'=>$aktuell['hcp'],'stand'=>$aktuell['hcp_stand']])) {
                    throw new DomainException('Die Akte wurde inzwischen geändert.');
                }
                Tenant::insert('performance_entries',['customer_id'=>$id,'datum'=>$zeile['datum'],'hcp'=>$zeile['hcp'],
                    'hcp_alt'=>$alt['hcp'],'quelle'=>'csv','import_hash'=>$lauf['hash']]);
                Audit::schreiben('import','customer',$id,'Handicap · CSV '.substr($lauf['hash'],0,12));
                ++$anzahl;
            }
            return $anzahl;
        });
    }
}
