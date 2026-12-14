<?php
/**
 * Anmeldung.
 *
 * Eine Seite, die man selten sieht und deshalb gern vernachlässigt – zu
 * Unrecht: Sie ist der erste Eindruck und der einzige Ort, an dem ein
 * Fehler den Zugang ganz verhindert. Deshalb: eine Meldung für beide
 * Fehlerarten (sonst verrät die Maske, welche Adressen es gibt), eine
 * Bremse nach acht Fehlversuchen, und ein Weg zurück über die E-Mail.
 */
require __DIR__ . '/lib/bootstrap.php';

/*
 * Eine Maske für beide: Golfpros landen in ihrer Instanz, Betreiber in
 * der Betreiberzentrale. Wohin, entscheidet die Tabelle, in der die
 * Adresse steht – nicht die Adresse selbst und keine Liste im Code.
 */
if (Auth::angemeldet()) {
    App::weiter('/app/');
}
if (Betreiber::angemeldet()) {
    App::weiter('/master/');
}

$fehler = '';
$email  = App::post('email');
$weiter = App::get('weiter', App::post('weiter'));

if (App::istPost()) {
    Auth::csrfFordern();
    $aktion = App::aktion();

    if ($aktion === 'reset_anfordern') {
        $adresse = strtolower(App::post('email'));
        $text = static fn (string $name, string $token): string => "Hallo " . $name . ",\n\n"
            . "du kannst dein Passwort über den folgenden Link neu setzen. Der Link ist eine Stunde gültig.\n\n"
            . App::absolut('/passwort.php?token=' . $token) . "\n\n"
            . "Wenn du das nicht warst, ignoriere diese Nachricht – dein Passwort bleibt unverändert.";
        /* 'protokoll' => false: Der Link ist ein Schlüssel. Im
           Kommunikationsverlauf der Instanz könnte ihn sonst jeder aus dem
           Team lesen – und damit das Konto des Inhabers übernehmen. */
        $token = Auth::resetAnfordern($adresse);
        if ($token !== null) {
            $benutzer = DB::one('SELECT * FROM users WHERE email = :e', ['e' => $adresse]);
            if ($benutzer) {
                Tenant::setzen((int) $benutzer['workspace_id']);
                Mail::senden((string) $benutzer['email'], 'Passwort zurücksetzen', $text((string) $benutzer['name'], $token),
                    ['knopf_text' => 'Neues Passwort setzen', 'protokoll' => false,
                     'knopf_url' => App::absolut('/passwort.php?token=' . $token)]);
            }
        }
        $token = Betreiber::resetAnfordern($adresse);
        if ($token !== null) {
            $betreiber = DB::one('SELECT name, email FROM betreiber WHERE email = :e', ['e' => $adresse]);
            Mail::senden((string) $betreiber['email'], 'Passwort zurücksetzen', $text((string) $betreiber['name'], $token),
                ['knopf_text' => 'Neues Passwort setzen', 'protokoll' => false,
                 'knopf_url' => App::absolut('/passwort.php?token=' . $token)]);
        }
        // Immer dieselbe Rückmeldung – sonst wird die Maske zur Adressprüfung.
        App::melden('Wenn es ein Konto mit dieser Adresse gibt, ist die E-Mail unterwegs.', 'info');
        App::weiter('/login.php');
    }

    $eigenerPfad = static fn (string $ziel): bool => $ziel !== ''
        && str_starts_with($ziel, '/')
        && !str_starts_with($ziel, '//')
        && !str_starts_with($ziel, '/\\')
        && !preg_match('/[\r\n]/', $ziel);

    $betreiber = Betreiber::anmelden($email, App::postRoh('passwort'));
    if ($betreiber === true) {
        if ($eigenerPfad($weiter) && str_contains($weiter, '/master/')) {
            header('Location: ' . $weiter);
            exit;
        }
        App::weiter('/master/');
    }
    [$ok, $meldung] = $betreiber === false
        ? [false, Auth::versuchGesperrt(strtolower(trim($email)))
            ? 'Zu viele Versuche. Bitte in 15 Minuten erneut probieren.'
            : 'E-Mail-Adresse oder Passwort stimmt nicht.']
        : Auth::anmelden($email, App::postRoh('passwort'));
    if ($ok) {
        /*
         * Wohin nach der Anmeldung?
         *
         * Ohne Ziel auf die Startseite der Anwendung – über App::url().
         * Vorher stand hier ein nacktes „/app/". In einer Anlage im
         * Unterordner schickte das auf example.de/app/ statt auf
         * example.de/procms/app/: Anmeldung erfolgreich, Seite nicht
         * gefunden. Wer sich anmeldet, landete im Nichts.
         *
         * Mit Ziel: `weiter` kommt aus Auth::fordern() und ist dort die
         * vollständige angefragte Adresse samt Installationspfad. Sie
         * wird unverändert übernommen und NICHT noch einmal durch
         * App::url() geschickt – das hänge die Basis ein zweites Mal
         * davor.
         *
         * Erlaubt ist nur ein Pfad dieser Anlage: genau ein Schrägstrich
         * am Anfang. „//fremd.de" liest der Browser als fremden Host,
         * „/\fremd.de" ebenso, weil er den umgekehrten Schrägstrich
         * geraderückt. Ungeprüft wäre die Anmeldemaske ein Sprungbrett
         * fürs Phishing: echte Seite, echtes Passwort, fremdes Ziel.
         */
        /* Ein Golfpro wird nie in die Betreiberzentrale weitergeleitet –
           dort erwartete ihn ohnehin nur die Seite „Keine Berechtigung". */
        $eigen = $eigenerPfad($weiter) && !str_contains($weiter, '/master/');
        if ($eigen) {
            header('Location: ' . $weiter);
            exit;
        }
        App::weiter('/app/');
    }
    $fehler = $meldung;
}

$demoBenutzer = null;
try {
    $demoBenutzer = DB::one("SELECT u.id, u.name, u.email FROM users u
                             JOIN workspaces w ON w.id = u.workspace_id
                             WHERE w.demo = 1 AND u.rolle = 'owner' LIMIT 1");
} catch (Throwable $e) {
    $demoBenutzer = null;
}
$meldungen = App::meldungen();
?>
<!DOCTYPE html>
<html lang="de" data-theme="hell">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Anmelden · TeePilot</title>
<?php /* Schrift vom eigenen Server: keine Verbindung zu Google beim Anmelden. */ ?>
<link rel="stylesheet" href="<?= Util::attr(App::asset('assets/css/schriften.css')) ?>">
<link rel="stylesheet" href="<?= Util::attr(App::asset('assets/css/app.css')) ?>">
<script>(function(){try{var t=localStorage.getItem('gp-thema')||'system';
var d=t==='dunkel'||(t==='system'&&matchMedia('(prefers-color-scheme: dark)').matches);
document.documentElement.setAttribute('data-theme',d?'dunkel':'hell');}catch(e){}})();</script>
<style>
.anmeldung { min-height:100dvh; display:grid; grid-template-columns: minmax(410px,46%) 1fr; }
.anmeldung__form { display:grid; place-items:center; padding:clamp(22px,6vw,80px); }
.anmeldung__karte { width:100%; max-width:384px; }
.anmeldung__karte :is(.eingabe,.btn) { border-radius:11px; min-height:46px; }
.anmeldung__karte h1 { font-size:clamp(30px,3vw,40px); letter-spacing:-.04em; }
.anmeldung__marke { display:flex; align-items:center; gap:9px; margin-bottom:clamp(40px,7vh,84px); font-size:25px; letter-spacing:-1px; }
.anmeldung__marke svg { color:var(--marke); }
.anmeldung__marke span { color:var(--marke); font:500 11px var(--mono); letter-spacing:1px; border:1px solid currentColor; padding:2px 6px; border-radius:5px; }
.anmeldung__buehne { display:flex; flex-direction:column; justify-content:space-between; margin:18px 18px 18px 0;
  background:#0b3028; border-radius:24px; color:white; overflow:hidden; }
.anmeldung__buehne>div { padding:clamp(36px,5vw,90px); }
.anmeldung__buehne small { font:500 12px var(--mono); color:#d5ee8c; letter-spacing:.12em; }
.anmeldung__buehne p { font-size:clamp(42px,4.4vw,86px); font-weight:650; line-height:1.04; letter-spacing:-.05em; margin:5vh 0 0; }
.anmeldung__buehne strong { color:var(--signal); }
.anmeldung__buehne img { width:100%; height:45vh; min-height:300px; object-fit:cover; object-position:right; }
@media (max-width: 900px) {
  .anmeldung { grid-template-columns:1fr; grid-template-rows:minmax(108px,21dvh) 1fr; }
  .anmeldung__form { align-items:start; padding-top:34px; }
  .anmeldung__marke { margin-bottom:30px; }
  .anmeldung__buehne { grid-row:1; margin:0; border-radius:0; }
  .anmeldung__buehne>div { display:none; }
  .anmeldung__buehne img { height:100%; min-height:0; }
}
</style>
</head>
<body>
<div class="anmeldung">
  <div class="anmeldung__form">
    <div class="anmeldung__karte">
      <div class="anmeldung__marke"><?= Marke::zeichen(31) ?><b><?= Marke::NAME ?></b><span>PRO</span></div>
      <h1 style="margin-bottom:6px">Anmelden</h1>
      <p class="gedimmt mb-5">Weiter zu deinem Arbeitsbereich.</p>

      <?php foreach ($meldungen as $m): ?>
        <div class="hinweis hinweis--<?= ['info' => 'still', 'fehler' => 'gefahr', 'warnung' => 'warnung'][$m['typ']] ?? 'erfolg' ?> mb-4">
          <?= Icon::svg('info', 17) ?><div class="hinweis__text"><?= Util::h($m['text']) ?></div>
        </div>
      <?php endforeach; ?>

      <?php if ($fehler !== ''): ?>
        <div class="hinweis hinweis--gefahr mb-4">
          <?= Icon::svg('alert', 17) ?><div class="hinweis__text"><?= Util::h($fehler) ?></div>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= Util::attr(App::url('/login.php')) ?>">
        <?= Auth::csrfFeld() ?>
        <input type="hidden" name="weiter" value="<?= Util::attr($weiter) ?>">
        <div class="feld">
          <label class="feld__label" for="email">E-Mail-Adresse</label>
          <input class="eingabe" id="email" type="email" name="email" required autofocus
                 autocomplete="username" value="<?= Util::attr($email) ?>">
        </div>
        <div class="feld">
          <label class="feld__label" for="passwort">Passwort</label>
          <input class="eingabe" id="passwort" type="password" name="passwort" required
                 autocomplete="current-password">
        </div>
        <button class="btn btn--primaer btn--gross btn--voll" type="submit">Anmelden</button>
      </form>

      <div class="trenner-text">oder</div>

      <?php if ($demoBenutzer): ?>
        <form method="post" action="<?= Util::attr(App::url('/demo.php')) ?>">
          <?= Auth::csrfFeld() ?>
          <button class="btn btn--voll" type="submit">
            <?= Icon::svg('play', 15) ?> Demo ansehen
          </button>
          <p class="klein gedimmt mitte mt-2" style="margin-bottom:0">
            Erkunde die Akademie mit Beispieldaten ohne Anmeldung.
          </p>
        </form>
      <?php else: ?>
        <p class="klein gedimmt mitte">Noch kein Zugang? Der Inhaber legt dich unter
          <span class="halbfett">Einstellungen → Team</span> an.</p>
      <?php endif; ?>

      <details class="mt-5">
        <summary class="klein gedimmt" style="cursor:pointer">Passwort vergessen?</summary>
        <form method="post" action="<?= Util::attr(App::url('/login.php')) ?>" class="mt-3">
          <?= Auth::csrfFeld() ?>
          <input type="hidden" name="aktion" value="reset_anfordern">
          <div class="feld">
            <input class="eingabe" type="email" name="email" required placeholder="deine@adresse.de"
                   aria-label="E-Mail-Adresse für das Zurücksetzen">
          </div>
          <button class="btn btn--voll" type="submit">Link zum Zurücksetzen schicken</button>
        </form>
      </details>
    </div>
  </div>

  <div class="anmeldung__buehne">
    <div><small>TEEPILOT &nbsp; / &nbsp; 2.0</small>
      <p>Dein Tag auf<br>dem Platz.<br><strong>Alles im Blick.</strong></p>
    </div>
    <img src="<?= Util::attr(App::asset('assets/golf/morgen.svg')) ?>" alt="">
  </div>
</div>
<script src="<?= Util::attr(App::asset('assets/js/app.js')) ?>"></script>
</body>
</html>
