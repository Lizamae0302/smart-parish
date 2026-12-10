<?php
/**
 * One-time patch: saves and shows the itemized hall charges.
 *
 * HOW TO RUN (XAMPP):
 *   1. Put this file and resource_pricing.php in your smart-parish folder
 *      (the folder that contains admin/ and config/).
 *   2. Open a terminal there and run:  php apply_hall_breakdown.php
 *      (XAMPP's php.exe is usually C:\xampp\php\php.exe)
 *   3. Run the SQL shown at the end in phpMyAdmin (database: smart_parish).
 *
 * Backups (.bak) are created first. A file is only written if EVERY expected
 * block is found; otherwise it is left untouched and the problem is reported.
 */

$root = __DIR__;
$ok = true;

function patch_file(string $path, array $pairs, string $doneMarker): bool
{
    if (!is_file($path)) { echo "MISSING: $path\n"; return false; }

    $raw  = file_get_contents($path);
    $crlf = strpos($raw, "\r\n") !== false;
    $text = str_replace("\r\n", "\n", $raw);

    if (strpos($text, $doneMarker) !== false) {
        echo "ALREADY PATCHED: $path\n";
        return true;
    }

    foreach ($pairs as $i => [$search, $replace]) {
        $count = substr_count($text, $search);
        if ($count !== 1) {
            echo "STOPPED: $path - block #" . ($i + 1) . " found $count times (expected 1). File NOT changed.\n";
            return false;
        }
        $text = str_replace($search, $replace, $text);
    }

    copy($path, $path . '.bak');
    file_put_contents($path, $crlf ? str_replace("\n", "\r\n", $text) : $text);
    echo "PATCHED: $path (backup: $path.bak)\n";
    return true;
}

/* 1) Pricing helper: replace the whole file */
$src = $root . '/resource_pricing.php';
$dst = $root . '/config/resource_pricing.php';
if (!is_file($src)) {
    echo "MISSING: $src (put resource_pricing.php next to this script)\n";
    $ok = false;
} elseif (!is_dir($root . '/config')) {
    echo "MISSING: config folder. Run this from the smart-parish folder.\n";
    $ok = false;
} else {
    if (is_file($dst)) { copy($dst, $dst . '.bak'); }
    copy($src, $dst);
    echo "WRITTEN: $dst\n";
}

/* 2) admin/resources.php: compute + save the breakdown */
$ok = patch_file($root . '/admin/resources.php', [
[
'            $hallTotal = resource_estimate_hall_total(
                (string)$resource[\'name\'],
                $eventHours,
                $chairQuantity,
                $tableQuantity
            );
            $hallTotalToStore = $hallTotal > 0
                ? number_format(max($hallTotal, (float)$amount), 2, \'.\', \'\')
                : null;',
'            $hallItems = resource_estimate_hall_breakdown(
                (string)$resource[\'name\'],
                $eventHours,
                $chairQuantity,
                $tableQuantity
            );
            $hallTotal = round(array_sum(array_column($hallItems, \'amount\')), 2);
            $hallTotalToStore = $hallTotal > 0
                ? number_format(max($hallTotal, (float)$amount), 2, \'.\', \'\')
                : null;
            $hallBreakdownJson = $hallItems
                ? json_encode($hallItems, JSON_UNESCAPED_UNICODE)
                : null;'
],
[
'celebration_type,booking_amount,hall_total_amount,appointment_date,start_time,end_time,notes,status,',
'celebration_type,booking_amount,hall_total_amount,hall_breakdown,appointment_date,start_time,end_time,notes,status,'
],
[
"VALUES (?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,'pending',?,?,'pending')",
"VALUES (?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,'pending',?,?,'pending')"
],
[
'                    $hallTotalToStore,
                    $bookingDate,',
'                    $hallTotalToStore,
                    $hallBreakdownJson,
                    $bookingDate,'
],
], '$hallBreakdownJson') && $ok;

/* 3) admin/appointments.php: show the breakdown */
$ok = patch_file($root . '/admin/appointments.php', [
[
'            data-state="<?= e($ps[\'state\']) ?>">',
'            data-state="<?= e($ps[\'state\']) ?>"
            data-breakdown="<?= e((string)($a[\'hall_breakdown\'] ?? \'\')) ?>">'
],
[
'<p class="muted" id="paymentContext"></p>',
'<p class="muted" id="paymentContext"></p>

    <div id="payItemsBox" style="display:none;margin-bottom:14px">
      <b style="display:block;margin-bottom:6px;color:#755719;font-size:12px;text-transform:uppercase;letter-spacing:.04em">Hall charges breakdown</b>
      <table class="pay-breakdown" id="payItems"></table>
    </div>'
],
[
'    $(\'payBalance\').textContent = peso(d.balance);',
'    $(\'payBalance\').textContent = peso(d.balance);

    const itemsBox = $(\'payItemsBox\'), itemsTbl = $(\'payItems\');
    itemsTbl.innerHTML = \'\';
    let items = [];
    try { items = JSON.parse(d.breakdown || \'[]\'); } catch (err) { items = []; }
    if (Array.isArray(items) && items.length) {
      const addRow = (label, value, cls) => {
        const tr = itemsTbl.insertRow();
        if (cls) tr.className = cls;
        tr.insertCell().textContent = label;
        tr.insertCell().textContent = value;
      };
      items.forEach(i => addRow(i.label, peso(i.amount)));
      const sum = items.reduce((s, i) => s + Number(i.amount || 0), 0);
      addRow(\'Estimated hall total\', peso(sum), \'total\');
      addRow(\'Less: reservation fee\', \'− \' + peso(d.base));
      itemsBox.style.display = \'\';
    } else {
      itemsBox.style.display = \'none\';
    }'
],
], 'id="payItemsBox"') && $ok;

echo "\n";
if ($ok) {
    echo "Done. Now run this in phpMyAdmin on the smart_parish database:\n\n";
    echo "  ALTER TABLE smart_parish.appointments ADD COLUMN hall_breakdown TEXT NULL;\n\n";
    echo "Then make a NEW Social Hall / Open Hall booking and open Payment summary.\n";
} else {
    echo "Some files were not patched (see messages above). Nothing was half-written.\n";
}