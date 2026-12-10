<?php
declare(strict_types=1);

/**
 * Itemized estimate of the hall cost. Server-side copy of the Payment Summary
 * rules shown in the booking form, so the saved values cannot be tampered with.
 * Returns an empty array for resources that have no known pricing rules.
 *
 * Keep these rates in sync with updatePaymentSummary() in both resources.php pages.
 *
 * @return array<int, array{label:string, amount:float}>
 */
function resource_estimate_hall_breakdown(string $resourceName, float $hours, int $chairs, int $tables): array
{
    $name   = strtolower($resourceName);
    $chairs = max(0, min(1000, $chairs));
    $tables = max(0, min(1000, $tables));
    $hours  = max(0.0, $hours);
    $items  = [];

    $add = function (string $label, float $amount) use (&$items): void {
        if ($amount > 0) {
            $items[] = ['label' => $label, 'amount' => round($amount, 2)];
        }
    };

    // 4th floor / Open Hall
    if (str_contains($name, '4th') || str_contains($name, '4f') || str_contains($name, 'open hall')) {
        $add('Preparation (2 hours)', 300);
        $add('Hall use (' . rtrim(rtrim(number_format($hours, 2), '0'), '.') . ' hr × ₱1,500)', $hours * 1500);
        $add('Sound system', 1500);
        $add("Chairs ($chairs × ₱10)", $chairs * 10);
        $add("Tables ($tables × ₱50)", $tables * 50);
        $add('Cleaning', 1000);

    // 2nd floor / Social Hall
    } elseif (str_contains($name, '2nd') || str_contains($name, '2f') || str_contains($name, 'social hall')) {
        $extraHours = max(0, (int)ceil($hours - 3));
        $add('Preparation (2 hours)', 500);
        $add('Hall use (up to 3 hours)', 5000);
        $add("Additional hours ($extraHours × ₱1,000)", $extraHours * 1000);
        $add('Sound system', 1500);
        $add("Chairs ($chairs × ₱10)", $chairs * 10);
        $add("Tables ($tables × ₱50)", $tables * 50);
        $add('Cleaning', 1000);
    }

    return $items;
}

/**
 * Estimated total hall cost (sum of the itemized breakdown).
 * Returns 0.0 for resources that have no known pricing rules.
 */
function resource_estimate_hall_total(string $resourceName, float $hours, int $chairs, int $tables): float
{
    return round(
        array_sum(array_column(resource_estimate_hall_breakdown($resourceName, $hours, $chairs, $tables), 'amount')),
        2
    );
}