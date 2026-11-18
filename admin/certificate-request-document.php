<?php
declare(strict_types=1);
require '../config/db.php';require '../config/auth.php';require_role('admin','login.php');require '../config/certificate-requests.php';ensure_certificate_requests($pdo);
$id=(int)($_GET['id']??0);$documentId=(int)($_GET['document_id']??0);$type=(string)($_GET['type']??'');if(!$documentId && !in_array($type,['id_path','authorization_path','owner_id_path','receipt_path'],true)){http_response_code(404);exit;}
if($documentId){$q=$pdo->prepare('SELECT file_path FROM certificate_request_ids WHERE request_id=? AND id=?');$q->execute([$id,$documentId]);}else{$q=$pdo->prepare('SELECT '.$type.' AS file_path FROM certificate_requests WHERE id=?');$q->execute([$id]);}$path=$q->fetchColumn();if(!$path||!preg_match('~^uploads/certificate_requests/[a-z0-9-]+\.(pdf|jpg|png|webp)$~',$path)){http_response_code(404);exit;}
$base=realpath(__DIR__.'/../uploads/certificate_requests');$full=realpath(__DIR__.'/../'.$path);if(!$base||!$full||dirname($full)!==$base||!is_file($full)){http_response_code(404);exit;}
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($full);if(!in_array($mime,['application/pdf','image/jpeg','image/png','image/webp'],true)){http_response_code(415);exit;}
header('Content-Type: '.$mime);header('Content-Disposition: inline; filename="verification-document.'.pathinfo($full,PATHINFO_EXTENSION).'"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');readfile($full);
