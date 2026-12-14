<?php
require __DIR__ . '/fixtures/pilot.php';
$tag = date('Y-m-d',strtotime('+1 week'));
$pro = Tenant::insert('users',['name'=>'Pro','email'=>'pro@example.invalid']);
Tenant::insert('availability',['user_id'=>$pro,'wochentag'=>(int) date('w',strtotime($tag))]);
Tenant::einstellungSetzen('erinnerung_kanaele',['email']);
[$id] = Bookings::buchen(['start'=>"$tag 10:00:00",'trainer_id'=>$pro,'customer_id'=>$kunden[0]]);
$alt = Tenant::one('reminders','booking_id=:b',['b'=>$id]);
pruefe($alt && $alt['status']==='geplant','Ausstehende Erinnerung');
Bookings::umbuchen($id,"$tag 11:00:00");
pruefe(!Erinnerungen::jetztSenden((int) $alt['id'])[0] && Tenant::count('reminders')===1,'Alte Erinnerung nach Verschiebung unwirksam');
$neu = Tenant::one('reminders');
pruefe(!Erinnerungen::jetztSenden((int) $neu['id'],$id+1)[0] && Tenant::one('reminders')['status']==='geplant','Erinnerung an Termin gebunden');
Tenant::update('reminders',(int) $neu['id'],['faellig'=>'2000-01-01 10:00:00']);
parallel($id,[1,2],'erinnern');
$stand = Tenant::one('reminders');
pruefe((int) $stand['versuche']===1 && $stand['status']==='unklar','Genau eine Übergabe bei zwei Prozessen und stummem Testtransport');
Erinnerungen::planen($id);
Erinnerungen::versenden();
pruefe(Tenant::count('reminders')===1 && Tenant::one('reminders')['status']==='unklar', 'Unklare Zustellung wird nicht automatisch wiederholt');
Tenant::update('customers',$kunden[1],['email'=>'']);
foreach ([1,2,3] as $i) {
    [$nr] = Bookings::buchen(['start'=>"$tag " . (11+$i) . ':00:00','trainer_id'=>$pro,'customer_id'=>$kunden[$i]]);
    $nummern[$i] = (int) Tenant::one('reminders','booking_id=:b',['b'=>$nr])['id'];
    Tenant::update('reminders',$nummern[$i],['faellig'=>'2000-01-01 10:00:00']);
}
Erinnerungen::speichern($nr,[]);
Erinnerungen::versenden();
pruefe(Tenant::find('reminders',$nummern[1])['status']==='uebersprungen'
    && Tenant::find('reminders',$nummern[2])['status']==='unklar', 'Fehlende Adresse blockiert den nächsten Auftrag nicht');
pruefe(!Tenant::find('reminders',$nummern[3]), 'Rücknahme vor Versand entfernt den Auftrag');
echo "\n$ok bestanden, 0 fehlgeschlagen.\n";
