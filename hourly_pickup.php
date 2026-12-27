<?php

function createHourlyPickupReport($pdo, $payload, $files, $submissionKey, $submissionHash, $sheetRow)
{
    $counterpartyId = filter_var($payload['counterpartyId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $rawHours = (string) ($payload['workHours'] ?? '');
    $hours = filter_var($rawHours, FILTER_VALIDATE_FLOAT);
    $district = trim((string) ($payload['district'] ?? ''));
    $address = trim((string) ($payload['address'] ?? ''));
    $source = $payload['driverSource'] ?? null;
    $userId = trim((string) ($payload['driverUserId'] ?? ''));
    if (!$counterpartyId || !preg_match('/^\d+(?:\.\d{1,2})?$/D', $rawHours)
        || !$hours || !is_finite($hours) || $hours < 0.01 || $hours > 1000
        || $address === '' || mb_strlen($address) > 500 || mb_strlen($district) > 255
        || !in_array($source, ['telegram', 'max'], true) || $userId === '' || strlen($userId) > 64
        || $submissionKey === null || $sheetRow === null) {
        throw new InvalidArgumentException('Проверьте контрагента, площадку и количество часов');
    }
    $stmt = $pdo->prepare('SELECT id, short_name, name, operation_type FROM counterparties WHERE id = :id');
    $stmt->execute(['id' => $counterpartyId]);
    $counterparty = $stmt->fetch();
    if (!$counterparty || $counterparty['operation_type'] !== 'hourly_work') {
        throw new InvalidArgumentException('Контрагент для аренды техники не найден');
    }
    $contractor = trim((string) ($counterparty['short_name'] ?: $counterparty['name']));
    if (!is_numeric($sheetRow['Объект'] ?? null) || (float) $sheetRow['Объект'] !== (float) $hours
        || ($sheetRow['Контрагент'] ?? '') !== $contractor
        || ($sheetRow['Единица тарифа'] ?? '') !== 'ч'
        || !in_array($sheetRow['Структура'] ?? '', ['ЮЛ - Аренда техники', 'ЮЛ - Почасовая работа'], true)
        || ($sheetRow['Операция'] ?? '') !== 'Поступление по основной деятельности'
        || !empty($sheetRow['Приход']) || !empty($payload['cashIncome'])) {
        throw new InvalidArgumentException('Данные аренды техники не совпадают с расчётной строкой');
    }
    // Accept frozen reports from older bot sessions, but queue the current structure name.
    $sheetRow['Структура'] = 'ЮЛ - Аренда техники';
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO bunker_pickup_reports
             (report_type, submission_key, submission_hash, sheet_row, sheets_status, sheets_next_attempt_at,
              counterparty_id, contractor, driver_source, driver_user_id, driver_name, cleanup_status,
              waybill_required, billing_units, district, address, completed_at)
             VALUES ('hourly', :key, :hash, :row, 'pending', NOW(), :counterparty, :contractor, :source, :user, :name,
                     'not_recorded', 0, :hours, :district, :address, NOW())"
        );
        $stmt->execute([
            'key' => $submissionKey, 'hash' => $submissionHash, 'row' => json_encode($sheetRow, JSON_UNESCAPED_UNICODE),
            'counterparty' => $counterpartyId, 'contractor' => $contractor, 'source' => $source, 'user' => $userId,
            'name' => mb_substr(trim((string) ($payload['driverName'] ?? '')), 0, 255) ?: null,
            'hours' => $hours, 'district' => $district ?: null, 'address' => $address,
        ]);
        $id = (int) $pdo->lastInsertId();
        savePickupFiles($pdo, $id, $files);
        $pdo->commit();
        return ['id' => $id, 'billingUnits' => $hours, 'sheetQueued' => true];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $existing = findPickupSubmission($pdo, $submissionKey, $submissionHash);
        if ($existing !== null) {
            return $existing;
        }
        throw $e;
    }
}
