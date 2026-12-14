<?php
if (PHP_SAPI !== 'cli' || !defined('GP_ROOT')) exit;
$server = proc_open([PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'), '-d', 'log_errors=1', '-d', 'error_log=' . $ordner . '/fehler.log',
    '-S', "127.0.0.1:$port", '-t', GP_ROOT],
    [1 => ['file', $ordner . '/server.log', 'a'], 2 => ['file', $ordner . '/server.log', 'a']],
    $pipes, GP_ROOT, ['GP_CONFIG' => $ordner . '/config.php', 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50; $i++) {
    usleep(50000);
    if (!proc_get_status($server)['running']) throw new RuntimeException('Server nicht gestartet');
    if (@fsockopen('127.0.0.1', $port)) break;
}
class PilotBrowser
{
    private $curl;
    public int $status;
    public string $html;
    public function __construct()
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 8]);
    }
    public function seite(string $pfad, ?array $daten = null): string
    {
        global $basis;
        curl_setopt($this->curl, CURLOPT_URL, $basis . $pfad);
        if ($daten === null) {
            curl_setopt($this->curl, CURLOPT_HTTPGET, true);
        } else {
            preg_match('/name="_csrf" value="([^"]+)"/', $this->html, $m);
            curl_setopt($this->curl, CURLOPT_POSTFIELDS, http_build_query($daten + ['_csrf' => $m[1] ?? '']));
        }
        $this->html = (string) curl_exec($this->curl);
        $this->status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        if (!$this->status || $this->status >= 500) {
            throw new RuntimeException('Fehler bei ' . explode('?', $pfad)[0] . ' ' . $this->status);
        }
        return $this->html;
    }
    public function anmelden(string $email, string $pw): void
    {
        $this->seite('/login.php');
        $this->seite('/login.php', ['email' => $email, 'passwort' => $pw]);
    }
    public function felder(): array
    {
        preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $this->html, $m);
        return array_combine($m[1], $m[2]);
    }
}
