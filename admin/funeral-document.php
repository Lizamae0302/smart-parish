<?php
require '../config/db.php';require '../config/auth.php';require_role('admin','login.php');
$id=(int)($_GET['id']??0);$type=(string)($_GET['type']??'');if(!in_array($type,['death_certificate','transfer_clearance'],true)){http_response_code(400);exit;}
$q=$pdo->prepare("SELECT $type FROM funeral_booking_details WHERE appointment_id=?");$q->execute([$id]);$relative=$q->fetchColumn();
if(!$relative||!preg_match('~^assets/uploads/funeral/[a-f0-9]{32}\.(jpg|png|pdf)$~',$relative)){http_response_code(404);exit;}
$path=realpath(__DIR__.'/../'.$relative);$base=realpath(__DIR__.'/../assets/uploads/funeral');if(!$path||!$base||strpos($path,$base.DIRECTORY_SEPARATOR)!==0){http_response_code(404);exit;}
header('Content-Type: '.(new finfo(FILEINFO_MIME_TYPE))->file($path));header('X-Content-Type-Options: nosniff');header('Content-Disposition: inline; filename="funeral-document"');readfile($path);
