<?php
declare(strict_types=1);

namespace Airphone;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class AutoRedPacketService
{
    public function __construct(private PDO $db, private RedPacketService $redPackets) {}

    public function authorize(
        int $tenantId,
        string $chatId,
        string $userId,
        string $singleLimit,
        string $dailyBudget,
        string $totalBudget,
        string $timezone = 'UTC',
    ): void {
        $single = $this->units($singleLimit);
        $daily = $this->units($dailyBudget);
        $total = $this->units($totalBudget);
        $this->assertTimezone($timezone);
        if ($single < 1 || $daily < $single || $total < $daily) {
            throw new RuntimeException('预算必须满足：单笔上限大于0、每日预算不低于单笔上限、总预算不低于每日预算。');
        }

        $group = $this->group($tenantId, $chatId);
        if (!$group) throw new RuntimeException('群组未绑定或已停用，无法授权自动红包。');

        $this->beginUnit();
        try {
            $this->assertTenantActive($tenantId);
            $lock = $this->lockClause();
            $q = $this->db->prepare('SELECT * FROM auto_red_packet_authorizations WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.$lock);
            $q->execute([$tenantId, $chatId, $userId]);
            $existing = $q->fetch();
            $today = $this->localDate($timezone);

            if ($existing) {
                if ($this->units((string) $existing['total_spent']) > $total) {
                    throw new RuntimeException('新总预算不能低于此授权已累计使用的预算。');
                }
                $dailySpent = $existing['daily_spent_date'] === $today ? (string) $existing['daily_spent'] : '0.0000';
                $q = $this->db->prepare('UPDATE auto_red_packet_authorizations SET status=\'active\',single_packet_limit=?,daily_budget=?,total_budget=?,daily_spent=?,daily_spent_date=?,timezone=?,authorized_at='.$this->nowExpression().',revoked_at=NULL,updated_at='.$this->nowExpression().' WHERE id=?');
                $q->execute([$this->decimal($single),$this->decimal($daily),$this->decimal($total),$dailySpent,$today,$timezone,$existing['id']]);
            } else {
                $q = $this->db->prepare('INSERT INTO auto_red_packet_authorizations (tenant_id,chat_id,telegram_user_id,status,single_packet_limit,daily_budget,total_budget,daily_spent,total_spent,daily_spent_date,timezone,authorized_at,created_at,updated_at) VALUES (?,?,?,\'active\',?,?,?,\'0.0000\',\'0.0000\',?,?,'.$this->nowExpression().','.$this->nowExpression().','.$this->nowExpression().')');
                $q->execute([$tenantId,$chatId,$userId,$this->decimal($single),$this->decimal($daily),$this->decimal($total),$today,$timezone]);
            }

            $this->commitUnit();
        } catch (Throwable $exception) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $exception;
        }
    }

    public function revoke(int $tenantId, string $chatId, string $userId): void
    {
        $this->beginUnit();
        try {
            $now = $this->nowExpression();
            // Keep the same row-lock order as runOne/resume (schedule -> authorization).
            // Locking authorization first here can deadlock with a worker that already
            // holds a schedule row and is waiting for this authorization row.
            $q = $this->db->prepare('SELECT id FROM auto_red_packet_schedules WHERE tenant_id=? AND chat_id=? AND owner_telegram_user_id=? AND status IN (\'active\',\'paused\') ORDER BY id'.$this->lockClause());
            $q->execute([$tenantId,$chatId,$userId]);
            $q->fetchAll(PDO::FETCH_COLUMN);
            $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='cancelled',updated_at={$now} WHERE tenant_id=? AND chat_id=? AND owner_telegram_user_id=? AND status IN ('active','paused')");
            $q->execute([$tenantId,$chatId,$userId]);
            $q = $this->db->prepare("UPDATE auto_red_packet_authorizations SET status='revoked',revoked_at={$now},updated_at={$now} WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?");
            $q->execute([$tenantId,$chatId,$userId]);
            $this->commitUnit();
        } catch (Throwable $exception) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $exception;
        }
    }

    public function schedule(
        int $tenantId,
        string $chatId,
        string $userId,
        string $amount,
        int $count,
        int $intervalMinutes,
        int $durationHours,
    ): int {
        $amountUnits = $this->units($amount);
        if ($amountUnits < 1 || $count < 1 || $count > 100 || $amountUnits < $count) {
            throw new RuntimeException('红包总金额必须大于0，份数为1至100，且每份至少0.0001 U。');
        }
        if ($intervalMinutes < 1 || $intervalMinutes > 1440 || $durationHours < 1 || $durationHours > 720 || $durationHours * 60 < $intervalMinutes) {
            throw new RuntimeException('间隔必须为1至1440分钟，有效期为1至720小时，且有效期不能短于首次间隔。');
        }

        $this->beginUnit();
        try {
            $this->assertTenantActive($tenantId);
            $this->assertScheduleQuota($tenantId);
            $lock = $this->lockClause();
            $q = $this->db->prepare('SELECT * FROM auto_red_packet_authorizations WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.$lock);
            $q->execute([$tenantId,$chatId,$userId]);
            $authorization = $q->fetch();
            if (!$authorization || $authorization['status'] !== 'active') {
                throw new RuntimeException('请先在本群明确启用自动红包授权。');
            }
            if ($amountUnits > $this->units((string) $authorization['single_packet_limit'])) {
                throw new RuntimeException('本次红包金额超过你设置的单笔上限。');
            }

            $group = $this->group($tenantId, $chatId);
            if (!$group) throw new RuntimeException('群组未绑定或已停用。');

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $next = $now->modify('+'.$intervalMinutes.' minutes');
            $expires = $now->modify('+'.$durationHours.' hours');
            $q = $this->db->prepare('INSERT INTO auto_red_packet_schedules (tenant_id,group_id,bot_id,chat_id,owner_telegram_user_id,amount,total_count,interval_minutes,timezone,next_run_at,expires_at,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,\'active\','.$this->nowExpression().','.$this->nowExpression().')');
            $q->execute([$tenantId,$group['id'],$group['bot_id'],$chatId,$userId,$this->decimal($amountUnits),$count,$intervalMinutes,$authorization['timezone'],$next->format('Y-m-d H:i:s'),$expires->format('Y-m-d H:i:s')]);
            $scheduleId = (int) $this->db->lastInsertId();
            $this->commitUnit();

            return $scheduleId;
        } catch (Throwable $exception) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $exception;
        }
    }

    public function resume(int $tenantId, int $scheduleId, string $requesterId): void
    {
        $this->beginUnit();
        try {
            // Keep scheduler/resume lock order consistent: schedule -> tenant -> authorization.
            $q = $this->db->prepare('SELECT * FROM auto_red_packet_schedules WHERE id=? AND tenant_id=?'.$this->lockClause());
            $q->execute([$scheduleId,$tenantId]);
            $schedule = $q->fetch();
            if (!$schedule || $schedule['status'] !== 'paused') throw new RuntimeException('只有暂停中的自动红包计划可以恢复。');
            if ((string) $schedule['owner_telegram_user_id'] !== $requesterId) throw new RuntimeException('只有计划发起人可以恢复自动红包计划。');
            $this->assertTenantActive($tenantId);

            $q = $this->db->prepare('SELECT status FROM auto_red_packet_authorizations WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?');
            $q->execute([$tenantId,$schedule['chat_id'],$schedule['owner_telegram_user_id']]);
            $authorization = $q->fetch();
            if (!$authorization || $authorization['status'] !== 'active') throw new RuntimeException('自动红包授权已撤销，请重新授权后再创建计划。');

            $next = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+'.(int)$schedule['interval_minutes'].' minutes');
            $now = $this->nowExpression();
            $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='active',next_run_at=?,last_error=NULL,updated_at={$now} WHERE id=?");
            $q->execute([$next->format('Y-m-d H:i:s'),$scheduleId]);
            $this->commitUnit();
        } catch (Throwable $exception) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $exception;
        }
    }

    public function runDue(int $limit = 50): int
    {
        $limit = max(1, min(200, $limit));
        $now = $this->nowExpression();
        $q = $this->db->query("SELECT schedules.id FROM auto_red_packet_schedules AS schedules INNER JOIN tenants ON tenants.id=schedules.tenant_id WHERE schedules.status='active' AND tenants.status='active' AND schedules.next_run_at<={$now} ORDER BY schedules.next_run_at,schedules.id LIMIT {$limit}");
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        $completed = 0;
        foreach ($ids as $id) {
            try {
                if ($this->runOne((int) $id)) $completed++;
            } catch (Throwable $exception) {
                $this->recordFailure((int) $id, $exception->getMessage());
            }
        }

        return $completed;
    }

    private function runOne(int $scheduleId): bool
    {
        $this->beginUnit();
        try {
            $q = $this->db->prepare('SELECT * FROM auto_red_packet_schedules WHERE id=?'.$this->lockClause());
            $q->execute([$scheduleId]);
            $schedule = $q->fetch();
            if (!$schedule || $schedule['status'] !== 'active') {
                $this->commitUnit();
                return false;
            }

            // Hold the tenant row while dispatching so suspension and automatic
            // packet creation have a deterministic transaction boundary.
            $tenantQuery = $this->db->prepare('SELECT status FROM tenants WHERE id=?'.$this->lockClause());
            $tenantQuery->execute([(int) $schedule['tenant_id']]);
            $tenant = $tenantQuery->fetch();
            if (!$tenant || $tenant['status'] !== 'active') {
                $this->commitUnit();
                return false;
            }

            $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $scheduledAt = (string) $schedule['next_run_at'];
            if (new DateTimeImmutable($scheduledAt, new DateTimeZone('UTC')) > $nowUtc) {
                $this->commitUnit();
                return false;
            }
            $expiresAt = new DateTimeImmutable((string) $schedule['expires_at'], new DateTimeZone('UTC'));
            if ($expiresAt <= $nowUtc) {
                $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='completed',updated_at=".$this->nowExpression().' WHERE id=?');
                $q->execute([$scheduleId]);
                $this->commitUnit();
                return false;
            }

            $q = $this->db->prepare('SELECT * FROM auto_red_packet_authorizations WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.$this->lockClause());
            $q->execute([(int)$schedule['tenant_id'],(string)$schedule['chat_id'],(string)$schedule['owner_telegram_user_id']]);
            $authorization = $q->fetch();
            if (!$authorization || $authorization['status'] !== 'active') {
                $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='cancelled',last_error='authorization revoked',updated_at=".$this->nowExpression().' WHERE id=?');
                $q->execute([$scheduleId]);
                $this->commitUnit();
                return false;
            }

            $timezone = (string) $authorization['timezone'];
            $today = $this->localDate($timezone);
            $dailySpent = $authorization['daily_spent_date'] === $today ? $this->units((string)$authorization['daily_spent']) : 0;
            $amount = $this->units((string)$schedule['amount']);
            $singleLimit = $this->units((string)$authorization['single_packet_limit']);
            $dailyBudget = $this->units((string)$authorization['daily_budget']);
            $totalBudget = $this->units((string)$authorization['total_budget']);
            $totalSpent = $this->units((string)$authorization['total_spent']);

            if ($amount > $singleLimit) {
                $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='paused',last_error='single packet limit reduced below scheduled amount',updated_at=".$this->nowExpression().' WHERE id=?');
                $q->execute([$scheduleId]);
                $this->commitUnit();
                return false;
            }
            if ($totalSpent + $amount > $totalBudget) {
                $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='budget_exhausted',last_error='total budget exhausted',updated_at=".$this->nowExpression().' WHERE id=?');
                $q->execute([$scheduleId]);
                $this->commitUnit();
                return false;
            }
            if ($dailySpent + $amount > $dailyBudget) {
                $nextDay = (new DateTimeImmutable('now', new DateTimeZone($timezone)))
                    ->modify('tomorrow')->setTime(0, 0)
                    ->setTimezone(new DateTimeZone('UTC'));
                $q = $this->db->prepare('UPDATE auto_red_packet_authorizations SET daily_spent=?,daily_spent_date=?,updated_at='.$this->nowExpression().' WHERE id=?');
                $q->execute([$this->decimal($dailySpent),$today,$authorization['id']]);
                $q = $this->db->prepare('UPDATE auto_red_packet_schedules SET next_run_at=?,updated_at='.$this->nowExpression().' WHERE id=?');
                $q->execute([$nextDay->format('Y-m-d H:i:s'),$scheduleId]);
                $this->commitUnit();
                return false;
            }

            $runKey = 'schedule:'.$scheduleId.':'.preg_replace('/[^0-9]/', '', $scheduledAt);
            $q = $this->db->prepare('SELECT id,status FROM auto_red_packet_runs WHERE schedule_id=? AND idempotency_key=? LIMIT 1');
            $q->execute([$scheduleId,$runKey]);
            $existingRun = $q->fetch();
            if ($existingRun && $existingRun['status'] === 'completed') {
                $this->commitUnit();
                return false;
            }

            $q = $this->db->prepare('INSERT INTO auto_red_packet_runs (schedule_id,tenant_id,idempotency_key,amount,total_count,status,created_at) VALUES (?,?,?,?,?,\'running\','.$this->nowExpression().')');
            $q->execute([$scheduleId,$schedule['tenant_id'],$runKey,$schedule['amount'],$schedule['total_count']]);
            $runId = (int) $this->db->lastInsertId();
            $packetKey = 'auto-run:'.$runId;
            $packetId = $this->redPackets->create(
                (int)$schedule['tenant_id'],
                (string)$schedule['chat_id'],
                (string)$schedule['owner_telegram_user_id'],
                (string)$schedule['amount'],
                (int)$schedule['total_count'],
                $packetKey,
            );

            $newDaily = $dailySpent + $amount;
            $newTotal = $totalSpent + $amount;
            $q = $this->db->prepare('UPDATE auto_red_packet_authorizations SET daily_spent=?,total_spent=?,daily_spent_date=?,updated_at='.$this->nowExpression().' WHERE id=?');
            $q->execute([$this->decimal($newDaily),$this->decimal($newTotal),$today,$authorization['id']]);

            $nextRun = $nowUtc->modify('+'.(int)$schedule['interval_minutes'].' minutes');
            $nextStatus = $nextRun >= $expiresAt ? 'completed' : 'active';
            $q = $this->db->prepare('UPDATE auto_red_packet_schedules SET next_run_at=?,status=?,last_error=NULL,updated_at='.$this->nowExpression().' WHERE id=?');
            $q->execute([$nextRun->format('Y-m-d H:i:s'),$nextStatus,$scheduleId]);

            $keyboard = ['inline_keyboard' => [[['text' => '🧧 领取自动红包', 'callback_data' => 'claim:'.$packetId]]]];
            $payload = [
                'chat_id' => (string) $schedule['chat_id'],
                'text' => '🧧 自动红包已发出！金额 '.$schedule['amount'].' U，'.$schedule['total_count'].' 份。',
                'reply_markup' => $keyboard,
            ];
            $q = $this->db->prepare('INSERT INTO telegram_outbox (bot_id,idempotency_key,method,payload,status,attempts,available_at,created_at,updated_at) VALUES (?,?,\'sendMessage\',?,\'pending\',0,'.$this->nowExpression().','.$this->nowExpression().','.$this->nowExpression().')');
            $q->execute([(int)$schedule['bot_id'],'auto-run:'.$runId.':message',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);

            $q = $this->db->prepare('UPDATE auto_red_packet_runs SET packet_id=?,status=\'completed\',finished_at='.$this->nowExpression().' WHERE id=?');
            $q->execute([$packetId,$runId]);
            $this->commitUnit();

            return true;
        } catch (Throwable $exception) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $exception;
        }
    }

    private function recordFailure(int $scheduleId, string $error): void
    {
        // runOne always rolls back its own transaction/savepoint before returning
        // control here. Never roll back the caller's outer Laravel transaction.
        $this->beginUnit();
        try {
            $q = $this->db->prepare('SELECT * FROM auto_red_packet_schedules WHERE id=?'.$this->lockClause());
            $q->execute([$scheduleId]);
            $schedule = $q->fetch();
            if (!$schedule || $schedule['status'] !== 'active') {
                $this->commitUnit();
                return;
            }

            $runKey = 'schedule:'.$scheduleId.':'.preg_replace('/[^0-9]/', '', (string)$schedule['next_run_at']);
            $insertIgnore = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
            $q = $this->db->prepare("{$insertIgnore} auto_red_packet_runs (schedule_id,tenant_id,idempotency_key,amount,total_count,status,error,created_at,finished_at) VALUES (?,?,?,?,?,'failed',?,".$this->nowExpression().','.$this->nowExpression().')');
            $q->execute([$scheduleId,$schedule['tenant_id'],$runKey,$schedule['amount'],$schedule['total_count'],substr($error,0,1000)]);
            $q = $this->db->prepare("UPDATE auto_red_packet_schedules SET status='paused',last_error=?,updated_at=".$this->nowExpression().' WHERE id=?');
            $q->execute([substr($error,0,1000),$scheduleId]);
            $this->commitUnit();
        } catch (Throwable $failureException) {
            if ($this->unitUsesSavepoint || $this->db->inTransaction()) $this->rollbackUnit();
            throw $failureException;
        }
    }

    private function assertScheduleQuota(int $tenantId): void
    {
        $quotaQuery = $this->db->prepare('SELECT max_auto_schedules FROM tenant_quotas WHERE tenant_id=?');
        $quotaQuery->execute([$tenantId]);
        $maximum = $quotaQuery->fetchColumn();
        if ($maximum === false || $maximum === null) {
            return;
        }

        $countQuery = $this->db->prepare("SELECT COUNT(*) FROM auto_red_packet_schedules WHERE tenant_id=? AND status IN ('active','paused')");
        $countQuery->execute([$tenantId]);
        $current = (int) $countQuery->fetchColumn();
        if ($current >= (int) $maximum) {
            throw new RuntimeException('租户自动红包计划数量已达到配额上限（'.$maximum.'）。');
        }
    }

    private function assertTenantActive(int $tenantId): void
    {
        $query = $this->db->prepare('SELECT status FROM tenants WHERE id=?'.$this->lockClause());
        $query->execute([$tenantId]);
        $tenant = $query->fetch();
        if (!$tenant || $tenant['status'] !== 'active') {
            throw new RuntimeException('租户已暂停或不存在，不能创建或恢复自动红包计划。');
        }
    }

    private function group(int $tenantId, string $chatId): array|false
    {
        $q = $this->db->prepare("SELECT id,bot_id FROM telegram_groups WHERE tenant_id=? AND chat_id=? AND status='active' LIMIT 1");
        $q->execute([$tenantId,$chatId]);

        return $q->fetch();
    }

    private function units(string $amount): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,4}))?$/', $amount, $matches)) {
            throw new RuntimeException('金额格式错误，最多支持4位小数，单笔不超过999999999 U。');
        }

        return ((int)$matches[1]) * 10000 + (int)str_pad($matches[2] ?? '', 4, '0');
    }

    private function decimal(int $units): string
    {
        return intdiv($units, 10000).'.'.str_pad((string)($units % 10000), 4, '0', STR_PAD_LEFT);
    }

    private function assertTimezone(string $timezone): void
    {
        try {
            new DateTimeZone($timezone);
        } catch (Throwable) {
            throw new RuntimeException('时区无效，请使用 IANA 时区，例如 UTC 或 America/Los_Angeles。');
        }
    }

    private function localDate(string $timezone): string
    {
        $this->assertTimezone($timezone);

        return (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d');
    }

    /**
     * Support both standalone PDO use and Laravel-managed outer transactions.
     * SQLite can report no active transaction for a transaction started by the
     * framework in some test/runtime configurations; in that case SAVEPOINT
     * is the safe nested-transaction primitive.
     */
    private bool $unitUsesSavepoint = false;

    private function beginUnit(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->exec('SAVEPOINT auto_red_packet_unit');
            $this->unitUsesSavepoint = true;

            return;
        }

        try {
            $this->db->beginTransaction();
            $this->unitUsesSavepoint = false;
        } catch (\PDOException $exception) {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                throw $exception;
            }

            $this->db->exec('SAVEPOINT auto_red_packet_unit');
            $this->unitUsesSavepoint = true;
        }
    }

    private function commitUnit(): void
    {
        if ($this->unitUsesSavepoint) {
            $this->db->exec('RELEASE SAVEPOINT auto_red_packet_unit');
            $this->unitUsesSavepoint = false;

            return;
        }

        $this->db->commit();
    }

    private function rollbackUnit(): void
    {
        if ($this->unitUsesSavepoint) {
            $this->db->exec('ROLLBACK TO SAVEPOINT auto_red_packet_unit');
            $this->db->exec('RELEASE SAVEPOINT auto_red_packet_unit');
            $this->unitUsesSavepoint = false;

            return;
        }

        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private function nowExpression(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'UTC_TIMESTAMP()';
    }

    private function lockClause(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
