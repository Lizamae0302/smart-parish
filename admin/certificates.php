<?php
declare(strict_types=1);
require '../config/db.php';require '../config/auth.php';require_role('admin','login.php');

/* Marriage and Death/Funeral certificates were removed from this module. */
if (isset($_GET['category']) && in_array(strtolower((string)$_GET['category']), ['marriage', 'death', 'funeral'], true)) {
    header('Location: certificates.php');
    exit;
}

$kinds=['baptism'=>'Baptismal Certificate','confirmation'=>'Confirmation Certificate','permit'=>'Parish Permits'];
$subs=['baptism'=>'Sertipiko ng Binyag','confirmation'=>'Sertipiko ng Kumpil','permit'=>'Manual Permit Compiler'];
$pdo->exec("CREATE TABLE IF NOT EXISTS parish_certificate_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, appointment_id BIGINT UNSIGNED NULL UNIQUE, category VARCHAR(25) NOT NULL, person_name VARCHAR(245) NOT NULL, secondary_name VARCHAR(245) NULL, event_date DATE NULL, reference_no VARCHAR(100) NULL, details_json LONGTEXT NOT NULL, reviewed_at DATETIME NULL, reviewed_by BIGINT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(category,person_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
try{$pdo->exec("ALTER TABLE parish_certificate_records ADD COLUMN certificate_request_id BIGINT UNSIGNED NULL");}catch(PDOException $ignored){}
try{$pdo->exec("CREATE UNIQUE INDEX uq_certificate_request_record ON parish_certificate_records(certificate_request_id)");}catch(PDOException $ignored){}
require_once __DIR__.'/includes/certificate-archive.php';
require_once __DIR__.'/includes/certificate-fields.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS parish_certificate_corrections (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, record_id BIGINT UNSIGNED NOT NULL, admin_id BIGINT UNSIGNED NOT NULL, field_key VARCHAR(150) NOT NULL, old_value TEXT NULL, new_value TEXT NULL, reason TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(record_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS parish_certificate_templates (category VARCHAR(25) PRIMARY KEY, content_json LONGTEXT NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
function confirmation_template_defaults():array{return [
 'title'=>'CONFIRMATION CERTIFICATE','certify_text'=>'This is to certify that','parent_text'=>'Son/ Daughter of','and_text'=>'and','baptized_text'=>'Baptized in','baptism_date_text'=>'On the day of','day_of_text'=>'day of','confirmed_text'=>'Was CONFIRMED on the','rites_line1'=>'ACCORDING TO THE RITES OF THE','rites_line2'=>'ROMAN CATHOLIC CHURCH','by_text'=>'By','minister_name'=>'','minister_label'=>'Solemnizing Minister','sponsor_label'=>'Sponsor:','book_label'=>'Book No:','page_label'=>'Page No:','reg_label'=>'Reg. No:','purpose_label'=>'Purpose:','issued_label'=>'Date Issued:','priest_name'=>'REV. FR. MOENIL P. LAPA','priest_title'=>'Parish Priest','seal_text'=>'PARISH\nSEAL'
];}
function baptism_template_defaults():array{return [
 'title'=>'BAPTISMAL CERTIFICATE','certify_text'=>'This is to certify that','born_text'=>'Born in','born_date_text'=>'On the','day_of_text'=>'day of','child_text'=>'A child of','and_text'=>'and','resident_text'=>'Resident of','baptized_text'=>'Was BAPTIZED on the','rites_line1'=>'ACCORDING TO THE RITES OF THE','rites_line2'=>'ROMAN CATHOLIC CHURCH','by_text'=>'By','minister_name'=>'','minister_label'=>'Solemnizing Minister','sponsor_label'=>'Sponsors:','book_label'=>'Book No:','page_label'=>'Page No:','reg_label'=>'Reg. No:','purpose_label'=>'Purpose:','annotation_label'=>'Annotation:','issued_label'=>'Date Issued:','priest_name'=>'REV. FR. MOENIL P. LAPA','priest_title'=>'Parish Priest','seal_text'=>'PARISH\nSEAL'
];}
function confirmation_template(PDO $pdo):array{$defaults=confirmation_template_defaults();try{$q=$pdo->prepare("SELECT content_json FROM parish_certificate_templates WHERE category='confirmation' LIMIT 1");$q->execute();$saved=json_decode((string)($q->fetchColumn()?:''),true);if(is_array($saved))return array_merge($defaults,$saved);}catch(Throwable $ignored){}return $defaults;}
function marriage_template_defaults():array{return [
 'title'=>'MARRIAGE CERTIFICATE','intro_heading'=>'TO WHOM IT MAY CONCERN:','certify_text'=>'This is to certify that according to the records of this parish, the following persons were united in the Sacrament of Matrimony:','groom_label'=>'Groom','bride_label'=>'Bride','union_text'=>'United in the Sacrament of Matrimony','details_title'=>'Marriage Details','groom_dob_label'=>'Groom Date of Birth','bride_dob_label'=>'Bride Date of Birth','marriage_date_label'=>'Date of Marriage','marriage_place_label'=>'Place of Marriage','purpose_label'=>'Purpose:','issued_text'=>'Issued this','issued_place_text'=>'at San Vicente Ferrer Parish.','reference_label'=>'Certificate / Reference No.','priest_name'=>'REV. FR. MOENIL P. LAPA','priest_title'=>'Parish Priest'
];}
function funeral_template_defaults():array{return [
 'title'=>'DEATH / FUNERAL CERTIFICATE','intro_heading'=>'TO WHOM IT MAY CONCERN:','certify_text'=>'This is to certify that the parish record contains the following information concerning','dob_label'=>'Date of Birth','age_label'=>'Age','death_date_label'=>'Date of Death','address_label'=>'Address','burial_label'=>'Burial / Resting Place','purpose_label'=>'Purpose:','issued_text'=>'Issued this','issued_place_text'=>'at San Vicente Ferrer Parish.','reference_label'=>'Certificate / Reference No.','priest_name'=>'REV. FR. MOENIL P. LAPA','priest_title'=>'Parish Priest'
];}
function permit_template_defaults():array{return [
 'title'=>'PARISH PERMIT','intro_heading'=>'TO WHOM IT MAY CONCERN:','certify_text'=>'This is to certify and grant this permit to','address_label'=>'Address:','situation_label'=>'Situation / Circumstances','purpose_label'=>'Purpose','additional_label'=>'Additional Details','issued_text'=>'Issued this','issued_place_text'=>'at San Vicente Ferrer Parish.','reference_label'=>'Permit / Reference No.','priest_name'=>'REV. FR. MOENIL P. LAPA','priest_title'=>'Parish Priest'
];}
function certificate_template_defaults(string $category,array $kinds,array $subs):array{
 $base=[
  'display_title'=>$kinds[$category]??'Certificate',
  'display_subtitle'=>$subs[$category]??'',
  'print_heading'=>'CERTIFICATE RECORD',
  'intro_text'=>'This certifies the parish record information shown below.',
  'additional_text'=>'',
  'print_note'=>'Please present this record at the Parish Office when needed. Keep the reference number for verification and follow-up.',
  'footer_text'=>'San Vicente Ferrer Parish · Certificate Record'
 ];
 if($category==='confirmation')$base=array_merge($base,confirmation_template_defaults());
 if($category==='baptism')$base=array_merge($base,baptism_template_defaults());
 if($category==='marriage')$base=array_merge($base,marriage_template_defaults());
 if($category==='funeral')$base=array_merge($base,funeral_template_defaults());
 if($category==='permit')$base=array_merge($base,permit_template_defaults());
 return $base;
}
function certificate_template(PDO $pdo,string $category,array $kinds,array $subs):array{
 $defaults=certificate_template_defaults($category,$kinds,$subs);
 try{$q=$pdo->prepare('SELECT content_json FROM parish_certificate_templates WHERE category=? LIMIT 1');$q->execute([$category]);$saved=json_decode((string)($q->fetchColumn()?:''),true);if(is_array($saved))return array_merge($defaults,$saved);}catch(Throwable $ignored){}
 return $defaults;
}

/* ---------- Manual certificate entry helpers ---------- */
function cert_manual_date($value):?string{
 $value=trim((string)$value);
 $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
 return($d&&$d->format('Y-m-d')===$value)?$value:null;
}
function cert_sanitize_value(string $value,string $kind='text',int $max=245):string{
 $value=trim(strip_tags($value));
 $value=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u','',$value)??'';
 $value=preg_replace('/[ \t]+/u',' ',$value)??'';

 switch($kind){
  case 'name':
   // Human names: Unicode letters, spaces, apostrophes, periods and hyphens.
   $value=preg_replace("/[^\p{L}\p{M}\s.'’-]/u",'',$value)??'';
   break;
  case 'number':
   $value=preg_replace('/\D+/u','',$value)??'';
   break;
  case 'reference':
   // Registry/reference values only need letters, numbers, dash, slash and underscore.
   $value=preg_replace('/[^A-Za-z0-9_\/-]/u','',$value)??'';
   break;
  case 'place':
  case 'address':
   // Places/addresses legitimately need numbers and limited punctuation.
   $value=preg_replace("/[^\p{L}\p{M}\p{N}\s.,'’#()\/-]/u",'',$value)??'';
   break;
  case 'sponsor_list':
   // Sponsor fields may contain multiple names separated by commas only.
   // Period/apostrophe/hyphen remain allowed because they can be part of a person's name.
   $value=preg_replace("/[^\p{L}\p{M}\s.,'’\-]/u",'',$value)??'';
   break;
  case 'short_text':
   // Ordinary user-entered text: letters, numbers, spaces, comma, period, apostrophe and hyphen only.
   // Semicolon, colon, brackets, slashes, ampersands and code-like symbols are rejected.
   $value=preg_replace("/[^\p{L}\p{M}\p{N}\s.,'’-]/u",'',$value)??'';
   break;
  case 'template_text':
   // Admin certificate-template wording needs normal punctuation, but never markup/code brackets.
   $value=preg_replace("/[^\p{L}\p{M}\p{N}\s.,'’()\/&:;!?+\-]/u",'',$value)??'';
   break;
  default:
   // Generic text is intentionally strict.
   $value=preg_replace("/[^\p{L}\p{M}\p{N}\s.,'’-]/u",'',$value)??'';
 }
 return mb_substr(trim($value),0,$max);
}
function cert_field_kind(string $key):string{
 if(preg_match('/sponsor/i',$key)) return 'sponsor_list';
 if(preg_match('/(?:^|_)(?:name|father|mother|minister|priest|groom|bride|deceased)(?:_|$)/i',$key)
    || in_array($key,['person_first','person_middle','person_last','requester_name','permit_reverend_father'],true)) return 'name';
 if(preg_match('/(?:^|_)(?:book_no|page_no|reg_no|age|copies|sacrament_year)$/i',$key)) return 'number';
 if(preg_match('/reference|registry_ref/i',$key)) return 'reference';
 if(preg_match('/address|residence|place|parish|landmark/i',$key)) return 'address';
 if(preg_match('/purpose|annotation|relationship|notes|situation|additional|permit_for/i',$key)) return 'short_text';
 return 'text';
}
function cert_manual_text(string $key,int $max=245):string{
 return cert_sanitize_value((string)($_POST[$key]??''),cert_field_kind($key),$max);
}
function cert_manual_reference(string $prefix,string $date):string{
 return $prefix.'-'.str_replace('-','',$date).'-'.strtoupper(substr(bin2hex(random_bytes(3)),0,6));
}
function cert_manual_save(PDO $pdo,string $category,string $person,?string $secondary,string $eventDate,string $reference,array $details):int{
 $q=$pdo->prepare('INSERT INTO parish_certificate_records(category,person_name,secondary_name,event_date,reference_no,details_json) VALUES(?,?,?,?,?,?)');
 $q->execute([$category,$person,$secondary,$eventDate,$reference,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]);
 return (int)$pdo->lastInsertId();
}
function cert_manual_heading(int $n,string $title,string $hint):void{
 echo '<div class="permit-section-title"><span>'.$n.'</span><div><strong>'.e($title).'</strong><small>'.e($hint).'</small></div></div>';
}
function cert_manual_field(string $label,string $name,string $type='text',bool $required=false,string $value='',string $placeholder='',int $max=245,string $attrs=''):void{
 echo '<label class="confirmation-field"><span>'.e($label).($required?' <b class="required-mark">*</b>':'').'</span>'
  .'<input type="'.e($type).'" name="'.e($name).'"'.($required?' required':'')
  .(in_array($type,['date','number'],true)?'':' maxlength="'.$max.'"')
  .($type==='text'?' data-sanitize="'.e(cert_field_kind($name)).'"':'')
  .' value="'.e($value).'"'.($placeholder!==''?' placeholder="'.e($placeholder).'"':'').($attrs!==''?' '.$attrs:'').'></label>';
}

/* ---------- Auto-generated registry numbers (Baptism + Confirmation) ----------
   Reg. No. runs 1, 2, 3 ... separately for each register (baptism / confirmation).
   Page No. and Book No. are worked out from the Reg. No. using the two numbers below.
   Change them to match how your parish books are actually laid out. */
const CERT_ENTRIES_PER_PAGE=10;   // entries recorded on one register page
const CERT_PAGES_PER_BOOK=100;    // pages in one register book
function cert_registry_from_reg(int $reg):array{
 $absolutePage=intdiv($reg-1,CERT_ENTRIES_PER_PAGE)+1;     // page counted across all books
 $book=intdiv($absolutePage-1,CERT_PAGES_PER_BOOK)+1;
 $page=($absolutePage-1)%CERT_PAGES_PER_BOOK+1;            // page numbers restart at 1 in each book
 return ['book_no'=>(string)$book,'page_no'=>(string)$page,'reg_no'=>(string)$reg];
}
function cert_next_registry(PDO $pdo,string $category):array{
 $max=0;
 try{
  $q=$pdo->prepare('SELECT details_json FROM parish_certificate_records WHERE category=?');
  $q->execute([$category]);
  foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json){
   $d=json_decode((string)$json,true);if(!is_array($d))continue;
   $r=trim((string)($d['reg_no']??''));
   if($r!==''&&ctype_digit($r))$max=max($max,(int)$r);
  }
 }catch(Throwable $ignored){}
 return cert_registry_from_reg($max+1);
}
/* Fill only what the admin left blank; anything typed by the admin is kept as typed. */
function cert_registry_resolve(PDO $pdo,string $category,string $book,string $page,string $reg):array{
 $book=trim($book);$page=trim($page);$reg=trim($reg);
 $base=(ctype_digit($reg)&&(int)$reg>0)?cert_registry_from_reg((int)$reg):cert_next_registry($pdo,$category);
 if($reg==='')$reg=$base['reg_no'];
 if($page==='')$page=$base['page_no'];
 if($book==='')$book=$base['book_no'];
 return ['book_no'=>$book,'page_no'=>$page,'reg_no'=>$reg];
}
function cert_registry_lock(PDO $pdo,string $category):void{
 try{$s=$pdo->prepare('SELECT GET_LOCK(?,5)');$s->execute(['cert_registry_'.$category]);$s->fetchAll();}catch(Throwable $ignored){}
}
function cert_registry_unlock(PDO $pdo,string $category):void{
 try{$s=$pdo->prepare('SELECT RELEASE_LOCK(?)');$s->execute(['cert_registry_'.$category]);$s->fetchAll();}catch(Throwable $ignored){}
}

function cert_editable_details(PDO $pdo,array $record):array {
 $saved=json_decode((string)$record['details_json'],true);if(!is_array($saved))$saved=[];

 /* Linked certificate request:
    always load the CURRENT complete parishioner submission directly from
    certificate_requests. This makes old and new linked records display all
    request details even if their older details_json snapshot was incomplete. */
 if(!empty($record['certificate_request_id'])){
  try{
   $q=$pdo->prepare('SELECT * FROM certificate_requests WHERE id=? LIMIT 1');
   $q->execute([(int)$record['certificate_request_id']]);
   $request=$q->fetch(PDO::FETCH_ASSOC);
   if($request){
    $requestDetails=[];
    $exclude=[
     'id','user_id','category','reference_no','status','matched_record_id',
     'reviewed_by','reviewed_at','admin_note',
     'id_path','authorization_path','owner_id_path','receipt_path',
     'created_at','updated_at'
    ];
    foreach($request as $key=>$value){
     if(in_array($key,$exclude,true))continue;
     if($value===null||$value==='')continue;
     $requestDetails[$key]=$value;
    }
    /* Request values supply anything missing; saved Compiler corrections win. */
    $saved=array_merge($requestDetails,$saved);
   }
  }catch(Throwable $ignored){}
 }

 if($record['appointment_id'] && in_array($record['category'],['baptism','marriage','funeral'],true)){
  $table=['baptism'=>'baptism_booking_details','marriage'=>'wedding_booking_details','funeral'=>'funeral_booking_details'][$record['category']];
  try{$q=$pdo->prepare('SELECT * FROM '.$table.' WHERE appointment_id=?');$q->execute([$record['appointment_id']]);$source=$q->fetch(PDO::FETCH_ASSOC);if($source)$saved=array_merge($source,$saved);}catch(PDOException $ignored){}
 }
 return $saved;
}
function cert_editable_fields(array $details):array {
 /*
  * Keep the EXISTING modal design, but include the complete editable
  * certificate-request information. Internal IDs, upload paths, timestamps,
  * calculated fees and payment-system fields remain protected.
  */
 $out=[];
 $blocked=[
  'appointment_reference','service','appointment_date','start_time','end_time','parishioner',
  'reference_no','status','matched_record_id','reviewed_by','reviewed_at',
  'admin_note','id_path','authorization_path','owner_id_path','receipt_path'
 ];
 foreach($details as $key=>$value){
  if(!is_string($key)||certificate_is_private_key($key)||in_array($key,$blocked,true)||is_array($value)||is_object($value))continue;
  if(preg_match('/(?:^id$|_id$|_path$|_fee$|_count$|_amount$|^gcash_|^receipt_|^created_|^updated_)/i',$key))continue;
  $out[$key]=(string)($value??'');
 }
 return $out;
}

// Capture existing completed bookings, including those completed before this module was installed.
$completed=$pdo->query("SELECT a.id,a.reference_no,a.appointment_date,a.start_time,a.end_time,u.full_name person,s.name service_name FROM appointments a JOIN users u ON u.id=a.user_id JOIN services s ON s.id=a.service_id LEFT JOIN parish_certificate_records c ON c.appointment_id=a.id WHERE a.status='completed' AND c.id IS NULL AND LOWER(s.name) IN ('baptism','wedding','funeral')")->fetchAll();
foreach($completed as $item)capture_certificate($pdo,$item);
try{
 $requests=$pdo->query("SELECT cr.* FROM certificate_requests cr LEFT JOIN parish_certificate_records pr ON pr.certificate_request_id=cr.id WHERE pr.id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
 $add=$pdo->prepare("INSERT INTO parish_certificate_records(certificate_request_id,category,person_name,event_date,reference_no,details_json) VALUES(?,?,?,?,?,?)");
 foreach($requests as $cr){
  $person=trim(($cr['person_first']??'').' '.($cr['person_middle']??'').' '.($cr['person_last']??''));
  if($person==='')$person=(string)($cr['requester_name']??'Certificate Request');

  /* Preserve the parishioner's complete submitted request.
     Only internal/security/file-path columns are excluded. */
  $details=[];
  $exclude=[
   'id','user_id','category','reference_no','status','matched_record_id',
   'reviewed_by','reviewed_at','admin_note',
   'id_path','authorization_path','owner_id_path','receipt_path',
   'created_at','updated_at'
  ];
  foreach($cr as $key=>$value){
   if(in_array($key,$exclude,true))continue;
   if($value===null||$value==='')continue;
   $details[$key]=$value;
  }

  $add->execute([
   $cr['id'],
   $cr['category'],
   $person,
   $cr['event_date']?:null,
   $cr['reference_no'],
   json_encode($details,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)
  ]);
 }
}catch(Throwable $ignored){}

/* Repair older linked Compiler records that were created with only a few
   certificate-request fields. Existing/corrected values are never overwritten. */
try{
 $linked=$pdo->query("SELECT pr.id,pr.details_json,cr.* FROM parish_certificate_records pr JOIN certificate_requests cr ON cr.id=pr.certificate_request_id WHERE pr.certificate_request_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
 $saveMerged=$pdo->prepare('UPDATE parish_certificate_records SET details_json=? WHERE id=?');
 $exclude=[
  'id','user_id','category','reference_no','status','matched_record_id',
  'reviewed_by','reviewed_at','admin_note',
  'id_path','authorization_path','owner_id_path','receipt_path',
  'created_at','updated_at','details_json','certificate_request_id','appointment_id',
  'person_name','secondary_name'
 ];
 foreach($linked as $row){
  $saved=json_decode((string)($row['details_json']??''),true);
  if(!is_array($saved))$saved=[];
  $changed=false;
  foreach($row as $key=>$value){
   if(in_array($key,$exclude,true)||$value===null||$value==='')continue;
   if(!array_key_exists($key,$saved)||$saved[$key]===''){
    $saved[$key]=$value;
    $changed=true;
   }
  }
  if($changed)$saveMerged->execute([json_encode($saved,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),$row['id']]);
 }
}catch(Throwable $ignored){}

$u=current_user();
if($_SERVER['REQUEST_METHOD']==='POST'){
 verify_csrf();$action=$_POST['action']??'';
 if($action==='confirmation'){
  $name=cert_sanitize_value((string)($_POST['person_name']??''),'name',245);$date=(string)($_POST['event_date']??'');
  $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
  if($name===''||mb_strlen($name)>245||!$dt||$dt->format('Y-m-d')!==$date){flash('error','Enter a valid name and confirmation date.');}
  else{
   $confirmationDetails=[];
   foreach(['father_name','mother_maiden_name','baptism_place','baptism_date','minister_name','sponsor_name','book_no','page_no','reg_no','purpose','date_issued','notes'] as $field){
     $raw=(string)($_POST[$field]??'');
     $confirmationDetails[$field]=in_array($field,['baptism_date','date_issued'],true)?trim($raw):cert_sanitize_value($raw,cert_field_kind($field),$field==='notes'?1000:245);
    }
   $confirmationDetails['Recorded by']=$u['full_name']??'Admin';
   cert_registry_lock($pdo,'confirmation');
   $confirmationDetails=array_merge($confirmationDetails,cert_registry_resolve($pdo,'confirmation',$confirmationDetails['book_no'],$confirmationDetails['page_no'],$confirmationDetails['reg_no']));
   $pdo->prepare("INSERT INTO parish_certificate_records(category,person_name,event_date,details_json) VALUES('confirmation',?,?,?)")->execute([$name,$date,json_encode($confirmationDetails,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]);
   $newConfirmationId=(int)$pdo->lastInsertId();
   cert_registry_unlock($pdo,'confirmation');
   flash('success','Confirmation record saved. Book '.$confirmationDetails['book_no'].', Page '.$confirmationDetails['page_no'].', Reg. No. '.$confirmationDetails['reg_no'].'.');
   redirect('certificates.php?id='.$newConfirmationId);
  }
 }elseif($action==='baptism'){
  $name=cert_manual_text('child_full_name');
  $dob=cert_manual_date($_POST['child_dob']??'');
  $baptized=cert_manual_date($_POST['baptism_date']??'');
  $issued=cert_manual_date($_POST['date_issued']??'');
  if($name===''){flash('error','Enter the full name of the person baptized.');}
  elseif(!$dob){flash('error','Enter a valid date of birth.');}
  elseif(!$baptized){flash('error','Enter a valid baptism date.');}
  elseif(!$issued){flash('error','Enter a valid date issued.');}
  else{
   $details=[
    'child_full_name'=>$name,
    'child_dob'=>$dob,
    'child_birth_place'=>cert_manual_text('child_birth_place'),
    'father_full_name'=>cert_manual_text('father_full_name'),
    'mother_maiden_name'=>cert_manual_text('mother_maiden_name'),
    'residence'=>cert_manual_text('residence'),
    'baptism_date'=>$baptized,
    'minister_name'=>cert_manual_text('minister_name'),
    'sponsor_names'=>cert_manual_text('sponsor_names',500),
    'purpose'=>cert_manual_text('purpose'),
    'annotation'=>cert_manual_text('annotation'),
    'date_issued'=>$issued,
    'Recorded by'=>(string)($u['full_name']??'Admin')
   ];
   $ref=cert_manual_text('reference_no',100);if($ref==='')$ref=cert_manual_reference('BAPT',$baptized);
   try{
    cert_registry_lock($pdo,'baptism');
    $details=array_merge($details,cert_registry_resolve($pdo,'baptism',cert_manual_text('book_no',100),cert_manual_text('page_no',100),cert_manual_text('reg_no',100)));
    $newId=cert_manual_save($pdo,'baptism',$name,null,$baptized,$ref,$details);
    cert_registry_unlock($pdo,'baptism');
    flash('success','Baptismal certificate record saved. Book '.$details['book_no'].', Page '.$details['page_no'].', Reg. No. '.$details['reg_no'].'.');
    redirect('certificates.php?id='.$newId);
   }catch(Throwable $ex){cert_registry_unlock($pdo,'baptism');flash('error','Unable to save the record: '.$ex->getMessage());}
  }
 }elseif($action==='marriage'){
  $groom=cert_manual_text('groom_full_name');
  $bride=cert_manual_text('bride_full_name');
  $gRaw=trim((string)($_POST['groom_dob']??''));$gdob=$gRaw===''?'':cert_manual_date($gRaw);
  $bRaw=trim((string)($_POST['bride_dob']??''));$bdob=$bRaw===''?'':cert_manual_date($bRaw);
  $married=cert_manual_date($_POST['marriage_date']??'');
  $issued=cert_manual_date($_POST['date_issued']??'');
  if($groom===''||$bride===''){flash('error','Enter the full names of both the groom and the bride.');}
  elseif($gdob===null||$bdob===null){flash('error','Check the date of birth fields.');}
  elseif(!$married){flash('error','Enter a valid marriage date.');}
  elseif(!$issued){flash('error','Enter a valid date issued.');}
  else{
   $details=[
    'groom_full_name'=>$groom,
    'bride_full_name'=>$bride,
    'groom_dob'=>$gdob,
    'bride_dob'=>$bdob,
    'marriage_date'=>$married,
    'marriage_place'=>cert_manual_text('marriage_place'),
    'purpose'=>cert_manual_text('purpose'),
    'date_issued'=>$issued,
    'priest_name'=>cert_manual_text('priest_name'),
    'Recorded by'=>(string)($u['full_name']??'Admin')
   ];
   $ref=cert_manual_text('reference_no',100);if($ref==='')$ref=cert_manual_reference('MARR',$married);
   try{
    $newId=cert_manual_save($pdo,'marriage',$groom,$bride,$married,$ref,$details);
    flash('success','Marriage certificate record saved.');
    redirect('certificates.php?id='.$newId);
   }catch(Throwable $ex){flash('error','Unable to save the record: '.$ex->getMessage());}
  }
 }elseif($action==='funeral'){
  $name=cert_manual_text('deceased_name');
  $dRaw=trim((string)($_POST['date_of_birth']??''));$dob=$dRaw===''?'':cert_manual_date($dRaw);
  $death=cert_manual_date($_POST['date_of_death']??'');
  $issued=cert_manual_date($_POST['date_issued']??'');
  $age=cert_manual_text('age',3);
  if($name===''){flash('error','Enter the full name of the deceased.');}
  elseif($dob===null){flash('error','Enter a valid date of birth or leave it blank.');}
  elseif(!$death){flash('error','Enter a valid date of death.');}
  elseif($age!==''&&(!ctype_digit($age)||(int)$age>130)){flash('error','Enter a valid age (0 to 130) or leave it blank.');}
  elseif(!$issued){flash('error','Enter a valid date issued.');}
  else{
   $details=[
    'deceased_name'=>$name,
    'date_of_birth'=>$dob,
    'age'=>$age,
    'date_of_death'=>$death,
    'address'=>cert_manual_text('address'),
    'burial_place'=>cert_manual_text('burial_place'),
    'purpose'=>cert_manual_text('purpose'),
    'date_issued'=>$issued,
    'priest_name'=>cert_manual_text('priest_name'),
    'Recorded by'=>(string)($u['full_name']??'Admin')
   ];
   $ref=cert_manual_text('reference_no',100);if($ref==='')$ref=cert_manual_reference('FUNR',$death);
   try{
    $newId=cert_manual_save($pdo,'funeral',$name,null,$death,$ref,$details);
    flash('success','Death / Funeral certificate record saved.');
    redirect('certificates.php?id='.$newId);
   }catch(Throwable $ex){flash('error','Unable to save the record: '.$ex->getMessage());}
  }
 }elseif($action==='permit'){
  $name=cert_sanitize_value((string)($_POST['permit_name']??''),'name',245);
  $parish=cert_sanitize_value((string)($_POST['permit_parish']??''),'address',245);
  $parishAddress=cert_sanitize_value((string)($_POST['permit_parish_address']??''),'address',245);
  $father=cert_sanitize_value((string)($_POST['permit_reverend_father']??''),'name',245);
  $choice=trim((string)($_POST['permit_for_choice']??''));
  $otherText=cert_sanitize_value((string)($_POST['permit_for_other']??''),'short_text',245);
  $dateIssued=trim((string)($_POST['permit_date_issued']??''));
  $validUntil=trim((string)($_POST['event_date']??''));
  $priest=cert_sanitize_value((string)($_POST['permit_parish_priest']??''),'name',245);

  $services=['Baptism','Confirmation','Marriage','Funeral Mass','House Blessing','Annointing of the Sick'];
  if($choice==='others'){$permitFor=$otherText!==''?'Others: '.$otherText:'';}
  elseif(in_array($choice,$services,true)){$permitFor=$choice;}
  else{$permitFor='';}

  $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$dateIssued);
  $dv=DateTimeImmutable::createFromFormat('!Y-m-d',$validUntil);

  if($name===''||mb_strlen($name)>245){
   flash('error','Enter the full name of the person receiving the permission.');
  }elseif($parish===''||$father===''){
   flash('error','Enter the receiving parish and the Reverend Father.');
  }elseif($permitFor===''||mb_strlen($permitFor)>245){
   flash('error','Choose the service the permit is for, or type it under Others.');
  }elseif(!$dt||$dt->format('Y-m-d')!==$dateIssued){
   flash('error','Enter a valid date issued.');
  }elseif(!$dv||$dv->format('Y-m-d')!==$validUntil){
   flash('error','Enter a valid "valid until" date.');
  }else{
   $referenceNo=cert_sanitize_value((string)($_POST['reference_no']??''),'reference',100);
   if($referenceNo===''){
    $referenceNo='PERMIT-'.$dt->format('Ymd').'-'.strtoupper(substr(bin2hex(random_bytes(3)),0,6));
   }
   /* Same keys as a parishioner permit request, so it prints in the letter layout */
   $permitDetails=[
    'permit_name'=>$name,
    'permit_parish'=>$parish,
    'permit_parish_address'=>$parishAddress,
    'permit_reverend_father'=>$father,
    'permit_for'=>$permitFor,
    'permit_date_issued'=>$dateIssued,
    'event_date'=>$validUntil,
    'permit_parish_priest'=>$priest,
    'Recorded by'=>(string)($u['full_name']??'Admin')
   ];
   try{
    $q=$pdo->prepare("INSERT INTO parish_certificate_records(category,person_name,event_date,reference_no,details_json) VALUES('permit',?,?,?,?)");
    $q->execute([$name,$validUntil,$referenceNo,json_encode($permitDetails,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]);
    $newPermitId=(int)$pdo->lastInsertId();
    flash('success','Permit record saved successfully.');
    redirect('certificates.php?id='.$newPermitId);
   }catch(Throwable $ex){
    flash('error','Unable to save the permit record: '.$ex->getMessage());
   }
  }
 }elseif($action==='edit'){
  $rid=(int)($_POST['id']??0);$reason=cert_sanitize_value((string)($_POST['correction_reason']??''),'text',2000);
  $q=$pdo->prepare('SELECT * FROM parish_certificate_records WHERE id=?');$q->execute([$rid]);$target=$q->fetch(PDO::FETCH_ASSOC);
  if(!$target){flash('error','Certificate record not found.');redirect('certificates.php?id='.$rid);}
  $details=cert_editable_details($pdo,$target);$editable=cert_editable_fields($details);$incoming=$_POST['fields']??[];
  if(!is_array($incoming))$incoming=[];
  $changes=[];
  foreach($editable as $key=>$old){if(!array_key_exists($key,$incoming)||!is_string($incoming[$key]))continue;
   $new=cert_sanitize_value($incoming[$key],cert_field_kind((string)$key),1000);if(mb_strlen($new)>1000){flash('error','A correction is too long. Maximum 1000 characters per field.');redirect('certificates.php?id='.$rid);}
   if($new!==$old){$changes[$key]=[$old,$new];$details[$key]=$new;}
  }
  if(!$changes){flash('error','No changed fields were found.');redirect('certificates.php?id='.$rid);}
  $primary=['baptism'=>'child_full_name','marriage'=>'groom_full_name','funeral'=>'deceased_name'][$target['category']]??null;
  $person=$primary&&isset($details[$primary])?trim((string)$details[$primary]):(string)$target['person_name'];
  $secondary=$target['category']==='marriage'?(string)($details['bride_full_name']??$target['secondary_name']):$target['secondary_name'];
  if($person===''){flash('error','The primary record name cannot be empty.');redirect('certificates.php?id='.$rid);}
  try{$pdo->beginTransaction();
   $q=$pdo->prepare('UPDATE parish_certificate_records SET details_json=?,person_name=?,secondary_name=?,reviewed_at=NULL,reviewed_by=NULL WHERE id=?');
   $q->execute([json_encode($details,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE),$person,$secondary,$rid]);
    if(!empty($target['certificate_request_id'])){$allowed=['purpose','copies','person_first','person_middle','person_last','event_date','sacrament_year','father_name','mother_maiden_name','old_registry_ref','baptism_place','baptism_date','sponsor_names','requester_name','requester_phone','requester_email','relationship','fulfillment','delivery_address','delivery_landmark','payment_method','payment_status'];foreach($changes as $key=>$values)if(in_array($key,$allowed,true)){$sync=$pdo->prepare('UPDATE certificate_requests SET `'.$key.'`=? WHERE id=?');$sync->execute([$values[1],$target['certificate_request_id']]);}}
   $log=$pdo->prepare('INSERT INTO parish_certificate_corrections(record_id,admin_id,field_key,old_value,new_value,reason) VALUES(?,?,?,?,?,?)');
   foreach($changes as $key=>$values)$log->execute([$rid,$u['id'],$key,$values[0],$values[1],$reason]);
   $pdo->commit();flash('success','Corrections saved. This record is now Awaiting Review again.');
  }catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();flash('error','Unable to save corrections. Please try again.');}
  redirect('certificates.php?id='.$rid);
 }elseif($action==='template_certificate'){
  $templateCategory=(string)($_POST['template_category']??'');
  if(!isset($kinds[$templateCategory])){flash('error','Invalid certificate type.');redirect('certificates.php');}
  $defaults=certificate_template_defaults($templateCategory,$kinds,$subs);$incoming=$_POST['template']??[];if(!is_array($incoming))$incoming=[];$clean=[];
  foreach($defaults as $key=>$default){$value=cert_sanitize_value((string)($incoming[$key]??$default),'template_text',2000);$clean[$key]=$value;}
  $q=$pdo->prepare("INSERT INTO parish_certificate_templates(category,content_json,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE content_json=VALUES(content_json),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP");
  $q->execute([$templateCategory,json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),(int)($u['id']??0)]);
  flash('success',($kinds[$templateCategory]??'Certificate').' content updated.');
  $returnId=(int)($_POST['return_id']??0);
  if($returnId>0)redirect('certificates.php?id='.$returnId);
  redirect('certificates.php');
 }elseif($action==='review'){
  $id=(int)($_POST['id']??0);$confirmation=(string)($_POST['confirm_review']??'');if($id<1||$confirmation!=='yes'){flash('error','Please confirm that you have verified the record details.');}else{$statement=$pdo->prepare('UPDATE parish_certificate_records SET reviewed_at=NOW(),reviewed_by=? WHERE id=? AND reviewed_at IS NULL');$statement->execute([$u['id'],$id]);$link=$pdo->prepare('SELECT certificate_request_id FROM parish_certificate_records WHERE id=?');$link->execute([$id]);$linkedRequest=(int)($link->fetchColumn()?:0);if($linkedRequest>0)$pdo->prepare('UPDATE certificate_requests SET matched_record_id=? WHERE id=?')->execute([$id,$linkedRequest]);flash('success',$statement->rowCount()?'Record details verified successfully.':'This record has already been verified or is unavailable.');}
 }
 redirect('certificates.php'.(isset($_POST['category'])?'?category='.urlencode((string)$_POST['category']):''));
}
$category=(string)($_GET['category']??'');if(!isset($kinds[$category]))$category='';
$id=(int)($_GET['id']??0);
$requestId=(int)($_GET['request_id']??0);
$record=null;$corrections=[];
if($id){$s=$pdo->prepare('SELECT * FROM parish_certificate_records WHERE id=?');$s->execute([$id]);$record=$s->fetch();if(!$record){http_response_code(404);exit('Record not found.');}$q=$pdo->prepare('SELECT c.*,u.full_name admin_name FROM parish_certificate_corrections c LEFT JOIN users u ON u.id=c.admin_id WHERE c.record_id=? ORDER BY c.created_at DESC,c.id DESC');$q->execute([$id]);$corrections=$q->fetchAll(PDO::FETCH_ASSOC);}
$counts=$pdo->query('SELECT category,COUNT(*) total FROM parish_certificate_records GROUP BY category')->fetchAll(PDO::FETCH_KEY_PAIR);
$rows=[];
if($category){$s=$pdo->prepare('SELECT * FROM parish_certificate_records WHERE category=? ORDER BY created_at DESC,id DESC');$s->execute([$category]);$rows=$s->fetchAll();}
function label_key(string $key):string{
 $labels=[
  'purpose'=>'Purpose','certificate_purpose'=>'Certificate purpose','child_full_name'=>'Name of baptized','child_dob'=>'Date of birth','child_birth_place'=>'Place of birth','residence'=>'Residence','father_full_name'=>"Father's full name",'principal_male_godparent'=>'Principal male godparent','principal_female_godparent'=>'Principal female godparent',
  'copies'=>'Copies',
  'person_first'=>'First name',
  'person_middle'=>'Middle name',
  'person_last'=>'Last name',
  'event_date'=>'Record date',
  'sacrament_year'=>'Approximate sacrament year',
  'father_name'=>"Father's full name",
  'mother_maiden_name'=>"Mother's maiden name",'sponsor_names'=>'Sponsors / Godparents',
  'old_registry_ref'=>'Old registry / book reference',
  'requester_name'=>'Requester name',
  'requester_phone'=>'Requester phone',
  'requester_email'=>'Requester email',
  'relationship'=>'Relationship',
  'fulfillment'=>'Fulfillment',
  'delivery_address'=>'Delivery address',
  'delivery_landmark'=>'Delivery landmark',
  'payment_method'=>'Payment method',
  'payment_status'=>'Payment status',
   'baptism_place'=>'Baptism place','baptism_date'=>'Baptism date','minister_name'=>'Solemnizing minister','sponsor_name'=>'Sponsor','book_no'=>'Book No.','page_no'=>'Page No.','reg_no'=>'Reg. No.','date_issued'=>'Date issued','notes'=>'Registry notes','permit_type'=>'Permit type','address'=>'Address','situation'=>'Situation','additional_details'=>'Additional details','priest_name'=>'Signatory / Parish priest','priest_title'=>'Signatory title',
  'annotation'=>'Annotation','groom_full_name'=>'Groom full name','bride_full_name'=>'Bride full name','groom_dob'=>'Groom date of birth','bride_dob'=>'Bride date of birth','marriage_date'=>'Date of marriage','marriage_place'=>'Place of marriage','deceased_name'=>'Name of deceased','date_of_birth'=>'Date of birth','date_of_death'=>'Date of death','age'=>'Age','burial_place'=>'Burial / resting place',
   'permit_name'=>'Permission given to','permit_parish'=>'Receiving parish','permit_parish_address'=>'Parish address','permit_reverend_father'=>'Reverend Father','permit_for'=>'Permit for','permit_date_issued'=>'Date issued','permit_parish_priest'=>'Signatory / Parish priest'
 ];
 return $labels[$key]??ucwords(str_replace('_',' ',$key));
}

function cert_request_sections(array $details,string $category):array {
    $fullName=trim(implode(' ',array_filter([
        trim((string)($details['person_first']??'')),
        trim((string)($details['person_middle']??'')),
        trim((string)($details['person_last']??''))
    ],fn($v)=>$v!=='')));

    $sections=[
        'Record information'=>[
            "Person's full name"=>$fullName,
            'Record date'=>$details['event_date']??'',
            'Approximate sacrament year'=>$details['sacrament_year']??'',
            'Father’s full name'=>$details['father_name']??'',
            'Mother’s maiden name'=>$details['mother_maiden_name']??'',
            'Old registry / book reference'=>$details['old_registry_ref']??'',
        ],
        'Request information'=>[
            'Purpose'=>$details['purpose']??'',
            'Number of copies'=>$details['copies']??'',
            'Relationship to record owner'=>$details['relationship']??'',
        ],
        'Requester contact'=>[
            'Requester name'=>$details['requester_name']??'',
            'Contact number'=>$details['requester_phone']??'',
            'Contact email'=>$details['requester_email']??'',
        ],
        'Release / delivery'=>[
            'Fulfillment method'=>isset($details['fulfillment'])?ucfirst((string)$details['fulfillment']):'',
            'Delivery address'=>$details['delivery_address']??'',
            'Delivery landmark'=>$details['delivery_landmark']??'',
        ],
        'Payment'=>[
            'Payment method'=>isset($details['payment_method'])?ucfirst((string)$details['payment_method']):'',
            'Payment status'=>isset($details['payment_status'])?ucwords(str_replace('_',' ',(string)$details['payment_status'])):'',
        ],
    ];

    // Avoid showing the same raw fields again under "Other submitted details".
    $used=[
        'person_first','person_middle','person_last','event_date','sacrament_year',
        'father_name','mother_maiden_name','old_registry_ref','purpose','copies',
        'relationship','requester_name','requester_phone','requester_email',
        'fulfillment','delivery_address','delivery_landmark','payment_method','payment_status'
    ];

    $other=[];
    foreach($details as $key=>$value){
        if(in_array($key,$used,true)||certificate_is_private_key((string)$key)||is_array($value)||is_object($value))continue;
        if($value===null||$value==='')continue;
        if(preg_match('/(?:^id$|_id$|_path$|^created_|^updated_|matched_record|reviewed_)/i',(string)$key))continue;
        $other[label_key((string)$key)]=(string)$value;
    }
    if($other)$sections['Other submitted details']=$other;

    return $sections;
}

function confirmation_value(array $details,string $key,string $fallback=''):string {$value=trim((string)($details[$key]??''));return $value!==''?$value:$fallback;}
function confirmation_date_parts(?string $date):array {$date=trim((string)$date);if($date==='')return ['day'=>'_____','month'=>'____________','year'=>'______','full'=>'____________________'];try{$d=new DateTimeImmutable($date);return ['day'=>$d->format('jS'),'month'=>$d->format('F'),'year'=>$d->format('Y'),'full'=>$d->format('F j, Y')];}catch(Throwable $e){return ['day'=>'_____','month'=>'____________','year'=>'______','full'=>$date];}}
$certificateTemplates=[];foreach(array_keys($kinds) as $templateKey)$certificateTemplates[$templateKey]=certificate_template($pdo,$templateKey,$kinds,$subs);
$confirmationTemplate=$certificateTemplates['confirmation'];
$baptismTemplate=$certificateTemplates['baptism'];

?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Certificate Compiler</title><link rel="stylesheet" href="../assets/css/style.css"><link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Charm:wght@700&display=swap" rel="stylesheet">
<style>
.cert-review-overlay{position:fixed;inset:0;background:rgba(16,25,39,.62);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px}.cert-review-overlay[hidden]{display:none!important}.cert-review-dialog{background:#fffdf9;border-radius:20px;padding:28px;max-width:480px;width:100%;box-shadow:0 25px 70px #10192740}.cert-review-dialog h2{margin:0 0 12px}.cert-review-dialog p{line-height:1.6}.cert-review-buttons{display:flex;justify-content:flex-end;gap:10px;margin-top:22px;flex-wrap:wrap}.cert-section{margin-top:14px;break-inside:avoid}.cert-section h3{font-family:Georgia,serif;font-size:18px;margin:0 0 7px}.cert-section .cert-detail{margin-bottom:10px}.cert-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.cert-tile{display:block;padding:20px;border:1px solid #e8dfd4;border-radius:18px;background:#fffdfb;color:inherit;text-decoration:none;box-shadow:0 10px 30px #19253a0b}.cert-tile:hover{border-color:#b7a58c}.cert-symbol{display:grid;place-items:center;height:90px;background:#f2ebe1;border-radius:13px;font-size:30px;color:#172235}.cert-tile h2{margin:12px 0 5px}.cert-tile p{color:#817b75}.cert-detail{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 16px}.cert-detail div{border-bottom:1px solid #e9e1d7;padding:7px 0;overflow-wrap:anywhere;font-size:13px;line-height:1.35}.cert-detail strong{display:block;font-size:11px;color:#756f68;margin-bottom:3px}.cert-search{width:100%;padding:12px;border:1px solid #e2d7c9;border-radius:10px;margin:0}.cert-filters{display:grid;grid-template-columns:minmax(0,2fr) minmax(130px,1fr) minmax(130px,1fr) auto;gap:10px;align-items:end;background:#f7f2eb;padding:14px;border-radius:14px;margin:18px 0}.cert-filters label{display:grid;gap:6px;font-size:12px}.cert-filters select{width:100%;padding:12px;border:1px solid #e2d7c9;border-radius:10px;background:white}.cert-result-count{font-size:12px;color:#716c65;margin-bottom:10px}.cert-row{display:flex!important;align-items:center;justify-content:space-between;gap:12px;padding:15px!important;border-bottom:1px solid #e9e1d7;color:inherit;text-decoration:none;border-radius:8px}.cert-row:hover{background:#f7f2eb}.cert-row[hidden]{display:none!important}.cert-person{font-weight:700}.cert-meta{display:block;font-size:12px;color:#817b75;margin-top:5px}.cert-status{display:inline-block;padding:6px 10px;border-radius:999px;background:#eee7dc;color:#665b4c;font-size:12px;white-space:nowrap}.cert-status.reviewed{background:#e2eee6;color:#32674a}.cert-empty{padding:25px 10px;text-align:center;color:#817b75}.cert-filters button{min-height:42px}@media(max-width:700px){.cert-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.cert-search-wrap{grid-column:1/-1}.cert-row{align-items:flex-start}.cert-status{font-size:11px}}.cert-actions{display:flex;gap:10px;flex-wrap:wrap;margin:14px 0}@media(max-width:700px){.cert-grid,.cert-detail{grid-template-columns:1fr}}@media print{.sidebar,.topbar .cert-actions,.cert-actions,.no-print{display:none!important}.main{padding:0!important}.shell{display:block!important}.card{box-shadow:none!important;border:0!important}}
.cert-edit-overlay{position:fixed;inset:0;background:rgba(16,25,39,.62);z-index:9998;display:flex;justify-content:center;align-items:center;padding:20px}.cert-edit-overlay[hidden]{display:none!important}.cert-edit-dialog{background:#fffdf9;border-radius:18px;padding:24px;max-width:850px;width:100%;max-height:90vh;overflow-y:auto}.cert-edit-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.cert-edit-fields label{display:grid;gap:6px;font-size:13px}.cert-edit-fields input,.cert-edit-dialog textarea{width:100%;box-sizing:border-box;border:1px solid #dfd4c6;border-radius:9px;padding:11px;background:#fff}.cert-history{margin-top:22px}.cert-history-item{border-bottom:1px solid #e9e1d7;padding:12px 0}.cert-history-item small{color:#756f68}@media(max-width:650px){.cert-edit-fields{grid-template-columns:1fr}}@media print{.cert-history{display:none!important}}

@media(min-width:900px){.main:has(.cert-record-card){padding-left:clamp(22px,2.4vw,44px);padding-right:clamp(22px,2.4vw,44px)}}
@media(min-width:1250px){.cert-record-card .cert-detail{grid-template-columns:repeat(3,minmax(0,1fr));gap:0 20px}.cert-record-card .cert-detail div{font-size:14px;padding:10px 0}}
/* Consistent compact record review */
.cert-record-card{max-width:none;width:100%;margin-inline:0;padding:clamp(20px,2vw,32px)!important}
.cert-record-card .cert-section{border:1px solid #eae0d5;background:#fdfaf6;border-radius:15px;padding:14px 16px;margin-top:12px}
.cert-record-card .cert-section .cert-detail{margin-bottom:0}
.cert-record-card .cert-section h3{color:#172235}
@media(max-width:650px){.cert-record-card .cert-detail{grid-template-columns:1fr}}
/* =========================================
           BIBLE VERSE — EXISTING HEADER SPACE
           No additional header spacing
        ========================================= */

        .admin-dashboard-mobile .topbar .dashboard-heading {
            position: relative;
            flex: 1 1 auto;
            min-width: 0;
        }

        .admin-dashboard-mobile .dashboard-heading h1 {
            margin-bottom: 10px;
            color: #FFFEFA !important;
        }

        .admin-dashboard-mobile .dashboard-bible-verse {
            position: absolute;
            top: 100%;
            left: 0;
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 5px 7px;
            width: max-content;
            max-width: min(650px, 100%);
            margin: 0;
            padding: 0;
            background: transparent;
            border: 0;
            border-radius: 0;
            box-shadow: none;
            line-height: 1.5;
            z-index: 1;
        }

        .admin-dashboard-mobile .verse-ornament {
            color: #c49a4a;
            font-size: 14px;
            flex-shrink: 0;
        }

        .admin-dashboard-mobile .verse-quote {
            color: #bbb5b0;
            font-family: Georgia, "Times New Roman", serif;
            font-size: 14px;
            font-style: italic;
            line-height: 1.5;
        }

        .admin-dashboard-mobile .verse-reference {
            color: #8c6b36;
            font-size: 14px;
            font-weight: 600;
            white-space: nowrap;
        }

        /* Keep the original header controls in place */
        .admin-dashboard-mobile .topbar > div:last-child {
            flex-shrink: 0;
        }

        /* Small screens */
        @media (max-width: 600px) {
            .admin-dashboard-mobile .topbar .dashboard-heading {
                flex-basis: 100%;
            }

            .admin-dashboard-mobile .dashboard-bible-verse {
                position: static;
                width: auto;
                max-width: 100%;
                margin: 3px 0 0;
            }

            .admin-dashboard-mobile .verse-quote {
                font-size: 14px;
            }

            .admin-dashboard-mobile .verse-reference {
                font-size: 14px;
            }
        }
    
/* ============================================================
   SMART PARISH GOLD THEME
   Warm Ivory + Champagne Gold + Deep Brown
   ============================================================ */

:root{
    --cert-ivory:#FFF9ED;
    --cert-gold:#D4AF37;
    --cert-soft-gold:#E7CF82;
    --cert-brown:#3B2A1F;
    --cert-medium-brown:#5A4030;
    --cert-cream:#F6E8C8;
    --cert-white:#FFFEFA;
    --cert-pale-gold:#FFF4CC;
}

/* Page typography */
.admin-dashboard-mobile,
.admin-dashboard-mobile input,
.admin-dashboard-mobile select,
.admin-dashboard-mobile textarea,
.admin-dashboard-mobile button{
    font-family:Georgia,"Times New Roman",serif;
    color:var(--cert-brown);
}

.admin-dashboard-mobile .main{
    color:var(--cert-brown);
}

.admin-dashboard-mobile h1,
.admin-dashboard-mobile h2,
.admin-dashboard-mobile h3,
.admin-dashboard-mobile .cert-person{
    font-family:Georgia,"Times New Roman",serif;
    color:var(--cert-brown);
}

.admin-dashboard-mobile .muted,
.admin-dashboard-mobile .cert-meta,
.admin-dashboard-mobile .cert-result-count,
.admin-dashboard-mobile .cert-empty,
.admin-dashboard-mobile .cert-history-item small{
    color:var(--cert-medium-brown);
}

/* Cards and certificate panels */
.cert-record-card,
.cert-tile,
.admin-dashboard-mobile main > .card{
    background:var(--cert-white);
    border-color:var(--cert-soft-gold);
}

.cert-record-card .cert-section{
    border-color:var(--cert-soft-gold);
    background:var(--cert-ivory);
}

.cert-record-card .cert-section h3{
    color:var(--cert-brown);
}

.cert-detail div,
.cert-history-item,
.cert-row{
    border-color:rgba(212,175,55,.38);
}

.cert-detail strong{
    color:var(--cert-medium-brown);
}

/* Certificate category cards */
.cert-tile{
    box-shadow:0 10px 30px rgba(59,42,31,.07);
    transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease;
}

.cert-tile:hover{
    border-color:var(--cert-gold);
    box-shadow:0 14px 34px rgba(59,42,31,.11);
    transform:translateY(-2px);
}

.cert-symbol{
    background:var(--cert-cream);
    color:#95701F;
}

.cert-tile p{
    color:var(--cert-medium-brown);
}

/* Search/filter area */
.cert-filters{
    background:var(--cert-ivory);
    border:1px solid var(--cert-soft-gold);
}

.cert-filters label{
    color:var(--cert-medium-brown);
    font-weight:600;
}

.cert-search,
.cert-filters select,
.cert-edit-fields input,
.cert-edit-dialog textarea{
    border-color:var(--cert-soft-gold);
    background:var(--cert-white);
    color:var(--cert-brown);
    font-family:Georgia,"Times New Roman",serif;
}

.cert-search::placeholder,
.cert-edit-dialog textarea::placeholder{
    color:#9A806D;
}

.cert-search:focus,
.cert-filters select:focus,
.cert-edit-fields input:focus,
.cert-edit-dialog textarea:focus{
    outline:none;
    border-color:var(--cert-gold);
    box-shadow:0 0 0 3px rgba(212,175,55,.14);
}

/* Record list */
.cert-row{
    color:var(--cert-brown);
}

.cert-row:hover{
    background:var(--cert-ivory);
}

.cert-status{
    background:var(--cert-cream);
    color:#755719;
    border:1px solid var(--cert-soft-gold);
}

.cert-status.reviewed{
    background:#F4E8B7;
    color:#594217;
    border-color:var(--cert-gold);
}

/* Edit + Review modal overlays */
.cert-review-overlay,
.cert-edit-overlay{
    background:rgba(59,42,31,.38);
    backdrop-filter:blur(6px);
    -webkit-backdrop-filter:blur(6px);
}

.cert-review-dialog,
.cert-edit-dialog{
    background:var(--cert-white);
    border:1px solid var(--cert-soft-gold);
    box-shadow:0 25px 70px rgba(59,42,31,.22);
    color:var(--cert-brown);
}

.cert-review-dialog h2,
.cert-edit-dialog h2{
    color:var(--cert-brown);
    font-family:Georgia,"Times New Roman",serif;
}

.cert-review-dialog p,
.cert-edit-dialog p{
    color:var(--cert-medium-brown);
}

/* Buttons inside this certificate module */
.cert-actions .btn,
.cert-review-buttons .btn,
.cert-filters .btn,
.admin-dashboard-mobile form > .btn{
    font-family:Georgia,"Times New Roman",serif;
}

.cert-actions .btn:not(.light),
.cert-review-buttons .btn:not(.light),
.admin-dashboard-mobile form > .btn:not(.light){
    background:linear-gradient(135deg,#D4AF37,#B58B2A);
    border-color:#B58B2A;
    color:#fff;
    box-shadow:0 8px 18px rgba(149,112,31,.18);
}

.cert-actions .btn:not(.light):hover,
.cert-review-buttons .btn:not(.light):hover,
.admin-dashboard-mobile form > .btn:not(.light):hover{
    background:linear-gradient(135deg,#C9A646,#95701F);
    border-color:#95701F;
}

.cert-actions .btn.light,
.cert-review-buttons .btn.light,
.cert-filters .btn.light{
    background:var(--cert-white);
    border-color:var(--cert-soft-gold);
    color:var(--cert-brown);
}

.cert-actions .btn.light:hover,
.cert-review-buttons .btn.light:hover,
.cert-filters .btn.light:hover{
    background:var(--cert-cream);
    border-color:var(--cert-gold);
}

/* Correction history */
.cert-history h3{
    color:var(--cert-brown);
}

.cert-history-item strong{
    color:#755719;
}

/* Bible verse: use the same gold/brown family */
.admin-dashboard-mobile .verse-ornament{
    color:var(--cert-gold);
}

.admin-dashboard-mobile .verse-quote{
    color:var(--cert-medium-brown);
    font-family:Georgia,"Times New Roman",serif;
}

.admin-dashboard-mobile .verse-reference{
    color:#95701F;
}

/* Confirmation/manual record form */
.admin-dashboard-mobile label{
    color:var(--cert-medium-brown);
}

.admin-dashboard-mobile input,
.admin-dashboard-mobile textarea,
.admin-dashboard-mobile select{
    accent-color:var(--cert-gold);
}

/* Mobile modal polish */
@media(max-width:650px){
    .cert-review-dialog,
    .cert-edit-dialog{
        border-radius:18px;
    }

    .cert-review-buttons .btn{
        flex:1 1 140px;
    }
}

/* ============================================================
   CONFIRMATION CERTIFICATE — POLISHED RECORD LIST + FORM
   ============================================================ */
.cert-category-card{
    padding:clamp(22px,2.4vw,34px)!important;
    border:1px solid var(--cert-soft-gold)!important;
    border-radius:24px!important;
    background:var(--cert-white)!important;
    box-shadow:0 14px 38px rgba(59,42,31,.07)!important;
}
.cert-category-card > h2{
    margin:0 0 8px;
    font-size:clamp(26px,2.2vw,34px);
    line-height:1.15;
}
.cert-category-card > .muted{margin:0 0 22px;font-size:16px}
.cert-category-card .cert-filters{
    grid-template-columns:minmax(240px,2fr) minmax(180px,1fr) minmax(180px,1fr) auto;
    gap:12px;
    padding:16px;
    margin:0 0 18px;
    border-radius:16px;
    background:linear-gradient(180deg,#FFF9ED 0%,#FFF6E4 100%);
}
.cert-category-card .cert-filters label{gap:7px;font-size:13px;font-weight:700}
.cert-category-card .cert-search,
.cert-category-card .cert-filters select{
    height:48px;
    padding:0 14px;
    border-radius:12px;
    font-size:14px;
}
.cert-category-card .cert-filters .btn{height:48px;padding:0 22px;border-radius:12px}
.cert-category-card .cert-result-count{margin:2px 0 8px;font-size:13px}
.cert-category-card .cert-empty{
    min-height:105px;
    display:grid;
    place-items:center;
    padding:22px;
    border:1px dashed rgba(212,175,55,.55);
    border-radius:14px;
    background:rgba(255,249,237,.55);
    font-size:15px;
}
.cert-category-card .cert-empty[hidden]{display:none!important}

.confirmation-entry-card{
    margin-top:22px!important;
    padding:clamp(22px,2.4vw,34px)!important;
    border:1px solid var(--cert-soft-gold)!important;
    border-radius:24px!important;
    background:var(--cert-white)!important;
    box-shadow:0 14px 38px rgba(59,42,31,.07)!important;
}
.confirmation-entry-card h2{
    margin:0 0 8px;
    font-size:clamp(26px,2.2vw,34px);
    line-height:1.15;
}
.confirmation-entry-card > .muted{margin:0 0 24px;font-size:16px;line-height:1.6}
.confirmation-form{display:grid;gap:18px}
.confirmation-form-grid{
    display:grid;
    grid-template-columns:minmax(0,1.5fr) minmax(240px,.8fr);
    gap:18px;
}
.confirmation-field{display:grid!important;gap:8px!important;margin:0!important;font-size:14px;font-weight:700;color:var(--cert-brown)!important}
.confirmation-field span{display:flex;align-items:center;gap:4px}
.confirmation-field .required-mark{color:#B58B2A}
.confirmation-form input,
.confirmation-form textarea{
    width:100%;
    box-sizing:border-box;
    border:1px solid var(--cert-soft-gold);
    border-radius:13px;
    background:#FFFEFA;
    color:var(--cert-brown);
    font:inherit;
    font-size:15px;
    transition:border-color .18s ease,box-shadow .18s ease,background .18s ease;
}
.confirmation-form input{height:50px;padding:0 15px}
.confirmation-form textarea{min-height:118px;padding:14px 15px;resize:vertical;line-height:1.55}
.confirmation-form input:hover,
.confirmation-form textarea:hover{border-color:#D4AF37}
.confirmation-form input:focus,
.confirmation-form textarea:focus{
    outline:none;
    border-color:#B58B2A;
    background:#fff;
    box-shadow:0 0 0 4px rgba(212,175,55,.14);
}
.confirmation-form-actions{display:flex;justify-content:flex-start;align-items:center;margin-top:2px}
.confirmation-save-btn{
    min-height:50px;
    padding:0 24px!important;
    border-radius:13px!important;
    font-weight:700;
    box-shadow:0 9px 20px rgba(149,112,31,.18)!important;
}
@media(max-width:900px){
    .cert-category-card .cert-filters{grid-template-columns:repeat(2,minmax(0,1fr))}
    .cert-category-card .cert-search-wrap{grid-column:1/-1}
    .cert-category-card .cert-filters .btn{width:100%}
}
@media(max-width:700px){
    .cert-category-card,.confirmation-entry-card{padding:20px!important;border-radius:19px!important}
    .confirmation-form-grid{grid-template-columns:1fr}
}
@media(max-width:520px){
    .cert-category-card .cert-filters{grid-template-columns:1fr;padding:13px}
    .cert-category-card .cert-search-wrap{grid-column:auto}
    .cert-category-card .cert-search,.cert-category-card .cert-filters select,.cert-category-card .cert-filters .btn{width:100%}
    .confirmation-form-actions,.confirmation-save-btn{width:100%}
}


/* ============================================================
   PRINT RECORD ONLY — compact parish slip
   Screen design is unchanged.
   ============================================================ */
.cert-print-header,
.cert-print-note,
.cert-print-signatures,
.cert-print-footer{display:none}

@media print{
  @page{size:A4 portrait;margin:10mm}

  html,body{
    background:#fff!important;
    color:#2f2119!important;
    font-family:Georgia,"Times New Roman",serif!important;
    font-size:9pt!important;
  }

  .sidebar,
  .topbar,
  .no-print,
  .cert-history,
  .cert-screen-disclaimer,
  script{
    display:none!important;
  }

  .shell,.main{
    display:block!important;
    width:100%!important;
    max-width:none!important;
    margin:0!important;
    padding:0!important;
  }

  .cert-record-card{
    display:block!important;
    width:100%!important;
    max-width:none!important;
    margin:0!important;
    padding:0!important;
    border:0!important;
    border-radius:0!important;
    background:#fff!important;
    box-shadow:none!important;
  }

  .cert-print-header{
    display:block!important;
    text-align:center;
    padding:0 0 9px;
    margin:0 0 9px;
    border-bottom:1.5px solid #b58b2a;
  }

  .cert-print-cross{
    font-size:18pt;
    line-height:1;
    margin-bottom:2px;
  }

  .cert-print-parish{
    font-size:14pt;
    font-weight:700;
    letter-spacing:.7px;
  }

  .cert-print-subtitle{
    margin-top:1px;
    font-size:9pt;
    letter-spacing:1.2px;
  }

  .cert-print-reference{
    margin-top:4px;
    font-size:7.5pt;
  }

  .cert-record-card > .eyebrow{
    display:none!important;
  }

  .cert-record-card > h2{
    text-align:center!important;
    margin:0!important;
    color:#2f2119!important;
    font-size:12pt!important;
    line-height:1.25!important;
  }

  .cert-record-card > h2 + h2{
    margin-top:2px!important;
    font-size:11pt!important;
  }

  .cert-record-card > h2 + h2 + p{
    text-align:center!important;
    margin:2px 0 7px!important;
    font-size:8pt!important;
  }

  .cert-record-card > p.muted{
    text-align:center!important;
    margin:4px 0 8px!important;
    color:#594217!important;
    font-size:7.5pt!important;
  }

  .cert-section,
  .cert-record-card .cert-section{
    margin:0!important;
    padding:0!important;
    border:0!important;
    border-radius:0!important;
    background:#fff!important;
    box-shadow:none!important;
    break-inside:avoid;
  }

  .cert-section h3,
  .cert-record-card .cert-section h3{
    margin:8px 0 3px!important;
    padding:0 0 4px!important;
    border-bottom:1px solid #d6b76a!important;
    color:#4a3426!important;
    font-size:8.5pt!important;
    font-weight:700!important;
    letter-spacing:.35px;
    text-transform:uppercase;
  }

  .cert-detail,
  .cert-record-card .cert-detail{
    display:grid!important;
    grid-template-columns:repeat(2,minmax(0,1fr))!important;
    gap:0 18px!important;
    margin:0!important;
  }

  .cert-detail div,
  .cert-record-card .cert-detail div{
    display:grid!important;
    grid-template-columns:minmax(80px,.8fr) minmax(0,1.2fr)!important;
    align-items:baseline!important;
    gap:7px!important;
    min-height:22px!important;
    padding:4px 0!important;
    border-bottom:1px dotted #cdbf9f!important;
    color:#2f2119!important;
    font-size:7.5pt!important;
    line-height:1.25!important;
  }

  .cert-detail strong,
  .cert-record-card .cert-detail strong{
    display:block!important;
    margin:0!important;
    color:#72512e!important;
    font-size:7pt!important;
    font-weight:400!important;
  }

  .cert-detail div{
    font-weight:600;
  }

  .cert-print-note{
    display:block!important;
    margin:12px 0 14px;
    padding:7px 10px;
    border:1px solid #d6b76a;
    text-align:center;
    font-size:6.8pt;
    line-height:1.35;
  }

  .cert-print-signatures{
    display:grid!important;
    grid-template-columns:1fr 1fr;
    gap:34px;
    margin-top:22px;
  }

  .cert-print-signatures div{
    text-align:center;
  }

  .cert-print-signatures span{
    display:block;
    border-top:1px solid #2f2119;
    margin-bottom:3px;
  }

  .cert-print-signatures small{
    font-size:6.5pt;
  }

  .cert-print-footer{
    display:block!important;
    margin-top:22px;
    text-align:center;
    color:#8a6b43;
    font-size:5.8pt;
  }
}






/* ============================================================
   OFFICIAL MARRIAGE + DEATH/FUNERAL PRINTABLE DOCUMENTS
   Styled consistently with the Parish Permit print layout.
   ============================================================ */
.marriage-certificate,.funeral-certificate{display:none;position:relative;box-sizing:border-box;width:210mm;height:297mm;margin:0 auto;background:#fff;color:#231a14;font-family:"Times New Roman",Times,serif;overflow:hidden}
.mc-frame,.fc-frame{position:absolute;inset:8mm;border:1.1mm double #8d6b2d;padding:12mm 16mm;box-sizing:border-box;text-align:center}
.mc-header,.fc-header{position:relative;min-height:34mm;padding-top:4mm}.mc-logo,.fc-logo{position:absolute;top:0;width:26mm;height:26mm;object-fit:contain}.mc-logo-left,.fc-logo-left{left:0}.mc-logo-right,.fc-logo-right{right:0}.mc-arch,.fc-arch{font:700 11.5pt Arial,sans-serif}.mc-parish,.fc-parish{margin-top:1.5mm;color:#8d6b2d;font:700 16pt Arial,sans-serif}.mc-address,.fc-address{margin-top:1mm;font:10pt Arial,sans-serif}.mc-est,.fc-est{font:700 9.5pt Arial,sans-serif}
.mc-title,.fc-title{margin:7mm auto 2mm;font-size:23pt;font-weight:700;letter-spacing:.7px;color:#5A4030}.mc-divider,.fc-divider{display:flex;align-items:center;justify-content:center;gap:4mm;color:#b58b2a;margin:2mm auto 7mm;width:110mm}.mc-divider span,.fc-divider span{height:.35mm;background:#b58b2a;flex:1}
.mc-body,.fc-body{font-size:12pt;line-height:1.5;text-align:center}.mc-intro,.fc-intro{text-align:left;font-weight:700;margin:0 0 6mm}.mc-couple{display:grid;grid-template-columns:1fr 1fr;gap:10mm;margin:5mm 0 7mm}.mc-person,.fc-name{padding:4mm 3mm;border-bottom:.35mm solid #4b3829;font:700 17pt Arial,sans-serif;text-transform:uppercase}.mc-and{font-size:11pt;font-style:italic;margin-top:-3mm;margin-bottom:2mm}.mc-info-grid,.fc-info-grid{display:grid;grid-template-columns:1fr 1fr;gap:3mm 8mm;margin:6mm auto;text-align:left}.mc-info,.fc-info{display:grid;grid-template-columns:32mm 1fr;gap:2mm;align-items:baseline}.mc-info strong,.fc-info strong{color:#5A4030;font-size:9.5pt;text-transform:uppercase;letter-spacing:.25px}.mc-info span,.fc-info span{border-bottom:.3mm solid #8d7b69;padding:0 1mm 1mm;min-height:5mm}.mc-statement,.fc-statement{margin:8mm 0;padding:4mm 5mm;border-left:1mm solid #d4af37;background:#fffaf0;text-align:left;line-height:1.55}.mc-issued,.fc-issued{margin-top:9mm}.mc-footer,.fc-footer{position:absolute;left:16mm;right:16mm;bottom:17mm;display:grid;grid-template-columns:1fr 1fr;gap:18mm;align-items:end}.mc-reference,.fc-reference{text-align:left;font-size:9.5pt}.mc-reference strong,.fc-reference strong{font-size:11pt}.mc-signatory,.fc-signatory{text-align:center;border-top:.35mm solid #231a14;padding-top:2mm}.mc-signatory strong,.fc-signatory strong{display:block;font-size:11pt}.mc-signatory span,.fc-signatory span{display:block;font-size:9.5pt;margin-top:1mm}

/* ============================================================
   MARRIAGE CERTIFICATE — ORGANIZED PRINT LAYOUT
   Scoped to .marriage-certificate only so it cannot affect the
   Baptismal, Confirmation, Death/Funeral, or Permit documents.
   ============================================================ */
.marriage-certificate .mc-frame{padding:11mm 15mm}
.marriage-certificate .mc-header{min-height:31mm;padding-top:3mm}
.marriage-certificate .mc-title{margin:5mm auto 1.5mm;font-size:22pt}
.marriage-certificate .mc-divider{margin:1.5mm auto 5mm;width:100mm}
.marriage-certificate .mc-body{font-size:11.5pt;line-height:1.45}
.marriage-certificate .mc-intro{margin:0 0 4mm}
.marriage-certificate .mc-certify-text{margin:0 auto 4mm;max-width:145mm}
.marriage-certificate .mc-couple{display:grid;grid-template-columns:1fr 1fr;gap:8mm;margin:4mm 0 3mm}
.marriage-certificate .mc-person-card{padding:3.5mm 4mm 3mm;border:0.3mm solid #d8c8ad;background:#fffdf8;min-width:0}
.marriage-certificate .mc-person-label{display:block;margin-bottom:2mm;color:#8d6b2d;font:700 8.5pt Arial,sans-serif;letter-spacing:.5px;text-transform:uppercase}
.marriage-certificate .mc-person{padding:0 1mm 2mm;border-bottom:.3mm solid #4b3829;font:700 14pt Arial,sans-serif;overflow-wrap:anywhere}
.marriage-certificate .mc-and{margin:2mm 0 4mm;font-size:10.5pt}
.marriage-certificate .mc-details-title{margin:0 0 2mm;padding-bottom:1.5mm;border-bottom:.3mm solid #d4af37;color:#5A4030;text-align:left;font:700 9pt Arial,sans-serif;letter-spacing:.55px;text-transform:uppercase}
.marriage-certificate .mc-info-grid{display:block;margin:0 auto 5mm;text-align:left}
.marriage-certificate .mc-info{display:grid;grid-template-columns:42mm minmax(0,1fr);gap:3mm;align-items:end;min-height:8mm;padding:1.2mm 0}
.marriage-certificate .mc-info strong{font-size:8.5pt;white-space:nowrap}
.marriage-certificate .mc-info span{display:block;width:100%;min-width:0;min-height:5mm;box-sizing:border-box;border:0;border-bottom:.3mm solid #8d7b69;padding:0 1mm 1mm;overflow-wrap:anywhere}
.marriage-certificate .mc-statement{margin:5mm 0 0;padding:3.5mm 4mm}
.marriage-certificate .mc-issued{margin-top:7mm}
.marriage-certificate .mc-footer{left:15mm;right:15mm;bottom:16mm;gap:20mm}

@media print{@page{size:A4 portrait;margin:0}body.print-marriage .sidebar,body.print-marriage .topbar,body.print-marriage .no-print,body.print-marriage .cert-history,body.print-marriage .cert-screen-disclaimer{display:none!important}body.print-marriage .shell,body.print-marriage .main,body.print-marriage .cert-record-card{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;border:0!important;box-shadow:none!important;background:#fff!important}body.print-marriage .cert-record-card>*:not(.marriage-certificate){display:none!important}body.print-marriage .marriage-certificate{display:block!important}}

/* DEATH / FUNERAL CERTIFICATE ONLY — neat single-column information rows.
   Scoped to .funeral-certificate so no other certificate is affected. */
.funeral-certificate .fc-info-grid{
  display:grid;
  grid-template-columns:1fr;
  gap:3.2mm;
  width:100%;
  margin:7mm 0 6mm;
  text-align:left;
}
.funeral-certificate .fc-info{
  display:grid;
  grid-template-columns:42mm minmax(0,1fr);
  gap:3mm;
  align-items:end;
  width:100%;
  min-width:0;
}
.funeral-certificate .fc-info strong{
  display:block;
  margin:0;
  padding:0 0 1.2mm;
  color:#5A4030;
  font-size:9.5pt;
  line-height:1.15;
  text-transform:uppercase;
  letter-spacing:.25px;
}
.funeral-certificate .fc-info span{
  display:block;
  width:100%;
  min-width:0;
  min-height:5.5mm;
  margin:0;
  padding:0 1mm 1.2mm;
  box-sizing:border-box;
  border:0;
  border-bottom:.3mm solid #8d7b69;
  line-height:1.25;
  overflow-wrap:anywhere;
}
@media print{@page{size:A4 portrait;margin:0}body.print-funeral .sidebar,body.print-funeral .topbar,body.print-funeral .no-print,body.print-funeral .cert-history,body.print-funeral .cert-screen-disclaimer{display:none!important}body.print-funeral .shell,body.print-funeral .main,body.print-funeral .cert-record-card{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;border:0!important;box-shadow:none!important;background:#fff!important}body.print-funeral .cert-record-card>*:not(.funeral-certificate){display:none!important}body.print-funeral .funeral-certificate{display:block!important}}

/* ============================================================
   MANUAL PERMIT COMPILER + OFFICIAL PRINTABLE PERMIT
   ============================================================ */
.permit-entry-card{max-width:1100px}
.permit-form-section{padding:18px;border:1px solid var(--cert-soft-gold);border-radius:16px;background:#FFF9ED;display:grid;gap:14px}
.permit-section-title{display:flex;align-items:flex-start;gap:12px;padding-bottom:12px;border-bottom:1px solid rgba(212,175,55,.32)}
.permit-section-title>span{display:grid;place-items:center;flex:0 0 32px;width:32px;height:32px;border-radius:50%;background:#5A4030;color:#fff;font-weight:700}
.permit-section-title strong{display:block;color:#3B2A1F;font-size:16px}.permit-section-title small{display:block;margin-top:3px;color:#756B61;font-size:12px;line-height:1.4}
.confirmation-form select{width:100%;height:50px;box-sizing:border-box;border:1px solid var(--cert-soft-gold);border-radius:13px;background:#FFFEFA;color:var(--cert-brown);padding:0 15px;font:inherit;font-size:15px}
.confirmation-form select:focus{outline:none;border-color:#B58B2A;box-shadow:0 0 0 4px rgba(212,175,55,.14)}
/* Service checklist in the manual permit form (mirrors the printed letter) */
.permit-checklist{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.permit-check{display:flex!important;align-items:center;gap:12px;padding:12px 14px;border:1px solid var(--cert-soft-gold);border-radius:12px;background:#FFFEFA;cursor:pointer;font-weight:700;font-size:14px}
.permit-check:hover{border-color:#B58B2A;background:var(--cert-cream)}
.permit-check input{width:18px!important;height:18px!important;padding:0!important;flex:0 0 18px;accent-color:#B58B2A}
@media(max-width:600px){.permit-checklist{grid-template-columns:1fr}}
/* ============================================================
   PARISH PERMIT PRINTABLE DOCUMENT — ORGANIZED LAYOUT ONLY
   Scoped to .permit-certificate / .pc-* so other certificates
   are not affected.
   ============================================================ */
.permit-certificate{display:none;position:relative;box-sizing:border-box;width:210mm;height:297mm;margin:0 auto;background:#fff;color:#231a14;font-family:"Times New Roman",Times,serif;overflow:hidden}
.pc-frame{position:absolute;inset:8mm;border:1.1mm double #8d6b2d;padding:11mm 16mm 13mm;box-sizing:border-box;text-align:center}
.pc-header{position:relative;min-height:32mm;padding-top:3mm}.pc-logo{position:absolute;top:0;width:25mm;height:25mm;object-fit:contain}.pc-logo-left{left:0}.pc-logo-right{right:0}.pc-arch{font:700 11pt Arial,sans-serif}.pc-parish{margin-top:1.5mm;color:#8d6b2d;font:700 15.5pt Arial,sans-serif}.pc-address{margin-top:1mm;font:9.5pt Arial,sans-serif}.pc-est{margin-top:.6mm;font:700 9pt Arial,sans-serif}
.pc-title{max-width:145mm;margin:5mm auto 1.5mm;color:#5A4030;font-size:21pt;font-weight:700;line-height:1.15;letter-spacing:.6px;overflow-wrap:anywhere}.pc-divider{display:flex;align-items:center;justify-content:center;gap:4mm;width:105mm;margin:1.5mm auto 5mm;color:#b58b2a}.pc-divider span{height:.35mm;background:#b58b2a;flex:1}
.pc-body{max-width:150mm;margin:0 auto;font-size:11.5pt;line-height:1.45;text-align:center}.pc-intro{margin:0 0 4mm;text-align:left;font-weight:700;letter-spacing:.15px}.pc-name{display:block;width:100%;box-sizing:border-box;margin:2mm auto 4mm;padding:1mm 4mm 2mm;border-bottom:.35mm solid #4b3829;font:700 17pt Arial,sans-serif;line-height:1.2;text-transform:uppercase;overflow-wrap:anywhere}
.pc-info{display:grid;grid-template-columns:30mm minmax(0,1fr);gap:3mm;align-items:end;width:100%;margin:0 auto 5mm;text-align:left;min-width:0}.pc-info strong{color:#5A4030;font:700 9.5pt Arial,sans-serif;text-transform:uppercase;letter-spacing:.3px}.pc-info span{display:block;min-width:0;width:100%;box-sizing:border-box;padding:0 1.5mm 1mm;border-bottom:.3mm solid #8d7b69;overflow-wrap:anywhere}
.pc-text-block{margin:0 0 4mm;text-align:left;break-inside:avoid}.pc-text-block strong{display:block;margin:0 0 1.2mm;color:#5A4030;font:700 9pt Arial,sans-serif;text-transform:uppercase;letter-spacing:.55px}.pc-text-block p{min-height:12mm;box-sizing:border-box;margin:0;padding:2.5mm 3.5mm;border:0;border-left:1mm solid #d4af37;border-radius:0 2mm 2mm 0;background:#fffaf0;font-size:10.8pt;line-height:1.4;white-space:normal;overflow-wrap:anywhere}
.pc-issued{margin:5mm 0 0;font-size:10.8pt;line-height:1.45}.pc-footer{position:absolute;left:16mm;right:16mm;bottom:15mm;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:18mm;align-items:end}.pc-reference{text-align:left;font-size:9pt;line-height:1.45}.pc-reference strong{display:block;margin-top:1mm;font-size:10.5pt;overflow-wrap:anywhere}.pc-signatory{text-align:center;border-top:.35mm solid #231a14;padding-top:2mm}.pc-signatory strong{display:block;font-size:10.5pt;overflow-wrap:anywhere}.pc-signatory span{display:block;margin-top:1mm;font-size:9pt}
@media(max-width:700px){.permit-form-section{padding:14px}.permit-section-title{gap:9px}}
@media print{@page{size:A4 portrait;margin:0}body.print-permit .sidebar,body.print-permit .topbar,body.print-permit .no-print,body.print-permit .cert-history,body.print-permit .cert-screen-disclaimer{display:none!important}body.print-permit .shell,body.print-permit .main,body.print-permit .cert-record-card{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;border:0!important;box-shadow:none!important;background:#fff!important}body.print-permit .cert-record-card>*:not(.permit-certificate){display:none!important}body.print-permit .permit-certificate{display:block!important}}

/* PARISH PERMIT: letter layout (matches the parish's permit form).
   Scoped to .pc-letter, so no other certificate or the manual permit is affected. */
.pc-frame.pc-letter{border:0!important;padding:11mm 20mm!important;text-align:left!important;font-family:Arial,Helvetica,sans-serif!important}
.pc-letter .pc-header{text-align:center}
.pcl-date{margin:16mm 0 9mm;font:12pt "Times New Roman",serif;letter-spacing:.6px;text-transform:uppercase}
.pcl-to{width:70mm;margin-bottom:6mm;font-size:10pt;line-height:1.35}
.pcl-to div{border-bottom:.3mm solid #231a14;min-height:5mm;padding-bottom:.4mm}
.pcl-father,.pcl-permission{margin:0 0 5mm;font-size:10.5pt;line-height:1.4}
.pcl-checks{list-style:none;margin:0 0 6mm 20mm;padding:0}
.pcl-checks li{display:flex;align-items:center;gap:4mm;margin:0 0 3.2mm;font-size:10pt}
.pcl-box{display:inline-flex;align-items:center;justify-content:center;flex:0 0 3.6mm;width:3.6mm;height:3.6mm;border:.3mm solid #231a14;font-size:9pt;font-weight:700;line-height:1}
.pcl-valid{margin:8mm 0 0;text-align:center;font-style:italic;font-size:10pt}
.pcl-footer{position:absolute;left:20mm;right:20mm;bottom:22mm;display:flex;justify-content:space-between;align-items:flex-end}
.pcl-signatory strong{display:block;font-size:11pt}
.pcl-signatory span{display:block;margin-left:7mm;font-size:9.5pt}
.pcl-seal{font-size:8pt;font-weight:700;line-height:1.5;text-align:left;margin-right:6mm}

/* OFFICIAL BAPTISMAL CERTIFICATE — matched to baptism-template.docx */
.baptism-certificate{display:none;position:relative;box-sizing:border-box;width:210mm;height:297mm;margin:0 auto;background:#fff;color:#111;font-family:"Times New Roman",Times,serif;overflow:hidden}
.baptism-certificate:before{content:"";position:absolute;inset:4.7mm;border:1.15mm solid #4f7f32;z-index:5;pointer-events:none}.baptism-certificate:after{content:"";position:absolute;inset:7mm;border:.55mm solid #4f7f32;z-index:5;pointer-events:none}
.bc-inner{position:relative;z-index:2;width:100%;height:100%;box-sizing:border-box;padding:15mm 21mm;text-align:center}.bc-header{position:relative;height:39mm;padding-top:5mm;box-sizing:border-box}.bc-logo{position:absolute;top:0;object-fit:contain}.bc-logo-left{left:0;width:29mm;height:29mm}.bc-logo-right{right:1mm;width:27mm;height:27mm}.bc-arch{padding-top:5mm;font:700 12.5pt Arial,sans-serif}.bc-parish{margin-top:1mm;color:#e38b00;font:700 16pt Arial,sans-serif}.bc-address{margin-top:1mm;font:10.5pt Arial,sans-serif}.bc-est{font:700 10pt Arial,sans-serif}.bc-title{margin:5.2mm 0 0;color:#d97c00;font-size:24pt;font-weight:400}.bc-divider{position:relative;z-index:3;display:block;width:78mm;height:8mm;object-fit:fill;margin:1mm auto 5.5mm}.bc-watermark{position:absolute;z-index:0;right:-11mm;bottom:-10mm;width:137mm;height:181mm;object-fit:contain;object-position:right bottom;opacity:.28;pointer-events:none}.bc-body{position:relative;z-index:2;font-size:12.4pt;line-height:1.25}.bc-certify{font-size:14pt;font-weight:700}.bc-name{display:inline-block;min-width:92mm;margin:4.5mm 0 5mm;font:700 22pt Arial,sans-serif}.bc-line{margin:3.1mm 0}.bc-value{font-weight:700;text-decoration:underline;text-underline-offset:2px}.bc-baptized{margin-top:4mm}.bc-rites{margin-top:13mm;font-size:12.5pt}.bc-by{display:block;margin-top:1.2mm}.bc-minister{margin-top:4.5mm}.bc-minister-name{display:inline-block;min-width:52mm;font-weight:700;text-decoration:underline}.bc-small{font-size:11pt;font-weight:700}.bc-sponsor{margin:8mm 0 0;text-align:left;font-size:11.5pt;font-weight:400}.bc-sponsor>.bc-value{font-weight:700!important;text-decoration:none!important;border-bottom:0!important}.bc-sponsor-label{font-weight:700}.bc-bottom{display:grid;grid-template-columns:1fr 1fr;column-gap:24mm;margin-top:12mm;text-align:left;font-size:11.5pt;line-height:1.45}.bc-bottom-row{display:grid;grid-template-columns:25mm 1fr;gap:1mm;min-height:6mm}.bc-bottom-right .bc-bottom-row{display:flex;align-items:baseline;gap:5px;white-space:nowrap}.bc-bottom-value,.bc-annotation-value{display:inline-block;width:auto;min-width:0;font-weight:400;text-decoration:underline;text-underline-offset:2px;text-decoration-thickness:1px}.bc-footer{position:absolute;left:21mm;right:21mm;bottom:18mm;display:grid;grid-template-columns:1fr 1fr;align-items:end;z-index:2}.bc-priest{text-align:left;font-size:10.5pt}.bc-priest strong{font-size:11.5pt}.bc-priest-title{display:block;padding-left:15mm}.bc-seal{text-align:center;font:700 8pt Arial,sans-serif;letter-spacing:4px;line-height:1.7;padding-bottom:7mm}
@media print{@page{size:A4 portrait;margin:0}body.print-baptism .sidebar,body.print-baptism .topbar,body.print-baptism .no-print,body.print-baptism .cert-history,body.print-baptism .cert-screen-disclaimer{display:none!important}body.print-baptism .shell,body.print-baptism .main,body.print-baptism .cert-record-card{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;border:0!important;box-shadow:none!important;background:#fff!important}body.print-baptism .cert-record-card>*:not(.baptism-certificate){display:none!important}body.print-baptism .baptism-certificate{display:block!important}}

/* OFFICIAL CONFIRMATION CERTIFICATE — matched to confirmation-template.docx */
.confirmation-certificate{display:none;position:relative;box-sizing:border-box;width:210mm;height:297mm;margin:0 auto;background:#fff;color:#111;font-family:"Times New Roman",Times,serif;overflow:hidden}
.confirmation-certificate:before{content:"";position:absolute;inset:4.7mm;border:1.15mm solid #b40000;z-index:5;pointer-events:none}
.confirmation-certificate:after{content:"";position:absolute;inset:7.0mm;border:.55mm solid #b40000;z-index:5;pointer-events:none}
.cc-inner{position:relative;z-index:2;width:100%;height:100%;box-sizing:border-box;padding:15mm 21mm 15mm;text-align:center}
.cc-header{position:relative;height:39mm;padding-top:5mm;box-sizing:border-box}
.cc-logo{position:absolute;top:0;object-fit:contain}
.cc-logo-left{left:0;width:29mm;height:29mm}
.cc-logo-right{right:1mm;width:27mm;height:27mm}
.cc-arch{padding-top:5mm;font:700 12.5pt Arial,Helvetica,sans-serif;line-height:1.1}
.cc-parish{margin-top:1mm;color:#d00000;font:700 16pt Arial,Helvetica,sans-serif;line-height:1.05}
.cc-address{margin-top:1mm;font:10.5pt Arial,Helvetica,sans-serif;line-height:1.05}
.cc-est{font:700 10pt Arial,Helvetica,sans-serif;line-height:1.1}
.cc-title{position:relative;z-index:3;margin:5.2mm 0 0;color:#b40000;font-size:24pt;font-weight:400;line-height:1.1;white-space:nowrap}
.cc-divider{position:relative;z-index:3;display:block;width:78mm;height:8mm;object-fit:contain;margin:1mm auto 5.5mm}
.cc-watermark{position:absolute;z-index:0;left:50%;top:53.5%;width:170mm;height:188mm;transform:translate(-50%,-50%);object-fit:contain;opacity:.28;pointer-events:none}
.cc-body{position:relative;z-index:2;margin:0 auto;font-size:12.4pt;line-height:1.25}
.cc-certify{font-size:14pt;margin-top:0}
.cc-name{display:inline-block;min-width:92mm;margin:4.5mm 0 8mm;padding:0 6mm 1mm;border-bottom:1px solid rgba(70,70,70,.45);font:22pt Arial,Helvetica,sans-serif;line-height:1.05}
.cc-line{margin:3.1mm 0}
.cc-value{font-weight:400;text-decoration:underline;text-underline-offset:2px}
.cc-confirmed{margin-top:12mm;font-size:13.5pt}
.cc-rites{margin-top:4mm;font-size:12.5pt;line-height:1.22}
.cc-by{display:block;margin-top:1.2mm;font-size:11.5pt}
.cc-minister{margin-top:4.5mm}
.cc-minister-name{display:inline-block;min-width:52mm;font-weight:700;text-decoration:underline;text-underline-offset:2px}
.cc-small{font-size:11pt}
.cc-sponsor{display:grid;grid-template-columns:40mm 1fr;align-items:baseline;margin:8mm 0 0;text-align:left;font-size:11.5pt}.cc-sponsor strong{font-weight:700}.cc-sponsor .cc-value{justify-self:start;min-width:45mm}
.cc-bottom{display:grid;grid-template-columns:1fr 1fr;column-gap:24mm;margin-top:9mm;text-align:left;font-size:11.5pt;line-height:1.45}
.cc-bottom-row{display:grid;grid-template-columns:25mm 1fr;gap:1mm;min-height:6mm}.cc-bottom-right .cc-bottom-row{display:flex;align-items:baseline;gap:5px;white-space:nowrap}.cc-bottom-right .cc-value{display:inline-block;width:auto;min-width:0;text-decoration:underline;text-underline-offset:2px}
.cc-footer{position:absolute;left:21mm;right:21mm;bottom:18mm;display:grid;grid-template-columns:1fr 1fr;align-items:end;z-index:2}
.cc-priest{text-align:left;font-size:10.5pt;line-height:1.25}.cc-priest strong{font-size:11.5pt}.cc-priest-title{display:block;padding-left:15mm}
.cc-seal{text-align:center;font:700 8pt Arial,Helvetica,sans-serif;letter-spacing:4px;line-height:1.7;padding-bottom:7mm}
@media print{
 @page{size:A4 portrait;margin:0}
 html,body{width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;background:#fff!important}
 body.print-confirmation .sidebar,body.print-confirmation .topbar,body.print-confirmation .no-print,body.print-confirmation .cert-history,body.print-confirmation .cert-screen-disclaimer{display:none!important}
 body.print-confirmation .shell,body.print-confirmation .main{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important}
 body.print-confirmation .cert-record-card{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important;border:0!important;border-radius:0!important;box-shadow:none!important;background:#fff!important}
 body.print-confirmation .cert-record-card>*:not(.confirmation-certificate){display:none!important}
 body.print-confirmation .confirmation-certificate{display:block!important;width:210mm!important;height:297mm!important;margin:0!important;padding:0!important}
}


/* Editable fixed Confirmation Certificate wording */
.cert-template-overlay{position:fixed;inset:0;z-index:10020;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(255,253,248,.72);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}.cert-template-overlay[hidden]{display:none!important}.cert-template-dialog{width:min(900px,100%);max-height:90vh;overflow:auto;padding:25px;border:1px solid var(--cert-soft-gold);border-radius:20px;background:var(--cert-white);box-shadow:0 25px 70px rgba(59,42,31,.22)}.cert-template-head{display:flex;justify-content:space-between;gap:15px;align-items:flex-start;margin-bottom:18px}.cert-template-head h2{margin:0 0 6px}.cert-template-close{width:40px;height:40px;border:1px solid var(--cert-soft-gold);border-radius:50%;background:var(--cert-cream);cursor:pointer;font-size:22px}.cert-template-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px}.cert-template-grid label{display:grid;gap:6px;font-size:13px;font-weight:700}.cert-template-grid input,.cert-template-grid textarea{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--cert-soft-gold);border-radius:10px;background:#fff;color:var(--cert-brown);font:inherit}.cert-template-grid textarea{resize:vertical;line-height:1.5}.cert-template-wide{grid-column:1/-1}.cert-template-note{margin:0 0 17px;padding:11px 13px;border-radius:11px;background:var(--cert-ivory);color:var(--cert-medium-brown);font-size:13px;line-height:1.5}@media(max-width:650px){.cert-template-grid{grid-template-columns:1fr}.cert-template-dialog{padding:20px}}@media print{.cert-template-overlay{display:none!important}}
.cert-home-tile{position:relative;padding:0!important;overflow:hidden}.cert-home-link{display:block;padding:20px;color:inherit;text-decoration:none}.cert-home-link .cert-symbol{margin:0}.cert-home-edit-btn{margin:0 20px 20px;position:relative;z-index:3}.cert-home-tile:has(.cert-home-edit-btn) .cert-home-link{padding-bottom:12px}@media(max-width:650px){.cert-home-edit-btn{width:calc(100% - 40px)}}

/* BAPTISM TEMPLATE PRINT-SAFE IMAGE — baptism only.
   Uses a real image so Chrome print preview does not depend on Background graphics. */
.baptism-certificate .bc-template-bg{
  position:absolute!important;
  inset:0!important;
  z-index:0!important;
  display:block!important;
  width:210mm!important;
  height:297mm!important;
  object-fit:fill!important;
  pointer-events:none!important;
}

/* JPG BAPTISM TEMPLATE OVERRIDE */
.baptism-certificate{background:#fff!important;}
.baptism-certificate .bc-watermark,.baptism-certificate .bc-header,.baptism-certificate .bc-title,.baptism-certificate .bc-divider{display:none!important;}
.baptism-certificate:before,.baptism-certificate:after{content:none!important;display:none!important;border:0!important;}
.baptism-certificate .bc-inner{padding:0 21mm!important;text-align:center;}
.baptism-certificate .bc-body{position:absolute!important;z-index:2;top:68mm;left:21mm;right:21mm;margin:0!important;}
.baptism-certificate .bc-footer{left:21mm!important;right:21mm!important;}
@media print{body.print-baptism,body.print-baptism .baptism-certificate{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;}body.print-baptism .baptism-certificate{background:#fff!important;}}

/* BAPTISMAL certify text final placement/font */
.baptism-certificate .bc-certify{position:relative!important;top:4mm!important;margin-top:0!important;margin-bottom:4mm!important;font-family:"Lucida Handwriting",cursive!important;font-size:14pt!important;font-weight:700!important;font-style:normal!important;line-height:1.2!important;text-align:center!important;}

/* Baptismal certify line — Charm Bold */
.baptism-certificate .bc-certify{
 position:relative!important;top:4mm!important;margin-top:0!important;margin-bottom:4mm!important;
 font-family:"Charm",cursive!important;font-size:16pt!important;font-weight:700!important;
 font-style:normal!important;line-height:1.2!important;text-align:center!important;
}

/* Baptismal certificate name — Bookman Old Style Bold, 26pt, ALL CAPS */
.baptism-certificate .bc-name{
    font-family:"Bookman Old Style","Bookman",Georgia,serif !important;
    font-size:26pt !important;
    font-weight:700 !important;
    font-style:normal !important;
    text-transform:uppercase !important;
    letter-spacing:-0.6px !important;
    line-height:1.05 !important;
}


/* Baptismal certificate BODY — Bookman Old Style */
.baptism-certificate .bc-body,
.baptism-certificate .bc-body *{
    font-family:"Bookman Old Style",Bookman,Georgia,serif !important;
}

/* Baptized person's name — Bookman Old Style Bold, 26pt, ALL CAPS */
.baptism-certificate .bc-name{
    font-family:"Bookman Old Style",Bookman,Georgia,serif !important;
    font-size:26pt !important;
    font-weight:700 !important;
    font-style:normal !important;
    text-transform:uppercase !important;
    line-height:1.05 !important;
}

/* FINAL: underline only the actual Baptism Annotation text (e.g. NEW) */
.baptism-certificate .bc-bottom-right .bc-annotation-row{display:flex!important;align-items:baseline!important;gap:5px!important;white-space:nowrap!important}
.baptism-certificate .bc-bottom-right .bc-annotation-value{display:inline!important;width:auto!important;min-width:0!important;max-width:max-content!important;flex:0 0 auto!important;font-weight:400!important;text-decoration:underline!important;text-decoration-thickness:1px!important;text-underline-offset:2px!important;border:0!important;border-bottom:0!important}

/* FINAL: underline only the actual Baptism Annotation text (example: NEW) */
.baptism-certificate .bc-bottom-right .bc-annotation-row{
  display:flex!important;
  align-items:baseline!important;
  gap:5px!important;
  white-space:nowrap!important;
}
.baptism-certificate .bc-bottom-right .bc-annotation-row .bc-annotation-value{
  display:inline-block!important;
  width:max-content!important;
  min-width:0!important;
  max-width:max-content!important;
  flex:0 0 auto!important;
  font-weight:400!important;
  text-decoration:underline!important;
  text-decoration-line:underline!important;
  text-decoration-style:solid!important;
  text-decoration-thickness:1px!important;
  text-underline-offset:2px!important;
  border:none!important;
}

/* FINAL: preserve the requested script font for "This is to certify that" */
.baptism-certificate .bc-inner .bc-body .bc-certify,
.baptism-certificate .bc-body .bc-certify,
.baptism-certificate .bc-certify{
    font-family:"Charm",cursive !important;
    font-size:16pt !important;
    font-weight:700 !important;
    font-style:normal !important;
    line-height:1.2 !important;
    text-align:center !important;
}

/* CONFIRMATION TEMPLATE PRINT FIX ONLY
   Render the existing confirmation_template.jpg as a real image instead of
   relying on browser background printing. No other certificate is affected. */
.confirmation-certificate .cc-template-bg{
  position:absolute!important;
  inset:0!important;
  width:210mm!important;
  height:297mm!important;
  object-fit:fill!important;
  display:block!important;
  z-index:0!important;
  pointer-events:none!important;
}
.confirmation-certificate .cc-inner{position:relative!important;z-index:2!important;}
@media print{
  body.print-confirmation .confirmation-certificate .cc-template-bg{display:block!important;}
}

/* FINAL CONFIRMATION LAYOUT — match supplied reference */
.confirmation-certificate{background:#fff!important;font-family:"Bookman Old Style",Bookman,Georgia,serif!important;}
.confirmation-certificate:before,.confirmation-certificate:after{content:none!important;display:none!important;border:0!important;}
.confirmation-certificate .cc-header,.confirmation-certificate .cc-title,.confirmation-certificate .cc-divider,.confirmation-certificate .cc-watermark{display:none!important;}
.confirmation-certificate .cc-inner{padding:0 21mm!important;text-align:center!important;}
.confirmation-certificate .cc-body{position:absolute!important;z-index:2;top:69mm!important;left:21mm!important;right:21mm!important;margin:0!important;font-family:"Bookman Old Style",Bookman,Georgia,serif!important;font-size:11.3pt!important;line-height:1.18!important;}
.confirmation-certificate .cc-certify{position:relative!important;top:4mm!important;font-family:"Charm",cursive!important;font-size:16pt!important;font-weight:700!important;font-style:normal!important;line-height:1.1!important;margin:0 0 6.8mm!important;}
.confirmation-certificate .cc-body,.confirmation-certificate .cc-body *{font-family:"Bookman Old Style",Bookman,Georgia,serif!important;}
.confirmation-certificate .cc-certify{font-family:"Charm",cursive!important;}
.confirmation-certificate .cc-name{display:inline-block!important;min-width:0!important;margin:0 0 5.2mm!important;padding:0!important;border:0!important;font-family:"Bookman Old Style",Bookman,Georgia,serif!important;font-size:22pt!important;font-weight:700!important;line-height:1.05!important;text-transform:uppercase!important;}
.confirmation-certificate .cc-line{margin:2.2mm 0!important;}
.confirmation-certificate .cc-value{font-family:"Bookman Old Style",Bookman,Georgia,serif!important;font-weight:400!important;text-decoration:underline!important;text-underline-offset:2px!important;}
.confirmation-certificate .cc-confirmed{margin-top:9mm!important;font-size:12.4pt!important;}
.confirmation-certificate .cc-rites{margin-top:3.2mm!important;font-size:11.5pt!important;line-height:1.15!important;}
.confirmation-certificate .cc-by{display:block!important;margin-top:.7mm!important;font-size:10.5pt!important;}
.confirmation-certificate .cc-minister{margin-top:3.2mm!important;}
.confirmation-certificate .cc-minister-name{display:inline-block!important;min-width:0!important;font-family:"Bookman Old Style",Bookman,Georgia,serif!important;font-weight:700!important;text-decoration:underline!important;text-underline-offset:2px!important;}
.confirmation-certificate .cc-small{font-size:9.5pt!important;}
.confirmation-certificate .cc-sponsor{display:grid!important;grid-template-columns:31mm 1fr!important;align-items:baseline!important;margin:7mm 0 0!important;text-align:left!important;font-size:10.5pt!important;}
.confirmation-certificate .cc-sponsor strong{font-weight:700!important;}
.confirmation-certificate .cc-sponsor .cc-value{justify-self:start!important;min-width:0!important;font-weight:700!important;text-decoration:none!important;}
.confirmation-certificate .cc-bottom{display:grid!important;grid-template-columns:1fr 1fr!important;column-gap:29mm!important;margin-top:7mm!important;text-align:left!important;font-size:10.5pt!important;line-height:1.35!important;}
.confirmation-certificate .cc-bottom-row{display:grid!important;grid-template-columns:19mm 1fr!important;gap:1mm!important;min-height:4.8mm!important;}
.confirmation-certificate .cc-bottom-right .cc-bottom-row{display:flex!important;align-items:baseline!important;gap:5px!important;white-space:nowrap!important;}
.confirmation-certificate .cc-bottom-right .cc-value{display:inline!important;width:auto!important;min-width:0!important;text-decoration:underline!important;}
.confirmation-certificate .cc-footer{position:absolute!important;left:21mm!important;right:21mm!important;bottom:16mm!important;display:grid!important;grid-template-columns:1fr 1fr!important;align-items:end!important;z-index:2!important;font-family:"Bookman Old Style",Bookman,Georgia,serif!important;}
.confirmation-certificate .cc-priest{text-align:left!important;font-size:9.5pt!important;line-height:1.2!important;}
.confirmation-certificate .cc-priest strong{font-size:10.5pt!important;}
.confirmation-certificate .cc-priest-title{display:block!important;padding-left:12mm!important;}
.confirmation-certificate .cc-seal{text-align:center!important;font:700 7pt Arial,sans-serif!important;letter-spacing:3px!important;line-height:1.5!important;padding-bottom:4mm!important;}
@media print{body.print-confirmation,body.print-confirmation .confirmation-certificate{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;}body.print-confirmation .confirmation-certificate{background:#fff!important;}}


/* FINAL EXACT CONFIRMATION POSITION — reference screenshot */
.confirmation-certificate .cc-body{
    /* Move the complete Confirmation wording LOWER on the template */
    top:82mm!important;
    left:21mm!important;
    right:21mm!important;
    font-size:10.7pt!important;
    line-height:1.12!important;
}
.confirmation-certificate .cc-certify{
    top:0!important;
    margin:0 0 3.2mm!important;
    font-family:"Charm",cursive!important;
    font-size:13.5pt!important;
    font-weight:700!important;
    line-height:1!important;
}
.confirmation-certificate .cc-name{
    margin:0 0 4.1mm!important;
    font-size:18pt!important;
    line-height:1!important;
}
.confirmation-certificate .cc-line{
    margin:1.55mm 0!important;
}
.confirmation-certificate .cc-confirmed{
    margin-top:7.2mm!important;
    font-size:11.3pt!important;
    line-height:1.12!important;
}
.confirmation-certificate .cc-rites{
    margin-top:2.6mm!important;
    font-size:10.7pt!important;
    line-height:1.12!important;
}
.confirmation-certificate .cc-by{
    margin-top:.5mm!important;
    font-size:9.8pt!important;
}
.confirmation-certificate .cc-minister{
    margin-top:2.6mm!important;
    line-height:1.05!important;
}
.confirmation-certificate .cc-minister-name{
    font-size:10.8pt!important;
}
.confirmation-certificate .cc-small{
    font-size:8.5pt!important;
}
.confirmation-certificate .cc-sponsor{
    grid-template-columns:31mm 1fr!important;
    margin-top:6.2mm!important;
    font-size:9.6pt!important;
}
.confirmation-certificate .cc-bottom{
    column-gap:27mm!important;
    margin-top:5.4mm!important;
    font-size:9.4pt!important;
    line-height:1.22!important;
}
.confirmation-certificate .cc-bottom-row{
    grid-template-columns:18mm 1fr!important;
    min-height:4.2mm!important;
}
.confirmation-certificate .cc-footer{
    left:21mm!important;
    right:21mm!important;
    bottom:9mm!important;
}
.confirmation-certificate .cc-priest{
    font-size:8.8pt!important;
    line-height:1.05!important;
}
.confirmation-certificate .cc-priest strong{
    font-size:9.5pt!important;
}
.confirmation-certificate .cc-priest-title{
    padding-left:10mm!important;
}
.confirmation-certificate .cc-seal{
    font-size:6.5pt!important;
    letter-spacing:2.5px!important;
    line-height:1.35!important;
    padding-bottom:3mm!important;
}


/* FINAL CONFIRMATION SPACING — MORE BREATHABLE LOWER SECTION */
.confirmation-certificate .cc-minister{margin-top:5mm!important;margin-bottom:0!important}
.confirmation-certificate .cc-small{display:block!important;margin-top:1mm!important;line-height:1.2!important}
.confirmation-certificate .cc-sponsor{margin-top:13mm!important;margin-bottom:0!important;grid-template-columns:36mm 1fr!important;column-gap:4mm!important;align-items:baseline!important}
.confirmation-certificate .cc-bottom{margin-top:10mm!important;column-gap:25mm!important;line-height:1.55!important}
.confirmation-certificate .cc-bottom-row{min-height:6.8mm!important;align-items:baseline!important}
.confirmation-certificate .cc-bottom-left .cc-bottom-row{grid-template-columns:22mm 1fr!important;gap:2mm!important}
.confirmation-certificate .cc-bottom-right .cc-bottom-row{display:flex!important;align-items:baseline!important;gap:5px!important;min-height:6.8mm!important;white-space:nowrap!important}
.confirmation-certificate .cc-bottom-right .cc-value{display:inline-block!important;width:auto!important;min-width:0!important;flex:0 0 auto!important}


/* FINAL CONFIRMATION PRIEST POSITION — below Sponsor with breathing room */
.confirmation-certificate .cc-priest-below-sponsor{
    position:relative!important;
    margin-top:13mm!important;
    margin-bottom:10mm!important;
    padding:0!important;
    text-align:left!important;
    font-family:"Bookman Old Style",Bookman,Georgia,serif!important;
    font-size:8.8pt!important;
    line-height:1.12!important;
}
.confirmation-certificate .cc-priest-below-sponsor strong{
    display:block!important;
    font-size:9.5pt!important;
    font-weight:700!important;
}
.confirmation-certificate .cc-priest-below-sponsor .cc-priest-title{
    display:block!important;
    padding-left:10mm!important;
    margin-top:1mm!important;
}
.confirmation-certificate .cc-priest-below-sponsor + .cc-bottom{
    margin-top:0!important;
}

/* FINAL CONFIRMATION PRIEST POSITION — BELOW REG. NO. */
.confirmation-certificate .cc-priest-below-reg{
    position:relative!important;
    margin-top:17mm!important;
    margin-bottom:0!important;
    padding:0!important;
    text-align:left!important;
    font-family:"Bookman Old Style",Bookman,Georgia,serif!important;
    font-size:8.8pt!important;
    line-height:1.15!important;
}
.confirmation-certificate .cc-priest-below-reg strong{
    display:block!important;
    font-size:9.5pt!important;
    font-weight:700!important;
}
.confirmation-certificate .cc-priest-below-reg .cc-priest-title{
    display:block!important;
    padding-left:10mm!important;
    margin-top:1mm!important;
}


/* ============================================================
   CERTIFICATE ADMIN FORM — EASIER SCROLLING
   Keep important controls visible while editing long forms.
============================================================ */
.modal-backdrop .modal,
.modal-backdrop .modal-card,
.modal-backdrop .modal-panel,
.certificate-modal,
.certificate-form-modal {
    max-height: 92vh !important;
}

/* Common modal shell: prevent the whole modal from wandering off-screen. */
.modal-backdrop > div,
.modal-overlay > div {
    max-height: 92vh;
}

/* Sticky modal/header area where supported by the current markup. */
.modal-header,
.certificate-modal-header,
.form-modal-header {
    position: sticky !important;
    top: 0 !important;
    z-index: 30 !important;
    background: #FFFEFA !important;
    border-bottom: 1px solid #F0DFA5 !important;
}

/* Long certificate form content gets its own smooth scroll area. */
.certificate-form,
.certificate-fields,
.modal-body,
.certificate-modal-body {
    scrollbar-gutter: stable;
}

/* Keep bottom Save/Cancel actions visible, so admin does not need
   to repeatedly scroll all the way to the bottom and back. */
.modal-actions,
.form-actions,
.certificate-actions {
    position: sticky !important;
    bottom: 0 !important;
    z-index: 30 !important;
    margin-top: 18px !important;
    padding: 14px 0 4px !important;
    background: linear-gradient(
        to bottom,
        rgba(255,254,250,0),
        #FFFEFA 18%,
        #FFFEFA 100%
    ) !important;
}

/* Long field groups are easier to scan in two columns on desktop. */
@media (min-width: 900px) {
    .certificate-fields,
    .manual-fields-grid,
    .certificate-form-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px 18px;
        align-items: start;
    }

    .certificate-fields > .full,
    .manual-fields-grid > .full,
    .certificate-form-grid > .full,
    .certificate-fields > textarea,
    .manual-fields-grid > textarea {
        grid-column: 1 / -1;
    }
}

/* Mobile remains single-column and easy to scroll. */
@media (max-width: 899px) {
    .certificate-fields,
    .manual-fields-grid,
    .certificate-form-grid {
        grid-template-columns: 1fr !important;
    }
}


/* ============================================================
   CERTIFICATE CATEGORY WORKSPACE
   LEFT: MANUAL CERTIFICATE | RIGHT: CERTIFICATE RECORDS
============================================================ */
.certificate-category-workspace{
    display:grid;
    grid-template-columns:minmax(340px,.9fr) minmax(480px,1.25fr);
    gap:22px;
    align-items:start;
    width:100%;
    margin-top:18px;
}
.certificate-manual-panel,
.certificate-records-panel{
    min-width:0;
    border:1px solid var(--cert-soft-gold,#E7CF82);
    border-radius:20px;
    background:var(--cert-white,#FFFEFA);
    box-shadow:0 12px 32px rgba(59,42,31,.07);
    overflow:hidden;
}
.certificate-column-heading{
    padding:18px 20px 15px;
    border-bottom:1px solid rgba(212,175,55,.35);
    background:linear-gradient(180deg,#FFF9ED,#FFFDF8);
}
.certificate-column-heading h2{
    margin:0 0 5px!important;
    font-size:21px!important;
    color:#3B2A1F!important;
}
.certificate-column-heading p{
    margin:0!important;
    color:#765F50!important;
    font-size:13px!important;
    line-height:1.5!important;
}
.certificate-column-body{
    padding:18px 20px 22px;
}
.certificate-manual-panel .certificate-column-body{
    max-height:calc(100vh - 235px);
    overflow-y:auto;
    scrollbar-gutter:stable;
}
.certificate-records-panel .certificate-column-body{
    max-height:calc(100vh - 235px);
    overflow-y:auto;
    scrollbar-gutter:stable;
}
.certificate-manual-panel .confirmation-entry-card,
.certificate-manual-panel .card,
.certificate-records-panel .cert-category-card,
.certificate-records-panel .card{
    margin:0!important;
    padding:0!important;
    border:0!important;
    border-radius:0!important;
    box-shadow:none!important;
    background:transparent!important;
}
.certificate-manual-panel .confirmation-entry-card > h2,
.certificate-manual-panel .confirmation-entry-card > .muted,
.certificate-records-panel .cert-category-card > h2,
.certificate-records-panel .cert-category-card > .muted{
    display:none!important;
}
@media(max-width:1049px){
    .certificate-category-workspace{
        grid-template-columns:1fr;
    }
    .certificate-manual-panel .certificate-column-body,
    .certificate-records-panel .certificate-column-body{
        max-height:none;
        overflow:visible;
    }
}


/* ============================================================
   ENHANCED MANUAL CERTIFICATE | CERTIFICATE RECORDS
   No inner scrollbars — only the normal page scrolls.
============================================================ */
.certificate-category-workspace{
    grid-template-columns:minmax(380px,.92fr) minmax(520px,1.25fr)!important;
    gap:24px!important;
    align-items:start!important;
    margin-top:20px!important;
}

.certificate-manual-panel,
.certificate-records-panel{
    overflow:visible!important;
    border:1px solid rgba(212,175,55,.48)!important;
    border-radius:22px!important;
    background:#FFFEFA!important;
    box-shadow:0 14px 38px rgba(59,42,31,.075)!important;
}

.certificate-column-heading{
    padding:20px 22px 17px!important;
    background:linear-gradient(180deg,#FFF7DE 0%,#FFFDF7 100%)!important;
    border-bottom:1px solid rgba(212,175,55,.38)!important;
}

.certificate-column-heading h2{
    display:flex!important;
    align-items:center!important;
    gap:9px!important;
    margin:0 0 6px!important;
    font-size:22px!important;
    line-height:1.2!important;
    color:#3B2A1F!important;
}

.certificate-column-heading p{
    margin:0!important;
    max-width:620px!important;
    color:#755719!important;
    font-size:13px!important;
    line-height:1.55!important;
}

.certificate-column-body{
    padding:20px 22px 24px!important;
}

/* Critical change: remove the independent scrolling from BOTH columns. */
.certificate-manual-panel .certificate-column-body,
.certificate-records-panel .certificate-column-body{
    max-height:none!important;
    height:auto!important;
    overflow:visible!important;
    scrollbar-gutter:auto!important;
}

/* Keep the form itself comfortable and readable. */
.certificate-manual-panel input,
.certificate-manual-panel select,
.certificate-manual-panel textarea{
    width:100%!important;
    min-height:44px;
    border-radius:10px!important;
}

.certificate-manual-panel textarea{
    min-height:92px;
    resize:vertical;
}

.certificate-manual-panel label{
    line-height:1.35;
}

/* Records side: compact, clear, and easier to scan. */
.certificate-records-panel .cert-filters{
    margin:0 0 16px!important;
    padding:14px!important;
    border-radius:14px!important;
}

.certificate-records-panel .cert-row{
    margin-bottom:8px!important;
    padding:14px 15px!important;
    border:1px solid rgba(212,175,55,.28)!important;
    border-radius:12px!important;
    background:#FFFEFA!important;
}

.certificate-records-panel .cert-row:hover{
    background:#FFF9ED!important;
    border-color:#D4AF37!important;
}

.certificate-records-panel .cert-empty{
    min-height:130px!important;
}

/* Make the two sections visually self-explanatory. */
.certificate-manual-panel .certificate-column-heading h2::before{
    content:"+";
    display:grid;
    place-items:center;
    width:28px;
    height:28px;
    flex:0 0 28px;
    border-radius:8px;
    background:#F6E8C8;
    color:#95701F;
    font-family:Arial,sans-serif;
    font-size:19px;
    font-weight:700;
}

.certificate-records-panel .certificate-column-heading h2::before{
    content:"≡";
    display:grid;
    place-items:center;
    width:28px;
    height:28px;
    flex:0 0 28px;
    border-radius:8px;
    background:#F6E8C8;
    color:#95701F;
    font-family:Arial,sans-serif;
    font-size:19px;
    font-weight:700;
}

/* Prevent old sticky/scroll rules from fighting this layout. */
.certificate-manual-panel,
.certificate-records-panel,
.certificate-input-column,
.certificate-records-column{
    position:static!important;
    top:auto!important;
    max-height:none!important;
    overflow:visible!important;
}

/* Normal page scrolling, stacked layout on smaller screens. */
@media(max-width:1100px){
    .certificate-category-workspace{
        grid-template-columns:1fr!important;
        gap:18px!important;
    }
}

@media(max-width:650px){
    .certificate-column-heading,
    .certificate-column-body{
        padding-left:16px!important;
        padding-right:16px!important;
    }
    .certificate-column-heading h2{
        font-size:20px!important;
    }
}


/* ============================================================
   FINAL CERTIFICATES WORKSPACE LAYOUT
   Manual Certificate 45% | Certificate Records 55%
   Normal PAGE scrolling only — no inner panel scrollbars.
============================================================ */
.certificate-category-workspace{
    display:grid!important;
    grid-template-columns:minmax(430px,45fr) minmax(560px,55fr)!important;
    gap:24px!important;
    width:100%!important;
    max-width:none!important;
    align-items:start!important;
    margin:20px 0 32px!important;
}

/* Both columns grow naturally with their content. */
.certificate-manual-panel,
.certificate-records-panel{
    position:static!important;
    top:auto!important;
    width:100%!important;
    min-width:0!important;
    height:auto!important;
    min-height:0!important;
    max-height:none!important;
    overflow:visible!important;
    border:1px solid rgba(212,175,55,.48)!important;
    border-radius:20px!important;
    background:#FFFEFA!important;
    box-shadow:0 10px 28px rgba(59,42,31,.065)!important;
}

/* Remove every inner scrolling rule from the two panel bodies. */
.certificate-manual-panel .certificate-column-body,
.certificate-records-panel .certificate-column-body,
.certificate-column-body{
    width:100%!important;
    height:auto!important;
    min-height:0!important;
    max-height:none!important;
    overflow:visible!important;
    overflow-x:visible!important;
    overflow-y:visible!important;
    scrollbar-gutter:auto!important;
    padding:20px!important;
    box-sizing:border-box!important;
}

.certificate-column-heading{
    padding:19px 20px 16px!important;
    border-bottom:1px solid rgba(212,175,55,.38)!important;
    background:linear-gradient(180deg,#FFF8E5 0%,#FFFDF8 100%)!important;
}

.certificate-column-heading h2{
    margin:0 0 5px!important;
    font-size:22px!important;
    line-height:1.25!important;
}

.certificate-column-heading p{
    margin:0!important;
    font-size:13px!important;
    line-height:1.5!important;
}

/* ------------------------------------------------------------
   MANUAL CERTIFICATE
   Give the actual fields enough width. Individual form groups
   can still use their original structure, but nothing is squeezed.
------------------------------------------------------------ */
.certificate-manual-panel form,
.certificate-manual-panel .confirmation-entry-card,
.certificate-manual-panel .certificate-fields,
.certificate-manual-panel .manual-fields-grid,
.certificate-manual-panel .certificate-form-grid{
    width:100%!important;
    max-width:none!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

.certificate-manual-panel .confirmation-entry-card{
    padding:0!important;
    margin:0!important;
    border:0!important;
    box-shadow:none!important;
    background:transparent!important;
}

/* Existing certificate sections/cards stay visually separated. */
.certificate-manual-panel fieldset,
.certificate-manual-panel .form-section,
.certificate-manual-panel .entry-section,
.certificate-manual-panel .manual-section{
    width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

/* Inputs should never become tiny like the screenshot. */
.certificate-manual-panel input:not([type="checkbox"]):not([type="radio"]),
.certificate-manual-panel select,
.certificate-manual-panel textarea{
    display:block!important;
    width:100%!important;
    max-width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

.certificate-manual-panel input:not([type="checkbox"]):not([type="radio"]),
.certificate-manual-panel select{
    min-height:46px!important;
}

.certificate-manual-panel textarea{
    min-height:88px!important;
}

/* Prevent labels/field wrappers from forcing narrow widths. */
.certificate-manual-panel label,
.certificate-manual-panel .field,
.certificate-manual-panel .form-group,
.certificate-manual-panel .input-group,
.certificate-manual-panel .control{
    min-width:0!important;
    max-width:none!important;
    box-sizing:border-box!important;
}

/* Two related fields may sit side-by-side only when enough room exists. */
.certificate-manual-panel .form-row,
.certificate-manual-panel .field-row,
.certificate-manual-panel .two-col,
.certificate-manual-panel .grid-2{
    width:100%!important;
    min-width:0!important;
}

/* ------------------------------------------------------------
   CERTIFICATE RECORDS
------------------------------------------------------------ */
.certificate-records-panel .cert-category-card{
    width:100%!important;
    min-width:0!important;
    padding:0!important;
    margin:0!important;
    border:0!important;
    box-shadow:none!important;
    background:transparent!important;
}

/* Search | Review status | Sort by: keep all three inside panel. */
.certificate-records-panel .cert-filters,
.certificate-records-panel .filters,
.certificate-records-panel .filter-row,
.certificate-records-panel .records-filters{
    display:grid!important;
    grid-template-columns:minmax(0,1.55fr) minmax(145px,.9fr) minmax(130px,.72fr)!important;
    gap:12px!important;
    width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
    align-items:end!important;
}

.certificate-records-panel .cert-filters > *,
.certificate-records-panel .filters > *,
.certificate-records-panel .filter-row > *,
.certificate-records-panel .records-filters > *{
    min-width:0!important;
    max-width:100%!important;
}

.certificate-records-panel input,
.certificate-records-panel select{
    width:100%!important;
    max-width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

/* Saved record cards use full available width. */
.certificate-records-panel .cert-row,
.certificate-records-panel .record-card,
.certificate-records-panel .certificate-record{
    width:100%!important;
    max-width:none!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

/* ------------------------------------------------------------
   RESPONSIVE BEHAVIOR
------------------------------------------------------------ */
@media (max-width:1250px){
    .certificate-category-workspace{
        grid-template-columns:minmax(390px,44fr) minmax(500px,56fr)!important;
        gap:18px!important;
    }
}

@media (max-width:1050px){
    .certificate-category-workspace{
        grid-template-columns:1fr!important;
    }

    .certificate-records-panel .cert-filters,
    .certificate-records-panel .filters,
    .certificate-records-panel .filter-row,
    .certificate-records-panel .records-filters{
        grid-template-columns:minmax(0,1fr) minmax(150px,.55fr)!important;
    }
}

@media (max-width:700px){
    .certificate-column-body,
    .certificate-column-heading{
        padding-left:15px!important;
        padding-right:15px!important;
    }

    .certificate-records-panel .cert-filters,
    .certificate-records-panel .filters,
    .certificate-records-panel .filter-row,
    .certificate-records-panel .records-filters{
        grid-template-columns:1fr!important;
    }

    .certificate-manual-panel .form-row,
    .certificate-manual-panel .field-row,
    .certificate-manual-panel .two-col,
    .certificate-manual-panel .grid-2{
        grid-template-columns:1fr!important;
    }
}

/* Safety override for older layout rules from previous versions. */
.certificate-input-column,
.certificate-records-column{
    position:static!important;
    top:auto!important;
    max-height:none!important;
    overflow:visible!important;
}


/* ============================================================
   CLEAN CERTIFICATE ADMIN LAYOUT — FINAL ORGANIZATION
============================================================ */

/* Give the page enough usable width. */
main,
.main-content,
.content,
.page-content{
    min-width:0!important;
}

/* Balanced workspace */
.certificate-category-workspace{
    display:grid!important;
    grid-template-columns:minmax(500px,1fr) minmax(500px,1fr)!important;
    gap:22px!important;
    align-items:start!important;
    width:100%!important;
}

/* Clean panels */
.certificate-manual-panel,
.certificate-records-panel{
    min-width:0!important;
    width:100%!important;
    overflow:visible!important;
    border-radius:18px!important;
}

.certificate-column-body{
    padding:20px!important;
    overflow:visible!important;
    max-height:none!important;
}

/* ------------------------------------------------------------
   LEFT: MANUAL CERTIFICATE
   IMPORTANT: old form CSS was forcing fields into tiny widths.
   Reset those widths and use a predictable field grid.
------------------------------------------------------------ */
.certificate-manual-panel .confirmation-entry-card,
.certificate-manual-panel form{
    width:100%!important;
    max-width:none!important;
    min-width:0!important;
}

/* Each numbered certificate section */
.certificate-manual-panel fieldset,
.certificate-manual-panel .entry-section,
.certificate-manual-panel .form-section,
.certificate-manual-panel .section-card,
.certificate-manual-panel .certificate-section{
    width:100%!important;
    max-width:none!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

/* Reset hard-coded/narrow wrappers */
.certificate-manual-panel form div,
.certificate-manual-panel form label{
    min-width:0;
    box-sizing:border-box;
}

/* Inputs themselves must fill their wrapper. */
.certificate-manual-panel input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]),
.certificate-manual-panel select,
.certificate-manual-panel textarea{
    width:100%!important;
    max-width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
}

/* Force common field rows into an organized two-column grid. */
.certificate-manual-panel .form-grid,
.certificate-manual-panel .fields-grid,
.certificate-manual-panel .certificate-fields,
.certificate-manual-panel .manual-fields-grid,
.certificate-manual-panel .certificate-form-grid,
.certificate-manual-panel .form-row,
.certificate-manual-panel .field-row{
    display:grid!important;
    grid-template-columns:repeat(2,minmax(0,1fr))!important;
    gap:15px 16px!important;
    width:100%!important;
    max-width:none!important;
    align-items:start!important;
}

/* Any field that is alone/full-width can span both columns. */
.certificate-manual-panel .full,
.certificate-manual-panel .full-width,
.certificate-manual-panel .span-2,
.certificate-manual-panel textarea{
    grid-column:1 / -1;
}

/* ------------------------------------------------------------
   Direct fix for this page's generated field wrappers.
   JS below adds these classes based on actual controls.
------------------------------------------------------------ */
.certificate-manual-panel .organized-field-grid{
    display:grid!important;
    grid-template-columns:repeat(2,minmax(0,1fr))!important;
    gap:15px 16px!important;
    width:100%!important;
    align-items:start!important;
}

.certificate-manual-panel .organized-field{
    width:100%!important;
    min-width:0!important;
    max-width:none!important;
    margin:0!important;
}

.certificate-manual-panel .organized-field > input:not([type="checkbox"]):not([type="radio"]),
.certificate-manual-panel .organized-field > select,
.certificate-manual-panel .organized-field > textarea{
    width:100%!important;
    max-width:none!important;
}

/* ------------------------------------------------------------
   RIGHT: RECORDS
------------------------------------------------------------ */
.certificate-records-panel .cert-filters,
.certificate-records-panel .filters,
.certificate-records-panel .filter-row,
.certificate-records-panel .records-filters{
    display:grid!important;
    grid-template-columns:minmax(0,1.4fr) minmax(145px,.9fr) minmax(130px,.8fr)!important;
    gap:12px!important;
    width:100%!important;
    align-items:end!important;
}

/* Clear button gets a sensible width instead of looking like another filter. */
.certificate-records-panel button[type="reset"],
.certificate-records-panel .clear-filter,
.certificate-records-panel .btn-clear{
    width:auto!important;
    min-width:110px!important;
}

.certificate-records-panel .cert-row,
.certificate-records-panel .record-card{
    width:100%!important;
    min-width:0!important;
}

/* ------------------------------------------------------------
   RESPONSIVE
------------------------------------------------------------ */
@media(max-width:1200px){
    .certificate-category-workspace{
        grid-template-columns:1fr!important;
    }
}

@media(max-width:650px){
    .certificate-manual-panel .organized-field-grid,
    .certificate-manual-panel .form-grid,
    .certificate-manual-panel .fields-grid,
    .certificate-manual-panel .certificate-fields,
    .certificate-manual-panel .manual-fields-grid,
    .certificate-manual-panel .certificate-form-grid,
    .certificate-manual-panel .form-row,
    .certificate-manual-panel .field-row,
    .certificate-records-panel .cert-filters,
    .certificate-records-panel .filters,
    .certificate-records-panel .filter-row,
    .certificate-records-panel .records-filters{
        grid-template-columns:1fr!important;
    }
}


/* ============================================================
   FINAL DIRECT FIX — FORM FIELDS + BUTTONS + RECORD FILTERS
   Overrides legacy rules that were still squeezing controls.
============================================================ */

/* Give Manual Certificate slightly more room because it has many form fields. */
.certificate-category-workspace{
    grid-template-columns:minmax(540px,1.08fr) minmax(480px,.92fr)!important;
    gap:24px!important;
}

/* LEFT PANEL: every numbered section has a clean, consistent layout. */
.certificate-manual-panel .permit-form-section{
    width:100%!important;
    max-width:none!important;
    box-sizing:border-box!important;
    margin:0 0 18px!important;
    padding:18px!important;
    border:1px solid rgba(212,175,55,.55)!important;
    border-radius:16px!important;
    background:#FFFEFA!important;
}

/* CRITICAL: replace old 1.5fr + minmax(240px) rule that caused tiny fields. */
.certificate-manual-panel .confirmation-form-grid{
    display:grid!important;
    grid-template-columns:repeat(2,minmax(0,1fr))!important;
    gap:15px 16px!important;
    width:100%!important;
    max-width:none!important;
    min-width:0!important;
    align-items:start!important;
}

/* If a section has an odd final field, let it use the full row. */
.certificate-manual-panel .confirmation-form-grid > .confirmation-field:last-child:nth-child(odd){
    grid-column:1 / -1!important;
}

/* Field wrappers */
.certificate-manual-panel .confirmation-field{
    display:grid!important;
    grid-template-columns:1fr!important;
    gap:7px!important;
    width:100%!important;
    min-width:0!important;
    max-width:none!important;
    margin:0!important;
}

/* Labels stay above controls and don't wrap into awkward narrow columns. */
.certificate-manual-panel .confirmation-field > span{
    display:flex!important;
    width:100%!important;
    min-width:0!important;
    line-height:1.35!important;
    white-space:normal!important;
}

/* Controls fill the entire field wrapper. */
.certificate-manual-panel .confirmation-field input:not([type="checkbox"]):not([type="radio"]),
.certificate-manual-panel .confirmation-field select,
.certificate-manual-panel .confirmation-field textarea{
    display:block!important;
    width:100%!important;
    min-width:0!important;
    max-width:none!important;
    height:48px!important;
    box-sizing:border-box!important;
    padding:0 14px!important;
    border-radius:11px!important;
}

.certificate-manual-panel .confirmation-field textarea{
    height:auto!important;
    min-height:96px!important;
    padding:12px 14px!important;
}

/* Save button: clear and consistent full-width action. */
.certificate-manual-panel .confirmation-form-actions{
    display:block!important;
    width:100%!important;
    margin-top:4px!important;
}

.certificate-manual-panel .confirmation-save-btn{
    display:flex!important;
    align-items:center!important;
    justify-content:center!important;
    width:100%!important;
    min-width:0!important;
    min-height:52px!important;
    margin:0!important;
    padding:0 20px!important;
    border-radius:12px!important;
    text-align:center!important;
}

/* RIGHT PANEL FILTERS:
   Search gets a full row; Status + Sort share row 2; Clear gets full row 3.
   This prevents cramped/uneven buttons and inputs. */
.certificate-records-panel .cert-filters{
    display:grid!important;
    grid-template-columns:repeat(2,minmax(0,1fr))!important;
    gap:12px!important;
    width:100%!important;
    padding:14px!important;
    box-sizing:border-box!important;
}

.certificate-records-panel .cert-search-wrap{
    grid-column:1 / -1!important;
}

.certificate-records-panel .cert-filters label{
    display:grid!important;
    grid-template-columns:1fr!important;
    gap:7px!important;
    width:100%!important;
    min-width:0!important;
    margin:0!important;
}

.certificate-records-panel .cert-search,
.certificate-records-panel .cert-filters select{
    width:100%!important;
    min-width:0!important;
    max-width:none!important;
    height:48px!important;
    box-sizing:border-box!important;
}

.certificate-records-panel #cert-clear{
    grid-column:1 / -1!important;
    width:100%!important;
    min-width:0!important;
    height:48px!important;
    margin:0!important;
    justify-content:center!important;
}

/* Records remain clean full-width rows. */
.certificate-records-panel .cert-row{
    width:100%!important;
    min-width:0!important;
    box-sizing:border-box!important;
    gap:14px!important;
}

/* No inner scrolling. */
.certificate-manual-panel,
.certificate-records-panel,
.certificate-manual-panel .certificate-column-body,
.certificate-records-panel .certificate-column-body{
    height:auto!important;
    max-height:none!important;
    overflow:visible!important;
}

/* At narrower desktop/tablet widths, stack the two main panels rather than squeeze them. */
@media(max-width:1180px){
    .certificate-category-workspace{
        grid-template-columns:1fr!important;
    }
}

@media(max-width:680px){
    .certificate-manual-panel .confirmation-form-grid,
    .certificate-records-panel .cert-filters{
        grid-template-columns:1fr!important;
    }

    .certificate-manual-panel .confirmation-form-grid > .confirmation-field,
    .certificate-records-panel .cert-search-wrap,
    .certificate-records-panel #cert-clear{
        grid-column:1!important;
    }
}

@media print {
    .cw,
    .cw-toggle,
    .chat-widget,
    .chat-toggle,
    .floating-chat,
    .floating-chat-btn {
        display: none !important;
        visibility: hidden !important;
    }
}

</style>
</head>

<body
    data-live-role="admin"
    data-live-page="dashboard"
    class="admin-dashboard-mobile"
>
<div class="shell">

    <?php include 'includes/sidebar.php'; ?>

    <main class="main">

        <!-- HEADER -->
        <header class="topbar">

            <!-- Original left header area -->
            <div class="dashboard-heading">

                <div class="eyebrow">Parish Records</div>

                <h1>Certificates Compiler</h1>

                <!-- Compact Bible verse -->
                <div class="dashboard-bible-verse">
                    <span class="verse-ornament" aria-hidden="true">✦</span>

                    <span class="verse-quote">
                     “Let your light so shine before men, that they may see your good works.”

                    <span class="verse-reference">
                        — Matthew 5:16
                    </span>
                </div>

            </div>

            <!-- Original right header area: preserved -->
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                <a class="btn light" href="admin-dashboard.php">← Back to dashboard</a>

            </div>

        </header>
<?php if($m=flash('success')):?><div class="alert success"><?=e($m)?></div><?php endif?><?php if($m=flash('error')):?><div class="alert error"><?=e($m)?></div><?php endif?>
<?php if($record):$details=json_decode($record['details_json'],true)?:[];?>
<section class="card cert-record-card">
<div class="cert-print-header">
  <div class="cert-print-cross">†</div>
  <div class="cert-print-parish">SAN VICENTE FERRER PARISH</div>
  <div class="cert-print-subtitle"><?=e($certificateTemplates[$record['category']]['print_heading']??'CERTIFICATE RECORD')?></div>
  <div class="cert-print-reference">Reference No.: <strong><?=e($record['reference_no']??'Manual record')?></strong></div>
</div>
<div class="cert-actions no-print"><?php if($requestId):?><a class="btn light" href="certificate-requests.php?id=<?=(int)$requestId?>">← Back to certificate request</a><?php else:?><a class="btn light" href="certificates.php?category=<?=e($record['category'])?>">← Back to records</a><?php endif?><button class="btn" type="button" id="printCertificateBtn"><?= $record['category']==='confirmation'?'Print Confirmation Certificate':($record['category']==='baptism'?'Print Baptismal Certificate':($record['category']==='marriage'?'Print Marriage Certificate':($record['category']==='funeral'?'Print Death / Funeral Certificate':($record['category']==='permit'?'Print Permit':'Print record')))) ?></button></div>
<div class="eyebrow"><?=e($certificateTemplates[$record['category']]['display_subtitle']??($subs[$record['category']]??'Parish Record'))?></div><h2><?=e($certificateTemplates[$record['category']]['display_title']??($kinds[$record['category']]??'Certificate Record'))?></h2><h2><?=e($record['person_name'])?></h2><?php if($record['secondary_name']):?><p><?=e($record['secondary_name'])?></p><?php endif?>
<p class="muted">Date: <?=e($record['event_date']??'—')?> · Reference: <?=e($record['reference_no']??'Manual record')?> · <?= $record['reviewed_at']?'Reviewed':'Pending admin review' ?></p>
<?php
// Display the saved corrected values first, falling back to original booking fields.
$details=cert_editable_details($pdo,$record);
if($record['category']==='permit'):
 $permitTemplate=$certificateTemplates['permit'];
 $isRequestPermit=!empty($details['permit_parish'])||!empty($details['permit_for'])||!empty($details['permit_name']);

 /* Older manual Compiler permit (unchanged) */
 $permitType=confirmation_value($details,'permit_type','PARISH PERMIT');
 $permitAddress=confirmation_value($details,'address','____________________________');
 $permitSituation=confirmation_value($details,'situation','');
 $permitPurpose=confirmation_value($details,'purpose','');
 $permitAdditional=confirmation_value($details,'additional_details','');
 $permitIssued=confirmation_date_parts(confirmation_value($details,'date_issued',(string)($record['event_date']??date('Y-m-d'))));
 $permitPriest=confirmation_value($details,'priest_name',$permitTemplate['priest_name']);
 $permitPriestTitle=confirmation_value($details,'priest_title',$permitTemplate['priest_title']);

 /* Permit from a parishioner request OR the new manual form: letter layout */
 if($isRequestPermit){
  $rpName=confirmation_value($details,'permit_name',(string)$record['person_name']);
  $rpParish=confirmation_value($details,'permit_parish','');
  $rpParishAddress=confirmation_value($details,'permit_parish_address','');
  $rpFather=confirmation_value($details,'permit_reverend_father','');
  $rpFor=trim(confirmation_value($details,'permit_for',''));
  $rpPriest=confirmation_value($details,'permit_parish_priest',$permitTemplate['priest_name']);

  $fmtDate=function(string $d,string $fallback=''):string{
   $d=trim($d); if($d==='')return $fallback;
   try{return (new DateTimeImmutable($d))->format('F d, Y');}catch(Throwable $e){return $d;}
  };
  $rpIssuedText=mb_strtoupper($fmtDate(confirmation_value($details,'permit_date_issued',date('Y-m-d'))));
  $rpValidText=$fmtDate(confirmation_value($details,'event_date',(string)($record['event_date']??'')));

  /* Checklist: automatically tick the service that matches "Permit for",
     otherwise tick OTHERS and print the typed text. */
  $rpServices=['Baptism','Confirmation','Marriage','Funeral Mass','House Blessing','Annointing of the Sick'];
  $rpNorm=fn(string $s)=>preg_replace('/[^a-z]/','',mb_strtolower($s));
  $rpAliases=[
   'Baptism'=>['baptism','binyag'],
   'Confirmation'=>['confirmation','kumpil'],
   'Marriage'=>['marriage','wedding','kasal'],
   'Funeral Mass'=>['funeralmass','funeral','burial','libing'],
   'House Blessing'=>['houseblessing','blessing'],
   'Annointing of the Sick'=>['annointingofthesick','anointingofthesick','anointing','annointing']
  ];
  $rpChecked=null;
  if(!preg_match('/^others?\s*:/i',$rpFor)){
   $n=$rpNorm($rpFor);
   foreach($rpAliases as $svc=>$words){
    if(in_array($n,$words,true)){$rpChecked=$svc;break;}
   }
  }
  $rpOtherText='';
  if($rpChecked===null && $rpFor!==''){
   $rpOtherText=preg_replace('/^others?\s*:\s*/i','',$rpFor);
  }
 }
?>
<div class="permit-certificate" id="permitCertificate">
 <div class="pc-frame<?= $isRequestPermit?' pc-letter':'' ?>">
  <header class="pc-header">
   <img class="pc-logo pc-logo-left" src="../assets/img/logo1.png" alt="">
   <img class="pc-logo pc-logo-right" src="../assets/img/logo2.png" alt="">
   <div class="pc-arch">ARCHDIOCESE OF CEBU</div>
   <div class="pc-parish">SAN VICENTE FERRER PARISH</div>
   <div class="pc-address">San Vicente, Liloan, Cebu, 6002 Philippines</div>
   <div class="pc-est">est. 05 September 2013</div>
  </header>

<?php if($isRequestPermit): ?>
  <div class="pcl-date"><?=e($rpIssuedText)?></div>

  <div class="pcl-to">
   <div>TO THE PARISH PRIEST</div>
   <div><?=e(mb_strtoupper($rpParish))?></div>
   <div><?=e(mb_strtoupper($rpParishAddress))?></div>
  </div>

  <p class="pcl-father">Reverend Father: <?=e($rpFather)?></p>

  <p class="pcl-permission">I have given my permission to <strong><u><?=e($rpName)?></u></strong>, the service/s he/she needs in your parish.</p>

  <ul class="pcl-checks">
   <?php foreach($rpServices as $svc): ?>
    <li><span class="pcl-box"><?= $rpChecked===$svc?'✕':'' ?></span><?=e(mb_strtoupper($svc))?></li>
   <?php endforeach; ?>
   <li><span class="pcl-box"><?= $rpOtherText!==''?'✕':'' ?></span>OTHERS<?= $rpOtherText!==''?': '.e(mb_strtoupper($rpOtherText)):'' ?></li>
  </ul>

  <p class="pcl-valid">This permit is valid until <?=e($rpValidText!==''?$rpValidText:'____________')?>.</p>

  <div class="pcl-footer">
   <div class="pcl-signatory"><strong><?=e($rpPriest)?></strong><span>Parish Priest</span></div>
   <div class="pcl-seal">Parish<br>Seal</div>
  </div>

<?php else: ?>
  <div class="pc-title"><?=e($permitType!==''?mb_strtoupper($permitType):$permitTemplate['title'])?></div>
  <div class="pc-divider"><span></span>✦<span></span></div>
  <main class="pc-body">
   <p class="pc-intro"><?=e($permitTemplate['intro_heading'])?></p>
   <p><?=e($permitTemplate['certify_text'])?></p>
   <div class="pc-name"><?=e((string)$record['person_name'])?></div>
   <div class="pc-info"><strong><?=e($permitTemplate['address_label'])?></strong><span><?=e($permitAddress)?></span></div>
   <?php if($permitSituation!==''):?><section class="pc-text-block"><strong><?=e($permitTemplate['situation_label'])?></strong><p><?=nl2br(e($permitSituation))?></p></section><?php endif?>
   <?php if($permitPurpose!==''):?><section class="pc-text-block"><strong><?=e($permitTemplate['purpose_label'])?></strong><p><?=nl2br(e($permitPurpose))?></p></section><?php endif?>
   <?php if($permitAdditional!==''):?><section class="pc-text-block"><strong><?=e($permitTemplate['additional_label'])?></strong><p><?=nl2br(e($permitAdditional))?></p></section><?php endif?>
   <p class="pc-issued"><?=e($permitTemplate['issued_text'])?> <strong><?=e($permitIssued['day'])?></strong> day of <strong><?=e($permitIssued['month'])?></strong>, <strong><?=e($permitIssued['year'])?></strong> <?=e($permitTemplate['issued_place_text'])?></p>
  </main>
  <footer class="pc-footer">
   <div class="pc-reference"><?=e($permitTemplate['reference_label'])?><br><strong><?=e((string)($record['reference_no']??'—'))?></strong></div>
   <div class="pc-signatory"><strong><?=e($permitPriest)?></strong><span><?=e($permitPriestTitle)?></span></div>
  </footer>
<?php endif; ?>
 </div>
</div>
<?php endif; ?>
<?php
if($record['category']==='baptism'):
 /* Baptism certificate dates: the 'On the __ day of __ __' line is ALWAYS the child's date of birth. */
/* Source mapping:
   - Baptism SERVICE booking: child_dob = DOB, record event_date = baptism appointment date.
   - Baptism CERTIFICATE REQUEST: event_date = DOB, details[baptism_date] = baptism/sacrament date. */
$bcDateOfBirth=confirmation_value($details,'child_dob',confirmation_value($details,'birth_date',confirmation_value($details,'date_of_birth','')));
if($bcDateOfBirth==='' && !empty($record['certificate_request_id'])){
    $bcDateOfBirth=confirmation_value($details,'event_date',trim((string)($record['event_date']??'')));
}
$bcBorn=confirmation_date_parts($bcDateOfBirth);

$bcBaptismDate=confirmation_value($details,'baptism_date','');
if($bcBaptismDate===''){
    $bcBaptismDate=confirmation_value($details,'appointment_date','');
}
if($bcBaptismDate==='' && empty($record['certificate_request_id'])){
    $bcBaptismDate=trim((string)($record['event_date']??''));
}
$bcBaptism=confirmation_date_parts($bcBaptismDate);$bcIssued=confirmation_date_parts(confirmation_value($details,'date_issued',date('Y-m-d')));
 $bcFather=confirmation_value($details,'father_full_name',confirmation_value($details,'father_name','____________________________'));$bcMother=confirmation_value($details,'mother_maiden_name',confirmation_value($details,'mother_name','____________________________'));
 $bcName=confirmation_value($details,'child_full_name',(string)$record['person_name']);
 $bcBirthPlace=confirmation_value($details,'child_birth_place',confirmation_value($details,'birth_place',confirmation_value($details,'place_of_birth','________________')));
 $bcResidence=confirmation_value($details,'residence',confirmation_value($details,'address','________________'));
 $bcPurpose=confirmation_value($details,'certificate_purpose',confirmation_value($details,'purpose','________________'));
 $bcSponsors=trim((string)($details['sponsor_names']??''));
 if($bcSponsors==='')$bcSponsors=trim(implode('  ,  ',array_filter([confirmation_value($details,'principal_male_godparent'),confirmation_value($details,'principal_female_godparent')])));
 if($bcSponsors==='')$bcSponsors=confirmation_value($details,'sponsor_name',confirmation_value($details,'sponsors',''));
 if(!empty($details['additional_godparents'])){ $extra=json_decode((string)$details['additional_godparents'],true); if(is_array($extra)){ $extra=array_values(array_filter(array_map('trim',$extra))); if($extra)$bcSponsors.=($bcSponsors!==''?'  ,  ':'').implode('  ,  ',$extra); } }
 if($bcSponsors==='')$bcSponsors='____________________________';
?>
<div class="baptism-certificate" id="baptismCertificate"><img class="bc-template-bg" src="../assets/img/baptismal-template.jpg" alt=""><img class="bc-watermark" src="../assets/img/baptism-saint.png" alt=""><div class="bc-inner"><header class="bc-header"><img class="bc-logo bc-logo-left" src="../assets/img/logo1.png" alt=""><img class="bc-logo bc-logo-right" src="../assets/img/logo2.png" alt=""><div class="bc-arch">ARCHDIOCESE OF CEBU</div><div class="bc-parish">SAN VICENTE FERRER PARISH</div><div class="bc-address">San Vicente, Liloan, Cebu, 6002 Philippines</div><div class="bc-est">est. 05 September 2013</div></header><div class="bc-title"><?=e($baptismTemplate['title'])?></div><img class="bc-divider" src="../assets/img/divider.png" alt=""><main class="bc-body"><div class="bc-certify"><?=e($baptismTemplate['certify_text'])?></div><div class="bc-name"><?=e($bcName)?></div><div class="bc-line"><?=e($baptismTemplate['born_text'])?> <span class="bc-value"><?=e($bcBirthPlace)?></span></div><div class="bc-line"><?=e($baptismTemplate['born_date_text'])?> <span class="bc-value"><?=e($bcBorn['day'])?></span> <?=e($baptismTemplate['day_of_text'])?> <span class="bc-value"><?=e($bcBorn['month'])?></span> <span class="bc-value"><?=e($bcBorn['year'])?></span></div><div class="bc-line"><?=e($baptismTemplate['child_text'])?> <span class="bc-value"><?=e($bcFather)?></span> <?=e($baptismTemplate['and_text'])?> <span class="bc-value"><?=e($bcMother)?></span></div><div class="bc-line"><?=e($baptismTemplate['resident_text'])?> <span class="bc-value"><?=e($bcResidence)?></span></div><div class="bc-line bc-baptized"><?=e($baptismTemplate['baptized_text'])?> <span class="bc-value"><?=e($bcBaptism['day'])?></span> day of <span class="bc-value"><?=e($bcBaptism['month'])?></span> <span class="bc-value"><?=e($bcBaptism['year'])?></span></div><div class="bc-rites"><?=e($baptismTemplate['rites_line1'])?><br><?=e($baptismTemplate['rites_line2'])?><span class="bc-by"><?=e($baptismTemplate['by_text'])?></span></div><div class="bc-minister"><span class="bc-minister-name"><?=e(confirmation_value($details,'minister_name',trim((string)$baptismTemplate['minister_name'])!==''?(string)$baptismTemplate['minister_name']:'________________'))?></span><br><span class="bc-small"><?=e($baptismTemplate['minister_label'])?></span></div><div class="bc-sponsor"><span class="bc-sponsor-label"><?=e($baptismTemplate['sponsor_label'])?></span>&nbsp;&nbsp;&nbsp; <span class="bc-value"><?=e($bcSponsors)?></span></div><div class="bc-bottom"><div><div class="bc-bottom-row"><span><?=e($baptismTemplate['book_label'])?></span><span><?=e(confirmation_value($details,'book_no','_____'))?></span></div><div class="bc-bottom-row"><span><?=e($baptismTemplate['page_label'])?></span><span><?=e(confirmation_value($details,'page_no','_____'))?></span></div><div class="bc-bottom-row"><span><?=e($baptismTemplate['reg_label'])?></span><span><?=e(confirmation_value($details,'reg_no','_____'))?></span></div></div><div class="bc-bottom-right"><div class="bc-bottom-row"><span><?=e($baptismTemplate['purpose_label'])?></span><span class="bc-bottom-value"><?=e($bcPurpose)?></span></div><div class="bc-bottom-row bc-annotation-row"><span><?=e($baptismTemplate['annotation_label'])?></span><span class="bc-annotation-value"><?=e(confirmation_value($details,'annotation',''))?></span></div><div class="bc-bottom-row"><span><?=e($baptismTemplate['issued_label'])?></span><span class="bc-bottom-value"><?=e($bcIssued['full'])?></span></div></div></div></main><footer class="bc-footer"><div class="bc-priest"><strong><?=e($baptismTemplate['priest_name'])?></strong><span class="bc-priest-title"><?=e($baptismTemplate['priest_title'])?></span></div><div class="bc-seal"><?=nl2br(e($baptismTemplate['seal_text']))?></div></footer></div></div>
<?php endif; ?>
<?php if($record['category']==='confirmation'):
 $ccBaptism=confirmation_date_parts(confirmation_value($details,'baptism_date'));$ccConfirmation=confirmation_date_parts((string)($record['event_date']??confirmation_value($details,'event_date')));$ccIssued=confirmation_date_parts(confirmation_value($details,'date_issued',date('Y-m-d')));
?>
<div class="confirmation-certificate" id="confirmationCertificate">
  <img class="cc-template-bg" src="../assets/img/confirmation-template.jpg" alt="" aria-hidden="true">
  <img class="cc-watermark" src="../assets/img/confirmation-cross.png" alt="">
  <div class="cc-inner">
    <header class="cc-header">
      <img class="cc-logo cc-logo-left" src="../assets/img/logo1.png" alt="Archdiocese of Cebu logo">
      <img class="cc-logo cc-logo-right" src="../assets/img/logo2.png" alt="San Vicente Ferrer Parish logo">
      <div class="cc-arch">ARCHDIOCESE OF CEBU</div>
      <div class="cc-parish">SAN VICENTE FERRER PARISH</div>
      <div class="cc-address">Liloan, Cebu, 6002 Philippines</div>
      <div class="cc-est">est. 05 September 2013</div>
    </header>

    <div class="cc-title"><?=e($confirmationTemplate['title'])?></div>
    <img class="cc-divider" src="../assets/img/divider.png" alt="">

    <main class="cc-body">
      <div class="cc-certify"><?=e($confirmationTemplate['certify_text'])?></div>
      <div class="cc-name"><?=e($record['person_name'])?></div>

      <div class="cc-line">
        <?=e($confirmationTemplate['parent_text'])?>
        <span class="cc-value"><?=e(confirmation_value($details,'father_name','____________________________'))?></span>
        <?=e($confirmationTemplate['and_text'])?>
        <span class="cc-value"><?=e(confirmation_value($details,'mother_maiden_name','____________________________'))?></span>
      </div>

      <div class="cc-line">
        <?=e($confirmationTemplate['baptized_text'])?>
        <span class="cc-value"><?=e(confirmation_value($details,'baptism_place','____________________________'))?></span>
      </div>

      <div class="cc-line">
        <?=e($confirmationTemplate['baptism_date_text'])?> <span class="cc-value"><?=e($ccBaptism['day'])?></span>
        <?=e($confirmationTemplate['day_of_text'])?> <span class="cc-value"><?=e($ccBaptism['month'])?></span>
        <span class="cc-value"><?=e($ccBaptism['year'])?></span>
      </div>

      <div class="cc-confirmed">
        <?=e($confirmationTemplate['confirmed_text'])?> <span class="cc-value"><?=e($ccConfirmation['day'])?></span>
        day of <span class="cc-value"><?=e($ccConfirmation['month'])?></span>
        <span class="cc-value"><?=e($ccConfirmation['year'])?></span>
      </div>

      <div class="cc-rites">
        <?=e($confirmationTemplate['rites_line1'])?><br>
        <?=e($confirmationTemplate['rites_line2'])?>
        <span class="cc-by"><?=e($confirmationTemplate['by_text'])?></span>
      </div>

      <div class="cc-minister">
        <span class="cc-minister-name"><?=e(confirmation_value($details,'minister_name',trim((string)$confirmationTemplate['minister_name'])!==''?(string)$confirmationTemplate['minister_name']:'____________________________'))?></span><br>
        <span class="cc-small"><?=e($confirmationTemplate['minister_label'])?></span>
      </div>

      <div class="cc-sponsor">
        <strong><?=e($confirmationTemplate['sponsor_label'])?></strong>
        <span class="cc-value"><?=e(confirmation_value($details,'sponsor_name',confirmation_value($details,'sponsor_names','____________________________')))?></span>
      </div>

      <div class="cc-bottom">
        <div class="cc-bottom-left">
          <div class="cc-bottom-row"><span><?=e($confirmationTemplate['book_label'])?></span><span><?=e(confirmation_value($details,'book_no','__________'))?></span></div>
          <div class="cc-bottom-row"><span><?=e($confirmationTemplate['page_label'])?></span><span><?=e(confirmation_value($details,'page_no','__________'))?></span></div>
          <div class="cc-bottom-row"><span><?=e($confirmationTemplate['reg_label'])?></span><span><?=e(confirmation_value($details,'reg_no','__________'))?></span></div>

          <div class="cc-priest cc-priest-below-reg">
            <strong><?=e($confirmationTemplate['priest_name'])?></strong>
            <span class="cc-priest-title"><?=e($confirmationTemplate['priest_title'])?></span>
          </div>
        </div>
        <div class="cc-bottom-right">
          <div class="cc-bottom-row"><span><?=e($confirmationTemplate['purpose_label'])?></span><span class="cc-value"><?=e(confirmation_value($details,'purpose','________________'))?></span></div>
          <div class="cc-bottom-row"><span><?=e($confirmationTemplate['issued_label'])?></span><span class="cc-value"><?=e($ccIssued['full'])?></span></div>
        </div>
      </div>
    </main>

    <footer class="cc-footer">
      <div></div>
      <div class="cc-seal"><?=nl2br(e($confirmationTemplate['seal_text']))?></div>
    </footer>
  </div>
</div>
<?php endif; ?>

<?php if($record['category']==='marriage'):
 $marriageTemplate=$certificateTemplates['marriage'];
 $mcGroom=confirmation_value($details,'groom_full_name',(string)$record['person_name']);
 $mcBride=confirmation_value($details,'bride_full_name',(string)($record['secondary_name']??''));
 $mcGroomDob=confirmation_date_parts(confirmation_value($details,'groom_dob',confirmation_value($details,'groom_birth_date','')));
 $mcBrideDob=confirmation_date_parts(confirmation_value($details,'bride_dob',confirmation_value($details,'bride_birth_date','')));
 $mcMarriageDate=confirmation_date_parts(confirmation_value($details,'marriage_date',confirmation_value($details,'event_date',(string)($record['event_date']??''))));
 $mcPlace=confirmation_value($details,'marriage_place',confirmation_value($details,'venue',confirmation_value($details,'church','San Vicente Ferrer Parish')));
 $mcPurpose=confirmation_value($details,'purpose',confirmation_value($details,'certificate_purpose','Official parish record / legal purpose'));
 $mcIssued=confirmation_date_parts(confirmation_value($details,'date_issued',date('Y-m-d')));
 $mcPriest=confirmation_value($details,'priest_name',$marriageTemplate['priest_name']);
 $mcPriestTitle=confirmation_value($details,'priest_title',$marriageTemplate['priest_title']);
?>
<div class="marriage-certificate" id="marriageCertificate">
 <div class="mc-frame">
  <header class="mc-header">
   <img class="mc-logo mc-logo-left" src="../assets/img/logo1.png" alt="">
   <img class="mc-logo mc-logo-right" src="../assets/img/logo2.png" alt="">
   <div class="mc-arch">ARCHDIOCESE OF CEBU</div>
   <div class="mc-parish">SAN VICENTE FERRER PARISH</div>
   <div class="mc-address">San Vicente, Liloan, Cebu, 6002 Philippines</div>
   <div class="mc-est">est. 05 September 2013</div>
  </header>
  <div class="mc-title"><?=e($marriageTemplate['title'])?></div>
  <div class="mc-divider"><span></span>✦<span></span></div>
  <main class="mc-body">
   <p class="mc-intro"><?=e($marriageTemplate['intro_heading'])?></p>
   <p class="mc-certify-text"><?=e($marriageTemplate['certify_text'])?></p>
   <div class="mc-couple">
    <div class="mc-person-card"><span class="mc-person-label"><?=e($marriageTemplate['groom_label'])?></span><div class="mc-person"><?=e($mcGroom)?></div></div>
    <div class="mc-person-card"><span class="mc-person-label"><?=e($marriageTemplate['bride_label'])?></span><div class="mc-person"><?=e($mcBride)?></div></div>
   </div>
   <div class="mc-and"><?=e($marriageTemplate['union_text'])?></div>
   <div class="mc-details-title"><?=e($marriageTemplate['details_title'])?></div>
   <div class="mc-info-grid">
    <div class="mc-info"><strong><?=e($marriageTemplate['groom_dob_label'])?></strong><span><?=e($mcGroomDob['full'])?></span></div>
    <div class="mc-info"><strong><?=e($marriageTemplate['bride_dob_label'])?></strong><span><?=e($mcBrideDob['full'])?></span></div>
    <div class="mc-info"><strong><?=e($marriageTemplate['marriage_date_label'])?></strong><span><?=e($mcMarriageDate['full'])?></span></div>
    <div class="mc-info"><strong><?=e($marriageTemplate['marriage_place_label'])?></strong><span><?=e($mcPlace)?></span></div>
   </div>
   <div class="mc-statement"><strong><?=e($marriageTemplate['purpose_label'])?></strong> <?=e($mcPurpose)?></div>
   <p class="mc-issued"><?=e($marriageTemplate['issued_text'])?> <strong><?=e($mcIssued['day'])?></strong> day of <strong><?=e($mcIssued['month'])?></strong>, <strong><?=e($mcIssued['year'])?></strong> <?=e($marriageTemplate['issued_place_text'])?></p>
  </main>
  <footer class="mc-footer">
   <div class="mc-reference"><?=e($marriageTemplate['reference_label'])?><br><strong><?=e((string)($record['reference_no']??'—'))?></strong></div>
   <div class="mc-signatory"><strong><?=e($mcPriest)?></strong><span><?=e($mcPriestTitle)?></span></div>
  </footer>
 </div>
</div>
<?php endif; ?>

<?php if($record['category']==='funeral'):
 $funeralTemplate=$certificateTemplates['funeral'];
 $fcName=confirmation_value($details,'deceased_name',(string)$record['person_name']);
 $fcDobRaw=trim(confirmation_value($details,'date_of_birth',confirmation_value($details,'deceased_dob',confirmation_value($details,'birth_date',''))));
 $fcDob=confirmation_date_parts($fcDobRaw);
 $fcDeathRaw=trim(confirmation_value($details,'date_of_death',confirmation_value($details,'death_date',confirmation_value($details,'event_date',(string)($record['event_date']??'')))));
 $fcDeath=confirmation_date_parts($fcDeathRaw);
 $fcAge=trim(confirmation_value($details,'age',confirmation_value($details,'deceased_age','')));
 $fcAddress=trim(confirmation_value($details,'address',confirmation_value($details,'residence','')));
 $fcBurial=confirmation_value($details,'burial_place',confirmation_value($details,'cemetery',confirmation_value($details,'resting_place','')));
 $fcPurpose=confirmation_value($details,'purpose',confirmation_value($details,'certificate_purpose','Official parish record / legal purpose'));
 $fcIssued=confirmation_date_parts(confirmation_value($details,'date_issued',date('Y-m-d')));
 $fcPriest=confirmation_value($details,'priest_name',$funeralTemplate['priest_name']);
 $fcPriestTitle=confirmation_value($details,'priest_title',$funeralTemplate['priest_title']);
?>
<div class="funeral-certificate" id="funeralCertificate">
 <div class="fc-frame">
  <header class="fc-header">
   <img class="fc-logo fc-logo-left" src="../assets/img/logo1.png" alt="">
   <img class="fc-logo fc-logo-right" src="../assets/img/logo2.png" alt="">
   <div class="fc-arch">ARCHDIOCESE OF CEBU</div>
   <div class="fc-parish">SAN VICENTE FERRER PARISH</div>
   <div class="fc-address">San Vicente, Liloan, Cebu, 6002 Philippines</div>
   <div class="fc-est">est. 05 September 2013</div>
  </header>
  <div class="fc-title"><?=e($funeralTemplate['title'])?></div>
  <div class="fc-divider"><span></span>✦<span></span></div>
  <main class="fc-body">
   <p class="fc-intro"><?=e($funeralTemplate['intro_heading'])?></p>
   <p><?=e($funeralTemplate['certify_text'])?></p>
   <div class="fc-name"><?=e($fcName)?></div>
   <div class="fc-info-grid">
    <div class="fc-info"><strong><?=e($funeralTemplate['dob_label'])?></strong><span><?=e($fcDobRaw !== '' ? $fcDob['full'] : '')?></span></div>
    <div class="fc-info"><strong><?=e($funeralTemplate['age_label'])?></strong><span><?=e($fcAge)?></span></div>
    <div class="fc-info"><strong><?=e($funeralTemplate['death_date_label'])?></strong><span><?=e($fcDeathRaw !== '' ? $fcDeath['full'] : '')?></span></div>
    <div class="fc-info"><strong><?=e($funeralTemplate['address_label'])?></strong><span><?=e($fcAddress)?></span></div>
    <?php if($fcBurial!==''):?><div class="fc-info"><strong><?=e($funeralTemplate['burial_label'])?></strong><span><?=e($fcBurial)?></span></div><?php endif?>
   </div>
   <div class="fc-statement"><strong><?=e($funeralTemplate['purpose_label'])?></strong> <?=e($fcPurpose)?></div>
   <p class="fc-issued"><?=e($funeralTemplate['issued_text'])?> <strong><?=e($fcIssued['day'])?></strong> day of <strong><?=e($fcIssued['month'])?></strong>, <strong><?=e($fcIssued['year'])?></strong> <?=e($funeralTemplate['issued_place_text'])?></p>
  </main>
  <footer class="fc-footer">
   <div class="fc-reference"><?=e($funeralTemplate['reference_label'])?><br><strong><?=e((string)($record['reference_no']??'—'))?></strong></div>
   <div class="fc-signatory"><strong><?=e($fcPriest)?></strong><span><?=e($fcPriestTitle)?></span></div>
  </footer>
 </div>
</div>
<?php endif; ?>

<?php $activeTemplate=$certificateTemplates[$record['category']]??[]; if($record['category']!=='confirmation' && trim((string)($activeTemplate['intro_text']??''))!==''):?><p class="cert-template-body-text"><?=e($activeTemplate['intro_text'])?></p><?php endif?><?php if(trim((string)($activeTemplate['additional_text']??''))!==''):?><p class="cert-template-body-text"><?=nl2br(e($activeTemplate['additional_text']))?></p><?php endif?>
<?php
$sections=certificate_sections((string)$record['category']);
$used=[];
$shownValues=[];
foreach($sections as $sectionTitle=>$fields):
 $present=[];
 foreach($fields as $key=>$label){
  if(!array_key_exists($key,$details)||certificate_is_private_key($key))continue;
  $value=$details[$key];
  if(!is_scalar($value)||trim((string)$value)===''||in_array(strtolower(trim((string)$value)),['not provided','n/a','null'],true))continue;
  $normalized=mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$value)));
  if(isset($shownValues[$normalized]))continue;
  $present[$key]=$label;
  $used[$key]=true;
  $shownValues[$normalized]=true;
 }
 if(!$present)continue;
?><section class="cert-section"><h3><?=e($sectionTitle)?></h3><div class="cert-detail"><?php foreach($present as $key=>$label):?><div><strong><?=e($label)?></strong><?=e(certificate_display_value($details[$key]))?></div><?php endforeach?></div></section><?php endforeach;

// Show only additional filled-in information that has not already appeared.
$remaining=[];
foreach($details as $key=>$value){
 if(isset($used[$key])||certificate_is_private_key((string)$key)||!is_scalar($value))continue;
 $val=trim((string)$value);
 if($val===''||in_array(strtolower($val),['not provided','n/a','null'],true))continue;
 $remaining[$key]=$value;
}
if($remaining):
 $displaySections=cert_request_sections($remaining,(string)$record['category']);
 foreach($displaySections as $sectionTitle=>$sectionFields):
  $visibleFields=[];
  foreach($sectionFields as $fieldLabel=>$fieldValue){
   if(!is_scalar($fieldValue))continue;
   $value=trim((string)$fieldValue);
   if($value===''||in_array(strtolower($value),['not provided','n/a','null'],true))continue;
   $normalized=mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)));
   if(isset($shownValues[$normalized]))continue;
   $visibleFields[$fieldLabel]=$value;
   $shownValues[$normalized]=true;
  }
  if(!$visibleFields)continue;
?>
<section class="cert-section"><h3><?=e($sectionTitle)?></h3><div class="cert-detail">
<?php foreach($visibleFields as $fieldLabel=>$fieldValue): ?>
<div><strong><?=e($fieldLabel)?></strong><?=e($fieldValue)?></div>
<?php endforeach; ?>
</div></section>
<?php endforeach; endif; ?>
<?php if($record['category']==='confirmation'):?>
<div class="cert-template-overlay no-print" id="cert-template-modal" hidden><div class="cert-template-dialog" role="dialog" aria-modal="true" aria-labelledby="cert-template-title"><div class="cert-template-head"><div><h2 id="cert-template-title">Edit Confirmation Certificate Content</h2><p class="muted">Change the fixed wording printed on every Confirmation Certificate.</p></div><button class="cert-template-close" type="button" id="close-cert-template" aria-label="Close">×</button></div><div class="cert-template-note">Names, dates, sponsors, registry numbers and other parishioner values remain dynamic. These settings only change the certificate wording.</div><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="template_certificate"><input type="hidden" name="template_category" value="confirmation"><input type="hidden" name="return_id" value="<?=(int)$record['id']?>"><div class="cert-template-grid"><label>Certificate title<input type="text" name="template[title]" value="<?=e($confirmationTemplate['title'])?>" maxlength="500"></label><label>Intro text<input type="text" name="template[certify_text]" value="<?=e($confirmationTemplate['certify_text'])?>" maxlength="500"></label><label>Parent text<input type="text" name="template[parent_text]" value="<?=e($confirmationTemplate['parent_text'])?>" maxlength="500"></label><label>And text<input type="text" name="template[and_text]" value="<?=e($confirmationTemplate['and_text'])?>" maxlength="500"></label><label>Baptism place text<input type="text" name="template[baptized_text]" value="<?=e($confirmationTemplate['baptized_text'])?>" maxlength="500"></label><label>Baptism date text<input type="text" name="template[baptism_date_text]" value="<?=e($confirmationTemplate['baptism_date_text'])?>" maxlength="500"></label><label>Day/month connector<input type="text" name="template[day_of_text]" value="<?=e($confirmationTemplate['day_of_text'])?>" maxlength="500"></label><label>Confirmation statement<input type="text" name="template[confirmed_text]" value="<?=e($confirmationTemplate['confirmed_text'])?>" maxlength="500"></label><label>Rites text — line 1<input type="text" name="template[rites_line1]" value="<?=e($confirmationTemplate['rites_line1'])?>" maxlength="500"></label><label>Rites text — line 2<input type="text" name="template[rites_line2]" value="<?=e($confirmationTemplate['rites_line2'])?>" maxlength="500"></label><label>By text<input type="text" name="template[by_text]" value="<?=e($confirmationTemplate['by_text'])?>" maxlength="500"></label><label>Minister label<input type="text" name="template[minister_label]" value="<?=e($confirmationTemplate['minister_label'])?>" maxlength="500"></label><label>Sponsor label<input type="text" name="template[sponsor_label]" value="<?=e($confirmationTemplate['sponsor_label'])?>" maxlength="500"></label><label>Book label<input type="text" name="template[book_label]" value="<?=e($confirmationTemplate['book_label'])?>" maxlength="500"></label><label>Page label<input type="text" name="template[page_label]" value="<?=e($confirmationTemplate['page_label'])?>" maxlength="500"></label><label>Register label<input type="text" name="template[reg_label]" value="<?=e($confirmationTemplate['reg_label'])?>" maxlength="500"></label><label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($confirmationTemplate['purpose_label'])?>" maxlength="500"></label><label>Date issued label<input type="text" name="template[issued_label]" value="<?=e($confirmationTemplate['issued_label'])?>" maxlength="500"></label><label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($confirmationTemplate['priest_name'])?>" maxlength="500"></label><label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($confirmationTemplate['priest_title'])?>" maxlength="500"></label><label>Seal text<input type="text" name="template[seal_text]" value="<?=e($confirmationTemplate['seal_text'])?>" maxlength="500"></label></div><div class="cert-review-buttons"><button class="btn light" type="button" id="cancel-cert-template">Cancel</button><button class="btn" type="submit">Save Certificate Content</button></div></form></div></div>
<script>(function(){const open=document.getElementById('open-cert-template'),modal=document.getElementById('cert-template-modal'),close=document.getElementById('close-cert-template'),cancel=document.getElementById('cancel-cert-template');if(!open||!modal)return;const hide=()=>{modal.hidden=true;open.focus()};open.addEventListener('click',()=>{modal.hidden=false;(close||cancel).focus()});if(close)close.addEventListener('click',hide);if(cancel)cancel.addEventListener('click',hide);modal.addEventListener('click',e=>{if(e.target===modal)hide()});document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)hide()})})();</script>
<?php endif?>
<div class="cert-actions no-print"><button class="btn light" type="button" id="open-cert-edit">✎ Edit Record Details</button></div>
<div class="cert-edit-overlay no-print" id="cert-edit-modal" hidden><div class="cert-edit-dialog" role="dialog" aria-modal="true" aria-labelledby="cert-edit-title"><h2 id="cert-edit-title">Edit Record Details</h2><p class="muted">Correct the certificate archive copy. The original parishioner booking is preserved. Every changed field is recorded in the correction history.</p><form method="post" id="cert-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?=(int)$record['id']?>"><div class="cert-edit-fields"><?php foreach(cert_editable_fields($details) as $field=>$value):?><label><?=e(label_key($field))?><input type="text" name="fields[<?=e($field)?>]" value="<?=e($value)?>" maxlength="1000"></label><?php endforeach?></div><label style="display:block;margin-top:16px">Reason for correction (optional)<textarea name="correction_reason" rows="3" maxlength="2000" placeholder="Optional: Add a note about the correction."></textarea></label><div class="cert-review-buttons"><button class="btn light" type="button" id="cancel-cert-edit">Cancel</button><button class="btn" type="submit">Save Changes</button></div></form></div></div>
<?php if($corrections):?><section class="cert-history no-print"><h3>Correction history</h3><?php foreach($corrections as $change):?><div class="cert-history-item"><strong><?=e(label_key($change['field_key']))?></strong><div>Before: <?=e($change['old_value']??'—')?> → After: <?=e($change['new_value']??'—')?></div><small><?=e($change['admin_name']??'Administrator')?> · <?=e($change['created_at'])?> · Reason: <?=e(trim((string)($change['reason']??''))!==''?(string)$change['reason']:'Not provided')?></small></div><?php endforeach?></section><?php endif?>
<script>(function(){const btn=document.getElementById('open-cert-edit'),modal=document.getElementById('cert-edit-modal'),cancel=document.getElementById('cancel-cert-edit');if(!btn||!modal)return;function close(){modal.hidden=true;btn.focus()}btn.addEventListener('click',()=>{modal.hidden=false;cancel.focus()});cancel.addEventListener('click',close);modal.addEventListener('click',e=>{if(e.target===modal)close()});document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)close()})})();</script>
<?php if(!$record['reviewed_at']):?><div class="cert-actions no-print"><button class="btn" type="button" id="open-review-confirmation">Verify Record Details</button></div><div class="cert-review-overlay no-print" id="review-confirmation-modal" hidden><div class="cert-review-dialog" role="dialog" aria-modal="true" aria-labelledby="review-confirmation-title" aria-describedby="review-confirmation-description"><h2 id="review-confirmation-title">Verify Record Details?</h2><p id="review-confirmation-description">Please confirm that you have checked the submitted information against the parish registry. This will mark the record as <strong>Reviewed</strong>, but will not issue an official certificate.</p><form method="post" id="review-confirmation-form"><?=csrf_field()?><input type="hidden" name="action" value="review"><input type="hidden" name="id" value="<?=(int)$record['id']?>"><?php if($requestId):?><input type="hidden" name="request_id" value="<?=(int)$requestId?>"><?php endif?><input type="hidden" name="confirm_review" value="yes"><div class="cert-review-buttons"><button class="btn light" type="button" id="cancel-review-confirmation">Cancel</button><button class="btn" type="submit">Confirm Verification</button></div></form></div></div><script>(function(){const open=document.getElementById('open-review-confirmation'),modal=document.getElementById('review-confirmation-modal'),cancel=document.getElementById('cancel-review-confirmation');if(!open||!modal||!cancel)return;const close=()=>{modal.hidden=true;open.focus()};open.addEventListener('click',()=>{modal.hidden=false;cancel.focus()});cancel.addEventListener('click',close);modal.addEventListener('click',e=>{if(e.target===modal)close()});document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)close()})})();</script><?php endif?>
<div class="cert-print-note">
  <?=e($certificateTemplates[$record['category']]['print_note']??'Please present this record at the Parish Office when needed.')?>
</div>
<div class="cert-print-signatures">
  <div><span></span><small>Requestor's Signature</small></div>
  <div><span></span><small>Parish Authorized Personnel</small></div>
</div>
<div class="cert-print-footer"><?=e($certificateTemplates[$record['category']]['footer_text']??'San Vicente Ferrer Parish · Certificate Record')?></div>
<p class="muted cert-screen-disclaimer">This is a parish record summary, not an automatically issued or authenticated sacramental certificate. Verify the original registry before issuance.</p></section>
<?php elseif($category):?>
<div class="cert-actions"><a class="btn light" href="certificates.php">← All certificates</a></div><section class="card cert-category-card"><h2><?=e($kinds[$category])?></h2><p class="muted"><?=e($subs[$category])?></p><div class="cert-filters no-print"><label class="cert-search-wrap">Search records<input class="cert-search" id="cert-search" type="search" placeholder="Search name, reference or date..." aria-label="Search records" autocomplete="off"></label><label>Review status<select id="cert-status-filter"><option value="all">All statuses</option><option value="pending">Awaiting review</option><option value="reviewed">Reviewed</option></select></label><label>Sort by<select id="cert-sort"><option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="name">Name A–Z</option></select></label><button type="button" class="btn light" id="cert-clear">Clear</button></div><div class="cert-result-count" id="cert-result-count" role="status" aria-live="polite"></div><div id="cert-list"><?php foreach($rows as $r):?><a class="cert-row" href="certificates.php?id=<?=$r['id']?>" data-search="<?=e(mb_strtolower($r['person_name'].' '.$r['secondary_name'].' '.$r['reference_no'].' '.$r['event_date']))?>" data-status="<?=$r['reviewed_at']?'reviewed':'pending'?>" data-name="<?=e(mb_strtolower($r['person_name']))?>" data-order="<?= (int)$r['id'] ?>"><span><span class="cert-person"><?=e($r['person_name'])?></span><?php if($r['secondary_name']):?> &amp; <?=e($r['secondary_name'])?><?php endif?><span class="cert-meta"><?=e($r['event_date']??'Date not recorded')?> · <?=e($r['reference_no']??'Manual entry')?></span></span><span class="cert-status <?=$r['reviewed_at']?'reviewed':''?>"><?=$r['reviewed_at']?'Reviewed':'Awaiting review'?></span></a><?php endforeach?></div><div class="cert-empty" id="cert-empty" hidden>No matching records found. Try another search or clear the filters.</div></section>
<?php if($category==='confirmation'):?>
<section class="card confirmation-entry-card">
    <h2>Add Confirmation record</h2>
    <p class="muted">Confirmation has no booking service yet; enter verified registry details manually. Book, Page and Reg. No. are generated automatically when left blank.</p>
    <?php $nextConf=cert_next_registry($pdo,'confirmation');?>
    <form method="post" class="confirmation-form">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="confirmation">
        <input type="hidden" name="category" value="confirmation">

        <div class="confirmation-form-grid">
            <label class="confirmation-field"><span>Full name <b class="required-mark">*</b></span><input type="text" name="person_name" required maxlength="245" placeholder="Enter full name"></label>
            <label class="confirmation-field"><span>Confirmation date <b class="required-mark">*</b></span><input type="date" name="event_date" required></label>
            <label class="confirmation-field"><span>Father's full name</span><input type="text" name="father_name" maxlength="245"></label>
            <label class="confirmation-field"><span>Mother's maiden name</span><input type="text" name="mother_maiden_name" maxlength="245"></label>
            <label class="confirmation-field"><span>Baptism place</span><input type="text" name="baptism_place" maxlength="245"></label>
            <label class="confirmation-field"><span>Baptism date</span><input type="date" name="baptism_date"></label>
            <label class="confirmation-field"><span>Solemnizing minister</span><input type="text" name="minister_name" maxlength="245"></label>
            <label class="confirmation-field"><span>Sponsor</span><input type="text" name="sponsor_name" maxlength="245"></label>
            <?php cert_manual_field('Book No.','book_no','text',false,'','Auto: '.$nextConf['book_no'],100)?>
            <?php cert_manual_field('Page No.','page_no','text',false,'','Auto: '.$nextConf['page_no'],100)?>
            <?php cert_manual_field('Reg. No.','reg_no','text',false,'','Auto: '.$nextConf['reg_no'],100)?>
            <label class="confirmation-field"><span>Purpose</span><input type="text" name="purpose" maxlength="245"></label>
            <label class="confirmation-field"><span>Date issued</span><input type="date" name="date_issued" value="<?=e(date('Y-m-d'))?>"></label>
        </div>
        <label class="confirmation-field"><span>Registry notes</span><textarea name="notes" rows="4" placeholder="Enter registry notes or other verified details..."></textarea></label>

        <div class="confirmation-form-actions">
            <button class="btn confirmation-save-btn" type="submit">Save Confirmation Record</button>
        </div>
    </form>
</section>
<?php endif?>

<?php if($category==='baptism'):?>
<section class="card confirmation-entry-card permit-entry-card">
 <h2>Make a Baptismal Certificate Manually</h2>
 <p class="muted">Every field below is printed on the Baptismal Certificate. Fields marked * are required.</p>
 <form method="post" class="confirmation-form">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="baptism">
  <input type="hidden" name="category" value="baptism">

  <div class="permit-form-section">
   <?php cert_manual_heading(1,'Person Baptized','Printed under "This is to certify that".')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Full name','child_full_name','text',true,'','Enter full name')?>
    <?php cert_manual_field('Date of birth','child_dob','date',true)?>
    <?php cert_manual_field('Place of birth','child_birth_place')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(2,'Parents and Residence','Printed as "A child of ... and ..." and "Resident of ...".')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field("Father's full name",'father_full_name')?>
    <?php cert_manual_field("Mother's maiden name",'mother_maiden_name')?>
    <?php cert_manual_field('Residence','residence')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(3,'Baptism','Date, minister and sponsors.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Baptism date','baptism_date','date',true)?>
    <?php cert_manual_field('Solemnizing minister','minister_name')?>
    <?php cert_manual_field('Sponsors / Godparents','sponsor_names','text',false,'','Separate names with commas',500)?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php $nextBap=cert_next_registry($pdo,'baptism');cert_manual_heading(4,'Registry Details','Book, Page and Reg. No. are generated automatically. Type a value only to override it.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Book No.','book_no','text',false,'','Auto: '.$nextBap['book_no'],100)?>
    <?php cert_manual_field('Page No.','page_no','text',false,'','Auto: '.$nextBap['page_no'],100)?>
    <?php cert_manual_field('Reg. No.','reg_no','text',false,'','Auto: '.$nextBap['reg_no'],100)?>
    <?php cert_manual_field('Purpose','purpose')?>
    <?php cert_manual_field('Annotation','annotation')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(5,'Issuance','')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Date issued','date_issued','date',true,date('Y-m-d'))?>
    <?php cert_manual_field('Reference No. (optional)','reference_no','text',false,'','Leave blank to auto-generate',100)?>
   </div>
  </div>

  <div class="confirmation-form-actions"><button class="btn confirmation-save-btn" type="submit">Save Baptismal Record</button></div>
 </form>
</section>
<?php endif?>

<?php if($category==='marriage'):?>
<section class="card confirmation-entry-card permit-entry-card">
 <h2>Make a Marriage Certificate Manually</h2>
 <p class="muted">Every field below is printed on the Marriage Certificate. Fields marked * are required.</p>
 <form method="post" class="confirmation-form">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="marriage">
  <input type="hidden" name="category" value="marriage">

  <div class="permit-form-section">
   <?php cert_manual_heading(1,'Groom','')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Groom full name','groom_full_name','text',true)?>
    <?php cert_manual_field('Groom date of birth','groom_dob','date')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(2,'Bride','')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Bride full name','bride_full_name','text',true)?>
    <?php cert_manual_field('Bride date of birth','bride_dob','date')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(3,'Marriage Details','')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Date of marriage','marriage_date','date',true)?>
    <?php cert_manual_field('Place of marriage','marriage_place','text',false,'San Vicente Ferrer Parish')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(4,'Certificate','Purpose, signatory and issue date.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Purpose','purpose','text',false,'','e.g. Legal / school requirement')?>
    <?php cert_manual_field('Date issued','date_issued','date',true,date('Y-m-d'))?>
    <?php cert_manual_field('Parish priest (signatory)','priest_name','text',false,(string)($certificateTemplates['marriage']['priest_name']??''))?>
    <?php cert_manual_field('Certificate / Reference No. (optional)','reference_no','text',false,'','Leave blank to auto-generate',100)?>
   </div>
  </div>

  <div class="confirmation-form-actions"><button class="btn confirmation-save-btn" type="submit">Save Marriage Record</button></div>
 </form>
</section>
<?php endif?>

<?php if($category==='funeral'):?>
<section class="card confirmation-entry-card permit-entry-card">
 <h2>Make a Death / Funeral Certificate Manually</h2>
 <p class="muted">Every field below is printed on the Death / Funeral Certificate. Fields marked * are required.</p>
 <form method="post" class="confirmation-form">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="funeral">
  <input type="hidden" name="category" value="funeral">

  <div class="permit-form-section">
   <?php cert_manual_heading(1,'Deceased','Age fills in automatically from the two dates, and you can still change it.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Full name of deceased','deceased_name','text',true)?>
    <?php cert_manual_field('Date of birth','date_of_birth','date')?>
    <?php cert_manual_field('Date of death','date_of_death','date',true)?>
    <?php cert_manual_field('Age','age','number',false,'','',3,'min="0" max="130"')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(2,'Residence and Burial','Burial / resting place is only printed when filled in.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Address','address')?>
    <?php cert_manual_field('Burial / resting place','burial_place')?>
   </div>
  </div>

  <div class="permit-form-section">
   <?php cert_manual_heading(3,'Certificate','Purpose, signatory and issue date.')?>
   <div class="confirmation-form-grid">
    <?php cert_manual_field('Purpose','purpose','text',false,'','e.g. Insurance / claims')?>
    <?php cert_manual_field('Date issued','date_issued','date',true,date('Y-m-d'))?>
    <?php cert_manual_field('Parish priest (signatory)','priest_name','text',false,(string)($certificateTemplates['funeral']['priest_name']??''))?>
    <?php cert_manual_field('Certificate / Reference No. (optional)','reference_no','text',false,'','Leave blank to auto-generate',100)?>
   </div>
  </div>

  <div class="confirmation-form-actions"><button class="btn confirmation-save-btn" type="submit">Save Death / Funeral Record</button></div>
 </form>
</section>
<script>(function(){const dob=document.querySelector('[name=date_of_birth]'),dod=document.querySelector('[name=date_of_death]'),age=document.querySelector('[name=age]');if(!dob||!dod||!age)return;let manual=false;age.addEventListener('input',()=>{manual=true});function calc(){if(manual||!dob.value||!dod.value)return;const b=new Date(dob.value),d=new Date(dod.value);if(isNaN(b)||isNaN(d)||d<b)return;let a=d.getFullYear()-b.getFullYear();const m=d.getMonth()-b.getMonth();if(m<0||(m===0&&d.getDate()<b.getDate()))a--;age.value=a}dob.addEventListener('change',calc);dod.addEventListener('change',calc)})();</script>
<?php endif?>

<?php if($category==='permit'):?>
<section class="card confirmation-entry-card permit-entry-card">
 <h2>Make a Permit Manually</h2>
 <p class="muted">Fill in the permit letter exactly as it will be printed. The service you choose is ticked automatically on the letter.</p>
 <form method="post" class="confirmation-form" id="permitManualForm">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="permit">
  <input type="hidden" name="category" value="permit">

  <div class="permit-form-section">
   <div class="permit-section-title"><span>1</span><div><strong>Letter Details</strong><small>Date issued and validity of the permit.</small></div></div>
   <div class="confirmation-form-grid">
    <label class="confirmation-field"><span>Date issued <b class="required-mark">*</b></span><input type="date" name="permit_date_issued" value="<?=e(date('Y-m-d'))?>" required></label>
    <label class="confirmation-field"><span>Permit valid until <b class="required-mark">*</b></span><input type="date" name="event_date" required></label>
    <label class="confirmation-field"><span>Permit / Reference No.</span><input type="text" name="reference_no" maxlength="100" placeholder="Leave blank to auto-generate"></label>
   </div>
  </div>

  <div class="permit-form-section">
   <div class="permit-section-title"><span>2</span><div><strong>To the Parish Priest</strong><small>The parish that will receive this permit.</small></div></div>
   <div class="confirmation-form-grid">
    <label class="confirmation-field"><span>Parish name <b class="required-mark">*</b></span><input type="text" name="permit_parish" required maxlength="245" placeholder="e.g. Don Bosco"></label>
    <label class="confirmation-field"><span>Parish address</span><input type="text" name="permit_parish_address" maxlength="245" placeholder="e.g. Cotcot, Liloan, Cebu"></label>
    <label class="confirmation-field"><span>Reverend Father <b class="required-mark">*</b></span><input type="text" name="permit_reverend_father" required maxlength="245" placeholder="e.g. John Vernil Lopez"></label>
   </div>
  </div>

  <div class="permit-form-section">
   <div class="permit-section-title"><span>3</span><div><strong>Permission Given To</strong><small>"I have given my permission to ..."</small></div></div>
   <label class="confirmation-field"><span>Full name / Organization <b class="required-mark">*</b></span><input type="text" name="permit_name" required maxlength="245" placeholder="e.g. Simeon Ayuda Elementary School"></label>
  </div>

  <div class="permit-form-section">
   <div class="permit-section-title"><span>4</span><div><strong>Service Needed</strong><small>Choose one. The matching box is ticked on the printed letter.</small></div></div>
   <div class="permit-checklist">
    <?php foreach(['Baptism','Confirmation','Marriage','Funeral Mass','House Blessing','Annointing of the Sick'] as $svc):?>
     <label class="permit-check"><input type="radio" name="permit_for_choice" value="<?=e($svc)?>" required><span><?=e(mb_strtoupper($svc))?></span></label>
    <?php endforeach?>
    <label class="permit-check"><input type="radio" name="permit_for_choice" value="others" required><span>OTHERS</span></label>
   </div>
   <label class="confirmation-field" id="permitOtherWrap" hidden><span>Others — specify <b class="required-mark">*</b></span><input type="text" name="permit_for_other" id="permitOtherText" maxlength="200" placeholder="e.g. Teacher's Day Mass"></label>
  </div>

  <div class="permit-form-section">
   <div class="permit-section-title"><span>5</span><div><strong>Signatory</strong><small>Appears at the bottom of the letter.</small></div></div>
   <div class="confirmation-form-grid">
    <label class="confirmation-field"><span>Parish priest</span><input type="text" name="permit_parish_priest" maxlength="245" value="REV. FR. MOENIL P. LAPA"></label>
   </div>
  </div>

  <div class="confirmation-form-actions"><button class="btn confirmation-save-btn" type="submit">Save Permit Record</button></div>
 </form>
</section>
<script>(function(){const radios=document.querySelectorAll('input[name="permit_for_choice"]'),wrap=document.getElementById('permitOtherWrap'),txt=document.getElementById('permitOtherText');if(!wrap)return;function sync(){const o=document.querySelector('input[name="permit_for_choice"]:checked');const show=o&&o.value==='others';wrap.hidden=!show;txt.required=!!show;if(!show)txt.value=''}radios.forEach(r=>r.addEventListener('change',sync));sync()})();</script>
<?php endif?>
<script>(function(){const search=document.getElementById('cert-search'),status=document.getElementById('cert-status-filter'),sort=document.getElementById('cert-sort'),clear=document.getElementById('cert-clear'),list=document.getElementById('cert-list'),counter=document.getElementById('cert-result-count'),empty=document.getElementById('cert-empty');if(!search)return;const rows=Array.from(list.querySelectorAll('.cert-row'));function refresh(){const q=search.value.trim().toLocaleLowerCase().replace(/\s+/g,' '),state=status.value;let visible=0;rows.forEach(row=>{const ok=(!q||row.dataset.search.includes(q))&&(state==='all'||row.dataset.status===state);row.hidden=!ok;if(ok)visible++});const ordered=rows.slice().sort((a,b)=>sort.value==='name'?a.dataset.name.localeCompare(b.dataset.name):sort.value==='oldest'?Number(a.dataset.order)-Number(b.dataset.order):Number(b.dataset.order)-Number(a.dataset.order));ordered.forEach(row=>list.appendChild(row));counter.textContent=visible+' of '+rows.length+' record'+(rows.length===1?'':'s');empty.hidden=visible!==0;empty.textContent=rows.length?'No matching records found. Try another search or clear the filters.':'No records in this category yet.';}search.addEventListener('input',refresh);status.addEventListener('change',refresh);sort.addEventListener('change',refresh);clear.addEventListener('click',()=>{search.value='';status.value='all';sort.value='newest';refresh();search.focus()});refresh()})();</script>
<?php else:?>
<div class="cert-grid">
<?php foreach($kinds as $key=>$title):$tpl=$certificateTemplates[$key];?>
  <div class="cert-tile cert-home-tile">
    <a class="cert-home-link" href="certificates.php?category=<?=$key?>">
      <div class="cert-symbol">✦</div>
      <h2><?=e($tpl['display_title']??$title)?></h2>
      <p><?=e($tpl['display_subtitle']??$subs[$key])?></p>
      <small><?= (int)($counts[$key]??0) ?> record(s) →</small>
    </a>
    <button class="btn light cert-home-edit-btn js-open-template" type="button" data-template="<?=$key?>"><?= $key==='permit'?'+ Edit Permit Content':'+ Edit Certificate Content' ?></button>
  </div>
<?php endforeach?>
</div>

<?php foreach($kinds as $key=>$title):$tpl=$certificateTemplates[$key];?>
<div class="cert-template-overlay no-print js-template-modal" id="cert-template-<?=$key?>" data-template="<?=$key?>" hidden>
 <div class="cert-template-dialog" role="dialog" aria-modal="true" aria-labelledby="cert-template-title-<?=$key?>">
  <div class="cert-template-head"><div><h2 id="cert-template-title-<?=$key?>">Edit <?=e($title)?> Content</h2><p class="muted">Saved text automatically reflects on this certificate type.</p></div><button class="cert-template-close js-close-template" type="button" aria-label="Close">×</button></div>
  <div class="cert-template-note">Edit the fixed wording only. Names, dates and parishioner record values stay dynamic.</div>
  <form method="post"><?=csrf_field()?>
   <input type="hidden" name="action" value="template_certificate"><input type="hidden" name="template_category" value="<?=e($key)?>">
   <div class="cert-template-grid">
    <label>Certificate card / record title<input type="text" name="template[display_title]" value="<?=e($tpl['display_title'])?>" maxlength="500"></label>
    <label>Subtitle<input type="text" name="template[display_subtitle]" value="<?=e($tpl['display_subtitle'])?>" maxlength="500"></label>
    <label>Printed heading<input type="text" name="template[print_heading]" value="<?=e($tpl['print_heading'])?>" maxlength="500"></label>
    <label>Intro text<input type="text" name="template[intro_text]" value="<?=e($tpl['intro_text'])?>" maxlength="1000"></label>
    <label class="cert-template-wide">Additional certificate text<textarea name="template[additional_text]" rows="4" maxlength="2000" placeholder="Optional extra text for this certificate..."><?=e($tpl['additional_text'])?></textarea></label>
    <label class="cert-template-wide">Print note<textarea name="template[print_note]" rows="3" maxlength="2000"><?=e($tpl['print_note'])?></textarea></label>
    <label class="cert-template-wide">Footer text<input type="text" name="template[footer_text]" value="<?=e($tpl['footer_text'])?>" maxlength="500"></label>
    <?php if($key==='baptism'):?>
<label>Official certificate title<input type="text" name="template[title]" value="<?=e($tpl['title'])?>" maxlength="500"></label><label>Certification text<input type="text" name="template[certify_text]" value="<?=e($tpl['certify_text'])?>" maxlength="500"></label><label>Born in text<input type="text" name="template[born_text]" value="<?=e($tpl['born_text'])?>"></label><label>Birth date text<input type="text" name="template[born_date_text]" value="<?=e($tpl['born_date_text'])?>"></label><label>Day/month connector<input type="text" name="template[day_of_text]" value="<?=e($tpl['day_of_text'])?>"></label><label>Child of text<input type="text" name="template[child_text]" value="<?=e($tpl['child_text'])?>"></label><label>And text<input type="text" name="template[and_text]" value="<?=e($tpl['and_text'])?>"></label><label>Resident text<input type="text" name="template[resident_text]" value="<?=e($tpl['resident_text'])?>"></label><label>Baptized statement<input type="text" name="template[baptized_text]" value="<?=e($tpl['baptized_text'])?>"></label><label>Rites text — line 1<input type="text" name="template[rites_line1]" value="<?=e($tpl['rites_line1'])?>"></label><label>Rites text — line 2<input type="text" name="template[rites_line2]" value="<?=e($tpl['rites_line2'])?>"></label><label>By text<input type="text" name="template[by_text]" value="<?=e($tpl['by_text'])?>"></label><label>Solemnizing minister name<input type="text" name="template[minister_name]" value="<?=e($tpl['minister_name'])?>"></label><label>Minister label<input type="text" name="template[minister_label]" value="<?=e($tpl['minister_label'])?>"></label><label>Sponsors label<input type="text" name="template[sponsor_label]" value="<?=e($tpl['sponsor_label'])?>"></label><label>Book label<input type="text" name="template[book_label]" value="<?=e($tpl['book_label'])?>"></label><label>Page label<input type="text" name="template[page_label]" value="<?=e($tpl['page_label'])?>"></label><label>Register label<input type="text" name="template[reg_label]" value="<?=e($tpl['reg_label'])?>"></label><label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($tpl['purpose_label'])?>"></label><label>Annotation label<input type="text" name="template[annotation_label]" value="<?=e($tpl['annotation_label'])?>"></label><label>Date issued label<input type="text" name="template[issued_label]" value="<?=e($tpl['issued_label'])?>"></label><label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($tpl['priest_name'])?>"></label><label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($tpl['priest_title'])?>"></label><label>Seal text<input type="text" name="template[seal_text]" value="<?=e($tpl['seal_text'])?>"></label>
<?php elseif($key==='confirmation'):?>
    <label>Official certificate title<input type="text" name="template[title]" value="<?=e($tpl['title'])?>" maxlength="500"></label>
    <label>Certification text<input type="text" name="template[certify_text]" value="<?=e($tpl['certify_text'])?>" maxlength="500"></label>
    <label>Parent text<input type="text" name="template[parent_text]" value="<?=e($tpl['parent_text'])?>" maxlength="500"></label>
    <label>And text<input type="text" name="template[and_text]" value="<?=e($tpl['and_text'])?>" maxlength="500"></label>
    <label>Baptism place text<input type="text" name="template[baptized_text]" value="<?=e($tpl['baptized_text'])?>" maxlength="500"></label>
    <label>Baptism date text<input type="text" name="template[baptism_date_text]" value="<?=e($tpl['baptism_date_text'])?>" maxlength="500"></label>
    <label>Day/month connector<input type="text" name="template[day_of_text]" value="<?=e($tpl['day_of_text'])?>" maxlength="500"></label>
    <label>Confirmation statement<input type="text" name="template[confirmed_text]" value="<?=e($tpl['confirmed_text'])?>" maxlength="500"></label>
    <label>Rites text — line 1<input type="text" name="template[rites_line1]" value="<?=e($tpl['rites_line1'])?>" maxlength="500"></label>
    <label>Rites text — line 2<input type="text" name="template[rites_line2]" value="<?=e($tpl['rites_line2'])?>" maxlength="500"></label>
    <label>By text<input type="text" name="template[by_text]" value="<?=e($tpl['by_text'])?>" maxlength="500"></label>
    <label>Solemnizing minister name<input type="text" name="template[minister_name]" value="<?=e($tpl['minister_name'])?>" maxlength="500" placeholder="Enter the solemnizing minister name"></label>
    <label>Minister label<input type="text" name="template[minister_label]" value="<?=e($tpl['minister_label'])?>" maxlength="500"></label>
    <label>Sponsor label<input type="text" name="template[sponsor_label]" value="<?=e($tpl['sponsor_label'])?>" maxlength="500"></label>
    <label>Book label<input type="text" name="template[book_label]" value="<?=e($tpl['book_label'])?>" maxlength="500"></label>
    <label>Page label<input type="text" name="template[page_label]" value="<?=e($tpl['page_label'])?>" maxlength="500"></label>
    <label>Register label<input type="text" name="template[reg_label]" value="<?=e($tpl['reg_label'])?>" maxlength="500"></label>
    <label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($tpl['purpose_label'])?>" maxlength="500"></label>
    <label>Date issued label<input type="text" name="template[issued_label]" value="<?=e($tpl['issued_label'])?>" maxlength="500"></label>
    <label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($tpl['priest_name'])?>" maxlength="500"></label>
    <label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($tpl['priest_title'])?>" maxlength="500"></label>
    <label>Seal text<input type="text" name="template[seal_text]" value="<?=e($tpl['seal_text'])?>" maxlength="500"></label>
    <?php elseif($key==='marriage'):?>
    <label>Official certificate title<input type="text" name="template[title]" value="<?=e($tpl['title'])?>"></label><label>Opening heading<input type="text" name="template[intro_heading]" value="<?=e($tpl['intro_heading'])?>"></label><label class="cert-template-wide">Certification text<textarea name="template[certify_text]" rows="3"><?=e($tpl['certify_text'])?></textarea></label><label>Groom label<input type="text" name="template[groom_label]" value="<?=e($tpl['groom_label'])?>"></label><label>Bride label<input type="text" name="template[bride_label]" value="<?=e($tpl['bride_label'])?>"></label><label>Union text<input type="text" name="template[union_text]" value="<?=e($tpl['union_text'])?>"></label><label>Details heading<input type="text" name="template[details_title]" value="<?=e($tpl['details_title'])?>"></label><label>Groom DOB label<input type="text" name="template[groom_dob_label]" value="<?=e($tpl['groom_dob_label'])?>"></label><label>Bride DOB label<input type="text" name="template[bride_dob_label]" value="<?=e($tpl['bride_dob_label'])?>"></label><label>Marriage date label<input type="text" name="template[marriage_date_label]" value="<?=e($tpl['marriage_date_label'])?>"></label><label>Marriage place label<input type="text" name="template[marriage_place_label]" value="<?=e($tpl['marriage_place_label'])?>"></label><label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($tpl['purpose_label'])?>"></label><label>Issued text<input type="text" name="template[issued_text]" value="<?=e($tpl['issued_text'])?>"></label><label>Issued place text<input type="text" name="template[issued_place_text]" value="<?=e($tpl['issued_place_text'])?>"></label><label>Reference label<input type="text" name="template[reference_label]" value="<?=e($tpl['reference_label'])?>"></label><label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($tpl['priest_name'])?>"></label><label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($tpl['priest_title'])?>"></label>
    <?php elseif($key==='funeral'):?>
    <label>Official certificate title<input type="text" name="template[title]" value="<?=e($tpl['title'])?>"></label><label>Opening heading<input type="text" name="template[intro_heading]" value="<?=e($tpl['intro_heading'])?>"></label><label class="cert-template-wide">Certification text<textarea name="template[certify_text]" rows="3"><?=e($tpl['certify_text'])?></textarea></label><label>Date of birth label<input type="text" name="template[dob_label]" value="<?=e($tpl['dob_label'])?>"></label><label>Age label<input type="text" name="template[age_label]" value="<?=e($tpl['age_label'])?>"></label><label>Date of death label<input type="text" name="template[death_date_label]" value="<?=e($tpl['death_date_label'])?>"></label><label>Address label<input type="text" name="template[address_label]" value="<?=e($tpl['address_label'])?>"></label><label>Burial label<input type="text" name="template[burial_label]" value="<?=e($tpl['burial_label'])?>"></label><label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($tpl['purpose_label'])?>"></label><label>Issued text<input type="text" name="template[issued_text]" value="<?=e($tpl['issued_text'])?>"></label><label>Issued place text<input type="text" name="template[issued_place_text]" value="<?=e($tpl['issued_place_text'])?>"></label><label>Reference label<input type="text" name="template[reference_label]" value="<?=e($tpl['reference_label'])?>"></label><label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($tpl['priest_name'])?>"></label><label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($tpl['priest_title'])?>"></label>
    <?php elseif($key==='permit'):?>
    <label>Default permit title<input type="text" name="template[title]" value="<?=e($tpl['title'])?>"></label><label>Opening heading<input type="text" name="template[intro_heading]" value="<?=e($tpl['intro_heading'])?>"></label><label class="cert-template-wide">Certification text<textarea name="template[certify_text]" rows="3"><?=e($tpl['certify_text'])?></textarea></label><label>Address label<input type="text" name="template[address_label]" value="<?=e($tpl['address_label'])?>"></label><label>Situation label<input type="text" name="template[situation_label]" value="<?=e($tpl['situation_label'])?>"></label><label>Purpose label<input type="text" name="template[purpose_label]" value="<?=e($tpl['purpose_label'])?>"></label><label>Additional details label<input type="text" name="template[additional_label]" value="<?=e($tpl['additional_label'])?>"></label><label>Issued text<input type="text" name="template[issued_text]" value="<?=e($tpl['issued_text'])?>"></label><label>Issued place text<input type="text" name="template[issued_place_text]" value="<?=e($tpl['issued_place_text'])?>"></label><label>Reference label<input type="text" name="template[reference_label]" value="<?=e($tpl['reference_label'])?>"></label><label>Parish priest name<input type="text" name="template[priest_name]" value="<?=e($tpl['priest_name'])?>"></label><label>Parish priest title<input type="text" name="template[priest_title]" value="<?=e($tpl['priest_title'])?>"></label>
    <?php endif?>
   </div>
   <div class="cert-review-buttons"><button class="btn light js-cancel-template" type="button">Cancel</button><button class="btn" type="submit">Save Certificate Content</button></div>
  </form>
 </div>
</div>
<?php endforeach?>
<script>(function(){const opens=document.querySelectorAll('.js-open-template');function closeModal(modal){modal.hidden=true}opens.forEach(btn=>btn.addEventListener('click',()=>{const modal=document.getElementById('cert-template-'+btn.dataset.template);if(modal){modal.hidden=false;const x=modal.querySelector('.js-close-template');if(x)x.focus()}}));document.querySelectorAll('.js-template-modal').forEach(modal=>{modal.querySelectorAll('.js-close-template,.js-cancel-template').forEach(btn=>btn.addEventListener('click',()=>closeModal(modal)));modal.addEventListener('click',e=>{if(e.target===modal)closeModal(modal)})});document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.js-template-modal:not([hidden])').forEach(closeModal)})})();</script>
<?php endif?>
</main></div><script>(function(){const btn=document.getElementById('printCertificateBtn');if(!btn)return;btn.addEventListener('click',function(){if(document.getElementById('confirmationCertificate'))document.body.classList.add('print-confirmation');if(document.getElementById('baptismCertificate'))document.body.classList.add('print-baptism');if(document.getElementById('permitCertificate'))document.body.classList.add('print-permit');if(document.getElementById('marriageCertificate'))document.body.classList.add('print-marriage');if(document.getElementById('funeralCertificate'))document.body.classList.add('print-funeral');window.print();setTimeout(()=>document.body.classList.remove('print-confirmation','print-baptism','print-permit','print-marriage','print-funeral'),250)});window.addEventListener('afterprint',()=>document.body.classList.remove('print-confirmation','print-baptism','print-permit','print-marriage','print-funeral'));})();</script><script src="../assets/js/script.js"></script>
<script>
(function(){
  'use strict';

  const rules = {
    name: /[^\p{L}\p{M}\s.'’\-]/gu,
    sponsor_list: /[^\p{L}\p{M}\s.,'’\-]/gu,
    number: /\D+/g,
    reference: /[^A-Za-z0-9_\/-]/g,
    place: /[^\p{L}\p{M}\p{N}\s.,'’#()\/\-]/gu,
    address: /[^\p{L}\p{M}\p{N}\s.,'’#()\/\-]/gu,
    short_text: /[^\p{L}\p{M}\p{N}\s.,'’\-]/gu,
    strict_text: /[^\p{L}\p{M}\p{N}\s.,'’\-]/gu
  };

  function inferredKind(el){
    if (el.dataset.sanitize) return el.dataset.sanitize;
    const n = (el.name || '').toLowerCase();

    if (/template\[/.test(n)) return ''; // certificate wording legitimately needs punctuation
    if (/(^|_)(book_no|page_no|reg_no|age|copies|sacrament_year)$/.test(n)) return 'number';
    if (/reference|registry_ref/.test(n)) return 'reference';
    if (/address|residence|place|parish|landmark/.test(n)) return 'address';
    if (/purpose|annotation|relationship|notes|situation|additional|permit_for_other/.test(n)) return 'short_text';
    if (/sponsor/.test(n)) return 'sponsor_list';
    if (/(name|father|mother|minister|priest|groom|bride|deceased)/.test(n)) return 'name';
    return 'strict_text';
  }

  function clean(el){
    if (!(el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement)) return;
    if (['hidden','date','time','number','email','tel','file','checkbox','radio','submit','button','search'].includes(el.type)) return;

    const kind = inferredKind(el);
    const rule = rules[kind];
    if (!rule) return;

    const before = el.value;
    const start = el.selectionStart;
    el.value = before.replace(rule, '');
    if (before !== el.value && start !== null) {
      const removed = before.slice(0,start).replace(rule,'').length;
      try { el.setSelectionRange(removed, removed); } catch(e) {}
    }
  }

  document.addEventListener('input', function(e){ clean(e.target); }, true);
  document.addEventListener('paste', function(e){
    const el=e.target;
    setTimeout(function(){ clean(el); },0);
  }, true);

  document.addEventListener('submit', function(e){
    e.target.querySelectorAll('input,textarea').forEach(clean);
  }, true);

  // Add explicit hints to direct/manual fields that are not generated by cert_manual_field().
  document.querySelectorAll('input[name="person_name"],input[name="permit_name"],input[name="permit_reverend_father"],input[name="permit_parish_priest"]').forEach(el=>el.dataset.sanitize='name');
  document.querySelectorAll('input[name="permit_parish"],input[name="permit_parish_address"]').forEach(el=>el.dataset.sanitize='address');
  document.querySelectorAll('input[name="reference_no"]').forEach(el=>el.dataset.sanitize='reference');
})();
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('input[name*="sponsor" i], textarea[name*="sponsor" i]').forEach(function (field) {
        field.setAttribute('data-sanitize', 'sponsor_list');

        const parent = field.closest('label') || field.parentElement;
        if (!parent || parent.querySelector('.sponsor-format-hint')) return;

        const hint = document.createElement('small');
        hint.className = 'sponsor-format-hint';
        hint.textContent = 'For multiple sponsors, separate each name with a comma.';
        hint.style.display = 'block';
        hint.style.marginTop = '5px';
        hint.style.color = '#7C6C5E';
        parent.appendChild(hint);
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const main = document.querySelector('main') || document.querySelector('.main');
    if (!main) return;

    /* Only reorganize an opened certificate category page. */
    const recordsCard = main.querySelector('.cert-category-card');
    const manualCard = main.querySelector('.confirmation-entry-card');

    if (!recordsCard || !manualCard || document.querySelector('.certificate-category-workspace')) return;

    const workspace = document.createElement('section');
    workspace.className = 'certificate-category-workspace';

    const manualPanel = document.createElement('div');
    manualPanel.className = 'certificate-manual-panel';
    manualPanel.innerHTML =
        '<header class="certificate-column-heading">' +
            '<h2>Manual Certificate</h2>' +
            '<p>Encode and save a new certificate record in this section.</p>' +
        '</header>' +
        '<div class="certificate-column-body"></div>';

    const recordsPanel = document.createElement('div');
    recordsPanel.className = 'certificate-records-panel';
    recordsPanel.innerHTML =
        '<header class="certificate-column-heading">' +
            '<h2>Certificate Records</h2>' +
            '<p>Search, review, open, edit, and print certificates already recorded.</p>' +
        '</header>' +
        '<div class="certificate-column-body"></div>';

    const first = [manualCard, recordsCard].sort(function(a,b){
        return (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) ? -1 : 1;
    })[0];

    first.parentNode.insertBefore(workspace, first);
    workspace.appendChild(manualPanel);
    workspace.appendChild(recordsPanel);

    manualPanel.querySelector('.certificate-column-body').appendChild(manualCard);
    recordsPanel.querySelector('.certificate-column-body').appendChild(recordsCard);

    /* Sponsor fields: commas are the only list separator.
       Normal name punctuation (period, apostrophe, hyphen) remains valid. */
    document.querySelectorAll('input[name*="sponsor" i], textarea[name*="sponsor" i]').forEach(function(field){
        field.setAttribute('data-sanitize','sponsor_list');
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function(){
    document.querySelectorAll(
        '.certificate-manual-panel .certificate-column-body, .certificate-records-panel .certificate-column-body'
    ).forEach(function(el){
        el.style.maxHeight = 'none';
        el.style.height = 'auto';
        el.style.overflow = 'visible';
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll(
        '.certificate-manual-panel, .certificate-records-panel, ' +
        '.certificate-manual-panel .certificate-column-body, ' +
        '.certificate-records-panel .certificate-column-body'
    ).forEach(function (el) {
        el.style.maxHeight = 'none';
        el.style.height = 'auto';
        el.style.overflow = 'visible';
    });

    /* Ensure record filters cannot force horizontal page overflow. */
    document.querySelectorAll(
        '.certificate-records-panel input, .certificate-records-panel select'
    ).forEach(function (el) {
        el.style.maxWidth = '100%';
        el.style.minWidth = '0';
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const manual = document.querySelector('.certificate-manual-panel');
    if (!manual) return;

    /* Remove legacy inline widths that squeeze fields. */
    manual.querySelectorAll('input, select, textarea').forEach(function(control){
        if (control.type === 'hidden' || control.type === 'checkbox' || control.type === 'radio') return;

        control.style.width = '100%';
        control.style.maxWidth = '100%';
        control.style.minWidth = '0';

        /* Find the closest wrapper that owns this field and its label. */
        let wrapper = control.closest(
            '.field, .form-group, .input-group, .control, label'
        );

        if (!wrapper) {
            wrapper = control.parentElement;
        }

        if (wrapper && wrapper !== manual) {
            wrapper.classList.add('organized-field');
            wrapper.style.width = '100%';
            wrapper.style.maxWidth = 'none';
            wrapper.style.minWidth = '0';
        }
    });

    /* Group sibling field wrappers within each visible numbered form section. */
    const sections = Array.from(manual.querySelectorAll(
        'fieldset, .entry-section, .form-section, .section-card, .certificate-section'
    ));

    sections.forEach(function(section){
        let fields = Array.from(section.querySelectorAll(':scope > .organized-field'));

        if (fields.length < 2) {
            /* Some existing markup has one extra wrapper around the fields. */
            Array.from(section.children).forEach(function(child){
                const directFields = Array.from(child.children || []).filter(function(el){
                    return el.classList && el.classList.contains('organized-field');
                });
                if (directFields.length >= 2) {
                    child.classList.add('organized-field-grid');
                }
            });
        } else {
            section.classList.add('organized-field-grid');
        }
    });

    /* Fallback for the exact card structure visible in the screenshot:
       find groups with multiple labeled controls and make their common parent a grid. */
    manual.querySelectorAll('.confirmation-entry-card > div, .confirmation-entry-card section').forEach(function(group){
        const controls = group.querySelectorAll(
            'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]), select, textarea'
        );
        if (controls.length >= 2 && controls.length <= 8) {
            let wrappers = Array.from(group.children).filter(function(child){
                return child.querySelector &&
                    child.querySelector('input:not([type="hidden"]), select, textarea');
            });
            if (wrappers.length >= 2) {
                group.classList.add('organized-field-grid');
                wrappers.forEach(function(w){
                    w.classList.add('organized-field');
                    w.style.width = '100%';
                    w.style.maxWidth = 'none';
                });
            }
        }
    });
});
</script>

</body></html>