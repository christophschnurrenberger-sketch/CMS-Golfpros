<?php
/** Guthaben und Termin werden immer in derselben Transaktion geschrieben. */
final class Paketkonto
{
    public static function verwendbar(array $konto, int $leistung, string $start): bool
    {
        if ($konto['status'] !== 'aktiv' || $konto['einheiten_genutzt'] >= $konto['einheiten_gesamt']
            || ($konto['laeuft_ab'] && $konto['laeuft_ab'] < max($start, Events::jetzt()))
            || ($konto['gekauft'] && $start && $konto['gekauft'] > $start)) return false;
        if (!$konto['package_id']) return true;
        $vorlage = Tenant::find('packages', (int) $konto['package_id']);
        return $vorlage && (!$vorlage['service_id'] || (int) $vorlage['service_id'] === $leistung);
    }

    public static function bewegen(int $termin, int $id, int $kunde, int $leistung, string $start, bool $zurueck): void
    {
        $konto = DB::one('SELECT * FROM customer_packages WHERE workspace_id=:w AND id=:i AND customer_id=:k'
            . (DB::istSqlite() ? '' : ' FOR UPDATE'), ['w' => Tenant::id(), 'i' => $id, 'k' => $kunde]);
        if (!$kunde || !$konto || ($zurueck ? !$konto['einheiten_genutzt'] : !self::verwendbar($konto, $leistung, $start))) {
            throw new DomainException('Dieses Paket ist für den Termin nicht verfügbar. Bitte die Auswahl prüfen.');
        }
        $genutzt = (int) $konto['einheiten_genutzt'] + ($zurueck ? -1 : 1);
        $status = match (true) {
            $konto['status'] === 'storniert' => 'storniert',
            $konto['status'] === 'abgelaufen' || ($konto['laeuft_ab'] && $konto['laeuft_ab'] < Events::jetzt()) => 'abgelaufen',
            $genutzt >= $konto['einheiten_gesamt'] => 'aufgebraucht',
            default => 'aktiv',
        };
        Tenant::update('customer_packages', $id, ['einheiten_genutzt' => $genutzt, 'status' => $status]);
        Tenant::insert('package_movements', [
            'customer_id' => $kunde, 'customer_package_id' => $id, 'booking_id' => $termin,
            'aktion' => $zurueck ? 'rueckgabe' : 'verbrauch', 'rest' => (int) $konto['einheiten_gesamt'] - $genutzt,
            'user_id' => Auth::id(), 'zeit_utc' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
