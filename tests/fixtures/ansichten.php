<?php
/** Flüchtige, lokale Testidentitäten für die Browserprüfung. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/pilot.php';
$pw = Util::token();
Tenant::setzen(Demo::anlegen(['passwort'=>$pw,'email'=>'pro@example.invalid']));
[$chef] = Betreiber::anlegen('chef@example.invalid', 'Marie Keller', 'master_admin', 'Test');
DB::update('betreiber', ['passwort'=>Auth::hash($pw),'reset_token'=>''], 'id=:i',['i'=>$chef]);
$pro = (int) Tenant::one('users', "rolle='owner'")['id'];
$k = Tenant::one('customers', 'id>0', [], 'id');
$training = Tenant::one('training_plans','id>0');
if ($training) Tenant::insert('plan_assignments', ['customer_id'=>$k['id'],'plan_id'=>$training['id']]);
$heute = substr(Events::jetzt(),0,10);
$morgen = date('Y-m-d',strtotime('+1 day'));
$ort = (int) Tenant::one('locations','id>0')['id'];
foreach ([$heute,$morgen] as $tag) {
    $id = Tenant::insert('bookings',['start'=>"$tag 15:00:00",'ende'=>"$tag 15:50:00",
        'customer_id'=>$k['id'],'trainer_id'=>$pro,'titel'=>'Einzeltraining · Kurzes Spiel','location_id'=>$ort]);
}
$tag = date('Y-m-d',strtotime('+120 days'));
Tenant::insert('availability',['user_id'=>$pro,'wochentag'=>(int) date('w',strtotime($tag)),
    'von_min'=>480,'bis_min'=>1080,'location_id'=>$ort]);
$id = Tenant::insert('bookings',['start'=>"$tag 09:00:00",'ende'=>"$tag 09:50:00",
    'customer_id'=>$k['id'],'trainer_id'=>$pro,'titel'=>'Einzeltraining · Kurzes Spiel','location_id'=>$ort]);
$event = kurs(['start'=>"$tag 14:00:00", 'ende'=>"$tag 16:00:00", 'trainer_id'=>$pro,'location_id'=>$ort,'ort_text'=>'Driving Range']);
Tenant::insert('event_registrations', ['event_id'=>$event,'customer_id'=>$k['id'],'status'=>'angemeldet']);
require __DIR__ . '/browser.php';
echo json_encode([$basis,$pw,$k['portal_token'],$id,$tag,$pro]) . "\n";
fgets(STDIN);
proc_terminate($server);
proc_close($server);
if (file_exists($ordner . '/fehler.log')) exit(1);
