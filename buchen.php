<?php
/**
 * Online-Buchung.
 *
 * Drei Schritte, ein Ziel: ein bestätigter Termin, ohne Konto, ohne
 * Registrierung, ohne Umweg. Wer mehr verlangt, verliert unterwegs die
 * Hälfte der Interessenten.
 *
 *   1. Zeit wählen   – freie Zeiten aus dem echten Kalender
 *   2. Angaben       – Name, E-Mail, Telefon
 *   3. Bestätigung   – Termin steht, Bestätigung ist unterwegs
 */
require __DIR__ . '/lib/bootstrap.php';

Oeffentlich::mandantSetzen();

$leistungen = Tenant::all('services', 'aktiv = 1 AND online_buchbar = 1', [], 'position, name');
if ($leistungen === []) {
    Oeffentlich::seite('Buchung', Oeffentlich::kasten(
        'Online-Buchung', '',
        Oeffentlich::meldung('Zurzeit ist nichts online buchbar. Nimm gern direkt Kontakt auf.', 'warnung')
        . '<p class="vorgang__zurueck"><a href="' . Util::attr(Oeffentlich::url('/')) . '">Zurück zur Website</a></p>'
    ));
}

$schritte = ['Zeit wählen', 'Deine Angaben', 'Bestätigung'];

/* ------------------------------------------------------------ Buchen --- */

/*
 * Anmelden, bevor gebucht wird – freiwillig.
 *
 * Wer schon Kunde ist, soll seinen Namen nicht zum dritten Mal tippen und
 * den Termin danach in seinem Bereich wiederfinden. Wer zum ersten Mal
 * kommt oder mit Konten nichts anfangen kann, bucht als Gast weiter; das
 * bleibt der Weg, der ohne jede Hürde funktioniert. Eine Buchung, die
 * eine Registrierung verlangt, verliert genau die Kundschaft, die man
 * gewinnen wollte.
 */
$anmeldefehler = '';
if (App::istPost() && App::aktion() === 'kunde_anmelden') {
    Auth::csrfFordern();
    if (Kundenlogin::mitPasswort(App::post('email'), App::postRoh('passwort'))) {
        /* Zurück auf dieselbe Zeit, die schon gewählt war. */
        App::weiter('/buchen.php?' . http_build_query(array_filter([
            'w'          => App::post('w'),
            'service_id' => App::postInt('service_id') ?: null,
            'start'      => App::post('start'),
            'trainer_id' => App::postInt('trainer_id') ?: null,
        ])));
    }
    $anmeldefehler = Kundenlogin::gebremst(App::post('email'))
        ? 'Zu viele Versuche. Bitte in 15 Minuten erneut probieren.'
        : 'E-Mail oder Passwort stimmt nicht.';
}

if (App::get('gast') !== '') {
    /* „Doch als Gast“ – die Anmeldung fällt, die gewählte Zeit bleibt. */
    Kundenlogin::abmelden(false);
    App::weiter('/buchen.php?' . http_build_query(array_filter([
        'w'          => App::get('w'),
        'service_id' => App::getInt('service_id') ?: null,
        'start'      => App::get('start'),
        'trainer_id' => App::getInt('trainer_id') ?: null,
    ])));
}

$angemeldet = Kundenlogin::kunde();

if (App::istPost() && App::aktion() === 'buchen') {
    $serviceId = App::postInt('service_id');
    $start     = App::post('start');
    $trainerId = App::postInt('trainer_id');
    $service   = Tenant::find('services', $serviceId);

    /*
     * Ist jemand angemeldet, zählen seine hinterlegten Daten – nicht das,
     * was im Formular steht. Sonst könnte ein manipuliertes Formular auf
     * fremde Namen buchen, und das Feld ist beim Angemeldeten ohnehin
     * nicht sichtbar.
     */
    if ($angemeldet !== null) {
        Auth::csrfFordern();
        $vorname  = (string) $angemeldet['vorname'];
        $nachname = (string) $angemeldet['nachname'];
        $email    = strtolower((string) $angemeldet['email']);
        $telefon  = (string) $angemeldet['telefon'];
    } else {
        $vorname  = trim(App::post('vorname'));
        $nachname = trim(App::post('nachname'));
        $email    = strtolower(trim(App::post('email')));
        $telefon  = trim(App::post('telefon'));
    }
    $notiz    = trim(App::post('notiz'));

    $fehler = '';
    if (Oeffentlich::istRoboter()) {
        $fehler = 'Das sah nach einem automatischen Versand aus. Bitte noch einmal versuchen.';
    } elseif ($service === null || (int) $service['online_buchbar'] !== 1) {
        $fehler = 'Diese Leistung ist nicht mehr buchbar.';
    } elseif ($vorname === '' || $nachname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $fehler = 'Bitte Vorname, Nachname und eine gültige E-Mail-Adresse angeben.';
    } elseif ($angemeldet === null && !App::postBool('einwilligung')) {
        $fehler = 'Ohne die Einwilligung zur Verarbeitung der Angaben geht es leider nicht.';
    } else {
        /* Gegen die echte Verfügbarkeit prüfen – der Browser könnte alt sein. */
        $frei = Bookings::freieZeiten($serviceId, substr($start, 0, 10), $trainerId,
            (int) $service['dauer_min'] >= 60 ? 30 : 15);
        $passt = false;
        foreach ($frei as $z) {
            if ((string) $z['start'] === $start) {
                $passt = true;
                $trainerId = (int) $z['trainer_id'];
                break;
            }
        }
        if (!$passt) {
            $fehler = 'Diese Zeit ist inzwischen vergeben. Bitte eine andere wählen – '
                    . 'oben stehen die aktuell freien Zeiten.';
        }
    }

    if ($fehler === '') {
        // Die E-Mail einer Gastbuchung allein berechtigt nicht zum Verbrauch von Guthaben.
        $kundeId = (int) ($angemeldet['id'] ?? 0);
        $paketId = $angemeldet ? App::postInt('customer_package_id') : 0;
        [$id, $meldung] = Bookings::buchen([
            'service_id'  => $serviceId,
            'customer_id' => $kundeId,
            'trainer_id'  => $trainerId,
            'start'       => $start,
            'dauer_min'   => (int) $service['dauer_min'],
            'titel'       => (string) $service['name'],
            'preis_cent'  => (int) $service['preis_cent'],
            'notiz'       => $notiz,
            'customer_package_id' => $paketId,
            'quelle'      => 'website',
            'gast'        => $angemeldet ? null : compact('email', 'vorname', 'nachname', 'telefon'),
        ]);

        if ($id === 0) {
            $fehler = $meldung;
        } else {
            $kundeId = (int) Tenant::find('bookings', $id)['customer_id'];
            /*
             * Protokolliert wird nur, was auch wirklich angekreuzt wurde.
             *
             * Der Angemeldete sieht das Häkchen nicht; seine Angaben liegen
             * längst vor, samt der Grundlage, auf der sie aufgenommen
             * wurden. Ihm hier trotzdem eine Einwilligung anzuschreiben
             * hieße, eine Erklärung zu protokollieren, die er in diesem
             * Moment nicht abgegeben hat – als Nachweis wertlos und
             * irreführend, wenn später jemand fragt, worauf sich der
             * Eintrag stützt.
             */
            if ($angemeldet === null) {
                Oeffentlich::einwilligung($kundeId, 0, 'buchung',
                    'Einwilligung zur Verarbeitung der Angaben für die Terminbuchung.', 'buchen.php');
            }

            $kunde = Tenant::find('customers', $kundeId);
            $ort   = Tenant::find('locations', (int) $service['location_id']);
            $uebergeben = Mail::senden($email, 'Dein Termin am ' . Util::datum($start),
                "Hallo " . $vorname . ",\n\n"
                . "dein Termin steht:\n\n"
                . Util::datumLang($start) . ", " . Util::uhrzeit($start) . " Uhr\n"
                . $service['name'] . "\n"
                . ($ort !== null ? $ort['name'] . ($ort['strasse'] !== '' ? ', ' . $ort['strasse'] . ', ' . $ort['plz'] . ' ' . $ort['ort'] : '') . "\n" : '')
                . "mit " . Auth::trainerName($trainerId) . "\n\n"
                . ((string) Tenant::einstellung('buchung_bestaetigung', '') !== ''
                   ? Tenant::einstellung('buchung_bestaetigung') . "\n\n" : '')
                . "Absagen kannst du bis "
                . (int) Tenant::einstellung('stornofrist_stunden', 24) . " Stunden vorher kostenfrei – "
                . "am einfachsten in deinem Bereich:\n" . Customers::zugangLink($kunde ?? []) . "\n\n"
                . Tenant::name());

            $ortZeile = $ort !== null ? Util::h((string) $ort['name']) : '';
            Oeffentlich::seite('Termin bestätigt', Oeffentlich::kasten(
                'Dein Termin steht', '',
                Oeffentlich::schritte($schritte, 3)
                . '<div class="vorgang__erfolg">'
                . '<div class="vorgang__erfolg-datum">' . Util::h(Util::datumLang($start)) . '</div>'
                . '<div class="vorgang__erfolg-zeit">' . Util::h(Util::uhrzeit($start)) . ' Uhr · '
                . Util::h((string) $service['name']) . '</div>'
                . ($ortZeile !== '' ? '<div class="vorgang__erfolg-ort">' . $ortZeile . '</div>' : '')
                . '</div>'
                . ($uebergeben
                    ? '<p class="vorgang__text">Die Bestätigung mit dem Link zu deinem persönlichen Bereich wurde für <strong>'
                        . Util::h($email) . '</strong> zum Versand übergeben.</p>'
                    : '<p class="vorgang__text">Dein Termin ist gespeichert. Der E-Mail-Versand ist nicht bestätigt. Bitte notiere dir die Uhrzeit und wende dich bei Fragen direkt an die Schule.</p>')
                . ($paketId > 0
                   ? Oeffentlich::meldung('Diese Einheit wurde von deinem Paket abgezogen.', 'info') : '')
                . '<p class="vorgang__zurueck"><a href="' . Util::attr(Oeffentlich::url('/'))
                . '">Zurück zur Website</a></p>'
            ));
        }
    }
}

/* ----------------------------------------------- Zeiten und Formular --- */

/*
 * Leistung, Tag, Zeit und Trainer kommen normalerweise aus dem Formular
 * des vorigen Schrittes. Sie dürfen aber auch in der Adresse stehen:
 * Nach dem Anmelden leitet die Seite auf sich selbst zurück, und dabei
 * überlebt kein POST. Nebenbei wird die gewählte Zeit damit verlinkbar –
 * man kann jemandem einen bestimmten Termin schicken.
 */
$serviceId = App::postInt('service_id') ?: App::getInt('service_id') ?: App::getInt('leistung');
if ($serviceId === 0 || Tenant::find('services', $serviceId) === null) {
    $serviceId = (int) $leistungen[0]['id'];
}
$service = Tenant::find('services', $serviceId);

$datum = App::post('datum') !== '' ? App::post('datum') : App::get('datum', Util::heute());
if (strtotime($datum) === false || $datum < Util::heute()) {
    $datum = Util::heute();
}
$gewaehlt = App::post('start') !== '' ? App::post('start') : App::get('start');
if ($gewaehlt !== '' && strtotime($gewaehlt) === false) {
    $gewaehlt = '';
}
if ($gewaehlt !== '' && App::post('datum') === '' && App::get('datum') === '') {
    /* Der Tag ergibt sich aus der Zeit, wenn er nicht eigens dasteht. */
    $datum = substr($gewaehlt, 0, 10);
}

/*
 * Das Raster der angebotenen Startzeiten.
 *
 * Im Backend sind 15 Minuten richtig: Wer von Hand einträgt, will einen
 * Termin genau dort hinlegen, wo er hinpasst. Auf der Website wäre dieselbe
 * Feinheit eine Zumutung – ein leerer Tag ergäbe vierzig Knöpfe, und
 * niemand beginnt eine Stunde gern um 12:45. Halbe Stunden bei längeren
 * Einheiten, Viertelstunden bei kurzen.
 */
$raster = (int) $service['dauer_min'] >= 60 ? 30 : 15;

/*
 * Gilt die gewaehlte Zeit noch?
 *
 * Sie kann aus dem Kalender der Website kommen, aus einem verschickten
 * Link oder aus einem lange offenen Tab. Zwischen dem Anzeigen und dem
 * Klick koennen Minuten liegen, und in dieser Zeit kann jemand anders
 * denselben Platz genommen haben. Wer das erst nach dem Ausfuellen des
 * Formulars erfaehrt, hat umsonst getippt.
 *
 * Der Trainer kommt aus derselben Pruefung und nicht aus der Adresse:
 * Sonst liesse sich mit einem veraenderten Wert ein Termin bei jemandem
 * buchen, der zu dieser Zeit gar nicht arbeitet.
 */
$trainerId = 0;
$abgelaufen = false;
if ($gewaehlt !== '') {
    foreach (Bookings::freieZeiten($serviceId, substr($gewaehlt, 0, 10), 0, $raster) as $z) {
        if ((string) $z['start'] === $gewaehlt) {
            $trainerId = (int) $z['trainer_id'];
            break;
        }
    }
    if ($trainerId === 0) {
        $gewaehlt   = '';
        $abgelaufen = true;
    }
}

/*
 * Die nächsten Tage mit freien Zeiten – höchstens fünf, damit die Seite
 * nicht endlos wird und die Abfrage nicht ausufert.
 *
 * Nur wenn noch keine Zeit feststeht. Steht sie fest, kommt gleich das
 * Formular, und einundzwanzig Tage durchzurechnen waere Arbeit fuer eine
 * Liste, die niemand zu sehen bekommt.
 */
/*
 * Kalender oder Liste?
 *
 * Der Kalender ist der Weg: Er beantwortet „wann kann ich?" auf einen
 * Blick, und von der Website kommt man ohnehin schon aus einem. Wer eine
 * Leistung anklickt, soll hier nicht wieder vor einer Aufzählung stehen.
 *
 * Die Liste bleibt trotzdem erreichbar – über einen Weg unter dem
 * Kalender. Sie zeigt die nächsten fünf Tage mit allem, was frei ist,
 * ohne Klicken; wer lieber scrollt als tippt, ist damit schneller.
 */
$liste = App::get('liste') !== '' || App::post('liste') !== '';

$tage = [];
if ($gewaehlt === '' && $liste) {
    $gefunden = 0;
    for ($i = 0; $i < 21 && $gefunden < 5; $i++) {
        $tag  = date('Y-m-d', strtotime($datum . ' +' . $i . ' days'));
        $frei = Bookings::freieZeiten($serviceId, $tag, 0, $raster);
        if ($frei !== []) {
            $tage[$tag] = $frei;
            $gefunden++;
        }
    }
}

$inhalt = Oeffentlich::schritte($schritte, $gewaehlt !== '' ? 2 : 1);

if (isset($fehler) && $fehler !== '') {
    $inhalt .= Oeffentlich::meldung($fehler, 'warnung');
}
if ($abgelaufen) {
    $inhalt .= Oeffentlich::meldung(
        'Diese Zeit ist inzwischen vergeben. Unten stehen die aktuell freien.', 'warnung');
}

/*
 * Entweder die Liste oder das Formular – nie beides.
 *
 * Vorher stand unter der gewaehlten Zeit noch einmal die ganze Liste, aus
 * der man gerade ausgewaehlt hatte. Wer aus dem Kalender der Website kam,
 * landete also wieder vor derselben Auswahl und musste erst daran vorbei,
 * um zum Formular zu kommen. Jetzt fuehrt eine gewaehlte Zeit direkt zu
 * den Angaben; zurueck zur Liste geht es ueber einen Weg darunter.
 */
if ($gewaehlt === ''):

/* Schritt 1: Leistung und Zeit */
$inhalt .= '<form method="post" class="vorgang__form">'
         . '<input type="hidden" name="w" value="' . Util::attr((string) (Tenant::workspace()['slug'] ?? '')) . '">'
         . ($liste ? '<input type="hidden" name="liste" value="1">' : '')
         . '<div class="feld"><label for="leistung">Leistung</label>'
         . '<select id="leistung" name="service_id" onchange="if(window.Blick)window.Blick.merken(this);this.form.submit()">';
foreach ($leistungen as $l) {
    $inhalt .= '<option value="' . (int) $l['id'] . '"' . ((int) $l['id'] === $serviceId ? ' selected' : '') . '>'
             . Util::h((string) $l['name']) . ' · ' . Util::h(Util::geldKurz((int) $l['preis_cent']))
             . '</option>';
}
$inhalt .= '</select></div>'
         /* „Ab wann" gehört zur Liste: Die zeigt fünf Tage ab einem
            Stichtag. Der Kalender zeigt acht Wochen ab heute – ein
            Datumsfeld daneben täte dort nichts. */
         . ($liste
            ? '<div class="feld"><label for="datum">Ab wann</label>'
              . '<input id="datum" type="date" name="datum" value="' . Util::attr($datum) . '" min="'
              . Util::attr(Util::heute()) . '" onchange="if(window.Blick)window.Blick.merken(this);this.form.submit()"></div>'
            : '')
         . '<noscript><button class="knopf knopf--klein" type="submit">Zeiten anzeigen</button></noscript>'
         . '</form>';

if ((string) $service['beschreibung'] !== '') {
    $inhalt .= '<p class="vorgang__text">' . Util::h((string) $service['beschreibung']) . '</p>';
}

$nichtsFrei = Oeffentlich::meldung(
    'In den nächsten Wochen ist hier nichts frei. Schreib mir gern kurz – '
  . 'oft lässt sich doch etwas einrichten.', 'warnung')
  . '<p class="vorgang__zurueck"><a href="' . Util::attr(Oeffentlich::url('/', ['s' => 'kontakt']))
  . '">Zum Kontaktformular</a></p>';

$umschalten = static function (bool $zurListe) use ($serviceId): string {
    $ziel = App::url('/buchen.php') . '?' . http_build_query(array_filter([
        'w'          => (string) (Tenant::workspace()['slug'] ?? ''),
        'service_id' => $serviceId,
        'liste'      => $zurListe ? '1' : '',
    ]));
    return '<p class="buchkal__alle"><a href="' . Util::attr($ziel) . '">'
         . ($zurListe ? 'Alle freien Zeiten als Liste' : 'Zurück zum Kalender') . '</a></p>';
};

if (!$liste) {
    /*
     * Der Kalender – acht Wochen, also doppelt so weit wie der Baustein
     * auf der Website. Wer hier landet, hat sich für eine Leistung
     * entschieden und sucht einen Termin; da lohnt der weitere Blick.
     */
    $kal = Oeffentlich::kalender($service, 8);
    $inhalt .= $kal['frei'] === 0
        ? $nichtsFrei
        : $kal['html'] . $umschalten(true);
} elseif ($tage === []) {
    $inhalt .= $nichtsFrei;
} else {
    /*
     * Die freien Zeiten als Liste, nicht als Knopfwolke.
     *
     * Eine Wolke aus dreißig gleich aussehenden Uhrzeiten zwingt zum
     * Suchen; untereinander liest man Tag, Uhrzeit und Leistung in einer
     * Zeile. Der wechselnde Einzug nimmt der Liste die Strenge.
     */
    $inhalt .= '<div class="zeitliste">';
    foreach ($tage as $tag => $frei) {
        /*
         * Das Datum steht nur in der ersten Zeile eines Tages. Viermal
         * „Donnerstag, 17. September" untereinander liest niemand – und
         * es verdeckt genau das, was sich von Zeile zu Zeile ändert.
         */
        $ersteDesTages = true;
        foreach ($frei as $z) {
            $inhalt .= '<form method="post" style="display:contents">'
                     . '<input type="hidden" name="w" value="' . Util::attr((string) (Tenant::workspace()['slug'] ?? '')) . '">'
                     . '<input type="hidden" name="service_id" value="' . $serviceId . '">'
                     . '<input type="hidden" name="datum" value="' . Util::attr($datum) . '">'
                     /* Damit „Andere Zeit wählen" dorthin zurückführt, wo
                        man hergekommen ist – in die Liste, nicht in den
                        Kalender. */
                     . '<input type="hidden" name="liste" value="1">'
                     . '<input type="hidden" name="start" value="' . Util::attr((string) $z['start']) . '">'
                     . '<input type="hidden" name="trainer_id" value="' . (int) $z['trainer_id'] . '">'
                     . '<button class="zeit-zeile" type="submit">'
                     . '<span class="zeit-zeile__tag">'
                     . ($ersteDesTages ? Util::h(Util::datumLang($tag)) : '') . '</span>'
                     . '<span class="zeit-zeile__zeit">' . Util::h(Util::uhrzeit((string) $z['start'])) . '</span>'
                     . '<span class="zeit-zeile__art">' . Util::h((string) $service['name'])
                     . ' · ' . (int) $service['dauer_min'] . ' Minuten</span>'
                     . '</button></form>';
            $ersteDesTages = false;
        }
    }
    $inhalt .= '</div>' . $umschalten(false);
}

/* Schritt 2: Angaben – erst wenn eine Zeit gewählt ist */
else:
    $zurueck = App::url('/buchen.php') . '?' . http_build_query(array_filter([
        'w'          => (string) (Tenant::workspace()['slug'] ?? ''),
        'service_id' => $serviceId,
        'datum'      => substr($gewaehlt, 0, 10),
        'liste'      => $liste ? '1' : '',
    ]));
    $paket = $angemeldet ? (Commerce::offenePakete((int) $angemeldet['id'], $serviceId, $gewaehlt)[0] ?? null) : null;
    $inhalt .= '<div class="vorgang__gewaehlt">'
             . '<strong>' . Util::h(Util::datumLang($gewaehlt)) . ', '
             . Util::h(Util::uhrzeit($gewaehlt)) . ' Uhr</strong> · '
             . Util::h((string) $service['name'])
             . ($trainerId > 0 ? ' · mit ' . Util::h(Auth::trainerName($trainerId)) : '')
             . '</div>'
             . ($angemeldet === null ? Oeffentlich::anmeldekasten(
                    (string) (Tenant::workspace()['slug'] ?? ''),
                    $serviceId, $gewaehlt, $trainerId, $anmeldefehler) : '')
             . '<form method="post" class="vorgang__form">'
             . ($angemeldet ? Auth::csrfFeld() : '')
             . ($paket ? '<p>Eine Einheit aus „' . Util::h($paket['name']) . '“ einsetzen · danach '
                . ($paket['einheiten_gesamt'] - $paket['einheiten_genutzt'] - 1) . ' übrig</p>'
                . '<input type="hidden" name="customer_package_id" value="' . (int) $paket['id'] . '">' : '')
             . '<input type="hidden" name="aktion" value="buchen">'
             . '<input type="hidden" name="w" value="' . Util::attr((string) (Tenant::workspace()['slug'] ?? '')) . '">'
             . '<input type="hidden" name="service_id" value="' . $serviceId . '">'
             . '<input type="hidden" name="start" value="' . Util::attr($gewaehlt) . '">'
             . '<input type="hidden" name="trainer_id" value="' . $trainerId . '">'
             . '<input type="hidden" name="begonnen" value="' . time() . '">'
             . '<input type="text" name="website" class="honigtopf" tabindex="-1" autocomplete="off" aria-hidden="true">'
             . ($angemeldet !== null
                /*
                 * Angemeldet: nichts mehr abfragen, was schon bekannt ist.
                 * Der Weg zurück zur Gastbuchung steht daneben – jemand
                 * bucht auch mal für den Partner.
                 */
                ? '<div class="alsgast">'
                  . '<div class="alsgast__wer">'
                  . '<strong>' . Util::h(Customers::name($angemeldet)) . '</strong>'
                  . '<span class="alsgast__mail">' . Util::h((string) $angemeldet['email']) . '</span>'
                  . '</div>'
                  . '<a class="alsgast__wechsel" href="' . Util::attr(App::url('/buchen.php?gast=1&'
                        . http_build_query(array_filter([
                            'w' => (string) (Tenant::workspace()['slug'] ?? ''),
                            'service_id' => $serviceId, 'start' => $gewaehlt, 'trainer_id' => $trainerId,
                          ])))) . '">Für jemand anderen buchen</a>'
                  . '</div>'
                : '<div class="feld-paar">'
                  . '<div class="feld"><label for="vorname">Vorname</label>'
                  . '<input id="vorname" name="vorname" required value="' . Util::attr(App::post('vorname')) . '"></div>'
                  . '<div class="feld"><label for="nachname">Nachname</label>'
                  . '<input id="nachname" name="nachname" required value="' . Util::attr(App::post('nachname')) . '"></div>'
                  . '</div>'
                  . '<div class="feld-paar">'
                  . '<div class="feld"><label for="email">E-Mail</label>'
                  . '<input id="email" type="email" name="email" required value="' . Util::attr(App::post('email')) . '"></div>'
                  . '<div class="feld"><label for="telefon">Telefon</label>'
                  . '<input id="telefon" type="tel" name="telefon" value="' . Util::attr(App::post('telefon')) . '"></div>'
                  . '</div>')
             . '<div class="feld"><label for="notiz">Möchtest du noch etwas dazusagen?</label>'
             . '<textarea id="notiz" name="notiz" rows="2">' . Util::h(App::post('notiz')) . '</textarea></div>'
             . ($angemeldet !== null ? ''
                : '<label class="einwilligung"><input type="checkbox" name="einwilligung" value="1" required>'
                  . '<span>Ich bin mit der Verarbeitung meiner Angaben zur Durchführung des Termins '
                  . 'einverstanden. Die Einwilligung kann ich jederzeit widerrufen.</span></label>')
             . '<button class="knopf knopf--primaer" type="submit">Termin verbindlich buchen</button>'
             . '<p class="vorgang__klein">Absage bis '
             . (int) Tenant::einstellung('stornofrist_stunden', 24) . ' Stunden vorher kostenfrei. '
             . 'Bezahlt wird vor Ort oder per Rechnung.</p>'
             . '</form>'
             /* Der Weg zurueck zur Liste – sichtbar, aber nicht im Weg. Wer
                sich vertippt hat, soll nicht den Zurueck-Knopf des Browsers
                suchen muessen. */
             . '<p class="vorgang__zurueck"><a href="' . Util::attr($zurueck) . '">'
             . 'Andere Zeit wählen</a></p>';
endif;

Oeffentlich::seite('Termin buchen · ' . Tenant::name(),
    Oeffentlich::kasten('Termin buchen',
        'Freie Zeiten direkt aus dem Kalender – was du hier siehst, ist auch wirklich frei.',
        $inhalt));
