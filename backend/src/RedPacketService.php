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
        return intdiv($units, 10000) . '.' . str_pad((string)($units % 10000), 4, '0', STR_PAD_LEFT);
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
    public function create(int $tenantId, string $chatId, string $telegramUserId, string $amount, int $count, ?string $idempotencyKey = null): int {
        $total = $this->units($amount);
        if ($total < 1) throw new RuntimeException('金额必须大于0');
        if ($count < 1 || $count > 100 || $total < $count) throw new RuntimeException('份数必须为1至100，且每份至少0.0001 U');
        $this->db->beginTransaction();
        try {
            if ($idempotencyKey !== null) {
                $q=$this->db->prepare('SELECT id FROM red_packets WHERE tenant_id=? AND idempotency_key=? LIMIT 1');
                $q->execute([$tenantId,$idempotencyKey]);
                $existing=$q->fetch();
                if ($existing) { $this->db->commit(); return (int)$existing['id']; }
            }
            $q=$this->db->prepare('SELECT id, available FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=? FOR UPDATE');
            $q->execute([$tenantId,$chatId,$telegramUserId]); $wallet=$q->fetch();
            if (!$wallet || $this->units((string)$wallet['available']) < $total) throw new RuntimeException('U余额不足');
            $q=$this->db->prepare("INSERT INTO red_packets (tenant_id,chat_id,owner_telegram_user_id,total_amount,remaining_amount,total_count,remaining_count,status,idempotency_key,created_at) VALUES (?,?,?,?,?,?,?,'active',?,UTC_TIMESTAMP())");
            $q->execute([$tenantId,$chatId,$telegramUserId,$this->decimal($total),$this->decimal($total),$count,$count,$idempotencyKey]);
            $packetId=(int)$this->db->lastInsertId();
            $q=$this->db->prepare('UPDATE user_wallets SET available=available-?, frozen=frozen+?, updated_at=UTC_TIMESTAMP() WHERE id=?');
            $q->execute([$this->decimal($total),$this->decimal($total),$wallet['id']]);
            $this->ledger($tenantId,$wallet['id'],'redpacket_freeze',-$total,$total,'redpacket',$packetId,'freeze:'.$packetId);
            $this->db->commit();
            return $packetId;
        } catch (\Throwable $e) { if($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
    public function claim(int $tenantId, int $packetId, string $chatId, string $claimerId): string {
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT * FROM red_packets WHERE id=? AND tenant_id=? AND chat_id=? FOR UPDATE');
            $q->execute([$packetId,$tenantId,$chatId]); $p=$q->fetch();
            if (!$p || $p['status']!=='active' || (int)$p['remaining_count']<1) throw new RuntimeException('红包已结束');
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
            $q=$this->db->prepare('INSERT INTO red_packet_claims (red_packet_id,tenant_id,telegram_user_id,amount,claimed_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([$packetId,$tenantId,$claimerId,$this->decimal($amount)]);
            $newRemaining=$remaining-$amount; $newCount=$left-1;
            $status=$newCount===0?'completed':'active';
            $q=$this->db->prepare('UPDATE red_packets SET remaining_amount=?,remaining_count=?,status=?,updated_at=UTC_TIMESTAMP() WHERE id=?');
            $q->execute([$this->decimal($newRemaining),$newCount,$status,$packetId]);
            $q=$this->db->prepare('UPDATE user_wallets SET frozen=frozen-?,updated_at=UTC_TIMESTAMP() WHERE id=?');
            $q->execute([$this->decimal($amount),$owner['id']]);
            $q=$this->db->prepare('UPDATE user_wallets SET available=available+?,updated_at=UTC_TIMESTAMP() WHERE id=?');
            $q->execute([$this->decimal($amount),$claimer['id']]);
            $this->ledger($tenantId,(int)$owner['id'],'redpacket_claim_out',0,-$amount,'redpacket',$packetId,'claim-out:'.$packetId.':'.$claimerId);
            $this->ledger($tenantId,(int)$claimer['id'],'redpacket_claim_in',$amount,0,'redpacket',$packetId,'claim-in:'.$packetId.':'.$claimerId);
            $this->db->commit();
            return $this->decimal($amount);
        } catch (\Throwable $e) { if($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
    private function wallet(int $tenantId,string $chatId,string $userId,bool $lock): array {
        $q=$this->db->prepare('INSERT IGNORE INTO user_wallets (tenant_id,chat_id,telegram_user_id,available,frozen,created_at,updated_at) VALUES (?,?,?,0,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
        $q->execute([$tenantId,$chatId,$userId]);
        $q=$this->db->prepare('SELECT id,available,frozen FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$tenantId,$chatId,$userId]); return $q->fetch() ?: throw new RuntimeException('钱包不存在');
    }
    private function ledger(int $tenantId,int $walletId,string $type,int $availableDelta,int $frozenDelta,string $refType,int $refId,string $key): void {
        $q=$this->db->prepare('INSERT INTO ledger_entries (tenant_id,wallet_id,entry_type,available_delta,frozen_delta,reference_type,reference_id,idempotency_key,created_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$tenantId,$walletId,$type,$this->decimal($availableDelta),$this->decimal($frozenDelta),$refType,$refId,$key]);
    }
}
