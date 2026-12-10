<?php
declare(strict_types=1);
require '../config/db.php';require '../config/mass_schedule.php';require '../config/auth.php';require_role('parishioner','login.php');
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

/* Ensure the admin's selected parishioner action is stored in the appointment row. */
try {
    $actionColumnCheck=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointments' AND COLUMN_NAME='rejection_action'");
    $actionColumnCheck->execute();
    if((int)$actionColumnCheck->fetchColumn()===0){
        $pdo->exec("ALTER TABLE appointments ADD COLUMN rejection_action ENUM('final','comply','reschedule') NOT NULL DEFAULT 'comply' AFTER admin_note");
    }
} catch(Throwable $schemaEx) {
    error_log('Could not ensure appointments.rejection_action: '.$schemaEx->getMessage());
}
$u=current_user();$id=(int)($_GET['id']??0);$s=$pdo->prepare("SELECT a.*,s.name service_name,s.description service_description,s.duration_minutes,r.name resource_name FROM appointments a JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id WHERE a.id=? AND a.user_id=?");
$s->execute([$id,$u['id']]);
$a=$s->fetch();if(!$a){http_response_code(404);exit('Appointment not found.');}

/* Fields parishioners may correct when the parish office selects "Comply and resubmit".
   Uploaded documents and calculated/payment fields are intentionally excluded. */
$editableDetailFields = [
 'baptism_booking_details'=>[
  'child_full_name','child_dob','child_birth_place','father_full_name','mother_maiden_name',
  'parents_marriage_status','contact_number','contact_email','baptism_type',
  'principal_male_godparent','principal_female_godparent','additional_godparents'
 ],
 'wedding_booking_details'=>[
  'groom_full_name','groom_dob','groom_religion_parish','bride_full_name','bride_dob',
  'bride_religion_parish','contact_number','contact_email','ceremony_type',
  'preferred_officiant','civil_requirement'
 ],
 'funeral_booking_details'=>[
  'deceased_name','death_date','deceased_dob','deceased_address',
  'kin_name','kin_relationship','kin_phone','kin_email','tier','service_type',
  'current_location','resting_place','transport','priest'
 ],
 'blessing_booking_details'=>[
  'category','location_setting','requestor_name','contact_number','venue_address',
  'landmark','transportation','preferred_priest'
 ],
 'mass_intention_details'=>[
  'intention_type','subcategory','offered_for','person_status','requestor_name',
  'contact_number','contact_email'
 ]
];
$requiredDetailFields = [
 'baptism_booking_details'=>[
  'child_full_name','child_dob','child_birth_place','father_full_name','mother_maiden_name',
  'parents_marriage_status','contact_number','contact_email','baptism_type',
  'principal_male_godparent','principal_female_godparent'
 ],
 'wedding_booking_details'=>[
  'groom_full_name','groom_dob','groom_religion_parish','bride_full_name','bride_dob',
  'bride_religion_parish','contact_number','contact_email','ceremony_type','civil_requirement'
 ],
 'funeral_booking_details'=>[
  'deceased_name','death_date','deceased_address','kin_name',
  'kin_relationship','kin_phone','tier','service_type','current_location',
  'resting_place'
 ],
 'blessing_booking_details'=>[
  'category','location_setting','requestor_name','contact_number'
 ],
 'mass_intention_details'=>[
  'intention_type','person_status','requestor_name','contact_number','contact_email'
 ]
];

/* Make sure a status column can actually store the given values. If it is an ENUM that lacks them,
   MySQL would silently save a blank status (or fail), so extend the ENUM first. Must run outside a transaction (DDL). */
if(!function_exists('ensure_status_enum_values')){
 function ensure_status_enum_values(PDO $pdo,string $table,array $values):void{
  try{
   $q=$pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='status'");
   $q->execute([$table]);$col=$q->fetch(PDO::FETCH_ASSOC);
   if(!$col||stripos((string)$col['COLUMN_TYPE'],'enum(')!==0)return;
   preg_match_all("/'((?:[^']|'')*)'/",(string)$col['COLUMN_TYPE'],$m);
   $have=array_map(fn($v)=>str_replace("''","'",$v),$m[1]);
   $missing=array_values(array_diff($values,$have));
   if(!$missing)return;
   $list=implode(',',array_map(fn($v)=>$pdo->quote($v),array_merge($have,$missing)));
   $null=$col['IS_NULLABLE']==='YES'?'NULL':'NOT NULL';
   $def=$col['COLUMN_DEFAULT']!==null?' DEFAULT '.$pdo->quote((string)$col['COLUMN_DEFAULT']):($col['IS_NULLABLE']==='YES'?' DEFAULT NULL':'');
   $pdo->exec("ALTER TABLE `$table` MODIFY `status` ENUM($list) $null$def");
  }catch(Throwable $e){error_log("ensure_status_enum_values($table) failed: ".$e->getMessage());}
 }
}
/* Statuses meaning "admin changed the schedule, waiting for the parishioner". */
$awaitingScheduleConfirmation=['rescheduled_pending','rescheduled'];
$closedForReschedule=['scheduled_pending','resubmitted','needs_action','rejected','cancelled','completed'];
$hasRescheduleEvidence=!empty($a['previous_appointment_date'])||!empty($a['admin_reschedule_reason'])||preg_match('/reschedul/i',(string)($a['admin_note']??''))===1;

/*
 * The success redirect is generated only after the acceptance transaction commits.
 * On that return request, always hide the proposed-schedule action card so it cannot
 * remain visible underneath/after the success modal.
 */
// Show the success modal only after the acceptance POST has redirected back
// and the database confirms that the appointment is now scheduled_pending.
$justAcceptedSchedule =
    (($_GET['schedule_accepted'] ?? '') === '1')
    && ((string)$a['status'] === 'scheduled_pending');

// Show the success modal for any service or resource booking after resubmission.
$bookingResubmitted = (($_GET['booking_resubmitted'] ?? '') === '1');

$isAwaitingScheduleConfirmation = !$justAcceptedSchedule && (
    in_array((string)$a['status'],$awaitingScheduleConfirmation,true)
    || ($hasRescheduleEvidence && !in_array((string)$a['status'],$closedForReschedule,true))
);


/* Open/create messaging for this appointment. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='message_parish_office'){
 verify_csrf();
 try{
  $cs=$pdo->prepare("SELECT id FROM conversations WHERE parishioner_id=? AND appointment_id=? LIMIT 1");$cs->execute([$u['id'],$id]);$conversationId=(int)($cs->fetchColumn()?:0);
  if(!$conversationId){
   try{$ci=$pdo->prepare("INSERT INTO conversations(parishioner_id,appointment_id,subject,created_at,updated_at) VALUES(?,?,?,NOW(),NOW())");$ci->execute([$u['id'],$id,'Appointment '.$a['reference_no']]);$conversationId=(int)$pdo->lastInsertId();}
   catch(PDOException $insertEx){$cs=$pdo->prepare("SELECT id FROM conversations WHERE parishioner_id=? AND appointment_id=? LIMIT 1");$cs->execute([$u['id'],$id]);$conversationId=(int)($cs->fetchColumn()?:0);if(!$conversationId)throw $insertEx;}
  }
  redirect('messages.php?conversation='.$conversationId);
 }catch(Throwable $ex){error_log('Open parish messaging failed: '.$ex->getMessage());flash('error','Unable to open the conversation right now. Please try again.');redirect('appointment-details.php?id='.$id);}
}

/* Parishioner response to an admin-direct reschedule. */
if($_SERVER['REQUEST_METHOD']==='POST' && in_array(($_POST['action']??''),['accept_admin_reschedule','request_another_schedule'],true)){
    verify_csrf();
    if(!$isAwaitingScheduleConfirmation){
        flash('error','This schedule change is no longer waiting for confirmation.');
        redirect('appointment-details.php?id='.$id);
    }
    $response=(string)$_POST['action'];
    $acceptanceSaved = false;
    ensure_status_enum_values($pdo,'appointments',['rescheduled_pending','scheduled_pending','needs_action','resubmitted']);
    ensure_status_enum_values($pdo,'appointment_history',['rescheduled_pending','scheduled_pending','needs_action','resubmitted']);
    try{
        $pdo->beginTransaction();
        if($response==='accept_admin_reschedule'){
            // Keep this status distinct from an ordinary new booking.
            // The admin page treats scheduled_pending as awaiting final approval.
            $update=$pdo->prepare("UPDATE appointments SET status='scheduled_pending' WHERE id=? AND user_id=? AND status NOT IN ('scheduled_pending','resubmitted','needs_action','rejected','cancelled','completed')");
            $update->execute([$id,$u['id']]);
            if($update->rowCount()<1) throw new RuntimeException('The reschedule response was already processed.');
            // Verify the status really was stored (a blank status means the column rejected the value).
            $verify=$pdo->prepare("SELECT status FROM appointments WHERE id=? AND user_id=?");$verify->execute([$id,$u['id']]);
            if((string)$verify->fetchColumn()!=='scheduled_pending') throw new RuntimeException('The status could not be saved. The appointments.status column does not accept scheduled_pending.');
            $acceptedScheduleText=date('M j, Y',strtotime((string)$a['appointment_date'])).' · '.date('g:i A',strtotime((string)$a['start_time'])).' – '.date('g:i A',strtotime((string)$a['end_time']));
            $historyNote='Parishioner accepted the new schedule ('.$acceptedScheduleText.'). The appointment is awaiting final parish office approval.';
            try{ $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'scheduled_pending',?,?)")->execute([$id,$historyNote,$u['id']]); }catch(Throwable $historyEx){ error_log('Accept reschedule: history insert failed: '.$historyEx->getMessage()); }
            $notificationMessage='Appointment '.$a['reference_no'].' — the parishioner accepted the new schedule ('.$acceptedScheduleText.'). The booking is now Scheduled Pending and is ready for your approval.';
            // Notify every active admin. Fall back to a simpler query if the users table has no "status" column,
            // otherwise the admin would silently never see the acceptance.
            try{
                $pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Reschedule accepted',? FROM users WHERE role IN ('admin','super_admin') AND (status IS NULL OR status NOT IN ('inactive','disabled','suspended','deleted'))")->execute([$notificationMessage]);
            }catch(Throwable $notifyEx){
                error_log('Accept reschedule: admin notification (filtered) failed: '.$notifyEx->getMessage());
                try{ $pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Reschedule accepted',? FROM users WHERE role IN ('admin','super_admin')")->execute([$notificationMessage]); }
                catch(Throwable $notifyEx2){ error_log('Accept reschedule: admin notification failed: '.$notifyEx2->getMessage()); }
            }
            $msg='New schedule accepted. Your appointment is now awaiting parish office approval.';
        }else{
            $note=trim((string)($_POST['parishioner_response']??''));
            $update=$pdo->prepare("UPDATE appointments SET status='needs_action', rejection_action='reschedule', admin_note=? WHERE id=? AND user_id=? AND status NOT IN ('scheduled_pending','resubmitted','needs_action','rejected','cancelled','completed')");
            $update->execute(['Please select another available schedule.',$id,$u['id']]);
            if($update->rowCount()!==1) throw new RuntimeException('The reschedule response was already processed.');
            $history='Parishioner could not attend the admin-proposed schedule and requested another schedule.';
            if($note!=='') $history.=' Reason: '.$note;
            $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'needs_action',?,?)")->execute([$id,$history,$u['id']]);
            $notification='Appointment '.$a['reference_no'].' needs another schedule.';
            if($note!=='') $notification.=' Parishioner reason: '.$note;
            $pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Another schedule requested',? FROM users WHERE role='admin'")->execute([$notification]);
            $msg='Request received. Please choose another available schedule below.';
        }
        $pdo->commit();
        if($response==='accept_admin_reschedule') $acceptanceSaved = true;
        flash('success',$msg);
    }catch(Throwable $ex){
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('Parishioner appointment schedule response failed: '.$ex->getMessage());
        flash('error','Unable to save your response. Please try again. ('.$ex->getMessage().')'); /* TODO: remove the detail in parentheses once this works */
    }
    // Only show the thank-you modal after the database transaction committed.
    if($response==='accept_admin_reschedule' && $acceptanceSaved){
        // The transaction committed and the status was verified above.
        // Redirect to a GET request so refresh does not submit the acceptance again.
        redirect('appointment-details.php?id='.$id.'&schedule_accepted=1');
    }
    redirect('appointment-details.php?id='.$id.($response==='request_another_schedule'?'#action-required':''));
}

/* Parishioner corrects booking information or selects another schedule after admin action. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='resubmit_appointment'){
    verify_csrf();
    if((string)$a['status']!=='needs_action'){
        flash('error','This appointment is not currently waiting for your action.');
        redirect('appointment-details.php?id='.$id);
    }

    $mode=(string)($a['rejection_action']??'comply');
    if(!in_array($mode,['comply','reschedule'],true)) $mode='comply';
    $note=trim((string)($_POST['parishioner_response']??''));
    $newDate=trim((string)($_POST['appointment_date']??''));
    $newStart=trim((string)($_POST['start_time']??''));
    $newEnd=trim((string)($_POST['end_time']??''));

    ensure_status_enum_values($pdo,'appointments',['needs_action','resubmitted']);
    ensure_status_enum_values($pdo,'appointment_history',['needs_action','resubmitted']);

    if($mode==='reschedule'){
        $dateObject=DateTime::createFromFormat('Y-m-d',$newDate);
        if(!$dateObject || $dateObject->format('Y-m-d')!==$newDate || $newDate<date('Y-m-d')){
            flash('error','Please choose a valid future appointment date.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        if(!preg_match('/^\d{2}:\d{2}$/',$newStart) || !preg_match('/^\d{2}:\d{2}$/',$newEnd) || $newEnd<=$newStart){
            flash('error','Please choose a valid start time and an end time later than the start time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        // Apply the same service-specific scheduling rules used by book-service.php.
        $serviceKey=strtolower(trim((string)$a['service_name']));
        $weekday=(int)date('w',strtotime($newDate));
        $startClock=substr($newStart,0,5);
        $endClock=substr($newEnd,0,5);
        $duration=(int)($a['duration_minutes']??0);
        $matchingMass=null;
        $baptismType='';

        if($serviceKey==='baptism'){
            $detail=$pdo->prepare("SELECT baptism_type FROM baptism_booking_details WHERE appointment_id=? LIMIT 1");
            $detail->execute([$id]);
            $baptismType=(string)($detail->fetchColumn()?:'');
            if($newDate<date('Y-m-d',strtotime('+7 days'))){
                flash('error','Baptism must be rescheduled at least 1 week in advance.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            if($weekday===0){
                if($startClock!=='11:00'){
                    flash('error','Baptism is scheduled on Sundays after the 10:00 AM Mass, at 11:00 AM.');
                    redirect('appointment-details.php?id='.$id.'#action-required');
                }
                // Common Sunday baptism is a fixed shared session.
                if($baptismType==='Common Baptism') $duration=30;
            }elseif($startClock<'08:00' || $startClock>='17:00'){
                flash('error','Baptism from Monday to Saturday is available from 8:00 AM to before 5:00 PM.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
        }elseif($serviceKey==='blessing'){
            if($newDate<date('Y-m-d',strtotime('+2 days'))){
                flash('error','Blessing must be rescheduled at least 2 days in advance.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
        }elseif($serviceKey==='funeral'){
            $detail=$pdo->prepare("SELECT death_date FROM funeral_booking_details WHERE appointment_id=? LIMIT 1");
            $detail->execute([$id]);
            $deathDate=(string)($detail->fetchColumn()?:'');
            if($deathDate!=='' && $newDate<$deathDate){
                flash('error','The funeral booking date cannot be earlier than the date of death.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            if($weekday===0){
                if(!in_array($startClock,['12:00','13:00','14:00'],true)){
                    flash('error','Sunday funerals are scheduled at 12:00 NN, 1:00 PM, or 2:00 PM only.');
                    redirect('appointment-details.php?id='.$id.'#action-required');
                }
            }elseif($startClock<'08:00' || $startClock>='17:00'){
                flash('error','Monday to Saturday funerals are available from 8:00 AM to before 5:00 PM.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            $duration=60;
        }elseif($serviceKey==='mass intention'){
            // Parish Mass Intention timetable supplied by the parish office.
            $allowedMassTimes = $weekday===0
                ? ['06:00','08:00','10:00','15:00','17:00','19:00']
                : ($weekday===6 ? ['06:00','18:00'] : ['06:00','18:00']);
            if(!in_array($startClock,$allowedMassTimes,true)){
                flash('error','Choose a Mass Intention time from the parish Mass schedule: weekdays 6:00 AM or 6:00 PM; Saturday 6:00 AM or 6:00 PM; Sunday 6:00 AM, 8:00 AM, 10:00 AM, 3:00 PM, 5:00 PM, or 7:00 PM.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            foreach(blessing_masses_for_date($pdo,$newDate) as $mass){
                if(substr((string)$mass['start_time'],0,5)===$startClock){
                    $matchingMass=$mass;
                    break;
                }
            }
            // Use the actual configured Mass duration when available; otherwise retain
            // the appointment's existing duration rather than guessing a new one.
            if($matchingMass){
                $massDuration=(int)((strtotime($newDate.' '.$matchingMass['end_time'])-strtotime($newDate.' '.$matchingMass['start_time']))/60);
                if($massDuration>0) $duration=$massDuration;
            }
            if(new DateTimeImmutable($newDate.' '.$startClock.':00')<=new DateTimeImmutable('now')){
                flash('error','This Holy Mass has already started. Please choose an upcoming Mass.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
        }

        if($serviceKey!=='mass intention' && ($startClock<'08:00' || $startClock>='17:00')){
            flash('error','Parish service bookings are available from 8:00 AM until before 5:00 PM. Please choose an available time within this period.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        if($serviceKey!=='mass intention' && $endClock>'17:00'){
            flash('error','The service must finish by 5:00 PM. Please choose an earlier time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        if($duration<=0){
            flash('error','The service duration could not be verified. Please contact the parish office.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        $computedEnd=(new DateTimeImmutable($newDate.' '.$newStart))->modify('+'.$duration.' minutes')->format('H:i');
        if($computedEnd!==$endClock){
            flash('error','The end time must match the selected service duration. Expected end time: '.date('g:i A',strtotime($computedEnd)).'.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        if(in_array($serviceKey,['baptism','funeral'],true) && $weekday!==0 && $endClock>'17:00'){
            flash('error','The service must finish by 5:00 PM. Please choose an earlier time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }

        // Check the same parish event and Mass conflicts as initial service booking.
        if($serviceKey!=='mass intention'){
            $eventCheck=$pdo->prepare("SELECT title FROM events WHERE event_date=? AND start_time IS NOT NULL AND end_time IS NOT NULL AND start_time<? AND end_time>? ORDER BY start_time LIMIT 1");
            $eventCheck->execute([$newDate,$newEnd.':00',$newStart.':00']);
            if($event=$eventCheck->fetch()){
                flash('error','This time conflicts with the parish event '.($event['title']?:'scheduled event').'. Please choose another schedule.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            if($massConflict=mass_conflict($pdo,$newDate,$newStart.':00',$newEnd.':00')){
                flash('error','This time overlaps with '.($massConflict['title']?:'Holy Mass').'. Please choose another schedule.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
        }

        $conflict=$pdo->prepare("
            SELECT COUNT(*) FROM appointments
            WHERE id<>? AND appointment_date=? 
              AND status IN ('pending','needs_action','resubmitted','approved','scheduled_pending','rescheduled_pending','rescheduled')
              AND start_time < ? AND end_time > ?
              AND (service_id=? OR (resource_id IS NOT NULL AND resource_id=?))
        ");
        $conflict->execute([$id,$newDate,$newEnd,$newStart,$a['service_id'],$a['resource_id']]);
        if((int)$conflict->fetchColumn()>0){
            flash('error','That schedule is already occupied. Please choose another available date or time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
    }

    $detailTable = match(strtolower(trim((string)$a['service_name']))) {
        'baptism'=>'baptism_booking_details',
        'wedding'=>'wedding_booking_details',
        'funeral'=>'funeral_booking_details',
        'blessing'=>'blessing_booking_details',
        'mass intention'=>'mass_intention_details',
        default=>null
    };

    $corrections=[];
    if($mode==='comply' && $detailTable && !empty($editableDetailFields[$detailTable])){
        $allowed=$editableDetailFields[$detailTable];
        $required=$requiredDetailFields[$detailTable]??[];
        foreach($allowed as $field){
            if(!array_key_exists($field,$_POST)) continue;
            $value=trim((string)$_POST[$field]);
            if($field==='additional_godparents'){
                $names=preg_split('/[\r\n,]+/', $value) ?: [];
                $names=array_values(array_filter(array_map('trim',$names),fn($name)=>$name!==''));
                $value=$names ? json_encode($names,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null;
            }
            if(in_array($field,$required,true) && ($value===null || $value==='')){
                flash('error','Please complete all required information before resubmitting.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            // Philippine mobile numbers: exactly 11 digits and must begin with 09.
            if(in_array($field,['contact_number','kin_phone'],true)
                && !preg_match('/^09[0-9]{9}$/D',$value)){
                flash('error','Contact numbers must contain exactly 11 digits and start with 09.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }

            // Email must be valid whenever the field is provided; requiredness is handled separately.
            if(str_ends_with($field,'_email') && $value!=='' && !filter_var($value,FILTER_VALIDATE_EMAIL)){
                flash('error','Please enter a valid email address (example: name@example.com).');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }

            // Strict, field-specific character rules: allow only characters that have a
            // practical purpose for that particular type of information.
            $nameFields=['child_full_name','father_full_name','mother_maiden_name',
                'principal_male_godparent','principal_female_godparent','groom_full_name',
                'bride_full_name','kin_name','requestor_name','offered_for',
                'preferred_officiant','preferred_priest','priest','kin_relationship'];
            $addressFields=['child_birth_place','groom_religion_parish','bride_religion_parish',
                'deceased_address','current_location','venue_address','landmark','resting_place'];
            $choiceFields=['parents_marriage_status','baptism_type','ceremony_type','civil_requirement',
                'tier','service_type','category','location_setting','transportation','transport',
                'burial_time','intention_type','subcategory','person_status'];
            if($value!=='' && in_array($field,$nameFields,true)
                && !preg_match('/^[\\p{L}\\p{M}]+(?:[ .\\x27-][\\p{L}\\p{M}]+)*$/u',$value)){
                flash('error','Use letters only for '.$field.'. Spaces, periods, apostrophes, and hyphens are allowed only where needed.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            if($value!=='' && in_array($field,$addressFields,true)
                && !preg_match('/^[\\p{L}\\p{M}\\p{N}]+(?:[ .,#\\x27\\/-][\\p{L}\\p{M}\\p{N}]+)*$/u',$value)){
                flash('error','Use only letters, numbers, spaces, and necessary address punctuation for '.$field.'.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            // Blessing fields use fixed parish-approved option labels. These labels
            // intentionally contain '/', '&', and parentheses, so validate against
            // the exact options instead of the generic plain-text character rule.
            if($detailTable==='blessing_booking_details' && $field==='category'){
                $allowedBlessingCategories=['House / Residential','Business / Store / Office'];
                if(!in_array($value,$allowedBlessingCategories,true)){
                    flash('error','Please select a valid type of blessing.');
                    redirect('appointment-details.php?id='.$id.'#action-required');
                }
            } elseif($detailTable==='blessing_booking_details' && $field==='transportation'){
                $allowedBlessingTransport=[
                    'Family / Requestor will pick up and drop off priest',
                    'Priest self-drive / commute (allowance provided)'
                ];
                if($value!=='' && !in_array($value,$allowedBlessingTransport,true)){
                    flash('error','Please select a valid transportation arrangement.');
                    redirect('appointment-details.php?id='.$id.'#action-required');
                }
            } elseif($value!=='' && in_array($field,$choiceFields,true)
                && !preg_match('/^[\\p{L}\\p{M}\\p{N}]+(?:[ .\\x27\\/-][\\p{L}\\p{M}\\p{N}]+)*$/u',$value)){
                flash('error','Please remove unnecessary special characters from '.$field.'.');
                redirect('appointment-details.php?id='.$id.'#action-required');
            }
            if($field==='additional_godparents' && $value !== null && $value !== ''){
                $godparentNames=preg_split('/[\\r\\n,]+/',(string)$value) ?: [];
                foreach($godparentNames as $godparentName){
                    $godparentName=trim($godparentName);
                    if($godparentName!=='' && !preg_match('/^[\\p{L}\\p{M}]+(?:[ .\\x27-][\\p{L}\\p{M}]+)*$/u',$godparentName)){
                        flash('error','Additional godparent names may contain only letters, spaces, periods, apostrophes, and hyphens.');
                        redirect('appointment-details.php?id='.$id.'#action-required');
                    }
                }
            }
            if(in_array($field,['child_dob','groom_dob','bride_dob','death_date','deceased_dob'],true) && $value!==''){
                $dateValue=DateTime::createFromFormat('Y-m-d',$value);
                if(!$dateValue || $dateValue->format('Y-m-d')!==$value){
                    flash('error','Please enter valid dates in the booking information.');
                    redirect('appointment-details.php?id='.$id.'#action-required');
                }
            }
            $corrections[$field]=$value;
        }
        // Submitting unchanged values is allowed: the parishioner may confirm
        // that the corrected information is now satisfactory.
    }

    // Supporting documents are optional. Validate and store only when a file is selected.
    $supportingUploadPath = null;
    $supportingFile = $_FILES['supporting_file'] ?? null;
    if($supportingFile && (int)($supportingFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE){
        try {
            if((int)$supportingFile['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The supporting document could not be uploaded.');
            if((int)$supportingFile['size'] > 5 * 1024 * 1024) throw new RuntimeException('The supporting document must not exceed 5 MB.');
            $tmp = (string)$supportingFile['tmp_name'];
            if(!is_uploaded_file($tmp)) throw new RuntimeException('Invalid uploaded file.');
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($tmp);
            $allowedMimes = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if(!isset($allowedMimes[$mime])) throw new RuntimeException('Only PDF, JPG, PNG, and WEBP files are allowed.');
            $uploadDir = __DIR__ . '/../uploads/appointment_attachments';
            if(!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) throw new RuntimeException('The upload folder could not be created.');
            $fileName = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mime];
            if(!move_uploaded_file($tmp, $uploadDir . '/' . $fileName)) throw new RuntimeException('The supporting document could not be saved.');
            $supportingUploadPath = 'uploads/appointment_attachments/' . $fileName;
        } catch(Throwable $uploadEx) {
            flash('error',$uploadEx->getMessage());
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
    }

    try{
        $pdo->beginTransaction();

        if($mode==='reschedule'){
            $update=$pdo->prepare("UPDATE appointments SET appointment_date=?,start_time=?,end_time=?,status='resubmitted' WHERE id=? AND user_id=? AND status='needs_action'");
            $update->execute([$newDate,$newStart.':00',$newEnd.':00',$id,$u['id']]);
            if($update->rowCount()!==1) throw new RuntimeException('The appointment could not be rescheduled. Please reload and try again.');
        }else{
            if($detailTable && $corrections){
                $setParts=[];
                $values=[];
                foreach($corrections as $field=>$value){
                    // Field names come only from the hard-coded whitelist above.
                    $setParts[]="`$field`=?";
                    $values[]=$value;
                }
                $values[]=$id;
                $detailUpdate=$pdo->prepare("UPDATE `$detailTable` SET ".implode(', ',$setParts)." WHERE appointment_id=?");
                $detailUpdate->execute($values);
                if($detailUpdate->rowCount()===0){
                    // rowCount can be zero when submitted values are unchanged; verify row exists.
                    $exists=$pdo->prepare("SELECT COUNT(*) FROM `$detailTable` WHERE appointment_id=?");
                    $exists->execute([$id]);
                    if((int)$exists->fetchColumn()===0) throw new RuntimeException('The booking information record was not found.');
                }
            }
            $update=$pdo->prepare("UPDATE appointments SET status='resubmitted' WHERE id=? AND user_id=? AND status='needs_action'");
            $update->execute([$id,$u['id']]);
            if($update->rowCount()!==1) throw new RuntimeException('The appointment could not be resubmitted. Please reload and try again.');
        }

        // Confirm that the database stored the resubmitted status before showing success.
        $statusCheck=$pdo->prepare("SELECT status FROM appointments WHERE id=? AND user_id=? LIMIT 1");
        $statusCheck->execute([$id,$u['id']]);
        if((string)$statusCheck->fetchColumn() !== 'resubmitted') {
            throw new RuntimeException('The booking details were saved, but the resubmitted status was not stored. Check the appointments.status column values.');
        }

        if($supportingUploadPath !== null){
            $pdo->exec("CREATE TABLE IF NOT EXISTS appointment_attachments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                appointment_id INT NOT NULL,
                uploaded_by INT NOT NULL,
                file_path VARCHAR(500) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_appointment_attachments_appointment (appointment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $attachmentInsert=$pdo->prepare("INSERT INTO appointment_attachments(appointment_id,uploaded_by,file_path,original_name,mime_type) VALUES(?,?,?,?,?)");
            $attachmentInsert->execute([$id,$u['id'],$supportingUploadPath,substr(basename((string)$supportingFile['name']),0,255),$mime]);
        }

        $historyNote=$mode==='reschedule'
            ? 'Parishioner selected a new appointment date and time and resubmitted the appointment.'
            : 'Parishioner corrected the requested booking information and resubmitted the appointment.';
        if($supportingUploadPath !== null) $historyNote .= ' A supporting document was attached.';
        if($note!=='') $historyNote.=' Parishioner response: '.$note;
        $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'resubmitted',?,?)")
            ->execute([$id,$historyNote,$u['id']]);

        $notificationMessage=$mode==='reschedule'
            ? 'Appointment '.$a['reference_no'].' was resubmitted with a new schedule: '.date('F j, Y',strtotime($newDate)).' · '.date('g:i A',strtotime($newStart)).' – '.date('g:i A',strtotime($newEnd)).'. Please review the updated appointment.'
            : 'Appointment '.$a['reference_no'].' was corrected by the parishioner and resubmitted for review.';
        if($note!=='') $notificationMessage.=' Parishioner response: '.$note;
        $notify=$pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Appointment resubmitted',? FROM users WHERE role IN ('admin','super_admin')");
        $notify->execute([$notificationMessage]);

        $pdo->commit();
        flash('success',$mode==='reschedule'
            ? 'Your new date and time have been submitted successfully. The parish office will review the updated schedule.'
            : 'Your corrected booking information has been submitted successfully. The parish office will review it again.');
        redirect('appointment-details.php?id='.$id.'&booking_resubmitted=1');
    }catch(Throwable $ex){
        if($pdo->inTransaction()) $pdo->rollBack();
        if($supportingUploadPath !== null) @unlink(__DIR__ . '/../' . $supportingUploadPath);
        error_log('Parishioner appointment resubmission failed: '.$ex->getMessage());
        flash('error','Unable to resubmit the appointment. Please check the information and try again.');
    }
    redirect('appointment-details.php?id='.$id);
}

$s=$pdo->prepare("SELECT h.*,u.full_name changed_by_name FROM appointment_history h LEFT JOIN users u ON u.id=h.changed_by WHERE h.appointment_id=? ORDER BY h.created_at DESC");
$s->execute([$id]);
$history=$s->fetchAll();

/*
 * Load wedding requirement helpers without allowing accidental whitespace,
 * comments, or debug text from the config file to appear above this page.
 */
ob_start();
require_once '../config/wedding_requirements.php';
ob_end_clean();
$wedding=null;$weddingReviews=[];$uploadError='';$uploadSuccess='';
if(strtolower(trim($a['service_name']))==='wedding'){
    wedding_requirement_review_setup($pdo);
    $ws=$pdo->prepare('SELECT * FROM wedding_booking_details WHERE appointment_id=?');$ws->execute([$id]);$wedding=$ws->fetch();
    if($wedding){
        if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='upload_wedding_requirement'){
            verify_csrf();
            $field=(string)($_POST['requirement']??'');
            $allowed=wedding_requirement_fields();
            $deadline=(new DateTimeImmutable($a['appointment_date']))->modify('-30 days')->setTime(23,59,59);
            if(!isset($allowed[$field]))$uploadError='Invalid requirement.';
            elseif(in_array($a['status'],['rejected','cancelled','completed'],true))$uploadError='Documents cannot be changed for this appointment status.';
            elseif(wedding_requirement_paths($wedding[$field]??null) && (($weddingReviews[$field]['status']??'submitted')==='verified'))$uploadError='This requirement is already verified and cannot be replaced.';
            elseif(new DateTimeImmutable('now')>$deadline)$uploadError='The 30-day submission deadline has passed. Please contact the parish office.';
            else {
                $incoming=$_FILES['documents']??null;$saved=[];
                try{
                    if(!$incoming || !is_array($incoming['name']??null))throw new RuntimeException('Choose at least one file.');
                    $count=count($incoming['name']);if($count>8)throw new RuntimeException('Maximum of 8 files per upload.');
                    $total=0;
                    foreach($incoming['name'] as $i=>$name){
                        if(($incoming['error'][$i]??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)continue;
                        $total+=(int)($incoming['size'][$i]??0);
                        if($total>80*1024*1024)throw new RuntimeException('Maximum upload size is 80 MB.');
                        $one=['name'=>$name,'tmp_name'=>$incoming['tmp_name'][$i]??'','error'=>$incoming['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$incoming['size'][$i]??0];
                        $stored=secure_document_upload($one,__DIR__.'/../uploads/wedding_documents','wedding');
                        $saved[]='uploads/wedding_documents/'.$stored;
                    }
                    if(!$saved)throw new RuntimeException('Choose at least one file.');
                    $existing=(($weddingReviews[$field]['status']??'')==='needs_resubmission')?[]:wedding_requirement_paths($wedding[$field]??null);
                    if(count($existing)+count($saved)>20)throw new RuntimeException('Maximum of 20 documents per requirement.');
                    $new=json_encode(array_merge($existing,$saved),JSON_UNESCAPED_SLASHES);
                    $pdo->beginTransaction();
                    $pdo->prepare("UPDATE wedding_booking_details SET `$field`=? WHERE appointment_id=?")->execute([$new,$id]);
                    $pdo->prepare("INSERT INTO wedding_document_reviews(appointment_id,requirement,status,note) VALUES(?,?,'submitted',NULL) ON DUPLICATE KEY UPDATE status='submitted',note=NULL")->execute([$id,$field]);
                    $pdo->commit();if((($weddingReviews[$field]['status']??'')==='needs_resubmission')){foreach(wedding_requirement_paths($wedding[$field]??null) as $oldPath){/* Retain earlier submissions for administrative traceability. */}}$wedding[$field]=$new;$uploadSuccess='Documents uploaded successfully. Awaiting parish review.';
                }catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();foreach($saved as $path)@unlink(__DIR__.'/../'.$path);$uploadError=$ex->getMessage();}
            }
        }
        $weddingReviews=wedding_requirement_reviews($pdo,$id);
    }
}
$detailTable = match(strtolower(trim((string)$a['service_name']))) {
 'baptism'=>'baptism_booking_details',
 'wedding'=>'wedding_booking_details',
 'funeral'=>'funeral_booking_details',
 'blessing'=>'blessing_booking_details',
 'mass intention'=>'mass_intention_details',
 default=>null
};
$submittedDetails=[];
if($detailTable){
 try {
  $detailQuery=$pdo->prepare("SELECT * FROM `$detailTable` WHERE appointment_id=?");
  $detailQuery->execute([$id]);
  $submittedDetails=$detailQuery->fetch(PDO::FETCH_ASSOC) ?: [];
 } catch(PDOException $ignored) { $submittedDetails=[]; }
}
$detailGroups=[
 'baptism_booking_details'=>[
  'Child & parents'=>['child_full_name','child_dob','child_birth_place','father_full_name','mother_maiden_name','parents_marriage_status'],
  'Baptism & godparents'=>['baptism_type','principal_male_godparent','principal_female_godparent','additional_godparents','extra_godparent_count'],
  'Contact'=>['contact_number','contact_email']],
 'wedding_booking_details'=>[
  'Couple'=>['groom_full_name','groom_dob','groom_religion_parish','bride_full_name','bride_dob','bride_religion_parish'],
  'Ceremony'=>['ceremony_type','preferred_officiant','civil_requirement'],
  'Contact'=>['contact_number','contact_email']],
 'funeral_booking_details'=>[
  'Deceased'=>['deceased_name','death_date','deceased_dob','deceased_address'],
  'Next of kin'=>['kin_name','kin_relationship','kin_phone','kin_email'],
  'Funeral arrangements'=>['tier','service_type','current_location','resting_place','transport','priest']],
 'blessing_booking_details'=>[
  'Blessing details'=>['category','location_setting','preferred_priest'],
  'Requestor & venue'=>['requestor_name','contact_number','venue_address','landmark','transportation']],
 'mass_intention_details'=>[
  'Mass intention'=>['intention_type','subcategory','offered_for','person_status'],
  'Requestor'=>['requestor_name','contact_number','contact_email']]
];
$detailLabels=['child_dob'=>'Child’s date of birth','child_birth_place'=>'Place of birth','mother_maiden_name'=>'Mother’s maiden name','groom_dob'=>'Groom’s date of birth','bride_dob'=>'Bride’s date of birth','groom_religion_parish'=>'Groom’s religion / parish','bride_religion_parish'=>'Bride’s religion / parish','kin_phone'=>'Next of kin phone','kin_email'=>'Next of kin email','transport'=>'Transportation arrangement','tier'=>'Funeral tier','category'=>'Blessing category','offered_for'=>'Offered for','person_status'=>'Living / deceased','principal_male_godparent'=>'Principal godfather','principal_female_godparent'=>'Principal godmother'];
$statusLabel=ucwords(str_replace('_',' ',(string)$a['status']));$pageTitle='Appointment details.';$eyebrow=$a['reference_no'];?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appointment Details</title><link rel="stylesheet" href="../assets/css/style.css"></head><body>

<!-- =========================================================
     PRINT-ONLY APPOINTMENT SLIP
     This section is hidden on screen and shown only on print.
========================================================== -->
<section class="appointment-print-slip" aria-hidden="true">
  <div class="print-document">

    <header class="print-parish-header">
      <div class="print-cross">†</div>
      <h1>SAN VICENTE FERRER PARISH</h1>
      <p>Liloan, Cebu, Philippines</p>
      <div class="print-system-name">SMART PARISH MANAGEMENT SYSTEM</div>
    </header>

    <div class="print-gold-rule"></div>

    <div class="print-document-title">
      <div class="print-kicker">PARISH APPOINTMENT RECORD</div>
      <h2><?=e($a['service_name'])?></h2>
      <p>Appointment Request Slip</p>
    </div>

    <div class="print-reference">
      <span>REFERENCE NUMBER:</span>
      <strong><?=e($a['reference_no'])?></strong>
    </div>

    <section class="print-section">
      <h3>APPOINTMENT INFORMATION</h3>
      <div class="print-info-grid">
        <div class="print-field">
          <span>Service</span>
          <strong><?=e($a['service_name'])?></strong>
        </div>
        <div class="print-field">
          <span>Status</span>
          <strong><?=e(ucfirst((string)$a['status']))?></strong>
        </div>

        <div class="print-field">
          <span>Appointment Date</span>
          <strong><?=date('F j, Y',strtotime($a['appointment_date']))?></strong>
        </div>
        <div class="print-field">
          <span>Appointment Time</span>
          <strong><?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?></strong>
        </div>

        <div class="print-field">
          <span>Assigned Resource</span>
          <strong><?=e($a['resource_name']??'Not assigned')?></strong>
        </div>
        <div class="print-field">
          <span>Date Requested</span>
          <strong><?=date('F j, Y',strtotime($a['created_at']))?></strong>
        </div>
      </div>
    </section>

    <?php if($submittedDetails && isset($detailGroups[$detailTable])): ?>
      <?php foreach($detailGroups[$detailTable] as $groupName=>$fields): ?>
        <?php
          $visibleFields=[];
          foreach($fields as $field){
            if(!array_key_exists($field,$submittedDetails)) continue;
            $value=$submittedDetails[$field];
            if($value===null || trim((string)$value)==='') continue;
            $visibleFields[$field]=$value;
          }
          if(!$visibleFields) continue;
        ?>
        <section class="print-section">
          <h3><?=e(strtoupper($groupName))?></h3>
          <div class="print-info-grid">
            <?php foreach($visibleFields as $field=>$value): ?>
              <?php
                $label=$detailLabels[$field]??ucwords(str_replace('_',' ',$field));
                if(in_array($field,['child_dob','groom_dob','bride_dob','death_date','deceased_dob'],true)){
                  $timestamp=strtotime((string)$value);
                  if($timestamp) $value=date('F j, Y',$timestamp);
                }
              ?>
              <div class="print-field">
                <span><?=e($label)?></span>
                <strong><?=nl2br(e((string)$value))?></strong>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endforeach; ?>
    <?php endif; ?>

    <section class="print-section">
      <h3>PAYMENT &amp; NOTES</h3>
      <div class="print-info-grid">
        <div class="print-field">
          <span>Payment Method</span>
          <strong><?=e(ucfirst((string)($a['payment_method']??'cash')))?></strong>
        </div>
        <div class="print-field">
          <span>Payment Status</span>
          <strong><?=e(ucwords(str_replace('_',' ',(string)($a['payment_status']??'not_required'))))?></strong>
        </div>
        <?php if(!empty($a['notes'])): ?>
          <div class="print-field print-field-full">
            <span>Requestor's Notes</span>
            <strong><?=nl2br(e((string)$a['notes']))?></strong>
          </div>
        <?php endif; ?>
        <?php if(!empty($a['admin_note'])): ?>
          <div class="print-field print-field-full">
            <span>Parish Office Note</span>
            <strong><?=nl2br(e((string)$a['admin_note']))?></strong>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <div class="print-declaration">
      I certify that the information provided in this appointment request is complete and accurate to the best of my knowledge.
      This request is subject to verification, parish scheduling, and approval by the parish office.
    </div>

    <div class="print-signatures">
      <div class="print-signature">
        <div class="signature-line"></div>
        <span>Requestor's Signature</span>
      </div>
      <div class="print-signature">
        <div class="signature-line"></div>
        <span>Parish Office / Authorized Staff</span>
      </div>
    </div>

    <footer class="print-footer">
      Printed: <?=date('F j, Y')?>
    </footer>
  </div>
</section>

<?php if($justAcceptedSchedule):?>
<div class="sched-modal" id="scheduleAcceptedModal" role="dialog" aria-modal="true" aria-labelledby="scheduleAcceptedTitle"><div class="sched-modal-box" style="text-align:center"><div style="font-size:42px;color:#2e7d32;line-height:1">✓</div><h3 id="scheduleAcceptedTitle">Schedule accepted successfully</h3><p class="muted">Thank you! You accepted the new schedule for appointment <b><?=e($a['reference_no'])?></b>:</p><div class="notice"><b><?=e(date('l, F j, Y',strtotime($a['appointment_date'])))?> · <?=e(date('g:i A',strtotime($a['start_time'])))?> – <?=e(date('g:i A',strtotime($a['end_time'])))?></b></div><p class="muted">Your response has been saved successfully. The parish office has been notified. Please wait while the administrator reviews and approves your new schedule. Your appointment is currently <b>Awaiting Admin Approval</b>.</p><div class="sched-modal-actions" style="justify-content:center"><button type="button" class="btn light" data-close-modal>View appointment</button><a class="btn" href="my-appointments.php?view=services&amp;status=pending">Back to my appointments</a></div></div></div>

<?php endif?>
<?php if($bookingResubmitted):?>
<div class="sched-modal" id="bookingResubmittedSuccessModal" role="dialog" aria-modal="true" aria-labelledby="bookingResubmittedSuccessTitle">
  <div class="sched-modal-box" style="text-align:center">
    <div style="font-size:46px;color:#2e7d32;line-height:1">✓</div>
    <h3 id="bookingResubmittedSuccessTitle">Submitted successfully!</h3>
    <p class="muted">Your <?=e(!empty($a['resource_id']) ? 'resource booking' : 'appointment')?> has been resubmitted to the parish office.</p>
    <div class="notice">
      <b>Reference:</b> <?=e($a['reference_no'])?><br>
      <b><?=!empty($a['resource_id']) ? 'Resource' : 'Service'?>:</b> <?=e(!empty($a['resource_id']) ? ($a['resource_name']??$a['service_name']) : $a['service_name'])?><br>
      <b>Date:</b> <?=e(date('l, F j, Y',strtotime($a['appointment_date'])))?><br>
      <b>Time:</b> <?=e(date('g:i A',strtotime($a['start_time'])))?> – <?=e(date('g:i A',strtotime($a['end_time'])))?>
    </div>
    <p class="muted">Your corrected information has been submitted successfully and is now <b>Awaiting Admin Approval</b>. The parish office has been notified. Please wait for confirmation.</p>
    <div class="sched-modal-actions" style="justify-content:center">
      <button type="button" class="btn light" data-close-modal>View booking</button>
      <a class="btn" href="my-appointments.php?view=services&amp;status=pending">Back to my bookings</a>
    </div>
  </div>
</div>
<?php endif?>
<div class="shell"><?php include 'includes/sidebar.php'?><main class="main"><?php include 'includes/header.php'?><section class="grid two"><div class="card"><h2><?=e($a['service_name'])?></h2><p class="muted"><?=e($a['service_description'])?></p><div class="grid two"><div><small class="muted">Reference</small><p><b><?=e($a['reference_no'])?></b></p><small class="muted">Date</small><p><?=date('F j, Y',strtotime($a['appointment_date']))?></p><small class="muted">Time</small><p><?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?></p></div><div><small class="muted">Status</small><p><span class="badge <?=e($a['status'])?>"><?=e($statusLabel)?></span></p><small class="muted">Resource</small><p><?=e($a['resource_name']??'Not assigned')?></p><small class="muted">Submitted</small><p><?=date('M j, Y g:i A',strtotime($a['created_at']))?></p></div></div><hr style="border:0;border-top:1px solid var(--line)"><small class="muted">Payment</small><p><b><?=ucfirst(e($a['payment_method']??'cash'))?></b> · <?=e(str_replace('_',' ',$a['payment_status']??'not_required'))?></p><?php if(($a['payment_method']??'')==='online'&&($a['payment_status']??'')==='pending'):?><div class="notice">Your payment receipt is waiting for admin verification.</div><?php endif?><?php if(in_array($a['status'],['approved','completed'],true)):?><div class="appointment-qr-card"><div class="eyebrow">Approved appointment pass</div><h2>Present this QR / reference</h2><img class="appointment-qr" src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&amp;data=<?=rawurlencode($a['reference_no'])?>" alt="Appointment QR for <?=e($a['reference_no'])?>"><div class="qr-reference"><?=e($a['reference_no'])?></div><div class="notice"><b>Save this QR code.</b><br>Take a screenshot or save this page, then present the QR code and reference number to the parish administrator on your appointment date for confirmation.</div></div><?php endif?><?php if($a['notes']):?><hr style="border:0;border-top:1px solid var(--line)"><small class="muted">Your notes</small><p><?=nl2br(e($a['notes']))?></p><?php endif?><?php if($a['admin_note']):?><div class="notice <?= in_array($a['status'],['rejected','needs_action'],true) ? 'error' : '' ?>"><b><?= $a['status']==='needs_action' ? 'Action requested by the parish office' : ($a['status']==='rejected' ? 'Reason for rejection' : 'Parish office note') ?></b><br><?=nl2br(e($a['admin_note']))?><?php if($a['status']==='rejected'):?><br><br><span class="muted">This appointment was finally rejected. You may create a new booking from Book Service.</span><?php endif?></div><?php endif?>
<?php if($isAwaitingScheduleConfirmation):?>
<div class="card action-required-card" id="schedule-confirmation" style="margin-top:16px;border:1px solid #D4AF37;background:#FFFEFA">
  <div class="eyebrow">Schedule changed by parish office</div>
  <h2>Please confirm the new schedule</h2>
  <p><?=nl2br(e((string)($a['admin_reschedule_reason']??$a['admin_note']??'')))?></p>
  <div class="notice"><?php if(!empty($a['previous_appointment_date'])):?><b>Previous schedule</b><br><?=date('F j, Y',strtotime($a['previous_appointment_date']))?> · <?=date('g:i A',strtotime($a['previous_start_time']))?> – <?=date('g:i A',strtotime($a['previous_end_time']))?><br><br><?php endif?><b>New schedule proposed by the parish office</b><br><?=date('l, F j, Y',strtotime($a['appointment_date']))?> · <?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?></div>
  <form method="post" id="acceptScheduleForm" style="display:inline-block;margin-right:8px"><?=csrf_field()?><input type="hidden" name="action" value="accept_admin_reschedule"><button class="btn" type="button" data-open-modal="acceptScheduleModal">Accept New Schedule</button></form>
  <?php $newScheduleText=date('l, F j, Y',strtotime($a['appointment_date'])).' · '.date('g:i A',strtotime($a['start_time'])).' – '.date('g:i A',strtotime($a['end_time']));?>
  <div class="sched-modal" id="acceptScheduleModal" hidden role="dialog" aria-modal="true" aria-labelledby="acceptScheduleTitle"><div class="sched-modal-box"><h3 id="acceptScheduleTitle">Accept the new schedule?</h3><p class="muted">You are confirming this schedule proposed by the parish office:</p><div class="notice"><b><?=e($newScheduleText)?></b></div><p class="muted">Your appointment will then wait for final approval from the parish office.</p><div class="sched-modal-actions"><button type="button" class="btn light" data-close-modal>Cancel</button><button type="submit" class="btn" form="acceptScheduleForm" data-lock-on-submit>Yes, accept</button></div></div></div>
</div>
<?php endif?>

<?php if($a['status']==='needs_action'):?>
<div class="card action-required-card" id="action-required" style="margin-top:16px;border:1px solid #D4AF37;background:#FFFEFA">
  <div class="eyebrow">Action required</div>
  <?php $actionMode=(string)($a['rejection_action']??'comply'); ?>
  <?php if($actionMode==='reschedule'):?>
    <h2>Select Another Schedule</h2>
    <p class="muted">The parish office has requested a different appointment schedule. Choose a new date and time below. Your reference number will remain the same.</p>
  <?php else:?>
    <h2>Correct Your Booking Information</h2>
    <p class="muted">Please review the parish office's note, correct the information requested below, and resubmit your appointment for review.</p>
  <?php endif?>
  <?php if($a['admin_note']):?><div class="notice" style="margin-bottom:14px"><b>Parish office instructions</b><br><?=nl2br(e((string)$a['admin_note']))?></div><?php endif?>
  <form method="post" enctype="multipart/form-data" class="action-required-form" id="resubmitAppointmentForm">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="resubmit_appointment">

    <?php if($actionMode==='reschedule'):?>
      <?php
        $serviceScheduleKey=strtolower(trim((string)$a['service_name']));
        $rescheduleDuration=(int)($a['duration_minutes']??0);
        if($serviceScheduleKey==='funeral') $rescheduleDuration=60;
        if($serviceScheduleKey==='baptism'){
          $baptismTypeForForm='';
          $baptismTypeQuery=$pdo->prepare("SELECT baptism_type FROM baptism_booking_details WHERE appointment_id=? LIMIT 1");
          $baptismTypeQuery->execute([$id]);
          $baptismTypeForForm=(string)($baptismTypeQuery->fetchColumn()?:'');
          if($baptismTypeForForm==='Common Baptism') $rescheduleDuration=30;
        }
        if($rescheduleDuration<=0) $rescheduleDuration=60;
      ?>
      <div class="notice" style="margin-bottom:14px">
        <b>Current schedule</b><br>
        <?=date('F j, Y',strtotime($a['appointment_date']))?> · <?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?>
      </div>
      <div class="grid two">
        <label class="field"><b>New date *</b><input type="date" name="appointment_date" min="<?=date('Y-m-d')?>" required></label>
        <div></div>
        <label class="field"><b>New start time *</b><select name="start_time" id="rescheduleStartTime" required><option value="">Select start time</option></select></label>
        <label class="field"><b>New end time *</b><input type="time" name="end_time" id="rescheduleEndTime" readonly required></label>
      </div>
      <label class="field" style="margin-top:12px"><b>Reason / additional note (optional)</b><textarea name="parishioner_response" maxlength="1000" placeholder="Add a note for the parish office, if needed."></textarea></label>
      <script>
      (() => {
        const dateInput = document.querySelector('input[name="appointment_date"]');
        const startSelect = document.getElementById('rescheduleStartTime');
        const endInput = document.getElementById('rescheduleEndTime');
        if (!dateInput || !startSelect || !endInput) return;
        const service = <?=json_encode($serviceScheduleKey)?>;
        const duration = <?=json_encode($rescheduleDuration)?>;
        const massTimes = ['06:00','08:00','10:00','15:00','17:00','19:00'];
        const pad = n => String(n).padStart(2, '0');
        const addMinutes = (clock, mins) => {
          const [h,m] = clock.split(':').map(Number);
          const total = h * 60 + m + mins;
          return pad(Math.floor(total / 60)) + ':' + pad(total % 60);
        };
        const refreshTimes = () => {
          const date = dateInput.value;
          const previous = startSelect.value;
          startSelect.innerHTML = '<option value="">Select start time</option>';
          endInput.value = '';
          if (!date) return;
          const day = new Date(date + 'T12:00:00').getDay();
          let times = [];
          if (service === 'mass intention') {
            times = day === 0 ? massTimes : ['06:00','18:00'];
          } else if (service === 'baptism') {
            times = day === 0 ? ['11:00'] : Array.from({length:18}, (_,i) => addMinutes('08:00', i * 30));
          } else if (service === 'funeral') {
            times = day === 0 ? ['12:00','13:00','14:00'] : Array.from({length:9}, (_,i) => addMinutes('08:00', i * 60));
          } else {
            // Blessings and other regular parish services: offer 30-minute
            // start-time choices from 8:00 AM, with the service ending by 5:00 PM.
            times = Array.from({length:18}, (_,i) => addMinutes('08:00', i * 30));
          }
          times = times.filter(t => {
            const end = addMinutes(t, duration);
            if (service === 'baptism' && day === 0) return true;
            if (service === 'funeral' && day === 0) return true;
            return t >= '08:00' && t < '17:00' && end <= '17:00';
          });
          times.forEach(t => {
            const option = document.createElement('option');
            option.value = t;
            option.textContent = new Date('2000-01-01T' + t + ':00').toLocaleTimeString([], {hour:'numeric', minute:'2-digit'});
            startSelect.appendChild(option);
          });
          if (times.includes(previous)) startSelect.value = previous;
          updateEnd();
        };
        const updateEnd = () => {
          endInput.value = startSelect.value ? addMinutes(startSelect.value, duration) : '';
        };
        dateInput.addEventListener('change', refreshTimes);
        startSelect.addEventListener('change', updateEnd);
        refreshTimes();
      })();
      </script>
    <?php else:?>
      <?php
        $formTable=$detailTable??null;
        $formFields=($formTable && isset($editableDetailFields[$formTable]))?$editableDetailFields[$formTable]:[];
        $requiredFields=($formTable && isset($requiredDetailFields[$formTable]))?$requiredDetailFields[$formTable]:[];
      ?>
      <?php if($formFields):?>
        <div class="grid two">
        <?php foreach($formFields as $field):
          if(!array_key_exists($field,$submittedDetails)) continue;
          $value=(string)($submittedDetails[$field]??'');
          // For funeral corrections, show only fields the parishioner originally completed.
          // This avoids asking them to review or fill unrelated/unused funeral details.
          if($formTable==='funeral_booking_details' && trim($value)==='') continue;
          if($field==='additional_godparents' && $value!==''){
            $decoded=json_decode($value,true);
            if(is_array($decoded)) $value=implode("\n",array_map('strval',$decoded));
          }
          $label=$detailLabels[$field]??ucwords(str_replace('_',' ',$field));
          $type=in_array($field,['child_dob','groom_dob','bride_dob','death_date','deceased_dob'],true)?'date':(str_ends_with($field,'_email')?'email':(in_array($field,['contact_number','kin_phone'],true)?'tel':($field==='deceased_age'?'number':'text')));
          $isPhone=in_array($field,['contact_number','kin_phone'],true);
          $isTextarea=in_array($field,['additional_godparents','deceased_address','current_location','venue_address','landmark'],true);
          $required=in_array($field,$requiredFields,true);
        ?>
          <label class="field">
            <b><?=e($label)?><?= $required?' *':'' ?></b>
            <?php if($isTextarea):?>
              <textarea name="<?=e($field)?>" <?= $required?'required':'' ?> maxlength="5000"><?=e($value)?></textarea>
            <?php else:?>
              <input type="<?=$type?>" name="<?=e($field)?>" value="<?=e($value)?>" <?= $required?'required':'' ?>
                <?= $isPhone?'inputmode="numeric" pattern="09[0-9]{9}" minlength="11" maxlength="11" title="Enter exactly 11 digits starting with 09" oninput="this.value=this.value.replace(/[^0-9]/g,\'\').slice(0,11)"':'' ?>
                <?= str_ends_with($field,'_email')?'inputmode="email" maxlength="254"':'' ?>
                <?= $field==='deceased_age'?'min="0" max="130"':'' ?>>
            <?php endif?>
          </label>
        <?php endforeach?>
        </div>
      <?php else:?>
        <div class="notice">This appointment does not have a supported service-detail form. Please contact the parish office to correct the information.</div>
      <?php endif?>
      <label class="field" style="margin-top:12px"><b>Message to the parish office (optional)</b><textarea name="parishioner_response" maxlength="1000" placeholder="Briefly describe the corrections you made."></textarea></label>
    <?php endif?>

    <label class="field" style="margin-top:12px">
      <b>Supporting document (optional)</b>
      <input type="file" name="supporting_file" accept=".pdf,.jpg,.jpeg,.png,.webp">
      <small class="muted">Optional. PDF, JPG, PNG, or WEBP • maximum 5 MB. You may submit without attaching a file.</small>
    </label>

    <script>
    document.querySelectorAll('input[name="contact_number"], input[name="kin_phone"]').forEach(input => {
      input.addEventListener('input', () => {
        input.value = input.value.replace(/\\D/g, '').slice(0, 11);
      });
    });
    </script>

    <div class="actions" style="justify-content:flex-end;margin-top:14px">
      <button class="btn" type="submit"><?= $actionMode==='reschedule'?'Submit Another Schedule':'Save Corrections & Resubmit' ?></button>
    </div>
  </form>
</div>
<?php elseif($a['status']==='resubmitted'):?>
<div class="notice" style="margin-top:16px"><b>Resubmitted for review</b><br>Your response has been sent back to the parish office. Please wait for the administrator's next decision.</div>
<?php endif?>
<div class="actions">
<a class="btn light" href="my-appointments.php">← Back</a>
<form method="post" style="display:inline-flex;margin:0"><?=csrf_field()?><input type="hidden" name="action" value="message_parish_office"><button class="btn light" type="submit">✉ Message Parish Office</button></form>
<button class="btn" type="button" onclick="window.print()">Print slip</button>

<?php if($detailTable==='baptism_booking_details' && !empty($submittedDetails)): ?>
<a class="btn light" href="baptism-waiver.php?ref=<?=rawurlencode((string)$a['reference_no'])?>" target="_blank" rel="noopener">Print Waiver</a>
<?php endif; ?>
</div></div><div class="card"><h2>Status timeline</h2><div class="timeline"><?php foreach($history as $h):?><div class="timeline-item"><b><?=e(ucwords(str_replace('_',' ',(string)$h['status'])))?></b><div class="muted" style="font-size:12px"><?=date('M j, Y · g:i A',strtotime($h['created_at']))?></div><?php if($h['note']):?><p><?=e($h['note'])?></p><?php endif?></div><?php endforeach?></div></div></section><?php if($submittedDetails && isset($detailGroups[$detailTable])):?>
<section class="card submitted-booking-panel" style="margin-top:20px">
<h2>Submitted booking information</h2>
<p class="muted">Review the information you provided when requesting this appointment. These details are read-only; contact the parish office if a correction is needed.</p>
<div class="submitted-booking-groups">
<?php foreach($detailGroups[$detailTable] as $groupName=>$fields):?>
<div class="submitted-booking-group"><h3><?=e($groupName)?></h3><div class="submitted-booking-grid">
<?php foreach($fields as $field): if(!array_key_exists($field,$submittedDetails))continue;$value=$submittedDetails[$field];if($value===null||trim((string)$value)==='')continue;
$label=$detailLabels[$field]??ucwords(str_replace('_',' ',$field));
if(in_array($field,['child_dob','groom_dob','bride_dob','death_date','deceased_dob'],true)){$timestamp=strtotime((string)$value);if($timestamp)$value=date('F j, Y',$timestamp);}
?>
<div class="submitted-booking-field"><small class="muted"><?=e($label)?></small><div><?=nl2br(e((string)$value))?></div></div>
<?php endforeach?></div></div>
<?php endforeach?>
</div>
<?php if($detailTable==='baptism_booking_details'&&!empty($submittedDetails['psa_birth_certificate'])):?>
<p class="muted" style="margin-top:14px">Birth certificate: Submitted to the parish office.</p>
<?php endif?>
<?php if($detailTable==='funeral_booking_details'):?>
<p class="muted" style="margin-top:14px">Funeral supporting documents are available for parish office review.</p>
<?php endif?>
<?php
try {
  $attachmentTableCheck=$pdo->query("SHOW TABLES LIKE 'appointment_attachments'");
  if($attachmentTableCheck->fetchColumn()){
    $attachmentQuery=$pdo->prepare("SELECT file_path,original_name,created_at FROM appointment_attachments WHERE appointment_id=? ORDER BY created_at DESC");
    $attachmentQuery->execute([$id]);
    $appointmentAttachments=$attachmentQuery->fetchAll(PDO::FETCH_ASSOC);
  } else $appointmentAttachments=[];
} catch(Throwable $attachmentReadEx) { $appointmentAttachments=[]; }
?>
<?php if(!empty($appointmentAttachments)):?>
<div class="submitted-booking-group" style="margin-top:16px"><h3>Supporting documents</h3><?php foreach($appointmentAttachments as $attachment):?><p><a target="_blank" rel="noopener" href="../<?=e($attachment['file_path'])?>"><?=e($attachment['original_name'])?></a> <small class="muted">· <?=e(date('M j, Y g:i A',strtotime($attachment['created_at'])))?></small></p><?php endforeach?></div>
<?php endif?>
</section>
<?php endif?>
<?php if($wedding): ?>
<section class="card wedding-requirements-panel" style="margin-top:20px">
<h2>Wedding requirements</h2><p class="muted">Upload missing documents here after booking. Each requirement is reviewed by the parish office.</p>
<?php if($uploadError):?><div class="notice error"><?=e($uploadError)?></div><?php endif?>
<?php if($uploadSuccess):?><div class="notice"><?=e($uploadSuccess)?></div><?php endif?>
<?php $verified=0;$uploaded=0;$total=count(wedding_requirement_fields());foreach(wedding_requirement_fields() as $field=>$label){$has=wedding_requirement_paths($wedding[$field]??null);if($has)$uploaded++;if($has&&($weddingReviews[$field]['status']??'')==='verified')$verified++;} $canUpload=!in_array($a['status'],['rejected','cancelled','completed'],true) && new DateTimeImmutable('now') <= (new DateTimeImmutable($a['appointment_date']))->modify('-30 days')->setTime(23,59,59); ?>
<div class="wr-summary"><div><strong><?=$verified?> of <?=$total?> verified</strong><p class="muted"><?=$uploaded?> of <?=$total?> requirements uploaded</p></div><span class="wr-count"><?=round($verified/max(1,$total)*100)?>% complete</span></div>
<div class="wr-progress"><span style="width:<?=round($verified/max(1,$total)*100)?>%"></span></div>
<div class="wedding-requirements-list wr-grid">
<?php foreach(wedding_requirement_fields() as $field=>$label): $paths=wedding_requirement_paths($wedding[$field]??null);$review=$weddingReviews[$field]??null;$status=$paths?($review['status']??'submitted'):'missing';$editable=$canUpload && ($status==='missing'||$status==='needs_resubmission'); ?>
<article class="wedding-requirement-item wr-card"><div class="wedding-requirement-head"><b><?=e($label)?></b><span class="wr-status wr-<?=e($status)?>"><?=e(ucwords(str_replace('_',' ',$status)))?></span></div>
<?php if($paths):?><div class="wedding-file-links"><?php foreach($paths as $i=>$path):?><a class="btn light small" target="_blank" rel="noopener" href="../<?=e($path)?>">↗ View document <?=$i+1?></a><?php endforeach?></div><?php else:?><p class="muted wr-hint">No documents uploaded yet.</p><?php endif?>
<?php if(!empty($review['note'])):?><div class="wr-feedback"><strong>Parish office feedback</strong><p><?=nl2br(e($review['note']))?></p></div><?php endif?>
<?php if($status==='verified'):?><p class="wr-help">✓ Accepted by the parish office. No further upload needed.</p><?php elseif($status==='submitted'):?><p class="wr-help">Awaiting parish office review.</p><?php endif?>
<?php if($editable):?><form method="post" enctype="multipart/form-data" class="wedding-upload-form wr-upload"><?=csrf_field()?><input type="hidden" name="action" value="upload_wedding_requirement"><input type="hidden" name="requirement" value="<?=e($field)?>"><label for="upload-<?=e($field)?>"><?= $status==='needs_resubmission'?'Upload replacement':'Upload requirement' ?></label><input id="upload-<?=e($field)?>" type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple required><small class="muted">PDF, JPG, PNG or WEBP • up to 10 MB each</small><button class="btn small" type="submit"><?= $status==='needs_resubmission'?'Submit replacement':'Upload documents' ?></button></form><?php endif?></article>
<?php endforeach?></div>
<div class="notice">Submit requirements at least 30 days before the wedding. If the deadline has passed, coordinate directly with the parish office.</div>
</section>
<?php endif?>
<style>
.sched-modal[hidden]{display:none !important}
.sched-modal{position:fixed;inset:0;z-index:1000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(40,28,16,.55)}
.sched-modal-box{width:100%;max-width:460px;background:#fffdf8;border:1px solid #D4AF37;border-radius:18px;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.3)}
.sched-modal-box h3{margin:0 0 10px}
.sched-modal-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:18px;flex-wrap:wrap}
@media print{/* Do not globally hide modals: JavaScript opens them by removing the hidden attribute. */}
.submitted-booking-groups{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-top:20px}
.submitted-booking-group{border:1px solid var(--line);border-radius:16px;padding:20px;min-width:0;background:#fff}
.submitted-booking-group h3{font-size:18px;margin:0 0 16px}
.submitted-booking-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.submitted-booking-field{min-width:0;overflow-wrap:anywhere}
.submitted-booking-field small{display:block;margin-bottom:5px}
@media(max-width:850px){.submitted-booking-groups{grid-template-columns:1fr}.submitted-booking-grid{grid-template-columns:1fr 1fr}}
@media(max-width:480px){.submitted-booking-grid{grid-template-columns:1fr}.submitted-booking-group{padding:16px}}
@media print{.submitted-booking-panel{break-inside:avoid}}

/* =========================================================
   APPOINTMENT PRINT SLIP
========================================================= */
.appointment-print-slip{display:none}

@media print{
  @page{
    size:A4 portrait;
    margin:0;
  }

  html,body{
    width:210mm !important;
    min-height:297mm !important;
    margin:0 !important;
    padding:0 !important;
    background:#fff !important;
    -webkit-print-color-adjust:exact !important;
    print-color-adjust:exact !important;
  }

  body *{
    visibility:hidden !important;
  }

  .shell{
    display:none !important;
  }

  .appointment-print-slip,
  .appointment-print-slip *{
    visibility:visible !important;
  }

  .appointment-print-slip{
    display:block !important;
    position:absolute !important;
    inset:0 auto auto 0 !important;
    width:210mm !important;
    min-height:297mm !important;
    margin:0 !important;
    padding:0 !important;
    background:#fff !important;
    color:#2f241b !important;
    font-family:Georgia,"Times New Roman",serif !important;
  }

  .print-document{
    box-sizing:border-box !important;
    width:100% !important;
    min-height:297mm !important;
    padding:14mm 16mm 12mm !important;
    background:#fff !important;
  }

  .print-parish-header{
    text-align:center !important;
    margin:0 !important;
  }

  .print-cross{
    color:#b7861d !important;
    font-size:20px !important;
    line-height:1 !important;
    margin:0 0 4px !important;
  }

  .print-parish-header h1{
    margin:0 !important;
    color:#35271d !important;
    font-size:16px !important;
    line-height:1.15 !important;
    letter-spacing:.25px !important;
    font-weight:700 !important;
  }

  .print-parish-header p{
    margin:3px 0 0 !important;
    color:#8a651d !important;
    font-size:7px !important;
    line-height:1.2 !important;
  }

  .print-system-name{
    margin-top:6px !important;
    color:#9a741e !important;
    font-size:6px !important;
    letter-spacing:2px !important;
    font-weight:700 !important;
  }

  .print-gold-rule{
    height:1.5px !important;
    margin:10px 0 10px !important;
    background:#c99324 !important;
  }

  .print-document-title{
    text-align:center !important;
    margin-bottom:10px !important;
  }

  .print-kicker{
    color:#9b7626 !important;
    font-size:6px !important;
    letter-spacing:1.6px !important;
    font-weight:700 !important;
  }

  .print-document-title h2{
    margin:3px 0 2px !important;
    color:#35271d !important;
    font-size:16px !important;
    line-height:1.15 !important;
    font-weight:700 !important;
  }

  .print-document-title p{
    margin:0 !important;
    color:#9a6f1b !important;
    font-size:7px !important;
  }

  .print-reference{
    display:flex !important;
    align-items:baseline !important;
    gap:8px !important;
    margin:10px 0 12px !important;
    color:#2f241b !important;
    font-size:7px !important;
  }

  .print-reference span{
    color:#9a6f1b !important;
    font-size:6px !important;
    letter-spacing:.3px !important;
  }

  .print-reference strong{
    font-size:7px !important;
    overflow-wrap:anywhere !important;
  }

  .print-section{
    margin:0 0 10px !important;
    break-inside:avoid !important;
    page-break-inside:avoid !important;
  }

  .print-section h3{
    margin:0 0 7px !important;
    padding:0 0 4px !important;
    border-bottom:1px solid #c99a37 !important;
    color:#3a2b20 !important;
    font-size:9px !important;
    line-height:1.2 !important;
    letter-spacing:.2px !important;
    font-weight:500 !important;
  }

  .print-info-grid{
    display:grid !important;
    grid-template-columns:1fr 1fr !important;
    column-gap:18mm !important;
    row-gap:7px !important;
  }

  .print-field{
    min-width:0 !important;
    break-inside:avoid !important;
  }

  .print-field-full{
    grid-column:1 / -1 !important;
  }

  .print-field span{
    display:block !important;
    margin:0 0 2px !important;
    color:#a47820 !important;
    font-size:5.8px !important;
    line-height:1.2 !important;
  }

  .print-field strong{
    display:block !important;
    color:#241b15 !important;
    font-size:7px !important;
    line-height:1.35 !important;
    font-weight:700 !important;
    overflow-wrap:anywhere !important;
  }

  .print-declaration{
    margin-top:13px !important;
    padding:8px 10px !important;
    border-left:2px solid #c99528 !important;
    background:#fffaf0 !important;
    color:#4b3827 !important;
    font-size:6.5px !important;
    line-height:1.45 !important;
    break-inside:avoid !important;
  }

  .print-signatures{
    display:grid !important;
    grid-template-columns:1fr 1fr !important;
    gap:14mm !important;
    margin:18px 6mm 0 !important;
    break-inside:avoid !important;
  }

  .print-signature{
    text-align:center !important;
  }

  .signature-line{
    height:12px !important;
    border-bottom:1px solid #3c2d21 !important;
  }

  .print-signature span{
    display:block !important;
    margin-top:4px !important;
    color:#8a641d !important;
    font-size:5.8px !important;
  }

  .print-footer{
    margin-top:15px !important;
    padding-top:7px !important;
    border-top:1px solid #e2c98d !important;
    color:#9a711e !important;
    text-align:center !important;
    font-size:5.5px !important;
  }

  a[href]:after{
    content:none !important;
  }
}
</style></main></div><script>
(function(){
 var open=null;
 function show(m){if(!m)return;m.hidden=false;open=m;var f=m.querySelector('button[type=submit]');if(f)f.focus();}
 function hide(){if(open){open.hidden=true;open=null;}}
 document.addEventListener('click',function(e){
  var o=e.target.closest('[data-open-modal]');
  if(o){e.preventDefault();show(document.getElementById(o.getAttribute('data-open-modal')));return;}
  if(e.target.closest('[data-close-modal]')){var m=e.target.closest('.sched-modal');if(m){m.hidden=true;if(open===m)open=null;}return;}
  if(open&&e.target===open){hide();}
 });
 document.addEventListener('keydown',function(e){if(e.key==='Escape')hide();});

 // The server renders this modal only after the acceptance transaction commits.
 var successModal=document.getElementById('scheduleAcceptedModal');
 if(successModal){show(successModal);}
 var bookingResubmittedSuccessModal=document.getElementById('bookingResubmittedSuccessModal');
 if(bookingResubmittedSuccessModal){show(bookingResubmittedSuccessModal);}

 document.querySelectorAll('[data-lock-on-submit]').forEach(function(b){
  b.addEventListener('click',function(){setTimeout(function(){b.disabled=true;b.textContent='Saving…';},0);});
 });
})();
</script>
<script src="../assets/js/script.js"></script></body></html>
