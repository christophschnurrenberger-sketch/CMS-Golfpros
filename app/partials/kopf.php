<?php
/**
 * Der Rahmen jeder Seite der Anwendung.
 *
 * Vor dem Einbinden kann die Seite setzen:
 *   $titel        Überschrift und Browsertitel
 *   $unter        Zeile unter der Überschrift
 *   $aktionen     HTML für die Knöpfe rechts oben
 *   $brotkrumen   [['Kunden', '/app/kunden.php'], ['Thomas Berger', null]]
 *   $inhaltKlasse zusätzliche Klasse für den Inhaltsbereich
 *   $ohneKopf     true blendet den Seitenkopf aus (z. B. Baukasten)
 *   $vollbild     true blendet auch Seitenleiste und Kopfzeile aus (Baukasten)
 *
 * Alle eigenen Variablen hier beginnen mit $k und einem Großbuchstaben
 * ($kMarke, $kBenutzer). Diese Datei läuft im Gültigkeitsbereich der
 * Seite: Hieß die Schleife über das Menü `$eintraege`, überschrieb sie die
 * gleichnamige Liste der Seite – das Änderungsprotokoll zeigte deshalb die
 * Menüpunkte statt der Einträge. Und `$kunde` für die Markenfarbe fing
 * zwar mit k an, ersetzte auf der Kundenakte aber den Kunden durch einen
 * Farbwert – die Seite brach nach der Kopfzeile ab.
 */
if (!defined('GP_ROOT')) {
    exit;
}

$kBenutzer  = Auth::benutzer();
$kBranding  = Tenant::branding();
$bereich    = $bereich ?? App::bereich();
$titel      = $titel ?? Module::name($bereich);
$unter      = $unter ?? '';
$aktionen   = $aktionen ?? '';
$brotkrumen = $brotkrumen ?? [];
$kUngelesen = Notify::ungelesen(Auth::id());
$kLogo      = (string) (Tenant::workspace()['logo'] ?? '');
?>
<!DOCTYPE html>
<html lang="de" data-theme="hell">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= Support::vermerkt() ? '[Support] ' : '' ?><?= Util::h($titel) ?> · <?= Util::h(Tenant::name()) ?></title>
<?php /* Schrift vom eigenen Server: keine Verbindung zu Google beim Anmelden. */ ?>
<link rel="stylesheet" href="<?= Util::attr(App::asset('assets/css/schriften.css')) ?>">
<link rel="stylesheet" href="<?= Util::attr(App::asset('assets/css/app.css')) ?>">
<link rel="stylesheet" href="<?= Util::attr(App::asset('assets/css/teepilot.css')) ?>">
<link rel="icon" href="<?= Util::attr(Marke::favicon()) ?>">
<script>
/* Thema vor dem ersten Anstrich setzen – sonst blitzt Weiß auf. */
(function(){try{var t=localStorage.getItem('gp-thema')||'system';
var d=t==='dunkel'||(t==='system'&&matchMedia('(prefers-color-scheme: dark)').matches);
document.documentElement.setAttribute('data-theme',d?'dunkel':'hell');}catch(e){}})();
</script>
<?php
/*
 * Die Farbe des Golfpros – aber nicht mehr für die ganze Anwendung.
 *
 * Bis hierher wurde `--marke` an dieser Stelle mit `branding['primaer']`
 * überschrieben. Damit war die Software bei jedem Kunden anders eingefärbt
 * und hatte selbst kein Gesicht. Jetzt trägt die Anwendung Pine und
 * Fairway aus app.css; die Farbe des Pros steht als `--kunde` bereit und
 * gilt nur dort, wo tatsächlich seine Marke gemeint ist: in der Vorschau
 * seiner Website und in den Feldern, die sie einstellen.
 *
 * Die Vorschau im Baukasten holt sich ihre Werte ohnehin aus
 * `Website::stilVariablen()`, als Inline-Stil auf `.seite`. Sie bleibt
 * davon unberührt.
 */
$kMarke  = Util::attr((string) $kBranding['primaer']);
$kAkzent = Util::attr((string) $kBranding['akzent']);
?>
<style>
:root{
  --kunde: <?= $kMarke ?>;
  --kunde-hell: color-mix(in srgb, <?= $kMarke ?> 10%, #fff);
  --kunde-rand: color-mix(in srgb, <?= $kMarke ?> 28%, #fff);
  --kunde-akzent: <?= $kAkzent ?>;
}
[data-theme="dunkel"]{
  --kunde-hell: color-mix(in srgb, <?= $kMarke ?> 22%, #0e1a15);
  --kunde-rand: color-mix(in srgb, <?= $kMarke ?> 42%, #0e1a15);
}
</style>
</head>
<body>
<div class="verdunkler" data-menue-zu></div>
<?php /* Vollbild: Der Baukasten braucht die ganze Breite und bringt seine
   eigene Kopfleiste mit. Seitenleiste und Kopfzeile treten zurück. */ ?>
<div class="app<?= !empty($vollbild) ? ' app--vollbild' : '' ?>">

<aside class="seitenleiste">
  <div class="marke">
    <a class="tp-logo" href="<?= Util::attr(App::url('/app/')) ?>"><?= Marke::zeichen(34) ?> TeePilot <small>PRO</small></a>
    <button class="rundknopf nur-mobil" data-menue-zu aria-label="Menü schließen"><?= Icon::svg('x', 18) ?></button>
  </div>

  <nav class="navi" aria-label="Hauptmenü">
    <?php
    $kZaehler = [
        'leads'    => Tenant::count('leads', "stufe NOT IN ('kunde','verloren')"),
        'invoices' => Tenant::count('invoices', "status IN ('offen','ueberfaellig')"),
        /* Offene Rechnungen von TeePilot – nur, wer sie auch sehen darf. */
        'account'  => Auth::darf('settings.allgemein') ? Betreiberrechnungen::anzahlOffenFuerInstanz(Tenant::id()) : 0,
    ];
    $kOptionen = [];
    foreach (Module::menue() as $kListe) {
        foreach ($kListe as $kEintrag) $kOptionen[$kEintrag['key']] = $kEintrag;
    }
    $kRubriken = [
        '' => ['dashboard','calendar','bookings','customers','leads'],
        'Training' => ['events','training','courses','video','packages','travel'],
        'Geschäft' => ['analytics','invoices','payments','products'],
        'Website & Marketing' => ['website','content','marketing','newsletter','automations','community','ai'],
        'Verwaltung' => ['settings','account'],
    ];
    $kExtra = array_diff(array_keys($kOptionen), ...array_values($kRubriken));
    if ($kExtra) $kRubriken['Weitere'] = $kExtra;
    foreach ($kRubriken as $kGruppenName => $kKeys):
        $kEintraege = [];
        foreach ($kKeys as $kKey) if (isset($kOptionen[$kKey])) $kEintraege[] = $kOptionen[$kKey];
        if (!$kEintraege) continue;
    ?>
      <div class="navi__gruppe">
        <?php if ($kGruppenName !== ''): ?>
          <div class="navi__titel"><?= Util::h($kGruppenName) ?></div>
        <?php endif; ?>
        <?php foreach ($kEintraege as $kE):
            $kZiel = [
                'dashboard' => '/app/', 'customers' => '/app/kunden.php', 'leads' => '/app/leads.php',
                'calendar' => '/app/kalender.php', 'bookings' => '/app/buchungen.php',
                'packages' => '/app/pakete.php',
                'training' => '/app/training.php', 'video' => '/app/videos.php', 'courses' => '/app/kurse.php',
                'products' => '/app/produkte.php', 'payments' => '/app/zahlungen.php',
                'invoices' => '/app/rechnungen.php', 'website' => '/app/website.php',
                'content' => '/app/inhalte.php', 'events' => '/app/events.php',
                'travel' => '/app/reisen.php',
                'marketing' => '/app/marketing.php', 'newsletter' => '/app/newsletter.php',
                'automations' => '/app/automationen.php', 'community' => '/app/community.php',
                'analytics' => '/app/auswertung.php', 'ai' => '/app/ki.php',
                'settings' => '/app/einstellungen.php', 'account' => '/app/konto.php',
            ][$kE['key']] ?? '/app/';
            $kZahl = $kZaehler[$kE['key']] ?? 0;
        ?>
          <a class="navi__link<?= $bereich === $kE['key'] ? ' ist-aktiv' : '' ?>" href="<?= Util::attr(App::url($kZiel)) ?>">
            <?= Icon::svg((string) $kE['icon'], 17) ?>
            <span><?= $kE['key'] === 'dashboard' ? 'Mein Tag' : Util::h((string) $kE['name']) ?></span>
            <?php if ($kZahl > 0): ?><span class="navi__zahl"><?= $kZahl ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>

  <div class="seitenleiste__fuss">
    <div class="aufklapp" style="display:block">
      <button class="profil" data-aufklapp aria-haspopup="true">
        <?php /*
         * Hier ohne die Zufallsfarbe aus `Util::avatarFarbe()`. Die ist
         * dafür da, in Listen viele Personen auseinanderzuhalten – in der
         * Leiste steht nur eine, und ein blauer Kreis auf Pine sieht aus
         * wie ein Versehen. Die Farbe kommt aus dem Stilblatt.
         */ ?>
        <span class="avatar avatar--klein">
          <?= Util::h(Util::initialen(Auth::name())) ?>
        </span>
        <span class="profil__text">
          <span class="profil__name"><?= Util::h(Auth::name()) ?></span>
          <span class="profil__rolle"><?= Util::h(Auth::rollenName()) ?></span>
        </span>
        <?= Icon::svg('chevron-up', 15) ?>
      </button>
      <div class="aufklapp__menue aufklapp__menue--links aufklapp__menue--oben" style="min-width:230px">
        <div class="aufklapp__titel"><?= Util::h((string) ($kBenutzer['email'] ?? '')) ?></div>
        <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/profil.php')) ?>">
          <?= Icon::svg('user', 16) ?> Mein Profil</a>
        <?php if (Auth::darf('settings.allgemein')): ?>
        <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/einstellungen.php')) ?>">
          <?= Icon::svg('settings', 16) ?> Einstellungen</a>
        <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/konto.php')) ?>">
          <?= Icon::svg('euro', 16) ?> Konto &amp; Abrechnung</a>
        <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/tarif.php')) ?>">
          <?= Icon::svg('layers', 16) ?> Tarif &amp; Module</a>
        <?php endif; ?>
        <div class="aufklapp__trenner"></div>
        <div class="aufklapp__titel">Darstellung</div>
        <div style="display:flex;gap:2px;padding:0 5px 5px">
          <button class="segment__teil" data-thema-wert="hell" style="flex:1"><?= Icon::svg('sun', 15) ?> Hell</button>
          <button class="segment__teil" data-thema-wert="dunkel" style="flex:1"><?= Icon::svg('moon', 15) ?> Dunkel</button>
          <button class="segment__teil" data-thema-wert="system" style="flex:1">Auto</button>
        </div>
        <div class="aufklapp__trenner"></div>
        <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/vorschau.php')) ?>" target="_blank" rel="noopener">
          <?= Icon::svg('external', 16) ?> Website ansehen</a>
        <a class="aufklapp__eintrag aufklapp__eintrag--gefahr" href="<?= Util::attr(App::url('/abmelden.php')) ?>">
          <?= Icon::svg('logout', 16) ?> Abmelden</a>
      </div>
    </div>
  </div>
</aside>

<div class="haupt">
  <?php
  /*
   * Support Mode: auf jeder Seite, oben, nicht wegklickbar. Wer hier
   * arbeitet, ist nicht der Inhaber – und soll das in keinem Moment
   * vergessen, auch nicht nach einer Stunde in den Einstellungen.
   */
  $kSupport = Support::daten();
  if ($kSupport !== null): ?>
    <div class="support-leiste" role="status">
      <span class="support-leiste__marke">Support Mode</span>
      <span class="support-leiste__text">Du greifst gerade als TeePilot Master Admin auf diese Instanz zu.
        <b><?= Util::h(Tenant::name()) ?></b> · angemeldet als <?= Util::h((string) ($kBenutzer['name'] ?? '')) ?>
        · noch <?= Support::restMinuten() ?> Min.</span>
      <form method="post" action="<?= Util::attr(App::url('/master/support.php')) ?>">
        <?= Auth::csrfFeld() ?><input type="hidden" name="aktion" value="ende">
        <button class="btn btn--klein btn--primaer" type="submit">Support Mode beenden</button>
      </form>
    </div>
  <?php endif; ?>
  <header class="kopf">
    <button class="rundknopf mobil-knopf" data-menue-auf aria-label="Menü öffnen"><?= Icon::svg('menu', 19) ?></button>

    <div class="tp-schule">
      <?php if ($kLogo !== '' && is_file(GP_ROOT . '/' . ltrim($kLogo, '/'))): ?>
        <img src="<?= Util::attr(App::url($kLogo)) ?>" alt="">
      <?php else: ?><?= Icon::svg('building', 18) ?><?php endif; ?>
      <span><?= Util::h(Tenant::name()) ?></span>
    </div>
    <button class="suchknopf" data-palette aria-label="Suche öffnen">
      <?= Icon::svg('search', 16) ?>
      <span>Suchen …</span>
      <span class="suchknopf__taste"><kbd>⌘</kbd><kbd>K</kbd></span>
    </button>

    <div class="kopf__rechts">
      <div class="aufklapp">
        <button class="btn btn--primaer btn--klein" data-aufklapp aria-label="Neu anlegen">
          <?= Icon::svg('plus', 15) ?> <span class="nicht-mobil">Neu</span>
        </button>
        <div class="aufklapp__menue">
          <div class="aufklapp__titel">Schnell anlegen</div>
          <?php
          $kSchnell = [
              ['Kunde', '/app/kunde.php?id=neu', 'user-plus', 'customers.write'],
              ['Termin', '/app/buchung.php?id=neu', 'calendar', 'bookings.write'],
              ['Rechnung', '/app/rechnung.php?id=neu', 'invoices', 'invoices.write'],
              ['Lead', '/app/lead.php?id=neu', 'leads', 'leads.write'],
              ['Trainingsplan', '/app/trainingsplan.php?id=neu', 'training', 'training.write'],
              ['Seite', '/app/seite.php?id=neu', 'website', 'website.write'],
          ];
          foreach ($kSchnell as [$kName, $kUrl, $kIcon, $kRecht]):
              if (!Auth::darf($kRecht)) { continue; } ?>
            <a class="aufklapp__eintrag" href="<?= Util::attr(App::url($kUrl)) ?>"><?= Icon::svg($kIcon, 16) ?> <?= Util::h($kName) ?></a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="aufklapp">
        <button class="rundknopf" data-aufklapp aria-label="Benachrichtigungen">
          <?= Icon::svg('bell', 18) ?>
          <?php if ($kUngelesen > 0): ?>
            <span class="rundknopf__punkt"><?= $kUngelesen > 9 ? '9+' : $kUngelesen ?></span>
          <?php endif; ?>
        </button>
        <div class="aufklapp__menue" style="min-width:340px;max-width:min(400px,calc(100vw - 28px))">
          <div class="reihe reihe--zwischen" style="padding:7px 9px 4px">
            <span class="versal gedimmt-2">Benachrichtigungen</span>
            <?php if ($kUngelesen > 0): ?>
              <a class="klein" href="<?= Util::attr(App::url('/app/benachrichtigungen.php?aktion=alle_gelesen')) ?>">Alle gelesen</a>
            <?php endif; ?>
          </div>
          <?php
          $kListe = Notify::fuerBenutzer(Auth::id(), 7);
          if ($kListe === []): ?>
            <div style="padding:var(--r5);text-align:center;color:var(--text-3);font-size:13px">
              Nichts Neues. Hier landen Buchungen, Zahlungen und Empfehlungen.
            </div>
          <?php else:
            foreach ($kListe as $kM): ?>
            <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/benachrichtigungen.php?oeffnen=' . (int) $kM['id'])) ?>"
               style="align-items:flex-start<?= $kM['gelesen'] ? '' : ';background:var(--marke-hell)' ?>">
              <?= Icon::svg(Notify::kategorieIcon((string) $kM['kategorie']), 16) ?>
              <span style="flex:1;min-width:0">
                <span style="display:block;font-weight:550;color:var(--text)"><?= Util::h((string) $kM['titel']) ?></span>
                <?php if ($kM['text']): ?>
                  <span class="klein gedimmt" style="display:block"><?= Util::h(Util::kuerzen((string) $kM['text'], 72)) ?></span>
                <?php endif; ?>
                <span class="winzig gedimmt-2"><?= Util::h(Util::relativ((string) $kM['erstellt'])) ?></span>
              </span>
            </a>
            <?php endforeach;
          endif; ?>
          <div class="aufklapp__trenner"></div>
          <a class="aufklapp__eintrag" href="<?= Util::attr(App::url('/app/benachrichtigungen.php')) ?>">
            <?= Icon::svg('inbox', 16) ?> Alle ansehen</a>
        </div>
      </div>

      <button class="rundknopf tipp" data-thema-um data-tipp="Hell / Dunkel" aria-label="Darstellung wechseln">
        <?= Icon::svg('sun', 18) ?>
      </button>

      <?php if (Auth::darf('ai.use') && Tenant::modul('ai')): ?>
        <a class="rundknopf tipp" href="<?= Util::attr(App::url('/app/ki.php')) ?>" data-tipp="KI-Assistent" aria-label="KI-Assistent">
          <?= Icon::svg('ai', 18) ?>
        </a>
      <?php endif; ?>
    </div>
  </header>

  <?php if (empty($vollbild)): ?>
    <nav class="tp-mobil" aria-label="Schnellzugriff">
      <?php foreach (['dashboard' => ['Mein Tag','dashboard',''], 'calendar' => ['Kalender','calendar','kalender.php'],
                       'customers' => ['Kunden','customers','kunden.php'], 'events' => ['Events','events','events.php']] as $kKey => [$kName,$kIcon,$kPfad]):
          if (!isset($kOptionen[$kKey])) continue; ?>
        <a href="<?= Util::attr(App::url('/app/' . $kPfad)) ?>"<?= $bereich === $kKey ? ' aria-current="page"' : '' ?>><?= Icon::svg($kIcon, 19) ?><?= $kName ?></a>
      <?php endforeach; ?>
      <button data-menue-auf><?= Icon::svg('menu', 19) ?>Mehr</button>
    </nav>
  <?php endif; ?>
  <main class="inhalt <?= Util::attr($inhaltKlasse ?? '') ?>">
    <?php $kMeldungen = App::meldungen(); if ($kMeldungen !== []): ?>
      <div class="meldungen">
        <?php foreach ($kMeldungen as $kM):
          $kIcons = ['erfolg' => 'check', 'fehler' => 'alert', 'warnung' => 'alert', 'info' => 'info']; ?>
          <div class="meldung meldung--<?= Util::attr($kM['typ']) ?>">
            <?= Icon::svg($kIcons[$kM['typ']] ?? 'info', 17) ?>
            <div class="meldung__text"><?= Util::h($kM['text']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (empty($ohneKopf)): ?>
      <?php if ($brotkrumen !== []): ?>
        <nav class="brotkrumen">
          <?php foreach ($brotkrumen as $kI => [$kName, $kUrl]): ?>
            <?php if ($kI > 0): ?><?= Icon::svg('chevron-right', 13) ?><?php endif; ?>
            <?php if ($kUrl): ?>
              <a href="<?= Util::attr(App::url($kUrl)) ?>"><?= Util::h($kName) ?></a>
            <?php else: ?>
              <span><?= Util::h($kName) ?></span>
            <?php endif; ?>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>
      <div class="seitenkopf">
        <div class="seitenkopf__text">
          <h1><?= Util::h($titel) ?></h1>
          <?php if ($unter !== ''): ?><div class="seitenkopf__unter"><?= $unter ?></div><?php endif; ?>
        </div>
        <?php if ($aktionen !== ''): ?>
          <div class="seitenkopf__aktionen"><?= $aktionen ?></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
