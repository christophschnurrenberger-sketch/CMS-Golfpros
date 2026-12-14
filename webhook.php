<?php
/**
 * Stripe-Webhook.
 *
 * Die verlässliche Quelle für „bezahlt". Die Rückkehrseite im Browser kann
 * ausbleiben – der Kunde schließt den Tab, das Netz bricht ab –, der
 * Webhook kommt trotzdem. Deshalb wird die Bestellung hier verbucht und
 * nicht dort.
 *
 */
require __DIR__ . '/lib/bootstrap.php';

$koerper   = (string) file_get_contents('php://input');
$signatur  = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

if ($koerper === '') {
    http_response_code(400);
    exit('leer');
}

/*
 * Ohne hinterlegtes Webhook-Geheimnis wird nichts verarbeitet. Sonst
 * könnte jeder, der die Adresse kennt, Bestellungen als bezahlt melden.
 */
if (!Stripe::signaturPruefen($koerper, $signatur)) {
    http_response_code(400);
    error_log('TeePilot: Stripe-Webhook mit ungültiger Signatur abgewiesen.');
    exit('signatur');
}

// Temporäre Datenbankfehler erreichen den Anbieter als Fehler. Erst nach Commit quittieren.
Checkout::meldung(Util::ausJson($koerper, []));
http_response_code(200);
echo 'ok';
