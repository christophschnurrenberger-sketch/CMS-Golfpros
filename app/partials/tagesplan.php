<?php
if (!defined('GP_ROOT')) exit;
$tag = $plan['tag'];
$heute = $plan['heute'];
$morgen = date('Y-m-d', strtotime($heute . ' +1 day'));
$datum = $plan['datum'];
$monat = $plan['erster'];
$termin = $plan['naechster'];
$zeit = (int) substr($plan['jetzt'], 11, 2);
$name = explode(' ', Auth::name())[0];
$auswahl = ['datum' => $tag, 'trainer' => $plan['trainer'], 'ort' => $plan['ort']];
$adresse = static fn(array $f) => Util::attr(App::url('/app/?' . http_build_query(array_filter($f + $auswahl))));
$bezeichnung = static fn($d) => match (substr($d, 0, 10)) {
    $heute => 'Heute', $morgen => 'Morgen', default => Util::tagKurz($d) . ', ' . Util::datum($d, false)
};
$anlegen = $plan['buchungen'] && Auth::darf('bookings.write');
$neu = App::url('/app/buchung.php?' . http_build_query(['id' => 'neu'] + array_filter($auswahl)));
$kalender = App::url('/app/kalender.php?' . http_build_query(array_filter($auswahl)));
?>
<header class="tp-willkommen">
  <div>
    <p><?= Util::h(Util::datumLang($heute)) ?></p>
    <h1><?= $zeit < 11 ? 'Guten Morgen' : ($zeit < 18 ? 'Hallo' : 'Guten Abend') ?>, <?= Util::h($name) ?></h1>
  </div>
  <div class="tp-aktionen">
    <?php if (Events::finanzen()): ?>
      <a class="btn tp-zahlen" href="<?= $adresse(['ansicht' => 'zahlen']) ?>"><?= Icon::svg('analytics', 17) ?> Geschäftszahlen</a>
    <?php endif; ?>
    <?php if ($anlegen): ?>
      <a class="btn btn--primaer" href="<?= Util::attr($neu) ?>"><?= Icon::svg('plus', 18) ?> Termin anlegen</a>
    <?php endif; ?>
  </div>
</header>
<?php require __DIR__ . '/offene-betreiberrechnung.php'; ?>
<div class="tp-spalten">
  <div class="tp-spalte">
    <section class="tp-fairway" aria-label="Nächster Termin">
      <?php if ($termin): ?>
        <div class="tp-eyebrow"><i></i><?= $termin['laufend'] ? 'Läuft gerade' : ($tag < $heute ? 'Erster Termin' : 'Als Nächstes') ?>
          <span>·</span> <?= Util::h($bezeichnung($termin['start'])) ?></div>
        <h2><?= Util::h($termin['kunde'] ?: $termin['titel']) ?></h2>
        <?php if ($termin['kunde']): ?><p><?= Util::h($termin['titel']) ?></p><?php endif; ?>
        <div class="tp-daten">
          <span><?= Icon::svg('clock', 16) ?><?= Util::uhrzeit($termin['start']) ?> – <?= Util::uhrzeit($termin['ende']) ?> Uhr</span>
          <?php if ($termin['ort']): ?><span><?= Icon::svg('pin', 16) ?><?= Util::h($termin['ort']) ?></span><?php endif; ?>
        </div>
        <div class="tp-aktionen">
          <a class="tp-start" href="<?= Util::attr($termin['url']) ?>"><?= $termin['event'] ? 'Teilnehmer öffnen' : 'Termin öffnen' ?><?= Icon::svg('arrow-right', 17) ?></a>
          <?php if ($termin['kunde']): ?>
            <a class="tp-akte" href="<?= Util::attr(App::url('/app/kunde.php?id=' . (int) $termin['customer_id'])) ?>">Kundenakte</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="tp-eyebrow"><i></i><?= Util::h($bezeichnung($tag)) ?></div>
        <h2>Keine Termine geplant</h2>
        <p>Hier siehst du deinen nächsten Termin.</p>
        <?php if ($anlegen): ?><a class="tp-start" href="<?= Util::attr($neu) ?>">Termin anlegen <?= Icon::svg('plus', 17) ?></a><?php endif; ?>
      <?php endif; ?>
    </section>
    <section class="tp-panel" id="tagesplan">
      <div class="tp-panelkopf">
        <h2>Tagesplan</h2>
        <div class="tp-blatt">
          <a href="<?= $adresse(['datum' => $datum->modify('-1 day')->format('Y-m-d')]) ?>" aria-label="Tag zurück"><?= Icon::svg('chevron-left', 18) ?></a>
          <a href="<?= $adresse(['datum' => $heute]) ?>" aria-label="Heute anzeigen">Heute</a>
          <a href="<?= $adresse(['datum' => $datum->modify('+1 day')->format('Y-m-d')]) ?>" aria-label="Tag vor"><?= Icon::svg('chevron-right', 18) ?></a>
        </div>
      </div>
      <form class="tp-filter" method="get" action="<?= Util::attr(App::url('/app/')) ?>">
        <label><?= Icon::svg('calendar', 16) ?><input aria-label="Tag wählen" type="date" name="datum" value="<?= $tag ?>" data-auto-absenden></label>
        <?php foreach (['trainer' => [$plan['team'], 'Alle Trainer', 'user'], 'ort' => [$plan['orte'], 'Alle Standorte', 'pin']] as $feld => [$liste,$text,$icon]):
            if (!$liste || ($feld === 'trainer' && Auth::rolle() === 'trainer')) continue; ?>
          <label><?= Icon::svg($icon, 16) ?><select name="<?= $feld ?>" aria-label="<?= $text ?>" data-auto-absenden>
            <option value="0"><?= $text ?></option>
            <?php foreach ($liste as $nr => $wert): ?>
              <option value="<?= (int) $nr ?>"<?= $plan[$feld] === (int) $nr ? ' selected' : '' ?>><?= Util::h($wert) ?></option>
            <?php endforeach; ?>
          </select></label>
        <?php endforeach; ?>
        <noscript><button class="btn">Anzeigen</button></noscript>
      </form>
      <?php if (!$plan['termine']): ?>
        <p class="tp-leer"><?= Util::h($bezeichnung($tag)) ?> · Keine Termine<?= $plan['danach'] ? '. Die nächsten im Überblick' : ' für diese Auswahl.' ?></p>
      <?php endif; ?>
      <?php foreach ($plan['termine'] ?: $plan['danach'] as $eintrag):
          $event = $eintrag['event'];
          $status = $event ? 'Kurs' : Bookings::statusName($eintrag['status']);
          $andererTag = substr($eintrag['start'], 0, 10) !== $tag;
          $ziel = Util::attr($eintrag['url']); ?>
        <article class="tp-termin">
          <div class="tp-zeit">
            <b><?= Util::uhrzeit($eintrag['start']) ?></b>
            <span><?= $andererTag ? Util::h($bezeichnung($eintrag['start'])) : Util::uhrzeit($eintrag['ende']) ?></span>
          </div>
          <span class="tp-initialen" aria-hidden="true"><?= $event ? Icon::svg('flag', 19) : Util::h(Util::initialen($eintrag['kunde'] ?: $eintrag['titel'])) ?></span>
          <div class="tp-person">
            <a href="<?= $eintrag['kunde'] ? Util::attr(App::url('/app/kunde.php?id=' . (int) $eintrag['customer_id'])) : $ziel ?>"><?= Util::h($eintrag['kunde'] ?: $eintrag['titel']) ?></a>
            <p><?= Util::h(implode(' · ', array_filter([$eintrag['kunde'] ? $eintrag['titel'] : '', $eintrag['pro'], $eintrag['ort']]))) ?></p>
          </div>
          <span class="tp-status <?= $event ? 'tp-kurs' : ($eintrag['status'] === 'angefragt' ? 'tp-anfrage' : '') ?>"><?= Util::h($status) ?></span>
          <a href="<?= $ziel ?>" class="tp-weiter" aria-label="<?= $event ? 'Teilnehmer' : 'Termin' ?> öffnen um <?= Util::uhrzeit($eintrag['start']) ?> Uhr"><?= Icon::svg('chevron-right',18) ?></a>
        </article>
      <?php endforeach; ?>
      <?php if (Auth::darf('modul.calendar')): ?>
        <a class="tp-ganze" href="<?= Util::attr($kalender) ?>">Kalender öffnen <?= Icon::svg('arrow-right', 16) ?></a>
      <?php endif; ?>
    </section>
  </div>
  <aside class="tp-spalte">
    <section class="tp-panel tp-kalender" aria-label="Monatskalender">
      <header class="tp-panelkopf">
        <h2><?= Util::monatName((int) $monat->format('n')) ?> <?= $monat->format('Y') ?></h2>
        <div class="tp-blatt">
          <?php foreach (['-1' => ['Voriger Monat','left'], '+1' => ['Nächster Monat','right']] as $delta => [$text,$pfeil]): ?>
            <a href="<?= $adresse(['monat' => $monat->modify($delta . ' month')->format('Y-m')]) ?>" aria-label="<?= $text ?>"><?= Icon::svg('chevron-' . $pfeil, 18) ?></a>
          <?php endforeach; ?>
        </div>
      </header>
      <div class="tp-monat">
        <?php foreach (['Mo','Di','Mi','Do','Fr','Sa','So'] as $wt): ?><span><?= $wt ?></span><?php endforeach; ?>
        <?php for ($i = 0; $i < 42; $i++):
            $feld = $plan['beginn']->modify("+$i days");
            if ($i >= 28 && $i % 7 === 0 && $feld->format('m') !== $monat->format('m')) break;
            $d = $feld->format('Y-m-d');
            $zahl = $plan['tage'][$d] ?? 0; ?>
          <a href="<?= $adresse(['datum' => $d]) ?>" aria-label="<?= Util::h(Util::datumLang($d)) ?> · <?= $zahl ?> Termine"
            <?= $d === $tag ? 'aria-current="date"' : '' ?>
            class="<?= $d === $heute ? 'ist-heute ' : '' ?><?= $feld->format('m') !== $monat->format('m') ? 'ist-aussen ' : '' ?><?= $zahl ? 'hat-termin' : '' ?>"><?= $feld->format('j') ?></a>
        <?php endfor; ?>
      </div>
    </section>
    <section class="tp-panel tp-aufgaben" id="aufgaben">
      <header class="tp-panelkopf">
        <h2>Offene Aufgaben</h2>
        <button class="tp-weiter" data-modal-auf="neue-aufgabe" aria-label="Aufgabe anlegen"><?= Icon::svg('plus', 19) ?></button>
      </header>
      <?php foreach ($plan['hinweise'] as [$symbol,$text,$link]): ?>
        <a class="tp-hinweis" href="<?= Util::attr(App::url($link)) ?>"><span><?= Icon::svg($symbol, 17) ?></span>
          <?= Util::h($text) ?><?= Icon::svg('chevron-right', 16) ?></a>
      <?php endforeach; ?>
      <?php if (!$plan['hinweise'] && !$plan['aufgaben']): ?><p class="tp-leer">Alles erledigt.</p><?php endif; ?>
      <?php foreach ($plan['aufgaben'] as $a): ?>
        <form class="tp-aufgabe" method="post" action="<?= Util::attr(App::url('/app/aufgaben.php')) ?>">
          <?= Auth::csrfFeld() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
          <button name="aktion" value="erledigt" aria-label="<?= Util::attr($a['titel']) ?> erledigen"><?= Icon::svg('check', 15) ?></button>
          <span><?= Util::h($a['titel']) ?><?php if ($a['faellig']): ?><small><?= Util::h($bezeichnung($a['faellig'])) ?></small><?php endif; ?></span>
        </form>
      <?php endforeach; ?>
    </section>
    <?php if (Events::finanzen()): ?>
      <a class="btn tp-zahlen-mobil" href="<?= $adresse(['ansicht' => 'zahlen']) ?>"><?= Icon::svg('analytics', 17) ?> Geschäftszahlen</a>
    <?php endif; ?>
  </aside>
</div>
<dialog class="modal modal--schmal" id="neue-aufgabe">
  <form method="post" action="<?= Util::attr(App::url('/app/aufgaben.php')) ?>">
    <?= Auth::csrfFeld() ?><input type="hidden" name="aktion" value="neu">
    <div class="modal__kopf"><h2>Neue Aufgabe</h2>
      <button type="button" class="rundknopf" data-modal-zu aria-label="Schließen"><?= Icon::svg('x', 18) ?></button>
    </div>
    <div class="modal__koerper">
      <label class="feld">Aufgabe<input class="eingabe" name="titel" required maxlength="220"></label>
      <label class="feld">Fällig am<input class="eingabe" type="date" name="faellig" value="<?= $tag ?>"></label>
    </div>
    <div class="modal__fuss"><button class="btn btn--primaer">Aufgabe anlegen</button></div>
  </form>
</dialog>
