<?php
declare(strict_types=1);
namespace Airphone;

use PDO;
use RuntimeException;

final class TelegramBot {
    private ?int $activeUpdateId = null;
    private int $outboxSequence = 0;

    private RedPacketService $redPackets;

    public function __construct(private PDO $db, private array $bot, ?RedPacketService $redPackets = null) {
        $this->redPackets = $redPackets ?? new RedPacketService($db);
    }

    public static function authenticateWebhook(PDO $db, string $pathSecret, string $headerSecret): array {
        if ($headerSecret === '') throw new RuntimeException('Missing Telegram webhook secret');
        $q=$db->prepare("SELECT * FROM telegram_bots WHERE webhook_path_secret=? AND status='active' LIMIT 1");
        $q->execute([$pathSecret]); $bot=$q->fetch();
        if (!$bot || !hash_equals($bot['webhook_secret_hash'], hash('sha256',$headerSecret))) {
            throw new RuntimeException('Invalid Telegram webhook authentication');
        }
        return $bot;
    }

    public function handle(array $update): void {
        $updateId=(int)($update['update_id'] ?? 0);
        if ($updateId < 1) return;
        $botId=(int)$this->bot['id'];
        $nowSql = $this->nowExpression();
        $q=$this->prepareInsertIgnore("INSERT IGNORE INTO telegram_updates (bot_id,update_id,status,attempts,received_at,updated_at) VALUES (?,?, 'received',0,{$nowSql},{$nowSql})");
        $q->execute([$botId,$updateId]);

        // Reclaim a processing lease only after five minutes. The business writes below
        // are idempotent, so a Telegram retry cannot create a second packet or claim.
        $staleCondition = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "updated_at < datetime('now','-5 minutes')"
            : 'updated_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE';
        $q=$this->db->prepare("UPDATE telegram_updates SET status='processing',attempts=attempts+1,last_error=NULL,updated_at={$nowSql} WHERE bot_id=? AND update_id=? AND (status IN ('received','failed') OR (status='processing' AND {$staleCondition}))");
        $q->execute([$botId,$updateId]);
        if ($q->rowCount() !== 1) return;

        $this->activeUpdateId=$updateId;
        $this->outboxSequence=0;
        try {
            $this->processUpdate($update,$updateId);
            $q=$this->db->prepare("UPDATE telegram_updates SET status='processed',processed_at={$nowSql},updated_at={$nowSql},last_error=NULL WHERE bot_id=? AND update_id=? AND status='processing'");
            $q->execute([$botId,$updateId]);
        } catch (\Throwable $e) {
            $message=substr($e->getMessage(),0,1000);
            $q=$this->db->prepare("UPDATE telegram_updates SET status='failed',last_error=?,updated_at={$nowSql} WHERE bot_id=? AND update_id=? AND status='processing'");
            $q->execute([$message,$botId,$updateId]);
            throw $e;
        } finally {
            $this->activeUpdateId=null;
            $this->outboxSequence=0;
        }
    }

    private function processUpdate(array $update,int $updateId): void {
        if (isset($update['message'])) {
            $m=$update['message'];
            $chatId=(string)($m['chat']['id'] ?? '');
            $userId=(string)($m['from']['id'] ?? '');
            $text=trim((string)($m['text'] ?? ''));
            if ($chatId==='' || $userId==='') return;
            $this->rememberGroupMember($chatId, $m['from'] ?? [], $updateId);
            if ($text==='') return;

            if (preg_match('/^\\/bind(?:@\\w+)?$/i',$text)) {
                $type=(string)($m['chat']['type'] ?? '');
                if (!in_array($type,['group','supergroup'],true)) {
                    $this->send($chatId,'请在目标群组内执行 /bind。');
                } else {
                    $member=$this->telegram('getChatMember',['chat_id'=>$chatId,'user_id'=>$userId]);
                    if (!in_array(($member['status'] ?? ''),['creator','administrator'],true)) {
                        $this->send($chatId,'只有群主或群管理员可以绑定群组。');
                    } else {
                        $q=$this->db->prepare("INSERT INTO telegram_groups (tenant_id,bot_id,chat_id,title,status,bound_by_telegram_user_id,bound_at) VALUES (?,?,?,?,'active',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE bot_id=VALUES(bot_id),title=VALUES(title),status='active',bound_by_telegram_user_id=VALUES(bound_by_telegram_user_id),bound_at=UTC_TIMESTAMP()");
                        $q->execute([(int)$this->bot['tenant_id'],(int)$this->bot['id'],$chatId,(string)($m['chat']['title'] ?? ''),$userId]);
                        $this->send($chatId,'群组绑定成功，可以开始使用红包功能。');
                    }
                }
            } elseif (preg_match('/^\\/start(?:@\\w+)?$/i',$text)) {
                $this->send($chatId,"欢迎使用群红包机器人。\n/bind 绑定群组（群管理员执行）\n/balance 查看U余额\n/redpacket 金额 份数 发起红包\n/cancelpacket 红包ID 撤销自己发出的红包\n/autoauthorize 单笔上限 每日预算 总预算 [时区]\n/autostart 金额 份数 间隔分钟 有效小时\n/autostop 撤销自动红包授权\n/autoresume 计划ID 恢复暂停计划");
            } elseif (preg_match('/^\\/balance(?:@\\w+)?$/i',$text)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                $q=$this->db->prepare('SELECT available,frozen FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=?');
                $q->execute([(int)$this->bot['tenant_id'],$chatId,$userId]); $w=$q->fetch();
                $this->send($chatId,"可用U：".($w['available'] ?? '0.0000')."\n冻结U：".($w['frozen'] ?? '0.0000'));
            } elseif (preg_match('/^\\/redpacket(?:@\\w+)?\\s+([0-9]+(?:\\.[0-9]{1,4})?)\\s+([0-9]{1,3})$/i',$text,$matches)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    $key='telegram:'.$this->bot['id'].':update:'.$updateId;
                    $id=$this->redPackets->create((int)$this->bot['tenant_id'],$chatId,$userId,$matches[1],(int)$matches[2],$key);
                    $keyboard=['inline_keyboard'=>[[['text'=>'🧧 领取红包','callback_data'=>'claim:'.$id]]]];
                    $this->send($chatId,'🧧 红包已发出！金额 '.$matches[1].' U，'.$matches[2].' 份。',['reply_markup'=>$keyboard]);
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            } elseif (preg_match('/^\\/cancelpacket(?:@\\w+)?\\s+([0-9]{1,20})$/i',$text,$matches)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    $result=$this->redPackets->cancel((int)$this->bot['tenant_id'],(int)$matches[1],$chatId,$userId);
                    [$state,$refund]=explode(':',$result,2);
                    $message=$state==='expired'?'红包已过期，未领取余额已退回：':'红包已撤销，未领取余额已退回：';
                    $this->send($chatId,$message.$refund.' U');
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            } elseif (preg_match('/^\\/autoauthorize(?:@\\w+)?\\s+([0-9]+(?:\\.[0-9]{1,4})?)\\s+([0-9]+(?:\\.[0-9]{1,4})?)\\s+([0-9]+(?:\\.[0-9]{1,4})?)(?:\\s+([A-Za-z_\\/+-]+))?$/i',$text,$matches)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    $q=$this->db->prepare('SELECT id FROM user_wallets WHERE tenant_id=? AND chat_id=? AND telegram_user_id=? LIMIT 1');
                    $q->execute([(int)$this->bot['tenant_id'],$chatId,$userId]);
                    if (!$q->fetch()) throw new RuntimeException('请先在本群获得U钱包，再授权自动红包。');
                    $timezone=$matches[4] ?? 'UTC';
                    (new AutoRedPacketService($this->db,$this->redPackets))->authorize(
                        (int)$this->bot['tenant_id'],$chatId,$userId,$matches[1],$matches[2],$matches[3],$timezone
                    );
                    $this->send($chatId,"自动红包授权已启用。单笔上限 {$matches[1]} U，每日预算 {$matches[2]} U，总预算 {$matches[3]} U，时区 {$timezone}。\n使用 /autostart 金额 份数 间隔分钟 有效小时 创建计划；使用 /autostop 随时撤销授权。");
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            } elseif (preg_match('/^\\/autostart(?:@\\w+)?\\s+([0-9]+(?:\\.[0-9]{1,4})?)\\s+([0-9]{1,3})\\s+([0-9]{1,4})\\s+([0-9]{1,3})$/i',$text,$matches)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    $id=(new AutoRedPacketService($this->db,$this->redPackets))->schedule(
                        (int)$this->bot['tenant_id'],$chatId,$userId,$matches[1],(int)$matches[2],(int)$matches[3],(int)$matches[4]
                    );
                    $this->send($chatId,'自动红包计划已创建，计划编号：'.$id.'。机器人会按预算和有效期自动执行。');
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            } elseif (preg_match('/^\\/autostop(?:@\\w+)?$/i',$text)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    (new AutoRedPacketService($this->db,$this->redPackets))->revoke((int)$this->bot['tenant_id'],$chatId,$userId);
                    $this->send($chatId,'自动红包授权已撤销，所有尚未执行的计划均已取消。');
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            } elseif (preg_match('/^\\/autoresume(?:@\\w+)?\\s+([0-9]{1,20})$/i',$text,$matches)) {
                if (!$this->groupBound($chatId)) {
                    $this->send($chatId,'请先由群管理员在群内执行 /bind。');
                    return;
                }
                try {
                    (new AutoRedPacketService($this->db,$this->redPackets))->resume((int)$this->bot['tenant_id'],(int)$matches[1]);
                    $this->send($chatId,'自动红包计划已恢复。');
                } catch (\Throwable $e) {
                    $this->send($chatId,$e->getMessage());
                }
            }
            }
        }

        if (isset($update['callback_query'])) {
            $c=$update['callback_query'];
            $data=(string)($c['data'] ?? '');
            $chatId=(string)($c['message']['chat']['id'] ?? '');
            $userId=(string)($c['from']['id'] ?? '');
            if ($chatId!=='' && $userId!=='') {
                $this->rememberGroupMember($chatId, $c['from'] ?? [], $updateId);
            }
            if (preg_match('/^claim:([0-9]+)$/',$data,$m) && $chatId!=='' && $userId!=='' && $this->groupBound($chatId)) {
                try {
                    $amount=$this->redPackets->claim((int)$this->bot['tenant_id'],(int)$m[1],$chatId,$userId);
                    $this->answerCallback((string)$c['id'],'领取成功：'.$amount.' U');
                    $this->send($chatId,'🎉 领取成功，获得 '.$amount.' U');
                } catch (\Throwable $e) {
                    $this->answerCallback((string)$c['id'],$e->getMessage());
                }
            }
        }
    }


    private function rememberGroupMember(string $chatId, array $from, int $updateId): void {
        $userId=(string)($from['id'] ?? '');
        if ($userId==='' || ($from['is_bot'] ?? false)) return;

        $q=$this->db->prepare("SELECT id FROM telegram_groups WHERE tenant_id=? AND bot_id=? AND chat_id=? AND status='active' LIMIT 1");
        $q->execute([(int)$this->bot['tenant_id'],(int)$this->bot['id'],$chatId]);
        $group=$q->fetch();
        if (!$group) return;

        $username=isset($from['username']) ? substr((string)$from['username'],0,64) : null;
        $firstName=isset($from['first_name']) ? substr((string)$from['first_name'],0,255) : null;
        $lastName=isset($from['last_name']) ? substr((string)$from['last_name'],0,255) : null;
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql="INSERT INTO telegram_group_members (tenant_id,group_id,chat_id,telegram_user_id,username,first_name,last_name,is_bot,first_seen_at,last_seen_at,last_update_id) VALUES (?,?,?,?,?,?,?,0,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,?) ON CONFLICT(tenant_id,chat_id,telegram_user_id) DO UPDATE SET group_id=excluded.group_id,username=excluded.username,first_name=excluded.first_name,last_name=excluded.last_name,last_seen_at=CURRENT_TIMESTAMP,last_update_id=excluded.last_update_id";
        } else {
            $sql="INSERT INTO telegram_group_members (tenant_id,group_id,chat_id,telegram_user_id,username,first_name,last_name,is_bot,first_seen_at,last_seen_at,last_update_id) VALUES (?,?,?,?,?,?,?,0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE group_id=VALUES(group_id),username=VALUES(username),first_name=VALUES(first_name),last_name=VALUES(last_name),last_seen_at=UTC_TIMESTAMP(),last_update_id=VALUES(last_update_id)";
        }
        $q=$this->db->prepare($sql);
        $q->execute([(int)$this->bot['tenant_id'],(int)$group['id'],$chatId,$userId,$username,$firstName,$lastName,$updateId]);
    }

    private function groupBound(string $chatId): bool {
        $q=$this->db->prepare("SELECT id FROM telegram_groups WHERE tenant_id=? AND bot_id=? AND chat_id=? AND status='active' LIMIT 1");
        $q->execute([(int)$this->bot['tenant_id'],(int)$this->bot['id'],$chatId]);
        return (bool)$q->fetch();
    }

    private function token(): string {
        $key=getenv('APP_ENCRYPTION_KEY') ?: (string)($_ENV['APP_ENCRYPTION_KEY'] ?? $_SERVER['APP_ENCRYPTION_KEY'] ?? '');
        if ($key==='') throw new RuntimeException('APP_ENCRYPTION_KEY is not configured');
        $raw=base64_decode($this->bot['bot_token_encrypted'],true);
        if ($raw===false || strlen($raw)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES) throw new RuntimeException('Invalid encrypted bot token');
        $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher=substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain=sodium_crypto_secretbox_open($cipher,$nonce,hash('sha256',$key,true));
        if ($plain===false) throw new RuntimeException('Unable to decrypt bot token');
        return $plain;
    }

    private function telegram(string $method,array $payload): array {
        $url='https://api.telegram.org/bot'.$this->token().'/'.$method;
        $ctx=stream_context_create(['http'=>[
            'method'=>'POST',
            'header'=>"Content-Type: application/json\r\n",
            'content'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            'timeout'=>8,
            'ignore_errors'=>true
        ]]);
        $body=file_get_contents($url,false,$ctx);
        if ($body===false) throw new RuntimeException('Telegram API network error');
        $result=json_decode($body,true);
        if (!is_array($result) || !($result['ok'] ?? false)) throw new RuntimeException('Telegram API rejected request');
        return $result;
    }
    private function send(string $chatId,string $text,array $extra=[]): void {
        $payload=array_merge(['chat_id'=>$chatId,'text'=>$text],$extra);
        if ($this->activeUpdateId === null) {
            $this->telegram('sendMessage',$payload);
            return;
        }
        $sequence=++$this->outboxSequence;
        $key='update:'.$this->activeUpdateId.':message:'.$sequence;
        $nowSql = $this->nowExpression();
        $q=$this->prepareInsertIgnore("INSERT IGNORE INTO telegram_outbox (bot_id,idempotency_key,method,payload,status,attempts,available_at,created_at,updated_at) VALUES (?,?, 'sendMessage',?,'pending',0,{$nowSql},{$nowSql},{$nowSql})");
        $q->execute([(int)$this->bot['id'],$key,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
    }

    public function deliverOutbox(string $method,array $payload): void {
        if ($method !== 'sendMessage') throw new RuntimeException('Unsupported Telegram outbox method');
        $this->telegram($method,$payload);
    }
    private function nowExpression(): string {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'UTC_TIMESTAMP()';
    }

    private function prepareInsertIgnore(string $sql): \PDOStatement {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = preg_replace('/^INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', $sql) ?? $sql;
        }
        return $this->db->prepare($sql);
    }

    private function answerCallback(string $id,string $text): void {
        $this->telegram('answerCallbackQuery',['callback_query_id'=>$id,'text'=>$text,'show_alert'=>false]);
    }
}
