<?php
declare(strict_types=1);
require '../config/db.php';require '../config/auth.php';require_role('parishioner','login.php');
$u=current_user();$id=(int)($_GET['id']??0);$s=$pdo->prepare("SELECT a.*,s.name service_name,s.description service_description,r.name resource_name FROM appointments a JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id WHERE a.id=? AND a.user_id=?");
$s->execute([$id,$u['id']]);
$a=$s->fetch();if(!$a){http_response_code(404);exit('Appointment not found.');}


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
    if($a['status']!=='rescheduled_pending'){
        flash('error','This schedule change is no longer waiting for confirmation.');
        redirect('appointment-details.php?id='.$id);
    }
    $response=(string)$_POST['action'];
    try{
        $pdo->beginTransaction();
        if($response==='accept_admin_reschedule'){
            $update=$pdo->prepare("UPDATE appointments SET status='scheduled_pending', rejection_action=NULL WHERE id=? AND user_id=? AND status='rescheduled_pending'");
            $update->execute([$id,$u['id']]);
            if($update->rowCount()!==1) throw new RuntimeException('The reschedule response was already processed.');
            $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'scheduled_pending','Parishioner accepted the new schedule. Awaiting parish office approval.',?)")->execute([$id,$u['id']]);
            $pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Reschedule accepted',? FROM users WHERE role='admin'")->execute(['Appointment '.$a['reference_no'].' new schedule was accepted by the parishioner.']);
            $msg='New schedule accepted. It is now awaiting parish office approval.';
        }else{
            $note=trim((string)($_POST['parishioner_response']??''));
            $update=$pdo->prepare("UPDATE appointments SET status='needs_action', rejection_action='reschedule', admin_note=? WHERE id=? AND user_id=? AND status='rescheduled_pending'");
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
        $pdo->commit(); flash('success',$msg);
    }catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();flash('error','Unable to save your response. Please try again.');}
    if($response==='accept_admin_reschedule'){
        redirect('my-appointments.php?view=services&schedule_accepted=1');
    }
    redirect('appointment-details.php?id='.$id.($response==='request_another_schedule'?'#action-required':''));
}

/* Parishioner response to an admin action request. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='resubmit_appointment'){
    verify_csrf();
    if($a['status']!=='needs_action'){
        flash('error','This appointment is not currently waiting for your action.');
        redirect('appointment-details.php?id='.$id);
    }
    $mode=(string)($a['rejection_action']??'comply');
    $note=trim((string)($_POST['parishioner_response']??''));
    $newDate=trim((string)($_POST['appointment_date']??''));
    $newStart=trim((string)($_POST['start_time']??''));
    $newEnd=trim((string)($_POST['end_time']??''));

    if($mode==='reschedule'){
        if($newDate==='' || $newStart==='' || $newEnd===''){
            flash('error','Please choose a new date, start time, and end time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        if($newEnd <= $newStart){
            flash('error','End time must be later than start time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
        $conflict=$pdo->prepare("SELECT COUNT(*) FROM appointments WHERE id<>? AND appointment_date=? AND status IN ('pending','needs_action','resubmitted','approved') AND start_time < ? AND end_time > ? AND (service_id=? OR (resource_id IS NOT NULL AND resource_id=?))");
        $conflict->execute([$id,$newDate,$newEnd,$newStart,$a['service_id'],$a['resource_id']]);
        if((int)$conflict->fetchColumn()>0){
            flash('error','That schedule is already occupied. Please choose another available time.');
            redirect('appointment-details.php?id='.$id.'#action-required');
        }
    }

    $pdo->beginTransaction();
    try{
        if($mode==='reschedule'){
            $pdo->prepare("UPDATE appointments SET appointment_date=?,start_time=?,end_time=?,status='resubmitted',resubmitted_at=NOW(),resubmission_count=COALESCE(resubmission_count,0)+1 WHERE id=? AND user_id=?")
                ->execute([$newDate,$newStart,$newEnd,$id,$u['id']]);
        }else{
            $pdo->prepare("UPDATE appointments SET status='resubmitted',resubmitted_at=NOW(),resubmission_count=COALESCE(resubmission_count,0)+1 WHERE id=? AND user_id=?")
                ->execute([$id,$u['id']]);
        }
        $historyNote=$mode==='reschedule' ? 'Parishioner selected a new schedule and resubmitted the appointment.' : 'Parishioner complied with the requested action and resubmitted the appointment.';
        if($note!=='') $historyNote.=' Response: '.$note;
        $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'resubmitted',?,?)")
            ->execute([$id,$historyNote,$u['id']]);
        $pdo->prepare("INSERT INTO notifications(user_id,title,message) SELECT id,'Appointment resubmitted',? FROM users WHERE role='admin'")
            ->execute(['Appointment '.$a['reference_no'].' was resubmitted by the parishioner and is ready for review.']);
        $pdo->commit();
        flash('success','Appointment resubmitted successfully. The parish office will review it again.');
    }catch(Throwable $ex){
        if($pdo->inTransaction())$pdo->rollBack();
        flash('error','Unable to resubmit the appointment. Please try again.');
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
  'Deceased'=>['deceased_name','death_date','deceased_age','deceased_dob','deceased_address'],
  'Next of kin'=>['kin_name','kin_relationship','kin_phone','kin_email'],
  'Funeral arrangements'=>['tier','service_type','current_location','resting_place','transport','burial_time','priest']],
 'blessing_booking_details'=>[
  'Blessing details'=>['category','location_setting','preferred_priest'],
  'Requestor & venue'=>['requestor_name','contact_number','venue_address','landmark','transportation']],
 'mass_intention_details'=>[
  'Mass intention'=>['intention_type','subcategory','offered_for','person_status'],
  'Requestor'=>['requestor_name','contact_number','contact_email']]
];
$detailLabels=['child_dob'=>'Child’s date of birth','child_birth_place'=>'Place of birth','mother_maiden_name'=>'Mother’s maiden name','groom_dob'=>'Groom’s date of birth','bride_dob'=>'Bride’s date of birth','groom_religion_parish'=>'Groom’s religion / parish','bride_religion_parish'=>'Bride’s religion / parish','kin_phone'=>'Next of kin phone','kin_email'=>'Next of kin email','burial_time'=>'Procession / burial time','transport'=>'Transportation arrangement','tier'=>'Funeral tier','category'=>'Blessing category','offered_for'=>'Offered for','person_status'=>'Living / deceased','principal_male_godparent'=>'Principal godfather','principal_female_godparent'=>'Principal godmother'];
$pageTitle='Appointment details.';$eyebrow=$a['reference_no'];?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appointment Details</title><link rel="stylesheet" href="../assets/css/style.css"></head><body>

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
                if($field==='burial_time'){
                  $timestamp=strtotime((string)$value);
                  if($timestamp) $value=date('g:i A',$timestamp);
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

<div class="shell"><?php include 'includes/sidebar.php'?><main class="main"><?php include 'includes/header.php'?><section class="grid two"><div class="card"><h2><?=e($a['service_name'])?></h2><p class="muted"><?=e($a['service_description'])?></p><div class="grid two"><div><small class="muted">Reference</small><p><b><?=e($a['reference_no'])?></b></p><small class="muted">Date</small><p><?=date('F j, Y',strtotime($a['appointment_date']))?></p><small class="muted">Time</small><p><?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?></p></div><div><small class="muted">Status</small><p><span class="badge <?=e($a['status'])?>"><?=e($a['status'])?></span></p><small class="muted">Resource</small><p><?=e($a['resource_name']??'Not assigned')?></p><small class="muted">Submitted</small><p><?=date('M j, Y g:i A',strtotime($a['created_at']))?></p></div></div><hr style="border:0;border-top:1px solid var(--line)"><small class="muted">Payment</small><p><b><?=ucfirst(e($a['payment_method']??'cash'))?></b> · <?=e(str_replace('_',' ',$a['payment_status']??'not_required'))?></p><?php if(($a['payment_method']??'')==='online'&&($a['payment_status']??'')==='pending'):?><div class="notice">Your payment receipt is waiting for admin verification.</div><?php endif?><?php if(in_array($a['status'],['approved','completed'],true)):?><div class="appointment-qr-card"><div class="eyebrow">Approved appointment pass</div><h2>Present this QR / reference</h2><img class="appointment-qr" src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&amp;data=<?=rawurlencode($a['reference_no'])?>" alt="Appointment QR for <?=e($a['reference_no'])?>"><div class="qr-reference"><?=e($a['reference_no'])?></div><div class="notice"><b>Save this QR code.</b><br>Take a screenshot or save this page, then present the QR code and reference number to the parish administrator on your appointment date for confirmation.</div></div><?php endif?><?php if($a['notes']):?><hr style="border:0;border-top:1px solid var(--line)"><small class="muted">Your notes</small><p><?=nl2br(e($a['notes']))?></p><?php endif?><?php if($a['admin_note']):?><div class="notice <?= in_array($a['status'],['rejected','needs_action'],true) ? 'error' : '' ?>"><b><?= $a['status']==='needs_action' ? 'Action requested by the parish office' : ($a['status']==='rejected' ? 'Reason for rejection' : 'Parish office note') ?></b><br><?=nl2br(e($a['admin_note']))?><?php if($a['status']==='rejected'):?><br><br><span class="muted">This appointment was finally rejected. You may create a new booking from Book Service.</span><?php endif?></div><?php endif?>
<?php if($a['status']==='rescheduled_pending'):?>
<div class="card action-required-card" id="schedule-confirmation" style="margin-top:16px;border:1px solid #D4AF37;background:#FFFEFA">
  <div class="eyebrow">Schedule changed by parish office</div>
  <h2>Please confirm the new schedule</h2>
  <p><?=nl2br(e((string)($a['admin_reschedule_reason']??$a['admin_note']??'')))?></p>
  <?php if(!empty($a['previous_appointment_date'])):?><div class="notice"><b>Previous schedule</b><br><?=date('F j, Y',strtotime($a['previous_appointment_date']))?> · <?=date('g:i A',strtotime($a['previous_start_time']))?> – <?=date('g:i A',strtotime($a['previous_end_time']))?><br><br><b>New schedule</b><br><?=date('F j, Y',strtotime($a['appointment_date']))?> · <?=date('g:i A',strtotime($a['start_time']))?> – <?=date('g:i A',strtotime($a['end_time']))?></div><?php endif?>
  <form method="post" style="display:inline-block;margin-right:8px"><?=csrf_field()?><input type="hidden" name="action" value="accept_admin_reschedule"><button class="btn" type="submit">Accept New Schedule</button></form>
  <form method="post" style="margin-top:12px"><?=csrf_field()?><input type="hidden" name="action" value="request_another_schedule"><label class="field"><b>Can't attend?</b><textarea name="parishioner_response" maxlength="1000" placeholder="Tell the parish office why you need another schedule (optional)."></textarea></label><button class="btn light" type="submit" style="margin-top:10px">Request Another Schedule</button></form>
</div>
<?php endif?>

<?php if($a['status']==='needs_action'):?>
<div class="card action-required-card" id="action-required" style="margin-top:16px;border:1px solid #D4AF37;background:#FFFEFA">
  <div class="eyebrow">Action required</div>
  <h2><?= (($a['rejection_action']??'comply')==='reschedule') ? 'Choose another schedule' : 'Comply and resubmit' ?></h2>
  <p class="muted"><?= (($a['rejection_action']??'comply')==='reschedule') ? 'The parish office asked you to select a new schedule. Your reference number will stay the same.' : 'Review the parish office note above, complete the requested correction or requirement, then send this appointment back for review.' ?></p>
  <form method="post" class="action-required-form">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="resubmit_appointment">
    <?php if(($a['rejection_action']??'comply')==='reschedule'):?>
    <div class="grid two">
      <label class="field"><b>New date *</b><input type="date" name="appointment_date" min="<?=date('Y-m-d')?>" required></label>
      <div></div>
      <label class="field"><b>Start time *</b><input type="time" name="start_time" required></label>
      <label class="field"><b>End time *</b><input type="time" name="end_time" required></label>
    </div>
    <?php endif?>
    <label class="field" style="margin-top:12px"><b>Your response<?= (($a['rejection_action']??'comply')==='reschedule') ? ' (optional)' : ' *' ?></b><textarea name="parishioner_response" maxlength="1000" <?= (($a['rejection_action']??'comply')==='reschedule') ? '' : 'required' ?> placeholder="Tell the parish office what you corrected, completed, or changed."></textarea></label>
    <div class="actions" style="justify-content:flex-end;margin-top:12px"><button class="btn" type="submit">Resubmit appointment</button></div>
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
</div></div><div class="card"><h2>Status timeline</h2><div class="timeline"><?php foreach($history as $h):?><div class="timeline-item"><b><?=ucfirst(e($h['status']))?></b><div class="muted" style="font-size:12px"><?=date('M j, Y · g:i A',strtotime($h['created_at']))?></div><?php if($h['note']):?><p><?=e($h['note'])?></p><?php endif?></div><?php endforeach?></div></div></section><?php if($submittedDetails && isset($detailGroups[$detailTable])):?>
<section class="card submitted-booking-panel" style="margin-top:20px">
<h2>Submitted booking information</h2>
<p class="muted">Review the information you provided when requesting this appointment. These details are read-only; contact the parish office if a correction is needed.</p>
<div class="submitted-booking-groups">
<?php foreach($detailGroups[$detailTable] as $groupName=>$fields):?>
<div class="submitted-booking-group"><h3><?=e($groupName)?></h3><div class="submitted-booking-grid">
<?php foreach($fields as $field): if(!array_key_exists($field,$submittedDetails))continue;$value=$submittedDetails[$field];if($value===null||trim((string)$value)==='')continue;
$label=$detailLabels[$field]??ucwords(str_replace('_',' ',$field));
if(in_array($field,['child_dob','groom_dob','bride_dob','death_date','deceased_dob'],true)){$timestamp=strtotime((string)$value);if($timestamp)$value=date('F j, Y',$timestamp);}
if($field==='burial_time'){$timestamp=strtotime((string)$value);if($timestamp)$value=date('g:i A',$timestamp);}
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
</style></main></div><script src="../assets/js/script.js"></script></body></html>
