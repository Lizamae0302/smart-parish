<?php
declare(strict_types=1);require '../config/db.php';require '../config/auth.php';require_role('admin','login.php');
$id=(int)($_GET['id']??0);
$s=$pdo->prepare("SELECT a.reference_no,a.appointment_date,a.start_time,a.end_time,a.status,u.full_name parishioner,s.name service_name,w.* FROM appointments a JOIN users u ON u.id=a.user_id JOIN services s ON s.id=a.service_id LEFT JOIN wedding_booking_details w ON w.appointment_id=a.id WHERE a.id=? AND LOWER(s.name)='wedding'");$s->execute([$id]);$w=$s->fetch();if(!$w){http_response_code(404);exit('Wedding booking details not found. Run database/migrate_wedding_booking.sql if this is an older booking.');}
require_once '../config/wedding_requirements.php';
wedding_requirement_review_setup($pdo);
$reviewError='';
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='review_requirement'){
 verify_csrf();$field=(string)($_POST['requirement']??'');$status=(string)($_POST['review_status']??'');$note=trim((string)($_POST['review_note']??''));
 if(!isset(wedding_requirement_fields()[$field])||!in_array($status,['verified','needs_resubmission'],true))$reviewError='Invalid review request.';
 elseif($status==='needs_resubmission' && $note==='')$reviewError='Please provide a reason for resubmission.';
 elseif(!wedding_requirement_paths($w[$field]??null))$reviewError='No document has been uploaded for this requirement.';
 else{
 $pdo->prepare('INSERT INTO wedding_document_reviews(appointment_id,requirement,status,note) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),note=VALUES(note)')->execute([$id,$field,$status,$note?:null]);
 $label=wedding_requirement_fields()[$field]??ucwords(str_replace('_',' ',$field));
 $message='Wedding appointment '.$w['reference_no']."\nRequirement: ".$label.'.';
 if($status==='verified')$message.="\nStatus: Verified. The parish office has accepted your submitted document.";
 else $message.="\nStatus: Needs resubmission.\nReason: ".$note."\nNext step: Open your wedding appointment details and upload a corrected document for review.";
 $owner=$pdo->prepare('SELECT user_id FROM appointments WHERE id=?');$owner->execute([$id]);$ownerId=$owner->fetchColumn();
 if($ownerId)$pdo->prepare('INSERT INTO notifications(user_id,title,message) VALUES(?,?,?)')->execute([$ownerId,$status==='verified'?'Wedding document verified':'Wedding document needs resubmission',$message]);
 header('Location: wedding-details.php?id='.$id);exit;
 }
}
$weddingReviews=wedding_requirement_reviews($pdo,$id);
function age_from_dob(?string $d):string{if(!$d)return '—';return (string)(new DateTime($d))->diff(new DateTime('today'))->y;}
$docs=['PSA Birth Certificates'=>'psa_birth_certificates','PSA CENOMAR'=>'cenomar','Baptism & Confirmation'=>'baptism_confirmation','PMC Certificate'=>'pmc_certificate','Marriage document'=>'marriage_document'];
function wedding_doc_paths(?string $value): array { if(!$value)return []; $decoded=json_decode($value,true); if(is_array($decoded))return array_values(array_filter($decoded,'is_string')); return [$value]; }
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Wedding Details</title><link rel="stylesheet" href="../assets/css/style.css"><link rel="stylesheet" href="../assets/css/admin-booking-details.css"></head><body class="booking-detail-page"><div class="shell"><?php include 'includes/sidebar.php'?><main class="main"><header class="topbar"><div><div class="eyebrow"><?=e($w['reference_no'])?></div><h1>Wedding booking details.</h1></div></header><section class="grid two"><div class="card"><h2>Couple details</h2><div class="grid two"><div><small class="muted">Groom</small><p><b><?=e($w['groom_full_name'])?></b><br><?=e($w['groom_dob'])?> · Age <?=e(age_from_dob($w['groom_dob']))?><br><?=e($w['groom_religion_parish'])?></p></div><div><small class="muted">Bride</small><p><b><?=e($w['bride_full_name'])?></b><br><?=e($w['bride_dob'])?> · Age <?=e(age_from_dob($w['bride_dob']))?><br><?=e($w['bride_religion_parish'])?></p></div></div><small class="muted">Primary contact</small><p><?=e($w['contact_number'])?> · <?=e($w['contact_email'])?></p></div><div class="card"><h2>Ceremony & schedule</h2><small class="muted">Ceremony type</small><p><b><?=e($w['ceremony_type'])?></b></p><small class="muted">Schedule</small><p><?=date('F j, Y',strtotime($w['appointment_date']))?> · <?=date('g:i A',strtotime($w['start_time']))?>–<?=date('g:i A',strtotime($w['end_time']))?></p><small class="muted">Preferred officiant</small><p><?=e($w['preferred_officiant']?:'No preference')?></p><small class="muted">Civil requirement</small><p><?=e($w['civil_requirement']==='contract'?'Civil Marriage Contract':'Civil Marriage License / Notice')?></p></div></section><section class="card wr-admin-section" style="margin-top:18px"><div class="wr-section-title"><div><h2>Submitted requirements</h2><p class="muted">Review each document individually. Parishioners are notified when you save a decision.</p></div></div>
<?php if($reviewError):?><div class="notice error"><?=e($reviewError)?></div><?php endif?>
<?php $verified=0;$submitted=0;foreach($docs as $fieldLabel=>$fieldKey){if(wedding_doc_paths($w[$fieldKey]??null)){$submitted++;if(($weddingReviews[$fieldKey]['status']??'')==='verified')$verified++;}} ?>
<div class="wr-summary"><strong><?=$verified?> of <?=count($docs)?> verified</strong><span class="wr-count"><?=$submitted?> uploaded</span></div>
<div class="wr-progress"><span style="width:<?=round($verified/count($docs)*100)?>%"></span></div>
<div class="wr-grid"><?php foreach($docs as $label=>$field):$paths=wedding_doc_paths($w[$field]??null);$review=$weddingReviews[$field]??null;$status=$paths?($review['status']??'submitted'):'missing';?><article class="wr-card"><div class="wedding-requirement-head"><b><?=e($label)?></b><span class="wr-status wr-<?=e($status)?>"><?=e(ucwords(str_replace('_',' ',$status)))?></span></div>
<?php if($paths):?><div class="wedding-file-links"><?php foreach($paths as $i=>$path):?><a class="btn light small" target="_blank" rel="noopener" href="../<?=e($path)?>">↗ Preview document <?=$i+1?></a><?php endforeach?></div>
<?php if(!empty($review['note'])):?><div class="wr-feedback"><strong>Previous review note</strong><p><?=nl2br(e($review['note']))?></p></div><?php endif?>
<form method="post" class="wr-review-form"><?=csrf_field()?><input type="hidden" name="action" value="review_requirement"><input type="hidden" name="requirement" value="<?=e($field)?>"><label>Review decision<select name="review_status" required><option value="verified" <?= $status==='verified'?'selected':'' ?>>Verify documents</option><option value="needs_resubmission" <?= $status==='needs_resubmission'?'selected':'' ?>>Request resubmission</option></select></label><label>Review note<textarea name="review_note" rows="3" maxlength="1000" placeholder="Explain any corrections required..."><?=e($review['note']??'')?></textarea></label><button class="btn small" type="submit">Save review</button></form>
<?php else:?><p class="muted wr-hint">Not uploaded yet. Awaiting parishioner submission.</p><?php endif?></article><?php endforeach?></div>
<div class="notice">Documents may be completed after the initial request, but should be submitted at least 30 days before the wedding date.</div><div class="actions"><a class="btn light" href="appointments.php">← Back to appointments</a></div></section></main></div><script src="../assets/js/script.js"></script></body></html>
