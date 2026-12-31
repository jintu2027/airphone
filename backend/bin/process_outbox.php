<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Database.php';
require dirname(__DIR__).'/src/TelegramBot.php';

use Airphone\Database;
use Airphone\TelegramBot;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$db=null;
try {
    $db=Database::connect();
    $db->exec("UPDATE telegram_outbox SET status='unknown',last_error='Worker lease expired; delivery outcome is unknown',updated_at=UTC_TIMESTAMP() WHERE status='sending' AND updated_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE");

    $db->beginTransaction();
    $q=$db->query("SELECT * FROM telegram_outbox WHERE status='pending' AND available_at<=UTC_TIMESTAMP() ORDER BY id LIMIT 50 FOR UPDATE SKIP LOCKED");
    $rows=$q->fetchAll();
    foreach ($rows as $row) {
        $u=$db->prepare("UPDATE telegram_outbox SET status='sending',attempts=attempts+1,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'");
        $u->execute([(int)$row['id']]);
    }
    $db->commit();

    foreach ($rows as $row) {
        try {
            $q=$db->prepare("SELECT * FROM telegram_bots WHERE id=? LIMIT 1");
            $q->execute([(int)$row['bot_id']]);
            $bot=$q->fetch();
            if (!$bot) throw new RuntimeException('Bot record not found');
            $payload=json_decode((string)$row['payload'],true,512,JSON_THROW_ON_ERROR);
            (new TelegramBot($db,$bot))->deliverOutbox((string)$row['method'],$payload);
            $q=$db->prepare("UPDATE telegram_outbox SET status='sent',sent_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP(),last_error=NULL WHERE id=? AND status='sending'");
            $q->execute([(int)$row['id']]);
        } catch (Throwable $e) {
            $state=str_contains($e->getMessage(),'Telegram API rejected request') ? 'failed' : 'unknown';
            $q=$db->prepare("UPDATE telegram_outbox SET status=?,last_error=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status='sending'");
            $q->execute([$state,substr($e->getMessage(),0,1000),(int)$row['id']]);
        }
    }
    echo "Processed ".count($rows)." outbox message(s).\n";
} catch (Throwable $e) {
    if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
