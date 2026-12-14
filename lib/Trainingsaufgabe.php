<?php
/** Individuelle Kopie einer Übung. Die Freigabe fixiert den Stand für alle Ergebnisse. */
final class Trainingsaufgabe
{
    public static function speichern(int $termin, int $uebung, string $ziel, int $teilen = 0): void
    {
        if (!Auth::darf('modul.training') || !Auth::darf('training.write')) throw new DomainException('Keine Berechtigung.');
        DB::mitSperrversuch(static function () use ($termin, $uebung, $ziel, $teilen) {
            $p = ['w' => Tenant::id(), 'b' => $termin];
            $wo = ' WHERE workspace_id=:w AND id=:b';
            if (DB::istSqlite()) DB::query('UPDATE bookings SET id=id' . $wo, $p);
            $b = DB::one('SELECT * FROM bookings' . $wo . (DB::istSqlite() ? '' : ' FOR UPDATE'), $p);
            if (!$b || !$b['customer_id'] || $b['status'] === 'abgesagt'
                || (Auth::rolle() === 'trainer' && (int) $b['trainer_id'] !== Auth::id())) {
                throw new DomainException('Bitte einen eigenen Termin mit Spieler wählen.');
            }
            $alt = Tenant::one('training_tasks', 'booking_id=:b', ['b' => $termin]);
            if ($alt && ($alt['freigabe_utc'] || $alt['customer_id'] != $b['customer_id'])) {
                throw new DomainException('Die Aufgabe ist bereits abgeschlossen.');
            }
            if ($teilen) {
                if (!$alt || $teilen !== (int) $alt['id']) throw new DomainException('Vorschau bitte neu laden.');
                Tenant::update('training_tasks', $teilen, ['freigabe_utc' => gmdate('Y-m-d H:i:s')]);
                Audit::schreiben('veroeffentlicht', 'training_task', $teilen);
                return;
            }
            $e = Tenant::find('exercises', $uebung);
            if (!$e || trim($ziel) === '' || mb_strlen($ziel) > 250) throw new DomainException('Bitte Übung und Ziel angeben.');
            // Neue Vorschau hat eine neue ID. Ein alter Tab kann keinen geänderten Entwurf freigeben.
            if ($alt) Tenant::delete('training_tasks', (int) $alt['id']);
            Tenant::insert('training_tasks', [
                'booking_id' => $termin, 'customer_id' => $b['customer_id'], 'exercise_id' => $uebung,
                'user_id' => Auth::id(), 'ziel' => trim($ziel), 'titel' => $e['titel'],
                'anleitung' => $e['beschreibung'], 'dauer_min' => $e['dauer_min'], 'wiederholungen' => $e['wiederholungen'],
            ]);
        });
    }

    public static function ergebnis(int $kunde, int $id, string $treffer, string $anzahl, string $meter, string $kennung): void
    {
        $meter = str_replace(',', '.', trim($meter));
        if (!Tenant::modul('training') || !preg_match('/^[a-f0-9]{32}$/D', $kennung)
            || !preg_match('/^\d{1,4}$/D', $treffer) || !preg_match('/^[1-9]\d{0,3}$/D', $anzahl)
            || (int) $treffer > (int) $anzahl || !preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $meter) || (float) $meter <= 0) {
            throw new DomainException('Bitte Treffer, Versuche und die Entfernung in Metern prüfen.');
        }
        DB::mitSperrversuch(static function () use ($kunde, $id, $treffer, $anzahl, $meter, $kennung) {
            $p = ['w' => Tenant::id(), 'i' => $id, 'k' => $kunde];
            $wo = ' WHERE workspace_id=:w AND id=:i AND customer_id=:k AND freigabe_utc IS NOT NULL';
            if (DB::istSqlite()) DB::query('UPDATE training_tasks SET id=id' . $wo, $p);
            if (!DB::one('SELECT id FROM training_tasks' . $wo . (DB::istSqlite() ? '' : ' FOR UPDATE'), $p)) {
                throw new DomainException('Diese Aufgabe ist nicht verfügbar.');
            }
            if (Tenant::count('training_attempts', 'task_id=:t AND kennung=:x', ['t' => $id, 'x' => $kennung])) return;
            Tenant::insert('training_attempts', [
                'customer_id' => $kunde, 'task_id' => $id, 'kennung' => $kennung,
                'treffer' => (int) $treffer, 'versuche' => (int) $anzahl,
                'distanz_cm' => (int) round((float) $meter * 100), 'zeit_utc' => gmdate('Y-m-d H:i:s'),
            ]);
        });
    }

    public static function ergebnisse(array $aufgabe): array
    {
        $liste = Tenant::all('training_attempts', 'task_id=:t AND customer_id=:k',
            ['t' => $aufgabe['id'], 'k' => $aufgabe['customer_id']], 'id DESC', 10);
        return array_map(static function ($e) {
            $distanz = rtrim(rtrim(number_format($e['distanz_cm'] / 100, 2, ',', ''), '0'), ',');
            $quote = round(100 * $e['treffer'] / $e['versuche']);
            return $e['treffer'] . ' von ' . $e['versuche'] . ' · ' . $quote . ' % · ' . $distanz . ' m';
        }, $liste);
    }
}
