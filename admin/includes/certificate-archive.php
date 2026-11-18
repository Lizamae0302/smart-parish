<?php
function capture_certificate(PDO $pdo,array $a):void{
 $service=strtolower(trim($a['service_name']));
 $kind=['baptism'=>'baptism','wedding'=>'marriage','funeral'=>'funeral'][$service]??null;
 if(!$kind)return;
 $tables=['baptism'=>'baptism_booking_details','marriage'=>'wedding_booking_details','funeral'=>'funeral_booking_details'];
 $stmt=$pdo->prepare("SELECT * FROM ".$tables[$kind]." WHERE appointment_id=?");$stmt->execute([$a['id']]);$details=$stmt->fetch()?:[];
 $primary=['baptism'=>'child_full_name','marriage'=>'groom_full_name','funeral'=>'deceased_name'][$kind];
 $secondary=$kind==='marriage'?($details['bride_full_name']??null):null;
 $person=trim((string)($details[$primary]??''));if($person==='')$person=(string)$a['person'];
 $details['appointment_reference']=$a['reference_no'];$details['service']=$a['service_name'];$details['appointment_date']=$a['appointment_date'];$details['start_time']=$a['start_time'];$details['end_time']=$a['end_time'];$details['parishioner']=$a['person'];
 $stmt=$pdo->prepare("INSERT INTO parish_certificate_records(appointment_id,category,person_name,secondary_name,event_date,reference_no,details_json) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id");
 $stmt->execute([$a['id'],$kind,$person,$secondary,$a['appointment_date'],$a['reference_no'],json_encode($details,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE)]);
}
