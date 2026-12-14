<?php
/**
 * Öffentliche Terminbuchung ohne Kundenkonto, mit eigener SQLite-Datenbank.
 * Aus dem Projektverzeichnis mit php tests/gastbuchung.php starten.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function pruefe(bool $ok, string $text): void
{
    global $bestanden;
    if (!$ok) {
        throw new RuntimeException($text);
    }
    $bestanden++;
    echo "  ✓ $text\n";
}

function buchungsseite(string $url, ?array $daten = null): string
{
    $anfrage = curl_init($url);
    curl_setopt_array($anfrage, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    if ($daten !== null) {
        curl_setopt($anfrage, CURLOPT_POSTFIELDS, http_build_query($daten));
    }
    $html = curl_exec($anfrage);
    $status = curl_getinfo($anfrage, CURLINFO_RESPONSE_CODE);
    if ($status !== 200 || !is_string($html) || !str_contains($html, '</html>')) {
        throw new RuntimeException("Unvollständige Buchungsseite (HTTP $status) " . curl_error($anfrage));
    }
    return $html;
}

/** Die Werte für den nächsten Schritt stammen aus dem ausgelieferten Formular. */
function formular(string $html, string $merkmal): array
{
    preg_match_all('~<form\b[^>]*>.*?</form>~si', $html, $formulare);
    foreach ($formulare[0] as $form) {
        if (str_contains($form, $merkmal)) {
            preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $form, $felder);
            return array_combine($felder[1], array_map('html_entity_decode', $felder[2]));
        }
    }
    throw new RuntimeException("Formular fehlt ($merkmal)");
}

$bestanden = 0;
$ordner = sys_get_temp_dir() . '/teepilot-gast-' . bin2hex(random_bytes(6));
if (!mkdir($ordner, 0700)) {
    throw new RuntimeException('Temporäres Verzeichnis konnte nicht angelegt werden.');
}
$server = null;
try {
    $port = random_int(20000, 29999);
    $basis = "http://127.0.0.1:$port";
    $url = $basis . '/buchen.php?w=demo';
    $konfig = $ordner . '/config.php';
    require_once dirname(__DIR__) . '/lib/Config.php';
    if (!Config::write([
        'db' => ['driver' => 'sqlite', 'path' => $ordner . '/test.sqlite'],
        'secret' => bin2hex(random_bytes(32)),
        'base_url' => $basis,
        'mail' => ['transport' => 'keiner'],
    ], $konfig)) {
        throw new RuntimeException('Testkonfiguration konnte nicht geschrieben werden.');
    }
    if (!putenv('GP_CONFIG=' . $konfig)) {
        throw new RuntimeException('Testkonfiguration konnte nicht aktiviert werden.');
    }
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    require dirname(__DIR__) . '/lib/bootstrap.php';
    Tenant::setzen(Demo::anlegen());
    $anzahl = Tenant::count('bookings');

    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', GP_ROOT],
        [1 => ['file', $ordner . '/server.log', 'a'], 2 => ['file', $ordner . '/server.log', 'a']],
        $rohre, GP_ROOT);
    if (!is_resource($server)) {
        throw new RuntimeException('Testserver konnte nicht gestartet werden.');
    }
    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        if (!proc_get_status($server)['running']) {
            throw new RuntimeException('Testserver beendet. Ist der Port bereits belegt?');
        }
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket) {
            fclose($socket);
            break;
        }
    }
    if (!$socket) {
        throw new RuntimeException('Testserver nach fünf Sekunden nicht bereit.');
    }

    // Kein Termin an der Vorlaufgrenze, der beim Ausfüllen ablaufen kann.
    $wahl = formular(buchungsseite($url . '&liste=1&datum=' . date('Y-m-d', strtotime('+7 days'))), 'name="start"');
    $daten = formular(buchungsseite($url, $wahl), 'name="aktion" value="buchen"');
    pruefe($daten['start'] === $wahl['start'] && $daten['service_id'] === $wahl['service_id'],
        'Das Gastformular übernimmt Zeit und Leistung aus der Liste');
    $daten += ['vorname' => 'Kim', 'nachname' => 'Test', 'email' => 'gast@example.invalid'];
    // Die öffentliche Seite sieht mindestens zwei Sekunden zum Ausfüllen vor.
    sleep(2);
    pruefe(str_contains(buchungsseite($url, $daten), 'Ohne die Einwilligung')
        && Tenant::count('bookings') === $anzahl
        && !Tenant::one('customers', 'email = :e', ['e' => $daten['email']]),
        'Ohne Einwilligung entstehen weder Termin noch Kundenakte');

    $daten['einwilligung'] = '1';
    pruefe(str_contains(buchungsseite($url, $daten), 'Dein Termin steht')
        && Tenant::count('bookings') === $anzahl + 1, 'Der Gast erhält die Bestätigung für genau einen neuen Termin');
    $kunde = Tenant::one('customers', 'email = :e', ['e' => $daten['email']]);
    pruefe($kunde !== null && Tenant::count('consents',
        "customer_id = :k AND typ = 'buchung' AND erteilt = 1", ['k' => $kunde['id']]) === 1,
        'Die Einwilligung gehört zur neuen Kundenakte');
    $termin = Tenant::one('bookings', 'customer_id = :k', ['k' => $kunde['id']]);
    $leistung = Tenant::find('services', (int) $wahl['service_id']);
    pruefe($termin !== null && $leistung !== null && $termin['status'] === 'bestaetigt'
        && $termin['start'] === $wahl['start'] && (int) $termin['trainer_id'] === (int) $daten['trainer_id']
        && (int) $termin['service_id'] === (int) $leistung['id']
        && (int) $termin['preis_cent'] === (int) $leistung['preis_cent'],
        'Zeit, Trainer, Leistung und Preis stimmen mit der Auswahl überein');
    pruefe(str_contains(buchungsseite($url, $daten), 'Diese Zeit ist inzwischen vergeben')
        && Tenant::count('bookings') === $anzahl + 1,
        'Erneutes Absenden desselben Formulars legt keinen zweiten Termin an');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (glob($ordner . '/*') as $datei) {
        unlink($datei);
    }
    rmdir($ordner);
}
echo "\n$bestanden bestanden, 0 fehlgeschlagen.\n";
