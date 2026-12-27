<?php
require __DIR__.'/trip_pickup_test.php';
require dirname(__DIR__).'/hourly_pickup.php';
$pdo->exec('DROP TRIGGER fail_trip_file');
$pdo->exec("UPDATE counterparties SET operation_type='hourly_work' WHERE id=1");
$hourly = ['reportType' => 'hourly', 'submissionKey' => '72345678-1234-1234-1234-123456789abc',
    'counterpartyId' => 1, 'workHours' => '2.50', 'district' => 'Знак', 'address' => 'Площадка',
    'driverSource' => 'telegram', 'driverUserId' => '42', 'driverName' => 'Водитель',
    'sheetRow' => ['Дата' => '11.12.2026', 'Объект' => '2.50', 'Контрагент' => 'Клиент',
        'Структура' => 'ЮЛ - Почасовая работа', 'Операция' => 'Поступление по основной деятельности', 'Единица тарифа' => 'ч']];
$waybill = ['kind' => 'container_waybill', 'fileToken' => str_repeat('a', 64), 'fileName' => 'ticket.pdf',
    'contentType' => 'application/pdf', 'fileSize' => 3, 'sha256' => hash('sha256', 'pdf'), 'data' => 'pdf'];
$attachments = [...$files, $waybill];
$result = createPickupReport($pdo, $hourly, $attachments);
check(createPickupReport($pdo, $hourly, $attachments)['id'] === $result['id'], 'Hourly retry reuses original report');
$row = $pdo->query("SELECT * FROM bunker_pickup_reports WHERE report_type='hourly'")->fetch();
check(json_decode($row['sheet_row'], true)['Структура'] === 'ЮЛ - Аренда техники', 'Legacy bot reports are stored under the rental name');
check($row['billing_units'] == 2.5 && $row['trips_count'] === null && $row['trip_volume_m3'] === null, 'Hours have no trips or volume');
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_files WHERE report_id='.$result['id'])->fetchColumn() == 2, 'Photo and waybill saved');
$job = claimPickupDelivery($pdo)['job'];
check($job['id'] === $result['id'] && $job['row']['Единица тарифа'] === 'ч', 'Hours use shared queue');
acknowledgePickupDelivery($pdo, ['id' => $job['id'], 'token' => $job['token'], 'sent' => true]);
check(claimPickupDelivery($pdo)['job'] === null, 'Hours delivered once');
$rental = $hourly;
$rental['submissionKey'] = '92345678-1234-1234-1234-123456789abc';
$rental['sheetRow']['Структура'] = 'ЮЛ - Аренда техники';
check(createPickupReport($pdo, $rental, [])['sheetQueued'], 'Canonical rental reports are accepted');
foreach (['0', '-1', 'NaN', '1001', '2.555', '1e2'] as $hours) {
    $bad = array_replace($hourly, ['workHours' => $hours, 'submissionKey' => '82345678-1234-1234-1234-123456789abc']);
    try { createPickupReport($pdo, $bad, []); throw new RuntimeException('Expected invalid hours'); }
    catch (InvalidArgumentException $expected) {}
}
foreach (['Объект' => '3', 'Единица тарифа' => 'м³', 'Контрагент' => 'Другой', 'Структура' => 'ЮЛ - Вывоз мусора', 'Приход' => '100'] as $field => $value) {
    $bad = array_replace($hourly, ['submissionKey' => '82345678-1234-1234-1234-123456789abc']);
    $bad['sheetRow'][$field] = $value;
    try { createPickupReport($pdo, $bad, []); throw new RuntimeException('Expected mismatched sheet row'); }
    catch (InvalidArgumentException $expected) {}
}
$pdo->exec("UPDATE counterparties SET operation_type='trip_removal' WHERE id=1");
$bad = array_replace($hourly, ['submissionKey' => '82345678-1234-1234-1234-123456789abc']);
try { createPickupReport($pdo, $bad, []); throw new RuntimeException('Expected wrong counterparty type'); }
catch (InvalidArgumentException $expected) {}
$pdo->exec("UPDATE counterparties SET operation_type='hourly_work' WHERE id=1");
$pdo->exec("CREATE TRIGGER fail_hourly_file BEFORE INSERT ON bunker_pickup_files BEGIN SELECT RAISE(ABORT,'upload failed'); END;");
$count = $pdo->query('SELECT COUNT(*) FROM bunker_pickup_reports')->fetchColumn();
try { createPickupReport($pdo, $bad, $attachments); throw new RuntimeException('Expected storage failure'); }
catch (PDOException $expected) {}
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_reports')->fetchColumn() == $count, 'File failure rolls back hourly report');
echo "Hourly validation, files, retry and delivery tests: OK\n";
