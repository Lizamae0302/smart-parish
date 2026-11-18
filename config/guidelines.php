<?php
declare(strict_types=1);

/**
 * Categories shown in both the admin and parishioner/public pages.
 * key => label
 */
function guideline_categories(): array
{
    return [
        'general'        => 'General Parish Rules',
        'appointments'   => 'Appointments & Cancellations',
        'baptism'        => 'Baptism',
        'wedding'        => 'Wedding',
        'mass_intention' => 'Mass Intention',
        'blessing'       => 'Blessing',
        'resource'       => 'Resource Reservation',
        'certificate'    => 'Certificate Requests',
        'payment'        => 'Payments & Offerings',
    ];
}


/**
 * Creates the guidelines table if it doesn't exist.
 * Safe to call on every request.
 */
function guideline_setup(PDO $pdo): void
{
    static $done = false;

    if ($done) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS guidelines (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(150) NOT NULL,
            category VARCHAR(40) NOT NULL,
            body TEXT NOT NULL,
            status ENUM('draft','published') NOT NULL DEFAULT 'draft',
            sort_order INT NOT NULL DEFAULT 0,
            published_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_category_status (
                category,
                status,
                sort_order
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $done = true;
}


/**
 * Convert inline guideline formatting into safe HTML.
 *
 * Supported:
 *
 * **text**  = bold
 * *text*    = italic
 *
 * The text is escaped FIRST before formatting is applied,
 * so users cannot insert raw HTML or scripts.
 */
function guideline_inline_format(string $text): string
{
    /*
     * Escape HTML first for safety.
     */
    $text = htmlspecialchars(
        $text,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    /*
     * =====================================================
     * BOLD
     * =====================================================
     *
     * Example:
     *
     * **Schedule Options**
     *
     * becomes:
     *
     * <strong>Schedule Options</strong>
     */
    $text = preg_replace(
        '/\*\*(.+?)\*\*/u',
        '<strong>$1</strong>',
        $text
    ) ?? $text;


    /*
     * =====================================================
     * ITALIC
     * =====================================================
     *
     * Example:
     *
     * *Important*
     *
     * becomes:
     *
     * <em>Important</em>
     */
    $text = preg_replace(
        '/(?<!\*)\*([^*\r\n]+?)\*(?!\*)/u',
        '<em>$1</em>',
        $text
    ) ?? $text;


    return $text;
}


/**
 * Safely turns guideline text into HTML.
 *
 * Supported formatting:
 *
 * **Bold text**
 * *Italic text*
 *
 * Blank lines separate paragraphs.
 *
 * Lines starting with:
 *
 * - Item
 * * Item
 * • Item
 *
 * become bullet-list items.
 */
function guideline_render(string $text): string
{
    $out = '';
    $inList = false;

    /*
     * Split the guideline into individual lines.
     */
    $lines = preg_split(
        '/\R/u',
        trim($text)
    ) ?: [];


    foreach ($lines as $line) {

        $line = trim($line);


        /*
         * =====================================================
         * EMPTY LINE
         * =====================================================
         *
         * Blank lines separate paragraphs and close lists.
         */
        if ($line === '') {

            if ($inList) {
                $out .= '</ul>';
                $inList = false;
            }

            continue;
        }


        /*
         * =====================================================
         * BULLET LIST
         * =====================================================
         *
         * These will work:
         *
         * - Requirement one
         * - Requirement two
         *
         * * Requirement one
         *
         * • Requirement one
         */
        if (
            preg_match(
                '/^(?:[-*•])\s+(.+)$/u',
                $line,
                $matches
            )
        ) {

            /*
             * Start the list if we are not already inside one.
             */
            if (!$inList) {
                $out .= '<ul>';
                $inList = true;
            }


            /*
             * Apply bold / italic formatting inside
             * the bullet item as well.
             */
            $out .= '<li>'
                . guideline_inline_format($matches[1])
                . '</li>';

            continue;
        }


        /*
         * =====================================================
         * NORMAL PARAGRAPH
         * =====================================================
         */

        if ($inList) {
            $out .= '</ul>';
            $inList = false;
        }


        /*
         * Convert the line into a paragraph while preserving
         * bold and italic formatting.
         */
        $out .= '<p>'
            . guideline_inline_format($line)
            . '</p>';
    }


    /*
     * If the guideline ended while still inside a list,
     * close the list.
     */
    if ($inList) {
        $out .= '</ul>';
    }


    return $out;
}