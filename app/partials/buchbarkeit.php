<?php
if (!defined('GP_ROOT')) exit;
// Ausschließlich das erste aktive Online-Angebot mit dem Raster der öffentlichen Seite prüfen.
$dienst = Tenant::one('services','aktiv=1 AND online_buchbar=1', [], 'position,name,id');
$zeit = null;
if ($dienst && Tenant::count('availability','aktiv=1')) {
    $datum = Events::ortszeit(substr(Events::jetzt(),0,10) . ' 12:00:00');
    $raster = (int) $dienst['dauer_min'] >= 60 ? 30 : 15;
    for ($i=0; $i<21 && !$zeit; $i++) {
        $tag = $datum->modify("+$i days")->format('Y-m-d');
        $zeit = Bookings::freieZeiten((int) $dienst['id'], $tag, 0, $raster)[0] ?? null;
    }
}
?>
<section class="tp-pruefung mb-4" aria-labelledby="tp-probe">
  <h3 id="tp-probe">Erstes Online-Angebot</h3>
  <?php if (!$dienst): ?>
    <p>Es ist noch keine Leistung für die Online-Buchung aktiv.</p>
    <a class="btn" href="<?= Util::attr(App::url('/app/onboarding.php?schritt=4')) ?>">Leistung anlegen</a>
  <?php elseif (!$zeit): ?>
    <p>Für „<?= Util::h($dienst['name']) ?>“ gibt es in den nächsten 21 Tagen keine freie Zeit. Prüfe Arbeitszeiten, Trainer und Standort.</p>
    <a class="btn" href="<?= Util::attr(App::url('/app/verfuegbarkeit.php')) ?>">Arbeitszeiten einrichten</a>
  <?php else:
    $link = '/buchen.php?' . http_build_query(['w'=>$w['slug'], 'service_id'=>$dienst['id'], 'liste'=>1,
        'datum'=>substr($zeit['start'],0,10)]);
  ?>
    <p><strong><?= Util::h($dienst['name']) ?></strong> · <?= Util::h(Util::datumLang($zeit['start'])) ?> um <?= Util::uhrzeit($zeit['start']) ?> Uhr</p>
    <a class="btn" href="<?= Util::attr(App::url($link)) ?>" target="_blank" rel="noopener">Buchungsseite prüfen</a>
    <p class="klein">Öffnet die aktuelle Auswahl in einem neuen Tab. Eine Bestätigung dort bucht verbindlich.</p>
  <?php endif; ?>
  <?php if (trim(Tenant::name()) === '' || !filter_var(Tenant::einstellung('mail_absender',''), FILTER_VALIDATE_EMAIL)): ?>
    <p><a href="<?= Util::attr(App::url('/app/onboarding.php?schritt=2')) ?>">Anbieterangaben ergänzen</a> · Name und E-Mail prüfen</p>
  <?php endif; ?>
  <?php if (trim((string) Tenant::einstellung('rechnung_absender','')) === ''): ?>
    <p><a href="<?= Util::attr(App::url('/app/onboarding.php?schritt=8')) ?>">Anbieterangaben ergänzen</a> · Anschrift fehlt</p>
  <?php endif; ?>
  <p>Neue Rechtstexte enthalten Platzhalter. Bitte vor der öffentlichen Nutzung fachlich prüfen und vervollständigen.</p>
</section>
