<?php
declare(strict_types=1);

// config/calendar_mass.php

/** Expand active Mass Manager schedules for a calendar month. Date overrides replace weekly Masses. */
function calendar_mass_entries(PDO $pdo, string $start, string $end): array {
    $q = $pdo->prepare("SELECT mass_date FROM mass_day_overrides WHERE mass_date BETWEEN ? AND ?");
    $q->execute([$start, $end]);
    $overrides = array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN), true);

    $q = $pdo->prepare("SELECT title,language,start_time,end_time,weekday,mass_date FROM mass_schedules WHERE active=1 AND (mass_date IS NULL OR mass_date BETWEEN ? AND ?) ORDER BY start_time,title");
    $q->execute([$start, $end]);

    $weekly = [];
    $special = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['mass_date'] !== null) {
            $special[$row['mass_date']][] = $row;
        } else {
            $weekly[(int)$row['weekday']][] = $row;
        }
    }

    $out = [];
    for ($day = new DateTimeImmutable($start); $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $rows = isset($overrides[$date])
            ? ($special[$date] ?? [])
            : array_merge($weekly[(int)$day->format('w')] ?? [], $special[$date] ?? []);
        foreach ($rows as $row) {
            $out[$date][] = $row;
        }
    }
    return $out;
}