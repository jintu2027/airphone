<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Database.php';
use Airphone\Database;

if (PHP_SAPI !== 'cli' || $argc !== 6) {
    fwrite(STDERR,"Usage: php backend/bin/credit_wallet.php TENANT_ID CHAT_ID TELEGRAM_USER_ID AMOUNT REASON\n");
    exit(2);
}
[$script,$tenant,$chat,$user,$amount,$reason]=$argv;
if (!ctype_digit($tenant) || !preg_match('/^-?[0-9]{1,20}$/',$chat) || !preg_match('/^[0-9]{1,20}$/',$user) || !preg_match('/^(0|[1-9][0-9]{0,8})(\.[0-9]{1,4})?$/',$amount) || trim($reason)==='') {
    fwrite(STDERR,"Invalid arguments.\n"); exit(2);
}
$parts=explode('.',$amount); $units=((int)$parts[0])*10000+(int)str_pad($parts[1]??'',4,'0');
if ($units<1) { fwrite(STDERR,"Amount must be positive.\n"); exit(2); }
$decimal=intdiv($units,10000).'.'.str_pad((string)($units%10000),4,'0',STR_PAD_LEFT);
$db=Database::connect(); $db->beginTransaction();
try {
    $q=$db->prepare('INSERT IGNORE INTO user_wallets (tenant_id,chat_id,telegram_user_id,available,frozen,created_at,updated_at) VALUES (?,?,?,0,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
    $q->execute([(int)$tenant,$chat,$user]);
    $q=$db->prepare('SELECT id FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=? FOR UPDATE');
    $q->execute([(int)$tenant,$chat,$user]); $wallet=$q->fetch();
    if (!$wallet) throw new RuntimeException('Wallet not found');
    $q=$db->prepare('UPDATE user_wallets SET available=available+?,updated_at=UTC_TIMESTAMP() WHERE id=?');
    $q->execute([$decimal,$wallet['id']]);
    $key='operator-credit:'.bin2hex(random_bytes(16));
    $q=$db->prepare("INSERT INTO ledger_entries (tenant_id,wallet_id,entry_type,available_delta,frozen_delta,reference_type,reference_id,idempotency_key,created_at) VALUES (?,?,'operator_credit',?,0,'operator',0,?,UTC_TIMESTAMP())");
    $q->execute([(int)$tenant,$wallet['id'],$decimal,$key]);
    $db->commit();
    echo "Credited {$decimal} U to tenant={$tenant}, chat={$chat}, user={$user}. Reason: {$reason}\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR,$e->getMessage()."\n"); exit(1);
}
