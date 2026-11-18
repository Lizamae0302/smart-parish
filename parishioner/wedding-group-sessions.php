//parishioner/wedding-group-sessions.php
<?php
declare(strict_types=1);
require '../config/db.php';
require '../config/mass_schedule.php';
require '../config/auth.php';
require_role('parishioner','login.php');
date_default_timezone_set('Asia/Manila');
header('Content-Type: application/json; charset=utf-8');
try {
    $query=$pdo->query("SELECT id,wedding_date,start_time,end_time,capacity,registration_deadline FROM wedding_group_schedules WHERE status='open' AND registration_deadline>=CURDATE() AND wedding_date>=DATE_ADD(CURDATE(), INTERVAL 3 MONTH) ORDER BY wedding_date,start_time");
    $sessions=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        $date=$row['wedding_date'];$start=$row['start_time'];$end=$row['end_time'];
        if(new DateTimeImmutable($date.' '.$start)<=new DateTimeImmutable('now'))continue;
        $count=$pdo->prepare("SELECT COUNT(*) FROM appointments a JOIN wedding_booking_details w ON w.appointment_id=a.id WHERE a.appointment_date=? AND a.start_time=? AND a.status IN ('pending','approved') AND w.ceremony_type='Kasalang Bayan (Mass Wedding)'");
        $count->execute([$date,$start]);
        $remaining=max(0,(int)$row['capacity']-(int)$count->fetchColumn());
        if(!$remaining)continue;
        $other=$pdo->prepare("SELECT COUNT(*) FROM appointments a LEFT JOIN wedding_booking_details w ON w.appointment_id=a.id WHERE a.appointment_date=? AND a.status IN ('pending','approved') AND a.start_time<? AND a.end_time>? AND (w.ceremony_type IS NULL OR w.ceremony_type<>'Kasalang Bayan (Mass Wedding)')");
        $other->execute([$date,$end,$start]);
        if((int)$other->fetchColumn()>0 || mass_conflict($pdo,$date,$start,$end))continue;
        $event=$pdo->prepare('SELECT COUNT(*) FROM events WHERE event_date=? AND start_time IS NOT NULL AND end_time IS NOT NULL AND start_time<? AND end_time>?');
        $event->execute([$date,$end,$start]);
        if((int)$event->fetchColumn()>0)continue;
        $sessions[]=['id'=>(int)$row['id'],'date'=>$date,'start'=>substr($start,0,5),'date_label'=>date('l, F j, Y',strtotime($date)),'time_label'=>date('g:i A',strtotime($start)).' – '.date('g:i A',strtotime($end)),'capacity'=>(int)$row['capacity'],'remaining'=>$remaining,'deadline_label'=>date('M j, Y',strtotime($row['registration_deadline']))];
    }
    echo json_encode(['ok'=>true,'sessions'=>$sessions]);
}catch(Throwable $e){http_response_code(500);echo json_encode(['ok'=>false,'message'=>'Unable to load wedding schedules. Please check that the group wedding database migration is installed.']);}
