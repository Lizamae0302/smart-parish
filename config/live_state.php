<?php
declare(strict_types=1);
require_once __DIR__.'/db.php';
require_once __DIR__.'/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$role = $_GET['role'] ?? '';
$user = current_user();
if (!$user || !in_array($role, ['admin','parishioner'], true) || ($user['role'] ?? '') !== $role) {
    http_response_code(403);
    echo json_encode(['error'=>'Forbidden']);
    exit;
}
try {
    if ($role === 'admin') {
        $rows = $pdo->query("SELECT id,status,payment_status,admin_note,appointment_date,start_time,created_at FROM appointments ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_NUM);
        $counts = [
            'pending'=>(int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE status='pending'")->fetchColumn(),
            'today'=>(int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date=CURDATE() AND status<>'cancelled'")->fetchColumn(),
            'users'=>(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='parishioner'")->fetchColumn(),
        ];
        try { $counts['payments']=(int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE payment_method='online' AND payment_status='pending' AND receipt_path IS NOT NULL")->fetchColumn(); } catch(Throwable $e) {}
        try { $counts['documents']=(int)$pdo->query("SELECT COUNT(*) FROM wedding_document_reviews WHERE status IN ('submitted','needs_resubmission')")->fetchColumn(); } catch(Throwable $e) {}
    } else {
        $id=(int)$user['id'];
        $q=$pdo->prepare('SELECT id,status,payment_status,admin_note,appointment_date,start_time,created_at FROM appointments WHERE user_id=? ORDER BY id DESC LIMIT 500');
        $q->execute([$id]);
        $rows=$q->fetchAll(PDO::FETCH_NUM);
        $q=$pdo->prepare('SELECT id,is_read,title,message,created_at FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 100');
        $q->execute([$id]);
        $notifications=$q->fetchAll(PDO::FETCH_NUM);
        $counts=[];
        foreach (['upcoming'=>"SELECT COUNT(*) FROM appointments WHERE user_id=? AND appointment_date>=CURDATE() AND status IN ('pending','approved')",'pending'=>"SELECT COUNT(*) FROM appointments WHERE user_id=? AND status='pending'",'completed'=>"SELECT COUNT(*) FROM appointments WHERE user_id=? AND status='completed'",'notifications'=>"SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0"] as $key=>$sql) {
            $q=$pdo->prepare($sql);$q->execute([$id]);$counts[$key]=(int)$q->fetchColumn();
        }
    }
    echo json_encode(['version'=>hash('sha256',json_encode([$rows,$counts,$notifications??[]])),'counts'=>$counts],JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    http_response_code(500);
    echo json_encode(['error'=>'Unable to check for updates']);
}
