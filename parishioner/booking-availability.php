<?php







declare(strict_types=1);







/*



|--------------------------------------------------------------------------



| BOOKING AVAILABILITY



|--------------------------------------------------------------------------



| Returns JSON only.



| Used by book-service.php to load available booking time slots.



|--------------------------------------------------------------------------



*/







ini_set('display_errors', '0');



error_reporting(E_ALL);







require '../config/db.php';



require '../config/mass_schedule.php';



require '../config/auth.php';







require_role('parishioner', 'login.php');







date_default_timezone_set('Asia/Manila');







header('Content-Type: application/json; charset=utf-8');











/*



|--------------------------------------------------------------------------



| SMALL JSON RESPONSE HELPER



|--------------------------------------------------------------------------



*/







function json_response(array $data, int $status = 200): never



{



    http_response_code($status);







    echo json_encode(



        $data,



        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE



    );







    exit;



}











/*



|--------------------------------------------------------------------------



| REQUEST VALUES



|--------------------------------------------------------------------------



*/







$serviceId = (int)($_GET['service_id'] ?? 0);







$resourceId = (



    isset($_GET['resource_id']) &&



    $_GET['resource_id'] !== ''



)



    ? (int)$_GET['resource_id']



    : null;







$date = trim((string)($_GET['date'] ?? ''));











/*



|--------------------------------------------------------------------------



| VALIDATE DATE



|--------------------------------------------------------------------------



*/







if (



    !$serviceId ||



    !$date ||



    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)



) {



    json_response([



        'ok' => false,



        'message' => 'Choose a valid date.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| MAKE SURE DATE IS REAL



|--------------------------------------------------------------------------



*/







$dateObject = DateTimeImmutable::createFromFormat(



    '!Y-m-d',



    $date



);







$dateErrors = DateTimeImmutable::getLastErrors();







if (



    !$dateObject ||



    (



        is_array($dateErrors) &&



        (



            $dateErrors['warning_count'] > 0 ||



            $dateErrors['error_count'] > 0



        )



    ) ||



    $dateObject->format('Y-m-d') !== $date



) {



    json_response([



        'ok' => false,



        'message' => 'Choose a valid date.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| DO NOT ALLOW PAST DATES



|--------------------------------------------------------------------------



*/







if ($date < date('Y-m-d')) {



    json_response([



        'ok' => false,



        'message' => 'You cannot book a past date.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| LOAD SERVICE



|--------------------------------------------------------------------------



*/







$stmt = $pdo->prepare(



    "SELECT name, duration_minutes



     FROM services



     WHERE id = ?



       AND status = 'active'



     LIMIT 1"



);







$stmt->execute([$serviceId]);







$service = $stmt->fetch(PDO::FETCH_ASSOC);







if (!$service) {



    json_response([



        'ok' => false,



        'message' => 'Service not found.'



    ], 404);



}











/*



|--------------------------------------------------------------------------



| SERVICE INFORMATION



|--------------------------------------------------------------------------



*/







$serviceName = trim((string)($service['name'] ?? ''));







$duration = (int)($service['duration_minutes'] ?? 0);







$isMassIntention =



    strcasecmp($serviceName, 'Mass Intention') === 0;







$isWedding =



    strcasecmp($serviceName, 'Wedding') === 0;







$isBaptism =



    strcasecmp($serviceName, 'Baptism') === 0;







$isBlessing =



    strcasecmp($serviceName, 'Blessing') === 0;







$isFuneral = stripos($serviceName, 'funeral') !== false;











/*



|--------------------------------------------------------------------------



| WEDDING SETTINGS



|--------------------------------------------------------------------------



*/







$ceremonyType = trim(



    (string)($_GET['ceremony_type'] ?? '')



);







$weddingDurations = [



    'Parishioner' => 90,



    'Non - Parishioner' => 90



];







if (



    $isWedding &&



    !isset($weddingDurations[$ceremonyType])



) {



    json_response([



        'ok' => false,



        'message' => 'Choose a wedding ceremony type first.'



    ], 422);



}







if ($isWedding) {



    $duration = $weddingDurations[$ceremonyType];



}











/*



|--------------------------------------------------------------------------



| WEDDING ADVANCE NOTICE



|--------------------------------------------------------------------------



*/







if (



    $isWedding &&



    $date < date(



        'Y-m-d',



        strtotime('+3 months')



    )



) {



    json_response([



        'ok' => false,



        'message' =>



            'Wedding bookings require at least 3 months advance notice.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| BAPTISM SETTINGS



|--------------------------------------------------------------------------



*/







$baptismType = trim(



    (string)($_GET['baptism_type'] ?? '')



);







if (



    $isBaptism &&



    !in_array(



        $baptismType,



        [



            'Common Baptism',



            'Solo / Special Baptism'



        ],



        true



    )



) {



    json_response([



        'ok' => false,



        'message' => 'Choose a Baptism type.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| BAPTISM ADVANCE NOTICE



|--------------------------------------------------------------------------



*/







if (



    $isBaptism &&



    $date < date(



        'Y-m-d',



        strtotime('+7 days')



    )



) {



    json_response([



        'ok' => false,



        'message' =>



            'Baptism bookings require at least 1 week advance notice.'



    ], 422);



}











/*



|--------------------------------------------------------------------------



| COMMON BAPTISM DURATION



|--------------------------------------------------------------------------



*/







if (



    $isBaptism &&



    $baptismType === 'Common Baptism'



) {



    $duration = 30;



}











/*



|--------------------------------------------------------------------------



| BLESSING SETTINGS



|--------------------------------------------------------------------------



*/







$blessingLocation = trim(



    (string)($_GET['blessing_location'] ?? '')



);







/*



| IMPORTANT:



| Your previous code accepted only "On-Site",



| but later it also checks "Parish Grounds".



|



| Both must therefore be accepted.



*/







if (



    $isBlessing &&



    !in_array(



        $blessingLocation,



        [



            'On-Site',



            'Parish Grounds'



        ],



        true



    )



) {



    json_response([



        'ok' => false,



        'message' => 'Select the blessing location first.'



    ], 422);



}











/* Blessing must be booked at least 2 days before the requested date. */

if ($isBlessing && $date < date('Y-m-d', strtotime('+2 days'))) {

    json_response([

        'ok' => false,

        'message' => 'Blessing bookings require at least 2 days advance notice.'

    ], 422);

}





/*



|--------------------------------------------------------------------------



| MASSES FOR PARISH-GROUNDS BLESSINGS



|--------------------------------------------------------------------------



*/







$blessingMasses = [];







if (



    $isBlessing &&



    $blessingLocation === 'Parish Grounds'



) {



    $blessingMasses =



        blessing_masses_for_date(



            $pdo,



            $date



        );



}











/*



|--------------------------------------------------------------------------



| FUNERAL SETTINGS



|--------------------------------------------------------------------------



*/







$funeralTier = trim(



    (string)($_GET['funeral_tier'] ?? '')



);







if (



    $isFuneral &&



    !in_array(



        $funeralTier,



        [



            'Regular',



            'Special / Solo'



        ],



        true



    )



) {



    json_response([



        'ok' => false,



        'message' => 'Only the Regular funeral schedule is available.'



    ], 422);



}







if ($isFuneral) {



    $duration = 60;



}











/*



|--------------------------------------------------------------------------



| CHECK DURATION



|--------------------------------------------------------------------------



*/







if (



    !$isMassIntention &&



    $duration < 1



) {



    json_response([



        'ok' => false,



        'message' => 'Service duration is not configured.'



    ], 404);



}











/*



|--------------------------------------------------------------------------



| MASS INTENTION



|--------------------------------------------------------------------------



|



| Mass intentions use actual Holy Mass schedules.



| They do not create ordinary hourly slots.



|



*/







if ($isMassIntention) {







    $now = new DateTimeImmutable('now');







    $slots = [];







    $masses =



        blessing_masses_for_date(



            $pdo,



            $date



        );







    foreach ($masses as $mass) {







        $start =



            new DateTimeImmutable(



                $date . ' ' . $mass['start_time']



            );







        $end =



            new DateTimeImmutable(



                $date . ' ' . $mass['end_time']



            );







        /*



        | Skip Masses that already started/passed.



        */







        if ($start <= $now) {



            continue;



        }







        $slots[] = [



            'value' =>



                substr(



                    (string)$mass['start_time'],



                    0,



                    5



                ),







            'label' =>



                $start->format('g:i A')



                . ' – '



                . $end->format('g:i A')



                . ' · '



                . $mass['title']



                . ' ('



                . $mass['language']



                . ')',







            'available' => true,







            'reason' =>



                'Mass Intention during '



                . $mass['title'],







            'mass_id' =>



                (int)$mass['id']



        ];



    }







    json_response([



        'ok' => true,



        'duration' => 0,



        'slots' => $slots,



        'masses' => []



    ]);



}











/*



|--------------------------------------------------------------------------



| KASALANG BAYAN



|--------------------------------------------------------------------------



|



| Kasalang Bayan does not use manually generated slots.



| It uses schedules created by the parish administrator.



|



*/







if (



    $isWedding &&



    $ceremonyType ===



        'Kasalang Bayan (Mass Wedding)'



) {







    $q = $pdo->prepare(



        "SELECT



            id,



            start_time,



            end_time,



            capacity



         FROM wedding_group_schedules



         WHERE wedding_date = ?



           AND registration_deadline >= CURDATE()



           AND status = 'open'



         ORDER BY start_time"



    );







    $q->execute([$date]);







    $groupSchedules =



        $q->fetchAll(PDO::FETCH_ASSOC);







    $slots = [];







    foreach ($groupSchedules as $g) {







        $start = $g['start_time'];



        $end = $g['end_time'];











        /*



        |--------------------------------------------------------------------------



        | COUNT EXISTING GROUP WEDDING BOOKINGS



        |--------------------------------------------------------------------------



        */







        $cnt = $pdo->prepare(



            "SELECT COUNT(*)



             FROM appointments a



             JOIN wedding_booking_details w



               ON w\.appointment_id = a.id



             WHERE a.appointment_date = ?



               AND a.start_time = ?



               AND a.status IN ('pending','approved')



               AND w\.ceremony_type =



                   'Kasalang Bayan (Mass Wedding)'"



        );







        $cnt->execute([



            $date,



            $start



        ]);







        $groupCount =



            (int)$cnt->fetchColumn();











        /*



        |--------------------------------------------------------------------------



        | CHECK OTHER APPOINTMENTS



        |--------------------------------------------------------------------------



        */







        $other = $pdo->prepare(



            "SELECT COUNT(*)



             FROM appointments a







             LEFT JOIN wedding_booking_details w



               ON w\.appointment_id = a.id







             WHERE a.appointment_date = ?







               AND a.status



                   IN ('pending','approved')







               AND a.start_time < ?







               AND a.end_time > ?







               AND (



                    w\.ceremony_type IS NULL



                    OR



                    w\.ceremony_type <>



                    'Kasalang Bayan (Mass Wedding)'



               )"



        );







        $other->execute([



            $date,



            $end,



            $start



        ]);







        $hasOtherAppointment =



            (bool)$other->fetchColumn();











        /*



        |--------------------------------------------------------------------------



        | MASS CONFLICT



        |--------------------------------------------------------------------------



        */







        $massConflict =



            mass_conflict(



                $pdo,



                $date,



                $start,



                $end



            );











        /*



        |--------------------------------------------------------------------------



        | PAST SESSION



        |--------------------------------------------------------------------------



        */







        $sessionDateTime =



            new DateTimeImmutable(



                $date . ' ' . $start



            );







        $isPast =



            $sessionDateTime <=



            new DateTimeImmutable('now');











        /*



        |--------------------------------------------------------------------------



        | AVAILABLE?



        |--------------------------------------------------------------------------



        */







        $available =



            $groupCount < (int)$g['capacity']



            &&



            !$hasOtherAppointment



            &&



            !$massConflict



            &&



            !$isPast;











        /*



        |--------------------------------------------------------------------------



        | REASON



        |--------------------------------------------------------------------------



        */







        if ($isPast) {



            $reason =



                'This session has already passed.';



        } elseif (



            $groupCount >= (int)$g['capacity']



        ) {



            $reason =



                'This group wedding session is full.';



        } elseif ($hasOtherAppointment) {



            $reason =



                'Another parish booking overlaps this session.';



        } elseif ($massConflict) {



            $reason =



                'A Holy Mass overlaps this session.';



        } else {



            $reason =



                'Group wedding session available.';



        }











        /*



        |--------------------------------------------------------------------------



        | ADD SLOT



        |--------------------------------------------------------------------------



        */







        $slots[] = [







            'value' =>



                substr(



                    (string)$start,



                    0,



                    5



                ),







            'label' =>



                date(



                    'g:i A',



                    strtotime($start)



                )



                . ' – '



                . date(



                    'g:i A',



                    strtotime($end)



                )



                . ' · Group wedding',







            'available' =>



                $available,







            'reason' =>



                $reason



        ];



    }











    json_response([



        'ok' => true,



        'duration' => 90,



        'slots' => $slots,



        'masses' => []



    ]);



}











/*



|--------------------------------------------------------------------------



| NORMAL PARISH BOOKING HOURS



|--------------------------------------------------------------------------



|



| Normal:



| 8:00 AM - 5:00 PM



|



| Slots:



| every 30 minutes



|



| Common Baptism:



| 11:00 AM - 11:30 AM (after the 10:00 AM Mass)



|



*/







if (



    $isBaptism &&



    $baptismType === 'Common Baptism'



) {







    $dayStart =



        new DateTime(



            $date . ' 11:00:00'



        );







    $dayEnd =



        new DateTime(



            $date . ' 11:30:00'



        );







} else {







    $dayStart =



        new DateTime(



            $date . ' 08:00:00'



        );







    $dayEnd =



        new DateTime(



            $date . ' 17:00:00'



        );



}







$now = new DateTime();







$slots = [];











/*



|--------------------------------------------------------------------------



| GENERATE TIME SLOTS



|--------------------------------------------------------------------------



*/







for (



    $slot = clone $dayStart;



    (



        $slot < $dayEnd



        ||



        (



            $isBaptism



            && $baptismType === 'Solo / Special Baptism'



            && $slot->format('H:i') === '17:00'



        )



    );



    $slot->modify('+30 minutes')



) {







    $end =



        (clone $slot)



            ->modify(



                '+' . $duration . ' minutes'



            );











    /*



    |--------------------------------------------------------------------------



    | SERVICE MUST END BEFORE CLOSING



    |--------------------------------------------------------------------------



    */







    if (



        $end > $dayEnd



        && !(



            $isBaptism



            && $baptismType === 'Solo / Special Baptism'



            && $slot->format('H:i') === '17:00'



        )



    ) {



        continue;



    }











    /* Wedding: available any day, 8:00 AM through 3:00 PM. */



    if ($isWedding && $slot->format('H:i') > '15:00') { continue; }







    /* Funeral: Sunday fixed regular slots; Monday-Saturday Special Funeral, 8 AM-3 PM. */

    if ($isFuneral) {

        $funeralDay = (int)$slot->format('w');

        $funeralClock = $slot->format('H:i');

        if ($funeralDay === 0) {

            if (!in_array($funeralClock, ['12:00','13:00','14:00'], true)) { continue; }

        } elseif ($funeralClock < '08:00' || $funeralClock > '15:00') {

            continue;

        }

    }







    $startTime =



        $slot->format('H:i:s');







    $endTime =



        $end->format('H:i:s');











    /*



    |--------------------------------------------------------------------------



    | PAST TIME



    |--------------------------------------------------------------------------



    */







    $past =



        $slot <= $now;











    /*



    |--------------------------------------------------------------------------



    | FUNERAL TIME RULES



    |--------------------------------------------------------------------------



    */







    $funeralRestricted = false;







    if ($isFuneral) {







        $dayOfWeek =



            (int)$slot->format('w');







        $slotClock =



            $slot->format('H:i');











        /* Sunday regular funeral: 12 NN / 1 PM / 2 PM. Monday-Saturday: Special Funeral, 8 AM-3 PM. */

        $funeralRestricted = $dayOfWeek === 0

            ? !in_array($slotClock, ['12:00','13:00','14:00'], true)

            : ($slotClock < '08:00' || $slotClock > '15:00');



    }











    /*



    |--------------------------------------------------------------------------



    | SOLO / SPECIAL BAPTISM DAY RULE



    |--------------------------------------------------------------------------



    */







    $specialBaptismWrongDay =



        $isBaptism



        && $baptismType === 'Solo / Special Baptism'



        && (int)$slot->format('w') === 0;











    /*



    |--------------------------------------------------------------------------



    | EXISTING APPOINTMENT



    |--------------------------------------------------------------------------



    */







    if (



        $resourceId &&



        !$isWedding



    ) {







        $q = $pdo->prepare(



            "SELECT COUNT(*)



             FROM appointments



             WHERE resource_id = ?



               AND appointment_date = ?



               AND status IN ('pending','approved')



               AND start_time < ?



               AND end_time > ?"



        );







        $q->execute([



            $resourceId,



            $date,



            $endTime,



            $startTime



        ]);







    } else {







        /*



        | No room selected:



        | protect the entire parish schedule.



        */







        $q = $pdo->prepare(



            "SELECT COUNT(*)



             FROM appointments



             WHERE appointment_date = ?



               AND status IN ('pending','approved')



               AND start_time < ?



               AND end_time > ?"



        );







        $q->execute([



            $date,



            $endTime,



            $startTime



        ]);



    }







    $booked =



        (bool)$q->fetchColumn();











    /*



    |--------------------------------------------------------------------------



    | COMMON BAPTISM IS SHARED



    |--------------------------------------------------------------------------



    |



    | Other Common Baptism families are allowed



    | to share the same group ceremony.



    |



    */







    $isGroupMassBaptism =



        $isBaptism &&



        $baptismType === 'Common Baptism';







    if ($isGroupMassBaptism) {







        $sharedQ = $pdo->prepare(



            "SELECT COUNT(*)







             FROM appointments a







             LEFT JOIN baptism_booking_details b



               ON b.appointment_id = a.id







             WHERE a.appointment_date = ?







               AND a.status



                   IN ('pending','approved')







               AND a.start_time < ?







               AND a.end_time > ?







               AND (



                    b.baptism_type IS NULL



                    OR



                    b.baptism_type <>



                    'Common Baptism'



               )"



        );







        $sharedQ->execute([



            $date,



            $endTime,



            $startTime



        ]);







        $booked =



            (bool)$sharedQ->fetchColumn();



    }











    /*



    |--------------------------------------------------------------------------



    | PARISH EVENTS



    |--------------------------------------------------------------------------



    */







    $eventQ = $pdo->prepare(



        "SELECT title



         FROM events



         WHERE event_date = ?



           AND start_time IS NOT NULL



           AND end_time IS NOT NULL



           AND start_time < ?



           AND end_time > ?



         ORDER BY start_time



         LIMIT 1"



    );







    $eventQ->execute([



        $date,



        $endTime,



        $startTime



    ]);







    $eventTitle =



        $eventQ->fetchColumn();







    $eventBlocked =



        $eventTitle !== false;











    /*



    |--------------------------------------------------------------------------



    | RESERVED COMMON BAPTISM WINDOW



    |--------------------------------------------------------------------------



    */







    $reserved =



        mass_baptism_reserved_overlap(



            $date,



            $startTime,



            $endTime



        )



        &&



        !$isGroupMassBaptism;











    /*



    |--------------------------------------------------------------------------



    | MASS CONFLICT



    |--------------------------------------------------------------------------



    |



    | The parish-designated group Baptism session



    | is treated separately below.



    |



    */







    $mass =



        $isGroupMassBaptism



            ? null



            : mass_conflict(



                $pdo,



                $date,



                $startTime,



                $endTime



            );











    /*



    |--------------------------------------------------------------------------



    | COMMON BAPTISM MUST BE SUNDAY



    |--------------------------------------------------------------------------



    */







    $wrongDay =



        $isGroupMassBaptism



        &&



        (int)date(



            'w',



            strtotime($date)



        ) !== 0;











    /*



    |--------------------------------------------------------------------------



    | SPECIAL MASS DURING GROUP BAPTISM



    |--------------------------------------------------------------------------



    */







    $specialMass =



        $isGroupMassBaptism



            ? mass_conflict(



                $pdo,



                $date,



                $startTime,



                $endTime



            )



            : null;











    /*



    |--------------------------------------------------------------------------



    | BLESSING MASS WINDOW



    |--------------------------------------------------------------------------



    */







    $blessingWindow = null;







    if (



        $isBlessing &&



        $blessingLocation ===



            'Parish Grounds'



    ) {







        $blessingWindow =



            blessing_mass_window(



                $pdo,



                $date,



                $startTime,



                $endTime



            );



    }











    /*



    |--------------------------------------------------------------------------



    | AVAILABILITY



    |--------------------------------------------------------------------------



    */







    if ($isGroupMassBaptism) {







        /* Common Baptism: Sunday at 11:00 AM, after the 10:00 AM Mass. */



        $available =



            !$wrongDay



            && !$past



            && !$eventBlocked

            && !$specialMass;







    } elseif (



        $isBaptism



        && $baptismType === 'Solo / Special Baptism'



    ) {







        /*



         * Solo / Special Baptism:



         * Monday-Saturday, 8:00 AM-5:00 PM.



         * Every displayed future time is selectable/bookable.



         */



        $available =

            !$specialBaptismWrongDay

            && !$past

            && !$booked

            && !$eventBlocked

            && !$mass

            && !$reserved;







    } elseif ($isBlessing) {







        /* Blessing: every displayed future time is available on any day. */



        $available = !$past

            && !$booked

            && !$eventBlocked

            && !$mass

            && !$reserved;







    } elseif ($isFuneral) {







        /* The three designated Sunday funeral times are selectable. */



        $available = !$funeralRestricted

            && !$past

            && !$booked

            && !$eventBlocked

            && !$mass

            && !$reserved;







    } else {







        $available =



            !$wrongDay



            && !$funeralRestricted



            && !$past



            && !$booked



            && !$eventBlocked



            && !$mass



            && !$reserved



            && (



                !$isBlessing



                || $blessingLocation !== 'Parish Grounds'



                || $blessingWindow !== null



            );



    }











    /*



    |--------------------------------------------------------------------------



    | AVAILABILITY MESSAGE



    |--------------------------------------------------------------------------



    */







    if ($specialBaptismWrongDay) {







        $reason =



            'Solo / Special Baptism is available Monday to Saturday only';







    } elseif (



        $isBaptism



        && $baptismType === 'Solo / Special Baptism'



        && $available



    ) {







        $reason = 'Available';







    } elseif ($isBlessing && $available) {







        $reason = 'Available';







    } elseif ($isFuneral && $available) {







        $reason = 'Available';







    } elseif ($funeralRestricted) {







        $reason =



            'Sunday funerals: 12:00 NN, 1:00 PM, or 2:00 PM. Monday-Saturday Special Funeral: 8:00 AM-3:00 PM.';







    } elseif ($wrongDay) {







        $reason =



            'Common Baptism is Sunday only';







    } elseif ($past) {







        $reason =



            'Date or time has passed';







    } elseif ($specialMass) {







        $reason =



            'Special Mass overlaps this session';







    } elseif ($available) {







        $reason =



            $isGroupMassBaptism



                ? 'Reserved group Common Baptism session — available'



                : 'Available';







    } elseif ($reserved) {







        $reason =



            'Reserved for Sunday Common Baptism';







    } elseif ($eventBlocked) {







        $reason =



            'Parish event — unavailable';







    } elseif ($mass) {







        $reason =



            'Holy Mass — unavailable';







    } elseif ($booked) {







        $reason =



            'Booked';







    } elseif (



        $isBlessing &&



        $blessingLocation ===



            'Parish Grounds' &&



        !$blessingWindow



    ) {







        $reason =



            'Not in an available before/after Mass window';







    } else {







        $reason =



            'Unavailable';



    }











    /*



    |--------------------------------------------------------------------------



    | ADD SLOT



    |--------------------------------------------------------------------------



    */







    $slots[] = [







        'value' =>



            $slot->format('H:i'),







        'label' =>



            $slot->format('g:i A'),







        'available' =>



            $available,







        'reason' =>



            $reason,







        'mass_id' =>



            $blessingWindow['mass']['id']



            ?? null,







        'mass_title' =>



            $blessingWindow['mass']['title']



            ?? null,







        'position' =>



            $blessingWindow['position']



            ?? null



    ];



}











/*



|--------------------------------------------------------------------------



| FORMAT BLESSING MASSES



|--------------------------------------------------------------------------



*/







$formattedMasses =



    array_map(



        static function (array $m): array {







            return [



                'id' =>



                    (int)$m['id'],







                'title' =>



                    $m['title'],







                'language' =>



                    $m['language'],







                'start' =>



                    $m['start_time'],







                'end' =>



                    $m['end_time']



            ];



        },



        $blessingMasses



    );











/*



|--------------------------------------------------------------------------



| FINAL JSON RESPONSE



|--------------------------------------------------------------------------



*/







json_response([



    'ok' => true,



    'duration' => $duration,



    'slots' => $slots,



    'masses' => $formattedMasses



]);