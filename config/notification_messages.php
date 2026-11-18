<?php
declare(strict_types=1);

// config/notification_messages.php

/** Build contextual, actionable messages using saved appointment data. */
function parish_appointment_notification(PDO $pdo, array $a, string $status, ?string $adminNote=null): array {
    $q=$pdo->prepare('SELECT name FROM services WHERE id=?');
    $q->execute([(int)$a['service_id']]);
    $service=(string)($q->fetchColumn()?:'Service');
    $reference=(string)$a['reference_no'];
    $date=date('F j, Y',strtotime((string)$a['appointment_date']));
    $time=date('g:i A',strtotime((string)$a['start_time'])).'–'.date('g:i A',strtotime((string)$a['end_time']));
    $title=$service.' — '.ucfirst($status);
    $message='Your '.$service.' appointment '.$reference.' is now '.$status.'.';
    $message.="\nSchedule: ".$date.', '.$time.'.';
    $detailTables=['baptism'=>'baptism_booking_details','wedding'=>'wedding_booking_details','funeral'=>'funeral_booking_details','blessing'=>'blessing_booking_details','mass intention'=>'mass_intention_details'];
    $details=[];
    $table=$detailTables[strtolower(trim($service))]??null;
    if($table){try{$d=$pdo->prepare('SELECT * FROM `'.$table.'` WHERE appointment_id=? LIMIT 1');$d->execute([(int)$a['id']]);$details=$d->fetch(PDO::FETCH_ASSOC)?:[];}catch(PDOException $ignored){}}
    $labels=['baptism'=>['baptism_type'=>'Baptism type'],'wedding'=>['ceremony_type'=>'Ceremony'],'funeral'=>['tier'=>'Funeral tier','service_type'=>'Service type'],'blessing'=>['category'=>'Blessing type'],'mass intention'=>['intention_type'=>'Intention type']];
    foreach(($labels[strtolower(trim($service))]??[]) as $field=>$label){if(!empty($details[$field]))$message.="\n".$label.': '.str_replace(["\r","\n"],' ',(string)$details[$field]).'.';}
    $note=trim((string)$adminNote);
    if($note!=='')$message.="\nParish office note: ".$note;
    if($status==='approved'){
        $reminders=[
          'baptism'=>'Parents and godparents must attend the required pre-baptism seminar before the ceremony. Contact the parish office to confirm the seminar date, time and location.',
          'wedding'=>'Coordinate with the parish office regarding pre-marriage counseling, document verification and any remaining requirements. Wedding documents should be submitted at least 30 days before the ceremony.',
          'funeral'=>'Please coordinate the final arrangements, procession and priest availability with the parish office before the funeral.',
          'blessing'=>'Confirm the venue address, directions and transportation arrangements with the parish office before the blessing.',
          'mass intention'=>'Your intention is scheduled for the indicated Holy Mass. Please confirm any special instructions with the parish office.'
        ];
        $message.="\nNext step: ".($reminders[strtolower(trim($service))]??'Please arrive on time and contact the parish office for any required preparation.');
    }elseif($status==='rejected')$message.="\nNext step: Review the rejection reason and contact the parish office before submitting another request.";
    elseif($status==='completed')$message.="\nYour service has been marked completed. Contact the parish office if you need further assistance.";
    return [$title,$message];
}