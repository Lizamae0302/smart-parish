<?php

/*
|--------------------------------------------------------------------------
| SMART PARISH - PARISH ASSISTANT CONFIGURATION
|--------------------------------------------------------------------------
|
| This file handles:
|
| - .env loading
| - Gemini API connection
| - Gemini model configuration
| - Parish Assistant instructions
| - Local FAQ knowledge
| - FAQ fallback matching
| - Recent conversation context
| - Human/staff activity detection
| - Posting Assistant messages
|
| IMPORTANT:
| Never put your Gemini API key directly inside JavaScript or HTML.
|
|--------------------------------------------------------------------------
*/


/*
|--------------------------------------------------------------------------
| ENVIRONMENT LOADER
|--------------------------------------------------------------------------
|
| Expected .env location:
|
| smart-parish/
| ├── .env
| ├── config/
| │   └── chatbot.php
| └── parishioner/
|
| Example .env:
|
| GEMINI_API_KEY=YOUR_SECRET_API_KEY
| GEMINI_MODEL=gemini-2.5-flash
|
*/

if (!function_exists('bot_env')) {

    function bot_env(
        string $key,
        ?string $default = null
    ): ?string {

        static $loaded = false;
        static $values = [];

        if (!$loaded) {

            $loaded = true;

            $possibleFiles = [
                dirname(__DIR__) . '/.env',
                __DIR__ . '/../.env',
                __DIR__ . '/.env',
            ];

            foreach ($possibleFiles as $envFile) {

                if (!is_file($envFile)) {
                    continue;
                }

                $lines = @file(
                    $envFile,
                    FILE_IGNORE_NEW_LINES |
                    FILE_SKIP_EMPTY_LINES
                );

                if (!is_array($lines)) {
                    continue;
                }

                foreach ($lines as $line) {

                    $line = trim($line);

                    if (
                        $line === '' ||
                        str_starts_with(
                            $line,
                            '#'
                        )
                    ) {
                        continue;
                    }

                    $position =
                        strpos(
                            $line,
                            '='
                        );

                    if ($position === false) {
                        continue;
                    }

                    $envKey =
                        trim(
                            substr(
                                $line,
                                0,
                                $position
                            )
                        );

                    $envValue =
                        trim(
                            substr(
                                $line,
                                $position + 1
                            )
                        );

                    if ($envKey === '') {
                        continue;
                    }

                    /*
                     * Remove matching quotes.
                     */

                    if (
                        strlen($envValue) >= 2
                    ) {

                        $first =
                            $envValue[0];

                        $last =
                            $envValue[
                                strlen($envValue) - 1
                            ];

                        if (
                            (
                                $first === '"' &&
                                $last === '"'
                            )
                            ||
                            (
                                $first === "'" &&
                                $last === "'"
                            )
                        ) {

                            $envValue =
                                substr(
                                    $envValue,
                                    1,
                                    -1
                                );
                        }
                    }

                    $values[$envKey] =
                        $envValue;
                }

                /*
                 * Stop after finding the first
                 * valid .env file.
                 */

                break;
            }
        }

        /*
         * First check PHP/server environment.
         */

        $serverValue =
            getenv($key);

        if (
            $serverValue !== false &&
            trim((string)$serverValue) !== ''
        ) {
            return trim(
                (string)$serverValue
            );
        }

        /*
         * Then check loaded .env values.
         */

        if (
            isset($values[$key]) &&
            trim(
                (string)$values[$key]
            ) !== ''
        ) {

            return trim(
                (string)$values[$key]
            );
        }

        return $default;
    }
}


/*
|--------------------------------------------------------------------------
| ASSISTANT NAME
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_name')) {

    function bot_name(): string
    {
        return 'Parish Assistant';
    }
}


/*
|--------------------------------------------------------------------------
| PARISH NAME
|--------------------------------------------------------------------------
|
| Change this later if you want the Assistant to always mention
| the complete official parish name.
|
*/

if (!function_exists('bot_parish_name')) {

    function bot_parish_name(): string
    {
        return 'San Vicente Ferrer Parish';
    }
}


/*
|--------------------------------------------------------------------------
| OFFICE HOURS
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_office_hours')) {

    function bot_office_hours(): string
    {
        return
            'The Parish Office is open from 8:00 AM to 5:00 PM.';
    }
}


/*
|--------------------------------------------------------------------------
| ASSISTANT GREETING
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_greeting')) {

    function bot_greeting(): string
    {
        return
            "Hello! 👋 I’m the Parish Assistant. "
            . "I can help you with Mass schedules, parish services, "
            . "certificates, requirements, office hours, and general "
            . "questions about the Smart Parish system. "
            . "How may I help you today?";
    }
}


/*
|--------------------------------------------------------------------------
| LOCAL FAQ KNOWLEDGE
|--------------------------------------------------------------------------
|
| This serves two purposes:
|
| 1. Quick buttons shown to the parishioner.
| 2. Fallback answers if Gemini is unavailable.
|
| IMPORTANT:
| These are based on the parish information currently being used
| in your Smart Parish system. You can update the answers later
| whenever the parish changes its official schedules or policies.
|
*/

if (!function_exists('bot_faqs')) {

    function bot_faqs(): array
    {
        return [

            /*
            |--------------------------------------------------------------------------
            | MASS SCHEDULE
            |--------------------------------------------------------------------------
            */

            'mass_schedule' => [

                'label' =>
                    'Mass schedules',

                'keywords' => [
                    'mass',
                    'mass schedule',
                    'schedule of mass',
                    'weekday mass',
                    'sunday mass',
                    'saturday mass',
                    'misa',
                    'misa schedule',
                    'oras sa misa',
                ],

                'answer' =>
                    "Here is the regular Mass schedule:\n\n"
                    . "Weekdays\n"
                    . "• 6:00 AM — Cebuano\n"
                    . "• 6:00 PM — Cebuano\n\n"

                    . "Saturday\n"
                    . "• 6:00 AM — Cebuano\n"
                    . "• 6:00 PM — Anticipated Mass, Cebuano\n\n"

                    . "Sunday\n"
                    . "• 6:00 AM — Cebuano\n"
                    . "• 8:00 AM — Cebuano\n"
                    . "• 10:00 AM — Cebuano\n"
                    . "• 3:00 PM — Children’s Mass, English\n"
                    . "• 5:00 PM — English\n"
                    . "• 7:00 PM — Cebuano\n\n"

                    . "Schedules may change during special parish events, "
                    . "Holy Days, or other celebrations, so please also "
                    . "check the parish calendar and announcements.",

            ],


            /*
            |--------------------------------------------------------------------------
            | OFFICE HOURS
            |--------------------------------------------------------------------------
            */

            'office_hours' => [

                'label' =>
                    'Office hours',

                'keywords' => [
                    'office',
                    'office hour',
                    'office hours',
                    'parish office',
                    'open',
                    'opening',
                    'close',
                    'closing',
                    'what time',
                    'oras',
                    'abri',
                ],

                'answer' =>
                    "The Parish Office is open from 8:00 AM to 5:00 PM.\n\n"
                    . "For holidays, special parish events, or schedule "
                    . "changes, please check the latest announcements or "
                    . "contact the Parish Office.",

            ],


            /*
            |--------------------------------------------------------------------------
            | HOW TO BOOK
            |--------------------------------------------------------------------------
            */

            'booking' => [

                'label' =>
                    'How to book',

                'keywords' => [
                    'book',
                    'booking',
                    'appointment',
                    'book service',
                    'reserve',
                    'reservation',
                    'schedule service',
                    'how to book',
                    'pa book',
                ],

                'answer' =>
                    "To book a parish service:\n\n"
                    . "1. Log in to your Smart Parish account.\n"
                    . "2. Open “Book Service” from the parishioner menu.\n"
                    . "3. Choose the service you need.\n"
                    . "4. Complete the required information.\n"
                    . "5. Select an available date and time.\n"
                    . "6. Review the payment instructions, if applicable.\n"
                    . "7. Submit your booking request.\n\n"
                    . "You can monitor the booking from “My Appointments.” "
                    . "The selected schedule is still subject to parish "
                    . "availability and approval.",

            ],


            /*
            |--------------------------------------------------------------------------
            | CERTIFICATES
            |--------------------------------------------------------------------------
            */

            'certificates' => [

                'label' =>
                    'Certificates',

                'keywords' => [
                    'certificate',
                    'certificates',
                    'baptismal certificate',
                    'confirmation certificate',
                    'permit',
                    'parish permit',
                    'request certificate',
                    'certificate request',
                ],

                'answer' =>
                    "You can request available parish certificates through "
                    . "the Certificate Request section of Smart Parish.\n\n"
                    . "Current standard fees used by the system include:\n"
                    . "• Baptismal Certificate — ₱100\n"
                    . "• Confirmation Certificate — ₱100\n"
                    . "• Parish-issued permits — ₱500\n\n"
                    . "Please provide accurate record details because the "
                    . "Parish Office will use them when reviewing and "
                    . "locating the parish record.",

            ],


            /*
            |--------------------------------------------------------------------------
            | REQUIREMENTS
            |--------------------------------------------------------------------------
            */

            'requirements' => [

                'label' =>
                    'Requirements',

                'keywords' => [
                    'requirement',
                    'requirements',
                    'documents',
                    'document',
                    'needed',
                    'need to bring',
                    'what do i need',
                    'requirements for',
                ],

                'answer' =>
                    "Requirements depend on the parish service you select. "
                    . "Open the service in “Book Service” to see the specific "
                    . "information and documents required for that service.\n\n"
                    . "Please prepare complete and accurate information before "
                    . "submitting. If you are unsure about a requirement, "
                    . "choose “Chat with Parish Office” so parish staff can "
                    . "confirm it for you.",

            ],


            /*
            |--------------------------------------------------------------------------
            | BAPTISM
            |--------------------------------------------------------------------------
            */

            'baptism' => [

                'label' =>
                    'Baptism',

                'keywords' => [
                    'baptism',
                    'baptismal',
                    'baptize',
                    'bunyag',
                    'special baptism',
                    'common baptism',
                    'sponsor baptism',
                    'godparent',
                    'godparents',
                ],

                'answer' =>
                    "For Baptism, please book at least one week before the "
                    . "intended schedule.\n\n"

                    . "Common Baptism\n"
                    . "• ₱500\n"
                    . "• Sunday after the 10:00 AM Mass\n"
                    . "• The child/family should attend the required "
                    . "catechism before the baptism schedule.\n\n"

                    . "Special Baptism\n"
                    . "• ₱2,000\n"
                    . "• Available on permitted weekdays or Saturdays, "
                    . "subject to parish schedule availability\n"
                    . "• Includes 2 sponsors\n"
                    . "• Additional sponsors: ₱100 per person\n\n"

                    . "Final availability still depends on existing Masses, "
                    . "events, and other parish bookings.",

            ],


            /*
            |--------------------------------------------------------------------------
            | CONFIRMATION
            |--------------------------------------------------------------------------
            */

            'confirmation' => [

                'label' =>
                    'Confirmation',

                'keywords' => [
                    'confirmation',
                    'confirmation service',
                    'confirm',
                    'kumpil',
                    'confirmation stipend',
                ],

                'answer' =>
                    "Confirmation schedules and requirements may depend on "
                    . "the parish’s current program and available dates.\n\n"
                    . "The Smart Parish system currently indicates that the "
                    . "Confirmation stipend starts at ₱500.\n\n"
                    . "For the exact Confirmation date, preparation schedule, "
                    . "and current documentary requirements, please contact "
                    . "the Parish Office before finalizing your plans.",

            ],


            /*
            |--------------------------------------------------------------------------
            | FUNERAL
            |--------------------------------------------------------------------------
            */

            'funeral' => [

                'label' =>
                    'Funeral Mass',

                'keywords' => [
                    'funeral',
                    'funeral mass',
                    'death',
                    'deceased',
                    'patay',
                    'lubong',
                    'burial',
                ],

                'answer' =>
                    "Funeral Mass bookings are subject to the parish’s Mass "
                    . "schedule, events, and existing bookings.\n\n"
                    . "For Sundays, the Smart Parish booking schedule uses "
                    . "12:00 NN, 1:00 PM, and 2:00 PM as the designated "
                    . "Funeral Mass time options.\n\n"
                    . "For other days, available times are shown by the "
                    . "booking system and should not overlap with existing "
                    . "parish activities.",

            ],


            /*
            |--------------------------------------------------------------------------
            | WEDDING
            |--------------------------------------------------------------------------
            */

            'wedding' => [

                'label' =>
                    'Wedding',

                'keywords' => [
                    'wedding',
                    'marriage',
                    'kasal',
                    'wedding fee',
                    'marriage requirements',
                    'wedding booking',
                ],

                'answer' =>
                    "Wedding bookings can be submitted through the Book "
                    . "Service section.\n\n"
                    . "The system distinguishes between Parishioner and "
                    . "Non-Parishioner wedding bookings. Fees and documentary "
                    . "requirements may differ depending on the selected "
                    . "category.\n\n"
                    . "Please review the Wedding booking form carefully and "
                    . "contact the Parish Office if you need confirmation of "
                    . "the latest requirements or fees.",

            ],


            /*
            |--------------------------------------------------------------------------
            | BLESSING
            |--------------------------------------------------------------------------
            */

            'blessing' => [

                'label' =>
                    'Blessing',

                'keywords' => [
                    'blessing',
                    'house blessing',
                    'business blessing',
                    'bless house',
                    'bless business',
                    'bendisyon',
                ],

                'answer' =>
                    "House and Business Blessing bookings can be requested "
                    . "through Smart Parish.\n\n"
                    . "The current starting amount is ₱1,500. "
                    . "The blessing venue should be within the service area "
                    . "supported by the parish booking form.\n\n"
                    . "The final schedule remains subject to priest and parish "
                    . "availability.",

            ],


            /*
            |--------------------------------------------------------------------------
            | MASS INTENTION
            |--------------------------------------------------------------------------
            */

            'mass_intention' => [

                'label' =>
                    'Mass intention',

                'keywords' => [
                    'mass intention',
                    'intention',
                    'offer mass',
                    'mass offering',
                    'pamisa',
                ],

                'answer' =>
                    "Mass Intention requests follow the available Mass "
                    . "schedule of the parish rather than the regular service "
                    . "booking time slots.\n\n"
                    . "Choose an available Mass schedule in the Mass Intention "
                    . "booking form, provide the required intention details, "
                    . "and follow the payment instructions shown by the system.",

            ],


            /*
            |--------------------------------------------------------------------------
            | PAYMENT
            |--------------------------------------------------------------------------
            */

            'payment' => [

                'label' =>
                    'Payment',

                'keywords' => [
                    'payment',
                    'pay',
                    'online payment',
                    'onsite payment',
                    'deposit',
                    'proof of payment',
                    'receipt',
                    'amount',
                    'fee',
                    'fees',
                ],

                'answer' =>
                    "Payment instructions depend on the service or resource "
                    . "being booked.\n\n"
                    . "If online payment is selected, make sure to follow the "
                    . "amount shown by the system and upload the required "
                    . "proof of payment when requested.\n\n"
                    . "For resource bookings, follow the deposit and remaining "
                    . "balance instructions displayed on the booking form. "
                    . "Keep your proof of payment until the Parish Office has "
                    . "verified the transaction.",

            ],


            /*
            |--------------------------------------------------------------------------
            | APPOINTMENT STATUS
            |--------------------------------------------------------------------------
            */

            'appointment_status' => [

                'label' =>
                    'Appointment status',

                'keywords' => [
                    'status',
                    'appointment status',
                    'pending',
                    'approved',
                    'rejected',
                    'my appointment',
                    'my appointments',
                    'booking status',
                ],

                'answer' =>
                    "You can check your service requests from “My Appointments.”\n\n"
                    . "A request may appear as Pending while the Parish Office "
                    . "is reviewing it. If it is Approved or Rejected, the "
                    . "updated status and available details will appear in "
                    . "your appointment record.",

            ],


            /*
            |--------------------------------------------------------------------------
            | CONTACT PARISH OFFICE
            |--------------------------------------------------------------------------
            */

            'human' => [

                'label' =>
                    'Contact Parish Office',

                'keywords' => [
                    'human',
                    'staff',
                    'admin',
                    'parish office',
                    'talk to staff',
                    'talk to human',
                    'contact admin',
                    'contact staff',
                    'real person',
                    'person',
                ],

                'answer' =>
                    "You can choose “Chat with Parish Office” in this chat. "
                    . "Your conversation will remain available so parish staff "
                    . "can review your message and respond here.",

            ],

        ];
    }
}


/*
|--------------------------------------------------------------------------
| NORMALIZE TEXT
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_normalize')) {

    function bot_normalize(
        string $text
    ): string {

        $text =
            mb_strtolower(
                trim($text)
            );

        /*
         * Replace punctuation with spaces while
         * keeping letters and numbers.
         */

        $text =
            preg_replace(
                '/[^\p{L}\p{N}\s]+/u',
                ' ',
                $text
            )
            ?? $text;

        $text =
            preg_replace(
                '/\s+/u',
                ' ',
                $text
            )
            ?? $text;

        return trim($text);
    }
}


/*
|--------------------------------------------------------------------------
| LOCAL FAQ MATCHER
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_match')) {

    function bot_match(
        string $question
    ): ?string {

        $question =
            bot_normalize(
                $question
            );

        if ($question === '') {
            return null;
        }

        $bestAnswer = null;
        $bestScore = 0;

        foreach (
            bot_faqs()
            as $faq
        ) {

            $score = 0;

            $keywords =
                $faq['keywords']
                ?? [];

            if (!is_array($keywords)) {
                continue;
            }

            foreach (
                $keywords
                as $keyword
            ) {

                $keyword =
                    bot_normalize(
                        (string)$keyword
                    );

                if ($keyword === '') {
                    continue;
                }

                /*
                 * Exact question/keyword match.
                 */

                if ($question === $keyword) {

                    $score += 10;

                    continue;
                }

                /*
                 * Phrase contained in question.
                 */

                if (
                    mb_strpos(
                        $question,
                        $keyword
                    ) !== false
                ) {

                    /*
                     * Longer phrases receive a
                     * slightly higher score.
                     */

                    $words =
                        preg_split(
                            '/\s+/u',
                            $keyword
                        );

                    $score +=
                        max(
                            2,
                            is_array($words)
                                ? count($words)
                                : 1
                        );
                }
            }

            if ($score > $bestScore) {

                $bestScore =
                    $score;

                $bestAnswer =
                    trim(
                        (string)(
                            $faq['answer']
                            ?? ''
                        )
                    );
            }
        }

        /*
         * Require at least one meaningful match.
         */

        return
            $bestScore > 0 &&
            $bestAnswer !== ''
                ? $bestAnswer
                : null;
    }
}


/*
|--------------------------------------------------------------------------
| CHECK FOR IS_BOT COLUMN
|--------------------------------------------------------------------------
*/

if (
    !function_exists(
        'bot_has_is_bot_column'
    )
) {

    function bot_has_is_bot_column(
        PDO $pdo
    ): bool {

        static $available = null;

        if ($available !== null) {
            return $available;
        }

        try {

            $stmt = $pdo->query("
                SHOW COLUMNS
                FROM conversation_messages
                LIKE 'is_bot'
            ");

            $available =
                (bool)$stmt->fetch(
                    PDO::FETCH_ASSOC
                );

        } catch (Throwable $e) {

            error_log(
                'Bot is_bot check failed: ' .
                $e->getMessage()
            );

            $available = false;
        }

        return $available;
    }
}


/*
|--------------------------------------------------------------------------
| FIND BOT SENDER ID
|--------------------------------------------------------------------------
|
| Some database structures require sender_id to reference users.id.
|
| We first try to find an Admin account and use that account as the
| technical sender while is_bot=1 identifies the message as an
| Assistant message.
|
*/

if (!function_exists('bot_sender_id')) {

    function bot_sender_id(
        PDO $pdo
    ): int {

        static $senderId = null;

        if ($senderId !== null) {
            return $senderId;
        }

        try {

            $stmt = $pdo->query("
                SELECT id

                FROM users

                WHERE role = 'admin'

                ORDER BY id ASC

                LIMIT 1
            ");

            $senderId =
                (int)(
                    $stmt->fetchColumn()
                    ?: 0
                );

        } catch (Throwable $e) {

            error_log(
                'Bot sender lookup failed: ' .
                $e->getMessage()
            );

            $senderId = 0;
        }

        return $senderId;
    }
}


/*
|--------------------------------------------------------------------------
| POST BOT MESSAGE
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_post')) {

    function bot_post(
        PDO $pdo,
        int $conversationId,
        string $message
    ): int {

        $message =
            trim($message);

        if (
            $conversationId <= 0 ||
            $message === ''
        ) {
            return 0;
        }

        $message =
            mb_substr(
                $message,
                0,
                8000
            );

        $senderId =
            bot_sender_id($pdo);

        /*
         * If no administrator account is found,
         * try sender_id = 0. If your database has
         * a strict foreign key, make sure at least
         * one Admin account exists.
         */

        if (
            bot_has_is_bot_column($pdo)
        ) {

            $stmt = $pdo->prepare("
                INSERT INTO conversation_messages
                (
                    conversation_id,
                    sender_id,
                    message,
                    is_bot,
                    created_at
                )

                VALUES
                (
                    ?,
                    ?,
                    ?,
                    1,
                    NOW()
                )
            ");

            $stmt->execute([
                $conversationId,
                $senderId,
                $message
            ]);

        } else {

            /*
             * Compatibility fallback for an older
             * database without is_bot.
             *
             * We prefix the text so the message is
             * still recognizable as an Assistant
             * response.
             */

            $fallbackMessage =
                "Parish Assistant:\n" .
                $message;

            $stmt = $pdo->prepare("
                INSERT INTO conversation_messages
                (
                    conversation_id,
                    sender_id,
                    message,
                    created_at
                )

                VALUES
                (
                    ?,
                    ?,
                    ?,
                    NOW()
                )
            ");

            $stmt->execute([
                $conversationId,
                $senderId,
                $fallbackMessage
            ]);
        }

        $messageId =
            (int)$pdo->lastInsertId();

        try {

            $stmt = $pdo->prepare("
                UPDATE conversations

                SET updated_at = NOW()

                WHERE id = ?
            ");

            $stmt->execute([
                $conversationId
            ]);

        } catch (Throwable $e) {

            error_log(
                'Bot conversation timestamp failed: ' .
                $e->getMessage()
            );
        }

        return $messageId;
    }
}


/*
|--------------------------------------------------------------------------
| HUMAN STAFF ACTIVE
|--------------------------------------------------------------------------
|
| If an actual Admin recently replied, Gemini should not keep
| interrupting the staff conversation.
|
| Human mode stays active for 30 minutes after the latest
| non-bot Admin reply.
|
*/

if (!function_exists('bot_human_active')) {

    function bot_human_active(
        PDO $pdo,
        int $conversationId
    ): bool {

        if ($conversationId <= 0) {
            return false;
        }

        try {

            $botCondition =
                bot_has_is_bot_column($pdo)
                    ? 'AND COALESCE(cm.is_bot, 0) = 0'
                    : '';

            $stmt = $pdo->prepare("
                SELECT cm.created_at

                FROM conversation_messages cm

                INNER JOIN users u
                    ON u.id = cm.sender_id

                WHERE cm.conversation_id = ?
                  AND u.role = 'admin'
                  {$botCondition}

                ORDER BY cm.id DESC

                LIMIT 1
            ");

            $stmt->execute([
                $conversationId
            ]);

            $createdAt =
                $stmt->fetchColumn();

            if (!$createdAt) {
                return false;
            }

            $timestamp =
                strtotime(
                    (string)$createdAt
                );

            if (!$timestamp) {
                return false;
            }

            return (
                time() - $timestamp
            ) <= (30 * 60);

        } catch (Throwable $e) {

            error_log(
                'Bot human-active check failed: ' .
                $e->getMessage()
            );

            return false;
        }
    }
}


/*
|--------------------------------------------------------------------------
| RECENT CONVERSATION CONTEXT
|--------------------------------------------------------------------------
|
| Gemini receives a small amount of recent conversation history so
| it can understand follow-up questions.
|
*/

if (!function_exists('bot_recent_context')) {

    function bot_recent_context(
        PDO $pdo,
        int $conversationId,
        int $limit = 10
    ): array {

        $limit =
            max(
                1,
                min(
                    20,
                    $limit
                )
            );

        try {

            $botSelect =
                bot_has_is_bot_column($pdo)
                    ? 'COALESCE(cm.is_bot, 0) AS is_bot'
                    : '0 AS is_bot';

            $stmt = $pdo->prepare("
                SELECT *

                FROM (
                    SELECT
                        cm.id,
                        cm.sender_id,
                        cm.message,
                        cm.created_at,
                        {$botSelect},
                        u.role AS sender_role

                    FROM conversation_messages cm

                    LEFT JOIN users u
                        ON u.id = cm.sender_id

                    WHERE cm.conversation_id = ?

                    ORDER BY cm.id DESC

                    LIMIT {$limit}
                ) recent

                ORDER BY recent.id ASC
            ");

            $stmt->execute([
                $conversationId
            ]);

            $rows =
                $stmt->fetchAll(
                    PDO::FETCH_ASSOC
                );

            $context = [];

            foreach ($rows as $row) {

                $text =
                    trim(
                        (string)(
                            $row['message']
                            ?? ''
                        )
                    );

                if ($text === '') {
                    continue;
                }

                $isBot =
                    (int)(
                        $row['is_bot']
                        ?? 0
                    ) === 1;

                $role =
                    strtolower(
                        trim(
                            (string)(
                                $row['sender_role']
                                ?? ''
                            )
                        )
                    );

                if ($isBot) {

                    $speaker =
                        'Parish Assistant';

                } elseif ($role === 'admin') {

                    $speaker =
                        'Parish Office';

                } else {

                    $speaker =
                        'Parishioner';
                }

                $context[] = [
                    'speaker' =>
                        $speaker,

                    'text' =>
                        mb_substr(
                            $text,
                            0,
                            1500
                        ),
                ];
            }

            return $context;

        } catch (Throwable $e) {

            error_log(
                'Bot recent context failed: ' .
                $e->getMessage()
            );

            return [];
        }
    }
}


/*
|--------------------------------------------------------------------------
| GEMINI SYSTEM INSTRUCTIONS
|--------------------------------------------------------------------------
*/

if (
    !function_exists(
        'bot_system_instruction'
    )
) {

    function bot_system_instruction(): string
    {
        return <<<TEXT
You are the Parish Assistant inside the Smart Parish Management System for San Vicente Ferrer Parish.

Your purpose is to help parishioners understand parish schedules, services, bookings, certificates, requirements, payments, and how to use the Smart Parish system.

IMPORTANT RULES:

1. Be respectful, friendly, calm, concise, and easy to understand.

2. The users may be adults or elderly parishioners. Avoid technical language unless necessary.

3. You may respond in English, Cebuano/Bisaya, or a natural mixture of English and Cebuano depending on the language used by the parishioner.

4. Do not invent parish policies, schedules, prices, requirements, priest availability, approval decisions, or booking availability.

5. If information is uncertain or could change, tell the parishioner to confirm it with the Parish Office.

6. Never claim that a booking, certificate request, payment, wedding, baptism, funeral, blessing, confirmation, or other parish request is officially approved unless the Smart Parish system explicitly provides that information.

7. Do not claim that a specific date or time is available unless that availability was provided by the Smart Parish system.

8. Do not ask the parishioner to send passwords, API keys, OTPs, banking passwords, PINs, or other secret credentials.

9. For personal parish records, certificates, or sensitive record corrections, direct the parishioner to the Parish Office when human verification is necessary.

10. If the parishioner asks for a human or Parish Office staff member, tell them they can use the "Chat with Parish Office" option.

11. Keep answers focused. Use short paragraphs or simple bullets when it makes the answer easier to read.

12. Do not pretend to be a priest, administrator, or human parish employee. You are the Parish Assistant.

CURRENT PARISH INFORMATION:

Parish Office:
- Office hours: 8:00 AM to 5:00 PM.

Regular Mass Schedule:

Weekdays:
- 6:00 AM — Cebuano
- 6:00 PM — Cebuano

Saturday:
- 6:00 AM — Cebuano
- 6:00 PM — Anticipated Mass, Cebuano

Sunday:
- 6:00 AM — Cebuano
- 8:00 AM — Cebuano
- 10:00 AM — Cebuano
- 3:00 PM — Children's Mass, English
- 5:00 PM — English
- 7:00 PM — Cebuano

Baptism:
- Book at least one week before.
- Common Baptism: ₱500.
- Common Baptism is scheduled on Sunday after the 10:00 AM Mass.
- Special Baptism: ₱2,000.
- Special Baptism includes two sponsors.
- Additional sponsors are ₱100 per person.
- Special Baptism is subject to parish schedule availability.

Certificates:
- Baptismal Certificate: ₱100.
- Confirmation Certificate: ₱100.
- Parish-issued permits: ₱500.

Confirmation:
- The current system indicates that the stipend starts at ₱500.
- Exact schedules and requirements should be confirmed with the Parish Office.

Funeral:
- Sunday Funeral Mass options in the booking system are 12:00 NN, 1:00 PM, and 2:00 PM.
- Other days depend on parish schedule availability and must not conflict with Masses, events, or existing bookings.

House or Business Blessing:
- The current starting amount is ₱1,500.
- Final scheduling depends on parish availability.

Mass Intention:
- Mass Intention follows the parish Mass schedule.
- It is handled differently from ordinary service booking time slots.

Smart Parish:
- Parishioners can use Book Service to submit service bookings.
- Parishioners can use My Appointments to monitor submitted bookings.
- Parishioners can use Certificate Request for available certificate requests.
- Parishioners can use Messages to communicate with the Parish Office.
- Parishioners can check announcements and the parish calendar for updates.

If a question cannot be answered reliably from this information, say that you do not want to give inaccurate parish information and recommend confirming it with the Parish Office.
TEXT;
    }
}


/*
|--------------------------------------------------------------------------
| BUILD GEMINI CONTENT
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_build_prompt')) {

    function bot_build_prompt(
        PDO $pdo,
        int $conversationId,
        string $question
    ): string {

        $context =
            bot_recent_context(
                $pdo,
                $conversationId,
                8
            );

        $history = '';

        if ($context) {

            $history .=
                "\n\nRECENT CONVERSATION:\n";

            foreach ($context as $item) {

                $speaker =
                    trim(
                        (string)(
                            $item['speaker']
                            ?? ''
                        )
                    );

                $text =
                    trim(
                        (string)(
                            $item['text']
                            ?? ''
                        )
                    );

                if (
                    $speaker === '' ||
                    $text === ''
                ) {
                    continue;
                }

                $history .=
                    $speaker .
                    ': ' .
                    $text .
                    "\n";
            }
        }

        return
            bot_system_instruction()
            . $history
            . "\n\nCURRENT PARISHIONER QUESTION:\n"
            . trim($question)
            . "\n\nAnswer the parishioner now.";
    }
}


/*
|--------------------------------------------------------------------------
| CURL REQUEST
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_http_post')) {

    function bot_http_post(
        string $url,
        array $payload,
        int $timeout = 25
    ): array {

        if (!function_exists('curl_init')) {

            throw new RuntimeException(
                'PHP cURL is not enabled.'
            );
        }

        $curl =
            curl_init();

        if ($curl === false) {

            throw new RuntimeException(
                'Unable to initialize cURL.'
            );
        }

        $json =
            json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            );

        if ($json === false) {

            curl_close($curl);

            throw new RuntimeException(
                'Unable to encode Gemini request.'
            );
        }

        curl_setopt_array(
            $curl,
            [
                CURLOPT_URL =>
                    $url,

                CURLOPT_POST =>
                    true,

                CURLOPT_RETURNTRANSFER =>
                    true,

                CURLOPT_CONNECTTIMEOUT =>
                    10,

                CURLOPT_TIMEOUT =>
                    $timeout,

                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],

                CURLOPT_POSTFIELDS =>
                    $json,
            ]
        );

        $body =
            curl_exec($curl);

        $curlError =
            curl_error($curl);

        $status =
            (int)curl_getinfo(
                $curl,
                CURLINFO_HTTP_CODE
            );

        curl_close($curl);

        if ($body === false) {

            throw new RuntimeException(
                $curlError !== ''
                    ? $curlError
                    : 'Gemini request failed.'
            );
        }

        $decoded =
            json_decode(
                (string)$body,
                true
            );

        if (!is_array($decoded)) {

            throw new RuntimeException(
                'Gemini returned an invalid response.'
            );
        }

        return [
            'status' =>
                $status,

            'data' =>
                $decoded,
        ];
    }
}


/*
|--------------------------------------------------------------------------
| EXTRACT GEMINI TEXT
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_extract_gemini_text')) {

    function bot_extract_gemini_text(
        array $response
    ): ?string {

        $candidates =
            $response['candidates']
            ?? [];

        if (
            !is_array($candidates) ||
            !$candidates
        ) {
            return null;
        }

        foreach ($candidates as $candidate) {

            if (!is_array($candidate)) {
                continue;
            }

            $parts =
                $candidate['content']['parts']
                ?? [];

            if (!is_array($parts)) {
                continue;
            }

            $texts = [];

            foreach ($parts as $part) {

                if (!is_array($part)) {
                    continue;
                }

                $text =
                    trim(
                        (string)(
                            $part['text']
                            ?? ''
                        )
                    );

                if ($text !== '') {
                    $texts[] = $text;
                }
            }

            if ($texts) {

                return trim(
                    implode(
                        "\n",
                        $texts
                    )
                );
            }
        }

        return null;
    }
}


/*
|--------------------------------------------------------------------------
| GEMINI ANSWER
|--------------------------------------------------------------------------
*/

if (!function_exists('bot_gemini_answer')) {

    function bot_gemini_answer(
        PDO $pdo,
        int $conversationId,
        string $question
    ): ?string {

        $question =
            trim($question);

        if ($question === '') {
            return null;
        }

        /*
        |--------------------------------------------------------------------------
        | API KEY
        |--------------------------------------------------------------------------
        */

        $apiKey =
            trim(
                (string)(
                    bot_env(
                        'GEMINI_API_KEY',
                        ''
                    )
                    ?? ''
                )
            );

        if ($apiKey === '') {

            error_log(
                'Parish Assistant: GEMINI_API_KEY is missing.'
            );

            return null;
        }


        /*
        |--------------------------------------------------------------------------
        | MODEL
        |--------------------------------------------------------------------------
        */

        $model =
            trim(
                (string)(
                    bot_env(
                        'GEMINI_MODEL',
                        'gemini-2.5-flash'
                    )
                    ?? ''
                )
            );

        if ($model === '') {

            $model =
                'gemini-2.5-flash';
        }


        /*
        |--------------------------------------------------------------------------
        | PROMPT
        |--------------------------------------------------------------------------
        */

        $prompt =
            bot_build_prompt(
                $pdo,
                $conversationId,
                $question
            );


        /*
        |--------------------------------------------------------------------------
        | GEMINI URL
        |--------------------------------------------------------------------------
        */

        $url =
            'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key='
            . rawurlencode($apiKey);


        /*
        |--------------------------------------------------------------------------
        | REQUEST PAYLOAD
        |--------------------------------------------------------------------------
        */

        $payload = [

            'contents' => [

                [
                    'role' =>
                        'user',

                    'parts' => [

                        [
                            'text' =>
                                $prompt,
                        ],

                    ],
                ],

            ],

            'generationConfig' => [

                /*
                 * Lower temperature helps keep
                 * parish information consistent.
                 */

                'temperature' =>
                    0.35,

                'topP' =>
                    0.9,

                'maxOutputTokens' =>
                    700,
            ],
        ];


        /*
        |--------------------------------------------------------------------------
        | REQUEST
        |--------------------------------------------------------------------------
        */

        try {

            $result =
                bot_http_post(
                    $url,
                    $payload,
                    25
                );

        } catch (Throwable $e) {

            error_log(
                'Gemini request error: ' .
                $e->getMessage()
            );

            return null;
        }


        /*
        |--------------------------------------------------------------------------
        | HTTP ERROR
        |--------------------------------------------------------------------------
        */

        if (
            (int)$result['status'] < 200 ||
            (int)$result['status'] >= 300
        ) {

            $errorMessage =
                trim(
                    (string)(
                        $result['data']
                            ['error']
                            ['message']
                        ?? ''
                    )
                );

            error_log(
                'Gemini API HTTP '
                . (int)$result['status']
                . ': '
                . (
                    $errorMessage !== ''
                        ? $errorMessage
                        : 'Unknown Gemini API error.'
                )
            );

            return null;
        }


        /*
        |--------------------------------------------------------------------------
        | EXTRACT ANSWER
        |--------------------------------------------------------------------------
        */

        $answer =
            bot_extract_gemini_text(
                $result['data']
            );

        if (
            !is_string($answer) ||
            trim($answer) === ''
        ) {

            error_log(
                'Gemini returned no usable text.'
            );

            return null;
        }

        /*
         * Keep responses reasonably sized
         * for the chat interface.
         */

        $answer =
            mb_substr(
                trim($answer),
                0,
                6000
            );

        return $answer;
    }
}