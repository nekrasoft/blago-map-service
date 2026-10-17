<?php
require __DIR__.'/pickup_delivery_test.php';
require dirname(__DIR__).'/trip_pickup.php';
foreach (["report_type TEXT DEFAULT 'bunker'", 'trips_count INT', 'trip_volume_m3 NUMERIC', 'district TEXT', 'address TEXT', 'cash_income NUMERIC'] as $column) {
    $pdo->exec('ALTER TABLE bunker_pickup_reports ADD COLUMN '.$column);
}
$pdo->exec("ALTER TABLE counterparties ADD COLUMN short_name TEXT;
ALTER TABLE counterparties ADD COLUMN name TEXT;
ALTER TABLE counterparties ADD COLUMN operation_type TEXT;
UPDATE counterparties SET short_name='Клиент',name='Клиент',operation_type='trip_removal' WHERE id=1;");
$trip = ['reportType' => 'trip', 'submissionKey' => '32345678-1234-1234-1234-123456789abc',
    'counterpartyId' => 1, 'tripsCount' => 2, 'tripVolumeM3' => '60', 'district' => 'Знак', 'address' => 'Адрес',
    'driverSource' => 'telegram', 'driverUserId' => '42', 'driverName' => 'Водитель',
    'sheetRow' => ['Дата' => '16.10.2026', 'Объект' => '2', 'Контрагент' => 'Клиент']];
$files = [['kind' => 'site_photo', 'fileToken' => null, 'fileName' => 'body.jpg', 'contentType' => 'image/jpeg',
    'fileSize' => 3, 'sha256' => hash('sha256', 'jpg'), 'data' => 'jpg']];
$result = createPickupReport($pdo, $trip, $files);
check(createPickupReport($pdo, $trip, $files)['id'] === $result['id'], 'Trip retry must reuse report');
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_reports')->fetchColumn() == 2, 'Trip retry does not duplicate');
$row = $pdo->query("SELECT * FROM bunker_pickup_reports WHERE report_type='trip'")->fetch();
check($row['trips_count'] == 2 && $row['trip_volume_m3'] == 60 && $row['district'] === 'Знак', 'Trip details retained');
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_items WHERE report_id='.$result['id'])->fetchColumn() == 0, 'Trip has no bunker items');
check($pdo->query('SELECT executed_at FROM bunker_fill_requests WHERE id=2')->fetchColumn() === null, 'Trip must not complete bunker request');
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_files WHERE report_id='.$result['id'])->fetchColumn() == 1, 'Trip photo stored');
$job = claimPickupDelivery($pdo)['job'];
check($job['id'] === $result['id'], 'Trip uses shared queue');
acknowledgePickupDelivery($pdo, ['id' => $job['id'], 'token' => $job['token'], 'sent' => true]);
check(claimPickupDelivery($pdo)['job'] === null, 'Trip delivered once');
foreach (['counterpartyId' => 999, 'tripsCount' => 0, 'tripVolumeM3' => -1, 'address' => ''] as $field => $value) {
    $bad = array_replace($trip, [$field => $value, 'submissionKey' => '42345678-1234-1234-1234-123456789abc']);
    try { createPickupReport($pdo, $bad, []); throw new RuntimeException('Expected validation failure: '.$field); }
    catch (InvalidArgumentException $expected) {}
}
foreach (['Объём, м³' => '36', 'Единица тарифа' => 'invalid'] as $field => $value) {
    $bad = array_replace($trip, ['submissionKey' => '62345678-1234-1234-1234-123456789abc']);
    $bad['sheetRow'] = array_replace($trip['sheetRow'], ['Единица тарифа' => 'м³', 'Объём, м³' => '60', $field => $value]);
    try { createPickupReport($pdo, $bad, []); throw new RuntimeException('Expected tariff validation failure'); }
    catch (InvalidArgumentException $expected) {}
}
$pdo->exec("CREATE TRIGGER fail_trip_file BEFORE INSERT ON bunker_pickup_files BEGIN SELECT RAISE(ABORT,'upload failed'); END;");
$broken = array_replace($trip, ['submissionKey' => '52345678-1234-1234-1234-123456789abc']);
try { createPickupReport($pdo, $broken, $files); throw new RuntimeException('Expected storage failure'); } catch (PDOException $expected) {}
check($pdo->query('SELECT COUNT(*) FROM bunker_pickup_reports')->fetchColumn() == 2, 'Failed file rolls back trip and outbox');
echo "Trip persistence, validation, files and shared delivery tests: OK\n";
