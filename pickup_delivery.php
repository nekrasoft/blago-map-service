<?php

function claimPickupDelivery($pdo)
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->query("SELECT id, submission_key, sheet_row, volume_revision, report_type FROM bunker_pickup_reports
            WHERE sheets_status IN ('pending', 'retry', 'sending') AND sheets_next_attempt_at <= NOW()
            ORDER BY sheets_next_attempt_at, id LIMIT 1 FOR UPDATE");
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->commit();
            return ['job' => null];
        }
        $token = bin2hex(random_bytes(16));
        $update = $pdo->prepare("UPDATE bunker_pickup_reports SET sheets_status = 'sending',
            sheets_attempts = sheets_attempts + 1, sheets_next_attempt_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE), sheets_delivery_token = :token
            WHERE id = :id");
        $update->execute(['id' => $row['id'], 'token' => $token]);
        $expectedVolume = null;
        if ((int) $row['volume_revision'] > 0) {
            $correction = $pdo->prepare('SELECT from_volume FROM bunker_pickup_volume_corrections WHERE report_id = :report AND revision = :revision');
            $correction->execute(['report' => $row['id'], 'revision' => $row['volume_revision']]);
            $expectedVolume = $correction->fetchColumn();
            if ($expectedVolume === false) { throw new RuntimeException('Не найдена история корректировки'); }
        }
        $pdo->commit();
        return ['job' => ['id' => (int) $row['id'], 'submissionKey' => $row['submission_key'],
            'row' => json_decode($row['sheet_row'], true), 'token' => $token, 'volumeRevision' => (int) $row['volume_revision'], 'expectedVolume' => $expectedVolume, 'volumeOnly' => $row['report_type'] === 'bunker']];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function acknowledgePickupDelivery($pdo, $body)
{
    $pdo->beginTransaction();
    try {
        $sent = ($body['sent'] ?? false) === true;
        $check = $pdo->prepare("SELECT * FROM bunker_pickup_reports WHERE id = :id FOR UPDATE");
        $check->execute(['id' => (int) ($body['id'] ?? 0)]);
        $report = $check->fetch();
        if (!$report || $report['sheets_status'] !== 'sending' || !hash_equals((string) $report['sheets_delivery_token'], (string) ($body['token'] ?? ''))) {
            $pdo->commit();
            return;
        }
        if ($sent && (int) $report['volume_revision'] > 0) {
            applyPickupVolumeResult($pdo, $report, $body['volumeResult'] ?? []);
        }
        $error = is_string($body['error'] ?? null) ? mb_substr(trim($body['error']), 0, 255) : '';
        $stmt = $pdo->prepare("UPDATE bunker_pickup_reports SET sheets_status = :status,
            sheets_next_attempt_at = CASE WHEN :sent THEN NULL ELSE DATE_ADD(NOW(), INTERVAL 1 MINUTE) END, sheets_error = :error, sheets_delivery_token = NULL
            WHERE id = :id AND sheets_delivery_token = :token AND sheets_status = 'sending'");
        $stmt->execute(['id' => (int) ($body['id'] ?? 0), 'token' => (string) ($body['token'] ?? ''),
            'status' => $sent ? 'sent' : 'retry', 'sent' => $sent ? 1 : 0,
            'error' => $sent ? null : ($error ?: 'Таблица временно недоступна. Доставка будет повторена автоматически.')]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}


function applyPickupVolumeResult($pdo, $report, $result)
{
    $volumeOnly = $report['report_type'] === 'bunker';
    foreach ($volumeOnly ? ['volume'] : ['volume', 'tariff', 'revenue'] as $name) {
        if (!is_numeric($result[$name] ?? null) || !is_finite((float) $result[$name]) || (float) $result[$name] <= 0) {
            throw new InvalidArgumentException('Некорректный результат корректировки');
        }
    }
    $volume = round((float) $result['volume'], 2);
    $tariff = round((float) ($result['tariff'] ?? 0), 2);
    $revenue = round((float) ($result['revenue'] ?? 0), 2);
    if ($volume > 100000 || $tariff > 9999999999.99 || $revenue > 999999999999.99
        || $volume !== round((float) $report['corrected_volume_m3'], 2) || (! $volumeOnly && $revenue !== round($volume * $tariff, 2))) {
        throw new InvalidArgumentException('Результат не совпадает с корректировкой');
    }
    $stmt = $pdo->prepare('SELECT * FROM works WHERE pickup_submission_key = :key FOR UPDATE');
    $stmt->execute(['key' => $report['submission_key']]);
    $work = $stmt->fetch();
    if (!$work) { throw new InvalidArgumentException('Не найдена работа для корректировки'); }
    if ($volumeOnly) {
        $tariff = $work['tariff'];
        $revenue = $work['revenue'];
    }
    if ($work['invoice_id'] === null && $volumeOnly) {
        $stmt = $pdo->prepare('UPDATE works SET volume = :volume, volume_sync_pending = 0 WHERE id = :id');
        $stmt->execute(['volume' => $volume, 'id' => $work['id']]);
    } elseif ($work['invoice_id'] === null) {
        $stmt = $pdo->prepare('UPDATE works SET billing_unit = \'м³\', volume = :volume, tariff = :tariff, revenue = :revenue, volume_sync_pending = 0 WHERE id = :id');
        $stmt->execute(['volume' => $volume, 'tariff' => $tariff, 'revenue' => $revenue, 'id' => $work['id']]);
    } else {
        $values = array_map(fn ($value) => $value === null ? null : number_format($value, 2, '.', ''), [$volume, $tariff, $revenue]);
        $signature = hash('sha256', implode('|', [(string) $work['invoice_id'], ...array_map(fn ($value) => $value ?? 'null', $values)]));
        $details = json_encode(['invoice_id' => $work['invoice_id'], 'volume_before' => $work['volume'],
            'volume_after' => $values[0], 'tariff_before' => $work['tariff'], 'tariff_after' => $values[1],
            'revenue_before' => $work['revenue'], 'revenue_after' => $values[2]], JSON_UNESCAPED_UNICODE);
        $stmt = $pdo->prepare('UPDATE works SET volume_sync_pending = 0, invoice_review_required = 1,
            invoice_review_signature = :signature, invoice_review_details = :details WHERE id = :id');
        $stmt->execute(['signature' => $signature, 'details' => $details, 'id' => $work['id']]);
    }
    $stmt = $pdo->prepare('UPDATE bunker_pickup_volume_corrections SET delivered_at = NOW() WHERE report_id = :report AND revision = :revision');
    $stmt->execute(['report' => $report['id'], 'revision' => $report['volume_revision']]);
}
