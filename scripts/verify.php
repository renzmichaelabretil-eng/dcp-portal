<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$pdo = db();
if (($argv[1] ?? '') === '--cleanup-test') {
    $pdo->exec("DELETE FROM receipts WHERE package_type = 'Validation Test Package'");
}
$results = [
    'schools' => (int) $pdo->query('SELECT COUNT(*) FROM schools')->fetchColumn(),
    'districts' => (int) $pdo->query('SELECT COUNT(DISTINCT district) FROM schools')->fetchColumn(),
    'areas' => (int) $pdo->query("SELECT COUNT(DISTINCT area) FROM schools WHERE area <> ''")->fetchColumn(),
    'elc_receipts' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE package_type = 'E-Learning Cart (eLC)'"
    )->fetchColumn(),
    'l4t_receipts' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE package_type = 'Laptop for Teacher (L4T)' AND program_year = 2024"
    )->fetchColumn(),
    'l4t_packages' => (int) $pdo->query(
        "SELECT COALESCE(SUM(quantity),0) FROM receipts WHERE package_type = 'Laptop for Teacher (L4T)' AND program_year = 2024"
    )->fetchColumn(),
    'l4t_2025_receipts' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE package_type = 'Laptop for Teacher (L4T)' AND program_year = 2025"
    )->fetchColumn(),
    'smart_tv_2025_receipts' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE package_type = 'Smart TV Package' AND program_year = 2025"
    )->fetchColumn(),
    'schools_with_teacher_counts' => (int) $pdo->query(
        'SELECT COUNT(*) FROM schools WHERE teacher_count IS NOT NULL'
    )->fetchColumn(),
    'teacher_inventory_total' => (int) $pdo->query(
        'SELECT COALESCE(SUM(teacher_count),0) FROM schools'
    )->fetchColumn(),
    'teacher_inventory_update_dates' => (int) $pdo->query(
        'SELECT COUNT(DISTINCT teacher_count_updated_at) FROM schools WHERE teacher_count_updated_at IS NOT NULL'
    )->fetchColumn(),
    'receipt_documents' => (int) $pdo->query(
        'SELECT COUNT(*) FROM receipt_documents'
    )->fetchColumn(),
    'functionality_status_values' => (int) $pdo->query(
        'SELECT COUNT(DISTINCT functionality_status) FROM receipts'
    )->fetchColumn(),
    'missing_functionality_status' => (int) $pdo->query(
        'SELECT COUNT(*) FROM receipts WHERE functionality_status IS NULL OR TRIM(functionality_status)=""'
    )->fetchColumn(),
    'serialized_assets' => (int) $pdo->query(
        'SELECT COUNT(*) FROM receipt_assets'
    )->fetchColumn(),
    'bagacay_assets' => (int) $pdo->query(
        'SELECT COUNT(*) FROM receipt_assets a JOIN schools s ON s.id=a.school_id WHERE s.school_id="120883"'
    )->fetchColumn(),
    'bagacay_asset_value' => (int) $pdo->query(
        'SELECT COALESCE(SUM(a.acquisition_cost),0) FROM receipt_assets a JOIN schools s ON s.id=a.school_id WHERE s.school_id="120883"'
    )->fetchColumn(),
    'inventory_workbooks_uploaded' => (int) $pdo->query(
        'SELECT COUNT(*) FROM schools WHERE inventory_uploaded_at IS NOT NULL'
    )->fetchColumn(),
    'schools_awaiting_inventory_upload' => (int) $pdo->query(
        'SELECT COUNT(*) FROM schools WHERE inventory_uploaded_at IS NULL'
    )->fetchColumn(),
    'school_personnel_records' => (int) $pdo->query(
        'SELECT COUNT(*) FROM school_personnel'
    )->fetchColumn(),
    'internet_provider_records' => (int) $pdo->query(
        'SELECT COUNT(*) FROM school_internet_connections'
    )->fetchColumn(),
    'schools_with_multiple_providers' => (int) $pdo->query(
        'SELECT COUNT(*) FROM (SELECT school_id FROM school_internet_connections GROUP BY school_id HAVING COUNT(*)>1)'
    )->fetchColumn(),
    'pbbm_starlink_2025_receipts' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE program_year=2025 AND package_type='PBBM Starlink Package'"
    )->fetchColumn(),
    'pbbm_starlink_connections' => (int) $pdo->query(
        "SELECT COUNT(*) FROM school_internet_connections WHERE project_name='PBBM Starlink Package'"
    )->fetchColumn(),
    'inventory_upload_log_records' => (int) $pdo->query(
        'SELECT COUNT(*) FROM inventory_upload_log'
    )->fetchColumn(),
    'duplicate_school_ids' => (int) $pdo->query(
        'SELECT COUNT(*) FROM (SELECT school_id FROM schools GROUP BY school_id HAVING COUNT(*) > 1)'
    )->fetchColumn(),
    'invalid_receipt_years' => (int) $pdo->query(
        'SELECT COUNT(*) FROM receipts WHERE program_year < 2018'
    )->fetchColumn(),
    'duplicate_receipt_keys' => (int) $pdo->query(
        'SELECT COUNT(*) FROM (
            SELECT school_id,program_year,package_type FROM receipts
            GROUP BY school_id,program_year,package_type HAVING COUNT(*)>1
        )'
    )->fetchColumn(),
    'pending_documentation' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE status='Pending Documentation'"
    )->fetchColumn(),
    'temporary_test_records' => (int) $pdo->query(
        "SELECT COUNT(*) FROM receipts WHERE package_type = 'Validation Test Package'"
    )->fetchColumn(),
];

foreach ($results as $label => $value) {
    echo $label . '=' . $value . PHP_EOL;
}
