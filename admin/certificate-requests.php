<?php

declare(strict_types=1);

require '../config/db.php';require '../config/auth.php';require_role('admin','login.php');require '../config/certificate-requests.php';require_once __DIR__.'/../config/mailer.php';ensure_certificate_requests($pdo);$u=current_user();



/* ========================= TEXTBEE SMS =========================

   Paste your own TextBee API key and Device ID below.

   NEVER publish your real API key.

\================================================================ */

const TEXTBEE_API_KEY   = 'txb_UvXLRmKq4zxOTK9CudRp5AsjQ9zhEuVI';

const TEXTBEE_DEVICE_ID = '6ad24f0910b63ade602a6e78';

const TEXTBEE_API_URL   = 'https\://api.textbee.dev/api/v1/gateway/send-sms';



function normalizePhilippineMobile(string $phone): ?string {

    $phone=trim($phone);

    if($phone==='') return null;

    $phone=preg_replace('/[^\d+]/','',$phone)??'';

    if(preg_match('/^**\\+**&#x36;3&#x39;**\d**{9}$/',$phone)) return $phone;

    if(preg_match('/^639\d{9}$/',$phone)) return '+'.$phone;

    if(preg_match('/^09\d{9}$/',$phone)) return '+63'.substr($phone,1);

    return null;

}



function sendTextBeeSMS(string $phone,string $message): bool {

    $recipient=normalizePhilippineMobile($phone);

    if($recipient===null){

        error_log('Smart Parish TextBee SMS skipped: invalid Philippine mobile number.');

        return false;

    }

    if(TEXTBEE_API_KEY===''||TEXTBEE_API_KEY==='PUT_YOUR_TEXTBEE_API_KEY_HERE'){

        error_log('Smart Parish TextBee SMS skipped: API key is not configured.');

        return false;

    }

    if(!function_exists('curl_init')){

        error_log('Smart Parish TextBee SMS failed: PHP cURL extension is not enabled.');

        return false;

    }



    $payload=['recipients'=>[$recipient],'message'=>$message];

    if(TEXTBEE_DEVICE_ID!==''&&TEXTBEE_DEVICE_ID!=='PUT_YOUR_TEXTBEE_DEVICE_ID_HERE'){

        $payload['deviceId']=TEXTBEE_DEVICE_ID;

    }



    $ch=curl_init(TEXTBEE_API_URL);

    curl_setopt_array($ch,[

        CURLOPT_POST=>true,

        CURLOPT_RETURNTRANSFER=>true,

        CURLOPT_CONNECTTIMEOUT=>10,

        CURLOPT_TIMEOUT=>20,

        CURLOPT_HTTPHEADER=>[

            'Content-Type: application/json',

            'Accept: application/json',

            'x-api-key: '.TEXTBEE_API_KEY

        ],

        CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)

    ]);



    $response=curl_exec($ch);

    $curlError=curl_error($ch);

    $httpCode=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);

    curl_close($ch);



    if($response===false||$curlError!==''){

        error_log('Smart Parish TextBee SMS cURL error: '.$curlError);

        return false;

    }



    $decoded=json_decode((string)$response,true);

    if($httpCode<200||$httpCode>=300){

        $apiError=is_array($decoded)?(string)($decoded['error']??$decoded['message']??''):'';

        error_log('Smart Parish TextBee SMS failed. HTTP '.$httpCode.($apiError!==''?' - '.$apiError:'').' Response: '.$response);

        return false;

    }

    return true;

}



try{$pdo->exec("ALTER TABLE parish_certificate_records ADD COLUMN certificate_request_id BIGINT UNSIGNED NULL");}catch(PDOException $ignored){}

try{$pdo->exec("CREATE UNIQUE INDEX uq_certificate_request_record ON parish_certificate_records(certificate_request_id)");}catch(PDOException $ignored){}

try{

 $missing=$pdo->query("SELECT cr.* FROM certificate_requests cr LEFT JOIN parish_certificate_records pr ON pr.certificate_request_id=cr.id WHERE pr.id IS NULL")->fetchAll(PDO::FETCH_ASSOC);

 $add=$pdo->prepare("INSERT INTO parish_certificate_records(certificate_request_id,category,person_name,event_date,reference_no,details_json) VALUES(?,?,?,?,?,?)");

 foreach($missing as $cr){

  $person=trim(($cr['person_first']??'').' '.($cr['person_middle']??'').' '.($cr['person_last']??''));if($person==='')$person=(string)($cr['requester_name']??'Certificate Request');

  $details=[];foreach(['person_first','person_middle','person_last','event_date','sacrament_year','father_name','mother_maiden_name','old_registry_ref','purpose','relationship'] as $key)if(isset($cr[$key])&&$cr[$key]!=='')$details[$key]=$cr[$key];

  $add->execute([$cr['id'],$cr['category'],$person,$cr['event_date']?:null,$cr['reference_no'],json_encode($details,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]);

 }

}catch(Throwable $ignored){}

$categories=['baptism'=>'Baptismal Certificate','confirmation'=>'Confirmation Certificate','marriage'=>'Marriage Certificate / Contract','funeral'=>'Death / Funeral Certificate'];

$statuses=['pending'=>'Awaiting review','needs_information'=>'Needs information','approved'=>'Approved for processing','rejected'=>'Rejected','ready'=>'Ready for release','released'=>'Released'];

if($_SERVER['REQUEST_METHOD']==='POST'){

 verify_csrf();$id=(int)($_POST['id']??0);$action=(string)($_POST['action']??'');$note=trim((string)($_POST['admin_note']??''));$match=(int)($_POST['matched_record_id']??0);

 $q=$pdo->prepare('SELECT * FROM certificate_requests WHERE id=?');$q->execute([$id]);$r=$q->fetch();

 if(!$r){flash('error','Request not found.');redirect('certificate-requests.php');}

 if($action==='delete_request'){
   try{
    $pdo->beginTransaction();

    /* Preserve the Certificate Compiler record; only detach it from this request. */
    try{$pdo->prepare('UPDATE parish_certificate_records SET certificate_request_id=NULL WHERE certificate_request_id=?')->execute([$id]);}catch(Throwable $ignored){}

    /* Remove uploaded ID rows first to avoid foreign-key conflicts. */
    try{$pdo->prepare('DELETE FROM certificate_request_ids WHERE request_id=?')->execute([$id]);}catch(Throwable $ignored){}

    $del=$pdo->prepare('DELETE FROM certificate_requests WHERE id=? LIMIT 1');
    $del->execute([$id]);
    if($del->rowCount()!==1) throw new RuntimeException('Certificate request could not be deleted.');

    $pdo->commit();
    log_activity($pdo,$u['id'],'Certificate request deleted',(string)$r['reference_no']);
    flash('success','Certificate request '.$r['reference_no'].' was deleted successfully.');
   }catch(Throwable $deleteError){
    if($pdo->inTransaction())$pdo->rollBack();
    error_log('Certificate request delete failed for '.$r['reference_no'].': '.$deleteError->getMessage());
    flash('error','The certificate request could not be deleted because it is still linked to another record.');
   }
   redirect('certificate-requests.php');
  }elseif($action==='verify_payment'){

  if($r['payment_method']==='online' && $r['receipt_path']){

   $pdo->prepare("UPDATE certificate_requests SET payment_status='verified' WHERE id=?")->execute([$id]);

   log_activity($pdo,$u['id'],'Certificate payment verified',$r['reference_no']);

   $recipientEmail=trim((string)($r['requester_email']??''));

   $recipientName=trim((string)($r['requester_name']??'Parishioner'));

   if(!filter_var($recipientEmail,FILTER_VALIDATE_EMAIL)){

    $uq=$pdo->prepare('SELECT full_name,email FROM users WHERE id=? LIMIT 1');$uq->execute([$r['user_id']]);$ru=$uq->fetch(PDO::FETCH_ASSOC);

    $recipientEmail=trim((string)($ru['email']??''));if($recipientName==='')$recipientName=trim((string)($ru['full_name']??'Parishioner'));

   }

   if(filter_var($recipientEmail,FILTER_VALIDATE_EMAIL)){

    $subject='Certificate payment verified';

    $body="Your payment for the ".($categories[$r['category']]??'certificate')." request has been verified.\n\nReference No.: ".$r['reference_no']."\nPayment status: Verified\n\nYour certificate request will continue to the next review step.";

    if(!sendEmail($recipientEmail,$recipientName,$subject,$body))error_log('Smart Parish certificate payment email failed for request '.$r['reference_no'].' to '.$recipientEmail);

   }

   flash('success','Payment marked verified and email notification sent.');

  }else flash('error','No GCash receipt was submitted.');

 }elseif(isset($statuses[$action])){

  if(!$match){$auto=$pdo->prepare('SELECT id FROM parish_certificate_records WHERE certificate_request_id=? AND category=? AND reviewed_at IS NOT NULL LIMIT 1');$auto->execute([$id,$r['category']]);$match=(int)($auto->fetchColumn()?:0);}

  if(in_array($action,['rejected','needs_information'],true)&&mb_strlen($note)<8){flash('error','Provide a reason of at least 8 characters.');redirect('certificate-requests.php?id='.$id);}

  if(in_array($action,['approved','ready','released'],true)&&$r['payment_method']==='online'&&$r['payment_status']!=='verified'){flash('error','Verify GCash payment before approval or release.');redirect('certificate-requests.php?id='.$id);}

  if(in_array($action,['approved','ready','released'],true)&&!$match&&!$r['matched_record_id']){flash('error','Link a verified Certificate Compiler record before approving or releasing.');redirect('certificate-requests.php?id='.$id);}

  if($match){$check=$pdo->prepare('SELECT id FROM parish_certificate_records WHERE id=? AND category=? AND reviewed_at IS NOT NULL');$check->execute([$match,$r['category']]);if(!$check->fetchColumn()){flash('error','The selected certificate record must match the category and be verified first.');redirect('certificate-requests.php?id='.$id);}}

  $pdo->prepare('UPDATE certificate_requests SET status=?,admin_note=?,matched_record_id=COALESCE(?,matched_record_id),reviewed_by=?,reviewed_at=NOW() WHERE id=?')->execute([$action,$note,$match?:null,$u['id'],$id]);

  $certificateName=$categories[$r['category']]??'Certificate';

   $statusLabel=$statuses[$action]??ucwords(str_replace('_',' ',$action));

   $nextStep=[

    'pending'=>'Your request is awaiting parish review.',

    'needs_information'=>'Review the requested corrections and contact the parish office with the missing information.',

    'rejected'=>'Review the rejection reason before making a new request.',

    'approved'=>'Your request has been approved for processing. Await a notice when the certificate is ready.',

    'ready'=>'Your certificate is ready. Contact the parish office to arrange collection or delivery.',

    'released'=>'Your certificate has been released. Contact the parish office if you need further assistance.'

   ][$action]??'Check your request status for updates.';

   $notificationTitle='Certificate request update';

   $message='Your '.$certificateName.' request '.$r['reference_no'].' is now '.$statusLabel.'.'.($note!==''?"\nParish office note: ".$note:'')."\nNext step: ".$nextStep;

   $pdo->prepare('INSERT INTO notifications(user_id,title,message) VALUES(?,?,?)')->execute([$r['user_id'],$notificationTitle,$message]);



   /* EMAIL NOTIFICATION — same update sent to the parishioner */

   $recipientEmail=trim((string)($r['requester_email']??''));

   $recipientName=trim((string)($r['requester_name']??''));

   if(!filter_var($recipientEmail,FILTER_VALIDATE_EMAIL)||$recipientName===''){

    $uq=$pdo->prepare('SELECT full_name,email FROM users WHERE id=? LIMIT 1');$uq->execute([$r['user_id']]);$ru=$uq->fetch(PDO::FETCH_ASSOC);

    if(!filter_var($recipientEmail,FILTER_VALIDATE_EMAIL))$recipientEmail=trim((string)($ru['email']??''));

    if($recipientName==='')$recipientName=trim((string)($ru['full_name']??'Parishioner'));

   }

   if(filter_var($recipientEmail,FILTER_VALIDATE_EMAIL)){

    $emailSubject=$certificateName.' - '.$statusLabel;

    $emailBody=$message."\n\nReference No.: ".$r['reference_no']."\nCertificate: ".$certificateName."\nStatus: ".$statusLabel;

    if(!sendEmail($recipientEmail,$recipientName,$emailSubject,$emailBody)){

     error_log('Smart Parish certificate email failed for request '.$r['reference_no'].' to '.$recipientEmail);

    }

   }else{

    error_log('Smart Parish certificate email skipped: no valid email for request '.$r['reference_no']);

   }

  /* TEXTBEE SMS NOTIFICATION */

  $recipientPhone=trim((string)($r['requester_phone']??''));

  $smsMessage='Smart Parish: Your '.$certificateName.' request '.$r['reference_no'].' is now '.$statusLabel.'.';



  if($action==='needs_information'){

   $smsMessage.=' Please log in to Smart Parish to review the requested information.';

  }elseif($action==='rejected'){

   $smsMessage.=' Please log in to Smart Parish to view the reason.';

  }elseif($action==='approved'){

   $smsMessage.=' Please wait for another notice when your certificate is ready.';

  }elseif($action==='ready'){

   $smsMessage.=' Your certificate is ready. Please contact the parish office for collection or delivery.';

  }elseif($action==='released'){

   $smsMessage.=' Your certificate has been released. Thank you.';

  }else{

   $smsMessage.=' Please log in to Smart Parish for details.';

  }



  $smsSent=false;

  if($recipientPhone!==''){

   $smsSent=sendTextBeeSMS($recipientPhone,$smsMessage);

   if(!$smsSent)error_log('Smart Parish certificate SMS failed for request '.$r['reference_no'].' to '.$recipientPhone);

  }else{

   error_log('Smart Parish certificate SMS skipped: no requester phone for request '.$r['reference_no']);

  }



  log_activity($pdo,$u['id'],'Certificate request '.$action,$r['reference_no']);

  flash('success','Request status updated. Email notification processed. '.($smsSent?'SMS notification queued.':'SMS notification was not sent; check TextBee or the mobile number.'));

 }

 redirect('certificate-requests.php?id='.$id);

}

$id=(int)($_GET['id']??0);$record=null;

if($id){$q=$pdo->prepare('SELECT cr.*,u.full_name account_name FROM certificate_requests cr JOIN users u ON u.id=cr.user_id WHERE cr.id=?');$q->execute([$id]);$record=$q->fetch();}

$rows=$pdo->query('SELECT cr.*,u.full_name account_name FROM certificate_requests cr JOIN users u ON u.id=cr.user_id ORDER BY cr.id DESC LIMIT 300')->fetchAll();

$matches=[];$linkedCompiler=null;if($record){try{$q=$pdo->prepare('SELECT id,person_name,event_date,reference_no,reviewed_at,certificate_request_id FROM parish_certificate_records WHERE category=? ORDER BY (certificate_request_id=?) DESC,id DESC LIMIT 150');$q->execute([$record['category'],$record['id']]);foreach($q->fetchAll() as $m){if((int)($m['certificate_request_id']??0)===(int)$record['id'])$linkedCompiler=$m;if($m['reviewed_at'])$matches[]=$m;}}catch(Throwable $ignored){}}

?>

<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Certificate Requests</title><link rel="stylesheet" href="../assets/css/style.css"><link rel="stylesheet" href="../assets/css/certificate-request.css"><style>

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

            color: #756b61;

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



        /* SAVE REVIEW CONFIRMATION MODAL */

        .cr-modal[hidden] { display: none !important; }



        .cr-modal {

            position: fixed;

            inset: 0;

            z-index: 9999;

            display: flex;

            align-items: center;

            justify-content: center;

            padding: 20px;

        }



        .cr-modal-backdrop {

            position: absolute;

            inset: 0;

            background: rgba(59, 42, 31, .28);

            backdrop-filter: blur(7px);

            -webkit-backdrop-filter: blur(7px);

        }



        .cr-modal-dialog {

            position: relative;

            z-index: 1;

            width: min(100%, 480px);

            padding: 30px;

            border: 1px solid #E7CF82;

            border-radius: 22px;

            background: #FFFEFA;

            box-shadow: 0 24px 70px rgba(59, 42, 31, .20);

            text-align: center;

            animation: crModalIn .18s ease-out;

        }



        .cr-modal-icon {

            display: grid;

            place-items: center;

            width: 54px;

            height: 54px;

            margin: 0 auto 16px;

            border: 1px solid #D4AF37;

            border-radius: 50%;

            background: #FFF9ED;

            color: #95701F;

            font-size: 25px;

            font-weight: 800;

        }



        .cr-modal-dialog h3 {

            margin: 0 36px 10px;

            color: #3B2A1F;

            font-size: 23px;

        }



        .cr-modal-dialog p {

            margin: 0 auto 22px;

            max-width: 390px;

            color: #5A4030;

            line-height: 1.65;

        }



        .cr-modal-close {

            position: absolute;

            top: 14px;

            right: 14px;

            width: 38px;

            height: 38px;

            border: 0;

            border-radius: 50%;

            background: #F6E8C8;

            color: #5A4030;

            font-size: 24px;

            line-height: 1;

            cursor: pointer;

        }



        .cr-modal-actions {

            display: flex;

            justify-content: center;

            gap: 10px;

            flex-wrap: wrap;

        }



        .cr-modal-actions .btn {

            min-width: 145px;

        }



        body.cr-modal-open {

            overflow: hidden;

        }



        @keyframes crModalIn {

            from { opacity: 0; transform: translateY(8px) scale(.98); }

            to { opacity: 1; transform: translateY(0) scale(1); }

        }



        @media (max-width: 520px) {

            .cr-modal {

                padding: 14px;

            }



            .cr-modal-dialog {

                padding: 26px 18px 20px;

                border-radius: 18px;

            }



            .cr-modal-dialog h3 {

                margin-left: 30px;

                margin-right: 30px;

                font-size: 20px;

            }



            .cr-modal-actions {

                flex-direction: column-reverse;

            }



            .cr-modal-actions .btn {

                width: 100%;

            }

        }



    
        /* DELETE REQUEST MODAL — scoped to preserve the existing layout */
        .cr-delete-row{display:flex;justify-content:flex-end;margin-top:18px;padding-top:16px;border-top:1px solid #F0DFA5}
        .cr-delete-trigger{color:#9B3F3A!important;background:#FFF8F7!important;border:1px solid #E9C5C2!important}
        .cr-delete-trigger:hover{color:#7F312D!important;background:#FDEDEC!important;border-color:#DFAEAA!important}
        .cr-delete-modal[hidden]{display:none!important}
        .cr-delete-modal{position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px}
        .cr-delete-backdrop{position:absolute;inset:0;background:rgba(59,42,31,.28);backdrop-filter:blur(7px);-webkit-backdrop-filter:blur(7px)}
        .cr-delete-dialog{position:relative;z-index:1;width:min(100%,460px);padding:30px;border:1px solid #E7CF82;border-radius:22px;background:#FFFEFA;box-shadow:0 24px 70px rgba(59,42,31,.20);text-align:center;animation:crModalIn .18s ease-out}
        .cr-delete-icon{display:grid;place-items:center;width:54px;height:54px;margin:0 auto 16px;border:1px solid #E3B8B4;border-radius:50%;background:#FFF4F3;color:#A84444;font-size:24px;font-weight:800}
        .cr-delete-dialog h3{margin:0 34px 10px;color:#3B2A1F;font-size:23px}
        .cr-delete-dialog p{margin:0 auto 10px;max-width:390px;color:#5A4030;line-height:1.65}
        .cr-delete-ref{display:block;margin:14px 0 0;padding:10px 12px;border-radius:10px;background:#FFF9ED;color:#755719;font-size:13px;font-weight:700;overflow-wrap:anywhere}
        .cr-delete-close{position:absolute;top:14px;right:14px;width:38px;height:38px;border:0;border-radius:50%;background:#F6E8C8;color:#5A4030;font-size:24px;line-height:1;cursor:pointer}
        .cr-delete-actions{display:flex;justify-content:center;gap:10px;margin-top:22px;flex-wrap:wrap}
        .cr-delete-actions .btn{min-width:145px}
        .cr-delete-confirm{color:#fff!important;background:#A84444!important;border-color:#A84444!important}
        body.cr-delete-open{overflow:hidden}
        @media(max-width:520px){.cr-delete-modal{padding:14px}.cr-delete-dialog{padding:26px 18px 20px;border-radius:18px}.cr-delete-actions{flex-direction:column-reverse}.cr-delete-actions .btn,.cr-delete-row .btn{width:100%}}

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



                <h1>Certificate Requests</h1>



                <!-- Compact Bible verse -->

                <div class="dashboard-bible-verse">

                    <span class="verse-ornament" aria-hidden="true">✦</span>



                    <span class="verse-quote">

                        “Serve the LORD with gladness: come before his presence with singing.”

                    </span>



                    <span class="verse-reference">

                        — Psalm 100:2

                    </span>

                </div>



            </div>



            <!-- Original right header area: preserved -->

            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">







                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">

                <a class="btn light" href="admin-dashboard.php">← Back to dashboard</a>



            </div>



            </div>



        </header><?php if($m=flash('success')):?><div class="cr-notice"><?=e($m)?></div><?php endif?><?php if($m=flash('error')):?><div class="cr-error" role="alert"><?=e($m)?></div><?php endif?>

<?php if($record):?><p><a class="btn light" href="certificate-requests.php">← All requests</a></p><section class="card cr-review-card"><h2><?=e($categories[$record['category']]??$record['category'])?></h2><p class="muted"><?=e($record['reference_no'])?> · <?=e($record['created_at'])?> · <?=e($statuses[$record['status']]??$record['status'])?></p><div class="cr-review-groups"><?php

$groups=[

 'Certificate &amp; record'=>['purpose'=>'Purpose','copies'=>'Copies','person_first'=>'First name','person_middle'=>'Middle name','person_last'=>'Last name','event_date'=>'Record date','sacrament_year'=>'Approximate year','father_name'=>'Father','mother_maiden_name'=>'Mother’s maiden name','old_registry_ref'=>'Registry reference'],

 'Requester &amp; delivery'=>['requester_name'=>'Requester','requester_phone'=>'Mobile','requester_email'=>'Email','relationship'=>'Relationship','fulfillment'=>'Fulfillment','delivery_address'=>'Delivery address','delivery_landmark'=>'Landmark'],

 'Payment &amp; review'=>['payment_method'=>'Payment method','payment_status'=>'Payment status','admin_note'=>'Administrator note']

];foreach($groups as $groupTitle=>$fields):?><section class="cr-review-group"><h3><?=$groupTitle?></h3><div class="cr-detail"><?php foreach($fields as $key=>$label):?><div><small><?=e($label)?></small><span><?=e((string)($record[$key]?:'—'))?></span></div><?php endforeach?></div></section><?php endforeach?></div><h3>Identity &amp; payment documents</h3><p class="muted">Verify the identity and relationship before using the submitted personal information. Documents must not be shared outside authorized parish staff.</p><?php $idsQuery=$pdo->prepare('SELECT id FROM certificate_request_ids WHERE request_id=? ORDER BY id');$idsQuery->execute([$record['id']]);foreach($idsQuery->fetchAll(PDO::FETCH_COLUMN) as $index=>$docId):?><a class="cr-doc" target="_blank" rel="noopener" href="certificate-request-document.php?id=<?=$record['id']?>&amp;document_id=<?=(int)$docId?>">Requester ID <?=($index+1)?> ↗</a><?php endforeach?>

<?php foreach(['id_path'=>'Requester ID','authorization_path'=>'Authorization letter','owner_id_path'=>'Record owner ID','receipt_path'=>'Payment receipt'] as $key=>$label):?><?php if($record[$key]):?><a class="cr-doc" target="_blank" rel="noopener" href="certificate-request-document.php?id=<?=$record['id']?>&amp;type=<?=e($key)?>"><?=e($label)?> ↗</a><?php endif?><?php endforeach?>

<h3>Review &amp; record matching</h3><p class="muted">This request is automatically reflected in Certificate Compiler. Verify the connected record before approving or releasing it.</p><?php if($linkedCompiler):?><div style="margin:12px 0 18px;padding:14px 16px;border:1px solid #E7CF82;border-radius:14px;background:#FFF9ED"><strong>Connected Compiler record:</strong> <?=e($linkedCompiler['person_name'])?> · #<?=(int)$linkedCompiler['id']?> · <strong><?=$linkedCompiler['reviewed_at']?'Verified':'Awaiting verification'?></strong> <a class="btn light" style="margin-left:8px" href="certificates.php?id=<?=(int)$linkedCompiler['id']?>&amp;request_id=<?=(int)$record['id']?>"><?=$linkedCompiler['reviewed_at']?'View record →':'Verify record →'?></a></div><?php endif?><form method="post" class="cr-admin-actions"><?=csrf_field()?><input type="hidden" name="id" value="<?=$record['id']?>"><label>Verified Certificate Compiler record<select name="matched_record_id"><option value="">Not matched</option><?php foreach($matches as $m):?><option value="<?=$m['id']?>" <?=$record['matched_record_id']==$m['id']?'selected':''?>><?=e($m['person_name'].' · '.($m['event_date']??'No date').' · #'.$m['id'])?></option><?php endforeach?></select></label><label>Change status<select name="action" required><?php foreach($statuses as $value=>$label):?><option value="<?=e($value)?>" <?=$record['status']===$value?'selected':''?>><?=e($label)?></option><?php endforeach?></select></label><label style="flex-basis:100%">Admin note / rejection or correction reason<textarea name="admin_note" rows="3" placeholder="Required when rejecting or requesting additional information"><?=e($record['admin_note']??'')?></textarea></label><button class="btn" type="button" id="openSaveReviewModal">Save review</button></form>



<div class="cr-modal" id="saveReviewModal" hidden>

  <div class="cr-modal-backdrop" data-close-save-review></div>

  <div class="cr-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="saveReviewModalTitle">

    <button type="button" class="cr-modal-close" data-close-save-review aria-label="Close">×</button>

    <div class="cr-modal-icon" aria-hidden="true">✓</div>

    <h3 id="saveReviewModalTitle">Save certificate review?</h3>

    <p>Are you sure you want to save these review changes? The parishioner will be notified when the request status is updated.</p>

    <div class="cr-modal-actions">

      <button type="button" class="btn light" data-close-save-review>Cancel</button>

      <button type="button" class="btn" id="confirmSaveReview">Yes, save review</button>

    </div>

  </div>

</div>

<?php if($record['payment_method']==='online'&&$record['receipt_path']&&$record['payment_status']!=='verified'):?><form method="post" style="margin-top:14px"><?=csrf_field()?><input type="hidden" name="id" value="<?=$record['id']?>"><input type="hidden" name="action" value="verify_payment"><button class="btn light" onclick="return confirm('Have you verified the GCash payment?')">Verify payment</button></form><?php endif?>

<div class="cr-delete-row"><button type="button" class="btn light cr-delete-trigger" id="openDeleteRequestModal">Delete request</button></div>
<div class="cr-delete-modal" id="deleteRequestModal" hidden>
 <div class="cr-delete-backdrop" data-close-delete-request></div>
 <div class="cr-delete-dialog" role="dialog" aria-modal="true" aria-labelledby="deleteRequestTitle">
  <button type="button" class="cr-delete-close" data-close-delete-request aria-label="Close">×</button>
  <div class="cr-delete-icon" aria-hidden="true">!</div>
  <h3 id="deleteRequestTitle">Delete certificate request?</h3>
  <p>This permanently removes the request from Certificate Requests. The connected Certificate Compiler record is preserved and only detached.</p>
  <span class="cr-delete-ref"><?=e((string)$record['reference_no'])?> · <?=e(trim((string)$record['person_first'].' '.(string)($record['person_middle']??'').' '.(string)$record['person_last']))?></span>
  <form method="post" id="deleteRequestForm">
   <?=csrf_field()?>
   <input type="hidden" name="id" value="<?=(int)$record['id']?>">
   <input type="hidden" name="action" value="delete_request">
   <div class="cr-delete-actions"><button type="button" class="btn light" data-close-delete-request>Cancel</button><button type="submit" class="btn cr-delete-confirm" id="confirmDeleteRequest">Yes, delete request</button></div>
  </form>
 </div>
</div>
</section>

<?php else:?>

<section class="card cr-inbox">

 <div class="cr-inbox-heading"><div><div class="page-kicker">REQUEST MANAGEMENT</div><h2>Incoming requests</h2><p class="muted">Review certificate applications and track their progress.</p></div><span class="cr-total"><?=count($rows)?> requests</span></div>

 <div class="cr-filter-panel"><div class="cr-search-wrap"><label for="cr-search">Live search</label><div class="cr-search-field"><span aria-hidden="true">⌕</span><input id="cr-search" type="search" autocomplete="off" placeholder="Search name, reference number, certificate type..."><button type="button" id="cr-clear" aria-label="Clear search" hidden>Clear ×</button></div></div><div class="cr-filter-grid"><label for="cr-status-filter">Status<select id="cr-status-filter"><option value="">All statuses</option><?php foreach($statuses as $value=>$label):?><option value="<?=e($value)?>"><?=e($label)?></option><?php endforeach?></select></label><label for="cr-category-filter">Certificate type<select id="cr-category-filter"><option value="">All certificate types</option><?php foreach($categories as $value=>$label):?><option value="<?=e($value)?>"><?=e($label)?></option><?php endforeach?></select></label></div></div>

 <div class="cr-results-head"><strong>Requests</strong><span class="muted" id="cr-count" aria-live="polite"></span></div>

 <div id="cr-list" class="cr-inbox-list"><?php foreach($rows as $r):?>

 <a class="cr-admin-row cr-inbox-item" href="certificate-requests.php?id=<?=(int)$r['id']?>" data-search="<?=e(mb_strtolower(implode(' ',[$r['reference_no'],$r['person_first'],$r['person_middle']??'',$r['person_last'],$r['account_name'],$r['category'],$categories[$r['category']]??'',$r['status'],$statuses[$r['status']]??''])))?>" data-status="<?=e($r['status'])?>" data-category="<?=e($r['category'])?>"><span class="cr-inbox-main"><strong><?=e(trim($r['person_first'].' '.($r['person_middle']??'').' '.$r['person_last']))?></strong><span class="cr-inbox-type"><?=e($categories[$r['category']]??$r['category'])?></span><small><?=e($r['reference_no'])?> <span aria-hidden="true">·</span> <?=e(date('M j, Y · g:i A',strtotime($r['created_at'])))?></small></span><span class="cr-inbox-end"><span class="cr-status cr-status-<?=e($r['status'])?>"><?=e($statuses[$r['status']]??$r['status'])?></span><span class="cr-view">View details →</span></span></a>

 <?php endforeach?></div><div class="cr-empty-state" id="cr-empty" hidden><strong>No matching requests</strong><p class="muted">Try a different search term or reset your filters.</p><button type="button" class="btn light" id="cr-reset">Reset filters</button></div>

</section>

<script>

(()=>{'use strict';const search=document.getElementById('cr-search'),status=document.getElementById('cr-status-filter'),category=document.getElementById('cr-category-filter'),clear=document.getElementById('cr-clear'),reset=document.getElementById('cr-reset'),items=[...document.querySelectorAll('.cr-inbox-item')],count=document.getElementById('cr-count'),empty=document.getElementById('cr-empty');function apply(){const term=search.value.trim().toLocaleLowerCase(),st=status.value,cat=category.value;let shown=0;items.forEach(item=>{const match=(!term||item.dataset.search.includes(term))&&(!st||item.dataset.status===st)&&(!cat||item.dataset.category===cat);item.hidden=!match;if(match)shown++});count.textContent=`Showing ${shown} of ${items.length}`;empty.hidden=shown!==0;clear.hidden=!search.value;}function clearAll(){search.value='';status.value='';category.value='';apply();search.focus()}[search,status,category].forEach(el=>el.addEventListener(el===search?'input':'change',apply));clear.addEventListener('click',()=>{search.value='';apply();search.focus()});reset.addEventListener('click',clearAll);apply()})();

</script>

<?php endif?></main></div>

<script>

(() => {

    'use strict';



    const openButton = document.getElementById('openSaveReviewModal');

    const modal = document.getElementById('saveReviewModal');

    const confirmButton = document.getElementById('confirmSaveReview');



    if (!openButton || !modal || !confirmButton) return;



    const form = openButton.closest('form');

    const closeButtons = modal.querySelectorAll('[data-close-save-review]');



    function openModal() {

        if (!form.reportValidity()) return;

        modal.hidden = false;

        document.body.classList.add('cr-modal-open');

        confirmButton.focus();

    }



    function closeModal() {

        modal.hidden = true;

        document.body.classList.remove('cr-modal-open');

        openButton.focus();

    }



    openButton.addEventListener('click', openModal);



    closeButtons.forEach(button => {

        button.addEventListener('click', closeModal);

    });



    confirmButton.addEventListener('click', () => {

        confirmButton.disabled = true;

        confirmButton.textContent = 'Saving...';

        form.submit();

    });



    document.addEventListener('keydown', event => {

        if (event.key === 'Escape' && !modal.hidden) {

            closeModal();

        }

    });

})();

</script>

<script>
(() => {
 'use strict';
 const openButton=document.getElementById('openDeleteRequestModal');
 const modal=document.getElementById('deleteRequestModal');
 const form=document.getElementById('deleteRequestForm');
 const confirmButton=document.getElementById('confirmDeleteRequest');
 if(!openButton||!modal||!form||!confirmButton)return;
 const closeButtons=modal.querySelectorAll('[data-close-delete-request]');
 function openModal(){modal.hidden=false;document.body.classList.add('cr-delete-open');confirmButton.focus()}
 function closeModal(){modal.hidden=true;document.body.classList.remove('cr-delete-open');openButton.focus()}
 openButton.addEventListener('click',openModal);
 closeButtons.forEach(button=>button.addEventListener('click',closeModal));
 form.addEventListener('submit',()=>{confirmButton.disabled=true;confirmButton.textContent='Deleting...'});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'&&!modal.hidden)closeModal()});
})();
</script>
<script src="../assets/js/script.js"></script></body></html>
