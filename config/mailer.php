<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/*
|--------------------------------------------------------------------------
| SMART PARISH MAILER
|--------------------------------------------------------------------------
| Gmail/SMTP credentials are loaded from the .env file.
| Never place the real Gmail App Password directly in this file.
*/

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/../vendor/autoload.php';


/**
 * Send Smart Parish email notification.
 *
 * @param string $recipientEmail Recipient email address
 * @param string $recipientName  Recipient name
 * @param string $subject        Email subject
 * @param string $message        Email message
 *
 * @return bool
 */
function sendEmail(
    $recipientEmail,
    $recipientName,
    $subject,
    $message
) {
    /*
    |--------------------------------------------------------------------------
    | LOAD EMAIL SETTINGS FROM .ENV
    |--------------------------------------------------------------------------
    */

    $mailHost = (string) env(
        'MAIL_HOST',
        'smtp.gmail.com'
    );

    $mailPort = (int) env(
        'MAIL_PORT',
        587
    );

    $mailEncryption = strtolower(
        trim(
            (string) env(
                'MAIL_ENCRYPTION',
                'tls'
            )
        )
    );

    $mailUsername = trim(
        (string) env(
            'MAIL_USERNAME',
            ''
        )
    );

    $mailPassword = trim(
        (string) env(
            'MAIL_PASSWORD',
            ''
        )
    );

    $mailFromAddress = trim(
        (string) env(
            'MAIL_FROM_ADDRESS',
            $mailUsername
        )
    );

    $mailFromName = trim(
        (string) env(
            'MAIL_FROM_NAME',
            'Smart Parish'
        )
    );


    /*
    |--------------------------------------------------------------------------
    | CHECK EMAIL CONFIGURATION
    |--------------------------------------------------------------------------
    */

    if ($mailUsername === '') {

        error_log(
            'Smart Parish Mailer: MAIL_USERNAME is not configured.'
        );

        return false;
    }

    if ($mailPassword === '') {

        error_log(
            'Smart Parish Mailer: MAIL_PASSWORD is not configured.'
        );

        return false;
    }

    if ($mailFromAddress === '') {

        $mailFromAddress = $mailUsername;
    }

    if ($mailFromName === '') {

        $mailFromName = 'Smart Parish';
    }


    /*
    |--------------------------------------------------------------------------
    | VALIDATE RECIPIENT
    |--------------------------------------------------------------------------
    */

    $recipientEmail = trim(
        (string) $recipientEmail
    );

    $recipientName = trim(
        (string) $recipientName
    );

    $subject = trim(
        (string) $subject
    );

    $message = (string) $message;


    if (
        $recipientEmail === '' ||
        !filter_var(
            $recipientEmail,
            FILTER_VALIDATE_EMAIL
        )
    ) {

        error_log(
            'Smart Parish Mailer: invalid recipient email address.'
        );

        return false;
    }


    if ($recipientName === '') {

        $recipientName = 'Parishioner';
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE PHPMAILER
    |--------------------------------------------------------------------------
    */

    $mail = new PHPMailer(true);


    try {

        /*
        |--------------------------------------------------------------------------
        | SMTP CONFIGURATION
        |--------------------------------------------------------------------------
        */

        $mail->isSMTP();

        $mail->Host = $mailHost;

        $mail->SMTPAuth = true;

        $mail->Username = $mailUsername;

        $mail->Password = $mailPassword;


        /*
        |--------------------------------------------------------------------------
        | ENCRYPTION
        |--------------------------------------------------------------------------
        */

        if (
            $mailEncryption === 'ssl' ||
            $mailEncryption === 'smtps'
        ) {

            $mail->SMTPSecure =
                PHPMailer::ENCRYPTION_SMTPS;

        } else {

            /*
             * Default:
             * Gmail SMTP + Port 587 + STARTTLS
             */

            $mail->SMTPSecure =
                PHPMailer::ENCRYPTION_STARTTLS;
        }


        $mail->Port = $mailPort;


        /*
        |--------------------------------------------------------------------------
        | CHARACTER SET
        |--------------------------------------------------------------------------
        */

        $mail->CharSet = 'UTF-8';


        /*
        |--------------------------------------------------------------------------
        | SENDER
        |--------------------------------------------------------------------------
        */

        $mail->setFrom(
            $mailFromAddress,
            $mailFromName
        );


        /*
        |--------------------------------------------------------------------------
        | RECIPIENT
        |--------------------------------------------------------------------------
        */

        $mail->addAddress(
            $recipientEmail,
            $recipientName
        );


        /*
        |--------------------------------------------------------------------------
        | EMAIL CONTENT
        |--------------------------------------------------------------------------
        */

        $mail->isHTML(true);

        $mail->Subject = $subject;


        /*
        |--------------------------------------------------------------------------
        | ESCAPE USER/DYNAMIC CONTENT
        |--------------------------------------------------------------------------
        */

        $safeName = htmlspecialchars(
            $recipientName,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeSubject = htmlspecialchars(
            $subject,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeMessage = nl2br(
            htmlspecialchars(
                $message,
                ENT_QUOTES,
                'UTF-8'
            )
        );


        /*
        |--------------------------------------------------------------------------
        | HTML EMAIL TEMPLATE
        |--------------------------------------------------------------------------
        */

        $mail->Body = "
        <!DOCTYPE html>

        <html lang='en'>

        <head>

            <meta charset='UTF-8'>

            <meta
                name='viewport'
                content='width=device-width, initial-scale=1.0'
            >

            <title>{$safeSubject}</title>

        </head>

        <body
            style='
                margin:0;
                padding:0;
                background:#FFF9ED;
            '
        >

            <div
                style='
                    max-width:600px;
                    margin:30px auto;
                    background:#FFFEFA;
                    border:1px solid #E7CF82;
                    border-radius:14px;
                    overflow:hidden;
                    font-family:Arial,sans-serif;
                '
            >

                <!-- HEADER -->

                <div
                    style='
                        background:#3B2A1F;
                        padding:25px;
                        text-align:center;
                    '
                >

                    <h1
                        style='
                            margin:0;
                            color:#D4AF37;
                            font-size:26px;
                        '
                    >
                        Smart Parish
                    </h1>


                    <p
                        style='
                            margin:7px 0 0;
                            color:#F6E8C8;
                            font-size:14px;
                        '
                    >
                        San Vicente Ferrer Parish
                    </p>

                </div>


                <!-- EMAIL BODY -->

                <div
                    style='
                        padding:30px;
                    '
                >

                    <h2
                        style='
                            color:#3B2A1F;
                            margin-top:0;
                        '
                    >
                        {$safeSubject}
                    </h2>


                    <p
                        style='
                            color:#5A4030;
                            font-size:16px;
                        '
                    >

                        Hello
                        <strong>
                            {$safeName}
                        </strong>,

                    </p>


                    <div
                        style='
                            color:#5A4030;
                            font-size:15px;
                            line-height:1.7;
                        '
                    >

                        {$safeMessage}

                    </div>


                    <!-- FOOTER -->

                    <div
                        style='
                            margin-top:30px;
                            padding-top:20px;
                            border-top:1px solid #E7CF82;
                        '
                    >

                        <p
                            style='
                                color:#5A4030;
                                font-size:13px;
                                margin:0;
                                line-height:1.6;
                            '
                        >

                            Thank you,
                            <br>

                            <strong>
                                San Vicente Ferrer Parish
                            </strong>

                            <br>

                            Liloan, Cebu

                        </p>

                    </div>

                </div>

            </div>

        </body>

        </html>
        ";


        /*
        |--------------------------------------------------------------------------
        | PLAIN TEXT VERSION
        |--------------------------------------------------------------------------
        */

        $mail->AltBody =

            "Hello {$recipientName},\n\n" .

            $message .

            "\n\nThank you,\n" .

            "San Vicente Ferrer Parish\n" .

            "Liloan, Cebu";


        /*
        |--------------------------------------------------------------------------
        | SEND EMAIL
        |--------------------------------------------------------------------------
        */

        $mail->send();

        return true;


    } catch (Exception $e) {

        /*
        |--------------------------------------------------------------------------
        | ERROR LOG
        |--------------------------------------------------------------------------
        |
        | Never show SMTP passwords or sensitive credentials to the user.
        */

        error_log(
            'Smart Parish PHPMailer Error: ' .
            $mail->ErrorInfo
        );

        return false;
    }
}