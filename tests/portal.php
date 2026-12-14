<?php
require __DIR__ . '/fixtures/pilot.php';
require __DIR__ . '/fixtures/browser.php';
try {
    $ziel = kurs(['titel' => 'Folgetermin 42', 'kursrolle' => 'platzreife', 'buchungsweg' => 'vorort', 'storno' => '24 Stunden']);
    $id = kurs(['kursrolle' => 'schnupperkurs', 'folgeziele' => [$ziel], 'start' => date('Y-m-d 10:00:00', strtotime('-1 day')),
        'ende' => date('Y-m-d 12:00:00', strtotime('-1 day'))]);
    [$a, $b] = gruppe($id, 2);
    Tenant::update('event_registrations', $a, ['eingecheckt' => Events::jetzt()]);
    foreach ([0, 1, 2] as $i) {
        $tokens[$i] = Util::token();
        Tenant::update('customers', $kunden[$i], ['portal_token' => $tokens[$i],
            'portal_token_bis' => date('Y-m-d H:i:s', strtotime($i === 2 ? '-1 day' : '+1 day'))]);
    }
    $web = new PilotBrowser();
    $html = $web->seite('/portal/?w=ost&t=' . $tokens[0]);
    pruefe(str_contains($html, 'Folgetermin 42') && str_contains($html, 'Terminwunsch erteilen') && str_contains($html, '</html>'),
        'Eigene Teilnahme mit aktuellem Angebot');
    $html = $web->seite('/portal/', ['aktion' => 'kurswunsch', 'anmeldung_id' => $a, 'wunsch' => 1]);
    pruefe(str_contains($html, 'Wunsch zurücknehmen'), 'Kontaktwunsch über das Portal');
    $andere = new PilotBrowser();
    $html = $andere->seite('/portal/?w=ost&t=' . $tokens[1]);
    pruefe(!str_contains($html, 'Folgetermin 42') && !str_contains($html, 'Wunsch zurücknehmen'), 'Familienadresse gibt keinen Zugriff');
    $andere->seite('/portal/', ['aktion' => 'kurswunsch', 'anmeldung_id' => $a]);
    pruefe((int) Kurskontakt::aktuell($a, $kunden[0])['erteilt'] === 1, 'Fremder Widerruf abgewiesen');
    $abgelaufen = new PilotBrowser();
    pruefe(str_contains($abgelaufen->seite('/portal/?w=ost&t=' . $tokens[2]), 'name="passwort"'), 'Abgelaufener Zugang');
    pruefe(!str_contains($abgelaufen->seite('/portal/?w=west&t=' . $tokens[0]), 'Folgetermin 42'), 'Andere Schule erhält keinen Zugriff');
    $web->seite('/portal/', ['aktion' => 'kurswunsch', 'anmeldung_id' => $a]);
    pruefe(!(int) Kurskontakt::aktuell($a, $kunden[0])['erteilt'], 'Eigener Widerruf im Portal');
    $adresse = '/event.php?w=ost&id=' . $ziel;
    $web->seite($adresse);
    $web->seite($adresse, $web->felder() + ['einwilligung' => 1]);
    $zielReg = Events::anmeldungen($ziel)[0] ?? [];
    pruefe((int) ($zielReg['quelle_id'] ?? 0) === $a && (int) $zielReg['customer_id'] === $kunden[0]
        && !str_contains($web->seite('/portal/'), 'Termin ansehen'), 'Buchung über bestehende Identität, kein weiteres Angebot');
    $kursId = Courses::speichern(['titel'=>'Regelkunde','status'=>'veroeffentlicht','zertifikat'=>1]);
    foreach (['Start am Abschlag','Auf dem Grün'] as $name) {
        $lektionen[] = Tenant::insert('course_lessons',['course_id'=>$kursId,'art'=>'text','titel'=>$name,'inhalt'=>'Vorbereitung']);
    }
    Events::speichern(['theorie_id'=>$kursId], $ziel);
    $vorher = Events::belegt($ziel);
    $url = '/portal/?ansicht=training';
    pruefe(str_contains($web->seite($url),'Start am Abschlag') && !str_contains($andere->seite($url),'Start am Abschlag'),
        'TP-26 · Nur die eigene Präsenzanmeldung öffnet die Theorie');
    $post = ['aktion'=>'theorie','kurs'=>$kursId,'lektion'=>$lektionen[0]];
    $andere->seite($url, $post);
    pruefe(!Tenant::count('course_enrollments'), 'Fremder Abschluss abgewiesen');
    $web->seite($url, $post);
    $neu = new PilotBrowser();
    $neu->seite('/portal/?w=ost&t='.$tokens[0]);
    pruefe(str_contains($neu->seite($url),'Auf dem Grün'), 'Wiedereinstieg bei der zweiten Lektion');
    $post['lektion'] = $lektionen[1];
    $neu->seite($url, $post);
    $neu->seite($url, $post);
    $e = Tenant::one('course_enrollments','customer_id=:k',['k'=>$kunden[0]]);
    pruefe((int) $e['fortschritt'] === 100 && !$e['zertifikat_code'] && Tenant::count('lesson_progress') === 2
        && Events::belegt($ziel) === $vorher && !Tenant::find('event_registrations',(int) $zielReg['id'])['eingecheckt'],
        'TP-12 · Kein weiterer Sitzplatz, Check-in oder Zertifikat');
    Tenant::update('event_registrations',(int) $zielReg['id'],['status'=>'abgesagt']);
    pruefe(!str_contains($neu->seite($url),'Regelkunde'), 'Nach Absage endet der Zugang');
    pruefe(!is_file($ordner . '/fehler.log'), 'Serverlog ohne Warnungen');
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
