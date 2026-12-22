<?php
require __DIR__.'/pickup_delivery_test.php';
require dirname(__DIR__).'/work_counterparty_delivery.php';
$pdo = new PickupTestDatabase();
$pdo->exec("CREATE TABLE work_counterparty_changes(id INTEGER PRIMARY KEY, work_id INT, report_id INT, to_counterparty_id INT,
 from_name TEXT, to_name TEXT, from_row_hash TEXT, to_row_hash TEXT, financial_snapshot TEXT, status TEXT, delivery_token TEXT, next_attempt_at TEXT, delivered_at TEXT, error TEXT);
CREATE TABLE works(id INTEGER PRIMARY KEY, pickup_submission_key TEXT, counterparty_name TEXT, sheet_row_hash TEXT UNIQUE,
 invoice_id INT, volume_sync_pending INT, volume NUMERIC, tariff NUMERIC, revenue NUMERIC, invoice_review_required INT);
CREATE TABLE bunker_pickup_reports(id INTEGER PRIMARY KEY, submission_key TEXT, sheets_status TEXT, counterparty_id INT, contractor TEXT, sheet_row TEXT);
INSERT INTO works VALUES(1,'key','Old','oldhash',510,1,8,NULL,11000,1);
INSERT INTO bunker_pickup_reports VALUES(2,'key','sent',2,'Old','{\"Контрагент\":\"Old\"}');
INSERT INTO work_counterparty_changes VALUES(1,1,2,70,'Old','New','oldhash',NULL,'{\"revenue\":\"11000\",\"tariff\":null}','pending',NULL,'2000-01-01',NULL,NULL);");
$job = claimWorkCounterpartyChange($pdo)['job'];
check($job['submissionKey'] === 'key', 'Marker identifies the original report');
acknowledgeWorkCounterpartyChange($pdo, ['id'=>1,'token'=>'stale','sent'=>true,'rowHash'=>str_repeat('a',64)]);
check($pdo->query('SELECT volume_sync_pending FROM works')->fetchColumn() == 1, 'Stale ACK does not unlock work');
acknowledgeWorkCounterpartyChange($pdo, ['id'=>1,'token'=>$job['token'],'sent'=>false,'error'=>'Conflict']);
check($pdo->query('SELECT status FROM work_counterparty_changes')->fetchColumn() === 'retry', 'Delivery failure is retryable');
$pdo->exec("UPDATE work_counterparty_changes SET next_attempt_at='2000-01-01'");
$job = claimWorkCounterpartyChange($pdo)['job'];
$ack = ['id'=>1,'token'=>$job['token'],'sent'=>true,'rowHash'=>str_repeat('a',64)];
acknowledgeWorkCounterpartyChange($pdo, $ack);
acknowledgeWorkCounterpartyChange($pdo, $ack);
$work = $pdo->query('SELECT * FROM works')->fetch();
$report = $pdo->query('SELECT * FROM bunker_pickup_reports')->fetch();
check($work['counterparty_name'] === 'New' && $report['contractor'] === 'New' && $report['counterparty_id'] == 70, 'Work and report change together');
check(! $work['volume_sync_pending'] && $work['invoice_id'] == 510 && $work['invoice_review_required'], 'Invoice remains linked and marked for review');
check($work['revenue'] == 11000 && $work['volume'] == 8 && $work['tariff'] === null, 'Financial snapshot stays unchanged');
check($pdo->query('SELECT COUNT(*) FROM works')->fetchColumn() == 1, 'No duplicate works');
check(claimWorkCounterpartyChange($pdo)['job'] === null, 'Delivered changes are not claimed again');
$pdo->exec("INSERT INTO works VALUES(2,NULL,'Old','ordinaryhash',NULL,1,8,NULL,12000,0);
INSERT INTO work_counterparty_changes VALUES(2,2,NULL,70,'Old','New','ordinaryhash',NULL,'{\"revenue\":\"12000\",\"tariff\":null}','pending',NULL,'2000-01-01',NULL,NULL)");
$job = claimWorkCounterpartyChange($pdo)['job'];
check($job['submissionKey'] === null, 'Ordinary work is located by its original hash');
acknowledgeWorkCounterpartyChange($pdo, ['id'=>2,'token'=>$job['token'],'sent'=>true,'rowHash'=>str_repeat('b',64)]);
check($pdo->query('SELECT counterparty_name FROM works WHERE id=2')->fetchColumn() === 'New', 'Ordinary work can be reassigned');
echo "Counterparty delivery tests passed\n";
