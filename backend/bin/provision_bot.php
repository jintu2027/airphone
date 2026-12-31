<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Database.php';
use Airphone\Database;

function requestTelegram(string $token,string $method,array $payload=[]): array {
    $ctx=stream_context_create(['http'=>[
        'method'=>'POST','header'=>"Content-Type: application/json\r\n",
        'content'=>json_encode($payload),'timeout'=>10,'ignore_errors'=>true
    ]]);
    $raw=file_get_contents("https://api.telegram.org/bot{$token}/{$method}",false,$ctx);
    $data=$raw===false?null:json_decode($raw,true);
    if (!is_array($data) || !($data['ok']??false)) throw new RuntimeException("Telegram {$method} failed; check token and network.");
    return $data['result'];
}

try {
    $token=getenv('BOT_TOKEN')?:'';
    $tenantName=getenv('TENANT_NAME')?:'';
    $base=rtrim(getenv('WEBHOOK_BASE_URL')?:'','/');
    $encryptionKey=getenv('APP_ENCRYPTION_KEY')?:'';
    if ($token==='' || $tenantName==='' || $base==='' || $encryptionKey==='') {
        throw new RuntimeException('Set BOT_TOKEN, TENANT_NAME, WEBHOOK_BASE_URL and APP_ENCRYPTION_KEY before running.');
    }
    if (!str_starts_with($base,'https://')) throw new RuntimeException('WEBHOOK_BASE_URL must use HTTPS.');
    $me=requestTelegram($token,'getMe');
    $pathSecret=bin2hex(random_bytes(24));
    $headerSecret=bin2hex(random_bytes(24));
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher=sodium_crypto_secretbox($token,$nonce,hash('sha256',$encryptionKey,true));
    $encrypted=base64_encode($nonce.$cipher);

    $db=Database::connect();
    $db->beginTransaction();
    $q=$db->prepare("INSERT INTO tenants (name,status,created_at) VALUES (?,'active',UTC_TIMESTAMP())");
    $q->execute([$tenantName]); $tenantId=(int)$db->lastInsertId();
    $q=$db->prepare("INSERT INTO telegram_bots (tenant_id,bot_username,bot_token_encrypted,webhook_path_secret,webhook_secret_hash,status,created_at) VALUES (?,?,?,?,?,'active',UTC_TIMESTAMP())");
    $q->execute([$tenantId,$me['username'],$encrypted,$pathSecret,hash('sha256',$headerSecret)]);
    $db->commit();

    $webhookUrl=$base.'/telegram/webhook/'.$pathSecret;
    requestTelegram($token,'setWebhook',['url'=>$webhookUrl,'secret_token'=>$headerSecret,'allowed_updates'=>['message','callback_query'],'drop_pending_updates'=>false]);
    echo "Bot provisioned: @{$me['username']}\n";
    echo "Tenant ID: {$tenantId}\n";
    echo "Webhook URL: {$webhookUrl}\n";
    echo "Keep the webhook path secret private. Do not commit it.\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
