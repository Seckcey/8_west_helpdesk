<?php
/** Hourly managed weekly-report contact reconciliation. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

try {
    require_once __DIR__ . '/../lib/bootstrap.php';
    require_once __DIR__ . '/../lib/managed_weekly_reports.php';

    $reports = cfg('business_reports', []);
    if (!is_array($reports)) throw new BusinessReportValidationException('Invalid business report settings.');
    if (($reports['managed_clients_enrollment_enabled'] ?? false) !== true) {
        echo "managed_weekly_reports: disabled\n";
        exit(0);
    }
    $id = cfg('id_report_contacts', []);
    if (!is_array($id)) throw new BusinessReportValidationException('Invalid ID contact settings.');
    $result = managed_weekly_reports_locked_run(db(), $reports, $id);
    if (!empty($result['busy'])) {
        echo "managed_weekly_reports: lock busy\n";
        exit(0);
    }
    $clients = $result['clients'];
    unset($result['clients']);
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
    foreach ($clients as $line) echo json_encode($line, JSON_THROW_ON_ERROR) . "\n";
    exit(managed_weekly_reports_exit_code($result));
} catch (Throwable $error) {
    fwrite(STDERR, 'managed_weekly_reports: refused ' . hash('sha256', $error->getMessage()) . "\n");
    exit(1);
}
