<?php
declare(strict_types=1);
namespace Airphone;
use PDO;
use RuntimeException;
final class RedPacketService {
    public function __construct(private PDO $db) {}

    private function units(string $amount): int {
        if (!preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,4}))?$/', $amount, $m)) {
            throw new RuntimeException('金额格式错误，最多支持4位小数，单笔不超过999999999 U');
        }
        $fraction = str_pad($m[2] ?? '', 4, '0');
        $units = ((int)$m[1]) * 10000 + (int)$fraction;
        return $units;
    }
    private function decimal(int $units): string {
        $sign = $units < 0 ? '-' : '';
        $absolute = abs($units);
        return $sign . intdiv($absolute, 10000) . '.' . str_pad((string)($absolute % 10000), 4, '0', STR_PAD_LEFT);
    }
    private function split(int $total, int $count): array {
        if ($count < 1 || $count > 100 || $total < $count) throw new RuntimeException('红包金额不足或份数无效');
        $remaining = $total; $parts = [];
        for ($i=0; $i<$count-1; $i++) {
            $max = max(1, intdiv($remaining, ($count-$i)) * 2);
            $part = random_int(1, min($remaining-($count-$i-1), $max));
            $parts[] = $part; $remaining -= $part;
        }
        $parts[] = $remaining;
        return $parts;
    }
    public function create(int $tenantId, string $chatId, string $telegramUserId, string $amount, int $count, ?string $idempotencyKey = null, int $ttlMinutes = 1440): int {
        $total = $this->units($amount);
        if ($total < 1) throw new RuntimeException('金额必须大于0');
        if ($count < 1 || $count > 100 || $total < $count) throw new RuntimeException('份数必须为1至100，且每份至少0.0001 U');
        if ($ttlMinutes < 1 || $ttlMinutes > 10080) throw new RuntimeException('红包有效期必须为1至10080分钟');

        // Allow an outer service transaction to atomically combine packet creation
        // with automatic-packet budget reservation and Outbox insertion.
        $ownsTransaction = !$this->db->inTransaction();
        $usesSavepoint = !$ownsTransaction;
        if ($usesSavepoint) {
            $this->db->exec('SAVEPOINT red_packet_create');
        } else {
            try {
                $this->db->beginTransaction();
            } catch (\PDOException $exception) {
                if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                    throw $exception;
                }
                $this->db->exec('SAVEPOINT red_packet_create');
                $usesSavepoint = true;
                $ownsTransaction = false;
            }
        }
        try {
            // Serialize packet creation with tenant suspension so no new packet can
            // be funded after the suspension transaction has committed.
            $tenantLock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $tenantQuery = $this->db->prepare('SELECT status FROM tenants WHERE id=?'.$tenantLock);
            $tenantQuery->execute([$tenantId]);
            $tenant = $tenantQuery->fetch();
            if (!$tenant || $tenant['status'] !== 'active') {
                throw new RuntimeException('租户已暂停或不存在，不能创建新红包');
            }

            if ($idempotencyKey !== null) {
                $q=$this->db->prepare('SELECT id,chat_id,owner_telegram_user_id,total_amount,total_count FROM red_packets WHERE tenant_id=? AND idempotency_key=? LIMIT 1');
                $q->execute([$tenantId,$idempotencyKey]);
                $existing=$q->fetch();
                if ($existing) {
                    $samePayload = (string)$existing['chat_id'] === $chatId
                        && (string)$existing['owner_telegram_user_id'] === $telegramUserId
                        && $this->units((string)$existing['total_amount']) === $total
                        && (int)$existing['total_count'] === $count;
                    if (!$samePayload) {
                        throw new RuntimeException('红包幂等键已被不同的创建参数使用');
                    }
                    if ($usesSavepoint) $this->db->exec('RELEASE SAVEPOINT red_packet_create');
                    elseif ($ownsTransaction) $this->db->commit();
                    return (int)$existing['id'];
                }
            }

            $sqlite = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $lockClause = $sqlite ? '' : ' FOR UPDATE';
            $q=$this->db->prepare('SELECT id, available FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.$lockClause);
            $q->execute([$tenantId,$chatId,$telegramUserId]); $wallet=$q->fetch();
            if (!$wallet || $this->units((string)$wallet['available']) < $total) throw new RuntimeException('U余额不足');

            $nowSql = $this->nowExpression();
            $expirySql = $sqlite
                ? "datetime('now', '+' || ? || ' minutes')"
                : 'DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE)';
            $q=$this->db->prepare("INSERT INTO red_packets (tenant_id,chat_id,owner_telegram_user_id,total_amount,remaining_amount,total_count,remaining_count,status,idempotency_key,expires_at,created_at) VALUES (?,?,?,?,?,?,?,'active',?,{$expirySql},{$nowSql})");
            $q->execute([$tenantId,$chatId,$telegramUserId,$this->decimal($total),$this->decimal($total),$count,$count,$idempotencyKey,$ttlMinutes]);
            $packetId=(int)$this->db->lastInsertId();

            $q=$this->db->prepare("UPDATE user_wallets SET available=available-?, frozen=frozen+?, updated_at={$nowSql} WHERE id=?");
            $q->execute([$this->decimal($total),$this->decimal($total),$wallet['id']]);
            $this->ledger($tenantId,(int)$wallet['id'],'redpacket_freeze',-$total,$total,'redpacket',$packetId,'freeze:'.$packetId);

            if ($usesSavepoint) $this->db->exec('RELEASE SAVEPOINT red_packet_create');
            elseif ($ownsTransaction) $this->db->commit();
            return $packetId;
        } catch (\Throwable $e) {
            if ($usesSavepoint) {
                $this->db->exec('ROLLBACK TO SAVEPOINT red_packet_create');
                $this->db->exec('RELEASE SAVEPOINT red_packet_create');
            } elseif ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
    public function claim(int $tenantId, int $packetId, string $chatId, string $claimerId): string {
        $unit = $this->beginUnit();
        $transactionActive = true;
        $nowSql = $this->nowExpression();
        $lockClause = $this->lockClause();
        try {
            $q=$this->db->prepare('SELECT *, (expires_at<='.$nowSql.') AS is_expired FROM red_packets WHERE id=? AND tenant_id=? AND chat_id=?'.$lockClause);
            $q->execute([$packetId,$tenantId,$chatId]); $p=$q->fetch();
            if (!$p) throw new RuntimeException('红包不存在');
            $q=$this->db->prepare('SELECT amount FROM red_packet_claims WHERE red_packet_id=? AND telegram_user_id=? LIMIT 1');
            $q->execute([$packetId,$claimerId]);
            $existingClaim=$q->fetch();
            if ($existingClaim) { $this->commitUnit($unit); $transactionActive = false; return (string)$existingClaim['amount']; }
            if ($p['status']!=='active' || (int)$p['remaining_count']<1) throw new RuntimeException('红包已结束');
            if ((int)$p['is_expired'] === 1) {
                $this->refundPacket($p,'expired');
                $this->commitUnit($unit);
                $transactionActive = false;
                throw new RuntimeException('红包已过期，未领取金额已退回');
            }
            if ($p['owner_telegram_user_id']===$claimerId) throw new RuntimeException('不能领取自己发出的红包');
            $q=$this->db->prepare('SELECT id FROM red_packet_claims WHERE red_packet_id=? AND telegram_user_id=?');
            $q->execute([$packetId,$claimerId]); if($q->fetch()) throw new RuntimeException('你已经领取过这个红包');
            $remaining=$this->units((string)$p['remaining_amount']);
            $left=(int)$p['remaining_count'];
            $maxAllowed = $remaining - ($left - 1);
            $randomMax = min($maxAllowed, max(1, intdiv($remaining, $left) * 2));
            $amount = $left === 1 ? $remaining : random_int(1, $randomMax);
            $owner=$this->wallet($tenantId,$chatId,(string)$p['owner_telegram_user_id'],true);
            $claimer=$this->wallet($tenantId,$chatId,$claimerId,true);
            $q=$this->db->prepare('INSERT INTO red_packet_claims (red_packet_id,tenant_id,telegram_user_id,amount,claimed_at) VALUES (?,?,?,?,'.$nowSql.')');
            $q->execute([$packetId,$tenantId,$claimerId,$this->decimal($amount)]);
            $newRemaining=$remaining-$amount; $newCount=$left-1;
            $status=$newCount===0?'completed':'active';
            $candidateId=null; $candidateAmount=null;
            if ($newCount===0) {
                $q=$this->db->prepare('SELECT telegram_user_id,amount FROM red_packet_claims WHERE red_packet_id=? ORDER BY amount ASC,claimed_at ASC,id ASC LIMIT 1');
                $q->execute([$packetId]);
                $candidate=$q->fetch();
                if ($candidate) { $candidateId=(string)$candidate['telegram_user_id']; $candidateAmount=(string)$candidate['amount']; }
            }
            $q=$this->db->prepare('UPDATE red_packets SET remaining_amount=?,remaining_count=?,status=?,next_round_candidate_telegram_user_id=?,next_round_candidate_amount=?,updated_at='.$nowSql.' WHERE id=?');
            $q->execute([$this->decimal($newRemaining),$newCount,$status,$candidateId,$candidateAmount,$packetId]);
            $decimalAmount=$this->decimal($amount);
            if ($this->units((string)$owner['frozen']) < $amount) {
                throw new RuntimeException('红包领取失败：发起人冻结余额不足，需人工对账');
            }
            // The wallet row is locked on MySQL; SQLite serializes the write transaction.
            // Compare scaled integer units in PHP to avoid SQLite REAL rounding drift.
            $newFrozen = $this->decimal($this->units((string)$owner['frozen']) - $amount);
            $q=$this->db->prepare('UPDATE user_wallets SET frozen=?,updated_at='.$nowSql.' WHERE id=?');
            $q->execute([$newFrozen,$owner['id']]);
            if ($q->rowCount() !== 1) throw new RuntimeException('红包领取失败：发起人钱包更新失败');
            $q=$this->db->prepare('UPDATE user_wallets SET available=available+?,updated_at='.$nowSql.' WHERE id=?');
            $q->execute([$this->decimal($amount),$claimer['id']]);
            $this->ledger($tenantId,(int)$owner['id'],'redpacket_claim_out',0,-$amount,'redpacket',$packetId,'claim-out:'.$packetId.':'.$claimerId);
            $this->ledger($tenantId,(int)$claimer['id'],'redpacket_claim_in',$amount,0,'redpacket',$packetId,'claim-in:'.$packetId.':'.$claimerId);
            $this->commitUnit($unit);
            $transactionActive = false;
            return $this->decimal($amount);
        } catch (\Throwable $e) { if($transactionActive) $this->rollbackUnit($unit); throw $e; }
    }
    public function cancel(int $tenantId,int $packetId,string $chatId,string $requesterId): string {
        $unit = $this->beginUnit();
        $transactionActive = true;
        $nowSql = $this->nowExpression();
        $lockClause = $this->lockClause();
        try {
            $q=$this->db->prepare('SELECT *, (expires_at<='.$nowSql.') AS is_expired FROM red_packets WHERE id=? AND tenant_id=? AND chat_id=?'.$lockClause);
            $q->execute([$packetId,$tenantId,$chatId]);
            $packet=$q->fetch();
            if (!$packet) throw new RuntimeException('红包不存在');
            if ($packet['owner_telegram_user_id'] !== $requesterId) throw new RuntimeException('只有红包发起人可以撤销');
            if ($packet['status'] !== 'active') throw new RuntimeException('只有进行中的红包可以撤销');
            $refund=$this->decimal($this->units((string)$packet['remaining_amount']));
            $finalStatus=(int)$packet['is_expired']===1 ? 'expired' : 'cancelled';
            $this->refundPacket($packet,$finalStatus);
            $this->commitUnit($unit);
            $transactionActive = false;
            return $finalStatus.':'.$refund;
        } catch (\Throwable $e) {
            if ($transactionActive) $this->rollbackUnit($unit);
            throw $e;
        }
    }

    public function expireDue(int $limit = 100): int {
        $limit=max(1,min(500,$limit));
        $unit = $this->beginUnit();
        $transactionActive = true;
        try {
            $nowSql = $this->nowExpression();
            $lockSql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE SKIP LOCKED';
            $q=$this->db->query("SELECT * FROM red_packets WHERE status='active' AND expires_at<={$nowSql} ORDER BY expires_at,id LIMIT {$limit}{$lockSql}");
            $packets=$q->fetchAll();
            foreach ($packets as $packet) $this->refundPacket($packet);
            $this->commitUnit($unit);
            $transactionActive = false;
            return count($packets);
        } catch (\Throwable $e) {
            if ($transactionActive) $this->rollbackUnit($unit);
            throw $e;
        }
    }

    /** Must be called while the packet row is locked in the current transaction. */
    private function refundPacket(array $packet,string $finalStatus='expired'): void {
        $remaining=$this->units((string)$packet['remaining_amount']);
        $owner=$this->wallet((int)$packet['tenant_id'],(string)$packet['chat_id'],(string)$packet['owner_telegram_user_id'],true);
        if ($remaining > 0) {
            $nowSql = $this->nowExpression();
            $decimal=$this->decimal($remaining);
            if ($this->units((string)$owner['frozen']) < $remaining) {
                throw new RuntimeException('红包退款失败：发起人冻结余额不足，需人工对账');
            }
            // Avoid decimal-vs-binary-float comparison on SQLite; MySQL row is locked.
            $newAvailable = $this->decimal($this->units((string)$owner['available']) + $remaining);
            $newFrozen = $this->decimal($this->units((string)$owner['frozen']) - $remaining);
            $q=$this->db->prepare('UPDATE user_wallets SET available=?,frozen=?,updated_at='.$nowSql.' WHERE id=?');
            $q->execute([$newAvailable,$newFrozen,$owner['id']]);
            if ($q->rowCount() !== 1) throw new RuntimeException('红包退款失败：发起人钱包更新失败');
            $entryType=$finalStatus==='cancelled'?'redpacket_cancel_refund':'redpacket_expire_refund';
            $this->ledger((int)$packet['tenant_id'],(int)$owner['id'],$entryType,$remaining,-$remaining,'redpacket',(int)$packet['id'],($finalStatus==='cancelled'?'cancel:':'expire:').(int)$packet['id']);
        }
        $nowSql = $this->nowExpression();
        $q=$this->db->prepare("UPDATE red_packets SET remaining_amount='0.0000',remaining_count=0,status=?,updated_at={$nowSql} WHERE id=? AND status='active'");
        $q->execute([$finalStatus,(int)$packet['id']]);
    }

    private function wallet(int $tenantId,string $chatId,string $userId,bool $lock): array {
        $nowSql=$this->nowExpression();
        $sqlite=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
        $insert=$sqlite?'INSERT OR IGNORE INTO':'INSERT IGNORE INTO';
        $q=$this->db->prepare("{$insert} user_wallets (tenant_id,chat_id,telegram_user_id,available,frozen,created_at,updated_at) VALUES (?,?,?,0,0,{$nowSql},{$nowSql})");
        $q->execute([$tenantId,$chatId,$userId]);
        $lockClause=$lock && !$sqlite?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT id,available,frozen FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.$lockClause);
        $q->execute([$tenantId,$chatId,$userId]); return $q->fetch() ?: throw new RuntimeException('钱包不存在');
    }
    private function ledger(int $tenantId,int $walletId,string $type,int $availableDelta,int $frozenDelta,string $refType,int $refId,string $key): void {
        $nowSql=$this->nowExpression();
        $q=$this->db->prepare("INSERT INTO ledger_entries (tenant_id,wallet_id,entry_type,available_delta,frozen_delta,reference_type,reference_id,idempotency_key,created_at) VALUES (?,?,?,?,?,?,?,?,{$nowSql})");
        $q->execute([$tenantId,$walletId,$type,$this->decimal($availableDelta),$this->decimal($frozenDelta),$refType,$refId,$key]);
    }
    /** Start a transaction or a savepoint when Laravel already owns the connection transaction. */
    private function beginUnit(): array {
        if ($this->db->inTransaction()) {
            $this->db->exec('SAVEPOINT red_packet_unit');
            return ['owns' => false, 'savepoint' => true];
        }
        try {
            $this->db->beginTransaction();
            return ['owns' => true, 'savepoint' => false];
        } catch (\PDOException $exception) {
            // Some PDO drivers report an already-open framework transaction
            // inconsistently through inTransaction(); a savepoint is safe in
            // either case and fails cleanly when no outer transaction exists.
            try {
                $this->db->exec('SAVEPOINT red_packet_unit');
                return ['owns' => false, 'savepoint' => true];
            } catch (\Throwable) {
                throw $exception;
            }
        }
    }
    private function commitUnit(array $unit): void {
        if ($unit['savepoint']) $this->db->exec('RELEASE SAVEPOINT red_packet_unit');
        elseif ($unit['owns']) $this->db->commit();
    }
    private function rollbackUnit(array $unit): void {
        if ($unit['savepoint']) {
            $this->db->exec('ROLLBACK TO SAVEPOINT red_packet_unit');
            $this->db->exec('RELEASE SAVEPOINT red_packet_unit');
        } elseif ($unit['owns'] && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private function nowExpression(): string {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'CURRENT_TIMESTAMP':'UTC_TIMESTAMP()';
    }
    private function lockClause(): string {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
    }
}
