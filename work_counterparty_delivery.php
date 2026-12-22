<?php

function claimWorkCounterpartyChange(PDO $pdo): array
{
    $pdo->beginTransaction();
    try {
        $change = $pdo->query("SELECT * FROM work_counterparty_changes
            WHERE status IN ('pending', 'retry', 'sending') AND next_attempt_at <= NOW()
            ORDER BY next_attempt_at, id LIMIT 1 FOR UPDATE")->fetch();
        if (! $change) { $pdo->commit(); return ['job' => null]; }
        $token = bin2hex(random_bytes(16));
        $pdo->prepare("UPDATE work_counterparty_changes SET status='sending', delivery_token=:token,
            next_attempt_at=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=:id")
            ->execute(['token' => $token, 'id' => $change['id']]);
        $key = null;
        if ($change['report_id']) {
            $stmt = $pdo->prepare('SELECT submission_key FROM bunker_pickup_reports WHERE id=:id');
            $stmt->execute(['id' => $change['report_id']]);
            $key = $stmt->fetchColumn();
            if (! $key) { throw new RuntimeException('Фотоотчёт не найден'); }
        }
        $pdo->commit();
        return ['job' => ['kind' => 'counterpartyChange', 'id' => (int) $change['id'], 'token' => $token,
            'submissionKey' => $key, 'fromName' => $change['from_name'], 'toName' => $change['to_name'],
            'financialSnapshot' => json_decode($change['financial_snapshot'], true, 512, JSON_THROW_ON_ERROR),
            'fromHash' => $change['from_row_hash']]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

function acknowledgeWorkCounterpartyChange(PDO $pdo, array $body): void
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM work_counterparty_changes WHERE id=:id FOR UPDATE');
        $stmt->execute(['id' => (int) ($body['id'] ?? 0)]);
        $change = $stmt->fetch();
        if (! $change || $change['status'] !== 'sending'
            || ! hash_equals((string) $change['delivery_token'], (string) ($body['token'] ?? ''))) {
            $pdo->commit(); return;
        }
        if (($body['sent'] ?? false) !== true) {
            $error = mb_substr((string) ($body['error'] ?? 'Таблица недоступна, доставка будет повторена.'), 0, 255);
            $pdo->prepare("UPDATE work_counterparty_changes SET status='retry', error=:error, delivery_token=NULL,
                next_attempt_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE id=:id")
                ->execute(['error' => $error, 'id' => $change['id']]);
            $pdo->commit(); return;
        }
        $hash = (string) ($body['rowHash'] ?? '');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash)) { throw new InvalidArgumentException('Не получен идентификатор строки таблицы'); }
        $report = null;
        if ($change['report_id']) {
            $stmt = $pdo->prepare('SELECT * FROM bunker_pickup_reports WHERE id=:id FOR UPDATE');
            $stmt->execute(['id' => $change['report_id']]); $report = $stmt->fetch();
            if (! $report || $report['sheets_status'] !== 'sent') { throw new RuntimeException('Фотоотчёт изменился во время доставки'); }
        }
        $stmt = $pdo->prepare('SELECT * FROM works WHERE id=:id FOR UPDATE');
        $stmt->execute(['id' => $change['work_id']]); $work = $stmt->fetch();
        if (! $work || ! $work['volume_sync_pending'] || $work['counterparty_name'] !== $change['from_name']
            || $work['sheet_row_hash'] !== $change['from_row_hash']) { throw new RuntimeException('Работа изменена во время доставки'); }
        if ($report) {
            $row = json_decode($report['sheet_row'], true, 512, JSON_THROW_ON_ERROR);
            if (($row['Контрагент'] ?? '') !== $change['from_name']) { throw new RuntimeException('Контрагент фотоотчёта изменился'); }
            $row['Контрагент'] = $change['to_name'];
            $snapshot = json_decode($change['financial_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            if ($snapshot['revenue'] !== null) { $row['Выручка'] = $snapshot['revenue']; }
            if ($snapshot['tariff'] !== null) { $row['Тариф на дату вывоза'] = $snapshot['tariff']; }
            $pdo->prepare('UPDATE bunker_pickup_reports SET counterparty_id=:cp, contractor=:name, sheet_row=:row WHERE id=:id')
                ->execute(['cp' => $change['to_counterparty_id'], 'name' => $change['to_name'],
                    'row' => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'id' => $report['id']]);
        }
        // Financial snapshots, invoice association and all file associations remain untouched.
        $pdo->prepare('UPDATE works SET counterparty_name=:name, sheet_row_hash=:hash, volume_sync_pending=0 WHERE id=:id')
            ->execute(['name' => $change['to_name'], 'hash' => $hash, 'id' => $work['id']]);
        $pdo->prepare("UPDATE work_counterparty_changes SET status='sent', delivered_at=NOW(), error=NULL,
            delivery_token=NULL, to_row_hash=:hash WHERE id=:id")
            ->execute(['hash' => $hash, 'id' => $change['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}
