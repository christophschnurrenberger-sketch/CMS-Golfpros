<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('GP_ROOT', dirname(__DIR__, 2));
$ordner = sys_get_temp_dir() . '/tp-pilot-' . bin2hex(random_bytes(6));
if (!mkdir($ordner, 0700)) {
    throw new RuntimeException('Testordner fehlt');
}
register_shutdown_function(static function () use ($ordner) {
    foreach (glob($ordner . '/*') as $pfad) {
        unlink($pfad);
    }
    rmdir($ordner);
});
require_once GP_ROOT . '/lib/Config.php';
$port = random_int(21000, 29000);
$basis = "http://127.0.0.1:$port";
$db = ['driver' => 'sqlite', 'path' => $ordner . '/test.sqlite'];
// Optional nur mit explizitem lokalem Testsocket und einer frisch erzeugten Datenbank.
$socket = getenv('TP_TEST_SOCKET');
if ($socket && str_starts_with($socket, '/tmp/') && ini_get('pdo_mysql.default_socket') === $socket) {
    $user = posix_getpwuid(posix_getuid())['name'];
    $verwaltung = new PDO('mysql:unix_socket=' . $socket, $user);
    $name = 'teepilot_test_' . bin2hex(random_bytes(8));
    $verwaltung->exec("CREATE DATABASE $name CHARACTER SET utf8mb4");
    register_shutdown_function(static fn() => $verwaltung->exec("DROP DATABASE $name"));
    $db = ['driver' => 'mysql', 'host' => 'localhost', 'user' => $user, 'name' => $name];
} elseif ($socket) {
    throw new RuntimeException('Bitte expliziten lokalen Testsocket auch in pdo_mysql.default_socket setzen.');
}
if (!Config::write([
    'db' => $db,
    'secret' => bin2hex(random_bytes(32)), 'base_url' => $basis,
    'stripe' => ['webhook_secret' => $webhookTest ?? ''],
    'mail' => ['transport' => 'keiner', 'from_email' => 'test@example.invalid'],
], $ordner . '/config.php') || !putenv('GP_CONFIG=' . $ordner . '/config.php')) {
    throw new RuntimeException('Testkonfiguration fehlt');
}
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (isset($vorMigration)) $vorMigration($ordner);
require GP_ROOT . '/lib/bootstrap.php';
if ($socket) echo "Lokaler Test mit PDO MySQL\n";
$ok = 0;
function pruefe(bool $bedingung, string $text): void
{
    global $ok;
    if (!$bedingung) {
        throw new RuntimeException($text);
    }
    echo "  ✓ $text\n";
    $ok++;
}
function abgelehnt(callable $aktion, string $text): void
{
    try {
        $aktion();
    } catch (DomainException $e) {
        pruefe(true, $text);
        return;
    }
    pruefe(false, $text);
}
function kurs(array $werte = []): int
{
    return Events::speichern($werte + [
        'titel' => 'Samstag auf der Range', 'status' => 'veroeffentlicht',
        'start' => date('Y-m-d 10:00:00', strtotime('+7 days')),
        'ende' => date('Y-m-d 12:00:00', strtotime('+7 days')),
        'kapazitaet' => 2, 'ort_text' => 'Range West', 'preis_cent' => 3900,
    ]);
}
function gruppe(int $id, int $zahl = 4): array
{
    global $kunden;
    $ids = [];
    for ($i = 0; $i < $zahl; $i++) {
        $ids[] = Tenant::insert('event_registrations', [
            'event_id' => $id, 'customer_id' => $kunden[$i],
            'status' => $i < 2 ? 'angemeldet' : 'warteliste',
        ]);
    }
    return $ids;
}
function stand(int $id): string
{
    return implode(',', array_column(Events::anmeldungen($id, 'alle'), 'status'));
}
function schule(string $slug): int
{
    $id = DB::insert('workspaces', ['slug' => $slug, 'name' => 'Schule ' . $slug, 'plan' => 'academy']);
    Tenant::setzen($id);
    Tenant::einstellungSetzen('module', array_keys(Module::alle()));
    return $id;
}
$andere = schule('west');
$fremd = kurs();
$fremdkunde = Tenant::insert('customers', ['vorname' => 'A', 'email' => 'familie@example.invalid']);
$ws = schule('ost');
$kunden = [];
foreach (range('A', 'J') as $name) {
    $kunden[] = Tenant::insert('customers', ['vorname' => $name, 'nachname' => 'Beispiel',
        'email' => ($name === 'B' || $name === 'A' ? 'familie' : strtolower($name)) . '@example.invalid']);
}

/** Zwei unabhängige PDO-Verbindungen, beide vor dem Startsignal initialisiert. */
function parallel(int $id, array $werte, string $aktion): array
{
    global $ordner, $ws;
    $code = <<<'CODE'
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        require 'lib/bootstrap.php';
        Tenant::setzen((int) $argv[1]);
        echo "bereit\n";
        stream_set_timeout(STDIN, 8);
        if (!fgets(STDIN)) exit(2);
        $id = (int) $argv[2];
        $wert = (int) $argv[3];
        if ($argv[4] === 'automatik') {
            echo json_encode(Automations::laufen());
        } elseif ($argv[4] === 'erinnern') {
            echo json_encode(Erinnerungen::versenden());
        } elseif ($argv[4] === 'beleg') {
            echo json_encode(Invoices::ausTerminen([$wert]));
        } elseif ($argv[4] === 'ausgleich') {
            echo json_encode(Invoices::alsBezahlt($id));
        } elseif ($argv[4] === 'stripe') {
            echo json_encode(Checkout::meldung(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)));
        } elseif ($argv[4] === 'termin') {
            echo json_encode(Bookings::buchen(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)));
        } elseif ($argv[4] === 'storno') {
            echo json_encode(Bookings::absagen($id));
        } elseif ($argv[4] === 'kauf') {
            Commerce::alsBezahlt($wert);
            echo json_encode(true);
        } else {
            echo json_encode($argv[4] === 'ab' ? Events::abmelden($wert, $id) : Events::anmelden($id, $wert));
        }
        CODE;
    $prozesse = [];
    try {
        foreach ($werte as $wert) {
            $p = proc_open([PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'), '-d', 'log_errors=1', '-r', $code, (string) $ws, (string) $id,
                (string) $wert, $aktion], [['pipe','r'], ['pipe','w'], STDERR], $pipes, GP_ROOT,
                ['GP_CONFIG' => $ordner . '/config.php', 'PATH' => getenv('PATH')]);
            $prozesse[] = [$p, $pipes];
        }
        foreach ($prozesse as [, $pipes]) {
            stream_set_timeout($pipes[1], 15);
            if (fgets($pipes[1]) !== "bereit\n") throw new RuntimeException('Prozess nicht bereit');
        }
        foreach ($prozesse as [, $pipes]) fwrite($pipes[0], "los\n");
        $antworten = [];
        foreach ($prozesse as [$p, $pipes]) {
            $antworten[] = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            if (proc_close($p) !== 0) throw new RuntimeException('Paralleltest abgebrochen');
        }
        return $antworten;
    } finally {
        foreach ($prozesse as [$p]) {
            if (is_resource($p)) {
                proc_terminate($p);
                proc_close($p);
            }
        }
    }
}
