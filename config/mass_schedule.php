<?php
// config/mass_schedule.php

/** Mass schedule conflicts. Holiday overrides replace the weekly schedule for one date. */
function mass_conflict(PDO $pdo,string $date,string $start,string $end): ?array {
    $q=$pdo->prepare("SELECT COUNT(*) FROM mass_day_overrides WHERE mass_date=?");
    $q->execute([$date]); $special=(bool)$q->fetchColumn();
    if($special){
        $q=$pdo->prepare("SELECT title,language,start_time,end_time FROM mass_schedules WHERE active=1 AND mass_date=? AND start_time < ? AND end_time > ? ORDER BY start_time LIMIT 1");
        $q->execute([$date,$end,$start]);
    }else{
        $weekday=(int)date('w',strtotime($date));
        $q=$pdo->prepare("SELECT title,language,start_time,end_time FROM mass_schedules WHERE active=1 AND mass_date IS NULL AND weekday=? AND start_time < ? AND end_time > ? ORDER BY start_time LIMIT 1");
        $q->execute([$weekday,$end,$start]);
    }
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Sunday 11:30–12:00 is reserved exclusively for group Mass Baptism. */
function mass_baptism_reserved_overlap(string $date,string $start,string $end): bool {
    return (int)date('w',strtotime($date))===0 && $start<'12:00:00' && $end>'11:30:00';
}

/** Active Masses for a date, respecting special-day overrides. */
function blessing_masses_for_date(PDO $pdo,string $date): array {
    $q=$pdo->prepare('SELECT COUNT(*) FROM mass_day_overrides WHERE mass_date=?');
    $q->execute([$date]);
    if((bool)$q->fetchColumn()) {
        $q=$pdo->prepare('SELECT id,title,language,start_time,end_time FROM mass_schedules WHERE active=1 AND mass_date=? ORDER BY start_time');
        $q->execute([$date]);
    } else {
        $q=$pdo->prepare('SELECT id,title,language,start_time,end_time FROM mass_schedules WHERE active=1 AND mass_date IS NULL AND weekday=? ORDER BY start_time');
        $q->execute([(int)date('w',strtotime($date))]);
    }
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** A parish-grounds blessing must fit in the 60-minute window before or after a scheduled Mass.
 * It must not overlap ANY Mass; booking collisions are checked separately. */
function blessing_mass_window(PDO $pdo,string $date,string $start,string $end): ?array {
    $startTs=strtotime("$date $start"); $endTs=strtotime("$date $end");
    $masses=blessing_masses_for_date($pdo,$date);
    foreach($masses as $mass){
        $ms=strtotime("$date {$mass['start_time']}"); $me=strtotime("$date {$mass['end_time']}");
        foreach(['before'=>[$ms-3600,$ms], 'after'=>[$me,$me+3600]] as $position=>$bounds){
            if($startTs<$bounds[0] || $endTs>$bounds[1])continue;
            $overlap=false;
            foreach($masses as $other){
                if($startTs<strtotime("$date {$other['end_time']}") && $endTs>strtotime("$date {$other['start_time']}")){$overlap=true;break;}
            }
            if(!$overlap && !mass_baptism_reserved_overlap($date,$start,$end))return ['mass'=>$mass,'position'=>$position];
        }
    }
    return null;
}