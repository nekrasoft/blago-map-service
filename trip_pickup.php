<?php

function createTripPickupReport($pdo, $payload, $files, $submissionKey, $submissionHash, $sheetRow)
{
    $counterpartyId = filter_var($payload['counterpartyId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $trips = filter_var($payload['tripsCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    $volume = filter_var($payload['tripVolumeM3'] ?? null, FILTER_VALIDATE_FLOAT);
    $district = trim((string) ($payload['district'] ?? ''));
    $address = trim((string) ($payload['address'] ?? ''));
    $source = $payload['driverSource'] ?? null;
    $userId = trim((string) ($payload['driverUserId'] ?? ''));
    $cash = $payload['cashIncome'] ?? null;
    if (!$counterpartyId || !$trips || !$volume || !is_finite($volume) || round($volume, 2) <= 0 || $volume > 100000
        || $address === '' || mb_strlen($address) > 500 || mb_strlen($district) > 255
        || !in_array($source, ['telegram', 'max'], true) || $userId === '' || strlen($userId) > 64
        || $submissionKey === null || $sheetRow === null) {
        throw new InvalidArgumentException('Проверьте контрагента, площадку, количество и объём ходок');
    }
    if ($cash !== null && (!is_numeric($cash) || !is_finite((float) $cash) || round((float) $cash, 2) <= 0 || (float) $cash > 9999999999.99)) {
        throw new InvalidArgumentException('Некорректная сумма наличных');
    }
    $stmt = $pdo->prepare('SELECT id, short_name, name, operation_type FROM counterparties WHERE id = :id');
    $stmt->execute(['id' => $counterpartyId]);
    $counterparty = $stmt->fetch();
    if (!$counterparty || $counterparty['operation_type'] !== 'trip_removal') {
        throw new InvalidArgumentException('Контрагент для ходок не найден');
    }
    $contractor = trim((string) ($counterparty['short_name'] ?: $counterparty['name']));
    if (mb_strtolower($contractor) === 'частник' && $cash === null) {
        throw new InvalidArgumentException('Укажите полученную наличку');
    }
    if ((int) ($sheetRow['Объект'] ?? 0) !== $trips || ($sheetRow['Контрагент'] ?? '') !== $contractor) {
        throw new InvalidArgumentException('Данные ходки не совпадают с расчётной строкой');
    }
    if (!in_array($sheetRow['Единица тарифа'] ?? '', ['', 'м³'], true)) {
        throw new InvalidArgumentException('Некорректная единица тарифа');
    }
    if (($sheetRow['Единица тарифа'] ?? '') === 'м³'
        && ($cash !== null || !is_numeric($sheetRow['Объём, м³'] ?? null)
            || round((float) $sheetRow['Объём, м³'], 2) !== round((float) $volume, 2))) {
        throw new InvalidArgumentException('Объём для расчёта не совпадает с отчётом');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO bunker_pickup_reports
             (report_type, submission_key, submission_hash, sheet_row, sheets_status, sheets_next_attempt_at,
              counterparty_id, contractor, driver_source, driver_user_id, driver_name, cleanup_status,
              waybill_required, billing_units, trips_count, trip_volume_m3, district, address, cash_income, completed_at)
             VALUES ('trip', :key, :hash, :row, 'pending', NOW(), :counterparty, :contractor, :source, :user, :name,
                     'not_recorded', 0, :units, :trips, :volume, :district, :address, :cash, NOW())"
        );
        $stmt->execute([
            'key' => $submissionKey, 'hash' => $submissionHash, 'row' => json_encode($sheetRow, JSON_UNESCAPED_UNICODE),
            'counterparty' => $counterpartyId, 'contractor' => $contractor, 'source' => $source, 'user' => $userId,
            'name' => mb_substr(trim((string) ($payload['driverName'] ?? '')), 0, 255) ?: null,
            'units' => $trips, 'trips' => $trips, 'volume' => round($volume, 2), 'district' => $district ?: null,
            'address' => $address, 'cash' => $cash === null ? null : round((float) $cash, 2),
        ]);
        $id = (int) $pdo->lastInsertId();
        savePickupFiles($pdo, $id, $files);
        $pdo->commit();
        return ['id' => $id, 'billingUnits' => $trips, 'sheetQueued' => true];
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
