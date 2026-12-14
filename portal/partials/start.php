<?php
if (!defined('GP_ROOT')) exit;
$angebot = Tenant::one('services', 'aktiv=1 AND online_buchbar=1', [], 'position,id');
$training = null;
foreach ($akte['plaene'] as $p) {
    if ($p['zuweisung_status'] !== 'aktiv' || $p['fortschritt'] >= 100) continue;
    $training = $p;
    break;
}
$naechsterLink = $angebot ? 'buchen' : 'nachrichten';
?>
<section class="pt-platz mb-4">
  <?php if ($naechster):
      $ort = Tenant::find('locations', (int) $naechster['location_id']); ?>
    <span>Dein nächster Termin</span>
    <h2><?= Util::h($naechster['titel'] ?: 'Training') ?></h2>
    <p><?= Icon::svg('calendar',16) ?><?= Util::h(Util::datumLang($naechster['start'])) ?></p>
    <p><?= Icon::svg('clock',16) ?><?= Util::uhrzeit($naechster['start']) ?> – <?= Util::uhrzeit($naechster['ende']) ?> Uhr</p>
    <?php if ($ort): ?><p><?= Icon::svg('pin',16) ?><?= Util::h(implode(' · ', array_filter([$ort['name'],$ort['notiz']]))) ?></p><?php endif; ?>
    <?php if ($naechster['trainer_id']): ?><p><?= Icon::svg('user',16) ?><?= Util::h(Auth::trainerName((int) $naechster['trainer_id'])) ?></p><?php endif; ?>
    <a href="<?= Util::attr(App::url('/portal/?ansicht=termine')) ?>">Meine Termine <?= Icon::svg('arrow-right',17) ?></a>
  <?php else: ?>
    <span>Dein Kalender</span>
    <h2>Kein Termin geplant</h2>
    <p><?= $angebot ? 'Wähle eine freie Zeit für dein nächstes Training.' : 'Frag deine Golfschule nach einem passenden Termin.' ?></p>
    <a href="<?= Util::attr(App::url('/portal/?ansicht=' . $naechsterLink)) ?>"><?= $angebot ? 'Termin buchen' : 'Nachricht schreiben' ?> <?= Icon::svg('arrow-right',17) ?></a>
  <?php endif; ?>
</section>
<nav class="pt-jetzt mb-5" aria-label="Nächste Schritte">
  <?php if ($aufgaben): ?>
    <a href="<?= Util::attr(App::url('/portal/?ansicht=training#uebung-' . (int) $aufgaben[0]['id'])) ?>">
      <?= Icon::svg('target',22) ?><span>Übung vom Pro<strong><?= Util::h($aufgaben[0]['titel']) ?></strong></span><?= Icon::svg('chevron-right',18) ?>
    </a>
  <?php elseif ($training): ?>
    <a href="<?= Util::attr(App::url('/portal/?ansicht=training')) ?>">
      <?= Icon::svg('training',22) ?><span>Training fortsetzen<strong><?= Util::h($training['name']) ?></strong></span><?= Icon::svg('chevron-right',18) ?>
    </a>
  <?php endif; ?>
  <a href="<?= Util::attr(App::url('/portal/?ansicht=nachrichten')) ?>">
    <?= Icon::svg('message',22) ?><span>Mit deinem Pro in Kontakt bleiben<strong>Nachricht schreiben</strong></span><?= Icon::svg('chevron-right',18) ?>
  </a>
</nav>
