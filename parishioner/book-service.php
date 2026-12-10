<?php

declare(strict_types=1);

require '../config/db.php';
require '../config/mass_schedule.php';
require '../config/auth.php';

require_role('parishioner','login.php');

date_default_timezone_set('Asia/Manila');

$u=current_user();
$errors=[];


/* Only these services can be booked on this page.

   Wedding, Confirmation, Certificate Request and admin-made custom services are not included. */

const BOOKABLE=['baptism','blessing','mass intention','funeral'];

const SERVICE_KEYS=[
    'baptism'=>'baptism',
    'blessing'=>'blessing',
    'mass intention'=>'mass',
    'funeral'=>'funeral'
];

const MAX_FILE_UPLOAD=5*1024*1024; // Maximum size PER uploaded file


/* ---------- Helpers ---------- */

function sanitize_user_text(string $value,int $max=245):string
{
    // Remove NUL/control characters and HTML/PHP tags.
    // SQL safety is provided by prepared statements.
    $value=str_replace("\0",'',$value);

    $value=preg_replace(
        '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
        '',
        $value
    )??'';

    $value=strip_tags($value);
    $value=trim($value);

    return mb_substr($value,0,$max);
}


function validate_each_upload_max_size(
    int $maxBytes=MAX_FILE_UPLOAD
):array
{
    $errors=[];

    foreach($_FILES as $field=>$file){

        $names=$file['name']??'';
        $sizes=$file['size']??0;
        $codes=$file['error']??UPLOAD_ERR_NO_FILE;

        $nameList=is_array($names)?$names:[$names];
        $sizeList=is_array($sizes)?$sizes:[$sizes];
        $codeList=is_array($codes)?$codes:[$codes];

        foreach($nameList as $i=>$name){

            if(
                (string)$name==='' ||
                (int)($codeList[$i]??UPLOAD_ERR_NO_FILE)
                    ===UPLOAD_ERR_NO_FILE
            ){
                continue;
            }

            if(
                (int)($codeList[$i]??UPLOAD_ERR_OK)
                    !==UPLOAD_ERR_OK
            ){
                $errors[]=
                    'One of the selected files could not be uploaded. '
                    .'Please choose the file again.';

                continue;
            }

            if((int)($sizeList[$i]??0)>$maxBytes){

                $errors[]=
                    'Each uploaded file must be 5 MB or smaller. '
                    .'Please choose a smaller file.';
            }
        }
    }

    return array_values(array_unique($errors));
}


/*
 * =========================================================
 * PERSON NAME VALIDATION
 * =========================================================
 *
 * Allows:
 * - Letters
 * - Unicode letters such as ñ
 * - Spaces
 *
 * Blocks:
 * - Numbers
 * - @ # $ % & * / < > etc.
 * - Punctuation / special characters
 * - HTML/script characters
 *
 * This validation is ONLY intended for actual person names.
 * =========================================================
 */
function valid_person_name(string $value):bool
{
    return $value !== ''
        && preg_match('/^[\p{L}\s]+$/u',$value)===1;
}


function post_text(string $key,int $max=245):string
{
    return sanitize_user_text(
        (string)($_POST[$key]??''),
        $max
    );
}


function old(string $key):string
{
    return e((string)($_POST[$key]??''));
}


// Posted value if the form was submitted
// (e.g. after an error), otherwise the value
// from the registered account.

function pre(string $key,string $account):string
{
    return e(
        (string)($_POST[$key]??$account)
    );
}


function valid_date(string $d):bool
{
    $x=DateTime::createFromFormat(
        '!Y-m-d',
        $d
    );

    return $x
        && $x->format('Y-m-d')===$d;
}


function store_funeral_file(string $key):?string
{
    $f=$_FILES[$key]??null;

    if(!$f||empty($f['name'])){
        return null;
    }

    if(
        ($f['error']??1)!==UPLOAD_ERR_OK ||
        (int)$f['size']>MAX_FILE_UPLOAD
    ){
        throw new RuntimeException(
            'Each funeral document must be 5 MB or smaller.'
        );
    }

    $ext=[
        'image/jpeg'=>'jpg',
        'image/png'=>'png',
        'application/pdf'=>'pdf'
    ][
        (new finfo(FILEINFO_MIME_TYPE))
            ->file($f['tmp_name'])
    ]??null;

    if(!$ext){
        throw new RuntimeException(
            'Funeral documents must be JPG, PNG or PDF.'
        );
    }

    $dir=__DIR__.'/../assets/uploads/funeral';

    if(!is_dir($dir)){
        mkdir($dir,0750,true);
    }

    $name=bin2hex(random_bytes(16)).'.'.$ext;

    if(
        !move_uploaded_file(
            $f['tmp_name'],
            $dir.'/'.$name
        )
    ){
        throw new RuntimeException(
            'Could not store the funeral document.'
        );
    }

    return 'assets/uploads/funeral/'.$name;
}


/*
 * Tables are created BEFORE the transaction starts.
 * CREATE TABLE would otherwise silently commit it.
 */

function ensure_booking_tables(
    PDO $pdo,
    string $key
):void
{
    if($key==='baptism'){

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS baptism_booking_details (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                appointment_id BIGINT UNSIGNED NOT NULL UNIQUE,
                child_full_name VARCHAR(245) NOT NULL,
                child_dob DATE NOT NULL,
                child_birth_place VARCHAR(255) NOT NULL,
                father_full_name VARCHAR(245) NOT NULL,
                mother_maiden_name VARCHAR(245) NOT NULL,
                parents_marriage_status VARCHAR(60) NOT NULL,
                contact_number VARCHAR(30) NOT NULL,
                contact_email VARCHAR(190) NOT NULL,
                baptism_type VARCHAR(40) NOT NULL,
                principal_male_godparent VARCHAR(245) NOT NULL,
                principal_female_godparent VARCHAR(245) NOT NULL,
                additional_godparents TEXT NULL,
                extra_godparent_count INT UNSIGNED NOT NULL DEFAULT 0,
                extra_godparent_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
                psa_birth_certificate VARCHAR(255) NULL,
                waiver_accepted TINYINT(1) NOT NULL DEFAULT 0,
                waiver_accepted_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(appointment_id)
                    REFERENCES appointments(id)
                    ON DELETE CASCADE
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
        ");

        // Migrate older databases where the baptism table already exists
        // but the waiver columns have not yet been added.
        $waiverColumns = [
            'waiver_accepted' =>
                "ALTER TABLE baptism_booking_details
                 ADD COLUMN waiver_accepted TINYINT(1) NOT NULL DEFAULT 0",
            'waiver_accepted_at' =>
                "ALTER TABLE baptism_booking_details
                 ADD COLUMN waiver_accepted_at DATETIME NULL"
        ];

        foreach ($waiverColumns as $columnName => $alterSql) {
            $columnCheck = $pdo->prepare("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'baptism_booking_details'
                  AND COLUMN_NAME = ?
            ");
            $columnCheck->execute([$columnName]);

            if ((int)$columnCheck->fetchColumn() === 0) {
                $pdo->exec($alterSql);
            }
        }
    }


    if($key==='funeral'){

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS funeral_booking_details (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                appointment_id BIGINT UNSIGNED NOT NULL UNIQUE,
                deceased_name VARCHAR(245) NOT NULL,
                death_date DATE NOT NULL,
                deceased_age SMALLINT UNSIGNED NOT NULL,
                deceased_dob DATE NULL,
                deceased_address TEXT NOT NULL,
                kin_name VARCHAR(245) NOT NULL,
                kin_relationship VARCHAR(100) NOT NULL,
                kin_phone VARCHAR(30) NOT NULL,
                kin_email VARCHAR(190) NOT NULL,
                tier VARCHAR(30) NOT NULL,
                service_type VARCHAR(100) NOT NULL,
                current_location TEXT NOT NULL,
                resting_place VARCHAR(245) NOT NULL,
                transport VARCHAR(100),
                burial_time TIME NOT NULL,
                priest VARCHAR(245),
                offering DECIMAL(12,2) NOT NULL,
                death_certificate VARCHAR(255) NOT NULL,
                transfer_clearance VARCHAR(255),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(appointment_id)
                    REFERENCES appointments(id)
                    ON DELETE CASCADE
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
        ");

        try{
            $pdo->exec("
                ALTER TABLE funeral_booking_details
                ADD COLUMN deceased_dob DATE NULL
                AFTER deceased_age
            ");
        }catch(Throwable $ignored){}
    }


    if($key==='mass'){

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS mass_intention_details (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                appointment_id BIGINT UNSIGNED NOT NULL UNIQUE,
                intention_type VARCHAR(100) NOT NULL,
                subcategory VARCHAR(120) NULL,
                offered_for VARCHAR(245) NOT NULL,
                person_status VARCHAR(20) NOT NULL,
                requestor_name VARCHAR(245) NOT NULL,
                contact_number VARCHAR(30) NOT NULL,
                contact_email VARCHAR(190) NOT NULL,
                offering DECIMAL(12,2) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(appointment_id)
                    REFERENCES appointments(id)
                    ON DELETE CASCADE
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
        ");


        $pdo->exec("
            CREATE TABLE IF NOT EXISTS mass_intention_offered_names (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                appointment_id BIGINT UNSIGNED NOT NULL,
                person_name VARCHAR(245) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                INDEX (appointment_id),
                FOREIGN KEY (appointment_id)
                    REFERENCES appointments(id)
                    ON DELETE CASCADE
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
        ");
    }


    if($key==='blessing'){

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS blessing_booking_details (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                appointment_id BIGINT UNSIGNED NOT NULL UNIQUE,
                category VARCHAR(100) NOT NULL,
                location_setting VARCHAR(30) NOT NULL,
                requestor_name VARCHAR(245) NOT NULL,
                contact_number VARCHAR(30) NOT NULL,
                venue_address TEXT NULL,
                landmark TEXT NULL,
                transportation VARCHAR(100) NULL,
                preferred_priest VARCHAR(245) NULL,
                offering DECIMAL(12,2) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(appointment_id)
                    REFERENCES appointments(id)
                    ON DELETE CASCADE
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
        ");
    }
}


/* ---------- Services + payment settings ---------- */

// Make sure Funeral exists and has the minimum stipend.

$pdo->exec("
    INSERT INTO services(
        name,
        description,
        duration_minutes,
        fee,
        status
    )
    SELECT
        'Funeral',
        'Arrange a funeral Mass, blessing, or burial service.',
        120,
        2000,
        'active'
    WHERE NOT EXISTS (
        SELECT 1
        FROM services
        WHERE LOWER(name)='funeral'
    )
");


$pdo->exec("
    UPDATE services
    SET fee=2000
    WHERE LOWER(name)='funeral'
      AND fee<2000
");


$services=$pdo->query("
    SELECT *
    FROM services
    WHERE status='active'
      AND LOWER(TRIM(name)) IN (
          'baptism',
          'blessing',
          'mass intention',
          'funeral'
      )
    ORDER BY name
")->fetchAll();


$pdo->exec("
    INSERT IGNORE INTO payment_settings(id)
    VALUES(1)
");


$paymentSettings=$pdo
    ->query("
        SELECT *
        FROM payment_settings
        WHERE id=1
    ")
    ->fetch();


$onlineEnabled=
    !empty($paymentSettings['gcash_account_name'])
    && !empty($paymentSettings['gcash_number'])
    && !empty($paymentSettings['gcash_qr_path']);


/* =========================================================
 * SUBMIT BOOKING
 * ========================================================= */

if($_SERVER['REQUEST_METHOD']==='POST'){

    /*
     * If PHP received the request but $_POST is empty,
     * the request probably exceeded PHP's upload/request limit.
     */

    if(
        (int)($_SERVER['CONTENT_LENGTH']??0)>0
        && !$_POST
    ){

        $errors[]=
            'The upload request is too large. '
            .'Please make sure every selected file is '
            .'5 MB or smaller.';

    }else{

        verify_csrf();

        $errors=array_merge(
            $errors,
            validate_each_upload_max_size()
        );
    }
}


if(
    $_SERVER['REQUEST_METHOD']==='POST'
    && !$errors
){

    $sid=(int)($_POST['service_id']??0);

    $date=(string)($_POST['appointment_date']??'');

    $time=(string)($_POST['start_time']??'');

    $notes=post_text('notes',2000);


    $q=$pdo->prepare("
        SELECT *
        FROM services
        WHERE id=?
          AND status='active'
    ");

    $q->execute([$sid]);

    $service=$q->fetch();

    $svcName=$service
        ? strtolower(trim((string)$service['name']))
        : '';


    if(
        !in_array(
            $svcName,
            BOOKABLE,
            true
        )
    ){
        $errors[]='Choose a valid service.';
    }


    $isBaptism=$svcName==='baptism';
    $isBlessing=$svcName==='blessing';
    $isMass=$svcName==='mass intention';
    $isFuneral=$svcName==='funeral';

    $key=SERVICE_KEYS[$svcName]??'';


    /* ---------- Payment ---------- */

    /*
     * Mass offering is optional.
     * If an amount is entered, it is treated as
     * an online GCash offering.
     */

    $massOfferingRaw=$isMass
        ? trim((string)($_POST['mass_offering']??''))
        : '';

    $massHasOffering=
        $isMass
        && $massOfferingRaw!==''
        && is_numeric($massOfferingRaw)
        && (float)$massOfferingRaw>0;


    $paymentMethod=$isMass
        ? ($massHasOffering?'online':'cash')
        : (string)($_POST['payment_method']??'cash');


    if(
        !in_array(
            $paymentMethod,
            ['cash','online'],
            true
        )
    ){
        $errors[]='Choose a valid payment method.';
    }


    if($paymentMethod==='online'){

        if(!$onlineEnabled){

            $errors[]=
                'Online payment is currently unavailable.';

        }elseif(
            empty(
                $_FILES['payment_receipt']['name']
            )
        ){

            $errors[]=
                'Upload your GCash payment receipt '
                .'before submitting.';
        }
    }


    /* =====================================================
     * SERVICE DETAILS
     * ===================================================== */

    $d=[];


    /* ---------- MASS INTENTION ---------- */

    if($isMass){

        $names=[];

        foreach(
            (array)(
                $_POST['mass_offered_names']??[]
            ) as $n
        ){

            if(
                is_string($n)
                && (
                    $n=normalize_person_name(
                        sanitize_user_text(
                            $n,
                            245
                        )
                    )
                )!==''
            ){

                $names[]=
                    mb_substr(
                        $n,
                        0,
                        245
                    );
            }
        }


        $d=[
            'type'=>
                post_text(
                    'mass_type'
                ),

            'requestor'=>
                normalize_person_name(
                    post_text(
                        'mass_requestor'
                    )
                ),

            'phone'=>
                post_text(
                    'mass_phone',
                    30
                ),

            'email'=>
                post_text(
                    'mass_email',
                    190
                ),

            'offering'=>
                post_text(
                    'mass_offering',
                    20
                ),

            'names'=>$names,

            'description'=>
                post_text(
                    'mass_intention_description',
                    1000
                )
        ];


        if($d['offering']===''){
            $d['offering']='0';
        }

        if($d['description']===''){
            $errors[]='Enter your Mass intention message.';
        }

        if(
            !in_array (
                $d['type'],
                [
                    'Thanksgiving',
                    'Repose of the Soul',
                    'Special Intention / Petition',
                    'Good Health & Healing'
                ],
                true
            )
        ){
            $errors[]=
                'Choose a valid Mass intention type.';
        }


        if(count($names)>30){

            $errors[]=
                'You can add up to 30 names per booking.';
        }


        /*
         * Person / Family names:
         * letters and spaces only.
         */

        foreach($names as $personName){

            if(
                !valid_person_name(
                    $personName
                )
            ){

                $errors[]=
                    'Names in Mass Intention may contain '
                    .'letters and spaces only.';

                break;
            }
        }


        /*
         * Requestor name:
         * letters and spaces only.
         */

        if(
            $d['requestor']!==''
            && !valid_person_name(
                $d['requestor']
            )
        ){

            $errors[]=
                'Requestor name may contain '
                .'letters and spaces only.';
        }


        if($d['requestor']===''){

            $errors[]=
                'Enter the requestor name.';
        }


        if(
            !preg_match(
                '/^09\d{9}$/',
                $d['phone']
            )
        ){

            $errors[]=
                'Enter a valid 11-digit mobile number '
                .'starting with 09.';
        }


        if(
            $d['email']!==''
            && !filter_var(
                $d['email'],
                FILTER_VALIDATE_EMAIL
            )
        ){

            $errors[]=
                'Enter a valid email address.';
        }


        if(
            !is_numeric(
                $d['offering']
            )
            || (float)$d['offering']<0
            || (float)$d['offering']>1000000
        ){

            $errors[]=
                'Enter a valid Mass offering amount.';
        }
    }


    /* ---------- BLESSING ---------- */

    if($isBlessing){

        $d=[
            'category'=>
                post_text(
                    'blessing_category'
                ),

            'requestor'=>
                normalize_person_name(
                    post_text(
                        'blessing_requestor'
                    )
                ),

            'phone'=>
                post_text(
                    'blessing_phone',
                    30
                ),

            'email'=>
                post_text(
                    'blessing_email',
                    190
                ),

            'address'=>
                post_text(
                    'blessing_address',
                    500
                ),

            'landmark'=>
                post_text(
                    'blessing_landmark',
                    500
                ),

            'transport'=>
                post_text(
                    'blessing_transport',
                    100
                ),

            'offering'=>
                post_text(
                    'blessing_offering',
                    20
                )
        ];


        if($d['offering']===''){
            $d['offering']='0';
        }


        if(
            !in_array(
                $d['category'],
                [
                    'House / Residential',
                    'Business / Store / Office'
                ],
                true
            )
        ){

            $errors[]=
                'Choose a valid blessing type.';
        }


        if($d['requestor']===''){

            $errors[]=
                'Enter the requestor name.';

        }elseif(
            !valid_person_name(
                $d['requestor']
            )
        ){

            $errors[]=
                'Requestor name may contain '
                .'letters and spaces only.';
        }


        if(
            !preg_match(
                '/^09\d{9}$/',
                $d['phone']
            )
        ){

            $errors[]=
                'Enter a valid 11-digit mobile number '
                .'starting with 09.';
        }


        if(
            $d['email']!==''
            && !filter_var(
                $d['email'],
                FILTER_VALIDATE_EMAIL
            )
        ){

            $errors[]=
                'Enter a valid email address.';
        }


        if(
            $d['address']===''
            || $d['transport']===''
        ){

            $errors[]=
                'Enter the venue address and the '
                .'transportation arrangement.';
        }


        if(
            $d['offering']===''
            || !is_numeric(
                $d['offering']
            )
            || (float)$d['offering']<1000
            || (float)$d['offering']>1000000
        ){

            $errors[]=
                'The blessing payment must be '
                .'at least ₱1,000.';
        }
    }


    /*
     * Additional Baptism sponsors.
     */

    $additional=[];


    /* ---------- BAPTISM ---------- */

    if($isBaptism){

        if(($_POST['baptism_waiver_accepted']??'')!=='1'){
            $errors[]='Please read and accept the Pre-Jordan Seminar waiver before submitting.';
        }

        $additional=
            array_values(
                array_filter(
                    array_map(
                        fn($v)=>
                            normalize_person_name(
                                sanitize_user_text(
                                    (string)$v,
                                    245
                                )
                            ),

                        (array)(
                            $_POST[
                                'additional_godparents'
                            ]??[]
                        )
                    ),

                    fn($v)=>$v!==''
                )
            );


        $d=[
            'child'=>
                normalize_person_name(
                    post_text(
                        'child_full_name'
                    )
                ),

            'dob'=>
                post_text(
                    'child_dob',
                    10
                ),

            'place'=>
                post_text(
                    'child_birth_place',
                    255
                ),

            'father'=>
                normalize_person_name(
                    post_text(
                        'father_full_name'
                    )
                ),

            'mother'=>
                normalize_person_name(
                    post_text(
                        'mother_maiden_name'
                    )
                ),

            'status'=>
                post_text(
                    'parents_marriage_status',
                    60
                ),

            'phone'=>
                post_text(
                    'baptism_contact_number',
                    30
                ),

            'email'=>
                post_text(
                    'baptism_contact_email',
                    190
                ),

            'type'=>
                post_text(
                    'baptism_type',
                    40
                ),

            'male'=>
                normalize_person_name(
                    post_text(
                        'principal_male_godparent'
                    )
                ),

            'female'=>
                normalize_person_name(
                    post_text(
                        'principal_female_godparent'
                    )
                )
        ];


        foreach(
            [
                'child',
                'dob',
                'place',
                'father',
                'mother',
                'status',
                'phone',
                'email',
                'type',
                'male',
                'female'
            ] as $k
        ){

            if($d[$k]===''){

                $errors[]=
                    'Complete all required Baptism fields.';

                break;
            }
        }


        /*
         * Baptism PERSON NAME validation.
         *
         * These fields accept letters and spaces only.
         */

        foreach(
            [
                'Child full name'=>
                    $d['child'],

                'Father full name'=>
                    $d['father'],

                'Mother maiden name'=>
                    $d['mother'],

                'Principal male godparent'=>
                    $d['male'],

                'Principal female godparent'=>
                    $d['female']
            ]
            as $label=>$personName
        ){

            if(
                $personName!==''
                && !valid_person_name(
                    $personName
                )
            ){

                $errors[]=
                    $label
                    .' may contain letters and spaces only.';
            }
        }


        /*
         * Additional sponsor names.
         */

        foreach(
            $additional
            as $personName
        ){

            if(
                !valid_person_name(
                    $personName
                )
            ){

                $errors[]=
                    'Additional sponsor names may contain '
                    .'letters and spaces only.';

                break;
            }
        }


        if(
            $d['phone']!==''
            && !preg_match(
                '/^09\d{9}$/',
                $d['phone']
            )
        ){

            $errors[]=
                'Contact number must be 11 digits '
                .'and start with 09.';
        }


        if(
            $d['email']!==''
            && !filter_var(
                $d['email'],
                FILTER_VALIDATE_EMAIL
            )
        ){

            $errors[]=
                'Enter a valid contact email.';
        }


        if(
            !in_array(
                $d['status'],
                [
                    'Married in Catholic Church',
                    'Civilly Married',
                    'Unmarried'
                ],
                true
            )
        ){

            $errors[]=
                'Choose a valid parents\' marriage status.';
        }


        if(
            !in_array(
                $d['type'],
                [
                    'Common Baptism',
                    'Solo / Special Baptism'
                ],
                true
            )
        ){

            $errors[]=
                'Choose a valid Baptism type.';
        }


        /*
         * Baptism payment rules:
         *
         * Common Baptism
         * ₱500 + ₱50 per additional sponsor.
         *
         * Solo / Special Baptism
         * ₱2,000 + ₱100 per additional sponsor.
         */

        $baptismBaseFee=
            $d['type']==='Solo / Special Baptism'
                ? 2000.00
                : 500.00;


        $baptismSponsorFee=
            $d['type']==='Solo / Special Baptism'
                ? 100.00
                : 50.00;


        $baptismExtraFee=
            count($additional)
            * $baptismSponsorFee;


        $baptismTotal=
            $baptismBaseFee
            + $baptismExtraFee;


        if(
            $d['dob']!==''
            && (
                !valid_date(
                    $d['dob']
                )
                || $d['dob']>date('Y-m-d')
            )
        ){

            $errors[]=
                'The child\'s date of birth is invalid.';
        }
    }


    /* ---------- FUNERAL ---------- */

    if($isFuneral){

        $d=[
            'name'=>
                normalize_person_name(
                    post_text(
                        'funeral_deceased_name'
                    )
                ),

            'dob'=>
                post_text(
                    'funeral_deceased_dob',
                    10
                ),

            'death'=>
                post_text(
                    'funeral_death_date',
                    10
                ),

            'address'=>
                post_text(
                    'funeral_address',
                    500
                ),

            'kin'=>
                normalize_person_name(
                    post_text(
                        'funeral_kin_name'
                    )
                ),

            'relationship'=>
                post_text(
                    'funeral_kin_relationship',
                    100
                ),

            'phone'=>
                post_text(
                    'funeral_kin_phone',
                    30
                ),

            'email'=>
                post_text(
                    'funeral_kin_email',
                    190
                ),

            'service'=>
                post_text(
                    'funeral_service_type',
                    100
                ),

            'location'=>
                post_text(
                    'funeral_current_location',
                    500
                ),

            'resting'=>
                post_text(
                    'funeral_resting_place'
                ),

            'offering'=>
                post_text(
                    'funeral_offering',
                    20
                ),

            'transfer'=>
                post_text(
                    'funeral_transfer_required',
                    1
                )
        ];


        foreach(
            [
                'name',
                'dob',
                'death',
                'address',
                'kin',
                'relationship',
                'phone',
                'service',
                'location',
                'resting'
            ] as $k
        ){

            if($d[$k]===''){

                $errors[]=
                    'Complete all required Funeral fields.';

                break;
            }
        }


        /*
         * Funeral PERSON NAME validation.
         */

        if(
            $d['name']!==''
            && !valid_person_name(
                $d['name']
            )
        ){

            $errors[]=
                'Deceased full name may contain '
                .'letters and spaces only.';
        }


        if(
            $d['kin']!==''
            && !valid_person_name(
                $d['kin']
            )
        ){

            $errors[]=
                'Next-of-kin full name may contain '
                .'letters and spaces only.';
        }


        /*
         * Relationship must describe another person's relationship
         * to the deceased. "Self" is not valid because the deceased
         * cannot be their own next of kin.
         */
        if(
            $d['relationship']!==''
            && mb_strtolower(
                trim($d['relationship']),
                'UTF-8'
            )==='self'
        ){

            $errors[]=
                'Relationship to deceased cannot be Self. '
                .'Enter the actual relationship, such as '
                .'Spouse, Child, Sibling, Parent, or Relative.';
        }


        if(
            $d['phone']!==''
            && !preg_match(
                '/^09\d{9}$/',
                $d['phone']
            )
        ){

            $errors[]=
                'Next-of-kin mobile number must be '
                .'11 digits and start with 09.';
        }


        if(
            $d['email']!==''
            && !filter_var(
                $d['email'],
                FILTER_VALIDATE_EMAIL
            )
        ){

            $errors[]=
                'Enter a valid next-of-kin email.';
        }


        if(
            !in_array(
                $d['service'],
                [
                    'Funeral Mass with Casket',
                    'Funeral Mass / Blessing with Urn'
                ],
                true
            )
        ){

            $errors[]=
                'Choose a valid funeral service type.';
        }


        $bd=DateTime::createFromFormat(
            '!Y-m-d',
            $d['dob']
        );

        $dd=DateTime::createFromFormat(
            '!Y-m-d',
            $d['death']
        );

        $today=new DateTime('today');

        /*
         * Date of death must be within the last one month.
         * Example: if today is Nov. 2, the earliest accepted date is Oct. 2.
         */
        $oneMonthAgo=(clone $today)->modify('-1 month');



        if(
            !$bd
            || $bd->format('Y-m-d')!==$d['dob']
            || $bd>$today
        ){

            $errors[]=
                'Enter a valid date of birth.';
        }


        if(
            !$dd
            || $dd->format('Y-m-d')!==$d['death']
            || $dd>$today
            || $dd<$oneMonthAgo
            || (
                $bd
                && $dd<$bd
            )
        ){

            $errors[]=
                'Date of death must be within one month before today, '
                .'must not be in the future, and must be after the date of birth.';
        }


        $d['age']=
            (
                $bd
                && $dd
                && $dd>=$bd
            )
                ? $bd->diff($dd)->y
                : 0;


        if(
            $d['offering']===''
            || !is_numeric(
                $d['offering']
            )
            || (float)$d['offering']<2000
        ){

            $errors[]=
                'The funeral stipend must be '
                .'at least ₱2,000.';
        }


        if(
            empty(
                $_FILES[
                    'funeral_death_certificate'
                ]['name']
            )
        ){

            $errors[]=
                'Upload the death certificate.';
        }


        if(
            $d['transfer']==='1'
            && empty(
                $_FILES[
                    'funeral_transfer'
                ]['name']
            )
        ){

            $errors[]=
                'Upload the parish transfer clearance.';
        }


        /*
         * Sunday uses the regular
         * 12 NN / 1 PM / 2 PM schedule.
         *
         * Monday-Saturday are
         * Special Funeral days.
         */
    }


    /* ---------- Date and time ---------- */

    /* Both Casket and Urn: no 7-day deadline; never book before death. */
    if ($isFuneral && valid_date((string)($d['death'] ?? '')) && valid_date($date)) {
        if ($date < (string)$d['death']) {
            $errors[] = 'The funeral booking date cannot be earlier than the date of death.';
        }
    }

    if(
        !valid_date($date)
        || $date<date('Y-m-d')
    ){

        $errors[]=
            'Choose today or a future date.';
    }


    if($time===''){

        $errors[]=
            'Choose a start time.';
    }


    $groupSession=
        $isBaptism
        && ($d['type']??'')
            ==='Common Baptism';


    if(
        $isBaptism
        && valid_date($date)
    ){

        if(
            $date<
            date(
                'Y-m-d',
                strtotime('+7 days')
            )
        ){

            $errors[]=
                'Baptism must be booked '
                .'at least 1 week in advance.';
        }


        if(
            $groupSession
            && (
                (int)date(
                    'w',
                    strtotime($date)
                )!==0

                || substr(
                    $time,
                    0,
                    5
                )!=='11:00'
            )
        ){

            $errors[]=
                'Common Baptism is available '
                .'on Sundays at 11:00 AM, '
                .'after the 10:00 AM Mass.';
        }


        if(
            ($d['type']??'')
                ==='Solo / Special Baptism'
        ){

            if(
                (int)date(
                    'w',
                    strtotime($date)
                )===0
            ){

                $errors[]=
                    'Solo / Special Baptism is available '
                    .'Monday through Saturday only.';
            }


            if(
                $time!==''
                && (
                    substr(
                        $time,
                        0,
                        5
                    )<'08:00'

                    || substr(
                        $time,
                        0,
                        5
                    )>='17:00'
                )
            ){

                $errors[]=
                    'Solo / Special Baptism may only '
                    .'start from 8:00 AM until before '
                    .'5:00 PM. A 5:00 PM start time '
                    .'is not allowed.';
            }
        }
    }


    if(
        $isBlessing
        && valid_date($date)
        && $date<
            date(
                'Y-m-d',
                strtotime('+2 days')
            )
    ){

        $errors[]=
            'Blessing must be booked '
            .'at least 2 days in advance.';
    }


    /*
     * Mass Intention must match
     * an actual Mass Manager schedule.
     */

    $matchingMass=null;


    if(
        $isMass
        && valid_date($date)
        && $time!==''
    ){

        foreach(
            blessing_masses_for_date(
                $pdo,
                $date
            )
            as $m
        ){

            if(
                substr(
                    (string)$m['start_time'],
                    0,
                    5
                )
                ===
                substr(
                    $time,
                    0,
                    5
                )
            ){

                $matchingMass=$m;
                break;
            }
        }


        if(!$matchingMass){

            $errors[]=
                'Mass intentions can only be booked '
                .'for a scheduled Holy Mass. '
                .'Choose a Mass from the list.';

        }elseif(
            new DateTimeImmutable(
                $date.' '
                .$matchingMass['start_time']
            )
            <=
            new DateTimeImmutable('now')
        ){

            $errors[]=
                'This Holy Mass has already started. '
                .'Choose an upcoming Mass.';
        }
    }


    /*
     * Availability (server-side, in case the form is bypassed)
     */

    if(!$errors){

        $start=new DateTime("$date $time");

        $minutes=$matchingMass
            ?(int)(
                (
                    strtotime($date.' '.$matchingMass['end_time'])
                    -strtotime($date.' '.$matchingMass['start_time'])
                )/60
            )
            :(
                $groupSession
                    ?30
                    :(
                        $isFuneral
                            ?60
                            :(int)$service['duration_minutes']
                    )
            );

        $end=(clone $start)
            ->modify('+'.$minutes.' minutes');

        $startTime=$start->format('H:i:s');
        $endTime=$end->format('H:i:s');


        if($isFuneral){

            $funeralDay=(int)$start->format('w');
            $funeralClock=$start->format('H:i');

            if(
                $funeralDay===0
                && !in_array(
                    $funeralClock,
                    ['12:00','13:00','14:00'],
                    true
                )
            ){
                $errors[]=
                    'Sunday funerals are available at '
                    .'12:00 NN, 1:00 PM, or 2:00 PM only.';
            }

            if(
                $funeralDay!==0
                && (
                    $funeralClock<'08:00'
                    || $funeralClock>'15:00'
                )
            ){
                $errors[]=
                    'Special Funeral bookings from Monday '
                    .'to Saturday may start from '
                    .'8:00 AM to 3:00 PM only.';
            }
        }


        if(
            $isBaptism
            && !$groupSession
            && $end->format('H:i')>'17:00'
        ){
            $errors[]=
                'Solo / Special Baptism must finish '
                .'by 5:00 PM.';
        }


        // Parish service bookings cannot START
        // at 5:00 PM or later.
        //
        // Mass Intention is excluded because it
        // follows the actual Holy Mass schedule.

        if(
            !$isMass
            && $start->format('H:i')>='17:00'
        ){
            $errors[]=
                'Bookings cannot start at 5:00 PM or later. '
                .'Please choose an earlier available time.';
        }


        if(!$isMass){

            // All ordinary services must respect
            // parish events and the daily Mass schedule.

            $ev=$pdo->prepare("
                SELECT
                    title,
                    start_time,
                    end_time
                FROM events
                WHERE event_date=?
                  AND start_time IS NOT NULL
                  AND end_time IS NOT NULL
                  AND start_time<?
                  AND end_time>?
                ORDER BY start_time
                LIMIT 1
            ");

            $ev->execute([
                $date,
                $endTime,
                $startTime
            ]);


            if($event=$ev->fetch()){

                $errors[]=
                    'This time is unavailable because '
                    .'the parish event '
                    .($event['title']?:'scheduled event')
                    .' runs from '
                    .date(
                        'g:i A',
                        strtotime($event['start_time'])
                    )
                    .' to '
                    .date(
                        'g:i A',
                        strtotime($event['end_time'])
                    )
                    .'.';
            }


            if(
                $sm=mass_conflict(
                    $pdo,
                    $date,
                    $startTime,
                    $endTime
                )
            ){

                $errors[]=
                    'This time overlaps with '
                    .($sm['title']?:'Holy Mass')
                    .' ('
                    .date(
                        'g:i A',
                        strtotime($sm['start_time'])
                    )
                    .'–'
                    .date(
                        'g:i A',
                        strtotime($sm['end_time'])
                    )
                    .'). Please choose another slot.';
            }


            // Common Baptism is a shared parish session;
            // other Common Baptism families do not block it.

            if(!$groupSession){

                $c=$pdo->prepare("
                    SELECT COUNT(*)
                    FROM appointments
                    WHERE appointment_date=?
                      AND status IN (
                          'pending',
                          'approved',
                          'needs_action',
                          'resubmitted',
                          'rescheduled_pending'
                      )
                      AND start_time<?
                      AND end_time>?
                ");

                $c->execute([
                    $date,
                    $endTime,
                    $startTime
                ]);


                if(
                    (int)$c->fetchColumn()>0
                ){
                    $errors[]=
                        'That date and time is already occupied. '
                        .'Please choose an available time slot.';
                }
            }


            if(
                !$groupSession
                && mass_baptism_reserved_overlap(
                    $date,
                    $startTime,
                    $endTime
                )
            ){

                $errors[]=
                    'This time is reserved for the Sunday '
                    .'Common Baptism session. '
                    .'Please select another time.';
            }
        }
    }


    /* =====================================================
     * SAVE EVERYTHING AS ONE BOOKING
     * ===================================================== */

    if(!$errors){

        try{

            $receiptPath=null;


            if($paymentMethod==='online'){

                $receiptPath=
                    'uploads/payment_receipts/'
                    .secure_image_upload(
                        $_FILES['payment_receipt'],
                        __DIR__.'/../uploads/payment_receipts',
                        'receipt',
                        5
                    );
            }


            ensure_booking_tables(
                $pdo,
                $key
            );


            $pdo->beginTransaction();


            $ref=appointment_ref();


            $pdo->prepare("
                INSERT INTO appointments(
                    reference_no,
                    user_id,
                    service_id,
                    resource_id,
                    appointment_date,
                    start_time,
                    end_time,
                    notes,
                    status,
                    payment_method,
                    receipt_path,
                    payment_status
                )
                VALUES(
                    ?,
                    ?,
                    ?,
                    NULL,
                    ?,
                    ?,
                    ?,
                    ?,
                    'pending',
                    ?,
                    ?,
                    ?
                )
            ")->execute([
                $ref,
                $u['id'],
                $sid,
                $date,
                $startTime,
                $endTime,
                $notes,
                $paymentMethod,
                $receiptPath,
                $paymentMethod==='online'
                    ?'pending'
                    :'not_required'
            ]);


            $aid=(int)$pdo->lastInsertId();


            /* ---------- SAVE BAPTISM ---------- */

            if($isBaptism){

                $psa=null;


                if(
                    !empty(
                        $_FILES[
                            'baptism_psa'
                        ]['name']
                    )
                    &&
                    (
                        $_FILES[
                            'baptism_psa'
                        ]['error']
                        ??UPLOAD_ERR_NO_FILE
                    )
                    !==UPLOAD_ERR_NO_FILE
                ){

                    $psa=
                        'uploads/baptism_documents/'
                        .secure_document_upload(
                            $_FILES['baptism_psa'],
                            __DIR__
                            .'/../uploads/baptism_documents',
                            'psa-birth'
                        );
                }


                $count=count($additional);


                $pdo->prepare("
                    INSERT INTO baptism_booking_details(
                        appointment_id,
                        child_full_name,
                        child_dob,
                        child_birth_place,
                        father_full_name,
                        mother_maiden_name,
                        parents_marriage_status,
                        contact_number,
                        contact_email,
                        baptism_type,
                        principal_male_godparent,
                        principal_female_godparent,
                        additional_godparents,
                        extra_godparent_count,
                        extra_godparent_fee,
                        psa_birth_certificate,
                        waiver_accepted,
                        waiver_accepted_at
                    )
                    VALUES(
                        ?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NOW()
                    )
                ")->execute([
                    $aid,
                    $d['child'],
                    $d['dob'],
                    $d['place'],
                    $d['father'],
                    $d['mother'],
                    $d['status'],
                    $d['phone'],
                    $d['email'],
                    $d['type'],
                    $d['male'],
                    $d['female'],

                    $additional
                        ?json_encode(
                            $additional,
                            JSON_UNESCAPED_UNICODE
                        )
                        :null,

                    $count,
                    $baptismExtraFee,
                    $psa
                ]);


            /* ---------- SAVE BLESSING ---------- */

            }elseif($isBlessing){

                $pdo->prepare("
                    INSERT INTO blessing_booking_details(
                        appointment_id,
                        category,
                        location_setting,
                        requestor_name,
                        contact_number,
                        venue_address,
                        landmark,
                        transportation,
                        preferred_priest,
                        offering
                    )
                    VALUES(
                        ?,?,?,?,?,?,?,?,?,?
                    )
                ")->execute([
                    $aid,
                    $d['category'],
                    'On-Site',
                    $d['requestor'],
                    $d['phone'],
                    $d['address'],
                    $d['landmark'],
                    $d['transport'],
                    '',
                    (float)$d['offering']
                ]);


            /* ---------- SAVE MASS INTENTION ---------- */

            }elseif($isMass){

                $pdo->prepare("
                    INSERT INTO mass_intention_details(
                        appointment_id,
                        intention_type,
                        subcategory,
                        offered_for,
                        person_status,
                        requestor_name,
                        contact_number,
                        contact_email,
                        offering
                    )
                    VALUES(
                        ?,?,?,?,?,?,?,?,?
                    )
                ")->execute([
                    $aid,
                    $d['type'],
                    $d['description'],
                    implode(', ',$d['names']),

                    $d['type']==='Repose of the Soul'
                        ?'Deceased'
                        :'Living',

                    $d['requestor'],
                    $d['phone'],
                    $d['email'],
                    (float)$d['offering']
                ]);


                $saveName=$pdo->prepare("
                    INSERT INTO mass_intention_offered_names(
                        appointment_id,
                        person_name,
                        sort_order
                    )
                    VALUES(
                        ?,?,?
                    )
                ");


                foreach(
                    $d['names']
                    as $i=>$n
                ){
                    $saveName->execute([
                        $aid,
                        $n,
                        $i
                    ]);
                }


            /* ---------- SAVE FUNERAL ---------- */

            }elseif($isFuneral){

                $death=
                    store_funeral_file(
                        'funeral_death_certificate'
                    );


                $transfer=
                    store_funeral_file(
                        'funeral_transfer'
                    );


                $pdo->prepare("
                    INSERT INTO funeral_booking_details(
                        appointment_id,
                        deceased_name,
                        death_date,
                        deceased_age,
                        deceased_dob,
                        deceased_address,
                        kin_name,
                        kin_relationship,
                        kin_phone,
                        kin_email,
                        tier,
                        service_type,
                        current_location,
                        resting_place,
                        transport,
                        burial_time,
                        priest,
                        offering,
                        death_certificate,
                        transfer_clearance
                    )
                    VALUES(
                        ?,?,?,?,?,?,?,?,?,?,
                        'Regular',
                        ?,?,?,?,
                        '00:00',
                        '',
                        ?,?,?
                    )
                ")->execute([
                    $aid,
                    $d['name'],
                    $d['death'],
                    (int)$d['age'],
                    $d['dob'],
                    $d['address'],
                    $d['kin'],
                    $d['relationship'],
                    $d['phone'],
                    $d['email'],
                    $d['service'],
                    $d['location'],
                    $d['resting'],
                    null,
                    (float)$d['offering'],
                    $death,
                    $transfer
                ]);
            }


            /* ---------- HISTORY ---------- */

            $pdo->prepare("
                INSERT INTO appointment_history(
                    appointment_id,
                    status,
                    note,
                    changed_by
                )
                VALUES(
                    ?,
                    'pending',
                    'Booking submitted',
                    ?
                )
            ")->execute([
                $aid,
                $u['id']
            ]);


            log_activity(
                $pdo,
                $u['id'],
                'Appointment booked',
                $ref
            );


            $pdo->commit();


            /*
             * Keep submitted booking details for
             * the success / Booking Summary screen.
             */

            $successSummary=[
                'service'=>
                    (string)$service['name'],

                'date'=>$date,

                'time'=>$startTime,

                'payment'=>$paymentMethod,

                'status'=>'Pending',

                'notes'=>$notes,

                'details'=>[]
            ];


            /* ---------- Baptism summary ---------- */

            if($isBaptism){

                $successSummary['details']=[

                    'Baptism type'=>
                        $d['type'],

                    "Child's full name"=>
                        $d['child'],

                    'Date of birth'=>
                        $d['dob'],

                    'Place of birth'=>
                        $d['place'],

                    "Father's full name"=>
                        $d['father'],

                    "Mother's maiden name"=>
                        $d['mother'],

                    "Parents' marriage status"=>
                        $d['status'],

                    'Contact number'=>
                        $d['phone'],

                    'Contact email'=>
                        $d['email'],

                    'Principal male godparent'=>
                        $d['male'],

                    'Principal female godparent'=>
                        $d['female'],

                    'Additional sponsors'=>
                        $additional
                            ?implode(
                                ', ',
                                $additional
                            )
                            :'None',

                    'Base baptism fee'=>
                        '₱'
                        .number_format(
                            $baptismBaseFee,
                            2
                        ),

                    'Additional sponsor fee'=>
                        '₱'
                        .number_format(
                            $baptismExtraFee,
                            2
                        ),

                    'Total amount to be paid'=>
                        '₱'
                        .number_format(
                            $baptismTotal,
                            2
                        )
                ];


            /* ---------- Blessing summary ---------- */

            }elseif($isBlessing){

                $successSummary['details']=[

                    'Type of blessing'=>
                        $d['category'],

                    "Requestor's full name"=>
                        $d['requestor'],

                    'Mobile number'=>
                        $d['phone'],

                    'Email'=>
                        $d['email']!==''
                            ?$d['email']
                            :'Not provided',

                    'Complete address'=>
                        $d['address'],

                    'Landmark'=>
                        $d['landmark']!==''
                            ?$d['landmark']
                            :'Not provided',

                    'Transportation'=>
                        $d['transport'],

                    'Blessing payment'=>
                        '₱'
                        .number_format(
                            (float)$d['offering'],
                            2
                        )
                ];


            /* ---------- Mass summary ---------- */

            }elseif($isMass){

                $successSummary['details']=[

                    'Type of intention'=>
                        $d['type'],

                    'Person / Family'=>
                        $d['names']
                            ?implode(
                                ', ',
                                $d['names']
                            )
                            :'Not specified',

                    'Intention message'=>
                        $d['description']!==''
                            ?$d['description']
                            :'Not provided',

                    "Requestor's full name"=>
                        $d['requestor'],

                    'Mobile number'=>
                        $d['phone'],

                    'Email'=>
                        $d['email']!==''
                            ?$d['email']
                            :'Not provided',

                    'Mass offering'=>
                        (float)$d['offering']>0
                            ?'₱'
                                .number_format(
                                    (float)$d['offering'],
                                    2
                                )
                            :'No offering'
                ];


            /* ---------- Funeral summary ---------- */

            }elseif($isFuneral){

                $successSummary['details']=[

                    'Service type'=>
                        $d['service'],

                    "Deceased's full name"=>
                        $d['name'],

                    'Date of birth'=>
                        $d['dob'],

                    'Date of death'=>
                        $d['death'],

                    'Home address'=>
                        $d['address'],

                    "Next of kin's full name"=>
                        $d['kin'],

                    'Relationship to deceased'=>
                        $d['relationship'],

                    'Mobile number'=>
                        $d['phone'],

                    'Email'=>
                        $d['email'],

                    'Current location / funeral home'=>
                        $d['location'],

                    'Final resting place'=>
                        $d['resting'],

                    'Transportation'=>
                        $d['transport']!==''
                            ?$d['transport']
                            :'Not provided',

                    'Stipend'=>
                        '₱'
                        .number_format(
                            (float)$d['offering'],
                            2
                        )
                ];
            }


            flash(
                'booking_success',
                'Booking submitted successfully.'
                .'|Your request has been sent to the parish office. '
                .'Please wait for administrator approval.'
                .'|'.$ref
                .'|'
                .base64_encode(
                    json_encode(
                        $successSummary
                    )
                )
            );


            /*
             * After the service booking is successfully saved,
             * return to the Services tab of My Appointments.
             */
            redirect(
                'book-service.php'
            );


        }catch(RuntimeException $ex){

            if(
                $pdo->inTransaction()
            ){
                $pdo->rollBack();
            }

            $errors[]=
                $ex->getMessage();


        }catch(Throwable $ex){

            if(
                $pdo->inTransaction()
            ){
                $pdo->rollBack();
            }

            error_log(
                $ex->getMessage()
            );

            $errors[]=
                'Your booking could not be saved. '
                .'Please try again.';
        }
    }
}


/* =========================================================
 * PAGE DATA
 * ========================================================= */

$reopenServiceId=
    $errors
        ?(int)($_POST['service_id']??0)
        :0;


$bookingSuccess=
    flash(
        'booking_success'
    );


$bookingSuccessParts=
    $bookingSuccess!==null
        ?explode(
            '|',
            $bookingSuccess,
            4
        )
        :[];


$bookingSuccessSummary=[];


if(
    !empty(
        $bookingSuccessParts[3]
    )
){

    $decodedSummary=
        base64_decode(
            $bookingSuccessParts[3],
            true
        );


    if(
        $decodedSummary!==false
    ){

        $parsedSummary=
            json_decode(
                $decodedSummary,
                true
            );


        if(
            is_array(
                $parsedSummary
            )
        ){
            $bookingSuccessSummary=
                $parsedSummary;
        }
    }
}


$pageTitle='Book a service.';
$eyebrow='Appointments';


/*
 * Details taken from the registered parishioner account.
 * Any missing column simply stays blank.
 */

$me=[

    'name'=>
        trim(
            (string)(
                $u['full_name']
                ??''
            )
        ),

    'phone'=>
        (string)(
            $u['contact_number']
            ??''
        ),

    'email'=>
        (string)(
            $u['email']
            ??''
        ),

    'address'=>
        trim(
            (string)(
                $u['address']
                ??''
            )
        )
];

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Book Service</title>

<link rel="stylesheet" href="../assets/css/style.css?v=20261010-booking-modal-centered">

<style>

#bookingSuccessOverlay,
#bookingErrorOverlay{
    position:fixed!important;
    inset:0!important;
    z-index:2147483000!important;
    display:flex!important;
    align-items:center!important;
    justify-content:center!important;
    box-sizing:border-box!important;
    padding:20px!important;
    background:rgba(19,28,43,.62)!important;
    overflow-y:auto!important
}

#bookingSuccessOverlay .booking-success-dialog,
#bookingErrorOverlay .booking-error-dialog{
    position:relative!important;
    box-sizing:border-box!important;
    width:min(100%,480px)!important;
    max-height:calc(100dvh - 40px)!important;
    overflow-y:auto!important;
    margin:auto!important;
    padding:32px 28px!important;
    background:#fffcf8!important;
    color:#172132!important;
    border-radius:22px!important;
    box-shadow:0 24px 70px rgba(0,0,0,.28)!important;
    text-align:center!important
}

#bookingSuccessOverlay .booking-success-icon{
    display:grid;
    place-items:center;
    width:62px;
    height:62px;
    margin:0 auto 15px;
    border-radius:50%;
    background:#e5f2e9;
    color:#267347;
    font-size:34px;
    font-weight:700
}

#bookingSuccessOverlay .booking-success-reference{
    display:grid;
    gap:6px;
    background:#f0e8dc;
    border-radius:12px;
    padding:14px;
    margin:0 0 17px;
    overflow-wrap:anywhere
}

#bookingSuccessOverlay .booking-success-dialog{
    padding:0!important;
    overflow:hidden!important
}

#bookingSuccessOverlay .booking-success-close{
    position:absolute!important;
    top:14px!important;
    right:14px!important;
    z-index:30!important;
    display:grid!important;
    place-items:center!important;
    width:42px!important;
    height:42px!important;
    padding:0!important;
    border:1px solid #e7cf82!important;
    border-radius:50%!important;
    background:#fff8e8!important;
    color:#3b2a1f!important;
    font:normal 30px/1 Arial,sans-serif!important;
    cursor:pointer!important;
    box-shadow:0 2px 8px rgba(59,42,31,.12)!important;
}
#bookingSuccessOverlay .booking-success-close:hover,
#bookingSuccessOverlay .booking-success-close:focus-visible{
    background:#f6e8c8!important;
    outline:2px solid #b58b2a!important;
    outline-offset:2px!important;
}

#bookingSuccessOverlay .booking-success-layout{
    display:grid;
    grid-template-columns:minmax(330px,.82fr) minmax(520px,1.18fr);
    min-height:610px
}

#bookingSuccessOverlay .booking-success-confirmation{
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    padding:44px 42px;
    text-align:center;
    background:#fffefb;
    border-right:1px solid #e7cf82
}

#bookingSuccessOverlay .booking-success-confirmation h2{
    margin:8px 0 18px;
    color:#3b2a1f;
    font-size:38px;
    line-height:1.08
}

#bookingSuccessOverlay .booking-success-confirmation>p{
    margin:0 0 24px;
    color:#5a4030;
    font-size:17px;
    line-height:1.75
}

#bookingSuccessOverlay .booking-success-eyebrow{
    margin:10px 0 8px;
    color:#95701f;
    font-size:12px;
    font-weight:800;
    letter-spacing:.18em;
    text-transform:uppercase
}

#bookingSuccessOverlay .booking-success-reference-panel{
    width:100%;
    box-sizing:border-box;
    padding:18px;
    background:#f6e8c8;
    border:1px solid #dfc56f;
    border-radius:14px;
    text-align:center;
    overflow-wrap:anywhere
}

#bookingSuccessOverlay .booking-success-reference-panel small{
    display:block;
    margin-bottom:8px;
    color:#755719;
    font-size:12px;
    font-weight:700;
    letter-spacing:.12em
}

#bookingSuccessOverlay .booking-success-reference-panel strong{
    font-size:19px;
    color:#3b2a1f;
    letter-spacing:.04em
}

#bookingSuccessOverlay #bookingSuccessOkay{
    width:min(100%,295px);
    margin-top:18px
}

#bookingSuccessOverlay .booking-success-summary{
    padding:44px 46px;
    background:#fff9ed;
    text-align:left;
    overflow-y:auto;
    max-height:calc(100dvh - 40px);
    box-sizing:border-box
}

#bookingSuccessOverlay .booking-summary-eyebrow{
    color:#95701f;
    font-size:12px;
    font-weight:800;
    letter-spacing:.16em;
    text-transform:uppercase;
    margin-bottom:10px
}

#bookingSuccessOverlay .booking-success-summary h2{
    margin:0;
    color:#3b2a1f;
    font-size:32px;
    line-height:1.1
}

#bookingSuccessOverlay .booking-summary-intro{
    margin:13px 0 18px;
    color:#5a4030;
    line-height:1.6
}

#bookingSuccessOverlay .booking-summary-service{
    display:inline-block;
    margin-bottom:24px;
    padding:9px 14px;
    border:1px solid #dfc56f;
    border-radius:999px;
    background:#faf3d7;
    color:#3b2a1f;
    font-weight:700
}

#bookingSuccessOverlay .booking-summary-section{
    padding-top:20px;
    border-top:1px solid #e7cf82;
    margin-top:4px
}

#bookingSuccessOverlay .booking-summary-section-title{
    margin-bottom:17px;
    color:#755719;
    font-size:12px;
    font-weight:800;
    letter-spacing:.14em;
    text-transform:uppercase
}

#bookingSuccessOverlay .booking-summary-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:20px 34px
}

#bookingSuccessOverlay .booking-summary-item span{
    display:block;
    margin-bottom:5px;
    color:#95701f;
    font-size:13px
}

#bookingSuccessOverlay .booking-summary-item strong{
    display:block;
    color:#3b2a1f;
    font-size:16px;
    line-height:1.45;
    overflow-wrap:anywhere
}

#bookingSuccessOverlay .booking-summary-mobile-btn{
    display:none;
    width:100%;
    margin:14px 0 0
}

#bookingSummaryMobile{
    display:none
}

@media (min-width:701px){
    #bookingSuccessOverlay .booking-success-dialog{
        width:min(1225px,calc(100vw - 44px))!important;
        max-height:calc(100dvh - 40px)!important
    }
}

@media (max-width:700px){

    #bookingSuccessOverlay{
        padding:14px!important
    }

    #bookingSuccessOverlay .booking-success-dialog{
        width:min(100%,460px)!important;
        padding:0!important;
        overflow-y:auto!important
    }

    #bookingSuccessOverlay .booking-success-layout{
        display:block;
        min-height:0
    }

    #bookingSuccessOverlay .booking-success-confirmation{
        padding:30px 20px;
        border-right:0
    }

    #bookingSuccessOverlay .booking-success-confirmation h2{
        font-size:31px
    }

    #bookingSuccessOverlay .booking-success-confirmation>p{
        font-size:16px;
        line-height:1.65
    }

    #bookingSuccessOverlay .booking-success-summary{
        display:none
    }

    #bookingSuccessOverlay .booking-summary-mobile-btn{
        display:block
    }

    #bookingSuccessOverlay #bookingSuccessOkay{
        width:100%;
        margin-top:10px
    }

    #bookingSummaryMobile{
        position:fixed;
        inset:0;
        z-index:2147483100;
        display:none;
        background:#faf3d7;
        overflow-y:auto;
        padding:18px 14px 32px;
        box-sizing:border-box
    }

    #bookingSummaryMobile.is-open{
        display:block
    }

    #bookingSummaryMobile .mobile-summary-card{
        width:min(100%,620px);
        margin:0 auto;
        background:#fffdf7;
        border:1px solid #dfc56f;
        border-radius:24px;
        padding:24px 20px;
        box-sizing:border-box;
        box-shadow:0 18px 50px rgba(59,42,31,.14)
    }

    #bookingSummaryMobile .mobile-summary-back{
        appearance:none;
        border:0;
        background:transparent;
        color:#755719;
        font:inherit;
        font-weight:700;
        font-size:17px;
        padding:0;
        margin:0 0 30px;
        cursor:pointer
    }

    #bookingSummaryMobile .mobile-summary-eyebrow{
        color:#95701f;
        font-size:12px;
        font-weight:800;
        letter-spacing:.16em;
        text-transform:uppercase;
        margin-bottom:10px
    }

    #bookingSummaryMobile h2{
        margin:0;
        color:#3b2a1f;
        font-size:34px;
        line-height:1.05
    }

    #bookingSummaryMobile .mobile-summary-intro{
        margin:14px 0 20px;
        color:#5a4030;
        line-height:1.7
    }

    #bookingSummaryMobile .mobile-service-pill{
        display:inline-block;
        margin:0 0 20px;
        padding:9px 14px;
        border:1px solid #dfc56f;
        border-radius:999px;
        background:#faf3d7;
        color:#3b2a1f;
        font-weight:700
    }

    #bookingSummaryMobile .mobile-reference{
        padding:18px;
        margin-bottom:22px;
        background:#f6e8c8;
        border:1px solid #dfc56f;
        border-radius:15px
    }

    #bookingSummaryMobile .mobile-reference small,
    #bookingSummaryMobile .mobile-section-title{
        display:block;
        color:#95701f;
        font-size:12px;
        font-weight:800;
        letter-spacing:.14em;
        text-transform:uppercase
    }

    #bookingSummaryMobile .mobile-reference strong{
        display:block;
        margin-top:8px;
        color:#3b2a1f;
        font-size:21px;
        overflow-wrap:anywhere
    }

    #bookingSummaryMobile .mobile-summary-section{
        padding-top:20px;
        border-top:1px solid #e7cf82
    }

    #bookingSummaryMobile .mobile-section-title{
        margin-bottom:18px
    }

    #bookingSummaryMobile .mobile-detail{
        margin-bottom:18px
    }

    #bookingSummaryMobile .mobile-detail span{
        display:block;
        margin-bottom:5px;
        color:#95701f;
        font-size:14px
    }

    #bookingSummaryMobile .mobile-detail strong{
        display:block;
        color:#3b2a1f;
        font-size:17px;
        line-height:1.45;
        overflow-wrap:anywhere
    }

    #bookingSummaryMobile .mobile-summary-close{
        width:100%;
        margin-top:8px
    }

    /* Hide floating message/chat launcher only
       while service booking modal is open on phones. */

    body.service-booking-open .cw-fab,
    body.service-booking-open .cw-widget,
    body.service-booking-open #cwFab,
    body.service-booking-open #cwToggle,
    body.service-booking-open #chatWidget,
    body.service-booking-open #cw{
        display:none!important
    }
}

.wz[hidden]{
    display:none!important
}

.gcash-box img.gcash-qr{
    width:180px;
    max-width:100%;
    border-radius:12px
}


/* ===== PRE-SUBMIT BOOKING SUMMARY / CONFIRMATION ===== */

#bookingConfirmOverlay{
    position:fixed;
    inset:0;
    z-index:2147483200;
    display:none;
    align-items:center;
    justify-content:center;
    padding:20px;
    background:rgba(59,42,31,.38);
    backdrop-filter:blur(8px);
    -webkit-backdrop-filter:blur(8px);
    box-sizing:border-box
}

#bookingConfirmOverlay.is-open{
    display:flex
}

#bookingConfirmOverlay .booking-confirm-dialog{
    width:min(760px,100%);
    max-height:calc(100dvh - 40px);
    overflow:hidden;
    background:#fffefa;
    border:1px solid #e7cf82;
    border-radius:22px;
    box-shadow:0 24px 70px rgba(59,42,31,.24);
    display:flex;
    flex-direction:column
}

#bookingConfirmOverlay .booking-confirm-head{
    padding:26px 28px 18px;
    border-bottom:1px solid #f0dfa5
}

#bookingConfirmOverlay .booking-confirm-eyebrow{
    color:#95701f;
    font-size:12px;
    font-weight:800;
    letter-spacing:.16em;
    text-transform:uppercase;
    margin-bottom:7px
}

#bookingConfirmOverlay h2{
    margin:0;
    color:#3b2a1f;
    font-size:30px;
    line-height:1.15
}

#bookingConfirmOverlay .booking-confirm-intro{
    margin:9px 0 0;
    color:#5a4030;
    line-height:1.55
}

#bookingConfirmOverlay .booking-confirm-body{
    padding:22px 28px;
    overflow-y:auto
}

#bookingConfirmOverlay .confirm-service-pill{
    display:inline-block;
    margin-bottom:18px;
    padding:8px 13px;
    border:1px solid #dfc56f;
    border-radius:999px;
    background:#faf3d7;
    color:#3b2a1f;
    font-weight:800
}

#bookingConfirmOverlay .confirm-section{
    padding-top:18px;
    margin-top:4px;
    border-top:1px solid #e7cf82
}

#bookingConfirmOverlay .confirm-section-title{
    margin-bottom:14px;
    color:#755719;
    font-size:12px;
    font-weight:800;
    letter-spacing:.13em;
    text-transform:uppercase
}

#bookingConfirmOverlay .confirm-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:16px 28px
}

#bookingConfirmOverlay .confirm-item{
    min-width:0
}

#bookingConfirmOverlay .confirm-item span{
    display:block;
    margin-bottom:4px;
    color:#95701f;
    font-size:13px
}

#bookingConfirmOverlay .confirm-item strong{
    display:block;
    color:#3b2a1f;
    font-size:15px;
    line-height:1.45;
    overflow-wrap:anywhere;
    white-space:pre-wrap
}

#bookingConfirmOverlay .booking-confirm-note{
    margin:20px 0 0;
    padding:13px 14px;
    background:#fff9ed;
    border:1px solid #e7cf82;
    border-radius:12px;
    color:#5a4030;
    font-size:13px;
    line-height:1.55
}

#bookingConfirmOverlay .booking-confirm-actions{
    display:flex;
    justify-content:flex-end;
    gap:10px;
    padding:18px 28px 24px;
    border-top:1px solid #f0dfa5;
    background:#fffefa
}

#bookingConfirmOverlay .booking-confirm-actions .btn{
    min-width:150px
}

@media(max-width:700px){

    #bookingConfirmOverlay{
        padding:12px;
        align-items:center
    }

    #bookingConfirmOverlay .booking-confirm-dialog{
        width:100%;
        max-height:calc(100dvh - 24px);
        border-radius:18px
    }

    #bookingConfirmOverlay .booking-confirm-head{
        padding:21px 18px 15px
    }

    #bookingConfirmOverlay h2{
        font-size:27px
    }

    #bookingConfirmOverlay .booking-confirm-body{
        padding:18px
    }

    #bookingConfirmOverlay .confirm-grid{
        grid-template-columns:1fr;
        gap:14px
    }

    #bookingConfirmOverlay .booking-confirm-actions{
        padding:14px 18px 18px;
        flex-direction:column-reverse
    }

    #bookingConfirmOverlay .booking-confirm-actions .btn{
        width:100%;
        min-height:48px
    }
}


/* ======================================================
   FAIL-SAFE BOOKING CARD + MODAL BEHAVIOR
   Keeps the service cards clickable even if older cached
   CSS does not contain the booking modal state rules.
====================================================== */
.booking-card .card-click-area{
    cursor:pointer;
    position:relative;
    z-index:1;
}

#bookingModal{
    display:none;
}

#bookingModal.is-open{
    display:flex !important;
    position:fixed;
    inset:0;
    z-index:10000;
    align-items:center;
    justify-content:center;
    padding:18px;
}

#bookingModal .booking-modal-backdrop{
    position:absolute;
    inset:0;
    background:rgba(0,0,0,.48);
}

#bookingModal .booking-modal-dialog{
    position:relative;
    z-index:1;
    width:min(980px,100%);
    max-height:92vh;
    overflow:auto;
}

body.service-booking-open{
    overflow:hidden;
}

</style>

<style>
.funeral-date-parts{
    display:grid;
    grid-template-columns:minmax(150px,1.35fr) minmax(90px,.65fr) minmax(110px,.8fr);
    gap:10px;
    width:100%;
}
.funeral-date-parts select{
    width:100%;
    min-width:0;
    min-height:52px;
    padding:0 12px;
    border:1px solid #D8A13D;
    border-radius:12px;
    background:#fff;
    color:#3B2A1F;
    font:inherit;
}
.funeral-date-help{
    display:block;
    margin-top:7px;
    color:#7A6757;
    line-height:1.4;
}
@media(max-width:560px){
    .funeral-date-parts{
        grid-template-columns:1fr 1fr;
    }
    #funeral_death_year{
        grid-column:1 / -1;
    }
}
</style>


<style>
/* ============================================================
   FUNERAL DOB + DATE OF DEATH — CONSISTENT CLEAN LAYOUT
============================================================ */

/* Both date groups use exactly the same three-column layout. */
.funeral-date-parts,
.funeral-dob-parts,
.funeral-death-date-parts{
    display:grid !important;
    grid-template-columns:minmax(0,1.35fr) minmax(0,.72fr) minmax(0,.85fr) !important;
    gap:8px !important;
    width:100% !important;
    align-items:center !important;
}

/* Override the older mobile rule that was making the death fields stack. */
.funeral-date-parts select,
.funeral-dob-parts select,
.funeral-death-date-parts select{
    width:100% !important;
    min-width:0 !important;
    height:54px !important;
    min-height:54px !important;
    margin:0 !important;
    padding:0 12px !important;
    border-radius:12px !important;
    box-sizing:border-box !important;
}

/* Both helper texts line up identically. */
.funeral-date-help{
    display:block !important;
    margin-top:7px !important;
    min-height:18px !important;
    line-height:1.4 !important;
}

/* Keep the two main Date of birth / Date of death fields aligned. */
.funeral-date-pair{
    display:grid !important;
    grid-template-columns:repeat(2,minmax(0,1fr)) !important;
    gap:16px !important;
    align-items:start !important;
    width:100% !important;
}

/* Small screens: stack DOB and death groups, but keep each date itself horizontal. */
@media(max-width:760px){
    .funeral-date-pair{
        grid-template-columns:1fr !important;
    }

    .funeral-date-parts,
    .funeral-dob-parts,
    .funeral-death-date-parts{
        grid-template-columns:minmax(0,1.25fr) minmax(0,.7fr) minmax(0,.8fr) !important;
    }

    /* Undo previous rule that forced Year onto its own line. */
    #funeral_death_year,
    #funeral_dob_year{
        grid-column:auto !important;
    }
}

@media(max-width:430px){
    .funeral-date-parts,
    .funeral-dob-parts,
    .funeral-death-date-parts{
        grid-template-columns:1fr !important;
    }
}
</style>


<style>
/* Live validation feedback + disabled wizard actions */
#wzNext:disabled,
#wzSubmit:disabled,
#bookingConfirmSubmit:disabled{
    background:#d5d0c8 !important;
    border-color:#d5d0c8 !important;
    color:#77716a !important;
    box-shadow:none !important;
    cursor:not-allowed !important;
    opacity:1 !important;
    transform:none !important;
}
#wzNext:not(:disabled),
#wzSubmit:not(:disabled){
    cursor:pointer;
}
.funeral-relationship-warning{
    display:none;
    margin-top:7px;
    padding:9px 11px;
    border:1px solid #d89a32;
    border-radius:10px;
    background:#fff4df;
    color:#7a3f20;
    font-size:.9rem;
    line-height:1.4;
}
.funeral-relationship-warning.is-visible{
    display:block;
}
</style>

<!-- Booking page only: hide floating Parish Assistant / message widget so it never covers form buttons. -->
<style id="booking-hide-floating-chat">
#chatWidget, #cw, #cwFab, #cwToggle,
.cw, .cw-widget, .cw-fab, .cw-toggle,
.chat-widget, .chat-widget-toggle, .floating-chat,
.floating-message, #floatingChat, #floatingMessage {
    display: none !important;
    visibility: hidden !important;
    pointer-events: none !important;
}

#chatWidget,
#cw,
.cw,
.cw-toggle,
.cw-panel,
.chat-widget,
.chat-widget-toggle,
.floating-chat,
.floating-chat-button,
.parish-chat-widget,
.parish-chat-toggle {
    display: none !important;
    visibility: hidden !important;
    pointer-events: none !important;
}

</style>
</head>

<body>

<div class="shell">

<?php include 'includes/sidebar.php'?>

<main class="main">

<?php include 'includes/header.php'?>


<section class="grid three" id="serviceGrid">

<?php
foreach($services as $s):
    $key=
        SERVICE_KEYS[
            strtolower(
                trim(
                    (string)$s['name']
                )
            )
        ]??'';
?>

<article
    class="card service-card booking-card"
    data-service-id="<?=(int)$s['id']?>"
    data-svc="<?=e($key)?>"
    data-service-name="<?=e($s['name'])?>"
>

    <div
        class="card-click-area"
        role="button"
        tabindex="0"
        aria-haspopup="dialog"
    >

        <div class="service-icon">✦</div>

        <h2><?=e($s['name'])?></h2>

        <p class="muted">
            <?=e($s['description'])?>
        </p>

        <small>
            <?=(int)$s['duration_minutes']?> minutes

            <?php if((float)$s['fee']>0):?>
                · ₱<?=number_format((float)$s['fee'],2)?>
            <?php endif?>
        </small>

        <div class="booking-hint">
            Click to book this service
        </div>

    </div>

</article>

<?php endforeach?>

</section>


<?php if($bookingSuccess!==null):?>

<div
    class="booking-success-overlay"
    id="bookingSuccessOverlay"
>

    <section
        class="booking-success-dialog"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="bookingSuccessTitle"
        tabindex="-1"
    >

        <button type="button" id="bookingSuccessClose" class="booking-success-close" aria-label="Close booking summary" title="Close booking summary">&times;</button>

        <div class="booking-success-layout">

            <div class="booking-success-confirmation">

                <div
                    class="booking-success-icon"
                    aria-hidden="true"
                >
                    ✓
                </div>

                <div class="booking-success-eyebrow">
                    Request received
                </div>

                <h2 id="bookingSuccessTitle">
                    <?=e(
                        $bookingSuccessParts[0]
                        ??'Booking submitted successfully.'
                    )?>
                </h2>

                <p>
                    <?=e(
                        $bookingSuccessParts[1]
                        ??'Your booking has been submitted for parish review.'
                    )?>
                </p>

                <div class="booking-success-reference-panel">

                    <small>
                        REFERENCE NUMBER
                    </small>

                    <strong>
                        <?=e($bookingSuccessParts[2]??'')?>
                    </strong>

                </div>

                <?php if($bookingSuccessSummary):?>

                    <button
                        type="button"
                        class="btn booking-summary-mobile-btn"
                        id="viewBookingSummary"
                    >
                        View Booking Summary
                    </button>

                <?php endif?>

                <?php if($bookingSuccessSummary && strtolower(trim((string)($bookingSuccessSummary['service']??'')))==='baptism'): ?>
                    <a class="btn" style="display:inline-block;margin-top:10px;text-decoration:none" target="_blank" rel="noopener" href="baptism-waiver.php?ref=<?=urlencode((string)($bookingSuccessParts[2]??''))?>">Print Baptism Waiver</a>
                <?php endif; ?>

                <button
                    type="button"
                    class="btn"
                    id="bookingSuccessOkay"
                >Go to My Appointments</button>

            </div>


            <?php if($bookingSuccessSummary):?>

            <div class="booking-success-summary">

                <div class="booking-summary-eyebrow">
                    Your submitted details
                </div>

                <h2>Booking Summary</h2>

                <p class="booking-summary-intro">
                    Please review the information submitted
                    with this request.
                </p>

                <div class="booking-summary-service">
                    <?=e(
                        (string)(
                            $bookingSuccessSummary['service']
                            ??'Service'
                        )
                    )?>
                </div>


                <div class="booking-summary-section">

                    <div class="booking-summary-section-title">
                        <?=e(
                            strtoupper(
                                (string)(
                                    $bookingSuccessSummary['service']
                                    ??'Booking'
                                )
                            )
                        )?>
                        DETAILS
                    </div>

                    <div class="booking-summary-grid">

                        <?php
                        foreach(
                            (array)(
                                $bookingSuccessSummary['details']
                                ??[]
                            )
                            as $label=>$value
                        ):
                        ?>

                            <div class="booking-summary-item">

                                <span>
                                    <?=e((string)$label)?>
                                </span>

                                <strong>
                                    <?=e((string)$value)?>
                                </strong>

                            </div>

                        <?php endforeach?>

                    </div>

                </div>


                <div class="booking-summary-section">

                    <div class="booking-summary-section-title">
                        Schedule &amp; Status
                    </div>

                    <div class="booking-summary-grid">

                        <div class="booking-summary-item">

                            <span>Date</span>

                            <strong>
                                <?=!empty($bookingSuccessSummary['date'])
                                    ?e(
                                        date(
                                            'F j, Y',
                                            strtotime(
                                                (string)$bookingSuccessSummary['date']
                                            )
                                        )
                                    )
                                    :''?>
                            </strong>

                        </div>


                        <div class="booking-summary-item">

                            <span>Time</span>

                            <strong>
                                <?=!empty($bookingSuccessSummary['time'])
                                    ?e(
                                        date(
                                            'g:i A',
                                            strtotime(
                                                (string)$bookingSuccessSummary['time']
                                            )
                                        )
                                    )
                                    :''?>
                            </strong>

                        </div>


                        <div class="booking-summary-item">

                            <span>Payment</span>

                            <strong>
                                <?=($bookingSuccessSummary['payment']??'cash')
                                    ==='online'
                                        ?'GCash'
                                        :'Cash / No online payment'?>
                            </strong>

                        </div>


                        <div class="booking-summary-item">

                            <span>Status</span>

                            <strong>
                                <?=e(
                                    (string)(
                                        $bookingSuccessSummary['status']
                                        ??'Pending'
                                    )
                                )?>
                            </strong>

                        </div>


                        <?php
                        if(
                            trim(
                                (string)(
                                    $bookingSuccessSummary['notes']
                                    ??''
                                )
                            )!==''
                        ):
                        ?>

                            <div class="booking-summary-item">

                                <span>
                                    Notes / special details
                                </span>

                                <strong>
                                    <?=nl2br(
                                        e(
                                            (string)$bookingSuccessSummary['notes']
                                        )
                                    )?>
                                </strong>

                            </div>

                        <?php endif?>

                    </div>

                </div>

            </div>

            <?php endif?>

        </div>

    </section>

</div>


<?php if($bookingSuccessSummary):?>

<div
    id="bookingSummaryMobile"
    aria-hidden="true"
>

    <section
        class="mobile-summary-card"
        role="dialog"
        aria-modal="true"
        aria-labelledby="mobileSummaryTitle"
    >

        <button
            type="button"
            class="mobile-summary-back"
            id="bookingSummaryBack"
        >
            ‹ Back
        </button>


        <div class="mobile-summary-eyebrow">
            Your submitted details
        </div>

        <h2 id="mobileSummaryTitle">
            Booking Summary
        </h2>

        <p class="mobile-summary-intro">
            Please review the information submitted
            with this service booking.
        </p>

        <div class="mobile-service-pill">
            <?=e(
                (string)(
                    $bookingSuccessSummary['service']
                    ??'Service'
                )
            )?>
        </div>


        <div class="mobile-reference">

            <small>
                Reference Number
            </small>

            <strong>
                <?=e($bookingSuccessParts[2]??'')?>
            </strong>

        </div>


        <div class="mobile-summary-section">

            <div class="mobile-section-title">
                Booking Details
            </div>


            <div class="mobile-detail">

                <span>Service</span>

                <strong>
                    <?=e(
                        (string)(
                            $bookingSuccessSummary['service']
                            ??''
                        )
                    )?>
                </strong>

            </div>


            <div class="mobile-detail">

                <span>Date</span>

                <strong>
                    <?=!empty($bookingSuccessSummary['date'])
                        ?e(
                            date(
                                'F j, Y',
                                strtotime(
                                    (string)$bookingSuccessSummary['date']
                                )
                            )
                        )
                        :''?>
                </strong>

            </div>


            <div class="mobile-detail">

                <span>Time</span>

                <strong>
                    <?=!empty($bookingSuccessSummary['time'])
                        ?e(
                            date(
                                'g:i A',
                                strtotime(
                                    (string)$bookingSuccessSummary['time']
                                )
                            )
                        )
                        :''?>
                </strong>

            </div>


            <?php
            foreach(
                (array)(
                    $bookingSuccessSummary['details']
                    ??[]
                )
                as $label=>$value
            ):
            ?>

                <div class="mobile-detail">

                    <span>
                        <?=e((string)$label)?>
                    </span>

                    <strong>
                        <?=e((string)$value)?>
                    </strong>

                </div>

            <?php endforeach?>


            <div class="mobile-detail">

                <span>Payment</span>

                <strong>
                    <?=($bookingSuccessSummary['payment']??'cash')
                        ==='online'
                            ?'GCash'
                            :'Cash / No online payment'?>
                </strong>

            </div>


            <div class="mobile-detail">

                <span>Status</span>

                <strong>
                    <?=e(
                        (string)(
                            $bookingSuccessSummary['status']
                            ??'Pending'
                        )
                    )?>
                </strong>

            </div>


            <?php
            if(
                trim(
                    (string)(
                        $bookingSuccessSummary['notes']
                        ??''
                    )
                )!==''
            ):
            ?>

                <div class="mobile-detail">

                    <span>
                        Notes / special details
                    </span>

                    <strong>
                        <?=nl2br(
                            e(
                                (string)$bookingSuccessSummary['notes']
                            )
                        )?>
                    </strong>

                </div>

            <?php endif?>

        </div>


        <button
            type="button"
            class="btn mobile-summary-close"
            id="bookingSummaryDone"
        >
            Back to confirmation
        </button>

    </section>

</div>

<?php endif?>

<?php endif?>


<?php if($errors):?>

<div
    class="booking-error-overlay"
    id="bookingErrorOverlay"
    role="presentation"
>

    <section
        class="booking-error-dialog"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="bookingErrorTitle"
    >

        <div class="booking-error-icon">
            !
        </div>

        <h2 id="bookingErrorTitle">
            Booking could not be submitted
        </h2>

        <p>
            Please review the following before trying again:
        </p>

        <ul>

            <?php
            foreach(
                array_unique($errors)
                as $message
            ):
            ?>

                <li>
                    <?=e($message)?>
                </li>

            <?php endforeach?>

        </ul>

        <button
            type="button"
            class="btn"
            id="bookingErrorOkay"
        >
            Okay, review booking
        </button>

    </section>

</div>

<?php endif?>


<!--
    PRE-SUBMIT BOOKING SUMMARY
    Shown for every service before request is saved.
-->

<div
    id="bookingConfirmOverlay"
    aria-hidden="true"
>

    <section
        class="booking-confirm-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="bookingConfirmTitle"
    >

        <div class="booking-confirm-head">

            <div class="booking-confirm-eyebrow">
                Final review
            </div>

            <h2 id="bookingConfirmTitle">
                Confirm your booking
            </h2>

            <p class="booking-confirm-intro">
                Please review your booking details carefully
                before sending the request to the parish office.
            </p>

        </div>


        <div class="booking-confirm-body">

            <div
                class="confirm-service-pill"
                id="confirmServiceName"
            >
                Service
            </div>


            <div class="confirm-section">

                <div class="confirm-section-title">
                    Booking Summary
                </div>

                <div
                    class="confirm-grid"
                    id="bookingConfirmSummary"
                ></div>

            </div>


            <p class="booking-confirm-note">
                By selecting <b>Confirm Booking</b>,
                you confirm that the information above is correct.
                You can select <b>Back &amp; Edit</b>
                if you need to make changes.
            </p>

        </div>


        <div class="booking-confirm-actions">

            <button
                type="button"
                class="btn light"
                id="bookingConfirmEdit"
            >
                ← Back &amp; Edit
            </button>

            <button
                type="button"
                class="btn"
                id="bookingConfirmSubmit"
            >
                Confirm Booking
            </button>

        </div>

    </section>

</div>


<!-- ======================================================
     BOOKING MODAL
======================================================= -->

<div
    class="booking-modal"
    id="bookingModal"
    aria-hidden="true"
>

    <div
        class="booking-modal-backdrop"
        data-close-modal
    ></div>


    <section
        class="booking-modal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="bookingModalTitle"
    >

        <button
            type="button"
            class="booking-modal-close"
            data-close-modal
            aria-label="Close booking form"
        >
            ×
        </button>


        <div class="eyebrow">
            Appointment request
        </div>

        <h2 id="bookingModalTitle">
            Book a service
        </h2>

        <p class="muted">
            Fields marked * are required. Your name,
            mobile number, email and address are filled in
            from your account; you can edit them if this
            booking is for someone else.
        </p>


        <form
            method="post"
            enctype="multipart/form-data"
            class="form-grid"
            id="bookingForm"
            novalidate
        >

            <?=csrf_field()?>

            <input
                type="hidden"
                name="service_id"
                id="modalServiceId"
                value=""
            >

            <input
                type="hidden"
                name="start_time"
                id="bookingStartTime"
                value=""
            >

            <div
                class="wedding-progress field full"
                id="wzProgress"
                hidden
            ></div>


            <!-- ==========================================
                 BAPTISM
            =========================================== -->

            <section
                class="wz field full"
                id="sec-baptism-info"
                data-svc="baptism"
                hidden
            >

                <div class="step-heading">
                    <h3>
                        Child, parents &amp; godparents
                    </h3>
                </div>


                <div class="wizard-grid">

                    <label class="field full">

                        <span>
                            Child's full name *
                        </span>

                        <input
                            name="child_full_name"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old('child_full_name')?>"
                            placeholder="First Middle Last"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Date of birth *
                        </span>

                        <input
                            type="date"
                            name="child_dob"
                            required
                            max="<?=date('Y-m-d')?>"
                            value="<?=old('child_dob')?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Place of birth *
                        </span>

                        <input
                            name="child_birth_place"
                            required
                            maxlength="255"
                            value="<?=old('child_birth_place')?>"
                            placeholder="Barangay, City / Municipality, Province"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Father's full name *
                        </span>

                        <input
                            name="father_full_name"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old('father_full_name')?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Mother's maiden name *
                        </span>

                        <input
                            name="mother_maiden_name"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old('mother_maiden_name')?>"
                        >

                    </label>


                    <label class="field full">

                        <span>
                            Parents' marriage status *
                        </span>

                        <select
                            name="parents_marriage_status"
                            required
                        >

                            <option value="">
                                Choose status
                            </option>

                            <?php
                            foreach(
                                [
                                    'Married in Catholic Church',
                                    'Civilly Married',
                                    'Unmarried'
                                ]
                                as $x
                            ):
                            ?>

                                <option
                                    <?=($_POST['parents_marriage_status']??'')
                                        ===$x
                                            ?'selected'
                                            :''?>
                                >
                                    <?=e($x)?>
                                </option>

                            <?php endforeach?>

                        </select>

                    </label>


                    <label class="field">

                        <span>
                            Contact number *
                        </span>

                        <input
                            name="baptism_contact_number"
                            required
                            data-phone
                            inputmode="numeric"
                            maxlength="11"
                            pattern="09[0-9]{9}"
                            placeholder="09XXXXXXXXX"
                            value="<?=pre(
                                'baptism_contact_number',
                                $me['phone']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Contact email *
                        </span>

                        <input
                            type="email"
                            name="baptism_contact_email"
                            required
                            value="<?=pre(
                                'baptism_contact_email',
                                $me['email']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Principal male godparent *
                        </span>

                        <input
                            name="principal_male_godparent"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old(
                                'principal_male_godparent'
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Principal female godparent *
                        </span>

                        <input
                            name="principal_female_godparent"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old(
                                'principal_female_godparent'
                            )?>"
                        >

                    </label>

                </div>


                <div class="additional-godparents">

                    <div class="additional-godparents-head">

                        <div>

                            <b>
                                Additional sponsors
                            </b>

                            <small>
                                2 principal sponsors are already
                                included in the baptism fee.
                                Add names here only if you have
                                more than 2 sponsors.
                            </small>

                            <small
                                id="additionalSponsorRateHelp"
                                style="display:block;margin-top:4px"
                            >
                                Each additional sponsor: ₱50
                            </small>

                        </div>


                        <button
                            type="button"
                            class="btn light small"
                            id="addGodparent"
                        >
                            + Add another sponsor
                        </button>

                    </div>


                    <div id="godparentList"></div>

                </div>

            </section>


            <section
                class="wz field full"
                id="sec-baptism-type"
                data-svc="baptism"
                hidden
            >

                <div class="step-heading">
                    <h3>Baptism type</h3>
                </div>


                <div class="payment-options baptism-type-options">

                    <label>

                        <input
                            type="radio"
                            name="baptism_type"
                            value="Common Baptism"
                            <?=($_POST['baptism_type']??'Common Baptism')
                                ==='Common Baptism'
                                    ?'checked'
                                    :''?>
                        >

                        <b>
                            Common Baptism — ₱500
                        </b>

                        <small>
                            Sunday · 11:00 AM after the
                            10:00 AM Mass · 2 principal sponsors
                            included · Additional sponsors ₱50 each
                        </small>

                    </label>


                    <label>

                        <input
                            type="radio"
                            name="baptism_type"
                            value="Solo / Special Baptism"
                            <?=($_POST['baptism_type']??'')
                                ==='Solo / Special Baptism'
                                    ?'checked'
                                    :''?>
                        >

                        <b>
                            Solo / Special Baptism — ₱2,000
                        </b>

                        <small>
                            Monday–Saturday · 8:00 AM to before
                            5:00 PM · 2 principal sponsors included ·
                            Additional sponsors ₱100 each
                        </small>

                    </label>

                </div>


                <div
                    class="notice"
                    id="baptismReminder"
                    style="margin-top:12px"
                ></div>

            </section>


            <section
                class="wz field full"
                id="sec-baptism-req"
                data-svc="baptism"
                hidden
            >

                <div class="step-heading">
                    <h3>Requirements</h3>
                </div>


                <label class="field">

                    <span>
                        PSA Birth Certificate (optional)
                    </span>

                    <input
                        type="file"
                        name="baptism_psa"
                        accept=".pdf,image/png,image/jpeg,image/webp"
                    >

                    <small class="muted">
                        <b>Maximum file size: 5 MB.</b>
                        PDF, JPG, PNG or WEBP.
                        The parish office may request it later
                        if not uploaded now.
                    </small>

                </label>

                <div class="field full" style="margin-top:18px;padding:18px;border:1px solid #d4af37;border-radius:12px;background:#fffdf7">
                    <h3 style="margin:0 0 10px">Pre-Jordan Seminar &amp; Kasabutan / Waiver</h3>
                    <p style="margin:0 0 8px"><strong>7:30 AM</strong> Registration &nbsp; | &nbsp; <strong>8:00–9:30 AM</strong> Seminar Proper</p>
                    <p style="margin:0 0 12px">Ang mga mosunod (mga ginikanan ug mga ginikanan sa bunyag) gipahibalo ug nasayud sa patakaran sa San Vicente Ferrer Parish nga kung ma late ug more than 15 minutes sa Pre-Jordan Seminar, dili na pwede mamahimong ninong o ninang sa gibunyagan.</p>
                    <p style="margin:0 0 12px;font-size:.9em">Giahgat ang mga Mangugos sa pagdala ug ID aron ipakita sa In-charge nga Katekista.</p>
                    <div style="margin:0 0 14px;padding:14px;background:#fff;border:1px solid #e6d9b4;border-radius:9px;line-height:1.55">
                        <p style="margin:0 0 9px"><strong>Waiver:</strong> Ug dili ako nakatambong ug ma late sa Pre-Jordan seminar, dili mahimo si <span id="waiverChildPreview" style="font-weight:700;display:inline-block;min-width:145px;border-bottom:1px solid #777;padding:0 4px;overflow-wrap:anywhere"></span> sa sakramento sa bunyag.</p>
                        <p style="margin:0 0 5px">Contact Number: <strong id="waiverContactPreview"></strong></p>
                        <p style="margin:0 0 5px">Oras sa seminar: (7:30 – 9:30 AM)</p>
                        <p style="margin:0 0 10px">Plastada sa Simbahan: (9:30 AM)</p>
                        <p style="margin:0;text-align:center"><strong>REV. FR. MOENIL P. LAPA</strong><br><small>Parish Priest</small></p>
                    </div>
                    <script>
                    (function () {
                        const childInput = document.querySelector('[name="child_full_name"]');
                        const contactInput = document.querySelector('[name="baptism_contact_number"]');
                        const childPreview = document.getElementById('waiverChildPreview');
                        const contactPreview = document.getElementById('waiverContactPreview');
                        function updateWaiverPreview() {
                            if (childPreview) childPreview.textContent = childInput?.value.trim() || '________________';
                            if (contactPreview) contactPreview.textContent = contactInput?.value.trim() || '________________';
                        }
                        childInput?.addEventListener('input', updateWaiverPreview);
                        contactInput?.addEventListener('input', updateWaiverPreview);
                        childInput?.addEventListener('change', updateWaiverPreview);
                        contactInput?.addEventListener('change', updateWaiverPreview);
                        updateWaiverPreview();
                    })();
                    </script>
                    <label style="display:flex;align-items:flex-start;gap:10px">
                        <input type="checkbox" name="baptism_waiver_accepted" value="1" <?=!empty($_POST['baptism_waiver_accepted'])?'checked':''?> style="width:18px;height:18px;flex:none;margin-top:3px">
                        <span>I have read and understood the Pre-Jordan Seminar rules and waiver agreement. The printable waiver will be available after booking.</span>
                    </label>
                </div>
            </section>


            <!-- ==========================================
                 BLESSING
            =========================================== -->

            <section
                class="wz field full"
                id="sec-blessing"
                data-svc="blessing"
                hidden
            >

                <div class="step-heading">

                    <h3>
                        On-site blessing
                    </h3>

                    <p>
                        A priest visits your house or business.
                        Blessings at church are arranged directly
                        with the parish office.
                    </p>

                </div>


                <div class="wizard-grid">

                    <label class="field full">

                        <span>
                            Type of blessing *
                        </span>

                        <select
                            name="blessing_category"
                            required
                        >

                            <option value="">
                                Choose blessing type
                            </option>

                            <?php
                            foreach(
                                [
                                    'House / Residential',
                                    'Business / Store / Office'
                                ]
                                as $v
                            ):
                            ?>

                                <option
                                    <?=($_POST['blessing_category']??'')
                                        ===$v
                                            ?'selected'
                                            :''?>
                                >
                                    <?=e($v)?>
                                </option>

                            <?php endforeach?>

                        </select>

                    </label>


                    <label class="field">

                        <span>
                            Requestor's full name *
                        </span>

                        <input
                            name="blessing_requestor"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=pre(
                                'blessing_requestor',
                                $me['name']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Mobile number *
                        </span>

                        <input
                            name="blessing_phone"
                            required
                            data-phone
                            inputmode="numeric"
                            maxlength="11"
                            pattern="09[0-9]{9}"
                            placeholder="09XXXXXXXXX"
                            value="<?=pre(
                                'blessing_phone',
                                $me['phone']
                            )?>"
                        >

                    </label>


                    <label class="field full">

                        <span>
                            Email (optional)
                        </span>

                        <input
                            type="email"
                            name="blessing_email"
                            maxlength="190"
                            value="<?=pre(
                                'blessing_email',
                                $me['email']
                            )?>"
                        >

                    </label>


                    <label class="field full">

                        <span>
                            Complete address *
                        </span>

                        <input
                            name="blessing_address"
                            required
                            maxlength="500"
                            value="<?=pre(
                                'blessing_address',
                                $me['address']
                            )?>"
                            placeholder="Purok / Street, Barangay, City / Municipality, Province"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Landmark (optional)
                        </span>

                        <input
                            name="blessing_landmark"
                            maxlength="500"
                            value="<?=old(
                                'blessing_landmark'
                            )?>"
                            placeholder="Near Barangay Hall, yellow gate…"
                        >

                    </label>
                                        <label class="field">

                        <span>
                            Transportation arrangement *
                        </span>

                        <select
                            name="blessing_transport"
                            required
                        >

                            <option value="">
                                Choose…
                            </option>

                            <?php
                            foreach(
                                [
                                    'Family / Requestor will pick up and drop off priest',
                                    'Priest self-drive / commute (allowance provided)'
                                ]
                                as $v
                            ):
                            ?>

                                <option
                                    <?=($_POST['blessing_transport']??'')
                                        ===$v
                                            ?'selected'
                                            :''?>
                                >
                                    <?=e($v)?>
                                </option>

                            <?php endforeach?>

                        </select>

                    </label>

                </div>

            </section>


            <!-- ==========================================
                 MASS INTENTION
            =========================================== -->

            <section
                class="wz field full"
                id="sec-mass"
                data-svc="mass"
                hidden
            >

                <div class="step-heading">
                    <h3>Mass intention</h3>
                </div>


                <div class="wizard-grid">

                    <label class="field full">

                        <span>
                            Type of intention *
                        </span>

                        <select
                            name="mass_type"
                            required
                        >

                            <option value="">
                                Choose intention
                            </option>

                            <?php
                            foreach(
                                [
                                    'Thanksgiving',
                                    'Repose of the Soul',
                                    'Special Intention / Petition',
                                    'Good Health & Healing'
                                ]
                                as $v
                            ):
                            ?>

                                <option
                                    <?=($_POST['mass_type']??'')
                                        ===$v
                                            ?'selected'
                                            :''?>
                                >
                                    <?=e($v)?>
                                </option>

                            <?php endforeach?>

                        </select>

                    </label>


                    <label class="field">

                        <span>
                            Requestor's full name *
                        </span>

                        <input
                            name="mass_requestor"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=pre(
                                'mass_requestor',
                                $me['name']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Mobile number *
                        </span>

                        <input
                            name="mass_phone"
                            required
                            data-phone
                            inputmode="numeric"
                            maxlength="11"
                            pattern="09[0-9]{9}"
                            placeholder="09XXXXXXXXX"
                            value="<?=pre(
                                'mass_phone',
                                $me['phone']
                            )?>"
                        >

                    </label>


                    <label class="field full">

                        <span>
                            Email (optional)
                        </span>

                        <input
                            type="email"
                            name="mass_email"
                            maxlength="190"
                            value="<?=pre(
                                'mass_email',
                                $me['email']
                            )?>"
                            placeholder="Optional"
                        >

                    </label>

                </div>


                <div
                    id="massOfferedNames"
                    class="mass-offered-names"
                >

                    <div class="mass-name-entry">

                        <label class="field">

                            <span>
                                Who is this Mass Intention for? (Optional)
                            </span>

                            <input
                                name="mass_offered_names[]"
                                data-person-name
                                maxlength="245"
                                placeholder="Example: Juan Dela Cruz or Dela Cruz Family"
                            >

                        </label>

                    </div>

                </div>


                <p class="help" style="margin-top:10px">
                    Enter the name of the person or family you would like to include
                    in this Mass intention. You may leave this blank if your intention
                    is general. Add more names only if the Mass intention is for
                    several people or families.
                </p>


                <button
                    type="button"
                    class="btn light mass-add-name"
                    id="massAddName"
                >
                    ＋ Add another person or family
                </button>


                <label
                    class="field full"
                    style="margin-top:16px"
                >

                    <span>
                        Intention message *
                    </span>

                    <textarea
                        name="mass_intention_description"
                        required
                        rows="4"
                        maxlength="1000"
                        placeholder="Write the intention in your own words. Example: A thanksgiving for the success and recovery of my family."
                    ><?=old('mass_intention_description')?></textarea>

                    <small class="muted">
                        You may write your personal Mass intention
                        here in your own words. This is helpful when
                        the intention is not only for a specific
                        person or family.
                    </small>

                </label>

            </section>


            <!-- ==========================================
                 FUNERAL
            =========================================== -->

            <section
                class="wz field full"
                id="sec-funeral-info"
                data-svc="funeral"
                hidden
            >

                <div class="step-heading">
                    <h3>
                        Deceased &amp; next of kin
                    </h3>
                </div>


                <div class="wizard-grid">

                    <label class="field full">

                        <span>
                            Deceased's full name *
                        </span>

                        <input
                            name="funeral_deceased_name"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=old(
                                'funeral_deceased_name'
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Date of birth *
                        </span>

                        <?php
                            /* Shared month list for both Date of Birth and Date of Death. */
                            $months=[
                                '01'=>'January','02'=>'February','03'=>'March',
                                '04'=>'April','05'=>'May','06'=>'June',
                                '07'=>'July','08'=>'August','09'=>'September',
                                '10'=>'October','11'=>'November','12'=>'December'
                            ];

                            $dobOld = old('funeral_deceased_dob');
                            $dobY = $dobM = $dobD = '';
                            if (preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/', $dobOld, $dobm)) {
                                $dobY = $dobm[1];
                                $dobM = $dobm[2];
                                $dobD = $dobm[3];
                            }
                            $dobCurrentYear = (int)date('Y');
                        ?>

                        <div class="funeral-date-parts funeral-dob-parts">
                            <select id="funeral_dob_month" aria-label="Birth month" required>
                                <option value="">Month</option>
                                <?php foreach($months as $mv=>$ml): ?>
                                    <option value="<?=$mv?>" <?=$dobM===$mv?'selected':''?>>
                                        <?=$ml?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <select id="funeral_dob_day" aria-label="Birth day" required>
                                <option value="">Day</option>
                                <?php for($i=1;$i<=31;$i++):
                                    $dv=str_pad((string)$i,2,'0',STR_PAD_LEFT); ?>
                                    <option value="<?=$dv?>" <?=$dobD===$dv?'selected':''?>>
                                        <?=$i?>
                                    </option>
                                <?php endfor; ?>
                            </select>

                            <select id="funeral_dob_year" aria-label="Birth year" required>
                                <option value="">Year</option>
                                <?php for($y=$dobCurrentYear;$y>=1900;$y--): ?>
                                    <option value="<?=$y?>" <?=$dobY===(string)$y?'selected':''?>>
                                        <?=$y?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <input
                            type="hidden"
                            name="funeral_deceased_dob"
                            id="funeral_deceased_dob"
                            value="<?=e($dobOld)?>"
                        >

                        <small class="funeral-date-help">
                            Select the deceased's actual date of birth.
                        </small>

                    </label>


                    <label class="field">

                        <span>
                            Date of death *
                        </span>

                        <?php
                            $deathOld = old('funeral_death_date');
                            $deathY = $deathM = $deathD = '';
                            if (preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/', $deathOld, $dm)) {
                                $deathY = $dm[1];
                                $deathM = $dm[2];
                                $deathD = $dm[3];
                            }
                            $currentYear = (int)date('Y');
                        ?>

                        <div class="funeral-date-parts funeral-death-date-parts">
                            <select id="funeral_death_month" aria-label="Month" required>
                                <option value="">Month</option>
                                <?php foreach($months as $mv=>$ml): ?>
                                    <option value="<?=$mv?>" <?=$deathM===$mv?'selected':''?>>
                                        <?=$ml?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <select id="funeral_death_day" aria-label="Day" required>
                                <option value="">Day</option>
                                <?php for($i=1;$i<=31;$i++):
                                    $dv=str_pad((string)$i,2,'0',STR_PAD_LEFT); ?>
                                    <option value="<?=$dv?>" <?=$deathD===$dv?'selected':''?>>
                                        <?=$i?>
                                    </option>
                                <?php endfor; ?>
                            </select>

                            <select id="funeral_death_year" aria-label="Year" required>
                                <option value="">Year</option>
                                <?php for($y=$currentYear;$y>=1900;$y--): ?>
                                    <option value="<?=$y?>" <?=$deathY===(string)$y?'selected':''?>>
                                        <?=$y?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <input
                            type="hidden"
                            name="funeral_death_date"
                            id="funeral_death_date"
                            value="<?=e($deathOld)?>"
                        >

                        <small class="funeral-date-help">
                            Select the actual date of death. Future dates are not allowed.
                        </small>

                    </label>


                    <label class="field full">

                        <span>
                            Home address *
                        </span>

                        <input
                            name="funeral_address"
                            required
                            maxlength="500"
                            value="<?=old(
                                'funeral_address'
                            )?>"
                            placeholder="Purok / Street, Barangay, City / Municipality, Province"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Next of kin's full name *
                        </span>

                        <input
                            name="funeral_kin_name"
                            data-person-name
                            required
                            maxlength="245"
                            value="<?=pre(
                                'funeral_kin_name',
                                $me['name']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Relationship to deceased *
                        </span>

                        <input
                            name="funeral_kin_relationship"
                            required
                            maxlength="100"
                            value="<?=old(
                                'funeral_kin_relationship'
                            )?>"
                            placeholder="e.g. Spouse, Child, Sibling"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Mobile number *
                        </span>

                        <input
                            name="funeral_kin_phone"
                            required
                            data-phone
                            inputmode="numeric"
                            maxlength="11"
                            pattern="09[0-9]{9}"
                            placeholder="09XXXXXXXXX"
                            value="<?=pre(
                                'funeral_kin_phone',
                                $me['phone']
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Email (optional)
                        </span>

                        <input
                            type="email"
                            name="funeral_kin_email"
                            maxlength="190"
                            value="<?=pre(
                                'funeral_kin_email',
                                $me['email']
                            )?>"
                            placeholder="Optional"
                        >

                    </label>

                </div>

            </section>


            <section
                class="wz field full"
                id="sec-funeral-service"
                data-svc="funeral"
                hidden
            >

                <div class="step-heading">

                    <h3>
                        Service details
                    </h3>

                    <p>
                        Sunday: 12:00 NN, 1:00 PM or 2:00 PM.
                        Monday–Saturday: Special Funeral,
                        8:00 AM to 3:00 PM, subject to
                        Mass/event availability.
                    </p>

                </div>


                <div class="wizard-grid">

                    <label class="field full">

                        <span>
                            Service type *
                        </span>

                        <select
                            name="funeral_service_type"
                            required
                        >

                            <option value="">
                                Choose…
                            </option>

                            <?php
                            foreach(
                                [
                                    'Funeral Mass with Casket',
                                    'Funeral Mass / Blessing with Urn'
                                ]
                                as $v
                            ):
                            ?>

                                <option
                                    <?=($_POST['funeral_service_type']??'')
                                        ===$v
                                            ?'selected'
                                            :''?>
                                >
                                    <?=e($v)?>
                                </option>

                            <?php endforeach?>

                        </select>

                    </label>


                    <label class="field">

                        <span>
                            Current location / funeral home *
                        </span>

                        <input
                            name="funeral_current_location"
                            required
                            maxlength="500"
                            value="<?=old(
                                'funeral_current_location'
                            )?>"
                        >

                    </label>


                    <label class="field">

                        <span>
                            Final resting place *
                        </span>

                        <input
                            name="funeral_resting_place"
                            required
                            maxlength="245"
                            value="<?=old(
                                'funeral_resting_place'
                            )?>"
                        >

                    </label>


                    

                </div>

            </section>


            <section
                class="wz field full"
                id="sec-funeral-docs"
                data-svc="funeral"
                hidden
            >

                <div class="step-heading">
                    <h3>Documents</h3>
                </div>


                <div class="wizard-grid">

                    <label class="field">

                        <span>
                            Death certificate * (JPG, PNG or PDF)
                        </span>

                        <input
                            type="file"
                            name="funeral_death_certificate"
                            required
                            accept=".jpg,.jpeg,.png,.pdf"
                        >

                        <small class="muted">
                            <b>Maximum file size: 5 MB.</b>
                            JPG, PNG or PDF only.
                        </small>

                    </label>


                    <label class="field">

                        <span>
                            Parish transfer clearance
                        </span>

                        <input
                            type="file"
                            name="funeral_transfer"
                            id="funeralTransfer"
                            accept=".jpg,.jpeg,.png,.pdf"
                        >

                        <small class="muted">
                            <b>Maximum file size: 5 MB.</b>
                            JPG, PNG or PDF only.
                        </small>

                    </label>


                    <label class="field full">

                        <input
                            type="checkbox"
                            name="funeral_transfer_required"
                            id="funeralTransferBox"
                            value="1"
                        >

                        The deceased lived outside this parish
                        (clearance required)

                    </label>

                </div>

            </section>


            <!-- ==========================================
                 SHARED: SCHEDULE
            =========================================== -->

            <section
                class="wz field full"
                id="sec-schedule"
                hidden
            >

                <div class="step-heading">
                    <h3>Choose a schedule</h3>
                </div>


                <label class="field">

                    <span>
                        Date *
                    </span>

                    <input
                        type="date"
                        id="bookingDate"
                        name="appointment_date"
                        min="<?=date('Y-m-d')?>"
                        required
                        value="<?=old(
                            'appointment_date'
                        )?>"
                    >

                </label>


                <div class="field full">

                    <span>
                        Available time *
                    </span>

                    <div
                        class="slot-help"
                        id="slotHelp"
                    >
                        Select a date to see available times.
                    </div>

                    <div
                        class="time-slots"
                        id="timeSlots"
                        aria-live="polite"
                    ></div>

                    <div class="slot-legend">

                        <span>
                            <i class="slot-dot available"></i>
                            Available
                        </span>

                        <span>
                            <i class="slot-dot booked"></i>
                            Booked / unavailable
                        </span>

                    </div>

                </div>

            </section>


            <!-- ==========================================
                 SHARED: PAYMENT
            =========================================== -->

            <section
                class="wz field full"
                id="sec-payment"
                hidden
            >

                <div class="step-heading">
                    <h3>
                        Payment &amp; notes
                    </h3>
                </div>


                <!-- MASS OFFERING -->

                <div
                    class="field full"
                    id="massOfferingField"
                    hidden
                >

                    <label class="field full">

                        <span>
                            Mass offering in PHP (optional)
                        </span>

                        <input
                            name="mass_offering"
                            id="massOffering"
                            type="number"
                            min="0"
                            max="1000000"
                            step="0.01"
                            value="<?=e(
                                (string)(
                                    $_POST['mass_offering']
                                    ??''
                                )
                            )?>"
                            placeholder="Enter an amount only if you wish to offer"
                        >

                    </label>

                    <small class="muted">
                        A Mass offering is optional.
                        If you wish to give an offering,
                        enter the amount above and upload
                        the GCash receipt below.
                    </small>

                </div>


                <!-- BAPTISM PAYMENT SUMMARY -->

                <div
                    class="field full"
                    id="baptismPaymentField"
                    hidden
                >

                    <div class="notice">

                        <b id="baptismPaymentTitle">
                            Common Baptism Payment
                        </b>


                        <div
                            style="
                                margin-top:10px;
                                display:grid;
                                gap:7px
                            "
                        >

                            <div
                                style="
                                    display:flex;
                                    justify-content:space-between;
                                    gap:16px
                                "
                            >

                                <span>
                                    Base baptism fee
                                </span>

                                <strong id="baptismPaymentBaseText">
                                    ₱500.00
                                </strong>

                            </div>


                            <div
                                style="
                                    display:flex;
                                    justify-content:space-between;
                                    gap:16px
                                "
                            >

                                <span id="baptismPaymentExtraLabel">
                                    Additional sponsors:
                                    0 × ₱50.00
                                </span>

                                <strong id="baptismPaymentExtraText">
                                    ₱0.00
                                </strong>

                            </div>


                            <div
                                style="
                                    display:flex;
                                    justify-content:space-between;
                                    gap:16px;
                                    padding-top:9px;
                                    border-top:1px solid #E7CF82
                                "
                            >

                                <span>
                                    <b>
                                        Total amount to be paid
                                    </b>
                                </span>

                                <strong
                                    id="baptismPaymentTotalText"
                                    style="font-size:19px"
                                >
                                    ₱500.00
                                </strong>

                            </div>

                        </div>


                        <small
                            class="muted"
                            id="baptismPaymentNote"
                            style="
                                display:block;
                                margin-top:9px
                            "
                        >
                            The Common Baptism fee includes
                            2 principal sponsors. Only sponsors
                            added beyond the included 2 are
                            charged at ₱50 each.
                        </small>

                    </div>

                </div>


                <!-- FUNERAL PAYMENT -->

                <div
                    class="field full"
                    id="funeralPaymentField"
                    hidden
                >

                    <label class="field">

                        <span>
                            Funeral stipend in PHP *
                            (minimum ₱2,000)
                        </span>

                        <input
                            name="funeral_offering"
                            id="funeralOffering"
                            type="number"
                            min="2000"
                            step="0.01"
                            required
                            value="<?=e(
                                (string)(
                                    $_POST['funeral_offering']
                                    ??'2000'
                                )
                            )?>"
                        >

                        <small class="muted">
                            The funeral stipend must be
                            at least ₱2,000.
                        </small>

                    </label>

                </div>


                <!-- BLESSING PAYMENT -->

                <div
                    class="field full"
                    id="blessingPaymentField"
                    hidden
                >

                    <label class="field full">

                        <span>
                            Blessing payment in PHP *
                        </span>

                        <input
                            name="blessing_offering"
                            id="blessingOffering"
                            type="number"
                            min="1000"
                            max="1000000"
                            step="0.01"
                            value="<?=e(
                                (string)(
                                    $_POST['blessing_offering']
                                    ??'1000'
                                )
                            )?>"
                            placeholder="Minimum ₱1,000"
                        >

                    </label>

                    <small class="muted">
                        The minimum payment for a house
                        or business blessing is ₱1,000.
                        You may enter a higher amount
                        if applicable.
                    </small>

                </div>


                <!-- PAYMENT OPTION -->

                <div
                    class="field full payment-choice"
                    id="paymentChoice"
                >

                    <span>
                        Payment option
                    </span>


                    <div class="payment-options">

                        <label id="cashOption">

                            <input
                                type="radio"
                                name="payment_method"
                                value="cash"
                                <?=($_POST['payment_method']??'cash')
                                    ==='cash'
                                        ?'checked'
                                        :''?>
                            >

                            <b>Cash</b>

                            <small>
                                Pay at the parish office.
                            </small>

                        </label>


                        <label
                            id="onlineOption"
                            class="<?=$onlineEnabled
                                ?''
                                :'is-disabled'?>"
                        >

                            <input
                                type="radio"
                                name="payment_method"
                                value="online"
                                <?=($_POST['payment_method']??'')
                                    ==='online'
                                        ?'checked'
                                        :''?>
                                <?=$onlineEnabled
                                    ?''
                                    :'disabled'?>
                            >

                            <b>
                                Online payment (GCash)
                            </b>

                            <small>
                                <?=$onlineEnabled
                                    ?'Pay now and upload your receipt.'
                                    :'Temporarily unavailable.'?>
                            </small>

                        </label>

                    </div>

                </div>


                <?php if($onlineEnabled):?>

                <div
                    class="field full gcash-panel"
                    id="gcashPanel"
                    hidden
                >

                    <div class="gcash-box">

                        <img
                            class="gcash-qr"
                            src="../<?=e(
                                $paymentSettings[
                                    'gcash_qr_path'
                                ]
                            )?>"
                            alt="GCash payment QR"
                        >


                        <div>

                            <h3>
                                <?=e(
                                    $paymentSettings[
                                        'gcash_account_name'
                                    ]
                                )?>
                            </h3>


                            <div class="gcash-number-row">

                                <p class="gcash-number">
                                    <?=e(
                                        $paymentSettings[
                                            'gcash_number'
                                        ]
                                    )?>
                                </p>

                                <button
                                    type="button"
                                    class="copy-number-btn"
                                    id="copyGcash"
                                    data-number="<?=e(
                                        $paymentSettings[
                                            'gcash_number'
                                        ]
                                    )?>"
                                >
                                    Copy
                                </button>

                            </div>


                            <p class="muted">
                                Scan the QR or send payment
                                to this number, then upload
                                a clear screenshot of the
                                successful transaction.
                            </p>

                        </div>

                    </div>


                    <label class="field">

                        <span>
                            Payment receipt *
                        </span>

                        <input
                            type="file"
                            name="payment_receipt"
                            id="paymentReceipt"
                            accept="image/png,image/jpeg,image/webp"
                        >

                        <small class="muted">
                            <b>
                                Maximum file size: 5 MB.
                            </b>
                            JPG, PNG or WEBP only.
                            If your image is larger,
                            compress or resize it before uploading.
                        </small>

                    </label>

                </div>

                <?php endif?>


                <label class="field full">

                    <span>
                        Notes / special details (optional)
                    </span>

                    <textarea
                        name="notes"
                        rows="3"
                        maxlength="2000"
                        placeholder="Anything the parish office should know."
                    ><?=old('notes')?></textarea>

                </label>

            </section>


            <!-- ==========================================
                 WIZARD ACTIONS
            =========================================== -->

            <div
                class="field full wedding-wizard-actions"
                id="wzActions"
            >

                <button
                    class="btn light"
                    type="button"
                    data-close-modal
                >
                    Cancel
                </button>

                <button
                    class="btn light"
                    type="button"
                    id="wzBack"
                >
                    ← Back
                </button>

                <button
                    class="btn"
                    type="button"
                    id="wzNext"
                >
                    Next →
                </button>

                <button
                    class="btn"
                    type="button"
                    id="wzSubmit"
                >
                    Submit booking
                </button>

            </div>

        </form>

    </section>

</div>


</main>
</div>


<script src="../assets/js/script.js"></script>

<script>

(()=>{

    const $=s=>document.querySelector(s);
    const $$=s=>[...document.querySelectorAll(s)];

    const MAX_FILE=5*1024*1024;

    const TODAY='<?=date('Y-m-d')?>';

    const MIN_DATE={
        baptism:'<?=date(
            'Y-m-d',
            strtotime('+7 days')
        )?>',

        blessing:'<?=date(
            'Y-m-d',
            strtotime('+2 days')
        )?>'
    };


    /*
     * One wizard for every service:
     *
     * [
     *   step label,
     *   [section ids shown together]
     * ]
     */

    const STEPS={

        baptism:[
            [
                'Child & family',
                [
                    'sec-baptism-info'
                ]
            ],

            [
                'Type & schedule',
                [
                    'sec-baptism-type',
                    'sec-schedule'
                ]
            ],

            [
                'Requirements & payment',
                [
                    'sec-baptism-req',
                    'sec-payment'
                ]
            ]
        ],


        blessing:[
            [
                'Blessing details',
                [
                    'sec-blessing'
                ]
            ],

            [
                'Schedule',
                [
                    'sec-schedule'
                ]
            ],

            [
                'Payment',
                [
                    'sec-payment'
                ]
            ]
        ],


        mass:[
            [
                'Intention',
                [
                    'sec-mass'
                ]
            ],

            [
                'Schedule',
                [
                    'sec-schedule'
                ]
            ],

            [
                'Payment',
                [
                    'sec-payment'
                ]
            ]
        ],


        funeral:[
            [
                'Deceased & kin',
                [
                    'sec-funeral-info'
                ]
            ],

            [
                'Service & schedule',
                [
                    'sec-funeral-service',
                    'sec-schedule'
                ]
            ],

            [
                'Documents & payment',
                [
                    'sec-funeral-docs',
                    'sec-payment'
                ]
            ]
        ]

    };


    const modal=$('#bookingModal');

    const dialog=
        modal.querySelector(
            '.booking-modal-dialog'
        );

    const form=$('#bookingForm');


    const svcId=
        $('#modalServiceId');

    const title=
        $('#bookingModalTitle');

    const progress=
        $('#wzProgress');


    const back=
        $('#wzBack');

    const next=
        $('#wzNext');

    const submit=
        $('#wzSubmit');


    const confirmOverlay=
        $('#bookingConfirmOverlay');

    const confirmSummary=
        $('#bookingConfirmSummary');

    const confirmServiceName=
        $('#confirmServiceName');

    const confirmEdit=
        $('#bookingConfirmEdit');

    const confirmSubmit=
        $('#bookingConfirmSubmit');


    let selectedServiceName='';
    let confirmedSubmit=false;


    const dateInput=
        $('#bookingDate');

    const startInput=
        $('#bookingStartTime');

    const slotsBox=
        $('#timeSlots');

    const slotHelp=
        $('#slotHelp');


    const secs=
        $$('.wz');

    const gcash=
        $('#gcashPanel');

    const receipt=
        $('#paymentReceipt');

    const paymentChoice=
        $('#paymentChoice');

    /* Mass Intention payment elements */
    const massOfferingField=
        $('#massOfferingField');

    const massOffering=
        $('#massOffering');

    const baptismPaymentField=
        $('#baptismPaymentField');

    const funeralPaymentField=
        $('#funeralPaymentField');
            const blessingPaymentField=
        $('#blessingPaymentField');

    const blessingOffering=
        $('#blessingOffering');


    let svc='';
    let step=0;
    let lastTrigger=null;
    let ctrl=null;


    const list=()=>STEPS[svc]||[];


    /* ==========================================
       WIZARD
    ========================================== */

    function showStep(n){

        step=n;

        const ids=
            list()[n][1];

        secs.forEach(
            s=>s.hidden=!ids.includes(s.id)
        );


        progress.hidden=false;

        progress.style.setProperty(
            'display',
            'flex',
            'important'
        );


        progress.innerHTML=
            list()
                .map(
                    (s,i)=>
                        (i?'<i></i>':'')
                        +`
                        <button
                            type="button"
                            class="wedding-step-dot${i===n?' is-active':''}"
                            data-go="${i}"
                        >
                            <b>${i+1}</b>
                            <span>${s[0]}</span>
                        </button>
                        `
                )
                .join('');


        const last=
            n===list().length-1;


        back.style.display=
            n?'':'none';

        next.style.display=
            last?'none':'';

        submit.style.display=
            last?'':'none';


        dialog.scrollTo({
            top:0,
            behavior:'smooth'
        });
    }


    function valid(){

        const ids=
            list()[step][1];


        for(const id of ids){

            for(
                const f of
                $('#'+id)
                    .querySelectorAll(
                        'input,select,textarea'
                    )
            ){

                if(
                    !f.disabled
                    && f.type!=='hidden'
                    && !f.reportValidity()
                ){
                    return false;
                }
            }
        }


        if(
            ids.includes('sec-schedule')
            && !startInput.value
        ){

            slotHelp.textContent=
                'Choose one of the available times to continue.';

            return false;
        }


        return true;
    }


    next.addEventListener(
        'click',
        ()=>{
            if(valid()){
                showStep(step+1);
            }
        }
    );


    back.addEventListener(
        'click',
        ()=>showStep(step-1)
    );


    progress.addEventListener(
        'click',
        e=>{

            const b=
                e.target.closest('[data-go]');

            if(!b){
                return;
            }

            const n=
                +b.dataset.go;


            if(
                n<step
                || (
                    n>step
                    && valid()
                )
            ){
                showStep(n);
            }
        }
    );


    /* ==========================================
       PRE-SUBMIT BOOKING SUMMARY
    ========================================== */

    function cleanLabel(text){

        return (text||'')
            .replace(
                /\s*\*\s*$/,
                ''
            )
            .replace(
                /\s*\(optional\)\s*$/i,
                ''
            )
            .trim();
    }


    function displayValue(field){

        if(field.type==='radio'){

            const checked=
                form.querySelector(
                    `input[type="radio"][name="${CSS.escape(field.name)}"]:checked`
                );

            return checked
                ?checked.value
                :'';
        }


        if(field.type==='checkbox'){

            return field.checked
                ?'Yes'
                :'No';
        }


        if(field.type==='file'){

            if(
                !field.files
                || !field.files.length
            ){
                return 'Not uploaded';
            }


            return [...field.files]
                .map(f=>f.name)
                .join(', ');
        }


        if(field.tagName==='SELECT'){

            return field
                .selectedOptions[0]
                ?.textContent
                .trim()
                ||'';
        }


        return (field.value||'').trim();
    }


    function addConfirmItem(
        label,
        value
    ){

        if(
            !label
            || value===''
        ){
            return;
        }


        const item=
            document.createElement('div');

        item.className=
            'confirm-item';


        const l=
            document.createElement('span');

        l.textContent=
            label;


        const v=
            document.createElement('strong');

        v.textContent=
            value;


        item.append(
            l,
            v
        );

        confirmSummary.appendChild(
            item
        );
    }


    function buildBookingSummary(){

        confirmSummary.innerHTML='';

        confirmServiceName.textContent=
            selectedServiceName
            ||'Service';


        /*
         * Schedule is always shown first.
         */

        addConfirmItem(
            'Service',
            selectedServiceName
            ||'Service'
        );


        if(dateInput.value){

            const d=
                new Date(
                    dateInput.value
                    +'T00:00:00'
                );


            addConfirmItem(
                'Date',
                d.toLocaleDateString(
                    'en-PH',
                    {
                        month:'long',
                        day:'numeric',
                        year:'numeric'
                    }
                )
            );
        }


        if(startInput.value){

            const [h,m]=
                startInput.value
                    .split(':')
                    .map(Number);

            const ap=
                h>=12
                    ?'PM'
                    :'AM';

            const hh=
                (h%12)||12;


            addConfirmItem(
                'Time',
                `${hh}:${String(m||0).padStart(2,'0')} ${ap}`
            );
        }


        /*
         * Collect enabled fields belonging
         * to the selected service.
         */

        const seen=
            new Set([
                'service_id',
                'appointment_date',
                'start_time',
                'csrf_token'
            ]);


        form
            .querySelectorAll(
                'input,select,textarea'
            )
            .forEach(
                field=>{

                    if(
                        field.disabled
                        || !field.name
                        || seen.has(field.name)
                        || field.type==='hidden'
                        || field.type==='submit'
                        || field.type==='button'
                    ){
                        return;
                    }


                    if(
                        field.type==='radio'
                        && !field.checked
                    ){
                        return;
                    }


                    let label='';


                    const holder=
                        field.closest('label');

                    const span=
                        holder?.querySelector(
                            ':scope > span'
                        );


                    if(span){

                        label=
                            cleanLabel(
                                span.textContent
                            );
                    }


                    if(!label){

                        if(
                            field.name
                            ==='payment_method'
                        ){

                            label=
                                'Payment method';

                        }else if(
                            field.name
                            ==='mass_offered_names[]'
                        ){

                            label=
                                'Person / Family';

                        }else if(
                            field.name
                            ==='additional_godparents[]'
                        ){

                            label=
                                'Additional sponsor';

                        }else{

                            label=
                                cleanLabel(
                                    field.name
                                        .replace(
                                            /\[\]$/,
                                            ''
                                        )
                                        .replaceAll(
                                            '_',
                                            ' '
                                        )
                                );
                        }
                    }


                    let value=
                        displayValue(field);


                    if(!value){
                        return;
                    }


                    if(
                        field.name
                        ==='payment_method'
                    ){

                        value=
                            value==='online'
                                ?'GCash / Online payment'
                                :'Cash / On-site payment';
                    }


                    addConfirmItem(
                        label,
                        value
                    );
                }
            );


        /*
         * Baptism exact total.
         */

        if(svc==='baptism'){

            const type=
                form.querySelector(
                    'input[name="baptism_type"]:checked'
                )?.value
                ||'';


            const extra=
                [
                    ...form.querySelectorAll(
                        'input[name="additional_godparents[]"][data-person-name]'
                    )
                ]
                .filter(
                    i=>
                        !i.disabled
                        && i.value.trim()
                )
                .length;


            const base=
                type==='Solo / Special Baptism'
                    ?2000
                    :500;


            const rate=
                type==='Solo / Special Baptism'
                    ?100
                    :50;


            addConfirmItem(
                'Total baptism amount',
                `₱${
                    (
                        base
                        +(extra*rate)
                    )
                    .toLocaleString(
                        'en-PH',
                        {
                            minimumFractionDigits:2,
                            maximumFractionDigits:2
                        }
                    )
                }`
            );
        }
    }


    function openBookingConfirmation(){

        buildBookingSummary();

        confirmOverlay
            .classList
            .add('is-open');

        confirmOverlay
            .setAttribute(
                'aria-hidden',
                'false'
            );

        document.body
            .classList
            .add('modal-open');


        confirmOverlay
            .querySelector(
                '.booking-confirm-body'
            )
            ?.scrollTo(
                0,
                0
            );


        confirmEdit.focus();
    }


    function closeBookingConfirmation(){

        confirmOverlay
            .classList
            .remove('is-open');

        confirmOverlay
            .setAttribute(
                'aria-hidden',
                'true'
            );


        /*
         * Booking form is still open.
         */

        document.body
            .classList
            .add('modal-open');
    }


    confirmEdit.addEventListener(
        'click',
        closeBookingConfirmation
    );


    confirmOverlay.addEventListener(
        'click',
        e=>{

            if(
                e.target
                ===confirmOverlay
            ){
                closeBookingConfirmation();
            }
        }
    );


    confirmSubmit.addEventListener(
        'click',
        ()=>{

            confirmedSubmit=true;

            confirmSubmit.disabled=true;

            confirmSubmit.textContent=
                'Submitting…';


            // The original form uses several overlapping submit listeners.
            // They already ran before the confirmation was opened. Re-running
            // requestSubmit() can block the request on hidden required fields.
            // Recheck the visible final step and let PHP validate all data.
            if (!valid()) {
                confirmedSubmit=false;
                confirmSubmit.disabled=false;
                confirmSubmit.textContent='Confirm booking';
                closeBookingConfirmation();
                return;
            }

            closeBookingConfirmation();
            HTMLFormElement.prototype.submit.call(form);
        }
    );


    // The wizard Submit button explicitly opens the review modal.
    // It must not rely on a native form submit event, because other
    // service-specific submit listeners can intercept that event.
    submit.addEventListener('click', function(event) {
        event.preventDefault();
        if (step !== list().length - 1 || !valid()) return;
        const oversized = $$('#bookingForm input[type="file"]').some(
            input => !input.disabled && [...input.files].some(file => file.size > MAX_FILE)
        );
        if (oversized) {
            alert('Each uploaded file must be 5 MB or smaller.');
            return;
        }
        openBookingConfirmation();
    });

    form.addEventListener(
        'submit',
        e=>{

            const oversized=
                $$('#bookingForm input[type="file"]')
                    .some(
                        i=>
                            !i.disabled
                            &&
                            [...i.files]
                                .some(
                                    f=>
                                        f.size
                                        >MAX_FILE
                                )
                    );


            if(
                step!==list().length-1
                || !valid()
                || oversized
            ){

                e.preventDefault();


                if(oversized){

                    alert(
                        'Each uploaded file must be 5 MB or smaller. '
                        +'Please compress, resize, or choose a smaller file.'
                    );
                }


                return;
            }


            if(!confirmedSubmit){

                e.preventDefault();

                openBookingConfirmation();
            }
        }
    );


    /* ==========================================
       OPEN / CLOSE BOOKING MODAL
    ========================================== */

    function configure(card){

        svc=
            card.dataset.svc;


        svcId.value=
            card.dataset.serviceId;
        const sharedBookingDate = document.getElementById('bookingDate');
        if (sharedBookingDate) {
            sharedBookingDate.disabled = false;
            sharedBookingDate.setCustomValidity('');
            sharedBookingDate.removeAttribute('max');
        }



        title.textContent=
            'Book '
            +card.dataset.serviceName;


        selectedServiceName=
            card.dataset.serviceName
            ||'Service';


        /*
         * Only the chosen service's fields
         * are validated and submitted.
         */

        secs.forEach(
            s=>{

                const on=
                    !s.dataset.svc
                    || s.dataset.svc===svc;


                s.querySelectorAll(
                    'input,select,textarea'
                )
                .forEach(
                    f=>
                        f.disabled=!on
                );
            }
        );


        dateInput.min=
            MIN_DATE[svc]
            ||TODAY;

        // The booking date field is shared across services. Refresh the
        // funeral-only date limits after setting the selected service.
        document.dispatchEvent(new Event('smartparish:service-configured'));


        if(
            dateInput.value
            && dateInput.value
                <dateInput.min
        ){
            dateInput.value='';
        }


        const mass=
            svc==='mass';

        const blessing=
            svc==='blessing';

        const baptism=
            svc==='baptism';

        const funeral=
            svc==='funeral';


        const online=
            $(
                'input[name="payment_method"][value="online"]'
            );

        const cash=
            $(
                'input[name="payment_method"][value="cash"]'
            );


        /*
         * Mass has optional offering instead
         * of a required payment choice.
         */

        if(paymentChoice){

            paymentChoice.hidden=
                mass;
        }


        if(massOfferingField){

            massOfferingField.hidden=
                !mass;
        }


        if(baptismPaymentField){

            baptismPaymentField.hidden=
                !baptism;
        }


        if(funeralPaymentField){

            funeralPaymentField.hidden=
                !funeral;


            const funeralOffering=
                funeralPaymentField
                    .querySelector(
                        '[name="funeral_offering"]'
                    );


            if(funeralOffering){

                funeralOffering.required=
                    funeral;
            }
        }


        if(blessingPaymentField){

            blessingPaymentField.hidden=
                !blessing;


            if(blessingOffering){

                blessingOffering.disabled=
                    !blessing;

                blessingOffering.required=
                    blessing;

                blessingOffering.min=
                    '1000';


                if(
                    blessing
                    && (
                        !blessingOffering.value
                        || Number(
                            blessingOffering.value
                        )<1000
                    )
                ){
                    blessingOffering.value=
                        '1000';
                }
            }
        }


        $('#cashOption').hidden=
            false;


        if(mass){

            if(cash){
                cash.checked=true;
            }

        }else if(
            !$(
                'input[name="payment_method"]:checked'
            )
        ){

            cash.checked=true;
        }


        $('#funeralTransfer').required=
            $('#funeralTransferBox').checked;


        /*
         * Show the first wizard step BEFORE optional service helpers.
         * This prevents a secondary payment/calculation helper from
         * hiding the entire booking form.
         */
        showStep(0);


        try{
            syncPay();
        }catch(error){
            console.error('Payment setup error:', error);
        }


        if(baptism){
            try{
                syncBaptismType();
            }catch(error){
                console.error('Baptism setup error:', error);
            }
        }


        if(dateInput.value){
            try{
                loadSlots();
            }catch(error){
                console.error('Availability setup error:', error);
            }
        }
    }


    function openModal(card){

        lastTrigger=
            card.querySelector(
                '.card-click-area'
            );


        /*
         * Open the modal FIRST.
         * If a service-specific setup line ever throws an error,
         * the card itself will still respond instead of appearing dead.
         */
        modal
            .classList
            .add('is-open');

        modal
            .setAttribute(
                'aria-hidden',
                'false'
            );

        document.body
            .classList
            .add(
                'modal-open',
                'service-booking-open'
            );


        try{

            configure(card);

        }catch(error){

            console.error(
                'Booking modal setup error:',
                error
            );

            /*
             * Keep the modal open and show a useful message in the
             * progress area instead of silently failing.
             */
            if(progress){

                progress.hidden=false;

                const message=
                    error && error.message
                        ? error.message
                        : 'Unknown setup error';

                progress.innerHTML=
                    '<div class="notice">'
                    +'<b>Booking form setup error:</b><br>'
                    +String(message)
                        .replace(/&/g,'&amp;')
                        .replace(/</g,'&lt;')
                        .replace(/>/g,'&gt;')
                    +'</div>';
            }
        }
    }


    function closeModal(){

        modal
            .classList
            .remove('is-open');

        modal
            .setAttribute(
                'aria-hidden',
                'true'
            );


        document.body
            .classList
            .remove(
                'modal-open',
                'service-booking-open'
            );


        lastTrigger?.focus();
    }


    /*
     * IMPORTANT:
     * This keeps the service cards clickable.
     */

    /*
     * Delegated service-card handling.
     * This is more reliable than attaching one listener to every card
     * and also works if the card list is re-rendered.
     */
    document.addEventListener(
        'click',
        e=>{

            const trigger=
                e.target.closest(
                    '.booking-card[data-service-id] .card-click-area'
                );

            if(!trigger){
                return;
            }

            const card=
                trigger.closest(
                    '.booking-card[data-service-id]'
                );

            if(card){
                openModal(card);
            }
        }
    );


    document.addEventListener(
        'keydown',
        e=>{

            if(
                e.key!=='Enter'
                && e.key!==' '
            ){
                return;
            }

            const trigger=
                e.target.closest(
                    '.booking-card[data-service-id] .card-click-area'
                );

            if(!trigger){
                return;
            }

            const card=
                trigger.closest(
                    '.booking-card[data-service-id]'
                );

            if(card){

                e.preventDefault();

                openModal(card);
            }
        }
    );


    modal
        .querySelectorAll(
            '[data-close-modal]'
        )
        .forEach(
            el=>
                el.addEventListener(
                    'click',
                    closeModal
                )
        );


    document.addEventListener(
        'keydown',
        e=>{

            if(
                e.key==='Escape'
                && modal
                    .classList
                    .contains('is-open')
            ){
                closeModal();
            }
        }
    );


    /* ==========================================
       SCHEDULE / AVAILABILITY
    ========================================== */

    async function loadSlots(){

        slotsBox.innerHTML='';

        startInput.value='';


        if(
            !svc
            || !dateInput.value
        ){

            slotHelp.textContent=
                'Select a date to see available times.';

            return;
        }


        const type=
            document.querySelector(
                'input[name="baptism_type"]:checked'
            )?.value
            ||'';


        const day=
            new Date(
                dateInput.value
                +'T00:00:00'
            )
            .getDay();


        if(
            svc==='baptism'
            && type==='Common Baptism'
            && day!==0
        ){

            slotHelp.textContent=
                'Common Baptism is every Sunday at 11:00 AM, '
                +'after the 10:00 AM Mass.';

            return;
        }


        if(
            svc==='baptism'
            && type==='Solo / Special Baptism'
            && day===0
        ){

            slotHelp.textContent=
                'Solo / Special Baptism can only be booked '
                +'Monday through Saturday.';

            return;
        }


        slotHelp.textContent=
            'Checking schedule…';


        ctrl?.abort();

        ctrl=
            new AbortController();


        const qs=
            new URLSearchParams({

                service_id:
                    svcId.value,

                date:
                    dateInput.value,

                resource_id:
                    '',

                ceremony_type:
                    '',

                baptism_type:
                    svc==='baptism'
                        ?type
                        :'',

                funeral_tier:
                    svc==='funeral'
                        ?'Regular'
                        :'',

                blessing_location:
                    svc==='blessing'
                        ?'On-Site'
                        :''
            });


        try{

            const r=
                await fetch(
                    'booking-availability.php?'
                    +qs,
                    {
                        signal:
                            ctrl.signal,

                        headers:{
                            Accept:
                                'application/json'
                        }
                    }
                );


            const data=
                await r.json();


            if(
                !r.ok
                || !data.ok
            ){

                throw new Error(
                    data.message
                    ||'Unable to check availability.'
                );
            }


            let slots=
                data.slots
                ||[];


            if(
                svc==='baptism'
                && type==='Common Baptism'
            ){

                slots=
                    slots.filter(
                        s=>
                            String(
                                s.value
                            )
                            .slice(
                                0,
                                5
                            )
                            ==='11:00'
                    );
            }


            if(
                svc==='baptism'
                && type==='Solo / Special Baptism'
            ){

                slots=
                    slots.filter(
                        s=>{

                            const t=
                                String(
                                    s.value
                                )
                                .slice(
                                    0,
                                    5
                                );


                            return (
                                t>='08:00'
                                && t<'17:00'
                            );
                        }
                    );
            }


            /*
             * Do not offer 5:00 PM or later
             * for ordinary services.
             *
             * Mass Intention follows the actual
             * parish Mass schedule.
             */

            if(svc!=='mass'){

                slots=
                    slots.filter(
                        s=>
                            String(
                                s.value
                            )
                            .slice(
                                0,
                                5
                            )
                            <'17:00'
                    );
            }


            const n=
                slots.filter(
                    s=>s.available
                )
                .length;


            slotHelp.textContent=
                n
                    ?(
                        svc==='mass'
                            ?`${n} Holy Mass schedule${n===1?'':'s'} available.`
                            :`${n} available start time${n===1?'':'s'}.`
                    )
                    :(
                        slots.length===1
                            ?'Unavailable: '
                                +slots[0].reason
                            :'No available times for this date. Please choose another date.'
                    );


            slots.forEach(
                s=>{

                    const b=
                        document.createElement(
                            'button'
                        );


                    b.type=
                        'button';

                    b.className=
                        'time-slot '
                        +(
                            s.available
                                ?'is-available'
                                :'is-booked'
                        );

                    b.textContent=
                        s.label;

                    b.disabled=
                        !s.available;

                    b.title=
                        s.reason;


                    if(s.available){

                        b.addEventListener(
                            'click',
                            ()=>{

                                $$(
                                    '.time-slot.is-selected'
                                )
                                .forEach(
                                    x=>
                                        x.classList
                                            .remove(
                                                'is-selected'
                                            )
                                );


                                b.classList
                                    .add(
                                        'is-selected'
                                    );


                                startInput.value=
                                    s.value;
                            }
                        );
                    }


                    slotsBox.appendChild(
                        b
                    );
                }
            );


        }catch(err){

            if(
                err.name
                !=='AbortError'
            ){

                slotHelp.textContent=
                    err.message
                    ||'Could not load availability.';
            }
        }
    }


    dateInput.addEventListener(
        'change',
        loadSlots
    );


    /* ==========================================
       BAPTISM
    ========================================== */

    function syncBaptismType(){

        const t=
            document.querySelector(
                'input[name="baptism_type"]:checked'
            )?.value
            ||'Common Baptism';


        $('#baptismReminder').innerHTML=
            t==='Solo / Special Baptism'

                ?'<b>Solo / Special Baptism — ₱2,000</b>'
                    +'<br>'
                    +'Monday to Saturday, 8:00 AM to before 5:00 PM. '
                    +'A 5:00 PM start time is not allowed. '
                    +'Includes 2 principal sponsors. '
                    +'Additional sponsors are ₱100 each. '
                    +'A parent/guardian must attend the 7:00 AM '
                    +'registration and 9:00 AM Catechism.'

                :'<b>Common Baptism — ₱500</b>'
                    +'<br>'
                    +'Held every Sunday at 11:00 AM, '
                    +'after the 10:00 AM Mass. '
                    +'Includes 2 principal sponsors. '
                    +'Additional sponsors are ₱50 each. '
                    +'Parents/guardians must first attend '
                    +'the 9:00 AM Catechism.';


        gpFee();


        if(
            svc==='baptism'
            && dateInput.value
        ){
            loadSlots();
        }
    }


    $$(
        'input[name="baptism_type"]'
    )
    .forEach(
        r=>
            r.addEventListener(
                'change',
                syncBaptismType
            )
    );


    const gpList=
        $('#godparentList');


    gpList.addEventListener(
        'input',
        e=>{

            if(
                e.target.matches(
                    'input[name="additional_godparents[]"][data-person-name]'
                )
            ){
                gpFee();
            }
        }
    );

    /*
     * Recalculate again on change as a fallback for autofill,
     * paste, mobile keyboards and programmatic value changes.
     */
    gpList.addEventListener(
        'change',
        e=>{

            if(
                e.target.matches(
                    'input[name="additional_godparents[]"][data-person-name]'
                )
            ){
                gpFee();
            }
        }
    );


    $('#addGodparent')
        .addEventListener(
            'click',
            ()=>{

                const row=
                    document.createElement(
                        'div'
                    );


                row.className=
                    'godparent-row';


                /*
                 * data-person-name is intentionally
                 * included so dynamically-added
                 * sponsor names get the same
                 * character protection.
                 */

                row.innerHTML=
                    '<input '
                    +'name="additional_godparents[]" '
                    +'data-person-name '
                    +'maxlength="245" '
                    +'placeholder="Additional sponsor full name">'
                    +'<button '
                    +'type="button" '
                    +'class="btn light small">'
                    +'Remove'
                    +'</button>';


                row
                    .querySelector('button')
                    .addEventListener(
                        'click',
                        ()=>{

                            row.remove();

                            gpFee();
                        }
                    );


                gpList.appendChild(
                    row
                );


                gpFee();
            }
        );


    function gpFee(){

        const type=
            document.querySelector(
                'input[name="baptism_type"]:checked'
            )?.value
            ||'Common Baptism';


        const special=
            type==='Solo / Special Baptism';


        const base=
            special
                ?2000
                :500;


        const perSponsor=
            special
                ?100
                :50;


        const additionalCount=
            [
                ...gpList.querySelectorAll(
                    'input[name="additional_godparents[]"][data-person-name]'
                )
            ]
            .filter(
                input=>
                    input.value.trim()!==''
            )
            .length;


        const extra=
            additionalCount
            *perSponsor;


        const total=
            base
            +extra;


        const money=
            n=>
                '₱'
                +Number(n)
                    .toLocaleString(
                        undefined,
                        {
                            minimumFractionDigits:2,
                            maximumFractionDigits:2
                        }
                    );


        const rateHelp=
            $('#additionalSponsorRateHelp');


        if(rateHelp){

            rateHelp.textContent=
                'Each additional sponsor: '
                +money(
                    perSponsor
                )
                .replace(
                    '.00',
                    ''
                );
        }


        const paymentTitle=
            $('#baptismPaymentTitle');


        if(paymentTitle){

            paymentTitle.textContent=
                special
                    ?'Special Baptism Payment'
                    :'Common Baptism Payment';
        }


        $('#baptismPaymentBaseText')
            .textContent=
                money(base);


        $('#baptismPaymentExtraLabel')
            .textContent=
                'Additional sponsors: '
                +additionalCount
                +' × '
                +money(perSponsor);


        $('#baptismPaymentExtraText')
            .textContent=
                money(extra);


        $('#baptismPaymentTotalText')
            .textContent=
                money(total);


        $('#baptismPaymentNote')
            .textContent=
                special

                    ?'The Special Baptism fee includes '
                        +'2 principal sponsors. Only sponsors '
                        +'added beyond the included 2 are '
                        +'charged at ₱100 each.'

                    :'The Common Baptism fee includes '
                        +'2 principal sponsors. Only sponsors '
                        +'added beyond the included 2 are '
                        +'charged at ₱50 each.';
    }


    /* ==========================================
       MASS INTENTION NAMES
    ========================================== */

    const names=
        $('#massOfferedNames');


    function relabelNames(){

        [...names.children]
            .forEach(
                (e,i)=>{

                    e.querySelector(
                        'span'
                    )
                    .textContent=
                        i===0
                            ?'Name of Person or Family'
                            :`Name of Person or Family ${i+1}`;
                }
            );


        $('#massAddName').disabled=
            names.children.length>=30;
    }


    $('#massAddName')
        .addEventListener(
            'click',
            ()=>{

                const e=
                    document.createElement(
                        'div'
                    );


                e.className=
                    'mass-name-entry';


                /*
                 * data-person-name is intentionally
                 * included here so dynamically-added
                 * Mass names are protected too.
                 */

                e.innerHTML=
                    '<label class="field">'
                    +'<span></span>'
                    +'<input '
                    +'name="mass_offered_names[]" '
                    +'data-person-name '
                    +'maxlength="245" '
                    +'placeholder="Example: Juan Dela Cruz or Dela Cruz Family">'
                    +'</label>'
                    +'<button '
                    +'type="button" '
                    +'class="btn light small mass-remove-name">'
                    +'Remove'
                    +'</button>';


                names.appendChild(e);


                relabelNames();


                e.querySelector(
                    'input'
                )
                .focus();
            }
        );


    names.addEventListener(
        'click',
        e=>{

            if(
                e.target.closest(
                    '.mass-remove-name'
                )
            ){

                e.target
                    .closest(
                        '.mass-name-entry'
                    )
                    .remove();


                relabelNames();
            }
        }
    );


    /* ==========================================
       FUNERAL
    ========================================== */

    $('#funeralTransferBox')
        .addEventListener(
            'change',
            e=>{

                $('#funeralTransfer').required=
                    e.target.checked
                    && svc==='funeral';
            }
        );


    /* ==========================================
       PAYMENT
    ========================================== */

    function syncPay(){

        const isMass=
            svc==='mass';


        const hasMassOffering=
            isMass
            && massOffering
            && Number(
                massOffering.value
            )>0;


        const online=
            isMass
                ?hasMassOffering
                :document.querySelector(
                    'input[name="payment_method"]:checked'
                )?.value==='online';


        if(gcash){

            gcash.hidden=
                !online;
        }


        if(receipt){

            receipt.required=
                !!online;


            if(!online){

                receipt.value='';
            }
        }
    }


    $$(
        'input[name="payment_method"]'
    )
    .forEach(
        r=>
            r.addEventListener(
                'change',
                syncPay
            )
    );


    massOffering
        ?.addEventListener(
            'input',
            syncPay
        );


    $('#copyGcash')
        ?.addEventListener(
            'click',
            async e=>{

                const b=
                    e.currentTarget;

                const old=
                    b.textContent;


                try{

                    await navigator
                        .clipboard
                        .writeText(
                            b.dataset.number
                        );

                }catch(_){}


                b.textContent=
                    'Copied!';


                setTimeout(
                    ()=>
                        b.textContent=old,
                    1500
                );
            }
        );


    /* ==========================================
       5 MB MAXIMUM PER FILE
    ========================================== */

    const fileInputs=
        ()=>
            $$(
                '#bookingForm input[type="file"]'
            );


    form.addEventListener(
        'change',
        e=>{

            if(
                e.target.type
                !=='file'
            ){
                return;
            }


            const files=
                [...e.target.files];


            const tooLarge=
                files.find(
                    f=>
                        f.size
                        >MAX_FILE
                );


            if(tooLarge){

                alert(
                    '“'
                    +tooLarge.name
                    +'” is larger than 5 MB. '
                    +'Please compress, resize, or choose '
                    +'a smaller file before uploading.'
                );


                e.target.value='';
            }
        }
    );


    /* ==========================================
       PHONE INPUTS
    ========================================== */

    $$('[data-phone]')
        .forEach(
            i=>
                i.addEventListener(
                    'input',
                    ()=>{

                        i.value=
                            i.value
                                .replace(
                                    /\D/g,
                                    ''
                                )
                                .slice(
                                    0,
                                    11
                                );
                    }
                )
        );


    /* ==========================================
       SUCCESS / ERROR POPUPS
    ========================================== */

    const successOverlay=
        $('#bookingSuccessOverlay');


    const mobileSummary=
        $('#bookingSummaryMobile');


    const openMobileSummary=
        ()=>{

            if(!mobileSummary){
                return;
            }


            mobileSummary
                .classList
                .add(
                    'is-open'
                );


            mobileSummary
                .setAttribute(
                    'aria-hidden',
                    'false'
                );


            document.body
                .classList
                .add(
                    'modal-open'
                );


            mobileSummary.scrollTo(
                0,
                0
            );
        };


    const closeMobileSummary=
        ()=>{

            if(!mobileSummary){
                return;
            }


            mobileSummary
                .classList
                .remove(
                    'is-open'
                );


            mobileSummary
                .setAttribute(
                    'aria-hidden',
                    'true'
                );
        };


    $('#viewBookingSummary')
        ?.addEventListener(
            'click',
            openMobileSummary
        );


    $('#bookingSummaryBack')
        ?.addEventListener(
            'click',
            closeMobileSummary
        );


    $('#bookingSummaryDone')
        ?.addEventListener(
            'click',
            closeMobileSummary
        );


    $('#bookingSuccessClose')
        ?.addEventListener('click', ()=>{
            closeMobileSummary();
            successOverlay?.remove();
            document.body.classList.remove('modal-open');
        });

    $('#bookingSuccessOkay')
        ?.addEventListener(
            'click',
            ()=>{

                closeMobileSummary();

                successOverlay?.remove();

                document.body
                    .classList
                    .remove(
                        'modal-open'
                    );
            }
        );


    $('#bookingErrorOkay')
        ?.addEventListener(
            'click',
            ()=>
                $('#bookingErrorOverlay')
                    .remove()
        );


    <?php if($reopenServiceId):?>

    const failed=
        document.querySelector(
            '.booking-card[data-service-id="<?=$reopenServiceId?>"]'
        );


    if(failed){

        openModal(failed);
    }

    <?php endif?>


})();

</script>


<!-- ==========================================
     BOOKING INPUT PROTECTION
=========================================== -->
<script>
(function () {

    /*
     * PERSON NAMES
     * Letters (including ñ/é/etc.) and spaces only.
     */
    const PERSON_NAME_SELECTOR = '[data-person-name]';

    /*
     * Normal one-line text fields.
     *
     * We allow:
     * - Unicode letters
     * - numbers
     * - spaces
     * - comma, period, hyphen, slash, #, parentheses
     *
     * We block characters such as:
     * ; : @ ! $ % ^ & * = + < > { } [ ] \ | ` ~ quotes, etc.
     *
     * Email, phone, number, date, time, file and hidden fields
     * are NOT handled here because they have their own validation.
     */
    const SAFE_TEXT_SELECTOR =
        'input:not([type]), input[type="text"], input[type="search"]';

    function cleanPersonName(value) {
        return String(value || '')
            .replace(/[^\p{L}\s]/gu, '')
            .replace(/\s{2,}/g, ' ');
    }

    function cleanSafeText(value) {
        return String(value || '')
            .replace(/[^\p{L}\p{N}\s,.\-\/#()]/gu, '')
            .replace(/\s{2,}/g, ' ');
    }

    function isPersonName(input) {
        return !!input && input.matches(PERSON_NAME_SELECTOR);
    }

    function isProtectedPlainText(input) {
        if (!input || !input.matches(SAFE_TEXT_SELECTOR)) {
            return false;
        }

        /*
         * Person-name fields use the stricter rule above.
         */
        if (isPersonName(input)) {
            return false;
        }

        /*
         * These fields intentionally need their own characters/rules.
         */
        const excludedNames = new Set([
            'mass_email',
            'baptism_contact_email',
            'blessing_email',
            'funeral_kin_email',
            'mass_phone',
            'baptism_contact_number',
            'blessing_phone',
            'funeral_kin_phone'
        ]);

        return !excludedNames.has(input.name || '');
    }

    function replaceInputValue(input, cleaner) {
        const original = input.value;
        const start = input.selectionStart ?? original.length;
        const beforeCaret = original.slice(0, start);

        const cleaned = cleaner(original);
        const cleanedBeforeCaret = cleaner(beforeCaret);

        if (original !== cleaned) {
            input.value = cleaned;

            if (input.setSelectionRange) {
                const next = cleanedBeforeCaret.length;
                input.setSelectionRange(next, next);
            }
        }
    }

    function validatePersonName(input) {
        if (!isPersonName(input)) return;

        replaceInputValue(input, cleanPersonName);

        input.setCustomValidity(
            input.value.trim() !== '' &&
            !/^[\p{L}\s]+$/u.test(input.value)
                ? 'Please use letters and spaces only.'
                : ''
        );
    }

    function validatePlainText(input) {
        if (!isProtectedPlainText(input)) return;

        replaceInputValue(input, cleanSafeText);

        input.setCustomValidity(
            input.value.trim() !== '' &&
            !/^[\p{L}\p{N}\s,.\-\/#()]+$/u.test(input.value)
                ? 'Please remove unsupported special characters.'
                : ''
        );
    }

    /*
     * Block invalid characters BEFORE they appear.
     */
    document.addEventListener('keydown', function (event) {
        const input = event.target;

        if (!(input instanceof HTMLInputElement)) return;

        if (
            event.ctrlKey ||
            event.metaKey ||
            event.altKey ||
            event.key.length !== 1
        ) {
            return;
        }

        if (isPersonName(input)) {
            if (!/^[\p{L}\s]$/u.test(event.key)) {
                event.preventDefault();
            }
            return;
        }

        if (isProtectedPlainText(input)) {
            if (!/^[\p{L}\p{N}\s,.\-\/#()]$/u.test(event.key)) {
                event.preventDefault();
            }
        }
    });

    /*
     * Covers mobile keyboards, autofill, drag/drop,
     * speech input and other input methods.
     */
    document.addEventListener('input', function (event) {
        const input = event.target;

        if (!(input instanceof HTMLInputElement)) return;

        if (isPersonName(input)) {
            validatePersonName(input);
        } else if (isProtectedPlainText(input)) {
            validatePlainText(input);
        }

        /*
         * Baptism additional-sponsor amounts are live.
         * Recalculate immediately after the name sanitizer runs.
         */
        if (
            input.matches(
                'input[name="additional_godparents[]"][data-person-name]'
            )
            && typeof gpFee === 'function'
        ) {
            gpFee();
        }
    });

    /*
     * Sanitize pasted content too.
     */
    document.addEventListener('paste', function (event) {
        const input = event.target;

        if (!(input instanceof HTMLInputElement)) return;

        let cleaner = null;

        if (isPersonName(input)) {
            cleaner = cleanPersonName;
        } else if (isProtectedPlainText(input)) {
            cleaner = cleanSafeText;
        }

        if (!cleaner) return;

        const pasted =
            (event.clipboardData || window.clipboardData)
                .getData('text');

        const cleaned = cleaner(pasted);

        event.preventDefault();

        const start = input.selectionStart ?? input.value.length;
        const end = input.selectionEnd ?? start;

        input.value =
            input.value.slice(0, start) +
            cleaned +
            input.value.slice(end);

        const next = start + cleaned.length;

        if (input.setSelectionRange) {
            input.setSelectionRange(next, next);
        }

        if (isPersonName(input)) {
            validatePersonName(input);
        } else {
            validatePlainText(input);
        }

        input.dispatchEvent(
            new Event('change', { bubbles: true })
        );
    });

    /*
     * Clean values already prefilled by the user's account
     * or restored after a validation error.
     */
    document.querySelectorAll(PERSON_NAME_SELECTOR)
        .forEach(validatePersonName);

    document.querySelectorAll(SAFE_TEXT_SELECTOR)
        .forEach(function (input) {
            if (isProtectedPlainText(input)) {
                validatePlainText(input);
            }
        });

})();
</script>


<script>
(function () {
    const successModal =
        document.getElementById('bookingSuccessModal') ||
        document.getElementById('successModal') ||
        document.querySelector('[data-booking-success]');

    if (!successModal) return;

    const action =
        successModal.querySelector(
            '[data-close-success], ' +
            '[data-close-booking-success], ' +
            '[data-go-appointments]'
        );

    if (!action) return;

    action.textContent = 'Go to My Appointments';

    action.addEventListener(
        'click',
        function (event) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.location.href =
                'my-appointments.php?view=services';
        },
        true
    );
})();
</script>



<script>
/*
 * Booking success action for ALL service types:
 * Baptism, Blessing, Mass Intention and Funeral.
 *
 * The success/reference-number/Booking Summary screen remains visible first.
 * The parishioner is redirected only after clicking the action button.
 */
document.addEventListener('DOMContentLoaded', function () {
    const successModal =
        document.getElementById('bookingSuccessModal') ||
        document.getElementById('successModal') ||
        document.querySelector('.booking-success-modal') ||
        document.querySelector('[data-booking-success]');

    if (!successModal) {
        return;
    }

    const buttons =
        Array.from(
            successModal.querySelectorAll(
                'button, a'
            )
        );

    const actionButton =
        buttons.find(function (button) {
            return button.textContent.trim() === 'Okay' ||
                   button.textContent.trim() === 'Go to My Appointments';
        });

    if (!actionButton) {
        return;
    }

    actionButton.textContent =
        'Go to My Appointments';

    actionButton.addEventListener(
        'click',
        function (event) {
            event.preventDefault();
            event.stopImmediatePropagation();

            window.location.href =
                'my-appointments.php?view=services';
        },
        true
    );
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const successOverlay = document.getElementById('bookingSuccessOverlay');
    const successButton = document.getElementById('bookingSuccessOkay');

    if (!successOverlay || !successButton) {
        return;
    }

    successButton.textContent = 'Go to My Appointments';

    successButton.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopImmediatePropagation();
        window.location.href = 'my-appointments.php?view=services';
    }, true);
});
</script>











<script>
document.addEventListener('DOMContentLoaded', function () {
    const month = document.getElementById('funeral_death_month');
    const day = document.getElementById('funeral_death_day');
    const year = document.getElementById('funeral_death_year');
    const death = document.getElementById('funeral_death_date');

    const dobMonth = document.getElementById('funeral_dob_month');
    const dobDay = document.getElementById('funeral_dob_day');
    const dobYear = document.getElementById('funeral_dob_year');
    const dob = document.getElementById('funeral_deceased_dob');
    const service = document.querySelector('[name="funeral_service_type"]');
    const booking = document.querySelector('[name="appointment_date"]');

    if (!month || !day || !year || !death) return;

    const now = new Date();
    const today =
        now.getFullYear() + '-' +
        String(now.getMonth()+1).padStart(2,'0') + '-' +
        String(now.getDate()).padStart(2,'0');

    function localISO(d){
        return d.getFullYear() + '-' +
            String(d.getMonth()+1).padStart(2,'0') + '-' +
            String(d.getDate()).padStart(2,'0');
    }

    function syncDob(showMessage){
        if (!dobMonth || !dobDay || !dobYear || !dob) return true;

        [dobMonth,dobDay,dobYear].forEach(el=>el.setCustomValidity(''));

        if (!dobMonth.value || !dobDay.value || !dobYear.value) {
            dob.value='';
            return false;
        }

        const candidate =
            dobYear.value + '-' + dobMonth.value + '-' + dobDay.value;

        const dt = new Date(
            Number(dobYear.value),
            Number(dobMonth.value)-1,
            Number(dobDay.value)
        );

        if (
            dt.getFullYear() !== Number(dobYear.value) ||
            dt.getMonth() !== Number(dobMonth.value)-1 ||
            dt.getDate() !== Number(dobDay.value)
        ) {
            dobDay.setCustomValidity('Please select a valid calendar date.');
            if(showMessage) dobDay.reportValidity();
            dob.value='';
            return false;
        }

        if(candidate > today){
            dobYear.setCustomValidity('Date of birth cannot be in the future.');
            if(showMessage) dobYear.reportValidity();
            dob.value='';
            return false;
        }

        dob.value=candidate;
        return true;
    }

    function syncDeathDate(showMessage){
        [month,day,year].forEach(el=>el.setCustomValidity(''));

        if (!month.value || !day.value || !year.value) {
            death.value = '';
            return false;
        }

        const candidate = year.value + '-' + month.value + '-' + day.value;
        const dt = new Date(Number(year.value), Number(month.value)-1, Number(day.value));

        // Reject impossible dates such as February 31.
        if (
            dt.getFullYear() !== Number(year.value) ||
            dt.getMonth() !== Number(month.value)-1 ||
            dt.getDate() !== Number(day.value)
        ) {
            day.setCustomValidity('Please select a valid calendar date.');
            if(showMessage) day.reportValidity();
            death.value='';
            return false;
        }

        if(candidate > today){
            year.setCustomValidity('Date of death cannot be in the future.');
            if(showMessage) year.reportValidity();
            death.value='';
            return false;
        }

        if(dob && dob.value && candidate < dob.value){
            year.setCustomValidity('Date of death cannot be earlier than the date of birth.');
            if(showMessage) year.reportValidity();
            death.value='';
            return false;
        }

        death.value=candidate;
        return true;
    }

    function syncBookingLimits(){
        if (!booking || !service) return;
        const funeralCard = document.querySelector('[data-svc="funeral"]');
        const selectedId = document.getElementById('modalServiceId')?.value;
        if (!funeralCard || selectedId !== funeralCard.dataset.serviceId) return;

        const validDeath = syncDeathDate(false);
        booking.disabled = false;
        booking.setCustomValidity('');
        booking.min = today;
        booking.removeAttribute('max');

        if (!validDeath || !service.value) return;

        // Casket and Urn have no maximum date. Keep dates on/after
        // both today and the date of death, with slot checks unchanged.
        const earliest = death.value > today ? death.value : today;
        booking.min = earliest;
        booking.removeAttribute('max');
        const help = document.getElementById('slotHelp');
        if (help) help.textContent =
            'Choose an available date on or after the date of death. Funeral times depend on the parish schedule and existing bookings.';
        if (booking.value && booking.value < earliest) {
            booking.value = '';
            booking.dispatchEvent(new Event('change',{bubbles:true}));
        }
    }

    [month,day,year].forEach(function(el){
        el.addEventListener('change',function(){
            syncDeathDate(true);
            setTimeout(syncBookingLimits, 0);
        });
    });

    [dobMonth,dobDay,dobYear].forEach(function(el){
        if(!el) return;
        el.addEventListener('change',function(){
            syncDob(true);
            syncDeathDate(true);
            syncBookingLimits();
        });
    });

    if(service) service.addEventListener('change', function () {
        // Switching Casket and Urn must retain the same 7-day
        // maximum.
        syncBookingLimits();
        requestAnimationFrame(syncBookingLimits);
    });

    // The death-date dropdowns are rebuilt by another script. Their hidden
    // input updates AFTER some dropdown change handlers have already run.
    // Recalculate the calendar from the final synchronized date instead.
    death.addEventListener('change', function () {
        syncBookingLimits();
    });

    // Re-apply funeral limits each time the booking wizard opens or switches
    // services; otherwise a stale max/min can grey out valid calendar days.
    document.addEventListener('smartparish:service-configured', function () {
        setTimeout(syncBookingLimits, 0);
    });

    const form=death.closest('form');
    if(form){
        form.addEventListener('submit',function(event){
            if (document.getElementById('modalServiceId')?.value !== document.querySelector('[data-svc="funeral"]')?.dataset.serviceId) return;
            const dobOkay=syncDob(true);
            const deathOkay=syncDeathDate(true);

            if(!dobOkay || !deathOkay){
                event.preventDefault();
                event.stopPropagation();
            }
        },true);
    }

    syncDob(false);
    syncDeathDate(false);
    syncBookingLimits();
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function(){
    const dobParts = document.querySelector('.funeral-dob-parts');
    const deathParts = document.querySelector('.funeral-death-date-parts, #funeral_death_month');

    const dobField = dobParts ? dobParts.closest('label, .field, .form-group, .input-group, .control') : null;
    let deathField = null;

    if (deathParts) {
        const deathContainer = deathParts.classList && deathParts.classList.contains('funeral-death-date-parts')
            ? deathParts
            : deathParts.closest('.funeral-date-parts');
        deathField = deathContainer
            ? deathContainer.closest('label, .field, .form-group, .input-group, .control')
            : null;
    }

    if (dobField && deathField && dobField.parentElement === deathField.parentElement) {
        dobField.parentElement.classList.add('funeral-date-pair');
    }
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const relationship = document.querySelector('[name="funeral_kin_relationship"]');
    if (!relationship) return;

    function validateFuneralRelationship(showMessage) {
        relationship.setCustomValidity('');

        const normalized = relationship.value
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();

        if (normalized === 'self') {
            relationship.setCustomValidity(
                'Relationship to deceased cannot be Self. Enter the actual relationship, such as Spouse, Child, Sibling, Parent, or Relative.'
            );

            if (showMessage) {
                relationship.reportValidity();
            }
            return false;
        }

        return true;
    }

    relationship.addEventListener('input', function () {
        // Keep ordinary relationship words only.
        this.value = this.value.replace(/[^\p{L}\p{M}\s'’\-]/gu, '');
        validateFuneralRelationship(false);
    });

    relationship.addEventListener('blur', function () {
        this.value = this.value.replace(/\s+/g, ' ').trim();
        validateFuneralRelationship(true);
    });

    const form = relationship.closest('form');

    if (form) {
        form.addEventListener('submit', function (event) {
            if (relationship.disabled) return;
            if (!validateFuneralRelationship(true)) {
                event.preventDefault();
                event.stopPropagation();
                relationship.focus();
            }
        }, true);
    }
});
</script>


<script>
/* The primary wizard owns Next, Submit and confirmation validation.
   A second live-validation listener previously disabled Submit when
   required controls belonging to other hidden service panels were empty.
   Removing that duplicate gate restores the normal submit flow. */
</script>


<script>
/* Funeral: Date of Death may only be from one month ago through today. */
document.addEventListener('DOMContentLoaded', function () {
    const death = document.querySelector('[name="funeral_death_date"]');
    const month = document.getElementById('funeral_death_month');
    const day = document.getElementById('funeral_death_day');
    const year = document.getElementById('funeral_death_year');

    const pad = n => String(n).padStart(2, '0');
    const iso = d => d.getFullYear() + '-' + pad(d.getMonth()+1) + '-' + pad(d.getDate());

    const today = new Date();
    today.setHours(0,0,0,0);

    const minDate = new Date(today);
    minDate.setMonth(minDate.getMonth() - 1);

    const minISO = iso(minDate);
    const maxISO = iso(today);

    if (death) {
        death.min = minISO;
        death.max = maxISO;
    }

    function validateDeathWindow(showMessage) {
        if (!death || !death.value) return true;

        const invalid = death.value < minISO || death.value > maxISO;
        death.setCustomValidity(
            invalid
                ? 'Date of death must be within one month before the current date.'
                : ''
        );

        if (invalid && showMessage) {
            alert('Date of death must be within one month before the current date.');
        }
        return !invalid;
    }

    [month, day, year].forEach(function (el) {
        if (!el) return;
        el.addEventListener('change', function () {
            setTimeout(function () {
                if (!validateDeathWindow(false) && death) {
                    death.value = '';
                }
            }, 0);
        });
    });

    if (death) {
        death.addEventListener('change', function () {
            validateDeathWindow(true);
        });
    }
});
</script>


<script>
/* ============================================================
   FUNERAL DATE OF DEATH DROPDOWNS — STRICT ONE-MONTH WINDOW
   The visible Month / Day / Year options themselves are limited.
============================================================ */
document.addEventListener('DOMContentLoaded', function () {
    const month = document.getElementById('funeral_death_month');
    const day   = document.getElementById('funeral_death_day');
    const year  = document.getElementById('funeral_death_year');
    const hidden = document.getElementById('funeral_death_date')
        || document.querySelector('[name="funeral_death_date"]');

    if (!month || !day || !year || !hidden) return;

    const now = new Date();
    now.setHours(0,0,0,0);

    const earliest = new Date(now);
    earliest.setMonth(earliest.getMonth() - 1);

    const pad = n => String(n).padStart(2, '0');
    const iso = d =>
        d.getFullYear() + '-' +
        pad(d.getMonth() + 1) + '-' +
        pad(d.getDate());

    const allowed = [];
    const cursor = new Date(earliest);

    while (cursor <= now) {
        allowed.push({
            iso: iso(cursor),
            year: String(cursor.getFullYear()),
            month: pad(cursor.getMonth() + 1),
            day: pad(cursor.getDate())
        });
        cursor.setDate(cursor.getDate() + 1);
    }

    const monthNames = {
        '01':'January','02':'February','03':'March','04':'April',
        '05':'May','06':'June','07':'July','08':'August',
        '09':'September','10':'October','11':'November','12':'December'
    };

    function unique(values) {
        return [...new Set(values)];
    }

    function setOptions(select, placeholder, options, selected) {
        select.innerHTML = '';

        const first = document.createElement('option');
        first.value = '';
        first.textContent = placeholder;
        select.appendChild(first);

        options.forEach(function (item) {
            const opt = document.createElement('option');
            opt.value = item.value;
            opt.textContent = item.label;
            if (item.value === selected) opt.selected = true;
            select.appendChild(opt);
        });
    }

    function rebuildYear() {
        const old = year.value;
        const years = unique(allowed.map(x => x.year));

        setOptions(
            year,
            'Year',
            years.map(y => ({value:y,label:y})),
            years.includes(old) ? old : ''
        );
    }

    function rebuildMonth() {
        const old = month.value;
        const rows = year.value
            ? allowed.filter(x => x.year === year.value)
            : allowed;

        const months = unique(rows.map(x => x.month));

        setOptions(
            month,
            'Month',
            months.map(m => ({value:m,label:monthNames[m]})),
            months.includes(old) ? old : ''
        );
    }

    function rebuildDay() {
        const old = day.value;

        let rows = allowed;
        if (year.value) rows = rows.filter(x => x.year === year.value);
        if (month.value) rows = rows.filter(x => x.month === month.value);

        const days = unique(rows.map(x => x.day));

        setOptions(
            day,
            'Day',
            days.map(d => ({value:d,label:String(Number(d))})),
            days.includes(old) ? old : ''
        );
    }

    function syncHidden() {
        if (!year.value || !month.value || !day.value) {
            hidden.value = '';
            return;
        }

        const candidate = year.value + '-' + month.value + '-' + day.value;
        const valid = allowed.some(x => x.iso === candidate);

        hidden.value = valid ? candidate : '';

        if (!valid) {
            hidden.setCustomValidity(
                'Date of death must be within one month before the current date.'
            );
        } else {
            hidden.setCustomValidity('');
        }

        hidden.dispatchEvent(new Event('change', {bubbles:true}));
    }

    // Preserve a valid previously selected value.
    let oldY = '', oldM = '', oldD = '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(hidden.value)) {
        [oldY, oldM, oldD] = hidden.value.split('-');
    }

    rebuildYear();

    if ([...year.options].some(o => o.value === oldY)) {
        year.value = oldY;
    }

    rebuildMonth();

    if ([...month.options].some(o => o.value === oldM)) {
        month.value = oldM;
    }

    rebuildDay();

    if ([...day.options].some(o => o.value === oldD)) {
        day.value = oldD;
    }

    syncHidden();

    year.addEventListener('change', function () {
        rebuildMonth();
        rebuildDay();
        syncHidden();
    });

    month.addEventListener('change', function () {
        rebuildDay();
        syncHidden();
    });

    day.addEventListener('change', syncHidden);
});
</script>





<script>
/* Prevent malformed manual typing in the shared schedule date field.
   Users select the date from the calendar; funeral min/max still apply. */
document.addEventListener('DOMContentLoaded', function () {
    const booking = document.getElementById('bookingDate');
    if (!booking) return;

    // Keep the native mobile date picker enabled.
    booking.removeAttribute('inputmode');

    // Do not intercept keyboard/touch events on native date inputs.
    // Mobile browsers need these events to open their date picker.

    booking.addEventListener('paste', function (event) {
        event.preventDefault();
    });

    booking.addEventListener('drop', function (event) {
        event.preventDefault();
    });

    function enforceBookingDateRange(showMessage) {
        if (!booking.value) {
            booking.setCustomValidity('');
            return true;
        }

        const min = booking.min || '';
        const max = booking.max || '';
        const year = Number(booking.value.slice(0, 4));

        let message = '';

        if (!Number.isInteger(year) || year < 1900 || year > 2100) {
            message = 'Please choose the date using the calendar.';
        } else if (min && booking.value < min) {
            message = 'The selected booking date is earlier than the allowed date.';
        } else if (max && booking.value > max) {
            message = 'The selected booking date is later than the allowed funeral period.';
        }

        booking.setCustomValidity(message);

        if (message) {
            booking.value = '';
            if (showMessage) {
                booking.reportValidity();
            }
            booking.dispatchEvent(new Event('change', {bubbles:true}));
            return false;
        }

        return true;
    }

    booking.addEventListener('input', function () {
        enforceBookingDateRange(false);
    });

    booking.addEventListener('change', function () {
        enforceBookingDateRange(true);
    });

    booking.addEventListener('blur', function () {
        enforceBookingDateRange(true);
    });

    const form = booking.closest('form');
    if (form) {
        form.addEventListener('submit', function (event) {
            if (booking.disabled) return;
            if (!enforceBookingDateRange(true)) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);
    }
});
</script>

<style>
/* Hide floating chat on Book Service page */
body #chatWidget,
body #cw,
body .cw,
body .cw-toggle,
body .cw-panel,
body .chat-widget,
body .chat-toggle,
body .floating-chat,
body .floating-chat-button,
body .floating-message,
body .floating-message-btn,
body .chat-float,
body .chat-fab,
body .parish-chat-widget,
body .parish-chat-toggle {
    display: none !important;
    visibility: hidden !important;
    pointer-events: none !important;
}
</style>

<script>
(function () {
    'use strict';

    function hideBookingChat() {
        const selectors = [
            '#chatWidget',
            '#cw',
            '.cw',
            '.chat-widget',
            '.floating-chat',
            '.floating-message',
            '.chat-float',
            '.chat-fab',
            '.parish-chat-widget'
        ];

        document.querySelectorAll(
            selectors.join(',')
        ).forEach(function (element) {
            element.style.setProperty(
                'display', 'none', 'important'
            );
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',
            hideBookingChat
        );
    } else {
        hideBookingChat();
    }

    window.addEventListener('load', hideBookingChat);
})();
</script>

</body>
</html>