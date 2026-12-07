<?php
// includes/report-helpers.php
// Shared helpers for the admin report pages (reports.php and report-*.php).

// True for a real calendar date in YYYY-MM-DD format
function valid_ymd(string $date): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        && checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4));
}

// Reads ?from= and ?to= from the URL, falling back to the defaults.
// Invalid dates use the defaults; reversed dates are swapped. Messages go into $errors.
function report_range(string $defaultFrom, string $defaultTo, array &$errors): array {
    $from = $_GET['from'] ?? $defaultFrom;
    $to   = $_GET['to'] ?? $defaultTo;
    if (!valid_ymd($from) || !valid_ymd($to)) {
        $errors[] = 'Please enter valid dates. Showing the default period instead.';
        return [$defaultFrom, $defaultTo];
    }
    if ($from > $to) {
        $errors[] = 'The "From" date was after the "To" date, so they have been swapped.';
        return [$to, $from];
    }
    return [$from, $to];
}

// 1234.5 -> "R1,234.50"
function money(float $amount): string {
    return 'R' . number_format($amount, 2);
}

// 90 -> "1.5 h", 480 -> "8 h"
function hours(int $minutes): string {
    return rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . ' h';
}

// Percentage as a whole number, safe when the total is zero
function pct(float $part, float $total): int {
    return $total > 0 ? (int)round($part / $total * 100) : 0;
}

// Tab bar shown at the top of every report page
function report_tabs(string $active): void {
    $tabs = [
        'reports.php'              => 'Completed services',
        'report-utilisation.php'   => 'Staff utilisation',
        'report-cancellations.php' => 'Cancellations',
        'report-customers.php'     => 'Customers',
        'report-peak-times.php'    => 'Peak times',
        'report-day-sheet.php'     => 'Day sheet',
    ];
    echo '<nav class="report-tabs no-print" aria-label="Reports">';
    foreach ($tabs as $file => $label) {
        $current = $file === $active ? ' class="active" aria-current="page"' : '';
        echo '<a href="' . $file . '"' . $current . '>' . $label . '</a>';
    }
    echo '</nav>';
}

// Sends rows as a CSV download and stops the script
function send_csv(string $filename, array $header, array $rows): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $header);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}
