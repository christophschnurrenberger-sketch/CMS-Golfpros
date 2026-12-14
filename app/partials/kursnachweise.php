<?php
if (!defined('GP_ROOT')) exit;
$belege = DB::all('SELECT n.* FROM event_nachweise n JOIN event_registrations r
    ON n.workspace_id = r.workspace_id AND n.quelle_id = r.id
    WHERE n.workspace_id = :w AND r.event_id = :e ORDER BY n.id DESC', ['w' => Tenant::id(), 'e' => $id]);
$nachweisZiele = [];
foreach (Util::ausJson((string) $event['folgeziele'], []) as $zielId) {
    $z = Tenant::find('events', (int) $zielId);
    if ($z && $z['kursrolle'] === 'platzreife' && !in_array($z['status'], ['geplant','abgesagt'], true)) {
        $nachweisZiele[$zielId] = ($z['buchungsweg'] === 'extern' ? 'Extern' : 'Intern') . ' · ' . $z['titel']
            . ' · ' . Util::datum($z['start']);
    }
}
?>
<section class="karte kursliste" id="nachweise">
  <header class="karte__koerper">
    <h2>Folgebuchungen abgleichen</h2>
    <p class="klein">Nur belegte Vorgänge zu <?= Util::h($event['titel']) ?>. Kein Zahlungseinzug, keine Rechnung.
      Für interne Termine gilt die bestätigte Anmeldung ohne Bestellung. Fehlende Zahlungsdaten bleiben ungeklärt.</p>
    <?php if (!$anwesend || !$nachweisZiele): ?><p>Für neue Nachweise fehlen Teilnahme oder Ziel.</p><?php endif; ?>
  </header>
  <?php if ($anwesend && $nachweisZiele) array_unshift($belege, []);
  foreach ($belege as $n):
      $nr = (int) ($n['id'] ?? 0);
      $code = $n['waehrung'] ?? Tenant::workspace()['waehrung']; ?>
    <div class="kursplatz">
      <?php if ($nr): ?>
        <strong><?= Util::h(ucfirst($n['art']) . ' · ' . $n['referenz'] . ' · ' . Kursnachweis::STATUS[$n['status']]) ?></strong>
        <p><?= Util::h(Customers::nameVonId((int) $n['customer_id']) . ' · '
            . (Tenant::find('events', (int) $n['ziel_id'])['titel'] ?? 'Ziel prüfen')) ?></p>
        <p class="klein">Gebucht <?= Util::h($n['gebucht_am']) ?> · Zahlung <?= Util::h($n['bezahlt_am'] ?: '—') ?>
          · <?= $n['betrag_cent'] === null ? 'Betrag ungeklärt' : Util::h(Util::geld($n['betrag_cent'] - $n['erstattet_cent'], $code)) . ' behalten' ?>
          · Erfasst von #<?= (int) $n['user_id'] ?> am <?= Util::h($n['erstellt']) ?></p>
        <?php foreach (Tenant::all('event_korrekturen', 'nachweis_id = :n', ['n' => $nr], 'id') as $k): ?>
          <p class="klein"><?= Util::h($k['erstellt']) ?> · #<?= (int) $k['user_id'] ?>
            · <?= Util::h(Util::ausJson($k['vorher'])['status'] . ' → ' . Util::ausJson($k['nachher'])['status'] . ' · ' . $k['grund']) ?></p>
        <?php endforeach; ?>
      <?php endif; ?>
      <details>
        <summary><?= $nr ? 'Nachweis korrigieren' : 'Nachweis ergänzen' ?></summary>
        <form method="post" class="stapel">
          <?= Auth::csrfFeld() ?>
          <input type="hidden" name="aktion" value="nachweis">
          <input type="hidden" name="nachweis_id" value="<?= $nr ?>">
          <input type="hidden" name="waehrung" value="<?= Util::attr($code) ?>">
          <?php if (!$nr): ?>
            <label>Teilnahme<select required name="quelle_id">
              <option value="">Bitte wählen</option>
              <?php foreach ($angemeldet as $person) if ($person['eingecheckt']): ?>
                <option value="<?= (int) $person['id'] ?>"><?= Util::h(Customers::name($person)) ?> · #<?= (int) $person['id'] ?></option>
              <?php endif; ?>
            </select></label>
            <label>Ziel<select required name="ziel_id">
              <option value="">Bitte wählen</option>
              <?php foreach ($nachweisZiele as $zid => $text): ?>
                <option value="<?= (int) $zid ?>"><?= Util::h($text) ?></option>
              <?php endforeach; ?>
            </select></label>
            <label>Aktenzeichen ohne Personendaten<input class="eingabe" name="referenz" maxlength="100" required></label>
          <?php endif; ?>
          <label>Status<select name="status">
            <?php foreach (Kursnachweis::STATUS as $wert => $text): ?>
              <option value="<?= $wert ?>"<?= ($n['status'] ?? '') === $wert ? ' selected' : '' ?>><?= $text ?></option>
            <?php endforeach; ?>
          </select></label>
          <?php foreach (['gebucht_am' => 'Externe Buchung', 'bezahlt_am' => 'Zahlung'] as $feld => $text):
              if ($feld === 'gebucht_am' && ($n['art'] ?? '') === 'intern') continue; ?>
            <label><?= $text ?> · <?= Util::h(Tenant::workspace()['zeitzone']) ?>
              <input class="eingabe" type="datetime-local" step="1" name="<?= $feld ?>"
                value="<?= Util::attr(str_replace(' ', 'T', $n[$feld] ?? '')) ?>"></label>
          <?php endforeach; ?>
          <?php foreach (['betrag' => 'Eingang', 'erstattet' => 'Davon erstattet'] as $feld => $text): ?>
            <label><?= $text ?> in <?= Util::h($code) ?>
              <input class="eingabe" inputmode="decimal" name="<?= $feld ?>"
                value="<?= isset($n[$feld . '_cent']) ? number_format($n[$feld . '_cent'] / 100, 2, ',', '') : '' ?>"></label>
          <?php endforeach; ?>
          <?php if ($nr): ?><label>Korrekturgrund<input class="eingabe" name="grund" required maxlength="240"></label><?php endif; ?>
          <button type="submit" class="btn">Nachweis speichern</button>
        </form>
      </details>
    </div>
  <?php endforeach; ?>
</section>
