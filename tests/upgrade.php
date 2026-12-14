<?php
/** Vorher zum Testen den echten V10-Stand in einem separaten PHP-Prozess anlegen. */
$vorMigration = static function (string $ordner) {
    $alt = $ordner . '/v10.php';
    $git = proc_open(['git', 'show', '1b276232878b9523accedd29adceea225ae7597f:lib/Schema.php'],
        [1 => ['file', $alt, 'w'], 2 => STDERR], $pipes, GP_ROOT);
    if (proc_close($git) !== 0) throw new RuntimeException('Referenzcommit 1b27623 für Upgrade-Test erforderlich');
    $code = <<<'CODE'
        require $argv[1];
        require 'lib/bootstrap.php';
        if (Schema::VERSION !== 10) exit(1);
        $w = DB::insert('workspaces', ['slug' => 'bestand', 'name' => 'Alte Schule']);
        Tenant::setzen($w);
        $id = Tenant::insert('events', ['art' => 'workshop', 'titel' => 'Bestand', 'preis_cent' => 999,
            'start' => '2025-02-01 09:00:00', 'ende' => '2025-02-01 10:00:00', 'status' => 'abgeschlossen']);
        $kunde = Tenant::insert('customers', ['nachname' => 'Beispiel']);
        Tenant::insert('event_registrations', ['event_id' => $id, 'customer_id' => $kunde, 'bezahlt' => 1]);
        CODE;
    $kind = proc_open([PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'),
        '-d', 'log_errors=1', '-r', $code, $alt], [1 => STDOUT, 2 => STDERR], $pipes, GP_ROOT,
        ['GP_CONFIG' => $ordner . '/config.php', 'PATH' => getenv('PATH')]);
    if (proc_close($kind) !== 0) throw new RuntimeException('V10-Installation fehlgeschlagen');
};
require __DIR__ . '/fixtures/pilot.php';
Tenant::setzen((int) Tenant::nachSlug('bestand')['id']);
$vor = Tenant::one('events');
Schema::migrate();
pruefe(Tenant::one('events') === $vor && $vor['kursrolle'] === 'neutral' && $vor['buchungsweg'] === 'intern'
    && $vor['art'] === 'workshop' && (int) $vor['preis_cent'] === 999, 'V10-Workshop bleibt nach Upgrade und Wiederholung neutral');
Events::speichern(['titel' => 'Altbestand'], (int) $vor['id']);
pruefe(Tenant::one('events')['titel'] === 'Altbestand' && Tenant::one('event_registrations')['preis_cent'] === null
    && (int) Tenant::one('event_registrations')['bezahlt'] === 1, 'Bearbeitbar, keine rückwirkend erfundenen Preisangaben');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
