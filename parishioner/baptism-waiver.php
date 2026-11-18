<?php
declare(strict_types=1);
require '../config/db.php';
require '../config/auth.php';
require_role('parishioner','login.php');
$u=current_user();
$ref=trim((string)($_GET['ref']??''));
if($ref==='' || strlen($ref)>100){http_response_code(400);exit('Invalid booking reference.');}
$q=$pdo->prepare('SELECT a.reference_no,a.appointment_date,b.* FROM appointments a INNER JOIN baptism_booking_details b ON b.appointment_id=a.id WHERE a.reference_no=? AND a.user_id=? LIMIT 1');
$q->execute([$ref,$u['id']]);
$d=$q->fetch(PDO::FETCH_ASSOC);
if(!$d){http_response_code(404);exit('Baptism booking not found.');}
function w($v):string{return htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$extra=json_decode((string)($d['additional_godparents']??'[]'),true);
if(!is_array($extra))$extra=[];
$names=array_slice(array_merge([$d['principal_male_godparent'],$d['principal_female_godparent']],$extra),0,10);
while(count($names)<10)$names[]='';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Kasabutan / Waiver - <?=w($ref)?></title>
<style>
@page{size:letter portrait;margin:14mm 17mm}
*{box-sizing:border-box}
body{font-family:Georgia,'Times New Roman',serif;color:#171717;margin:0;background:#eee;font-size:12px}
.sheet{background:white;width:8.5in;min-height:11in;margin:20px auto;padding:17mm 18mm;box-shadow:0 2px 15px #bbb}
.header{display:flex;align-items:center;justify-content:center;gap:12px;border-bottom:1px solid #555;padding-bottom:8px}
.header img{height:54px;width:54px;object-fit:contain}
.parish{font-family:Arial,sans-serif;font-size:13px;font-weight:bold}
.address{font-family:Arial,sans-serif;font-size:10px;font-weight:normal;margin-top:3px}
h1{text-align:center;font-size:16px;margin:14px 0 18px}
.info p{margin:6px 0}
.line{display:inline-block;border-bottom:1px solid #555;min-width:200px;padding:0 3px}
.schedule{margin:12px 0 8px}.schedule strong{font-style:italic}
.rule{line-height:1.3;text-align:justify;margin:10px 0}
.subheading{font-weight:bold;margin:12px 0 7px}
.godparents{display:grid;grid-template-columns:1fr 1fr;gap:6px 25px}
.godparent{display:flex;gap:5px;align-items:end;min-height:21px}
.godparent span:last-child{border-bottom:1px solid #555;flex:1;min-width:0;overflow:hidden;white-space:nowrap}
.reminder{margin-top:16px}
.signoff{margin-top:20px}
.signature{border-top:1px solid #555;width:165px;text-align:center;padding-top:4px;margin-top:30px}
.approval{margin-top:22px}.priest{margin-top:38px;font-weight:bold}
.printbar{display:flex;justify-content:center;padding:0 16px 28px}
.printbar button{padding:12px 30px;cursor:pointer;background:#a47e27;color:#fff;border:0;border-radius:7px;font:600 14px Arial,sans-serif;min-height:44px}
.printbar button:hover{background:#89681e}
@media screen and (max-width:850px){.sheet{width:calc(100% - 24px);min-height:0;margin:12px auto;padding:22px 16px}.line{min-width:100px;max-width:100%}.godparents{gap:6px 12px}.header img{width:46px;height:46px}}
@media print{body{background:white}.sheet{width:auto;min-height:0;margin:0;padding:0;box-shadow:none}.printbar{display:none}}
</style>
</head>
<body>
<main class="sheet">
<header class="header"><img src="../assets/img/logo2.png" alt="Parish logo"><div><div class="parish">San Vicente Ferrer Parish</div><div class="address">San Vicente, Liloan, Cebu, Philippines</div></div></header>
<h1>KASABUTAN / WAIVER</h1>
<div class="info"><p>Petsa: <span class="line">________________</span></p><p>Pangalan sa Bunyagan: <span class="line"><?=w($d['child_full_name'])?></span></p><p>Pangalan sa mga Ginikanan: <span class="line"><?=w($d['father_full_name'])?> - <?=w($d['mother_maiden_name'])?></span></p><p>Contact No.: <span class="line"><?=w($d['contact_number'])?></span></p></div>
<div class="schedule"><strong>Schedule:</strong><div><em>7:30AM Registration</em></div><div><em>8:00AM-9:30AM Seminar Proper</em></div></div>
<p class="rule">Ang mga mosunod (mga ginikanan ug mga ninong) gipahibalo ug nasayud sa patakaran sa San Vicente Ferrer Parish nga kung ma late ug more than 15 minutes sa Pre-Jordan Seminar, dili na pwede mamahimong ninong o ninang sa gibunyagan.</p>
<div class="subheading">PANGALAN UG PERMA SA MGA MANGUGOS:</div>
<div class="godparents"><?php for($row=0;$row<5;$row++):foreach([$row,$row+5] as $i):?><div class="godparent"><span><?=($i+1)?>.</span><span><?=w($names[$i])?> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span></div><?php endforeach;endfor;?></div>
<p class="reminder">Giahgat ang mga Mangugos sa pagdala ug ID aron ipakita sa In-charge nga Katekista.</p>
<div class="additional-waiver" style="margin-top:16px;line-height:1.5;break-inside:avoid">
<p style="text-align:center;margin:10px 0 0"><strong><br><br>REV. FR. MOENIL P. LAPA</strong><br>Parish Priest</p>
</div>
<div class="signoff"><strong>Attested by:</strong><div class="signature">Secretary</div></div>
<div class="approval"><strong>Approved by:</strong><div class="priest">Fr. Moenil P. Lapa<br>Parish Priest</div></div>
</main>
<div class="printbar"><button type="button" onclick="window.print()">Print Waiver</button></div>
</body>
</html>
